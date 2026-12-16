<?php
declare(strict_types=1);

namespace App;

/**
 * Webhook signature: hex HMAC-SHA256 over "{timestamp}.{rawBody}".
 * Sent as `X-Signature: v1=<hex>` plus `X-Timestamp: <unix>`.
 */
final class Hmac
{
    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return 'v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public static function verify(string $secret, int $timestamp, string $body, string $signature): bool
    {
        return hash_equals(self::sign($secret, $timestamp, $body), $signature);
    }
}
