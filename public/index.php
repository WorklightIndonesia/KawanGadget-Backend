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

    ['POST', '/v1/auth/register', 'member_register', null],
    ['POST', '/v1/auth/login',    'member_login',    null],
    ['POST', '/v1/auth/logout',   'member_logout',   'member'],

    ['GET',    '/v1/me',                        'me_get',             'member'],
    ['PATCH',  '/v1/me',                        'me_update',          'member'],
    ['DELETE', '/v1/me',                        'me_delete',          'member'],
    ['POST',   '/v1/me/pin',                    'me_change_pin',      'member'],
    ['POST',   '/v1/me/barcode/rotate',         'me_rotate_barcode',  'member'],
    ['GET',    '/v1/me/points',                 'me_points',          'member'],
    ['GET',    '/v1/me/redemptions',            'me_redemptions',     'member'],
    ['GET',    '/v1/me/devices',                'me_devices',         'member'],
    ['GET',    '/v1/me/favorites',              'me_favorites',       'member'],
    ['PUT',    '/v1/me/favorites/{product_id}', 'me_favorite_put',    'member'],
    ['DELETE', '/v1/me/favorites/{product_id}', 'me_favorite_delete', 'member'],
    ['GET',    '/v1/rewards',                   'rewards_list',       'member'],

    ['GET',  '/v1/cashier/members',               'cashier_member',              'kasir'],
    ['POST', '/v1/cashier/redemptions',           'cashier_redeem',              'kasir'],
    ['POST', '/v1/cashier/purchases',             'cashier_purchase_create',     'kasir'],
    ['GET',  '/v1/cashier/purchases/unmatched',   'cashier_purchases_unmatched', 'kasir'],
    ['POST', '/v1/cashier/purchases/{id}/member', 'cashier_purchase_attach',     'kasir'],

    ['GET',   '/v1/admin/members',                  'admin_members_list',       'admin'],
    ['GET',   '/v1/admin/members/{id}',             'admin_member_get',         'admin'],
    ['PATCH', '/v1/admin/members/{id}',             'admin_member_update',      'admin'],
    ['POST',  '/v1/admin/members/{id}/adjustments', 'admin_member_adjust',      'admin'],
    ['POST',  '/v1/admin/members/{id}/devices',     'admin_member_device_add',  'admin'],
    ['GET',   '/v1/admin/point-rules',              'admin_point_rules_list',   'admin'],
    ['POST',  '/v1/admin/point-rules',              'admin_point_rules_create', 'admin'],
    ['GET',   '/v1/admin/staff',                    'admin_staff_list',         'admin'],
    ['POST',  '/v1/admin/staff',                    'admin_staff_create',       'admin'],
    ['PATCH', '/v1/admin/staff/{id}',               'admin_staff_update',       'admin'],
    ['GET',   '/v1/admin/audit-log',                'admin_audit_log',          'admin'],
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
