<?php
// What to do with each PayPal webhook event. Kept apart from the endpoint
// (api/paypal_webhook.php), which only checks the signature.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/subscriptions.php';

/** A string field from an event, '' for anything else a payload might hold. */
function event_str(array $data, string $key): string {
    return is_scalar($data[$key] ?? null) ? (string)$data[$key] : '';
}

/**
 * Apply one verified event. Returns false for a repeat of one already applied.
 *
 * The event id and its effects are saved together: if anything fails, neither
 * is kept, the exception reaches the endpoint, and PayPal delivers it again.
 */
function handle_paypal_event(array $event): bool {
    $db = db();
    $db->beginTransaction();
    try {
        $type     = event_str($event, 'event_type');
        $event_id = event_str($event, 'id');
        if ($event_id !== '') {
            // The UNIQUE key makes the first delivery win, even against a
            // second one arriving at the same moment.
            $ins = $db->prepare('INSERT IGNORE INTO webhook_events (event_id, event_type) VALUES (?,?)');
            $ins->execute([$event_id, $type]);
            if ($ins->rowCount() === 0) {
                $db->rollBack();
                log_event('info', 'payment', 'PayPal webhook replay dropped', [
                    'event_id' => $event_id, 'event_type' => $type,
                ]);
                return false;
            }
        }
        apply_paypal_event($type, is_array($event['resource'] ?? null) ? $event['resource'] : []);
        $db->commit();
        return true;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

function apply_paypal_event(string $type, array $resource): void {
    switch ($type) {
        case 'BILLING.SUBSCRIPTION.ACTIVATED':
            // Events can arrive out of order; a cancellation is final
            db()->prepare(
                "UPDATE subscriptions SET status = 'active' WHERE paypal_subscription_id = ? AND status <> 'cancelled'"
            )->execute([event_str($resource, 'id')]);
            break;

        case 'BILLING.SUBSCRIPTION.CANCELLED':
        case 'BILLING.SUBSCRIPTION.EXPIRED':
        case 'BILLING.SUBSCRIPTION.SUSPENDED':
            set_subscription_status(event_str($resource, 'id'),
                strtolower(str_replace('BILLING.SUBSCRIPTION.', '', $type)));
            break;

        case 'PAYMENT.SALE.COMPLETED':
            // Fired for every successful subscription charge
            record_subscription_charge($resource);
            break;
    }
}

function record_subscription_charge(array $sale): void {
    $sub_id = event_str($sale, 'billing_agreement_id');
    $txn_id = event_str($sale, 'id');
    $amount = is_array($sale['amount'] ?? null) ? (float)event_str($sale['amount'], 'total') : 0.0;
    if ($sub_id === '' || $amount <= 0) return;

    // Whatever status we hold: PayPal has taken the money, so it is recorded.
    $row = db()->prepare('SELECT student_id FROM subscriptions WHERE paypal_subscription_id = ?');
    $row->execute([$sub_id]);
    $student_id = $row->fetchColumn();
    if ($student_id === false) {
        log_event('critical', 'payment', 'PayPal auto-pay charge for an unknown subscription', [
            'subscription_id' => $sub_id, 'transaction_id' => $txn_id, 'amount' => $amount,
        ]);
        return;
    }
    db()->prepare("UPDATE subscriptions SET status = 'active' WHERE paypal_subscription_id = ? AND status = 'pending'")
         ->execute([$sub_id]);

    if ($txn_id !== '') {
        $dup = db()->prepare("SELECT id FROM payments WHERE transaction_id = ? AND payment_method = 'paypal_subscription'");
        $dup->execute([$txn_id]);
        if ($dup->fetch()) return;
    }

    // Date it when PayPal charged, not when the notice got through
    $charged = strtotime(event_str($sale, 'create_time')) ?: time();
    db()->prepare(
        "INSERT INTO payments
         (student_id, amount, payment_type, payment_method, transaction_id, payment_date, month_covered)
         VALUES (?, ?, 'monthly_tuition', 'paypal_subscription', ?, ?, ?)"
    )->execute([
        (int)$student_id, $amount, $txn_id ?: null, date('Y-m-d H:i:s', $charged), date('Y-m-01', $charged),
    ]);
}
