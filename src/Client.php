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

    public const VERSION = '0.1.0';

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
            $page = $this->call($operation, $input);
            yield from $page;
            if (count($page) < $limit) {
                return;
            }
            $input['cursor'] = $page[count($page) - 1]['id'];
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

    /** @param array<string, string> $headers */
    private function send(string $method, string $url, array $headers, ?string $body): mixed
    {
        $headers += [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => 'indrava-php/' . self::VERSION,
        ];
        for ($attempt = 0;; $attempt++) {
            $res = $this->transport->send($method, $url, $headers, $body, $this->timeout);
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
            $wait = null;
            if ($res['status'] === 429 && isset($res['headers']['retry-after']) && is_numeric($res['headers']['retry-after'])) {
                $wait = (float) $res['headers']['retry-after'];
            }
            if ($res['status'] === 429 && $attempt < $this->maxRetries) {
                ($this->sleeper)(min($wait ?? 1.0, 60.0));
                continue;
            }
            throw new IndravaException($res['status'], $decoded, $wait);
        }
    }
}
