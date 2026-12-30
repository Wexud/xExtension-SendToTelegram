<?php
declare(strict_types=1);

namespace SendToTelegram;

use DOMElement;
use DOMNode;

/**
 * Prepares an article for a language model and rebuilds it from the answer. The model sees simple HTML
 * without addresses: `<a id="1">` stands for a link, `[[1]]` for anything that must stay as it is.
 */
final class Markup {
	public const SAME = '[[same]]';
	private const CHUNK = 6000;	// characters per request

	/** @var list<string> simple HTML, one item per request */
	public array $chunks = [];
	private bool $hasTitle;
	private array $links = [];
	private array $tokens = [];
	private array $plain = [];
	private array $blocks = [];
	private string $line = '';
	private string $tag = 'div';
	private int $inline = 0;

	public function __construct(string $title, string $html) {
		$title = trim(preg_replace('/\s+/u', ' ', Message::decode($title)) ?? '');
		$this->hasTitle = $title !== '';
		if ($this->hasTitle) {
			$this->blocks[] = '<h1>' . $this->mask($title) . '</h1>';
		}
		$body = $html === '' ? null : Message::parse($html)->getElementsByTagName('body')->item(0);
		if ($body !== null) {
			$this->children($body);
			$this->flush();
		}
		$chunk = '';
		foreach ($this->blocks as $block) {
			if ($chunk !== '' && mb_strlen($chunk . $block, 'UTF-8') > self::CHUNK) {
				$this->chunks[] = $chunk;
				$chunk = '';
			}
			$chunk .= ($chunk === '' ? '' : "\n") . $block;
		}
		if ($chunk !== '') {
			$this->chunks[] = $chunk;
		}
	}

	public function hasText(int $index): bool {
		return self::letters(preg_replace('/\[\[\d+\]\]/', '', strip_tags($this->chunks[$index])) ?? '');
	}

	/** @return array{title:?string,html:string}|null null if the answer lost or invented something */
	public function restore(int $index, string $answer): ?array {
		$source = $this->chunks[$index];
		$answer = preg_replace(['~^\s*<think>.*?</think>~s', '~^\s*```\w*\s*|\s*```\s*$~'], '', $answer) ?? '';
		if (trim($answer) === self::SAME) {
			$answer = $source;
		}
		if (preg_match('~https?://~i', $answer) || self::markers($answer) !== self::markers($source)) {
			return null;
		}
		$doc = Message::parse($answer);
		$body = $doc->getElementsByTagName('body')->item(0);
		if ($body === null || trim($body->textContent) === '') {
			return null;
		}
		$found = [];
		foreach (iterator_to_array($body->getElementsByTagName('*')) as $element) {
			$id = $element->tagName === 'a' ? $element->getAttribute('id') : '';
			foreach (iterator_to_array($element->attributes) as $attribute) {
				$element->removeAttributeNode($attribute);
			}
			if ($id !== '') {
				$found[] = $id;
				$element->setAttribute('href', $this->links[$id] ?? '');
			}
		}
		preg_match_all('/<a id="(\d+)">/', $source, $expected);
		sort($found);
		sort($expected[1]);
		if ($found !== $expected[1]) {
			return null;
		}
		$title = null;
		$headings = $body->getElementsByTagName('h1');
		if ($headings->length !== (int)($index === 0 && $this->hasTitle)) {
			return null;
		}
		if ($headings->length === 1) {
			$heading = $headings->item(0);
			$title = trim(strtr($heading->textContent, $this->plain));
			if ($title === '') {
				return null;
			}
			$heading->remove();
		}
		$html = '';
		foreach ($body->childNodes as $child) {
			$html .= $doc->saveHTML($child);
		}
		return ['title' => $title, 'html' => strtr($html, $this->tokens)];
	}

	private static function markers(string $text): array {
		preg_match_all('/\[\[[^\[\]]*\]\]/', $text, $matches);
		sort($matches[0]);
		return $matches[0];
	}

	private static function letters(string $text): bool {
		return preg_match('/\p{L}/u', $text) === 1;
	}

