<?php
declare(strict_types=1);

/**
 * Unit + integration tests, no PHPUnit dependency.
 * Run:  php tests/run_tests.php
 * Needs pdo_sqlite (PHP ships it in most distro packages; in Docker use the app image).
 * Override the php binary for child processes with PHP_WRAPPER=/path/to/php-wrapper
 * and/or PHP_EXTRA_ARGS="-d extension=... -d extension=..." when extensions are side-loaded.
 */

require dirname(__DIR__) . '/src/autoload.php';

use App\App;
use App\Config;
use App\Database;
use App\Hmac;
use App\Metrics;
use App\Retry;
use App\Ssrf;
use App\Store;

$pass = 0;
$fail = 0;
$failures = [];
function check(bool $cond, string $name, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($cond) {
        $pass++;
        echo "  ok   {$name}\n";
    } else {
        $fail++;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "  FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

// ---------------- Unit: HMAC ----------------
echo "HMAC\n";
check(
    Hmac::sign('test-secret-123', 1700000000, '{"a":1}') === 'v1=f65338b4c0e9d0a51e946c500cfc42121485973e30ef0b6208ca34788a61133a',
    'sign matches known vector',
);
check(Hmac::verify('secret', 0, '', Hmac::sign('secret', 0, '')), 'verify accepts own signature');
check(!Hmac::verify('secret', 0, 'tampered', Hmac::sign('secret', 0, '')), 'verify rejects tampered body');

// ---------------- Unit: Retry ----------------
echo "Retry backoff\n";
$expected = [5, 300, 1800, 7200, 18000, 36000];
foreach ($expected as $i => $secs) {
    check(Retry::delayForAttempt($i + 1, Retry::DEFAULT_SCHEDULE, 0) === $secs, "delay after attempt " . ($i + 1) . " = {$secs}s");
}
check(Retry::delayForAttempt(99, Retry::DEFAULT_SCHEDULE, 0) === 36000, 'delay clamps to last schedule entry');
check(Retry::delayForAttempt(1, [100], 20, fn() => 0.0) === 80, 'jitter low bound (-20%)');
check(Retry::delayForAttempt(1, [100], 20, fn() => 1.0) === 120, 'jitter high bound (+20%)');

// ---------------- Unit: SSRF ----------------
echo "SSRF guard\n";
foreach (['127.0.0.1', '10.0.0.5', '172.16.0.1', '192.168.1.1', '169.254.169.254', '0.0.0.0', '::1', 'fd00::1', 'fe80::1'] as $ip) {
    check(Ssrf::isPrivateOrReserved($ip), "blocks {$ip}");
}
foreach (['8.8.8.8', '1.1.1.1', '2606:4700:4700::1111'] as $ip) {
    check(!Ssrf::isPrivateOrReserved($ip), "allows {$ip}");
}
try {
    Ssrf::assertUrlAllowed('http://169.254.169.254/latest/meta-data', false);
    check(false, 'assertUrlAllowed rejects cloud metadata URL');
} catch (InvalidArgumentException) {
    check(true, 'assertUrlAllowed rejects cloud metadata URL');
}
try {
    Ssrf::assertUrlAllowed('http://8.8.8.8/hook', false);
    check(true, 'assertUrlAllowed accepts public IP literal');
} catch (Throwable $e) {
    check(false, 'assertUrlAllowed accepts public IP literal', $e->getMessage());
}

// ---------------- Unit: Metrics histogram ----------------
echo "Metrics histogram\n";
$rendered = Metrics::render([
    'events_total' => 3, 'attempts_by_status' => ['delivered' => 2, 'failed' => 1],
    'delivered_total' => 2, 'failed_total' => 1, 'pending_gauge' => 0,
    'dlq_pending' => 0, 'dlq_total' => 0, 'endpoints_active' => 1,
    'latency_count' => 3, 'latency_sum_ms' => 30.0,
    'latency_bucket_counts' => [0, 1, 1, 2, 2, 3, 3, 3, 3, 3, 3],
]);
check(str_contains($rendered, '# TYPE webhook_delivery_duration_seconds histogram')
    && str_contains($rendered, 'webhook_delivery_duration_seconds_bucket{le="0.01"} 1')
    && str_contains($rendered, 'webhook_delivery_duration_seconds_bucket{le="0.25"} 3')
    && str_contains($rendered, 'webhook_delivery_duration_seconds_bucket{le="+Inf"} 3'),
    'histogram buckets cumulative, +Inf == count');

// ---------------- Unit: App auth (no HTTP server) ----------------
echo "App auth\n";
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "SKIP integration: pdo_sqlite driver missing. Install php-sqlite3 (or run in Docker) and re-run.\n";
    echo "Result: {$pass} passed, {$fail} failed (integration skipped)\n";
    exit($fail > 0 ? 1 : 2);
}
$unitDir = sys_get_temp_dir() . '/rusthook-unit-' . getmypid();
mkdir($unitDir, 0775, true);
$unitConfig = new Config(dsn: 'sqlite:' . $unitDir . '/unit.sqlite', dbUser: null, dbPass: null, apiKey: 'topsecret');
$unitDb = new Database($unitConfig);
$unitDb->migrate();
$unitApp = new App($unitConfig, $unitDb, new Store($unitDb));
$r = $unitApp->handle('GET', '/endpoints', []);
check($r['status'] === 401, 'missing API key -> 401');
$r = $unitApp->handle('GET', '/endpoints', ['authorization' => 'Bearer topsecret']);
check($r['status'] === 200, 'valid Bearer key -> 200');
$r = $unitApp->handle('GET', '/health', []);
check($r['status'] === 200, '/health is open');

// ---------------- Integration: real servers + worker ----------------
echo "Integration (php -S app + mock receiver + worker --once)\n";

function phpCommand(array $args): array
{
    $base = [];
    $wrapper = getenv('PHP_WRAPPER') ?: '';
    if ($wrapper !== '') {
        $base = [$wrapper];
    } else {
        $base = [PHP_BINARY];
        $extra = getenv('PHP_EXTRA_ARGS') ?: '';
        if ($extra !== '') {
            $base = array_merge($base, array_filter(explode(' ', $extra)));
        }
    }
    return array_merge($base, $args);
}

function freePort(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException("freePort: {$errstr}");
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    return (int)substr($name, strrpos($name, ':') + 1);
}

function waitForPort(int $port, string $label): bool
{
    $deadline = time() + 15;
    while (time() < $deadline) {
        $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.5);
        if ($fp !== false) {
            fclose($fp);
            return true;
        }
        usleep(150_000);
    }
    fwrite(STDERR, "Timed out waiting for {$label} on port {$port}\n");
    return false;
}

