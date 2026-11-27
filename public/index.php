<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use Xentibill\Core\Config;
use Xentibill\Core\Request;
use Xentibill\Core\Response;

$request = Request::fromGlobals();

try {
    /** @var Xentibill\Core\Router $router */
    $router = require XB_ROOT . '/src/Http/routes.php';
    $response = $router->dispatch($request);
} catch (Throwable $e) {
    error_log('[xentibill] ' . $e::class . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    $debug = Config::get('APP_ENV') === 'local';
    $response = Response::html(
        '<h1>Something went wrong</h1>' . ($debug ? '<pre>' . e($e->getMessage() . "\n" . $e->getTraceAsString()) . '</pre>' : ''),
        500
    );
}

$response->send();
