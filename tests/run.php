<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__) . '/src/Message.php';
require_once dirname(__DIR__) . '/src/Queue.php';
require_once dirname(__DIR__) . '/src/Markup.php';
require_once dirname(__DIR__) . '/src/Translator.php';

use SendToTelegram\Markup;
use SendToTelegram\Message;
use SendToTelegram\Queue;
use SendToTelegram\Translator;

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

check(Message::digestSources('<a href="/i/?get=f_1&amp;state=3&amp;search=e%3A12">1</a><a href="https://r.example/i/?get=f_1&search=e:7">2</a>'
	. '<a href="/i/?search=e%3A12">1</a><a href="https://x.com/a">original</a>') === ['12', '7'], 'digest source entries');
check(Message::caption('A &amp; B', '<T> &quot;q&quot;', 'https://x.com/?a=1&amp;b=2')
	=== "<i>A &amp; B</i>\n<a href=\"https://x.com/?a=1&amp;b=2\">&lt;T&gt; &quot;q&quot;</a>", 'photo caption');
$digest = '<div class="daily-digest"><p><em>Category · Model</em></p><h3>Події</h3><p>Факт <sup>[<a href="/i/?search=e%3A12">2</a>'
	. ' <a href="https://x.com/a?b=1&amp;c=2">original</a>] [<a href="/i/?search=e%3A13">3</a>]</sup></p><hr><h3>1. Ринок</h3><p><em>Курсив</em> <a href="https://x.com/z">z</a></p>'
	. '<hr><details><summary>The 2 articles</summary><ul><li>[2] <a href="/i/?search=e%3A12">t</a> · <a href="https://x.com/a">original</a></li></ul></details>'
	. '<p><em>legend</em></p><p><em>5 s · tokens</em></p></div>';
$listed = str_replace('</ul></details>', '<li>[4] <a href="/i/?search=e%3A14">skipped</a></li></ul></details>', $digest);
check(Message::citedSources($listed) === ['12', '13'], 'compact mode takes only cited articles');
check(Message::digestSources($listed) === ['12', '13', '14'], 'full mode takes all listed articles');
$short = Message::build('', 'Digest', Message::compactDigest($digest), '', false, 'http://192.168.1.2/');
check(count($short) === 1 && $short[0]['text'] === "<b>Digest</b><b>\n\nПодії</b>\nФакт [<a href=\"https://x.com/a?b=1&amp;c=2\">2</a>] [3]"
	. "<b>\n\n1. Ринок</b><i>\nКурсив</i> <a href=\"https://x.com/z\">z</a>", 'compact digest');
$list = Message::compactDigest('<div class="daily-digest"><h3>A</h3><ul><li>one</li><li>two</li></ul><hr><h3>1. B</h3><ul><li>three</li></ul></div>');
check(Message::build('', 'T', $list, '', false, '')[0]['text'] === "<b>T</b><b>\n\nA</b>\n• one\n\n• two<b>\n\n1. B</b>\n• three", 'spacing in a compact digest');
check(Message::compactDigest('<p>Not a digest</p>') === '<p>Not a digest</p>', 'compact mode ignores other content');
$same = '<img src="https://pbs.twimg.com/media/Ab-1.jpg"><img src="https://pbs.twimg.com/media/Ab-1?format=jpg&amp;name=orig">';
check(count(Message::build('F', 'T', $same, '', true, '')) === 2, 'one photo per Twitter picture');

$tweet = '<img src="https://example.org/p.jpg"><p>BREAKING: &quot;Almost all&quot; Fed<br>officials see <a href="https://x.com/a">$BTC</a> hikes in 2027.</p><p>More</p>';
check(Message::repeatsTitle('BREAKING: "Almost all" Fed officials see $BTC hik…', $tweet) && Message::repeatsTitle('BREAKING: &quot;Almost all&quot; Fed officials ...', $tweet)
	&& Message::repeatsTitle('BREAKING: "Almost all" Fed officials see $BTC hikes in 2027.', $tweet), 'title repeats the beginning of the text');
check(!Message::repeatsTitle('Fed minutes', $tweet) && !Message::repeatsTitle('BREAK', $tweet) && !Message::repeatsTitle('…', $tweet)
	&& !Message::repeatsTitle('Title', '') && !Message::repeatsTitle('Photo', '<img src="https://example.org/p.jpg">'), 'keep a title of its own');

$post = '<p>New <b>market</b> by @boros_fi: <a href="https://x.com/a?b=1&amp;c=2">read more</a> <a href="https://x.com/h">#ETH</a></p>'
	. '<ul><li><p>One &lt; two</p></li></ul><pre>x = 1</pre><img src="https://example.org/p.jpg">https://boros.fi/x.';
$markup = new Markup('Hello @boros_fi &amp; co', $post);
check($markup->chunks === ["<h1>Hello [[1]] &amp; co</h1>\n<p>New <b>market</b> by [[2]]: <a id=\"1\">read more</a> [[3]]</p>\n<li>One &lt; two</li>\n"
	. "<div>[[4]]</div>\n<div>[[5]].</div>"], 'model sees no addresses or names');
