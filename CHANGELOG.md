# Changelog

## 0.2.3 (2026-12-11)

- Channel post templates: `GET`/`PUT`/`DELETE /channels/{channelId}/template`.
- `copy` on posts (create, dry run, validate, get, list): stored copy variants.
- `standard.firstCommentPin` (pin the first comment, reported `not_supported` per platform) and
  `shortenToFit`; target setting `inboxCaption` (TikTok inbox uploads).
- Link domains: `POST /links/domains/{host}/dns/cloudflare` sets the DNS records, `GET /dns/domain-connect` links to a Domain Connect flow;
  the setup snippets changed (visitor IP and country forwarded).
- 694 operations (was 689).
- `Client::matchChannels($word, $channels, $sets)` and `$client->resolveChannels($words)`: channel ids for the words the CLI's
  `--channel` takes (an id, `all`, a channel set's name, a platform, `@handle` or name); a word
  that matches several channels, or none, is an error listing them.

## 0.2.2 (2026-12-11)

- Typed webhook events: `WebhookEvents` names every event type (`WebhookEvents::POST_PUBLISHED`, `ALL`)
  and documents each event's `data` as a PHPStan/Psalm array shape (`@phpstan-import-type`).
- `Webhook::verify($rawBody, $headers, $secret)`: checks the signature and age of a delivery and returns the event.

## 0.2.1

- `GET /links/domains/{host}/setup`: the setup snippets for a short-link domain (proxy or redirect).
- Link domains take and answer `pathPrefix` and `mode` (short links on a path of your own domain).
- `firstCommentDelayMinutes`: post the first comment a set number of minutes after the post.
- Preview parts carry `kind` (post, comment or reply).
- Channels answer `expiresAt` and `statusReason`; the API sends a `channel.expiring` webhook
  before a channel's access runs out.
- `GET /channels/{channelId}/options/{field}`: live options for a provider field.
- 689 operations (was 686).

## 0.2.0

- Every operation of the live API: 686 (was 270).
- `uploadFile` (resumable upload of any size, `resume`, `onProgress`), `importUrl`, `waitForMedia`, `waitUntilSettled`.
- `pages` follows the `X-Next-Cursor` header the server sends.
- `INSUFFICIENT_SCOPE` (403) names the missing scope in `IndravaException::data()['required']`.
- Breaking: `limits.channel` answers `{ limits, credits }` instead of a bare array.
- Post statuses now include `partial` and `media_pending`; short links are opt-in
  (`standard.links.shorten`, a target's `settings.links.shorten`, or `links.updateSettings`).

## 0.1.0

- Initial release: a client for every operation in the Indrava public API, generated from `openapi.json`.
- Bearer API keys (`INDRAVA_API_KEY`), overridable base URL, retries on 429 that honour `Retry-After`.
- Cursor paging helper and media upload helper.
