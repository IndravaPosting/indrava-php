<?php

declare(strict_types=1);

namespace Indrava;

/** Verifies a webhook delivery (Standard Webhooks signature, sent by Indrava). */
final class Webhook
{
    /**
     * Checks the signature and age of a delivery and returns the decoded event.
     *
     * @param string $rawBody the request body exactly as received
     * @param array<string, string|list<string>> $headers request headers (any case; PSR-7 `getHeaders()` works)
     * @param string $secret the endpoint's signing secret (`whsec_...`)
     * @param int $tolerance seconds a delivery's timestamp may differ from now
     * @param int|null $now unix time to check against (tests); defaults to time()
     * @return array{id: string, type: string, timestamp: string, organization_id: string, data: array<string, mixed>}
     *         `data` has the shape WebhookEvents names for `type`
     * @throws \UnexpectedValueException when the delivery is not authentic or too old
     */
    public static function verify(string $rawBody, array $headers, string $secret, int $tolerance = 300, ?int $now = null): array
    {
        $h = [];
        foreach ($headers as $k => $v) {
            $h[strtolower((string) $k)] = is_array($v) ? implode(',', $v) : (string) $v;
        }
        $id = $h['webhook-id'] ?? '';
        $ts = $h['webhook-timestamp'] ?? '';
        $sigs = $h['webhook-signature'] ?? '';
        if ($id === '' || $sigs === '' || !ctype_digit($ts)) {
            throw new \UnexpectedValueException('Missing or malformed webhook headers');
        }
        if (abs(($now ?? time()) - (int) $ts) > $tolerance) {
            throw new \UnexpectedValueException('Webhook timestamp is outside the tolerance');
        }
        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);
        if ($key === false) {
            throw new \UnexpectedValueException('The webhook secret is not valid base64');
        }
        $expected = hash_hmac('sha256', "$id.$ts.$rawBody", $key, true);
        foreach (explode(' ', $sigs) as $sig) {
            [$version, $value] = array_pad(explode(',', $sig, 2), 2, '');
            $given = base64_decode($value, true);
            if ($version === 'v1' && $given !== false && hash_equals($expected, $given)) {
                $event = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($event)) {
                    throw new \UnexpectedValueException('The webhook body is not a JSON object');
                }
                return $event;
            }
        }
        throw new \UnexpectedValueException('No webhook signature matches');
    }
}
