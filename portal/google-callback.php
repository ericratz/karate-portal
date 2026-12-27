<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/vendor/autoload.php';

if (!isset($_GET['code'])) {
    log_event('warning', 'auth', 'Google OAuth: no code in callback');
    redirect('/login.php?error=google_failed');
}

$client = new Google\Client();
$client->setClientId(GOOGLE_CLIENT_ID);
$client->setClientSecret(GOOGLE_CLIENT_SECRET);
$client->setRedirectUri(GOOGLE_REDIRECT_URI);

$token = $client->fetchAccessTokenWithAuthCode(get_str('code'));

if (isset($token['error'])) {
    log_event('warning', 'auth', 'Google OAuth: token exchange failed', ['error' => $token['error']]);
    redirect('/login.php?error=google_failed');
}

$client->setAccessToken($token);

$oauth2 = new Google\Service\Oauth2($client);
$guser  = $oauth2->userinfo->get();
$email  = $guser->email         ?? '';
$first  = $guser->givenName     ?? '';
$last   = $guser->familyName    ?? '';

if ($email === '' || $guser->verifiedEmail === false) {
    log_event('warning', 'auth', 'Google OAuth: no verified email returned from userinfo');
    redirect('/login.php?error=google_failed');
}

// ── Existing account — log in directly ───────────────────────
$stmt = db()->prepare(
    // Two logins can share an email (a parent and child): prefer one that works
    'SELECT id, username, is_admin, active FROM users WHERE email = ? ORDER BY active DESC, id LIMIT 1'
);
$stmt->execute([$email]);
$user = $stmt->fetch();

if ($user) {
    if (!$user['active']) {
        log_event('warning', 'auth', 'Google login on inactive account', ['email' => $email]);
        redirect('/login.php?error=inactive');
    }

    // Two-factor applies here exactly as it does to a password login
    if (complete_login((int)$user['id'], (string)$user['username'], (bool)$user['is_admin'], 'google_login_success') === 'twofa') {
        redirect('/two_factor.php');
    }
    header('Location: ' . dashboard_url($_SESSION['role']));
    exit;
}

// ── New user — hand off to registration page ──────────────────
$_SESSION['google_pending'] = [
    'email' => $email,
    'first' => $first,
    'last'  => $last,
];

redirect('/google-register.php');

