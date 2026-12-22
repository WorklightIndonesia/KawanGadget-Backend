<?php
declare(strict_types=1);

const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
const PROD_ORIGINS = ['https://kawangadget.id', 'https://www.kawangadget.id'];

/** Throw from any handler; the front controller turns it into the error envelope. */
final class ApiError extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
    ) {
        parent::__construct($message);
    }
}

function request_id(): string
{
    static $id = null;
    if ($id === null) {
        $in = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
        $id = preg_match('/^[A-Za-z0-9-]{8,64}$/', $in) ? $in : bin2hex(random_bytes(16));
    }
    return $id;
}

// ponytail: REMOTE_ADDR only; trust X-Forwarded-For once we know Hostinger's proxy IPs.
function client_ip(): ?string
{
    return $_SERVER['REMOTE_ADDR'] ?? null;
}

function send_json(int $status, array $body): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Request-Id: ' . request_id());
    }
    echo json_encode($body, JSON_FLAGS);
    exit;
}

function json_ok(mixed $data, array $meta = [], int $status = 200): never
{
    send_json($status, ['data' => $data, 'meta' => (object) $meta]);
}

function json_fail(int $status, string $code, string $message, array $fields = []): never
{
    send_json($status, [
        'error' => ['code' => $code, 'message' => $message, 'fields' => (object) $fields],
        'request_id' => request_id(),
    ]);
}

/** Decoded JSON object body. Rejects non-objects and bodies over 1 MB. */
function parse_json(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 1_048_577);
    if ($raw === false || strlen($raw) > 1_048_576) {
        throw new ApiError(413, 'PAYLOAD_TOO_LARGE', 'Request body exceeds 1 MB');
    }
    if (trim($raw) === '') {
        return [];
    }
    try {
        $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new ApiError(400, 'INVALID_JSON', 'Body must be valid JSON');
    }
    if (!is_array($data) || array_is_list($data) && $data !== []) {
        throw new ApiError(400, 'INVALID_JSON', 'Body must be a JSON object');
    }
    return $data;
}

/** @return array{0:int,1:int,2:int} [page, per_page, offset] */
function pagination(): array
{
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $per = min(100, max(1, (int) ($_GET['per_page'] ?? 20)));
    return [$page, $per, ($page - 1) * $per];
}

/** Emit CORS headers for allowed origins; answer preflight with 204. */
function cors(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = PROD_ORIGINS;
    if ((config()['env'] ?? '') === 'dev') {
        $allowed = array_merge($allowed, config()['cors_dev_origins'] ?? []);
    }
    if ($origin !== '' && in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Idempotency-Key, If-None-Match, X-Request-Id');
        header('Access-Control-Expose-Headers: ETag, X-Request-Id');
        header('Access-Control-Max-Age: 600');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        header('X-Request-Id: ' . request_id());
        exit;
    }
}

/** Throw a 422 if any field has an error. $errors = [field => message|null]. */
function validate(array $errors): void
{
    $errors = array_filter($errors);
    if ($errors) {
        throw new ApiError(422, 'VALIDATION_FAILED', 'Some fields are invalid', $errors);
    }
}

/** Trimmed string field, or '' when missing or not a string. */
function str_in(array $in, string $key): string
{
    return is_string($in[$key] ?? null) ? trim($in[$key]) : '';
}

/** Numeric path segment -> int; anything else is a 404. */
function path_id(string $id): int
{
    if (!ctype_digit($id) || strlen($id) > 18) {
        throw new ApiError(404, 'NOT_FOUND', 'Resource not found');
    }
    return (int) $id;
}

/** Real calendar date YYYY-MM-DD, 1900 or later and not in the future. */
function valid_birth_date(string $d): bool
{
    return preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $d, $m) === 1
        && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        && $d >= '1900-01-01' && $d <= gmdate('Y-m-d');
}

/** Required Idempotency-Key header matching $re. */
function idempotency_key(string $re = '/^[A-Za-z0-9_-]{8,100}$/D', string $hint = '8-100 characters of A-Z a-z 0-9 _ -'): string
{
    $key = trim($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '');
    if (!preg_match($re, $key)) {
        throw new ApiError(400, 'IDEMPOTENCY_KEY_REQUIRED', "Header Idempotency-Key is required: {$hint}");
    }
    return $key;
}

/** Paginated list response. $columns/$from/$order are trusted SQL; user values go in $params only. */
function json_list(string $columns, string $from, array $params, string $order, callable $map): never
{
    [$page, $per, $offset] = pagination();
    $total = (int) db_q("SELECT COUNT(*) FROM {$from}", $params)->fetchColumn();
    $rows = db_q("SELECT {$columns} FROM {$from} ORDER BY {$order} LIMIT ? OFFSET ?", [...$params, $per, $offset])->fetchAll();
    json_ok(array_map($map, $rows), ['total' => $total, 'page' => $page, 'per_page' => $per]);
}
