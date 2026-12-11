<?php

declare(strict_types=1);

namespace Indrava;

/**
 * `new Client()` reads INDRAVA_API_KEY. Every operation is `$client->posts->list([...])` or
 * `$client->call('posts.list', [...])`; the input is flat: path, query and body fields together.
 */
final class Client
{
    use Resources\Groups;

    public const VERSION = '0.2.6';

    private readonly string $apiKey;
    private readonly string $baseUrl;
    private readonly Transport $transport;
    /** @var callable(float): void */
    private $sleeper;

    /**
     * @param string|null $apiKey an API key or OAuth access token; default: the INDRAVA_API_KEY environment variable
     * @param string|null $baseUrl the API origin without /api/v1; default: INDRAVA_BASE_URL, else https://api.indrava.net
     * @param callable(float): void|null $sleeper replaces sleep between retries (tests)
     */
    public function __construct(
        ?string $apiKey = null,
        ?string $baseUrl = null,
        private readonly int $maxRetries = 2,
        private readonly float $timeout = 30.0,
        ?Transport $transport = null,
        ?callable $sleeper = null,
    ) {
        $key = $apiKey ?? (getenv('INDRAVA_API_KEY') ?: '');
        if ($key === '') {
            throw new \InvalidArgumentException('No API key: pass one or set INDRAVA_API_KEY');
        }
        $this->apiKey = $key;
        $this->baseUrl = rtrim($baseUrl ?? (getenv('INDRAVA_BASE_URL') ?: 'https://api.indrava.net'), '/');
        $this->transport = $transport ?? new CurlTransport();
        $this->sleeper = $sleeper ?? static function (float $s): void {
            usleep((int) ($s * 1_000_000));
        };
        $this->initGroups();
    }

    /**
     * The HTTP request of an operation: method, path under /api/v1 (with its query string) and the JSON body or null.
     *
     * @param array<string, mixed> $input
     * @return array{0: string, 1: string, 2: ?string}
     */
    public static function buildRequest(string $operation, array $input = []): array
    {
        $op = Operations::TABLE[$operation] ?? throw new \InvalidArgumentException("Unknown operation: $operation");
        [$method, $path, $queryNames] = $op;
        $path = preg_replace_callback('/\{(\w+)\}/', static function (array $m) use (&$input, $operation): string {
            $v = $input[$m[1]] ?? null;
            unset($input[$m[1]]);
            if ($v === null || $v === '') {
                throw new \InvalidArgumentException("$operation needs {$m[1]}");
            }
            return rawurlencode((string) $v);
        }, $path);
        $pairs = [];
        $body = [];
        foreach ($input as $name => $value) {
            if (in_array($name, $queryNames, true)) {
                self::query($pairs, (string) $name, $value);
            } elseif ($value !== null) {
                $body[$name] = $value;
            }
        }
        if ($pairs) {
            $path .= '?' . implode('&', $pairs);
        }
        $json = $method !== 'GET' && $body ? json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : null;
        return [$method, $path, $json];
    }

    /** `a[]=1&b[c]=2`: the bracket form the API reads arrays and objects from. */
    private static function query(array &$pairs, string $name, mixed $value): void
    {
        if ($value === null) {
            return;
        }
        if (is_array($value)) {
            foreach ($value as $k => $item) {
                self::query($pairs, array_is_list($value) ? "{$name}[]" : "{$name}[{$k}]", $item);
            }
            return;
        }
        $text = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        $pairs[] = rawurlencode($name) . '=' . rawurlencode($text);
    }

    /**
     * Calls an operation by its id and returns the decoded JSON (null for an empty answer).
     *
     * @param array<string, mixed> $input
     * @param array{headers?: array<string, string>, idempotencyKey?: string} $options
     * @throws IndravaException on a non-2xx answer
     */
    public function call(string $operation, array $input = [], array $options = []): mixed
    {
        [$method, $path, $body] = self::buildRequest($operation, $input);
        $headers = $options['headers'] ?? [];
        if (isset($options['idempotencyKey'])) {
            $headers['Idempotency-Key'] = $options['idempotencyKey'];
        }
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        return $this->send($method, $this->baseUrl . '/api/v1' . $path, $headers, $body);
    }

