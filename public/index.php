<?php
declare(strict_types=1);

use App\App;
use App\Config;
use App\Database;
use App\Store;

require dirname(__DIR__) . '/src/autoload.php';

$config = Config::fromEnv();
$db = new Database($config);
if ($config->autoMigrate) {
    $db->migrate();
}
$app = new App($config, $db, new Store($db));

// Normalise headers to lowercase names for App::handle().
$headers = [];
if (function_exists('getallheaders')) {
    foreach ((getallheaders() ?: []) as $name => $value) {
        $headers[strtolower($name)] = $value;
    }
}
foreach ($_SERVER as $key => $value) {
    if (str_starts_with($key, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string)$value;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
}

$rawBody = file_get_contents('php://input') ?: '';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

$response = $app->handle((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), $path, $headers, $rawBody, $_GET);
if (!($response['streamed'] ?? false)) {
    http_response_code($response['status']);
    foreach ($response['headers'] as $name => $value) {
        header($name . ': ' . $value);
    }
    echo $response['body'];
}
