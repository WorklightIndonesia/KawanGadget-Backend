<?php
declare(strict_types=1);

date_default_timezone_set('UTC');

require __DIR__ . '/logger.php';
require __DIR__ . '/http.php';
require __DIR__ . '/db.php';
require __DIR__ . '/audit.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/members.php';
require __DIR__ . '/points.php';
require __DIR__ . '/cashier.php';

/** Loaded config array from ../config.php. */
function config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = dirname(__DIR__) . '/config.php';
        if (!is_file($file)) {
            throw new RuntimeException('config.php missing (copy config.example.php)');
        }
        $cfg = require $file;
    }
    return $cfg;
}

set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});

set_exception_handler(static function (Throwable $e): void {
    log_write('error', get_class($e) . ': ' . $e->getMessage(), [
        'file' => $e->getFile() . ':' . $e->getLine(),
    ]);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'ERROR: ' . redact($e->getMessage()) . PHP_EOL);
        exit(1);
    }
    json_fail(500, 'INTERNAL_ERROR', 'Internal server error');
});
