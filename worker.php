<?php
declare(strict_types=1);

use App\Config;
use App\Database;
use App\Logger;
use App\Store;
use App\Worker;

require __DIR__ . '/src/autoload.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "worker.php is a CLI entrypoint\n");
    exit(1);
}

$args = array_slice($argv ?? [], 1);
$once = in_array('--once', $args, true);
$loop = in_array('--loop', $args, true);
$sleepSec = 1;
foreach ($args as $arg) {
    if (str_starts_with($arg, '--sleep=')) {
        $sleepSec = max(0, (int)substr($arg, strlen('--sleep=')));
    }
}
if (!$once && !$loop) {
    fwrite(STDERR, "Usage: php worker.php (--once | --loop [--sleep=1])\n");
    exit(2);
}

$config = Config::fromEnv();
$db = new Database($config);
if ($config->autoMigrate) {
    $db->migrate();
}
$worker = new Worker($config, new Store($db));

if ($once) {
    $result = $worker->runOnce();
    echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

$stop = false;
if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM, static function () use (&$stop): void { $stop = true; });
    pcntl_signal(SIGINT, static function () use (&$stop): void { $stop = true; });
}
Logger::log('info', 'worker loop started', ['sleep_sec' => $sleepSec]);
while (!$stop) {
    try {
        $result = $worker->runOnce();
        if (!($result['processed'] ?? false) && $sleepSec > 0) {
            sleep($sleepSec);
        }
    } catch (Throwable $e) {
        Logger::log('error', 'worker iteration failed: ' . $e->getMessage());
        sleep(max(1, $sleepSec));
    }
    if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
    }
}
Logger::log('info', 'worker loop stopped');
