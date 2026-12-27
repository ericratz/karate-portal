<?php
// Auth helpers — included by every protected page
// Call require_login() or require_role() at the top of each page

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';

date_default_timezone_set('America/Denver');

// ── Prevent browser from caching portal pages ─────────────────
// Stops the back-forward cache from serving stale data after edits
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

// ── Session hardening ─────────────────────────────────────────
// Cookie params live in config.php so checkin.php gets the identical flags.
start_secure_session();

// ── CSP nonce ────────────────────────────────────────────────
// One random nonce per request, for inline <script>/<style> tags.
function csp_nonce(): string {
    static $nonce = null;
    if ($nonce === null) {
        $nonce = base64_encode(random_bytes(16));
    }
    return $nonce;
}

$__csp_nonce = csp_nonce();
$__csp_report_url = (site_is_https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '') . '/karate/portal/api/csp_report.php';
header("Reporting-Endpoints: csp-endpoint=\"$__csp_report_url\"");
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-$__csp_nonce' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://www.paypal.com https://www.paypalobjects.com https://accounts.google.com; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; img-src 'self' data: https://www.paypalobjects.com; frame-src https://www.paypal.com https://accounts.google.com; connect-src 'self' https://www.paypal.com https://api.paypal.com https://api.sandbox.paypal.com https://cdnjs.cloudflare.com https://cdn.jsdelivr.net; font-src 'self' https://cdn.jsdelivr.net https://fonts.gstatic.com; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'; report-uri /karate/portal/api/csp_report.php; report-to csp-endpoint");

// ── CSRF ─────────────────────────────────────────────────────
function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_input(): string {
    return '<input type="hidden" name="csrf_token" value="'
         . htmlspecialchars(csrf_token()) . '">';
}

function verify_csrf(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
    $token_raw = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $token = is_string($token_raw) ? $token_raw : '';
    if (!hash_equals(csrf_token(), $token)) {
        log_event('warning', 'security', 'CSRF token mismatch', ['uri' => $_SERVER['REQUEST_URI'] ?? '']);
        http_response_code(403);
        exit('Security check failed. Please go back and try again.');
    }
}

// ── Role / login guards ──────────────────────────────────────

/** The role a login has right now: admin flag first, then its roster record. */
function role_for_user(int $user_id, bool $is_admin): string {
    if ($is_admin) return 'admin';
    $stmt = db()->prepare('SELECT student_type FROM students WHERE user_id = ? LIMIT 1');
    $stmt->execute([$user_id]);
    return (string)($stmt->fetchColumn() ?: 'student');
}

/**
 * Bring a signed-in session up to date with the database: a deactivated or
 * deleted login is signed out, and a changed role takes effect, on the very
 * next request instead of whenever the person next signs in.
 */
function refresh_session(): void {
    $user_id = current_user_id();
    if (!$user_id) return;
    $stmt = db()->prepare('SELECT is_admin, active FROM users WHERE id = ?');
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    if (!$user || !$user['active']) {
        $_SESSION = [];
        @session_regenerate_id(true);
        return;
    }
    $_SESSION['role'] = role_for_user($user_id, (bool)$user['is_admin']);
}

function require_login(): void {
    if (empty($_SESSION['user_id'])) {
        redirect('/login.php');
    }
}

function require_role(string ...$roles): void {
    require_login();
    if (!in_array($_SESSION['role'], $roles, true)) {
        http_response_code(403);
        exit('Access denied.');
    }
}

function has_role(string ...$roles): bool {
    return in_array($_SESSION['role'] ?? '', $roles, true);
}

function current_user_id(): ?int {
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

// ── Safe $_POST/$_GET scalar access ───────────────────────────
// A malicious request can send field[]=x to make $_POST['field'] an array
// instead of a string, which throws a TypeError in strict-typed functions
// like trim()/strlen()/password_verify(). These helpers collapse anything
// non-scalar to the default instead of passing it through.
function post_str(string $key, string $default = ''): string {
    $val = $_POST[$key] ?? $default;
    return is_string($val) ? $val : $default;
}

function post_int(string $key, int $default = 0): int {
    $val = $_POST[$key] ?? $default;
    return is_scalar($val) ? (int)$val : $default;
}

function get_str(string $key, string $default = ''): string {
    $val = $_GET[$key] ?? $default;
    return is_string($val) ? $val : $default;
}

function get_int(string $key, int $default = 0): int {
    $val = $_GET[$key] ?? $default;
    return is_scalar($val) ? (int)$val : $default;
}

// ── Rate limiting ─────────────────────────────────────────────
// rate_limit_exempt() lives in config.php so checkin.php (which doesn't load
// auth.php) can use it too.
function is_rate_limited(string $username, string $ip): bool {
    if (rate_limit_exempt($ip)) return false;
    try {
        $stmt = db()->prepare(
            'SELECT COUNT(*) FROM login_attempts
             WHERE (identifier = ? OR identifier = ?)
               AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)'
        );
        $stmt->execute([$username, $ip]);
        return (int)$stmt->fetchColumn() >= 5;
    } catch (Exception $e) {
        return false; // if table doesn't exist yet, don't block login
    }
}

function record_failed_login(string $username, string $ip): void {
    try {
        $db = db();
        $db->prepare('INSERT INTO login_attempts (identifier) VALUES (?)')->execute([$username]);
        $db->prepare('INSERT INTO login_attempts (identifier) VALUES (?)')->execute([$ip]);
        $db->exec('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)');
    } catch (Exception $e) { /* table may not exist yet */ }
}

