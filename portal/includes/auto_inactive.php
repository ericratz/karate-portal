<?php
// Active/inactive follows the last 3 months of classes. Called from any page
// that displays the student roster so statuses are always current without
// waiting for the nightly cron. Only touches students where active_override IS NULL.

require_once __DIR__ . '/db.php';

/**
 * Everybody who attended or taught a class in the last 3 months. Teaching
 * counts whether the class names the roster record or that person's login.
 */
const RECENTLY_ACTIVE_SQL =
    'SELECT a.student_id
       FROM attendance a JOIN class_sessions cs ON cs.id = a.session_id
      WHERE a.present = 1 AND cs.session_date >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)
     UNION
     SELECT s.id
       FROM class_session_instructors csi
       JOIN class_sessions cs ON cs.id = csi.session_id
       JOIN students s ON s.id = csi.student_id OR s.user_id = csi.user_id
      WHERE cs.session_date >= DATE_SUB(CURDATE(), INTERVAL 3 MONTH)';

function student_recently_active(int $student_id): bool {
    $stmt = db()->prepare('SELECT 1 FROM (' . RECENTLY_ACTIVE_SQL . ') recent WHERE student_id = ?');
    $stmt->execute([$student_id]);
    return (bool)$stmt->fetchColumn();
}

function apply_auto_inactive(): void {
    // The inner SELECT is wrapped so MySQL may read students while updating it
    $recent = 'SELECT student_id FROM (' . RECENTLY_ACTIVE_SQL . ') recent';
    db()->exec("UPDATE students SET active = 0 WHERE active_override IS NULL AND active = 1 AND id NOT IN ($recent)");
    db()->exec("UPDATE students SET active = 1 WHERE active_override IS NULL AND active = 0 AND id IN ($recent)");
}