$answer = "```html\n<h1>Привіт, [[1]] і Ко</h1>\n<p>Новий <b>ринок</b> від [[2]]: <a id=\"1\">читати далі</a> [[3]]</p>\n<li>Один &lt; два</li>\n<div>[[4]]</div>\n<div>[[5]].</div>\n```";
$result = $markup->restore(0, $answer);
check(Message::build('F', $result['title'], $result['html'], '', false, '')[0]['text'] === "<i>F</i><b>\nПривіт, @boros_fi і Ко</b>\n\n"
	. "Новий <b>ринок</b> від @boros_fi: <a href=\"https://x.com/a?b=1&amp;c=2\">читати далі</a> <a href=\"https://x.com/h\">#ETH</a>\n\n• Один &lt; два<pre>\nx = 1</pre>\nhttps://boros.fi/x.",
	'translation gets its links and names back');
check($markup->restore(0, str_replace('[[3]]', '', $answer)) === null && $markup->restore(0, str_replace('id="1"', '', $answer)) === null
	&& $markup->restore(0, $answer . '[[5]]') === null && $markup->restore(0, $answer . ' https://evil.example') === null
	&& $markup->restore(0, 'Done') === null, 'reject an answer with lost or invented links');
$same = $markup->restore(0, ' [[same]] ');
check($same['title'] === 'Hello @boros_fi & co' && str_contains($same['html'], 'href="https://x.com/h"'), 'same language');
check(count((new Markup('', str_repeat('<p>' . str_repeat('word ', 500) . '</p>', 5)))->chunks) === 3, 'long article in several requests');

foreach ([[400, '[{"error":{"message":"API key not valid. Please pass a valid API key."}}]', 'key'], [401, '', 'key'], [429, '', 'limit'], [503, '', 'busy'],
	[404, '{"error":{"message":"models/x is not found"}}', 'model'], [404, '<html>model</html>', 'address'], [301, '', 'address'],
	[400, '{"error":"x is not a valid model ID"}', 'model'], [400, '{"error":"location is not supported"}', 'rejected']] as [$status, $body, $reason]) {
	check(Translator::reason($status, $body) === $reason, "HTTP $status means $reason");
}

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
	$photo = ['photo' => 'https://example.org/a.jpg?x=1&y=2', 'caption' => '<i>F</i>', 'parse_mode' => 'HTML'];
	$badMarkup = static fn(array $p): array => ['ok' => false, 'code' => 400, 'delay' => 0, 'invalidMarkup' => true];
	$delivered = [];
	$q->enqueue(6, $start + 13, [$photo, $photo]);
	$q->deliver($badImage, 302);
	$q->deliver($record, 302);
	$q->deliver($badMarkup, 302);
	$q->deliver($record, 302);
	check($delivered === [['text' => "<i>F</i>\nhttps://example.org/a.jpg?x=1&amp;y=2", 'parse_mode' => 'HTML'],
		['photo' => $photo['photo'], 'caption' => 'F']], 'captioned photo fallbacks');
	$q->enqueue(6, $start + 14, [$parts[0]]);
	$network = static fn(array $p): array => ['ok' => false, 'code' => 0, 'delay' => 0];
	check($q->deliver($network, 303) === 'retry-0' && $q->retryAt() === 333 && $q->deliver($record, 332) === 'waiting'
		&& $q->deliver($record, 333) === 'sent', 'timeout and backoff');

	$q->enqueue(6, $start + 15, [['article' => ['n' => 1]]]);
	$prepared = 0;
	$prepare = static function (int $feed, array $article) use (&$prepared, $parts): array {
		$prepared++;
		return $feed === 6 && $article === ['n' => 1] ? $parts : [];
	};
	check($q->deliver($record, 400, $prepare) === 'prepared' && $q->pending() === 2, 'translation is stored in the queue');
	$q->deliver($network, 400, $prepare);
	$delivered = [];
	$q->deliver($record, 500, $prepare);
	$q->deliver($record, 500, $prepare);
	check($delivered === $parts && $prepared === 1, 'a retry does not translate again');

	$calls = [];
	$models = [['url' => 'a', 'key' => '', 'model' => 'm'], ['url' => 'b', 'key' => '', 'model' => 'm']];
	$ask = static function (array $model, string $system, string $text) use (&$calls): array {
		$calls[] = $model['url'];
		return $model['url'] === 'a' ? ['error' => 'HTTP 429'] : ['text' => str_replace('Hi', 'Привіт', $text)];
	};
	$t = new Translator($models, 'Українська', $q, $ask);
	for ($i = 0; $i < 4; $i++) {
		check($t->translate('Hi', '<p>Hi</p>') === ['title' => 'Привіт', 'html' => "\n<p>Привіт</p>"], 'fallback model');
	}
	check($calls === ['a', 'b', 'a', 'b', 'a', 'b', 'b'] && $t->errors === ['model 1: paused'], 'pause a failing model');
	$calls = [];
	check($t->translate('$1,234', '') === ['title' => '$1,234', 'html' => ''] && $calls === [], 'nothing to translate');
	$t = new Translator([$models[0]], '', null, $ask);
	check($t->translate('Hi', '') === null && $t->errors === ['model 1: HTTP 429'], 'no model could translate');
} finally {
	unset($q);
	unlink($file);
}