// ── Audit log ─────────────────────────────────────────────────
function audit(string $action, ?string $target_type = null, ?int $target_id = null, ?string $detail = null): void {
    try {
        db()->prepare(
            'INSERT INTO activity_log (user_id, username, action, target_type, target_id, detail, ip_address)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([
            $_SESSION['user_id'] ?? null,
            $_SESSION['username'] ?? null,
            $action,
            $target_type,
            $target_id,
            $detail,
            $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Exception $e) { /* never break normal operations */ }
}

// ── Login / logout ────────────────────────────────────────────

/**
 * Establish the logged-in session for a verified user.
 *
 * Split out of attempt_login() because there are now two ways to arrive here —
 * straight from the password, or from two_factor.php once a code has been
 * accepted — and both must set up the session identically. Session state is
 * written in exactly one place.
 *
 * @param string|null $audit_action activity-log entry; null when the caller logs its own
 */
function establish_session(int $user_id, string $username, bool $is_admin, ?string $audit_action = 'login_success'): void {
    db()->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([$user_id]);

    // @: session_regenerate_id() warns "headers already sent" under CLI/PHPUnit
    // (no real HTTP header stream there) — harmless, never occurs on real requests.
    @session_regenerate_id(true);
    $_SESSION['user_id']  = $user_id;
    $_SESSION['username'] = $username;

    $_SESSION['role']     = role_for_user($user_id, $is_admin);

    // The half-finished login is over; make sure none of it survives.
    unset($_SESSION['twofa_pending']);

    if ($audit_action !== null) audit($audit_action);
}

/**
 * Finish signing in somebody whose identity is proven — by password or by
 * Google — unless their account still owes a two-factor code. Every way of
 * signing in goes through here, so none of them can skip the second step.
 *
 * Returns 'ok' | 'twofa'
 */
function complete_login(int $user_id, string $username, bool $is_admin, string $audit_action = 'login_success'): string {
    // Nothing about the session is established when a code is owed: the pending
    // marker below carries no privileges, and every guard checks
    // $_SESSION['user_id'], which is still unset.
    require_once __DIR__ . '/twofactor.php';
    if (twofa_challenge_required($user_id, $is_admin)) {
        @session_regenerate_id(true);
        $_SESSION['twofa_pending'] = [
            'user_id'  => $user_id,
            'username' => $username,
            'is_admin' => $is_admin,
            // The challenge expires with the tab, not eventually: a pending
            // login left open on a shared machine should not stay resumable.
            'expires'  => time() + 600,
        ];
        audit('login_twofa_required', 'user', $user_id);
        return 'twofa';
    }

    establish_session($user_id, $username, $is_admin, $audit_action);
    return 'ok';
}

// Returns 'ok' | 'twofa' | 'invalid' | 'inactive' | 'rate_limited'
function attempt_login(string $username, string $password): string {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';

    if (is_rate_limited($username, $ip)) {
        log_event('warning', 'auth', 'Login rate limited', ['username' => $username, 'ip' => $ip]);
        return 'rate_limited';
    }

    $stmt = db()->prepare(
        'SELECT id, password_hash, is_admin, active FROM users WHERE username = ? LIMIT 1'
    );
    $stmt->execute([$username]);
    $user = $stmt->fetch();

    // Wrong username or wrong password
    if (!$user || !password_verify($password, $user['password_hash'])) {
        record_failed_login($username, $ip);
        log_event('warning', 'auth', 'Login failed', ['username' => $username, 'ip' => $ip]);
        audit('login_fail', 'user', null, "username=$username");
        return 'invalid';
    }

    // Correct credentials but account deactivated
    if (!$user['active']) {
        log_event('warning', 'auth', 'Login attempt on inactive account', ['username' => $username]);
        return 'inactive';
    }

    // Clear rate limit on success
    try {
        db()->prepare('DELETE FROM login_attempts WHERE identifier = ? OR identifier = ?')
            ->execute([$username, $ip]);
    } catch (Exception $e) {}

    // Rehash if bcrypt cost has changed
    if (password_needs_rehash($user['password_hash'], PASSWORD_BCRYPT)) {
        $new_hash = password_hash($password, PASSWORD_BCRYPT);
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
             ->execute([$new_hash, $user['id']]);
    }

    return complete_login((int)$user['id'], $username, (bool)$user['is_admin']);
}

/**
 * The pending half-login, if one is live and unexpired. Returns null otherwise,
 * clearing anything stale on the way out.
 */
function twofa_pending(): ?array {
    $p = $_SESSION['twofa_pending'] ?? null;
    if (!is_array($p) || !isset($p['user_id'], $p['expires'])) return null;
    if (time() > (int)$p['expires']) {
        unset($_SESSION['twofa_pending']);
        return null;
    }
    return $p;
}

function dashboard_url(string $role): string {
    switch ($role) {
        case 'admin':      return app_url('/admin/');
        case 'instructor': return app_url('/instructor/');
        case 'parent':     return app_url('/parent/');
        default:           return app_url('/student/'); // student, guest
    }
}


function logout(): void {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie((string) session_name(), '', time() - 3600,
            (string)$p['path'], (string)$p['domain'], (bool)$p['secure'], (bool)$p['httponly']);
    }
    session_destroy();
    redirect('/login.php');
}

/** Render a person's name with proper capitalisation and XSS escaping. */
function hn(string $name): string {
    return htmlspecialchars(ucwords(strtolower($name)));
}

refresh_session();
