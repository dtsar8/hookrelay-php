<?php
declare(strict_types=1);

/**
 * Test double for a webhook receiver. Router script for `php -S`.
 *  - Every request is appended as a JSON line to getenv('MOCK_LOG').
 *  - Path /controlled -> 500 while the file getenv('MOCK_CONTROL') contains "fail", else 200.
 *  - Path /fail -> always 500, anything else -> 200.
 */
$logFile = getenv('MOCK_LOG') ?: sys_get_temp_dir() . '/rusthook_mock.log';
$controlFile = getenv('MOCK_CONTROL') ?: '';

$headers = [];
if (function_exists('getallheaders')) {
    foreach ((getallheaders() ?: []) as $name => $value) {
        $headers[strtolower($name)] = $value;
    }
}
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$entry = [
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'path' => $path,
    'headers' => array_intersect_key($headers, array_flip([
        'content-type', 'x-signature', 'x-timestamp', 'x-event-id', 'x-event-type', 'x-attempt-id', 'x-attempt-number',
    ])),
    'body' => file_get_contents('php://input') ?: '',
];
$line = json_encode($entry, JSON_UNESCAPED_SLASHES);
file_put_contents($logFile, $line . "\n", FILE_APPEND | LOCK_EX);

$fail = $path === '/fail';
if ($path === '/controlled' && $controlFile !== '' && is_file($controlFile)) {
    $fail = trim((string)file_get_contents($controlFile)) === 'fail';
}
http_response_code($fail ? 500 : 200);
header('Content-Type: application/json');
echo json_encode(['ok' => !$fail]);
