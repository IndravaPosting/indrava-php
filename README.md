# indrava-php

[![CI](https://github.com/IndravaPosting/indrava-php/actions/workflows/ci.yml/badge.svg)](https://github.com/IndravaPosting/indrava-php/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

The PHP client for [Indrava](https://indrava.net), the social media scheduler. It covers every operation of the
public API (701 of them, generated from [`openapi.json`](openapi.json)), needs only `ext-curl` and `ext-json`, and
runs on PHP 8.1 and newer.

## Install

```sh
composer require indrava/indrava-php
```

## Quickstart

Make an API key under **Developers** in the app, then:

```php
$client = new Indrava\Client(); // reads INDRAVA_API_KEY

foreach ($client->channels->list() as $channel) {
    echo "{$channel['id']} {$channel['name']}\n";
}

$post = $client->posts->save([
    'action' => 'schedule',
    'scheduledAt' => '2027-01-05T09:00:00Z',
    'parts' => [['text' => 'Hello from PHP']],
    'targets' => [['channelId' => 'ch_...']],
], ['idempotencyKey' => 'my-retry-safe-key']);
```

More in [`examples/`](examples): list channels, schedule a post with an uploaded image, page through posts.

## Channel words

`$client->resolveChannels($words)` (and `Client::matchChannels` for one word) turns the words the CLI's `--channel` takes into channel ids: an id,
`all` (every channel but partner/broadcast ones), `all+broadcast` (those too), a channel set's name,
a platform, an `@handle` or a channel name. A word that matches several channels, or none, is an error
listing them.

It answers only ids. When the words were anything but `all` alone, add `'includeBroadcast' => true` to the post you
create, dry-run or validate with them: the API answers 400 `broadcast_not_confirmed` to a key that
sends partner broadcast channels by id without it.

## Webhooks

Verify a delivery with the raw body, the request headers and the endpoint's signing secret. It throws
`\UnexpectedValueException` when the signature does not match or the delivery is older than 5 minutes.

```php
use Indrava\Webhook;
use Indrava\WebhookEvents;

$event = Webhook::verify(file_get_contents('php://input'), getallheaders(), getenv('INDRAVA_WEBHOOK_SECRET'));
if ($event['type'] === WebhookEvents::POST_PUBLISHED) {
    $postId = $event['data']['postId'];
}
```

`WebhookEvents` lists every event type and the shape of each event's `data`.

## How it works

- `$client->group->method([...])` for every operation; `$client->call('posts.get', ['id' => '...'])` by id.
  The input is one flat array: path parameters, query parameters and body fields together. Answers are decoded JSON arrays.
- Auth: a bearer token, an organization API key or an OAuth token. Pass it, or set `INDRAVA_API_KEY`.
  Scheduling and publishing need the `posts:publish` scope; without it a key saves drafts.
- Base URL: `new Client(baseUrl: 'https://...')` or `INDRAVA_BASE_URL`; the default is `https://api.indrava.net`.
- Errors: a non-2xx answer throws `Indrava\IndravaException` with `status`, `body`, `errorCode()`, `data()` and `retryAfter`.
- Retries: a 429 is retried up to `maxRetries` (default 2) after the `Retry-After` seconds.
- Paging: `$client->pages('posts.list', ['limit' => 100])` yields every item, following the `X-Next-Cursor` header.
- Uploads: `$client->upload($bytes, 'photo.png', 'image/png')` returns the media item; use its `id` in `mediaIds`.
- Large files: `$client->uploadFile('/path/video.mp4')` uses the resumable upload (`resume`, `onProgress`); `importUrl($url)` and `waitForMedia($id)` add a file from a public address.
- `$client->waitUntilSettled($postId)` polls until the post is published, failed or `partial`.
- Transport: curl by default. Pass `transport:` an `Indrava\Transport`, or `new Indrava\Psr18Transport($client, $requestFactory, $streamFactory)` to use any PSR-18 client.

## Development

```sh
composer install && vendor/bin/phpunit
python3 scripts/generate.py   # regenerate src/Operations.php and src/Resources.php after changing openapi.json
```

## Links

- Docs: <https://indrava.forumulate.com>
- Other SDKs and tools: <https://github.com/IndravaPosting>
- Security: see [SECURITY.md](SECURITY.md)
