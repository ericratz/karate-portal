<?php
// Who has paid tuition for a month, and who does not owe it. Shared by the
// admin dashboard's Tuition Unpaid list and the family Pay page.

require_once __DIR__ . '/db.php';

/**
 * The month a tuition payment is for: the month chosen when it was paid, or
 * the month of the payment itself where none was recorded.
 */
const TUITION_MONTH_SQL = "COALESCE(DATE_FORMAT(month_covered, '%Y-%m-01'), DATE_FORMAT(payment_date, '%Y-%m-01'))";

/** A waiver that applies today. */
const CURRENT_WAIVER_SQL = 'active = 1 AND (expires_date IS NULL OR expires_date >= CURDATE())';

/**
 * Students whose tuition for $month is paid.
 * @param string $month first of the month, YYYY-MM-01
 * @return int[]
 */
function tuition_paid_ids(string $month): array {
    $stmt = db()->prepare(
        "SELECT DISTINCT student_id FROM payments
         WHERE payment_type = 'monthly_tuition' AND " . TUITION_MONTH_SQL . ' = ?'
    );
    $stmt->execute([$month]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Students currently exempt from tuition ('all' covers every fee).
 * @return int[]
 */
function tuition_exempt_ids(): array {
    return array_map('intval', db()->query(
        "SELECT DISTINCT student_id FROM payment_waivers
         WHERE waiver_type IN ('monthly_tuition','all') AND " . CURRENT_WAIVER_SQL
    )->fetchAll(PDO::FETCH_COLUMN));
}
