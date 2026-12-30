# Send To Telegram

Send new unread FreshRSS entries to your own Telegram bot. Select feeds by category and enable photos per feed. Long articles are split into formatted messages. The worker also picks up entries written directly by Daily Digest.

## Setup

1. Place the repository in `extensions/xExtension-SendToTelegram` or the configured third-party extensions directory. Use 64-bit PHP 8.1+ with cURL, DOM, mbstring and PDO SQLite for both web and CLI.
2. Enable **Send To Telegram** in FreshRSS. Enter the bot token and chat ID, select feeds and save. A test sends one real message without saving changes.
3. From the FreshRSS root, run this command as the FreshRSS user in the existing scheduler, independently of feed refresh. Replace `USERNAME` with the FreshRSS login and adjust the path if necessary.

```sh
php extensions/xExtension-SendToTelegram/worker.php --user=USERNAME
```

Run once a minute for each configured account. No worker means no automatic delivery. Set FreshRSS `base_url` for root-relative digest links.

## Delivery

Only entries added after feed selection and still unread when scanned are queued. Reading status is never modified. Telegram fetches images from their public URLs. Settings and the SQLite queue live in FreshRSS user data. Keep that directory private and persistent.

Pending items are discarded when their feed is deselected, the destination or token changes, or the extension is re-enabled. The worker retries failures and remembers acknowledged parts. A timeout after Telegram accepts a request can still cause a duplicate.

Run offline checks with `php tests/run.php`.

Based on [xExtension-Telegram](https://github.com/ignimutos/xExtension-Telegram) by ignimutos. Maintained by [Wexud](https://github.com/Wexud) under the [Unlicense](LICENSE).