    /**
     * Every item of a list that pages with `cursor` (`posts.list`, `media.list`), page after page.
     *
     * @param array<string, mixed> $input
     * @return \Generator<int, mixed>
     */
    public function pages(string $operation, array $input = []): \Generator
    {
        $limit = $input['limit'] ?? 100;
        $input['limit'] = $limit;
        while (true) {
            [$method, $path] = self::buildRequest($operation, $input);
            $res = $this->exchange($method, $this->baseUrl . '/api/v1' . $path, [], null);
            $page = $this->decode($res);
            yield from $page;
            // the server says where the next page starts; an older one only fills the page
            $next = $res['headers']['x-next-cursor'] ?? '';
            if ($next !== '') {
                $input['cursor'] = $next;
            } elseif (count($page) < $limit) {
                return;
            } else {
                $input['cursor'] = $page[count($page) - 1]['id'];
            }
        }
    }

    /** Adds a file to the media library; the answer's `id` goes into a post part's `mediaIds`. */
    public function upload(string $content, string $name, string $contentType = 'application/octet-stream', ?string $clientId = null): mixed
    {
        $boundary = bin2hex(random_bytes(16));
        $safe = str_replace(['"', "\r", "\n"], '_', $name);
        $body = "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"$safe\"\r\nContent-Type: $contentType\r\n\r\n$content\r\n--$boundary--\r\n";
        // outside /api/v1: the one route that takes a file instead of JSON
        $query = $clientId !== null ? '?clientId=' . rawurlencode($clientId) : '';
        return $this->send('POST', $this->baseUrl . '/media/upload' . $query, ['Content-Type' => "multipart/form-data; boundary=$boundary"], $body);
    }

    /**
     * Adds a file of any size through the resumable upload, piece by piece (straight to the storage
     * where the server offers it), going on from where it stopped after a dropped connection.
     * `resume`: the `uploadId` of an upload started earlier (`onProgress` receives it).
     *
     * @param array{name?: string, clientId?: string, resume?: string, onProgress?: callable(array{uploadId: string, sent: int, size: int}): void} $options
     */
    public function uploadFile(string $path, array $options = []): mixed
    {
        $size = filesize($path);
        $file = fopen($path, 'rb');
        if ($size === false || $file === false) {
            throw new \InvalidArgumentException("Cannot read $path");
        }
        try {
            $base = $this->baseUrl . '/media/uploads';
            $json = ['Content-Type' => 'application/json'];
            if (isset($options['resume'])) {
                $id = $options['resume'];
                $offset = $this->send('GET', "$base/$id", [], null)['offset'];
                $chunk = 16 * 1024 * 1024;
                // a piece is 16 MB on every server so far; `direct` is found out by asking for a piece address
                $probe = $this->exchange('GET', "$base/$id/part?offset=$offset", [], null);
                $direct = $probe['status'] >= 200 && $probe['status'] < 300;
            } else {
                $made = $this->send('POST', $base, $json, json_encode(array_filter([
                    'name' => $options['name'] ?? basename($path),
                    'size' => $size,
                    'clientId' => $options['clientId'] ?? null,
                ], static fn ($v) => $v !== null), JSON_THROW_ON_ERROR));
                [$id, $chunk, $direct, $offset] = [$made['id'], $made['chunkBytes'], $made['direct'], 0];
            }
            $failures = 0;
            while ($offset < $size) {
                fseek($file, $offset);
                $piece = (string) fread($file, $chunk);
                try {
                    if ($direct) {
                        $url = $this->send('GET', "$base/$id/part?offset=$offset", [], null)['url'];
                        // a presigned address: our bearer must not go to the store
                        $put = $this->transport->send('PUT', $url, [], $piece, $this->timeout);
                        if ($put['status'] < 200 || $put['status'] >= 300) {
                            throw new IndravaException($put['status'], ['message' => 'The storage refused a piece']);
                        }
                        $offset += strlen($piece);
                    } else {
                        $res = $this->exchange('PATCH', "$base/$id", [
                            'Upload-Offset' => (string) $offset,
                            'Content-Type' => 'application/offset+octet-stream',
                        ], $piece);
                        // 409: the server has more or less than we thought; it says how much
                        $body = $res['status'] === 409 ? json_decode($res['body'], true) : $this->decode($res);
                        $offset = $body['offset'] ?? $offset;
                    }
                    $failures = 0;
                } catch (\Throwable $e) {
                    if (($e instanceof IndravaException && $e->status < 500 && $e->status !== 429) || ++$failures > 5) {
                        throw $e;
                    }
                    ($this->sleeper)(2 ** $failures);
                    // where the server is now: a piece that arrived before the line dropped is not sent again
                    $offset = $this->send('GET', "$base/$id", [], null)['offset'];
                }
                if (isset($options['onProgress'])) {
                    ($options['onProgress'])(['uploadId' => $id, 'sent' => $offset, 'size' => $size]);
                }
            }
            return $this->send('POST', "$base/$id/complete", [], null);
        } finally {
            fclose($file);
        }
    }