	private static function escape(string $text): string {
		return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	private function token(string $html, string $plain): string {
		$token = '[[' . (count($this->tokens) + 1) . ']]';
		$this->tokens[$token] = $html;
		$this->plain[$token] = $plain;
		return $token;
	}

	// Addresses and @names never reach the model.
	private function mask(string $text): string {
		$pieces = preg_split('~(https?://[^\s<>"]*[^\s<>".,;:!?)\]}»”\'…]|(?<![\w@/.])@\w{2,})~iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
		$result = '';
		foreach ($pieces ?: [$text] as $i => $piece) {
			$result .= $i % 2 === 1 ? $this->token(self::escape($piece), $piece) : self::escape($piece);
		}
		return $result;
	}

	private function flush(): void {
		$line = trim($this->line);
		$this->line = '';
		if (trim(strip_tags($line)) === '') {
			return;
		}
		$this->blocks[] = "<$this->tag>$line</$this->tag>";
		if ($this->tag === 'li') {
			$this->tag = 'div';	// The rest of the item needs no second bullet
		}
	}

	private function children(DOMNode $node): void {
		foreach ($node->childNodes as $child) {
			$this->walk($child);
		}
	}

	// Content of an inline element, without splitting it into blocks
	private function inner(DOMNode $node): string {
		$line = $this->line;
		$this->line = '';
		$this->inline++;
		$this->children($node);
		$this->inline--;
		$inner = $this->line;
		$this->line = $line;
		return $inner;
	}

	private function walk(DOMNode $node): void {
		if ($node->nodeType === XML_TEXT_NODE) {
			$this->line .= $this->mask(preg_replace('/\s+/u', ' ', $node->nodeValue ?? '') ?? '');
			return;
		}
		if (!$node instanceof DOMElement) {
			return;
		}
		$tag = strtolower($node->tagName);
		if ($tag === 'img' || in_array($tag, Message::SKIPPED, true)) {
			return;
		}
		if ($tag === 'br') {
			$this->line .= '<br>';
		} elseif ($tag === 'code' || $tag === 'pre') {
			if (trim($node->textContent) !== '') {
				$token = $this->token("<$tag>" . self::escape($node->textContent) . "</$tag>", $node->textContent);
				if ($tag === 'pre' && $this->inline === 0) {
					$this->flush();
					$this->line = $token;
					$this->flush();
				} else {
					$this->line .= $token;
				}
			}
		} elseif ($tag === 'a') {
			$this->link($node);
		} elseif (in_array($tag, Message::BLOCKS, true)) {
			if ($this->inline > 0) {
				$this->line .= '<br>';
				$this->children($node);
				$this->line .= '<br>';
				return;
			}
			$this->flush();
			$outer = $this->tag;
			if ($outer !== 'li') {
				$this->tag = match ($tag) {
					'p','li','h2','h3','h4','h5','h6' => $tag,
					'h1' => 'h2',
					default => 'div',
				};
			}
			$this->children($node);
			$this->flush();
			if ($outer !== 'li') {
				$this->tag = $outer;
			}
		} else {
			$format = match ($tag) {
				'strong','b' => 'b',
				'em','i' => 'i',
				'strike','del','s' => 's',
				'u' => 'u',
				default => '',
			};
			if ($format === '') {
				$this->children($node);
				$this->line .= $tag === 'td' || $tag === 'th' ? ' | ' : '';
				return;
			}
			$inner = $this->inner($node);
			$this->line .= trim(strip_tags($inner)) === '' ? $inner : "<$format>$inner</$format>";
		}
	}

	private function link(DOMElement $node): void {
		$text = trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
		$href = trim($node->getAttribute('href'));
		if ($text === '') {
			return;
		}
		if ($href === '') {
			$this->line .= $this->inner($node);
		} elseif (!self::letters($text) || preg_match('~^(?:[@#$]\S+|\S+[./]\S+)$~u', $text)) {
			// A name, tag or address: nothing to translate
			$this->line .= $this->token('<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">'
				. self::escape($text) . '</a>', $text);
		} else {
			$inner = $this->inner($node);
			$id = count($this->links) + 1;
			$this->links[$id] = $href;
			$this->line .= "<a id=\"$id\">$inner</a>";
		}
	}
}
