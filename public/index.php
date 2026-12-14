<?php

declare(strict_types=1);

// Front controller for the HTTP API. Serve with:
//   php -d upload_max_filesize=256M -d post_max_size=256M -S 0.0.0.0:8080 public/index.php

use EnrolmentSync\Container;
use EnrolmentSync\Http\Api;
use EnrolmentSync\Http\Response;
use EnrolmentSync\Http\UploadRepository;

require dirname(__DIR__) . '/vendor/autoload.php';

// The Vite dev server proxies /api, but allow direct calls during development.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$allowed = array_filter(array_map('trim', explode(',', (string) (getenv('CORS_ORIGINS') ?: 'http://localhost:5173'))));
if ($origin !== '' && in_array($origin, $allowed, true)) {
    header("Access-Control-Allow-Origin: {$origin}");
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    return;
}

try {
    $container = Container::fromEnvironment();
} catch (\InvalidArgumentException $e) {
    Response::error(500, 'Server configuration error: ' . $e->getMessage())->send();
    return;
}

$api = new Api(
    static fn () => $container->importer(),
    new UploadRepository($container->config->storageDir),
);
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$api->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $_GET, $_FILES)->send();