    /**
     * Adds a file from a public address (`POST /media/import`).
     *
     * @param array<string, mixed> $options
     */
    public function importUrl(string $url, array $options = []): mixed
    {
        return $this->call('media.importUrl', ['url' => $url] + $options);
    }

    /** The file once the library has it: waits while `GET /media/{id}` answers 404. */
    public function waitForMedia(string $id, float $timeout = 600.0, float $interval = 2.0): mixed
    {
        return $this->waitFor("media $id", function () use ($id): mixed {
            try {
                return $this->call('media.get', ['id' => $id]);
            } catch (IndravaException $e) {
                if ($e->status === 404) {
                    return null;
                }
                throw $e;
            }
        }, $timeout, $interval);
    }

    /**
     * The post once every channel is done: published, failed, partly published, or a draft again after
     * its `mediaAsync` files failed. Polls `GET /posts/{id}` with a growing pause (seconds).
     *
     * @throws \RuntimeException when `timeout` passes first
     */
    public function waitUntilSettled(string $postId, float $timeout = 600.0, float $interval = 2.0): mixed
    {
        return $this->waitFor("post $postId", function () use ($postId): mixed {
            $p = $this->call('posts.get', ['id' => $postId]);
            $settled = in_array($p['status'] ?? null, ['published', 'failed', 'partial'], true)
                || (($p['status'] ?? null) === 'draft' && !empty($p['draftProblem']));
            return $settled ? $p : null;
        }, $timeout, $interval);
    }

