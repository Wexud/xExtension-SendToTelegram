<?php
declare(strict_types=1);

use SendToTelegram\Message;
use SendToTelegram\Queue;
use SendToTelegram\Telegram;
use SendToTelegram\Translator;

require_once __DIR__ . '/src/Message.php';
require_once __DIR__ . '/src/Queue.php';
require_once __DIR__ . '/src/Telegram.php';
require_once __DIR__ . '/src/Markup.php';
require_once __DIR__ . '/src/Translator.php';

class SendToTelegramExtension extends Minz_Extension {
	protected array $categories = [];
	protected array $settings = [];
	protected string $notice = '';
	protected array $checks = [];	// results of checking the models: class and text
	protected array $typed = [];	// secrets from this request that are not saved yet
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
		$this->addAssets();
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

	private function addAssets(): void {
		if (Minz_Request::controllerName() === 'extension') {
			Minz_View::appendStyle($this->getFileUrl('settings.css', 'css'));
			Minz_View::appendScript($this->getFileUrl('script.js', 'js'));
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

		$saved = $this->settings;
		$token = Minz_Request::paramString('bot_token');
		$this->typed['token'] = $token;
		if ($token === '') {
			$token = $saved['token'] ?? '';
		}
		$chat = Minz_Request::paramString('chat_id');
		$previewOff = Minz_Request::paramString('disable_preview') === '1';
		$compactDigest = Minz_Request::paramString('compact_digest') === '1';
		$translation = $this->postedTranslation($saved['translation']['models'] ?? []);
		$selected = array_flip(Minz_Request::paramArrayInt('feeds'));
		$images = array_flip(Minz_Request::paramArrayInt('images'));
		$translate = array_flip(Minz_Request::paramArrayInt('translate'));
		$feeds = [];
		$now = uTimeString();
		$sameDestination = ($saved['chat'] ?? '') === $chat && ($saved['token'] ?? '') === $token;
		foreach ($this->subscriptions() as $id => $name) {
			if (isset($selected[$id])) {
				$feeds[$id] = [
					'images' => isset($images[$id]),
					'translate' => isset($translate[$id]),
					'since' => $sameDestination ? ($saved['feeds'][$id]['since'] ?? $now) : $now,
				];
			}
		}
		$config = compact('token', 'chat', 'previewOff', 'compactDigest', 'translation', 'feeds');

		$action = Minz_Request::paramString('stt_action');
		$this->error = true;
		if (Minz_Request::paramString('stt_complete') !== '1') {
			$this->notice = 'incomplete';
			return;
		}
		$this->settings = $config;	// Keep what was typed in the form, even if it is not saved
		if ($action === 'check') {
			$this->error = false;
			$this->checkModels($translation);
			return;
		}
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
		if ($action !== 'save') {
			$this->notice = 'incomplete';
			return;
		}
		if (!self::validModels($translation)) {
			$this->notice = 'invalid_model';
			return;
		}

		try {
			$lock = $this->lock();
			if ($lock === null) {
				$this->notice = 'busy';
				return;
			}
			$queue = $this->queue();
			$this->setUserConfigurationValue('delivery', $config);
			$this->typed = [];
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

	/** @param array<array{url:string,key:string,model:string}> $saved */
	private function postedTranslation(array $saved): array {
		$models = [];
		foreach ([0, 1] as $i) {
			$url = Minz_Request::paramString('model_url_' . $i, true);
			$key = Minz_Request::paramString('model_key_' . $i, true);
			$this->typed['key' . $i] = $key;
			// Never send a saved key to another address
			if ($key === '' && $url !== '' && $url === ($saved[$i]['url'] ?? '')) {
				$key = $saved[$i]['key'];
			}
			$models[$i] = ['url' => $url, 'key' => $key, 'model' => Minz_Request::paramString('model_name_' . $i, true)];
		}
		$language = Minz_Request::paramString('language', true);
		return [
			'enabled' => Minz_Request::paramString('translation') === '1',
			'language' => isset($this->languages()[$language]) ? $language : '',
			'models' => $models,
		];
	}

	// Both models may be empty while translation is off, but none may be filled in by half.
	private static function validModels(array $translation): bool {
		foreach ($translation['models'] as $model) {
			if (($model['url'] !== '' || $model['model'] !== '') && self::modelProblem($model) !== '') {
				return false;
			}
		}
		return !$translation['enabled'] || self::usableModels($translation) !== [];
	}

	/** @return string what is wrong with the typed values themselves */
	private static function modelProblem(array $model): string {
		return match (true) {
			!preg_match('~^https?://[^\s]+$~i', $model['url']) => 'no_address',
			$model['model'] === '' => 'no_model',
			!preg_match('/^[\x21-\x7e]*$/D', $model['key']) => 'key',
			default => '',
		};
	}

	private static function usableModels(array $translation): array {
		return array_filter($translation['models'] ?? [], static fn(array $model): bool => $model['url'] !== '' && $model['model'] !== '');
	}

	/** @return array<string,string> code => native name */
	protected function languages(): array {
		$languages = [];
		foreach (Minz_Translate::availableLanguages() as $code) {
			$name = _t('gen.lang.' . $code);
			if ($name !== 'gen.lang.' . $code) {
				$languages[$code] = $name;
			}
		}
		return $languages;
	}

	protected function language(array $translation): string {
		return ($translation['language'] ?? '') ?: FreshRSS_Context::userConf()->language;
	}

	private function translator(array $translation, array $models, ?Queue $health = null): Translator {
		$language = $this->language($translation);
		return new Translator($models, $this->languages()[$language] ?? $language, $health);
	}

	// One short request to each model shows whether its address, key and name are right.
	private function checkModels(array $translation): void {
		$sample = str_starts_with($this->language($translation), 'en')
			? 'Сьогодні міська бібліотека працює до 20:00. Подробиці від @example: https://example.org'
			: 'The city library is open until 8 p.m. today. Details from @example: https://example.org';
		foreach ($translation['models'] as $i => $model) {
			if ($i > 0 && $model['url'] === '' && $model['model'] === '') {
				continue;	// The fallback model is optional
			}
			$reason = self::modelProblem($model);
			$details = '';
			if ($reason === '') {
				$translator = $this->translator($translation, [$model]);
				$result = $translator->translate('', $sample);
				if ($result !== null) {
					$details = html_entity_decode(strip_tags($result['html']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
				} else {
					$reason = $translator->reason;
					$details = preg_match('/HTTP \d+/', implode($translator->errors), $match) ? $match[0] : '';
				}
			}
			$this->checks[$i] = [
				'class' => match ($reason) {
					'' => 'alert-success',
					'limit', 'busy', 'answer' => 'alert-warn',	// Not a mistake in the settings
					default => 'alert-error',
				},
				'text' => _t('ext.sendtotelegram.check_' . ($reason ?: 'ok'))
					. ($details === '' ? '' : ($reason === '' ? ' ' . trim($details) : ' (' . $details . ')')),
			];
		}
	}

	/** Messages of an article that was waiting for translation. */
	private function prepare(array $article, string $feed, bool $images, ?Translator $translator): array {
		$title = $article['title'];
		$html = $article['html'];
		$photos = $images ? array_filter(Message::build('', '', $html, '', true, ''), static fn(array $part): bool => isset($part['photo'])) : [];
		if ($translator !== null) {
			try {
				$result = $translator->translate($title, $html);
				$errors = implode(', ', $translator->errors);
			} catch (Throwable $e) {
				$result = null;
				$errors = get_class($e);
			}
			if ($result !== null) {
				['title' => $title, 'html' => $html] = $result;
			} else {
				Minz_Log::warning('Send To Telegram: article sent without translation (' . $errors . ')');
				$feed .= ' · ' . _t('ext.sendtotelegram.untranslated');
			}
		}
		return array_merge(Message::build($feed, $title, $html, $article['link'], false, $article['base']), array_values($photos));
	}

	// Only the independent CLI worker contacts Telegram and translation services for delivery.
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
			$translation = $config['translation'] ?? [];
			$models = empty($translation['enabled']) ? [] : self::usableModels($translation);
			$translator = $models === [] ? null : $this->translator($translation, $models, $queue);
			$prepare = fn(int $id, array $article): array => $this->prepare($article, $names[$id] ?? '',
				$config['feeds'][$id]['images'], empty($config['feeds'][$id]['translate']) ? null : $translator);
			$deadline = time() + self::MAX_RUN;
			while (true) {
				$found = $this->scan($queue, array_intersect_key($config['feeds'], $names), $names,
					!empty($config['compactDigest']), $translator !== null);
				if ($found === 0 && $queue->pending() === 0) {
					return 'empty';
				}
				while ($queue->pending() > 0) {
					if (time() >= $deadline) {
						return 'pending';
					}
					$status = $queue->deliver($send, time(), $prepare);
					if ($status === 'prepared') {
						continue;
					}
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

	private function scan(Queue $queue, array $feeds, array $names, bool $compact, bool $translate): int {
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
				$title = !$digest && Message::repeatsTitle($entry->title(), $content) ? '' : $entry->title();
				if ($translate && !$digest && !$entry->isRead() && !empty($feed['translate'])) {
					// Translated right before sending
					$queue->enqueue($id, (int)$entry->id(), [['article' => ['title' => $title, 'html' => $content,
						'link' => $entry->link(), 'base' => $base]]]);
					$found++;
					continue;
				}
				$parts = $entry->isRead() ? [] : Message::build($short ? '' : $names[$id], $title,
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
