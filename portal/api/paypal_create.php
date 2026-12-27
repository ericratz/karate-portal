<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/family.php';
require_once __DIR__ . '/../includes/paypal_items.php';
require_login();

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

// CSRF check for fetch()-based requests
$csrf_token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid request token']);
    exit;
}

$input = json_decode((string) file_get_contents('php://input'), true);
$input = is_array($input) ? $input : [];
$total = is_numeric($input['total'] ?? null) ? (float)$input['total'] : 0.0;
$note  = is_string($input['note'] ?? null) ? mb_substr(trim($input['note']), 0, 255) : '';

// Who the payment is for: the person chosen on the Pay page, who must be the
// payer or somebody in their family, whatever kind of account the payer has.
$own = family_own_student((int)current_user_id());
if ($own === null) {
    http_response_code(403);
    echo json_encode(['error' => 'No student profile linked to this account']);
    exit;
}
$student_id = is_scalar($input['student_id'] ?? null) ? (int)$input['student_id'] : 0;
$student_id = $student_id ?: (int)$own['id'];
if (!family_can_access((int)current_user_id(), $student_id)) {
    http_response_code(403);
    echo json_encode(['error' => 'Student not linked to your account']);
    exit;
}

try {
    $items = paypal_clean_items($input['items'] ?? null);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode(['error' => $e->getMessage()]);
    exit;
}

// The browser's total is only a cross-check — the prices are the server's
$server_total = paypal_items_total($items);
if (abs($server_total - $total) > 0.01) {
    http_response_code(400);
    echo json_encode(['error' => 'Amount mismatch']);
    exit;
}

$labels = array_map(function($i) {
    if ($i['type'] === 'other')    return $i['reason'] ?? 'Other';
    if ($i['type'] === 'donation') return 'Donation';
    return ucwords(str_replace('_', ' ', $i['type']));
}, $items);
$description = 'Shotokan Karate — ' . implode(', ', $labels);

try {
    $order_id = paypal_create_order($server_total, $description);

    $_SESSION['pending_payment'] = [
        'order_id'   => $order_id,
        'items'      => $items,
        'total'      => $server_total,
        'note'       => $note,
        'user_id'    => current_user_id(),
        'student_id' => $student_id,
    ];

    echo json_encode(['id' => $order_id]);
} catch (RuntimeException $e) {
    log_event('error', 'payment', 'PayPal order create failed', ['message' => $e->getMessage()]);
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}