/** @return array{0:int,1:string,2:string} [status, body, rawHeaders] */
function httpRequest(string $method, string $url, ?array $json = null, array $headers = [], float $timeout = 10.0): array
{
    $lines = '';
    foreach ($headers as $k => $v) {
        $lines .= $k . ': ' . $v . "\r\n";
    }
    $opts = ['http' => [
        'method' => $method,
        'header' => $lines,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => $timeout,
    ]];
    if ($json !== null) {
        $opts['http']['content'] = json_encode($json);
        $opts['http']['header'] .= "Content-Type: application/json\r\n";
    }
    $body = @file_get_contents($url, false, stream_context_create($opts));
    $rawHeaders = implode("\n", $http_response_header ?? []);
    $status = 0;
    if (preg_match('#^HTTP/\S+\s+(\d+)#m', $rawHeaders, $m)) {
        $status = (int)$m[1];
    }
    return [$status, $body === false ? '' : $body, $rawHeaders];
}

function decodeJson(string $body): array
{
    $d = json_decode($body, true);
    return is_array($d) ? $d : [];
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/rusthook-it-' . getmypid();
mkdir($tmp, 0775, true);
$dbFile = $tmp . '/test.sqlite';
$mockLog = $tmp . '/mock.log';
$mockControl = $tmp . '/control.txt';
file_put_contents($mockControl, 'ok');
file_put_contents($mockLog, '');

$appPort = freePort();
$mockPort = freePort();
$appEnv = array_merge(getenv() ?: [], [
    'DB_DSN' => 'sqlite:' . $dbFile,
    'API_KEY' => '',
    'ALLOW_PRIVATE_URLS' => '1',
    'JITTER_PERCENT' => '0',
    'RETRY_SCHEDULE' => '1,2',
    'MAX_ATTEMPTS' => '3',
    'REQUEST_TIMEOUT_SEC' => '5',
]);
$mockEnv = array_merge(getenv() ?: [], [
    'MOCK_LOG' => $mockLog,
    'MOCK_CONTROL' => $mockControl,
]);

$appLog = fopen($tmp . '/app.log', 'a');
$mockLogFh = fopen($tmp . '/mock-server.log', 'a');
$appProc = proc_open(
    phpCommand(['-S', '127.0.0.1:' . $appPort, '-t', $root . '/public', $root . '/public/index.php']),
    [['pipe', 'r'], $appLog, $appLog],
    $appPipes,
    $root,
    $appEnv,
);
$mockProc = proc_open(
    phpCommand(['-S', '127.0.0.1:' . $mockPort, $root . '/tests/mock_receiver.php']),
    [['pipe', 'r'], $mockLogFh, $mockLogFh],
    $mockPipes,
    $root,
    $mockEnv,
);

$runWorkerOnce = function () use ($root, $appEnv): array {
    $proc = proc_open(phpCommand([$root . '/worker.php', '--once']), [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root, $appEnv);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $decoded = json_decode(trim((string)$out), true);
    $combined = trim((string)$out) . ($err ? ' STDERR: ' . trim((string)$err) : '');
    return ['exit' => $code, 'stdout' => $combined, 'result' => is_array($decoded) ? $decoded : []];
};

$warpDueRetries = function () use ($dbFile): void {
    $pdo = new PDO('sqlite:' . $dbFile);
    $past = gmdate('Y-m-d\TH:i:s\Z', time() - 10);
    $stmt = $pdo->prepare("UPDATE attempts SET next_attempt_at = :past WHERE status = 'retry_scheduled'");
    $stmt->execute(['past' => $past]);
};

$base = 'http://127.0.0.1:' . $appPort;
$mockBase = 'http://127.0.0.1:' . $mockPort;
$exitCode = 0;

try {
    check(waitForPort($appPort, 'app'), 'app server starts');
    check(waitForPort($mockPort, 'mock receiver'), 'mock receiver starts');

    [$status, $body] = httpRequest('GET', $base . '/health');
    check($status === 200 && (decodeJson($body)['ok'] ?? false) === true, 'GET /health');

    // 1) endpoint + event + idempotency + delivery + HMAC
    [$status, $body] = httpRequest('POST', $base . '/endpoints', [
        'url' => $mockBase . '/ok',
        'secret' => 'test-secret-123',
    ]);
    $ep = decodeJson($body)['endpoint'] ?? [];
    check($status === 201 && ($ep['secret'] ?? '') === 'test-secret-123', 'POST /endpoints -> 201 with secret once', "status={$status} body={$body}");
    $okEndpointId = (string)($ep['id'] ?? '');

    [$status, $body] = httpRequest('POST', $base . '/events', [
        'type' => 'order.created',
        'payload' => ['order' => 42],
        'endpoint_id' => $okEndpointId,
    ], ['Idempotency-Key' => 'evt-1']);
    $created = decodeJson($body);
    check($status === 201 && count($created['attempts'] ?? []) === 1, 'POST /events -> 201, one pending attempt', "status={$status} body={$body}");
    $eventId = (string)($created['event']['id'] ?? '');

    [$status, $body] = httpRequest('POST', $base . '/events', [
        'type' => 'order.created',
        'payload' => ['order' => 999],
        'endpoint_id' => $okEndpointId,
    ], ['Idempotency-Key' => 'evt-1']);
    $dup = decodeJson($body);
    check($status === 200 && ($dup['duplicate'] ?? false) === true, 'idempotent replay -> 200 duplicate=true', "status={$status} body={$body}");
    [$status, $body] = httpRequest('GET', $base . '/events/' . $eventId . '/attempts');
    check(count(decodeJson($body)['attempts'] ?? []) === 1, 'duplicate did not create a second attempt');

    $w = $runWorkerOnce();
    check(($w['result']['outcome'] ?? '') === 'delivered', 'worker --once delivers', $w['stdout']);
    [$status, $body] = httpRequest('GET', $base . '/events/' . $eventId);
    $attempts = decodeJson($body)['attempts'] ?? [];
    check(($attempts[0]['status'] ?? '') === 'delivered' && ($attempts[0]['response_code'] ?? 0) === 200, 'attempt recorded delivered/200');

    $mockLines = array_filter(array_map(
        fn(string $l) => json_decode($l, true),
        file($mockLog, FILE_IGNORE_NEW_LINES) ?: [],
    ));
    $deliveredReq = null;
    foreach ($mockLines as $line) {
        if (($line['headers']['x-event-id'] ?? '') === $eventId) {
            $deliveredReq = $line;
        }
    }
    check($deliveredReq !== null, 'mock receiver got the webhook');
    if ($deliveredReq !== null) {
        $h = $deliveredReq['headers'];
        check(
            Hmac::verify('test-secret-123', (int)$h['x-timestamp'], $deliveredReq['body'], $h['x-signature']),
            'X-Signature verifies against body+timestamp',
        );
        $env = json_decode($deliveredReq['body'], true);
        check(($env['type'] ?? '') === 'order.created' && ($env['data']['order'] ?? 0) === 42, 'envelope {id,type,data} correct');
    }

    // 2) retries exhausted -> DLQ -> replay -> delivered
    file_put_contents($mockControl, 'fail');
    [$status, $body] = httpRequest('POST', $base . '/endpoints', [
        'url' => $mockBase . '/controlled',
        'secret' => 'test-secret-123',
    ]);
    $ctlEndpointId = (string)(decodeJson($body)['endpoint']['id'] ?? '');
    check($status === 201, 'create controlled endpoint');

    [$status, $body] = httpRequest('POST', $base . '/events', [
        'type' => 'payment.failed',
        'payload' => ['x' => 1],
        'endpoint_id' => $ctlEndpointId,
    ], ['Idempotency-Key' => 'ctl-1']);
    $ctlEventId = (string)(decodeJson($body)['event']['id'] ?? '');
    check($status === 201, 'create controlled event');

    $outcomes = [];
    for ($i = 1; $i <= 3; $i++) {
        $w = $runWorkerOnce();
        $outcomes[] = $w['result']['outcome'] ?? ('exit=' . $w['exit'] . ' out=' . $w['stdout']);
        $warpDueRetries();
    }
    check($outcomes === ['retry_scheduled', 'retry_scheduled', 'dlq'], 'fail,fail -> retries, 3rd fail -> DLQ', implode(',', $outcomes));

    [$status, $body] = httpRequest('GET', $base . '/events/' . $ctlEventId . '/attempts');
    $ctlAttempts = decodeJson($body)['attempts'] ?? [];
    check(count($ctlAttempts) === 3 && [$ctlAttempts[0]['attempt_number'], $ctlAttempts[2]['attempt_number']] === [1, 3], 'attempt history has 3 tries');

    [$status, $body] = httpRequest('GET', $base . '/dlq');
    $dlq = decodeJson($body)['dlq'] ?? [];
    check($status === 200 && count($dlq) === 1 && ($dlq[0]['event_id'] ?? '') === $ctlEventId, 'GET /dlq lists the dead entry', $body);
    $dlqId = (string)($dlq[0]['id'] ?? '');

    file_put_contents($mockControl, 'ok');
    [$status, $body] = httpRequest('POST', $base . '/dlq/' . $dlqId . '/replay');
    $replay = decodeJson($body);
    check($status === 201 && (($replay['attempt']['status'] ?? '') === 'pending'), 'POST /dlq/:id/replay -> new pending attempt', "status={$status} body={$body}");
    [$status, $body] = httpRequest('GET', $base . '/dlq');
    check(count(decodeJson($body)['dlq'] ?? []) === 0, 'replayed entry leaves pending DLQ');
    [$status, $body] = httpRequest('POST', $base . '/dlq/' . $dlqId . '/replay');
    check($status === 409, 'second replay -> 409');

    $w = $runWorkerOnce();
    check(($w['result']['outcome'] ?? '') === 'delivered', 'replayed attempt delivers once receiver is fixed', $w['stdout']);

    // 3) per-endpoint rate limit (1/min)
    [$status, $body] = httpRequest('POST', $base . '/endpoints', [
        'url' => $mockBase . '/ok',
        'secret' => 'test-secret-123',
        'rate_limit' => 1,
    ]);
    $rlEndpointId = (string)(decodeJson($body)['endpoint']['id'] ?? '');
    $rlEvent = function (string $key) use ($base, $rlEndpointId): string {
        [, $b] = httpRequest('POST', $base . '/events', [
            'type' => 'ping', 'payload' => new stdClass(), 'endpoint_id' => $rlEndpointId,
        ], ['Idempotency-Key' => $key]);
        return (string)(decodeJson($b)['event']['id'] ?? '');
    };
    $rl1 = $rlEvent('rl-1');
    $rl2 = $rlEvent('rl-2');
    $w1 = $runWorkerOnce();
    $w2 = $runWorkerOnce();
    check(($w1['result']['outcome'] ?? '') === 'delivered', 'rate limit: first delivery allowed', $w1['stdout']);
    check(($w2['result']['outcome'] ?? '') === 'postponed', 'rate limit: second delivery postponed', $w2['stdout']);
    [$status, $body] = httpRequest('GET', $base . '/events/' . $rl2 . '/attempts');
    check((decodeJson($body)['attempts'][0]['status'] ?? '') === 'retry_scheduled', 'postponed attempt is retry_scheduled');

    // 4) metrics + SSE
    [$status, $body] = httpRequest('GET', $base . '/metrics');
    check($status === 200 && str_contains($body, 'webhook_attempts_total{status="delivered"}')
        && str_contains($body, 'webhook_dlq_total'), 'GET /metrics exposes Prometheus series');
    check(str_contains($body, '# TYPE webhook_delivery_duration_seconds histogram')
        && str_contains($body, 'webhook_delivery_duration_seconds_bucket{le="0.25"}')
        && str_contains($body, 'webhook_delivery_duration_seconds_bucket{le="+Inf"}'),
        'GET /metrics exposes latency histogram buckets');

    [$status, $body, $rawHeaders] = httpRequest(
        'GET',
        $base . '/events/' . $eventId . '/attempts?stream=1&max_seconds=2',
        null,
        ['Accept' => 'text/event-stream'],
        5.0,
    );
    check($status === 200 && str_contains($rawHeaders, 'text/event-stream'), 'SSE content-type');
    check(str_contains($body, 'event: attempts') && str_contains($body, '"status":"delivered"'), 'SSE pushes attempts payload', substr($body, 0, 200));
} catch (Throwable $e) {
    check(false, 'integration crashed', $e->getMessage());
} finally {
    foreach ([$appProc, $mockProc] as $proc) {
        if (is_resource($proc)) {
            proc_terminate($proc, SIGTERM);
            proc_close($proc);
        }
    }
    fclose($appLog);
    fclose($mockLogFh);
}

echo "\nResult: {$pass} passed, {$fail} failed\n";
if ($fail > 0) {
    echo "Failures:\n";
    foreach ($failures as $f) {
        echo " - {$f}\n";
    }
    echo "Artifacts kept in {$tmp} (app.log has server output)\n";
    $exitCode = 1;
} else {
    foreach (glob($tmp . '/*') ?: [] as $f) {
        if (is_file($f)) {
            unlink($f);
        }
    }
    @rmdir($tmp);
    foreach (glob($unitDir . '/*') ?: [] as $f) {
        if (is_file($f)) {
            unlink($f);
        }
    }
    @rmdir($unitDir);
}
exit($exitCode);
