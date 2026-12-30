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

	public function init(): void {
		$this->registerTranslates();
		if (PHP_SAPI === 'cli') {
			$this->registerHook('freshrss_user_maintenance', [$this, 'scheduleDelivery']);
		}
	}

	public function scheduleDelivery(): void {
		$user = Minz_User::name();
		if ($user === null || $user === '' || isset(self::$scheduled[$user])) {
			return;
		}
		$config = $this->getUserConfigurationValue('delivery', []);
		if (empty($config['feeds'])) {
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

	private static function launchWorker(string $user): void {
		if (!function_exists('proc_open')) {
			Minz_Log::error('Send To Telegram: automatic delivery requires CLI proc_open.');
			return;
		}
		$null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
		try {
			$process = proc_open(
				[PHP_BINARY, __DIR__ . '/worker.php', '--user=' . $user],
				[0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']],
				$pipes, FRESHRSS_PATH
			);
			if ($process === false) {
				Minz_Log::error('Send To Telegram: cannot start delivery worker.');
				return;
			}
			// proc_close would wait for network I/O. The worker owns its own lock.
			unset($process);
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

	private function lock() {
		$dir = $this->getExtensionUserPath();
		if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
			throw new RuntimeException('Cannot create queue directory');
		}
		$file = fopen($dir . '/worker.lock', 'c');
		if (!$file) {
			throw new RuntimeException('Cannot open queue lock');
		}
		if (!flock($file, LOCK_EX | LOCK_NB)) {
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
			$config = compact('token', 'chat', 'previewOff', 'feeds');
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
		$lock = $this->lock();
		if ($lock === null) {
			return 'busy';
		}
		try {
			$config = $this->getUserConfigurationValue('delivery', []);
			if (empty($config['feeds'])) {
				return 'idle';
			}
			$this->categories = FreshRSS_Factory::createCategoryDao()->listSortedCategories(true);
			$names = $this->subscriptions();
			$feeds = array_intersect_key($config['feeds'], $names);
			$queue = $this->queue();
			$queue->sync($config['feeds']);
			$dao = FreshRSS_Factory::createEntryDao();
			$base = (string)FreshRSS_Context::systemConf()->base_url;
			foreach ($feeds as $id => $feed) {
				if ($queue->pending() >= 500) {
					break;
				}
				// FreshRSS uses an inclusive id_min. Direct Daily Digest inserts are visible here too.
				$start = (string)($queue->cursor($id) + 1);
				foreach ($dao->listWhere('f', $id, FreshRSS_Entry::STATE_ALL, null, $start,
						sort: 'id', order: 'ASC', limit: 50) as $entry) {
					$parts = $entry->isRead() ? [] : Message::build($names[$id], $entry->title(),
						$entry->content($feed['images']), $entry->link(), $feed['images'], $base);
					$queue->enqueue($id, (int)$entry->id(), $parts);
				}
			}
			$send ??= new Telegram($config['token'], $config['chat'], $config['previewOff']);
			for ($i = 0; $i < 15; $i++) {
				$status = $queue->deliver($send, time());
				if ($status !== 'sent' && $status !== 'fallback') {
					return $status;
				}
				if (!$queue->pending()) {
					return 'empty';
				}
				usleep(1100000);
			}
			return 'pending';
		} finally {
			fclose($lock);
		}
	}
}