    /**
     * Channel ids for one word as the CLI's `--channel` takes it: an id, `all` (every channel but
     * partner/broadcast ones), `all+broadcast` (those too), a channel set's name
     * (all its channels), or one channel by platform (`instagram`), `@handle` or name.
     *
     * @param list<array<string, mixed>> $channels
     * @param list<array<string, mixed>> $sets
     * @return list<string>
     * @throws \InvalidArgumentException when the word matches several channels (or none), listing them
     */
    public static function matchChannels(string $word, array $channels, array $sets): array
    {
        $same = static fn (mixed $a, string $b): bool => is_string($a) && $a !== ''
            && strtolower(preg_replace('/^@/', '', $a)) === strtolower(preg_replace('/^@/', '', $b));
        // a broadcast channel fans out to partners: only "all+broadcast" or its own name sends there
        if ($word === 'all') {
            return array_values(array_map(
                static fn (array $c): string => $c['id'],
                array_filter($channels, static fn (array $c): bool => empty($c['broadcast'])),
            ));
        }
        if ($word === 'all+broadcast') {
            return array_map(static fn (array $c): string => $c['id'], $channels);
        }
        foreach ($channels as $c) {
            if ($c['id'] === $word) {
                return [$word];
            }
        }
        foreach ($sets as $x) {
            if ($same($x['name'] ?? null, $word)) {
                return $x['channelIds'];
            }
        }
        $pick = static fn (callable $ok): array => array_values(array_filter($channels, $ok));
        if (str_starts_with($word, '@')) {
            $found = $pick(static fn (array $c): bool => $same($c['handle'] ?? null, $word));
        } else {
            $found = $pick(static fn (array $c): bool => ($c['provider'] ?? null) === $word)
                ?: $pick(static fn (array $c): bool => $same($c['name'] ?? null, $word) || $same($c['handle'] ?? null, $word));
        }
        if (count($found) === 1) {
            return [$found[0]['id']];
        }
        if (!$found) {
            throw new \InvalidArgumentException("No channel matches \"$word\"");
        }
        $listed = implode(', ', array_map(static fn (array $c): string => "{$c['id']} ({$c['provider']} {$c['name']})", $found));
        throw new \InvalidArgumentException("\"$word\" matches " . count($found) . " channels: $listed");
    }

    /**
     * Channel ids for words as `matchChannels` takes them, without duplicates.
     * Only ids come back: when the words were anything but `all` alone, add `'includeBroadcast' => true`
     * to the post, or the API answers 400 `broadcast_not_confirmed` for a partner channel.
     *
     * @param list<string> $words
     * @return list<string>
     */
    public function resolveChannels(array $words): array
    {
        $channels = $this->call('channels.list', ['status' => 'active']);
        try {
            $sets = $this->call('channelSets.list');
        } catch (IndravaException) {
            $sets = [];
        }
        $ids = [];
        foreach ($words as $w) {
            array_push($ids, ...self::matchChannels($w, $channels, $sets));
        }
        return array_values(array_unique($ids));
    }

    private function waitFor(string $what, callable $poll, float $timeout, float $wait): mixed
    {
        $until = microtime(true) + $timeout;
        for (;; $wait = min($wait * 1.5, 30.0)) {
            $found = $poll();
            if ($found !== null) {
                return $found;
            }
            if (microtime(true) + $wait > $until) {
                throw new \RuntimeException("Timed out waiting for $what");
            }
            ($this->sleeper)($wait);
        }
    }

    /** @param array<string, string> $headers */
    private function send(string $method, string $url, array $headers, ?string $body): mixed
    {
        return $this->decode($this->exchange($method, $url, $headers, $body));
    }

    /**
     * Sends with the bearer, retrying a 429 after its `Retry-After`.
     *
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function exchange(string $method, string $url, array $headers, ?string $body): array
    {
        $headers += [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'indrava-php/' . self::VERSION,
        ];
        for ($attempt = 0;; $attempt++) {
            $res = $this->transport->send($method, $url, $headers, $body, $this->timeout);
            $wait = $res['headers']['retry-after'] ?? null;
            if ($res['status'] !== 429 || $attempt >= $this->maxRetries) {
                return $res;
            }
            ($this->sleeper)(min(is_numeric($wait) ? (float) $wait : 1.0, 60.0));
        }
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $res */
    private function decode(array $res): mixed
    {
        $decoded = null;
        if ($res['body'] !== '') {
            try {
                $decoded = json_decode($res['body'], true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $decoded = ['message' => substr($res['body'], 0, 500)];
            }
        }
        if ($res['status'] >= 200 && $res['status'] < 300) {
            return $decoded;
        }
        $wait = $res['headers']['retry-after'] ?? null;
        throw new IndravaException($res['status'], $decoded, $res['status'] === 429 && is_numeric($wait) ? (float) $wait : null);
    }
}
