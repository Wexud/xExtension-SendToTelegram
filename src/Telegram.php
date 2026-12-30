<?php
declare(strict_types=1);

namespace SendToTelegram;

final class Telegram {
	public function __construct(private string $token, private string $chat, private bool $disablePreview) {}

	public function __invoke(array $part): array {
		$method = isset($part['photo']) ? 'sendPhoto' : 'sendMessage';
		if ($method === 'sendMessage') {
			$part['link_preview_options'] = ['is_disabled' => $this->disablePreview];
		}
		$part['chat_id'] = $this->chat;
		$ch = curl_init('https://api.telegram.org/bot' . $this->token . '/' . $method);
		if ($ch === false) {
			throw new \RuntimeException('Unable to initialize cURL');
		}
		curl_setopt_array($ch, [
			CURLOPT_POST => true,
			CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
			CURLOPT_POSTFIELDS => json_encode($part, JSON_THROW_ON_ERROR),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_TIMEOUT => 25,
		]);
		$body = curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$data = is_string($body) ? json_decode($body, true) : null;
		$description = (string)($data['description'] ?? '');
		// Never return the request URL, response body or article content in diagnostics.
		return [
			'ok' => $status === 200 && ($data['ok'] ?? false) === true,
			'code' => (int)($data['error_code'] ?? $status),
			'delay' => (int)($data['parameters']['retry_after'] ?? 0),
			'invalidMarkup' => (bool)preg_match('/parse entities|entity|wrong http url/i', $description),
			'invalidMedia' => (bool)preg_match('/photo|image|failed to get http|wrong (file|type)|webpage|file is too big/i', $description),
		];
	}
}
