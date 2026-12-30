<?php
declare(strict_types=1);

namespace SendToTelegram;

use DOMDocument;
use DOMElement;
use DOMNode;

final class Message {
	public const SKIPPED = ['script','style','noscript','iframe','svg','template'];
	public const BLOCKS = ['div','p','li','ul','ol','blockquote','section','pre','tr','hr','h1','h2','h3','h4','h5','h6'];
	private array $parts = [];
	private string $buffer = '';
	private int $length = 0;
	private array $images = [];
	private string $origin = '';
	private int $breaks = 0;

	private function __construct(string $baseUrl) {
		if (preg_match('~^https?://[^/?#]+~i', $baseUrl, $match)) {
			$this->origin = $match[0];
		}
	}

	public static function build(string $feed, string $title, string $html, string $link, bool $images, string $baseUrl): array {
		$m = new self($baseUrl);
		$m->text(self::decode($feed), 'i');
		$m->breaks = 1;
		$m->text(self::decode($title), 'b');
		$m->breaks = 2;
		if ($html !== '') {
			$body = self::parse($html)->getElementsByTagName('body')->item(0);
			if ($body !== null) {
				$m->walk($body);
			}
		}
		if (self::url(self::decode($link))) {
			$m->breaks = 2;
			$m->text(self::decode($link));
		}
		$m->flush();
		if ($images) {
			foreach ($m->images as $url) {
				$m->parts[] = ['photo' => $url];
			}
		}
		return $m->parts;
	}

	/** Posts from social networks have no title of their own: it is the beginning of the text, often cut with “…”. */
	public static function repeatsTitle(string $title, string $html): bool {
		$clean = static fn(string $s): string => trim(preg_replace('/\s+/u', ' ', $s) ?? '');
		$title = $clean(self::decode($title));
		$start = preg_replace('/\s*(?:…|\.{3})$/u', '', $title) ?? $title;
		$body = $start === '' || $html === '' ? null : self::parse($html)->getElementsByTagName('body')->item(0);
		if ($body === null) {
			return false;
		}
		$text = $clean(self::plainText($body));
		// A complete title must not end in the middle of a word of the text
		return str_starts_with($text, $start)
			&& ($start !== $title || preg_match('/^[\p{L}\p{N}]/u', substr($text, strlen($start))) !== 1);
	}

	private static function plainText(DOMNode $node): string {
		$text = '';
		foreach ($node->childNodes as $child) {
			if ($child->nodeType === XML_TEXT_NODE) {
				$text .= $child->nodeValue;
			} elseif ($child instanceof DOMElement && !in_array($child->tagName, self::SKIPPED, true)) {
				$gap = $child->tagName === 'br' || in_array($child->tagName, self::BLOCKS, true) ? ' ' : '';
				$text .= $gap . self::plainText($child) . $gap;
			}
		}
		return $text;
	}

	// Twitter serves one picture under several addresses that differ only in size or format.
	public static function photoKey(string $url): string {
		return preg_match('~^https?://pbs\.twimg\.com/media/([\w-]+)~i', $url, $match) ? 'twimg:' . $match[1] : $url;
	}

	/** @return list<string> IDs of the FreshRSS entries linked from a digest, in order of appearance */
	public static function digestSources(string $html): array {
		preg_match_all('/[?&]search=e(?:%3A|:)([0-9]+)/i', self::decode($html), $matches);
		return array_values(array_unique($matches[1]));
	}

	/** @return list<string> the same, but only for entries cited in the text, without the list of all sources */
	public static function citedSources(string $html): array {
		$root = self::digestText($html);
		return self::digestSources($root === null ? $html : (string)$root->ownerDocument->saveHTML($root));
	}

	/** Keep only the text of a Daily Digest and point its citations at the original articles. */
	public static function compactDigest(string $html): string {
		$root = self::digestText($html);
		if ($root === null) {
			return $html;
		}
		$doc = $root->ownerDocument;
		// Leading line with the period and model
		$first = $root->firstElementChild;
		if ($first !== null && $first->tagName === 'p' && $first->firstElementChild?->tagName === 'em'
			&& $first->textContent === $first->firstElementChild->textContent) {
			$first->remove();
		}
		foreach (iterator_to_array($root->getElementsByTagName('a')) as $link) {
			if (self::digestSources($link->getAttribute('href')) === []) {
				continue;
			}
			$original = $link->nextElementSibling;
			if ($original !== null && $original->tagName === 'a' && trim((string)$link->nextSibling?->textContent) === ''
				&& self::digestSources($original->getAttribute('href')) === []) {
				$link->setAttribute('href', $original->getAttribute('href'));
				if ($link->nextSibling !== $original) {
					$link->nextSibling->remove();
				}
				$original->remove();
			} else {
				$link->replaceWith(...iterator_to_array($link->childNodes));
			}
		}
		// Bullets are whole sentences: separate them with an empty line
		foreach (iterator_to_array($root->getElementsByTagName('li')) as $item) {
			if ($item->nextElementSibling !== null) {
				$item->appendChild($doc->createElement('br'));
				$item->appendChild($doc->createElement('br'));
			}
		}
		return (string)$doc->saveHTML($root);
	}

