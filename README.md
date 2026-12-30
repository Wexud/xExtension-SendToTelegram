# Send To Telegram

Send new unread FreshRSS entries to your own Telegram bot. Select feeds by category and enable photos per feed. Long articles are split into formatted messages. The worker also picks up entries written directly by Daily Digest.

## Setup

1. Place the repository in `extensions/xExtension-SendToTelegram` or the configured third-party extensions directory. Use 64-bit PHP 8.1+ with cURL, DOM, mbstring and PDO SQLite for both web and CLI.
2. Enable **Send To Telegram** in FreshRSS. Enter the bot token and chat ID, select feeds and save. A test sends one real message without saving changes.
3. Use the existing FreshRSS CLI refresh (`app/actualize_script.php` or `cli/actualize-user.php`). The extension launches its worker after shutdown callbacks such as Daily Digest. CLI PHP must allow `proc_open`. Browser refreshes alone do not trigger delivery. Set FreshRSS `base_url` for root-relative digest links.

Upgrading from 0.1.0 keeps your settings and queue. A separate scheduled worker is no longer needed. Each refresh processes up to 15 Telegram requests per user. Retries and remaining parts resume on a subsequent refresh.

## Delivery

Only entries added after feed selection and still unread when scanned are queued. Reading status is never modified. Telegram fetches images from their public URLs. Settings and the SQLite queue live in FreshRSS user data. Keep that directory private and persistent.

Pending items are discarded when their feed is deselected, the destination or token changes, or the extension is re-enabled. The worker retries failures and remembers acknowledged parts. A timeout after Telegram accepts a request can still cause a duplicate.

Run offline checks with `php tests/run.php`.

Based on [xExtension-Telegram](https://github.com/ignimutos/xExtension-Telegram) by ignimutos. Maintained by [Wexud](https://github.com/Wexud) under the [Unlicense](LICENSE).
