<?php
// Checks a PayPal payment request before any money moves. The browser says what
// is being paid for; the prices, and what counts as valid, are decided here.

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/paypal.php';
require_once __DIR__ . '/registration_status.php';
require_once __DIR__ . '/belt_helpers.php';

const PAYPAL_ITEM_TYPES   = ['monthly_tuition', 'registration', 'belt_test', 'slc_training', 'seminar', 'other', 'donation'];
const PAYPAL_USER_PRICED  = ['other', 'donation'];
const PAYPAL_MAX_AMOUNT   = 10000.00;

/** Is this a month the Pay page could have offered (with a month's leeway each side)? */
function valid_tuition_month(string $month): bool {
    for ($i = -2; $i <= 4; $i++) {
        if ($month === date('Y-m-01', mktime(0, 0, 0, (int)date('n') + $i, 1))) return true;
    }
    return false;
}

/**
 * Rebuild the requested items with server-side prices.
 *
 * Everything that will be written to the database later is checked and trimmed
 * to fit now, because after PayPal has taken the money it is too late to refuse.
 *
 * @throws InvalidArgumentException with a message for the person paying
 * @return list<array{type:string, amount:float, month_covered:?string, reason:?string, anonymous:bool}>
 */
function paypal_clean_items(mixed $raw): array {
    if (!is_array($raw) || $raw === []) throw new InvalidArgumentException('No items selected');

    $items = [];
    $seen  = [];
    foreach ($raw as $item) {
        $type = is_array($item) ? ($item['type'] ?? '') : '';
        if (!is_string($type) || !in_array($type, PAYPAL_ITEM_TYPES, true)) {
            throw new InvalidArgumentException('Invalid payment type');
        }

        if (in_array($type, PAYPAL_USER_PRICED, true)) {
            $amount = $item['amount'] ?? null;
            $amount = is_numeric($amount) ? round((float)$amount, 2) : 0.0;
            if ($amount < 0.01 || $amount > PAYPAL_MAX_AMOUNT) {
                throw new InvalidArgumentException('Please enter a valid amount');
            }
        } else {
            $amount = fee_for_type($type);
        }

        $month = null;
        if ($type === 'monthly_tuition') {
            $month = $item['month_covered'] ?? null;
            $month = is_string($month) && $month !== '' ? $month : date('Y-m-01');
            if (!valid_tuition_month($month)) {
                throw new InvalidArgumentException('Please choose the tuition month again');
            }
        }

        if (isset($seen["$type $month"])) throw new InvalidArgumentException('The same item was selected twice');
        $seen["$type $month"] = true;

        $reason = $item['reason'] ?? null;
        $reason = is_string($reason) ? mb_substr(trim($reason), 0, 255) : '';

        $items[] = [
            'type'          => $type,
            'amount'        => $amount,
            'month_covered' => $month,
            'reason'        => $reason !== '' ? $reason : null,
            'anonymous'     => !empty($item['anonymous']),
        ];
    }
    return $items;
}

function paypal_items_total(array $items): float {
    return round(array_sum(array_column($items, 'amount')), 2);
}

/**
 * Save a captured payment: one row per item, all or nothing. A capture that is
 * already on record (the browser asked twice) is not recorded again.
 *
 * @param list<array{type:string, amount:float, month_covered:?string, reason:?string, anonymous:bool}> $items
 */
function record_paypal_payment(int $student_id, string $student_name, array $items, ?string $txn_id, string $note): void {
    $db = db();
    $db->beginTransaction();
    try {
        if ($txn_id !== null) {
            $dup = $db->prepare(
                "SELECT 1 FROM payments WHERE transaction_id = ? AND payment_method = 'paypal'
                 UNION SELECT 1 FROM donations WHERE notes = ? LIMIT 1"
            );
            $dup->execute([$txn_id, "PayPal: $txn_id"]);
            if ($dup->fetchColumn()) {
                $db->rollBack();
                return;
            }
        }
        foreach ($items as $item) {
            if ($item['type'] === 'donation') {
                // Anonymous donations carry no student link or donor name
                $db->prepare(
                    "INSERT INTO donations (student_id, amount, payment_method, payment_date, donor_name, notes)
                     VALUES (?, ?, 'paypal', CURDATE(), ?, ?)"
                )->execute([
                    $item['anonymous'] ? null : $student_id,
                    $item['amount'],
                    $item['anonymous'] ? null : $student_name,
                    $txn_id !== null ? "PayPal: $txn_id" : null,
                ]);
                continue;
            }
            $db->prepare(
                "INSERT INTO payments
                 (student_id, amount, payment_type, payment_method, transaction_id, month_covered, notes)
                 VALUES (?, ?, ?, 'paypal', ?, ?, ?)"
            )->execute([
                $student_id, $item['amount'], $item['type'], $txn_id, $item['month_covered'],
                $note !== '' ? $note : $item['reason'],
            ]);
            // A paid registration fee turns a guest into a student
            sync_registration_status($student_id, $item['type'], $item['type']);
            if ($item['type'] === 'belt_test') mark_belt_fee_paid($student_id);
        }
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
