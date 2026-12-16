<?php
declare(strict_types=1);

namespace App;

/**
 * Retry backoff. Default schedule mirrors the spec:
 * 5s -> 5min -> 30min -> 2h -> 5h -> 10h (6 retries, 7 attempts total).
 * Jitter (+/- jitterPercent) avoids thundering herds after an outage.
 */
final class Retry
{
    public const DEFAULT_SCHEDULE = [5, 300, 1800, 7200, 18000, 36000];

    /**
     * Delay before the next attempt, after attempt number $failedAttempt (1-based) failed.
     * $random01 must return a float in [0,1]; injectable for deterministic tests.
     */
    public static function delayForAttempt(int $failedAttempt, array $schedule, int $jitterPercent, ?callable $random01 = null): int
    {
        $base = $schedule[min(max(0, $failedAttempt - 1), count($schedule) - 1)] ?? 5;
        if ($jitterPercent <= 0) {
            return (int)$base;
        }
        $r = $random01 !== null ? (float)$random01() : random_int(0, PHP_INT_MAX) / PHP_INT_MAX;
        $factor = 1.0 + (($r * 2) - 1) * ($jitterPercent / 100);
        return max(1, (int)round($base * $factor));
    }
}
