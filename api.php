<?php
declare(strict_types=1);
require_once __DIR__ . '/ShiftStore.php';

function respond(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, JSON_THROW_ON_ERROR) . "\n";
    exit;
}

function identifier(mixed $value): string
{
    if (!is_string($value) || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $value)) {
        respond(422, ['error' => 'invalid_identifier']);
    }
    return $value;
}

function instant(mixed $value): int
{
    $format = 'Y-m-d H:i:s';
    $date = is_string($value) && strlen($value) === 19
        ? DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'))
        : false;
    if (!$date || $date->format($format) !== $value) {
        respond(422, ['error' => 'invalid_utc_time']);
    }
    return $date->getTimestamp();
}

try {
    if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/shifts') {
        respond(404, ['error' => 'not_found']);
    }
    $store = new ShiftStore(getenv('SHIFT_DB') ?: __DIR__ . '/shifts.sqlite');
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        respond(200, ['shifts' => $store->schedule(identifier($_GET['employee'] ?? null))]);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: GET, POST');
        respond(405, ['error' => 'method_not_allowed']);
    }
    $key = identifier($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null);
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    if (strlen($raw) > 4096) {
        respond(413, ['error' => 'body_too_large']);
    }
    $body = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    $employee = identifier($body['employee'] ?? null);
    $start = instant($body['starts'] ?? null);
    $end = instant($body['ends'] ?? null);
    if ($end <= $start) {
        respond(422, ['error' => 'invalid_interval']);
    }
    respond(...$store->reserve($key, $employee, $start, $end));
} catch (JsonException) {
    respond(400, ['error' => 'invalid_json']);
} catch (PDOException $e) {
    if (in_array($e->errorInfo[1] ?? null, [5, 6], true)) {
        header('Retry-After: 1');
        respond(503, ['error' => 'busy']);
    }
    error_log('Shift storage failure');
    respond(500, ['error' => 'storage_failure']);
}
