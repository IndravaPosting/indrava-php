<?php

declare(strict_types=1);

namespace Indrava\Tests;

use Indrava\Client;
use Indrava\IndravaException;
use Indrava\Operations;
use Indrava\Transport;
use PHPUnit\Framework\TestCase;

final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $seen = [];

    /** @param list<array{status: int, headers?: array<string, string>, body: string}> $answers */
    public function __construct(private array $answers)
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeout): array
    {
        $this->seen[] = compact('method', 'url', 'headers', 'body');
        $a = array_shift($this->answers);
        return ['status' => $a['status'], 'headers' => $a['headers'] ?? [], 'body' => $a['body']];
    }
}

final class ClientTest extends TestCase
{
    private function client(FakeTransport $t, int $retries = 2, ?array &$slept = null): Client
    {
        $slept = [];
        return new Client('secret', 'https://example.test/', $retries, 5.0, $t, static function (float $s) use (&$slept): void {
            $slept[] = $s;
        });
    }

    private static function ok(mixed $v): array
    {
        return ['status' => 200, 'body' => json_encode($v)];
    }

    public function testEveryOperationHasAMethod(): void
    {
        $count = 0;
        $t = new FakeTransport([]);
        $c = $this->client($t);
        foreach ((new \ReflectionClass($c))->getProperties() as $p) {
            if (is_object($v = $p->getValue($c)) && str_starts_with($v::class, 'Indrava\\Resources\\')) {
                $count += count((new \ReflectionClass($v))->getMethods(\ReflectionMethod::IS_PUBLIC)) - 1;
            }
        }
        $this->assertSame(count(Operations::TABLE), $count);
        $this->assertGreaterThan(200, $count);
    }

    public function testBuildRequest(): void
    {
        $this->assertSame(['GET', '/posts/a%2Fb', null], Client::buildRequest('posts.get', ['id' => 'a/b']));
        [, $path] = Client::buildRequest('posts.list', ['status' => ['draft', 'failed'], 'limit' => 5]);
        $this->assertStringContainsString('status%5B%5D=draft', $path);
        $this->assertStringContainsString('limit=5', $path);
        [, , $body] = Client::buildRequest('posts.save', ['action' => 'draft', 'parts' => [['text' => 'x']], 'targets' => []]);
        $this->assertSame('draft', json_decode($body, true)['action']);
        $this->expectException(\InvalidArgumentException::class);
        Client::buildRequest('posts.get', []);
    }

