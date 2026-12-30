# Send To Telegram

Send new unread FreshRSS entries to your own Telegram bot. Select feeds by category and enable photos per feed. Long articles are split into formatted messages. The worker also picks up entries written directly by Daily Digest.

## Setup

1. Place the repository in `extensions/xExtension-SendToTelegram` or the configured third-party extensions directory. Use 64-bit PHP 8.1+ with cURL, DOM, mbstring and PDO SQLite for both web and CLI.
2. Enable **Send To Telegram** in FreshRSS. Enter the bot token and chat ID, select feeds and save. A test sends one real message without saving changes.
3. Nothing else to schedule. The extension starts its worker as soon as new entries are saved: after a cron, manual or WebSub refresh, after a scheduled Daily Digest, and after **Generate digest now**. PHP must allow `proc_open` for both web and CLI, and a CLI `php` binary must be installed. Set FreshRSS `base_url` for root-relative digest links.

How soon an article reaches FreshRSS still depends on its refresh schedule and the feed's refresh interval. Before FreshRSS 1.31, delivery starts when the refresh finishes instead of right after new articles are saved.

## Delivery

Only entries added after feed selection and still unread when scanned are queued. Reading status is never modified. With images enabled for a Daily Digest feed, up to 20 pictures from its source articles follow the digest, each captioned with its feed and a link to the original. Telegram fetches images from their public URLs. Settings and the SQLite queue live in FreshRSS user data. Keep that directory private and persistent.

Pending items are discarded when their feed is deselected, the destination or token changes, or the extension is re-enabled. The worker sends until the queue is empty, retries failures by itself with growing pauses of up to 15 minutes, and remembers acknowledged parts. Longer pauses resume on a later refresh. A timeout after Telegram accepts a request can still cause a duplicate.

Run offline checks with `php tests/run.php`.

Based on [xExtension-Telegram](https://github.com/ignimutos/xExtension-Telegram) by ignimutos. Maintained by [Wexud](https://github.com/Wexud) under the [Unlicense](LICENSE).
