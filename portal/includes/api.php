<?php
// JSON API plumbing for the api/v1 endpoints (consumed by the React frontend).
//
// Envelope: {"ok":true,"data":...} on success, {"ok":false,"error":"..."} on
// failure. Auth failures answer with JSON 401/403 instead of the login-page
// redirect / plaintext exit the HTML pages use, so fetch() callers can branch
// on status codes. Mutations authenticate the CSRF token from the
// X-CSRF-Token header (same session token the form pages embed).

require_once __DIR__ . '/auth.php';

/** Send a success envelope and stop. */
function api_respond(array $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'data' => $data]);
    exit;
}

/** Send an error envelope and stop. */
function api_error(string $message, int $status): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['ok' => false, 'error' => $message]);
    exit;
}

/** Reject any request method other than the given one. */
function api_require_method(string $method): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $method) {
        api_error('Method not allowed', 405);
    }
}

/** require_role() for API endpoints — JSON 401/403 instead of redirect. */
function api_require_role(string ...$roles): void {
    if (empty($_SESSION['user_id'])) {
        api_error('Not logged in', 401);
    }
    if (!in_array($_SESSION['role'] ?? '', $roles, true)) {
        api_error('Access denied', 403);
    }
}

/** CSRF check for fetch()-based mutations — token travels in X-CSRF-Token. */
function api_verify_csrf(): void {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (empty($_SESSION['csrf_token'])
        || !hash_equals((string)$_SESSION['csrf_token'], $token)) {
        log_event('warning', 'security', 'API CSRF token mismatch', ['uri' => $_SERVER['REQUEST_URI'] ?? '']);
        api_error('Invalid request token', 403);
    }
}

/** Decode the JSON request body; anything but a JSON object comes back as []. */
function api_read_json(): array {
    $raw = file_get_contents('php://input');
    $decoded = json_decode($raw === false ? '' : $raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * Scalar accessors for a decoded JSON body — same guard as post_str/post_int
 * in auth.php: a malicious body can put an array/object where a string is
 * expected, which would fatal in trim()/strlen().
 */
function api_str(array $input, string $key, string $default = ''): string {
    $val = $input[$key] ?? $default;
    if (is_string($val)) return $val;
    return is_int($val) || is_float($val) ? (string)$val : $default;
}

function api_int(array $input, string $key, int $default = 0): int {
    $val = $input[$key] ?? $default;
    return is_scalar($val) ? (int)$val : $default;
}

/**
 * The last $n months as YYYY-MM, oldest first, ending with the current one.
 * Counted from the 1st: "a month ago" on the 31st lands in the wrong month.
 * @return list<string>
 */
function last_months(int $n, ?int $now = null): array {
    $now ??= time();
    $months = [];
    for ($i = $n - 1; $i >= 0; $i--) {
        $months[] = date('Y-m', mktime(0, 0, 0, (int)date('n', $now) - $i, 1, (int)date('Y', $now)));
    }
    return $months;
}

/** Is this a real calendar date in YYYY-MM-DD form? */
function valid_date(string $date): bool {
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $date, $m) === 1
        && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/** A date from a decoded JSON body; $fallback when the box was cleared or holds no real date. */
function api_date(array $input, string $key, string $fallback): string {
    $date = trim(api_str($input, $key));
    return valid_date($date) ? $date : $fallback;
}

/** Is this a month in YYYY-MM form? Browsers without a month picker let anything be typed. */
function valid_month(string $month): bool {
    return preg_match('/^\d{4}-(0[1-9]|1[0-2])\z/', $month) === 1;
}

/**
 * A list of ids from a decoded JSON body, [] if it is anything else.
 * @return list<int>
 */
function api_int_list(array $input, string $key): array {
    $val = $input[$key] ?? [];
    return is_array($val) ? array_map('intval', array_values(array_filter($val, 'is_scalar'))) : [];
}

function api_bool(array $input, string $key): bool {
    return (bool)($input[$key] ?? false);
}
