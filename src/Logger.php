<?php
declare(strict_types=1);

namespace App;

/** One-line structured logs to STDERR (JSON), same shape in web and worker processes. */
final class Logger
{
    public static function log(string $level, string $message, array $context = []): void
    {
        $line = json_encode(
            ['ts' => Database::now(), 'level' => $level, 'msg' => $message] + $context,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
        fwrite(STDERR, ($line === false ? $message : $line) . "\n");
    }
}
