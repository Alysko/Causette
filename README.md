# Causette

[![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-777BB4?logo=php&logoColor=white)](docs/install.md)
[![JavaScript](https://img.shields.io/badge/JavaScript-browser-F7DF1E?logo=javascript&logoColor=black)](public_html/assets/js)
[![Tailwind CSS 3.4](https://img.shields.io/badge/Tailwind_CSS-3.4-0891B2?logo=tailwindcss&logoColor=white)](docs/frontend-assets.md)
[![MySQL and MariaDB](https://img.shields.io/badge/Database-MySQL%20%2F%20MariaDB-4479A1?logo=mysql&logoColor=white)](docs/install.md)
[![Apache](https://img.shields.io/badge/Web_server-Apache-D22128?logo=apache&logoColor=white)](docs/install.md)

[![Node.js](https://img.shields.io/badge/Development-Node.js-43853D?logo=nodedotjs&logoColor=white)](#development-checks)
[![Playwright](https://img.shields.io/badge/Browser_tests-Playwright-2EAD33)](docs/frontend-assets.md)
[![OpenAI Codex](https://img.shields.io/badge/Development_assistant-OpenAI_Codex-18181B)](https://openai.com/codex/)
[![GitHub Actions verification](https://github.com/Alysko/Causette/actions/workflows/verification.yml/badge.svg?branch=main)](https://github.com/Alysko/Causette/actions/workflows/verification.yml)

[Lire en français](README.fr.md)

**Settings → Help** offers an illustrated guide in [English](public_html/assets/help/user-guide.html) and [French](public_html/assets/help/user-guide-fr.html), alongside guided tours of the interface, calls, and Documents when enabled.

Causette gives groups a place to talk, share files, and store documents on a standard web hosting plan. You can install it yourself using a browser and your hosting panel. It supports direct and group conversations, posts, polls, and browser-based voice and video calls with screen sharing.

## What's new in Causette 2

- **Find and switch conversations faster.** Press `Ctrl+K` or `Command+K` to find a conversation by name or number. Add up to eight conversations to Favorites, group unread chats at the top of the sidebar, or use **Mark as unread** from a conversation's menu to come back to it later.
- **Keep replies in threads.** Open a thread from a message, edit or delete your replies, and share files or react to replies in the thread panel. In groups, new replies are marked unread on messages you wrote and threads you have replied to. Use **Followed threads** in the sidebar to return to the threads you follow. In-app notifications and optional Web Push can open the reply that prompted the notification.
- **Search and save messages.** Search messages and thread replies with `from:`, `in:`, `before:`, `after:` and `on:` filters. Results link to the matching message or reply. Saved messages are private to the account and remain subject to conversation access.
- **Pick up a draft on another browser.** The main composer saves unsent text per account and conversation. If two browsers change the same draft, you can choose which text to keep. Messages appear immediately in the timeline while the server confirms the send.
- **Share files in Documents.** The optional library provides shared folders, name and format filters, previews, downloads and file expiration. Give a shared document a display name and keep its original filename for downloads. Group document lists link back to the original message. Deleting a folder returns its files to the root.
- **See upload progress and expand videos.** The conversation composer shows transfer progress and server processing for attachment batches, including drag and drop. Videos start compact and offer a wide view, native fullscreen and download. MP4, WebM and MKV can be enabled in settings. Playback depends on the browser and the file's codecs.
- **Draw a name or choice in chat.** Use `/random red, blue` or, in a group, `/random members` to pick a current member. The result appears as a regular message.
- **Customize the interface.** Follow the device theme or choose a theme yourself. Adjust message spacing, conversation width, attachment thumbnails and unread display. Routine settings save as you edit them. The interface, notifications and account emails support English and French, with translation catalogs available for Poedit.

The [Causette 2 feature inventory](docs/v2-feature-coverage.md) describes the scope of each feature. See the [functional coverage](docs/functional-coverage.md) and [security verification record](docs/security-verification.md) for the checks and open work.

## Hosting

Causette targets shared hosting with Apache, PHP and MySQL. Install, update and restore it with a browser, the hosting panel, a database manager and file transfer.

Serve `public_html/` over HTTPS. Keep `storage/` next to it, outside the document root, without an Apache alias. The app serves attachments, avatars and emoji. Use a database account scoped to Causette's database.

Causette requires PHP 8.4 or later. CI checks PHP 8.4, 8.5 and 8.6. Use a verified validation ZIP and rehearse installation and updates on a separate site before deploying. The ZIP includes built assets, runtime dependencies, file hashes and a dependency inventory.

Causette `2.4.0` uses database schema `1.0.17`. Check the database privileges required for your current schema before opening `/update`. [Update to schema 1.0.17](docs/maintenance.md#update-to-schema-1017-and-configure-link-previews)

[Installation and setup recovery](docs/install.md) · [Import an upstream backup](docs/import.md) · [Backup, update and restore](docs/maintenance.md)

## Development checks

Run these source checks in a Git checkout with PHP and Node.js installed.

```sh
node scripts/check-syntax.mjs
node --test tests/source-distribution.test.mjs
```

If `php` is missing from `PATH`, set `CAUSETTE_PHP` to the PHP executable. Use separate integration tests for installation, upgrades and browser workflows.

To translate Causette with Poedit, see the [translation contributor guide](docs/localization.md#contribute-a-translation).

## License and upstream

Causette is a hardened fork of [Prologue v1.0.1](https://github.com/michaelstaake/Prologue) by Michael Staake and contributors. Version 2 substantially expands the fork with message threads, shared documents, and drafts that sync across browsers. See [LICENSE](LICENSE) for the GPL terms, the source notices for component credits and the [branding record](docs/branding.md) for compatibility references.
