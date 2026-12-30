# Send To Telegram

Get new [FreshRSS](https://freshrss.org) articles in Telegram within seconds after they appear in FreshRSS, sent by your own bot. No extra server, container or cron job.

- **Choose what to send**: feed by feed, with or without images
- **Full text**: formatted, with long articles split into several messages
- **AI digests**: works with [Daily Digest](https://github.com/stdAri/xExtension-DailyDigest), with an optional compact view
- **Translation**: optional, feed by feed, with the AI service you choose
- **Reliable**: a queue with automatic retries when Telegram is unavailable
- **Unobtrusive**: sends no old articles and never changes their read status

Interface in English and Ukrainian.

## Requirements

- FreshRSS 1.31 or later (older versions are not tested), with automatic refresh set up
- 64-bit PHP with cURL, DOM, mbstring and PDO SQLite, and `proc_open` allowed
- Access from the server to `api.telegram.org`

## Installation

**Extension Manager:** add `https://github.com/Wexud/xExtension-SendToTelegram` to its list of repositories, save, then install **Send To Telegram** from the list of extensions. Update it there too.

**Manually:** run this in the `extensions` folder of FreshRSS. To update, run `git pull` in the new folder.

```sh
git clone https://github.com/Wexud/xExtension-SendToTelegram.git
```

Then enable the extension in **Configuration → Extensions**. With Docker, keep the `data` and `extensions` folders in volumes, or they are lost when the container is recreated.

## Setup

1. **Create a bot.** Send `/newbot` to [@BotFather](https://t.me/BotFather) and copy the token. Keep it secret.
2. **Connect it to a chat** and get the chat ID:

   | Send to | What to do | Chat ID |
   |---|---|---|
   | Yourself | Press **Start** in your bot | `123456789` |
   | Group | Add the bot, send `/start@your_bot_name` | `-1001234567890` |
   | Public channel | Add the bot as an administrator | `@channelname` |

   For yourself or a group, open `https://api.telegram.org/bot<TOKEN>/getUpdates` and copy the `id` inside `"chat"`.
3. **Open the extension settings**, enter the token and chat ID, and click **Send test message**.
4. **Tick the feeds** to send, and **Images** where you want pictures. Save.

Only articles that arrive after this are sent.

## Getting news faster

An article is sent as soon as FreshRSS has it, so any delay comes from how often FreshRSS checks the site. Two FreshRSS settings control that:

| Setting | What it does | For faster news |
|---|---|---|
| Refresh schedule (cron) | How often FreshRSS looks for feeds that are due | Every 5 minutes, in Docker `CRON_MIN: "*/5"` |
| Refresh interval of a feed | How often that feed may be downloaded, 1 hour by default | 15 minutes, only for important feeds |

A frequent schedule alone does not add requests to sites: each feed still waits for its own interval.

## Daily Digest

[Daily Digest](https://github.com/stdAri/xExtension-DailyDigest) by stdAri is a separate, optional extension that summarizes new articles with an AI model and saves each summary in FreshRSS as an article. Tick its feed like any other, and digests are sent as soon as they are ready.

- **Images** adds up to 20 pictures from the articles in the digest, each with a link to its source.
- **Compact Daily Digest** keeps only the text, with numbers that open the original articles, and sends only the pictures of the articles it cites, without sound.

Example of a compact digest in Telegram (made-up news):

> **Technology · 2026-12-30 evening**
>
> **Key points**
> • The new release halves memory use on small servers [2]
> • Two vendors agreed on a common battery format [1] [4]

Without the compact view, a digest also contains links to your FreshRSS. Set `base_url` in the FreshRSS configuration to an address that opens on your phone.

## AI translation

Off by default. The extension can translate articles before sending them, for example English posts into Ukrainian. Articles in FreshRSS stay as they are.

1. In the settings, turn on **AI translation** and choose the language.
2. Enter the API address, key and model name of any service compatible with the OpenAI API:

   | Service | API address | Key |
   |---|---|---|
   | Google Gemini | `https://generativelanguage.googleapis.com/v1beta/openai` | yes |
   | OpenAI | `https://api.openai.com/v1` | yes |
   | OpenRouter | `https://openrouter.ai/api/v1` | yes |
   | Ollama | `http://<server>:11434/v1` | no |

3. Optionally add a fallback model, which may belong to another service. Click **Check AI settings**: each model shows whether its address, key and name are right.
4. Tick **Translate** for the feeds you need. Save.

**The title and text of these articles are sent to that service**, which may charge for it. Links, @names and code are replaced with markers first and put back afterwards.

If both models fail, the original is sent and marked "not translated". Each model has 20 seconds to answer; after 3 failures in a row it is skipped for 5 minutes. Articles already in the chosen language stay unchanged. Daily Digest is never translated: set its language in its own settings.

## Troubleshooting

| Problem | What to check |
|---|---|
| Test message fails | Token, chat ID, and that you pressed **Start** or added the bot to the chat |
| Test works, articles do not arrive | The feed is ticked and saved, automatic refresh runs, and the article is new and unread |
| A link arrives instead of a picture | Telegram could not download the picture from its site |
| An article is marked "not translated" | The FreshRSS log shows the reason for each model: `HTTP 401` wrong key, `HTTP 404` wrong address or model, `HTTP 429` limit reached, `timeout`, `links or markup lost` |
| An article arrives twice | Rare: Telegram accepted it, but its reply was lost |

Errors appear in the FreshRSS log as `Send To Telegram: retry-…`:
`0` no answer from Telegram, `401` wrong token, `403` bot blocked or removed from the chat, `429` too many messages. Delivery resumes by itself.

Unticking a feed discards its unsent messages. Changing the token or chat ID, or re-enabling the extension, discards all of them. The token, the API keys and the queue are stored in the FreshRSS `data` folder, so keep it private.

## Credits

Based on [xExtension-Telegram](https://github.com/ignimutos/xExtension-Telegram) by ignimutos. Maintained by [Wexud](https://github.com/Wexud) and released under the [Unlicense](LICENSE). Tests: `php tests/run.php`.
