<?php
declare(strict_types=1);

// Under `php -S`, let real files (e.g. /media/*.webp) be served directly.
if (PHP_SAPI === 'cli-server' && is_file(__DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH))) {
    return false;
}

require dirname(__DIR__) . '/src/bootstrap.php';

/** [method, pattern, handler, role]. role: null | staff | kasir | admin | member. */
$routes = [
    ['GET',  '/v1/health',       'health',       null],
    ['POST', '/v1/staff/login',  'staff_login',  null],
    ['POST', '/v1/staff/logout', 'staff_logout', 'staff'],
];

function health(): never
{
    try {
        db()->query('SELECT 1');
        $db = 'ok';
    } catch (Throwable $e) {
        log_write('error', 'health: db unreachable', ['err' => $e->getMessage()]);
        $db = 'down';
    }
    if ($db !== 'ok') {
        throw new ApiError(503, 'SERVICE_UNAVAILABLE', 'Database unreachable');
    }
    json_ok(['status' => 'ok', 'db' => $db, 'time' => gmdate('Y-m-d\TH:i:s\Z')]);
}

try {
    request_id();
    cors();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';

    $pathMatched = false;
    foreach ($routes as [$m, $pattern, $handler, $role]) {
        $re = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $pattern) . '$#';
        if (!preg_match($re, $path, $params)) {
            continue;
        }
        $pathMatched = true;
        if ($m !== $method) {
            continue;
        }
        $principal = require_role($role);
        $args = array_filter($params, 'is_string', ARRAY_FILTER_USE_KEY);
        $role === null ? $handler(...$args) : $handler($principal, ...$args);
    }
    throw $pathMatched
        ? new ApiError(405, 'METHOD_NOT_ALLOWED', 'Method not allowed')
        : new ApiError(404, 'NOT_FOUND', 'Route not found');
} catch (ApiError $e) {
    json_fail($e->status, $e->errorCode, $e->getMessage(), $e->fields);
}
