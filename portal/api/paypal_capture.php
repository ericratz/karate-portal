<?php
// Called via fetch() after the user approves the payment in the PayPal popup
// Captures the payment and logs it to the database

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/paypal_items.php';
require_login();

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

// CSRF check for fetch()-based requests
$csrf_token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $csrf_token)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid request token']);
    exit;
}

$input    = json_decode((string) file_get_contents('php://input'), true);
$order_id = is_array($input) ? ($input['orderID'] ?? '') : '';

// Validate against session — prevents a user from submitting a foreign order ID
$pending = $_SESSION['pending_payment'] ?? null;
if (!$pending || $pending['order_id'] !== $order_id || $pending['user_id'] !== current_user_id()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid or expired payment session']);
    exit;
}

try {
    $capture = paypal_capture_order($order_id);
} catch (RuntimeException $e) {
    log_event('critical', 'payment', 'PayPal capture result unknown — check PayPal for this order', [
        'message' => $e->getMessage(), 'order_id' => $order_id,
        'student_id' => $pending['student_id'], 'items' => $pending['items'],
    ]);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Payment capture failed — contact the instructor']);
    exit;
}

$status  = $capture['status'] ?? '';
$details = paypal_capture_details($capture);
$txn_id  = $details['id'] ?? null;
if ($status !== 'COMPLETED' || in_array($details['status'] ?? '', ['DECLINED', 'FAILED'], true)) {
    echo json_encode(['success' => false, 'error' => 'Payment not completed (status: ' . ($details['status'] ?? $status) . ')']);
    exit;
}

// Verify the captured amount matches what we set (fraud check)
$captured_amount = paypal_captured_amount($capture);
if (abs($captured_amount - $pending['total']) > 0.001) {
    log_event('critical', 'payment', 'PayPal amount mismatch', [
        'expected' => $pending['total'], 'captured' => $captured_amount, 'order_id' => $order_id,
    ]);
    echo json_encode(['success' => false, 'error' => 'Payment amount mismatch — contact the instructor']);
    exit;
}

// The money has moved. Record every item, or none and leave a loud trace.
$student_id = (int)$pending['student_id'];
try {
    $stmt = db()->prepare('SELECT id, first_name, last_name, email FROM students WHERE id = ?');
    $stmt->execute([$student_id]);
    $student = $stmt->fetch();
    if (!$student) throw new RuntimeException('Student record no longer exists');
    $student_name = trim($student['first_name'] . ' ' . $student['last_name']);
    record_paypal_payment($student_id, $student_name, $pending['items'], $txn_id, (string)$pending['note']);
} catch (Throwable $e) {
    log_event('critical', 'payment', 'PayPal payment taken but not recorded — enter it by hand', [
        'message' => $e->getMessage(), 'order_id' => $order_id, 'transaction_id' => $txn_id,
        'student_id' => $student_id, 'items' => $pending['items'],
    ]);
    unset($_SESSION['pending_payment']);
    http_response_code(500);
    echo json_encode(['success' => false,
        'error' => 'Your payment went through, but it could not be recorded here. Please do not pay again — contact the instructor.']);
    exit;
}

unset($_SESSION['pending_payment']);

if (!empty($student['email'])) {
    send_payment_receipt($student['email'], $student_name, $pending['items'], $captured_amount, 'paypal', $txn_id);
}

echo json_encode([
    'success'        => true,
    'amount'         => $captured_amount,
    'transaction_id' => $txn_id,
]);
