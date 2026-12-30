<?php
declare(strict_types=1);

use SendToTelegram\Message;
use SendToTelegram\Queue;
use SendToTelegram\Telegram;

require_once __DIR__ . '/src/Message.php';
require_once __DIR__ . '/src/Queue.php';
require_once __DIR__ . '/src/Telegram.php';

class SendToTelegramExtension extends Minz_Extension {
	protected array $categories = [];
	protected array $settings = [];
	protected string $notice = '';
	protected bool $error = false;
	private static array $scheduled = [];
	private const MAX_RUN = 600;	// seconds of continuous delivery
	private const MAX_DIGEST_PHOTOS = 20;
	private const MAX_WAIT = 900;	// longer pauses are left to the next refresh

	public function init(): void {
		$this->registerTranslates();
		// Fires right after new articles are committed: cron, manual refresh and WebSub.
		$instant = Minz_HookType::tryFrom('feeds_after_actualize') !== null;
		if ($instant) {
			$this->registerHook('feeds_after_actualize', [$this, 'deliverNewEntries']);
		} else {
			// Older FreshRSS: wait for the end of the request that fetched the articles.
			$this->registerHook('entry_before_add', function (FreshRSS_Entry $entry): FreshRSS_Entry {
				$this->scheduleDelivery();
				return $entry;
			});
		}
		if (PHP_SAPI === 'cli') {
			$this->registerHook('freshrss_user_maintenance', [$this, 'scheduleDelivery']);
		} elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
			// Daily Digest writes a manually generated digest from its settings page without any hook.
			$controller = Minz_Request::controllerName();
			if ($controller === 'extension' || (!$instant && $controller === 'feed')) {
				$this->scheduleDelivery();
			}
		}
	}

	private function hasFeeds(): bool {
		return !empty($this->getUserConfigurationValue('delivery', [])['feeds']);
	}

	/** @param array<FreshRSS_Feed> $feeds */
	public function deliverNewEntries(array $feeds, int $nbNewArticles): void {
		$user = Minz_User::name();
		if ($nbNewArticles > 0 && $user !== null && $user !== '' && $this->hasFeeds()) {
			self::launchWorker($user);
		}
	}

	public function scheduleDelivery(): void {
		$user = Minz_User::name();
		if ($user === null || $user === '' || isset(self::$scheduled[$user]) || !$this->hasFeeds()) {
			return;
		}
		self::$scheduled[$user] = true;
		// Daily Digest inserts entries at shutdown. Append our launch after all
		// already registered callbacks, regardless of extension loading order.
		register_shutdown_function(static function () use ($user): void {
			register_shutdown_function(static function () use ($user): void {
				self::launchWorker($user);
			});
		});
	}

	private static function phpBinary(): string {
		if (PHP_SAPI === 'cli') {
			return PHP_BINARY;
		}
		// PHP_BINARY is empty or points to php-fpm in web requests.
		foreach ([PHP_BINDIR . '/php', '/usr/bin/php', '/usr/local/bin/php'] as $path) {
			if (@is_executable($path)) {
				return $path;
			}
		}
		return 'php';
	}

	private static function launchWorker(string $user): void {
		if (!function_exists('proc_open')) {
			Minz_Log::error('Send To Telegram: automatic delivery requires PHP proc_open.');
			return;
		}
		$windows = PHP_OS_FAMILY === 'Windows';
		$null = $windows ? 'NUL' : '/dev/null';
		$command = [self::phpBinary(), __DIR__ . '/worker.php', '--user=' . $user];
		if (!$windows) {
			// Detach through a short-lived shell, so a web server process never keeps a zombie child.
			array_unshift($command, '/bin/sh', '-c', '"$0" "$@" &');
		}
		try {
			$process = proc_open(
				$command,
				[0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
				$pipes, FRESHRSS_PATH
			);
			if ($process === false) {
				Minz_Log::error('Send To Telegram: cannot start delivery worker.');
				return;
			}
			if ($windows) {
				// proc_close would wait for network I/O. The worker owns its own lock.
				unset($process);
			} elseif (proc_close($process) !== 0) {
				Minz_Log::error('Send To Telegram: cannot start delivery worker.');
			}
		} catch (Throwable $e) {
			Minz_Log::error('Send To Telegram: worker launch failed (' . get_class($e) . ').');
		}
	}

	public function install() {
		if (PHP_INT_SIZE < 8 || !extension_loaded('pdo_sqlite') || !extension_loaded('curl')
			|| !extension_loaded('mbstring') || !extension_loaded('dom')) {
			return 'Send To Telegram requires 64-bit PHP with PDO SQLite, cURL, mbstring and DOM.';
		}
		// Re-enabling must not import articles from the disabled period.
		$config = $this->getUserConfigurationValue('delivery', []);
		if (!empty($config['feeds'])) {
			$since = uTimeString();
			foreach (array_keys($config['feeds']) as $id) {
				$config['feeds'][$id]['since'] = $since;
			}
			$this->setUserConfigurationValue('delivery', $config);
		}
		return true;
	}

	private function subscriptions(): array {
		$feeds = [];
		foreach ($this->categories as $category) {
			foreach ($category->feeds() as $feed) {
				$feeds[$feed->id()] = $feed->name();
			}
		}
		return $feeds;
	}

	private function lock(string $name = 'worker.lock', bool $wait = false) {
		$dir = $this->getExtensionUserPath();
		if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
			throw new RuntimeException('Cannot create queue directory');
		}
		$file = fopen($dir . '/' . $name, 'c');
		if (!$file) {
			throw new RuntimeException('Cannot open queue lock');
		}
		if (!flock($file, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
			fclose($file);
			return null;
		}
		return $file;
	}

	private function queue(): Queue {
		return new Queue($this->getExtensionUserPath() . '/queue.sqlite');
	}

	public function handleConfigureAction(): void {
		parent::handleConfigureAction();
		$this->registerTranslates();
		$this->categories = FreshRSS_Factory::createCategoryDao()->listSortedCategories(true);
		$this->settings = $this->getUserConfigurationValue('delivery', []);
		if (!Minz_Request::isPost()) {
			return;
		}

		$token = Minz_Request::paramString('bot_token');
		if ($token === '') {
			$token = $this->settings['token'] ?? '';
		}
		$chat = Minz_Request::paramString('chat_id');
		$previewOff = Minz_Request::paramString('disable_preview') === '1';
		$compactDigest = Minz_Request::paramString('compact_digest') === '1';
		$action = Minz_Request::paramString('stt_action');
		$this->error = true;
		if (!preg_match('/^[0-9]+:[A-Za-z0-9_-]+$/D', $token) || !preg_match('/^(?:-?[0-9]+|@[a-zA-Z0-9_]+)$/D', $chat)) {
			$this->notice = 'invalid';
			return;
		}
		if ($action === 'test') {
			$client = new Telegram($token, $chat, $previewOff);
			$result = $client(['text' => _t('ext.sendtotelegram.test_text')]);
			$this->error = !$result['ok'];
			$this->notice = $this->error ? 'failed' : 'sent';
			return;
		}
		if ($action !== 'save' || Minz_Request::paramString('stt_complete') !== '1') {
			$this->notice = 'incomplete';
			return;
		}
		$selected = array_flip(Minz_Request::paramArrayInt('feeds'));
		$images = array_flip(Minz_Request::paramArrayInt('images'));
		$feeds = [];
		$now = uTimeString();
		$sameDestination = ($this->settings['chat'] ?? '') === $chat && ($this->settings['token'] ?? '') === $token;
		foreach ($this->subscriptions() as $id => $name) {
			if (isset($selected[$id])) {
				$feeds[$id] = [
					'images' => isset($images[$id]),
					'since' => $sameDestination ? ($this->settings['feeds'][$id]['since'] ?? $now) : $now,
				];
			}
		}

		try {
			$lock = $this->lock();
			if ($lock === null) {
				$this->notice = 'busy';
				return;
			}
			$queue = $this->queue();
			$config = compact('token', 'chat', 'previewOff', 'compactDigest', 'feeds');
			$this->setUserConfigurationValue('delivery', $config);
			$this->settings = $config;
			$queue->sync($feeds);
			$this->error = false;
			$this->notice = 'saved';
		} catch (Throwable $e) {
			$this->notice = 'storage';
		} finally {
			if (isset($lock)) {
				fclose($lock);
			}
		}
	}

	// Only the independent CLI worker contacts Telegram for delivery.
	public function processQueue(?callable $send = null): string {
		// One worker delivers and at most one waits for it. The waiting one scans again,
		// so entries that arrive during a delivery are never left until the next refresh.
		$turn = $this->lock('worker.wait');
		if ($turn === null) {
			return 'busy';
		}
		$lock = $this->lock('worker.lock', true);
		fclose($turn);
		try {
			$config = $this->getUserConfigurationValue('delivery', []);
			if (empty($config['feeds'])) {
				return 'idle';
			}
			$this->categories = FreshRSS_Factory::createCategoryDao()->listSortedCategories(true);
			$names = $this->subscriptions();
			$queue = $this->queue();
			$queue->sync($config['feeds']);
			$send ??= new Telegram($config['token'], $config['chat'], $config['previewOff']);
			$deadline = time() + self::MAX_RUN;
			while (true) {
				$found = $this->scan($queue, array_intersect_key($config['feeds'], $names), $names,
					!empty($config['compactDigest']));
				if ($found === 0 && $queue->pending() === 0) {
					return 'empty';
				}
				while ($queue->pending() > 0) {
					if (time() >= $deadline) {
						return 'pending';
					}
					$status = $queue->deliver($send, time());
					if ($status !== 'sent' && $status !== 'fallback') {
						return $status;
					}
					usleep(1100000);
				}
			}
		} finally {
			fclose($lock);
		}
	}

	private function scan(Queue $queue, array $feeds, array $names, bool $compact): int {
		$dao = FreshRSS_Factory::createEntryDao();
		$base = (string)FreshRSS_Context::systemConf()->base_url;
		$found = 0;
		foreach ($feeds as $id => $feed) {
			if ($queue->pending() >= 500) {
				break;
			}
			// FreshRSS uses an inclusive id_min. Direct Daily Digest inserts are visible here too.
			$start = (string)($queue->cursor($id) + 1);
			foreach ($dao->listWhere('f', $id, FreshRSS_Entry::STATE_ALL, null, $start,
					sort: 'id', order: 'ASC', limit: 50) as $entry) {
				$digest = str_starts_with($entry->guid(), 'daily-digest-');
				$short = $digest && $compact;
				$content = $entry->content($feed['images']);
				$parts = $entry->isRead() ? [] : Message::build($short ? '' : $names[$id], $entry->title(),
					$short ? Message::compactDigest($content) : $content, $entry->link(), $feed['images'], $base);
				if ($parts !== [] && $digest && $feed['images']) {
					$parts = array_merge($parts, $this->digestPhotos($dao, $content, $names, $short));
				}
				$queue->enqueue($id, (int)$entry->id(), $parts);
				$found++;
			}
		}
		return $found;
	}

	// Daily Digest links its source articles but does not copy their images.
	private function digestPhotos(FreshRSS_EntryDAO $dao, string $html, array $names, bool $compact): array {
		// The compact view hides the list of all sources, so take only the articles cited in the text
		$ids = $compact ? Message::citedSources($html) : Message::digestSources($html);
		$entries = [];
		foreach ($dao->listByIds($ids) as $entry) {
			$entries[$entry->id()] = $entry;
		}
		$photos = [];
		foreach ($ids as $id) {	// Keep the order of the digest
			if (!isset($entries[$id])) {
				continue;
			}
			$entry = $entries[$id];
			$caption = Message::caption($names[$entry->feedId()] ?? '', $entry->title(), $entry->link());
			foreach (Message::build('', '', $entry->content(), '', true, '') as $part) {
				if (isset($part['photo'])) {
					$photos[Message::photoKey($part['photo'])] ??= $part + ['caption' => $caption, 'parse_mode' => 'HTML']
						+ ($compact ? ['disable_notification' => true] : []);
				}
			}
			if (count($photos) >= self::MAX_DIGEST_PHOTOS) {
				break;
			}
		}
		return array_slice(array_values($photos), 0, self::MAX_DIGEST_PHOTOS);
	}

	// Continue an interrupted delivery in a fresh process, which also picks up changed settings.
	public function resumeLater(): void {
		$turn = $this->lock('worker.wait');
		if ($turn === null) {
			return;	// Another worker is already waiting
		}
		$delay = max(1, $this->queue()->retryAt() - time());
		if ($delay <= self::MAX_WAIT) {
			sleep($delay);
		}
		// Close first: a child process would inherit the lock.
		fclose($turn);
		if ($delay <= self::MAX_WAIT) {
			self::launchWorker((string)Minz_User::name());
		}
	}
}
