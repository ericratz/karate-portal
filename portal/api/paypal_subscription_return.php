<?php
// PayPal redirects here after the student approves a subscription.
// URL contains ?subscription_id=I-XXXX

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/family.php';
require_once __DIR__ . '/../includes/subscriptions.php';
require_login();

// Both roles land back on their pay page (now the SPA pay route) so the
// success message shows next to the auto-pay list.
$is_parent = has_role('parent');
$pay_url   = app_url($is_parent ? '/parent/pay.php' : '/student/pay.php');

$sub_id = get_str('subscription_id');

if (!$sub_id) {
    header("Location: $pay_url?autopay=error");
    exit;
}

$stmt = db()->prepare('SELECT student_id FROM subscriptions WHERE paypal_subscription_id = ?');
$stmt->execute([$sub_id]);
$student_id = (int)$stmt->fetchColumn();
if (!family_can_access((int)current_user_id(), $student_id)) {
    header("Location: $pay_url?autopay=error");
    exit;
}

// Ask PayPal rather than trust the address bar. If it cannot be reached, the
// row stays pending and the webhook activates it.
try {
    if (in_array(paypal_subscription_status($sub_id), ['ACTIVE', 'APPROVED'], true)) {
        db()->prepare("UPDATE subscriptions SET status = 'active' WHERE paypal_subscription_id = ? AND status <> 'cancelled'")
             ->execute([$sub_id]);
        audit('subscription_activated', 'student', $student_id, 'sub=' . $sub_id);
    }
} catch (RuntimeException $e) {
    log_event('warning', 'payment', 'PayPal subscription not confirmed yet', ['message' => $e->getMessage()]);
}

$ok = in_array($sub_id, student_subscription_ids($student_id, 'active', 'pending'), true);
header("Location: $pay_url?autopay=" . ($ok ? 'success' : 'error'));
exit;