	/** The digest without its list of sources, or null if this is not a Daily Digest. */
	private static function digestText(string $html): ?DOMElement {
		$doc = self::parse($html);
		$root = null;
		foreach ($doc->getElementsByTagName('div') as $div) {
			if (in_array('daily-digest', explode(' ', $div->getAttribute('class')), true)) {
				$root = $div;
				break;
			}
		}
		if ($root === null) {
			return null;
		}
		// Everything from the list of sources: legend, duration and token statistics follow it
		$list = null;
		foreach ($root->childNodes as $child) {
			if ($child instanceof DOMElement && $child->tagName === 'details') {
				$list = $child;
			}
		}
		if ($list !== null) {
			while ($list->nextSibling !== null) {
				$list->nextSibling->remove();
			}
			$list->remove();
		}
		return $root;
	}

	public static function caption(string $feed, string $title, string $link): string {
		$escape = static fn(string $s): string => htmlspecialchars($s, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8');
		$title = trim(self::decode($title));
		if (mb_strlen($title, 'UTF-8') > 200) {
			$title = mb_substr($title, 0, 199, 'UTF-8') . '…';
		}
		$link = self::decode($link);
		$text = $escape($title === '' ? $link : $title);
		if (self::url($link)) {
			$text = '<a href="' . $escape($link) . '">' . $text . '</a>';
		}
		$feed = trim(mb_substr(self::decode($feed), 0, 200, 'UTF-8'));
		return $feed === '' ? $text : '<i>' . $escape($feed) . "</i>\n" . $text;
	}

	public static function parse(string $html): DOMDocument {
		$doc = new DOMDocument();
		$doc->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>',
			LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
		return $doc;
	}

	public static function decode(string $s): string {
		return html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}

	private static function url(string $url): bool {
		return preg_match('~^https?://~i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false
			&& parse_url($url, PHP_URL_USER) === null;
	}

	private function walk(DOMNode $node, string $style = '', string $href = ''): void {
		if ($node->nodeType === XML_TEXT_NODE) {
			$value = $node->nodeValue ?? '';
			if ($style !== 'pre') {
				$value = preg_replace('/\s+/u', ' ', $value) ?? $value;
				if ($this->breaks > 0) {
					$value = ltrim($value);
				}
			}
			$this->text($value, $style, $href);
			return;
		}
		if (!$node instanceof DOMElement) {
			return;
		}
		$tag = strtolower($node->tagName);
		if (in_array($tag, self::SKIPPED, true)) {
			return;
		}
		if ($tag === 'img') {
			$url = trim($node->getAttribute('src'));
			if (self::url($url)) {
				$this->images[self::photoKey($url)] ??= $url;
			}
			return;
		}
		if ($tag === 'br') {
			$this->breaks = min(2, $this->breaks + 1);
			return;
		}
		$block = in_array($tag, self::BLOCKS, true);
		if ($block) {
			// Set headings off with an empty line
			$this->breaks = max(preg_match('/^h[1-6]$/', $tag) ? 2 : 1, $this->breaks);
		}
		if ($tag === 'li') {
			$this->text('• ');
		}
		if ($tag === 'a') {
			$url = trim($node->getAttribute('href'));
			if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
				$url = $this->origin . $url;
			}
			if (self::url($url)) {
				$href = $url;
			}
		}
		if ($style !== 'pre') {
			$style = match ($tag) {
				'strong','b','h1','h2','h3','h4','h5','h6','th' => 'b',
				'em','i' => 'i',
				'strike','del','s' => 's',
				'pre','code','u' => $tag,
				default => $style,
			};
		}
		foreach ($node->childNodes as $child) {
			$this->walk($child, $style, $href);
		}
		if ($block) {
			$this->breaks = max($this->breaks, $tag === 'p' ? 2 : 1);
		} elseif ($tag === 'td' || $tag === 'th') {
			$this->text('  ');
		}
	}

	// Split visible text before escaping it. Reopen formatting for every chunk.
	private function text(string $text, string $style = '', string $href = ''): void {
		if ($text === '') {
			return;
		}
		$piece = '';
		if ($this->buffer !== '') {
			$piece = str_repeat("\n", $this->breaks);
			$this->length += $this->breaks;
		}
		$this->breaks = 0;
		foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
			$width = strlen($char) === 4 ? 2 : 1;
			if ($this->length + $width > 4096) {
				$this->append($piece, $style, $href);
				$this->flush();
				$piece = '';
			}
			$piece .= $char;
			$this->length += $width;
		}
		$this->append($piece, $style, $href);
	}

	private function append(string $piece, string $style, string $href): void {
		if ($piece === '') {
			return;
		}
		$value = htmlspecialchars($piece, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
		if ($href !== '') {
			$value = '<a href="' . htmlspecialchars($href, ENT_COMPAT, 'UTF-8') . '">' . $value . '</a>';
		} elseif ($style !== '') {
			$value = "<$style>$value</$style>";
		}
		$this->buffer .= $value;
	}

	private function flush(): void {
		if (trim(strip_tags($this->buffer)) !== '') {
			$this->parts[] = ['text' => $this->buffer, 'parse_mode' => 'HTML'];
		}
		$this->buffer = '';
		$this->length = 0;
	}
}
