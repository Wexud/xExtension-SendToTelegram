<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

$root = getcwd();
if (!is_file($root . '/cli/_cli.php') || $argc !== 2 || !str_starts_with($argv[1], '--user=')) {
	fwrite(STDERR, "Run from the FreshRSS root: php extensions/xExtension-SendToTelegram/worker.php --user=USERNAME\n");
	exit(2);
}

require $root . '/cli/_cli.php';
cliInitUser(substr($argv[1], 7));
Minz_Translate::reset(FreshRSS_Context::userConf()->language);	// FreshRSS uses English in CLI
$name = 'Send To Telegram';
$extension = Minz_ExtensionManager::findExtension($name);
if (!$extension instanceof SendToTelegramExtension || !Minz_ExtensionManager::isExtensionEnabled($name)) {
	fail('Send To Telegram is not enabled for this user.');
}
try {
	$status = $extension->processQueue();
	if (str_starts_with($status, 'retry-')) {
		Minz_Log::warning('Send To Telegram: ' . $status);
	}
	echo 'Send To Telegram: ', $status, PHP_EOL;
	if (!in_array($status, ['empty', 'idle', 'busy'], true)) {
		$extension->resumeLater();
	}
} catch (Throwable $e) {
	$message = 'Send To Telegram worker failed: ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
	Minz_Log::error($message);
	fail($message);
}
