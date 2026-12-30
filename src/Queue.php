<?php
declare(strict_types=1);

namespace SendToTelegram;

use PDO;

final class Queue {
	private PDO $db;

	public function __construct(string $path) {
		$this->db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$this->db->exec('CREATE TABLE IF NOT EXISTS feeds (id INTEGER PRIMARY KEY, since INTEGER, cursor INTEGER);
			CREATE TABLE IF NOT EXISTS jobs (id INTEGER PRIMARY KEY, feed INTEGER, entry INTEGER, part INTEGER,
				payload TEXT, photo INTEGER, attempts INTEGER DEFAULT 0, UNIQUE(feed, entry, part));
			CREATE TABLE IF NOT EXISTS throttle (id INTEGER PRIMARY KEY, until_at INTEGER);
			CREATE TABLE IF NOT EXISTS models (id TEXT PRIMARY KEY, failures INTEGER, until_at INTEGER);
			INSERT OR IGNORE INTO throttle VALUES (1, 0)');
	}

	private function run(string $sql, array $values = []): \PDOStatement {
		$stmt = $this->db->prepare($sql);
		$stmt->execute($values);
		return $stmt;
	}

	// A new selection or chat has its own start time. Never forward an old backlog to a new chat.
	public function sync(array $feeds): void {
		$this->db->beginTransaction();
		try {
			foreach ($this->db->query('SELECT * FROM feeds')->fetchAll(PDO::FETCH_ASSOC) as $row) {
				$id = $row['id'];
				if (!isset($feeds[$id]) || (string)$row['since'] !== (string)$feeds[$id]['since']) {
					$this->run('DELETE FROM jobs WHERE feed=?', [$id]);
					$this->run('DELETE FROM feeds WHERE id=?', [$id]);
				} elseif (!$feeds[$id]['images']) {
					$this->run('DELETE FROM jobs WHERE feed=? AND photo=1', [$id]);
				}
			}
			foreach ($feeds as $id => $feed) {
				$this->run('INSERT OR IGNORE INTO feeds VALUES (?, ?, ?)', [$id, $feed['since'], $feed['since']]);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	public function cursor(int $id): int {
		$value = $this->run('SELECT cursor FROM feeds WHERE id=?', [$id])->fetchColumn();
		if ($value === false) {
			throw new \LogicException('Feed is not selected');
		}
		return (int)$value;
	}

	public function enqueue(int $feed, int $entry, array $parts): void {
		$this->db->beginTransaction();
		try {
			$updated = $this->run('UPDATE feeds SET cursor=? WHERE id=? AND cursor<?', [$entry, $feed, $entry]);
			if ($updated->rowCount() === 1) {
				$this->insert($feed, $entry, $parts);
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	private function insert(int $feed, int $entry, array $parts): void {
		foreach ($parts as $index => $part) {
			$this->run('INSERT INTO jobs(feed,entry,part,payload,photo) VALUES (?,?,?,?,?)',
				[$feed, $entry, $index, json_encode($part, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (int)isset($part['photo'])]);
		}
	}

	// Store the ready messages, so that a retry after a Telegram failure does not translate again.
	private function expand(array $job, array $parts): void {
		$this->db->beginTransaction();
		try {
			$this->run('DELETE FROM jobs WHERE id=?', [$job['id']]);
			$this->insert((int)$job['feed'], (int)$job['entry'], $parts);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** @return array{failures:int,until:int} state of a translation model */
	public function health(string $model): array {
		$row = $this->run('SELECT failures, until_at FROM models WHERE id=?', [$model])->fetch(PDO::FETCH_ASSOC);
		return ['failures' => (int)($row['failures'] ?? 0), 'until' => (int)($row['until_at'] ?? 0)];
	}

	public function setHealth(string $model, int $failures, int $until): void {
		$this->run('INSERT OR REPLACE INTO models VALUES (?, ?, ?)', [$model, $failures, $until]);
	}

	public function pending(): int {
		return (int)$this->db->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
	}

	public function retryAt(): int {
		return (int)$this->db->query('SELECT until_at FROM throttle')->fetchColumn();
	}

	// Caller holds the per-user lock. Commit each acknowledged part before requesting the next one.
	// $prepare turns an article that waits for translation into messages.
	public function deliver(callable $send, int $now, ?callable $prepare = null): string {
		if ((int)$this->db->query('SELECT until_at FROM throttle')->fetchColumn() > $now) {
			return 'waiting';
		}
		$job = $this->db->query('SELECT * FROM jobs ORDER BY entry, part LIMIT 1')->fetch(PDO::FETCH_ASSOC);
		if (!$job) {
			return 'empty';
		}
		$part = json_decode($job['payload'], true, 512, JSON_THROW_ON_ERROR);
		if (isset($part['article']) && $prepare !== null) {
			$this->expand($job, $prepare((int)$job['feed'], $part['article']));
			return 'prepared';
		}
		$response = $send($part);
		if ($response['ok']) {
			$this->run('DELETE FROM jobs WHERE id=?', [$job['id']]);
			return 'sent';
		}
		$code = $response['code'];
		if ($code === 400 && !empty($response['invalidMedia']) && isset($part['photo'])) {
			// Telegram could not fetch the image. Keep the URL instead.
			$this->replace($job['id'], array_intersect_key($part, ['disable_notification' => true]) + (isset($part['caption'])
				? ['text' => $part['caption'] . "\n" . htmlspecialchars($part['photo'], ENT_NOQUOTES, 'UTF-8'), 'parse_mode' => 'HTML']
				: ['text' => $part['photo']]));
			return 'fallback';
		}
		if ($code === 400 && !empty($response['invalidMarkup']) && isset($part['parse_mode'])) {
			$field = isset($part['photo']) ? 'caption' : 'text';
			$part[$field] = html_entity_decode(strip_tags($part[$field]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
			unset($part['parse_mode']);
			$this->replace($job['id'], $part);
			return 'fallback';
		}
		$delay = max($response['delay'], min(3600, 30 * (2 ** min(7, (int)$job['attempts']))));
		$this->run('UPDATE throttle SET until_at=?', [$now + $delay]);
		$this->run('UPDATE jobs SET attempts=attempts+1 WHERE id=?', [$job['id']]);
		return 'retry-' . $code;
	}

	private function replace(int $id, array $part): void {
		$this->run('UPDATE jobs SET payload=? WHERE id=?', [json_encode($part, JSON_THROW_ON_ERROR), $id]);
	}
}
