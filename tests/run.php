<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__) . '/src/Message.php';
require_once dirname(__DIR__) . '/src/Queue.php';

use SendToTelegram\Message;
use SendToTelegram\Queue;

function check(bool $ok, string $name): void {
	if (!$ok) {
		throw new RuntimeException($name);
	}
	echo "PASS $name\n";
}

$text = str_repeat('🌍 Україна & <тест> ', 820);
$html = '<strong>' . htmlspecialchars($text) . '</strong>';
$parts = Message::build('Feed', 'Title', $html, '', false, '');
$all = '';
foreach ($parts as $part) {
	$doc = new DOMDocument();
	$valid = $doc->loadXML('<root>' . $part['text'] . '</root>');
	$plain = $doc->textContent;
	check($valid && strlen(mb_convert_encoding($plain, 'UTF-16LE', 'UTF-8')) <= 8192, 'balanced HTML within Telegram limit');
	$all .= $plain;
}
check($all === "Feed\nTitle\n\n" . $text, 'Unicode and entities survive splitting');
$html = '<h3>Огляд</h3><script>skip</script><a href="/i/?get=f_1&amp;id=2">[1]</a>'
	. '<a href="javascript:alert(1)">bad</a>' . str_repeat('<img src="https://example.org/p.jpg">', 2);
$parts = Message::build('AI', 'Daily Digest', $html, '', true, 'https://rss.example.org/path');
check(str_contains($parts[0]['text'], 'href="https://rss.example.org/i/?get=f_1&amp;id=2"')
	&& !str_contains($parts[0]['text'], 'skip') && !str_contains($parts[0]['text'], 'javascript:'), 'digest citations and unsafe markup');
check(count($parts) === 2 && $parts[1]['photo'] === 'https://example.org/p.jpg', 'unique photo');
check(count(Message::build('AI', 'Title', $html, '', false, '')) === 1, 'images disabled');

$file = tempnam(sys_get_temp_dir(), 'stt');
try {
	$q = new Queue($file);
	$rules = [6 => ['since' => '1798619334000123', 'images' => true]];
	$q->sync($rules);
	$start = $q->cursor(6);
	$q->enqueue(6, $start - 1, $parts);
	$q->enqueue(6, $start, $parts);
	check($q->pending() === 0, 'no previous entries');
	$q->enqueue(6, $start + 1, $parts);
	$q->enqueue(6, $start + 1, $parts);
	check($q->pending() === 2, 'no duplicate batch');
	$ok = static fn(array $p): array => ['ok' => true];
	check($q->deliver($ok, 100) === 'sent', 'acknowledge first part');
	unset($q);
	$q = new Queue($file);
	$q->sync($rules);
	$limit = static fn(array $p): array => ['ok' => false, 'code' => 429, 'delay' => 100];
	check($q->deliver($limit, 101) === 'retry-429' && $q->deliver($ok, 200) === 'waiting', 'honor retry_after');
	$calls = [];
	$q->deliver(static function (array $p) use (&$calls): array {
		$calls[] = $p;
		return ['ok' => true];
	}, 201);
	check($calls === [$parts[1]] && $q->pending() === 0, 'resume at unconfirmed part after restart');
	try {
		$q->enqueue(6, $start + 2, [$parts[0], ['text' => "\xff"]]);
		throw new RuntimeException('Expected bad encoding failure');
	} catch (JsonException $e) {
		check($q->pending() === 0 && $q->cursor(6) === $start + 1, 'atomic cursor and queue rollback');
	}
	$q->enqueue(6, $start + 2, $parts);
	$rules[6]['images'] = false;
	$q->sync($rules);
	check($q->pending() === 1, 'remove pending images when disabled');
	$rules[6]['since'] = (string)($start + 10);
	$q->sync($rules);
	check($q->pending() === 0 && $q->cursor(6) === $start + 10, 'no backlog to another destination');
	$q->enqueue(6, $start + 11, $parts);
	$q->sync([]);
	check($q->pending() === 0, 'deselecting feed clears queued parts');
	$rules[6]['images'] = true;
	$q->sync($rules);
	$q->enqueue(6, $start + 12, [$parts[1], $parts[0]]);
	$badImage = static fn(array $p): array => ['ok' => false, 'code' => 400, 'delay' => 0, 'invalidMedia' => true];
	check($q->deliver($badImage, 300) === 'fallback', 'unavailable photo falls back to its URL');
	$delivered = [];
	$record = static function (array $p) use (&$delivered): array {
		$delivered[] = $p;
		return ['ok' => true];
	};
	$q->deliver($record, 301);
	$q->deliver($record, 302);
	check($delivered === [['text' => $parts[1]['photo']], $parts[0]], 'continue after photo fallback');
	$q->enqueue(6, $start + 13, [$parts[0]]);
	$network = static fn(array $p): array => ['ok' => false, 'code' => 0, 'delay' => 0];
	check($q->deliver($network, 303) === 'retry-0' && $q->retryAt() === 333 && $q->deliver($record, 332) === 'waiting'
		&& $q->deliver($record, 333) === 'sent', 'timeout and backoff');
} finally {
	unset($q);
	unlink($file);
}
