<?php

declare(strict_types=1);

namespace Indrava\Tests;

use Indrava\Webhook;
use Indrava\WebhookEvents;
use PHPUnit\Framework\TestCase;

final class WebhookTest extends TestCase
{
    private const SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    private const BODY = '{"test": 2432232314}';
    private const SIG = 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';

    private static function headers(string $sig = self::SIG): array
    {
        return ['Webhook-Id' => 'msg_p5jXN8AQM9LWM0D4loKWxJek', 'webhook-timestamp' => ['1614265330'], 'webhook-signature' => $sig];
    }

    public function testValid(): void
    {
        $this->assertSame(['test' => 2432232314], Webhook::verify(self::BODY, self::headers(), self::SECRET, 300, 1614265330));
    }

    public function testSecondSignatureInList(): void
    {
        $this->assertSame(['test' => 2432232314], Webhook::verify(self::BODY, self::headers('v1,AAAA ' . self::SIG), self::SECRET, 300, 1614265330));
    }

    public function testWrongBody(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Webhook::verify('{"test": 2432232315}', self::headers(), self::SECRET, 300, 1614265330);
    }

    public function testStale(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Webhook::verify(self::BODY, self::headers(), self::SECRET, 300, 1614265330 + 301);
    }

    public function testMissingHeader(): void
    {
        $h = self::headers();
        unset($h['webhook-signature']);
        $this->expectException(\UnexpectedValueException::class);
        Webhook::verify(self::BODY, $h, self::SECRET, 300, 1614265330);
    }

    public function testEventTypes(): void
    {
        $this->assertCount(44, WebhookEvents::ALL);
        $this->assertSame('post.published', WebhookEvents::POST_PUBLISHED);
    }
}