    public function testUnknownOperation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Client::buildRequest('nope.nope');
    }

    public function testCallSendsBearerAndJson(): void
    {
        $t = new FakeTransport([self::ok(['id' => 'p1'])]);
        $out = $this->client($t)->posts->save(['action' => 'draft', 'parts' => [], 'targets' => []], ['idempotencyKey' => 'k1']);
        $this->assertSame(['id' => 'p1'], $out);
        $r = $t->seen[0];
        $this->assertSame('POST', $r['method']);
        $this->assertSame('https://example.test/api/v1/posts', $r['url']);
        $this->assertSame('Bearer secret', $r['headers']['Authorization']);
        $this->assertSame('k1', $r['headers']['Idempotency-Key']);
        $this->assertSame('application/json', $r['headers']['Content-Type']);
    }

    public function testErrorCarriesStatusAndBody(): void
    {
        $t = new FakeTransport([['status' => 402, 'body' => '{"code":"PLAN_LIMIT_REACHED","message":"Upgrade"}']]);
        try {
            $this->client($t)->posts->get(['id' => 'x']);
            $this->fail('expected an exception');
        } catch (IndravaException $e) {
            $this->assertSame(402, $e->status);
            $this->assertSame('PLAN_LIMIT_REACHED', $e->errorCode());
            $this->assertSame('Upgrade', $e->getMessage());
        }
    }

    public function testRetriesOn429WithRetryAfter(): void
    {
        $t = new FakeTransport([
            ['status' => 429, 'headers' => ['retry-after' => '3'], 'body' => '{}'],
            self::ok(['ok' => true]),
        ]);
        $c = $this->client($t, 2, $slept);
        $this->assertSame(['ok' => true], $c->call('info.me'));
        $this->assertSame([3.0], $slept);
        $this->assertCount(2, $t->seen);
    }

    public function testGivesUpAfterMaxRetries(): void
    {
        $t = new FakeTransport([
            ['status' => 429, 'headers' => ['retry-after' => '1'], 'body' => '{}'],
            ['status' => 429, 'headers' => ['retry-after' => '1'], 'body' => '{}'],
        ]);
        $this->expectException(IndravaException::class);
        $this->client($t, 1)->call('info.me');
    }

    public function testPagesFollowsTheCursor(): void
    {
        $t = new FakeTransport([self::ok([['id' => 'a'], ['id' => 'b']]), self::ok([['id' => 'c']])]);
        $ids = [];
        foreach ($this->client($t)->pages('posts.list', ['limit' => 2]) as $p) {
            $ids[] = $p['id'];
        }
        $this->assertSame(['a', 'b', 'c'], $ids);
        $this->assertStringContainsString('cursor=b', $t->seen[1]['url']);
    }

    public function testUploadIsMultipartOutsideTheApiPrefix(): void
    {
        $t = new FakeTransport([self::ok(['id' => 'm1'])]);
        $this->client($t)->upload('bytes', 'a"b.png', 'image/png', 'c1');
        $r = $t->seen[0];
        $this->assertSame('https://example.test/media/upload?clientId=c1', $r['url']);
        $this->assertStringStartsWith('multipart/form-data; boundary=', $r['headers']['Content-Type']);
        $this->assertStringContainsString('filename="a_b.png"', $r['body']);
    }

    public function testPagesFollowsXNextCursor(): void
    {
        $t = new FakeTransport([
            ['status' => 200, 'headers' => ['x-next-cursor' => 'n1'], 'body' => '[{"id":"a"}]'],
            self::ok([]),
        ]);
        $ids = [];
        foreach ($this->client($t)->pages('posts.list', ['limit' => 2]) as $p) {
            $ids[] = $p['id'];
        }
        $this->assertSame(['a'], $ids);
        $this->assertStringContainsString('cursor=n1', $t->seen[1]['url']);
    }

    public function testWaitUntilSettled(): void
    {
        $t = new FakeTransport([self::ok(['status' => 'scheduled']), self::ok(['status' => 'partial'])]);
        $c = $this->client($t, 2, $slept);
        $this->assertSame('partial', $c->waitUntilSettled('p1')['status']);
        $this->assertSame([2.0], $slept);
    }

    public function testMatchChannels(): void
    {
        $chs = [
            ['id' => 'c1', 'name' => 'Crossly', 'provider' => 'instagram', 'handle' => 'crosslycommerce'],
            ['id' => 'c2', 'name' => 'Crossly', 'provider' => 'tiktok', 'handle' => null],
            ['id' => 'c3', 'name' => 'Partners', 'provider' => 'discord-broadcast', 'broadcast' => true],
        ];
        $sets = [['name' => 'Launch', 'channelIds' => ['c2']]];
        $this->assertSame(['c1'], Client::matchChannels('@crosslycommerce', $chs, $sets));
        $this->assertSame(['c2'], Client::matchChannels('tiktok', $chs, $sets));
        $this->assertSame(['c2'], Client::matchChannels('launch', $chs, $sets));
        $this->assertSame(['c1', 'c2'], Client::matchChannels('all', $chs, $sets));
        $this->assertSame(['c1', 'c2', 'c3'], Client::matchChannels('all+broadcast', $chs, $sets));
        $this->assertSame(['c3'], Client::matchChannels('partners', $chs, $sets));
        $this->expectExceptionMessageMatches('/matches 2/');
        Client::matchChannels('crossly', $chs, $sets);
    }

    public function testResolveChannels(): void
    {
        $t = new FakeTransport([
            self::ok([['id' => 'c1', 'name' => 'A', 'provider' => 'x', 'handle' => 'a']]),
            self::ok([['id' => 's', 'name' => 'S', 'channelIds' => ['c1']]]),
        ]);
        $this->assertSame(['c1'], $this->client($t)->resolveChannels(['x', 'S', '@a']));
        $this->assertStringContainsString('status=active', $t->seen[0]['url']);
    }

    public function testWaitForMediaWaitsOut404(): void
    {
        $t = new FakeTransport([['status' => 404, 'body' => '{}'], self::ok(['id' => 'm1'])]);
        $this->assertSame(['id' => 'm1'], $this->client($t)->waitForMedia('m1'));
    }

    public function testImportUrl(): void
    {
        $t = new FakeTransport([self::ok(['id' => 'm1'])]);
        $this->client($t)->importUrl('https://x.test/a.png');
        $this->assertSame('https://x.test/a.png', json_decode($t->seen[0]['body'], true)['url']);
    }

    public function testUploadFileResumesAfterA409(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, 'abcdef');
        $t = new FakeTransport([
            self::ok(['id' => 'u1', 'chunkBytes' => 4, 'direct' => false]),
            ['status' => 409, 'body' => '{"offset":2}'],
            self::ok(['offset' => 6]),
            self::ok(['id' => 'm1']),
        ]);
        $sent = [];
        $out = $this->client($t)->uploadFile($path, ['onProgress' => function (array $p) use (&$sent): void {
            $sent[] = $p['sent'];
        }]);
        unlink($path);
        $this->assertSame(['id' => 'm1'], $out);
        $this->assertSame([2, 6], $sent);
        $this->assertSame('cdef', $t->seen[2]['body']);
        $this->assertSame('2', $t->seen[2]['headers']['Upload-Offset']);
        $this->assertSame('https://example.test/media/uploads/u1/complete', $t->seen[3]['url']);
    }

    public function testMissingKeyFails(): void
    {
        putenv('INDRAVA_API_KEY');
        $this->expectException(\InvalidArgumentException::class);
        new Client();
    }
}
