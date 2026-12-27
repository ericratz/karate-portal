<?php
// Monthly auto-pay. Shared by the family API, the two form endpoints, the
// PayPal return page, the webhook and the student editor.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/paypal.php';

function set_subscription_status(string $paypal_id, string $status): void {
    db()->prepare('UPDATE subscriptions SET status = ? WHERE paypal_subscription_id = ?')
         ->execute([$status, $paypal_id]);
}

/** @return string[] PayPal subscription ids */
function student_subscription_ids(int $student_id, string ...$statuses): array {
    $marks = implode(',', array_fill(0, count($statuses), '?'));
    $stmt  = db()->prepare(
        "SELECT paypal_subscription_id FROM subscriptions WHERE student_id = ? AND status IN ($marks) ORDER BY id"
    );
    $stmt->execute([$student_id, ...$statuses]);
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Ask PayPal what became of set-ups still marked pending, and of auto-pay it had
 * suspended (it may have resumed), and record it. A set-up
 * that was approved becomes active; one that was abandoned at PayPal's approval
 * page is closed, so it no longer blocks a fresh start. (If its old approval
 * page is somehow finished later, PayPal's webhook reopens it.)
 *
 * @throws RuntimeException when PayPal cannot be reached
 */
function settle_pending_subscriptions(int $student_id): void {
    foreach (student_subscription_ids($student_id, 'pending', 'suspended') as $paypal_id) {
        set_subscription_status($paypal_id, match (paypal_subscription_status($paypal_id)) {
            'ACTIVE', 'APPROVED' => 'active',
            'SUSPENDED'          => 'suspended',
            'CANCELLED'          => 'cancelled',
            default              => 'expired',
        });
    }
}

/**
 * Start auto-pay. Returns PayPal's approval URL, or null when this student
 * already has it.
 *
 * @param array $student id, first_name, last_name, email
 * @throws RuntimeException when PayPal refuses or cannot be reached
 */
function start_subscription(array $student, string $payer_email): ?string {
    $student_id = (int)$student['id'];
    settle_pending_subscriptions($student_id);
    if (student_subscription_ids($student_id, 'active')) return null;

    // Children often have no email of their own — fall back to the payer's
    $sub = paypal_create_subscription(
        (string)$student['first_name'], (string)$student['last_name'], $student['email'] ?: $payer_email
    );
    db()->prepare('INSERT INTO subscriptions (student_id, paypal_subscription_id, status) VALUES (?,?,?)')
         ->execute([$student_id, $sub['id'], 'pending']);
    audit('subscription_create', 'student', $student_id, 'sub=' . $sub['id']);
    return $sub['approve_url'];
}

/**
 * Cancel a student's auto-pay with PayPal. Returns false when there was none.
 *
 * @throws RuntimeException when PayPal did not accept it — auto-pay is still on
 */
function cancel_subscriptions(int $student_id): bool {
    settle_pending_subscriptions($student_id);
    $ids = student_subscription_ids($student_id, 'active', 'suspended');
    foreach ($ids as $paypal_id) {
        paypal_cancel_subscription($paypal_id);
        set_subscription_status($paypal_id, 'cancelled');
        audit('subscription_cancel', 'student', $student_id, 'sub=' . $paypal_id);
    }
    return $ids !== [];
}
