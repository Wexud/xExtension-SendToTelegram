# Send To Telegram

A [FreshRSS](https://freshrss.org) extension that sends new articles to Telegram through your own bot, as soon as they appear in FreshRSS.

## Features

- Choose feeds one by one, grouped by category
- Full article text with formatting; long articles are split into several messages
- Images, enabled separately for each feed
- [Daily Digest](https://github.com/stdAri/xExtension-DailyDigest) support, including images from the articles in the digest
- Optional compact view of Daily Digest
- Automatic retries when Telegram is unavailable
- Never changes the read status of your articles
- English and Ukrainian interface

## Requirements

- FreshRSS 1.31 or later (older versions are not tested)
- 64-bit PHP with the cURL, DOM, mbstring and PDO SQLite extensions, and `proc_open` allowed
- Automatic feed refresh set up in FreshRSS, for example `CRON_MIN` in Docker
- Access from the server to `api.telegram.org`

## Installation

**With the Extension Manager extension**

1. In its settings, add this repository on a new line and save:
   ```
   https://github.com/Wexud/xExtension-SendToTelegram
   ```
2. In the list of extensions, find **Send To Telegram** and click **Install**.
3. Enable the extension.

**Manually**

1. Open the `extensions` folder of FreshRSS and run:
   ```sh
   git clone https://github.com/Wexud/xExtension-SendToTelegram.git
   ```
2. In FreshRSS, open **Configuration → Extensions** and enable **Send To Telegram**.

With Docker, keep both the `data` and `extensions` folders of FreshRSS in volumes. Otherwise the extension and its settings are lost when the container is recreated.

## Setup

### 1. Create a bot

1. In Telegram, open [@BotFather](https://t.me/BotFather), send `/newbot` and follow the steps.
2. Copy the bot token. Keep it secret: anyone who has it can control your bot.

### 2. Get the chat ID

| Send to | What to do | Chat ID |
|---|---|---|
| Yourself | Open your bot and press **Start** | A number, such as `123456789` |
| Group | Add the bot to the group | A negative number, such as `-1001234567890` |
| Public channel | Add the bot as an administrator | `@channelname` |

To find a number, send `/start` to the bot (in a group, `/start@your_bot_name`), then open this address with your token in it:

```
https://api.telegram.org/bot<TOKEN>/getUpdates
```

The number is the `id` inside `"chat"`.

### 3. Configure the extension

1. Open the settings of **Send To Telegram** and enter the bot token and chat ID.
2. Click **Send test message**. It should arrive at once. The test does not save your settings.
3. Tick **Send** for each feed you want, and **Images** if you want its pictures.
4. Save.

Only articles that arrive after you select a feed are sent, so there is no flood of old ones.

## How fast do articles arrive?

Telegram delivery starts within seconds after an article appears in FreshRSS. How soon FreshRSS finds it depends on two FreshRSS settings:

- **The refresh schedule** (cron): how often FreshRSS checks which feeds are due.
- **The refresh interval of the feed**, 1 hour by default: how often that feed may be downloaded.

For faster news, run the schedule every 5 minutes (`CRON_MIN: "*/5"` in Docker Compose) and set a short interval, such as 15 minutes, only for the feeds that matter.

## Daily Digest

[Daily Digest](https://github.com/stdAri/xExtension-DailyDigest) by stdAri is a separate, optional FreshRSS extension. It uses an AI model of your choice to summarize new articles on a schedule and adds each summary to FreshRSS as an article. Install and configure it from its own repository; Send To Telegram works without it too.

To receive digests in Telegram, tick **Send** for the digest feed. Scheduled and manually generated digests are sent as soon as they are ready.

With **Images** ticked, up to 20 pictures from the articles in the digest follow it, each with a link to the original. Tick **Compact Daily Digest** for a shorter message: no service information, no list of articles at the end, numbers that open the original articles, and images that arrive without sound. Articles that the digest text does not mention are then left out.

Without the compact view, a digest also links to FreshRSS. For those links to work, set `base_url` in the FreshRSS configuration to an address you can open from your phone.

## Troubleshooting

| Problem | What to check |
|---|---|
| The test message fails | Token, chat ID, that you pressed **Start** or added the bot to the chat, and access to `api.telegram.org` |
| The test works but articles do not arrive | The feed is ticked and saved, the article is new and still unread, and automatic refresh is running |
| Articles arrive late | The refresh schedule and the interval of the feed, see above |
| A link arrives instead of a picture | Telegram could not download the picture from its site |
| An article arrives twice | Telegram accepted it but the reply was lost, so it was sent again. This is rare |

Errors are written to the FreshRSS log with the prefix `Send To Telegram`:

- `retry-0`: no answer from Telegram, usually a network problem
- `retry-401`: wrong bot token
- `retry-403`: the bot is blocked or was removed from the chat
- `retry-429`: too many messages, Telegram asked to wait

Delivery resumes by itself. Pauses grow from 30 seconds; after longer failures it continues on a later feed refresh.

## Good to know

- Unticking a feed discards its unsent messages. Changing the token or chat ID, or disabling and re-enabling the extension, discards all of them.
- The bot token and the queue are stored in the FreshRSS `data` folder. Keep it private.
- To run the tests: `php tests/run.php`

## Credits

Based on [xExtension-Telegram](https://github.com/ignimutos/xExtension-Telegram) by ignimutos. Maintained by [Wexud](https://github.com/Wexud).

Released under the [Unlicense](LICENSE).
