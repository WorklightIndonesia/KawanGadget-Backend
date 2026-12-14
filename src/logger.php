<?php
declare(strict_types=1);

const REDACT_KEY_RE = '/token|otp|pin|password|pass|secret|authorization|cookie/i';

/** Mask secrets and PII recursively. Keys matching REDACT_KEY_RE are dropped entirely. */
function redact(mixed $v): mixed
{
    if (is_array($v)) {
        $out = [];
        foreach ($v as $k => $item) {
            $out[$k] = (is_string($k) && preg_match(REDACT_KEY_RE, $k)) ? '[REDACTED]' : redact($item);
        }
        return $out;
    }
    if (!is_string($v)) {
        return $v;
    }
    $v = preg_replace('/Bearer\s+\S+/i', 'Bearer [REDACTED]', $v);
    // Phone numbers: keep first 5 digits (62812) and last 2.
    return preg_replace_callback('/(?<!\d)(?:\+?62|0)8\d{7,12}(?!\d)/', static function (array $m): string {
        $d = preg_replace('/\D/', '', $m[0]);
        if ($d[0] === '0') {
            $d = '62' . substr($d, 1);
        }
        return substr($d, 0, 5) . '****' . substr($d, -2);
    }, $v);
}

function log_write(string $level, string $msg, array $ctx = []): void
{
    try {
        $dir = config()['log_dir'] ?? dirname(__DIR__) . '/logs';
    } catch (Throwable) {
        $dir = dirname(__DIR__) . '/logs';
    }
    $line = json_encode([
        'ts' => gmdate('c'),
        'level' => $level,
        'request_id' => function_exists('request_id') ? request_id() : null,
        'msg' => redact($msg),
        'ctx' => redact($ctx),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}
