<?php
// Keeps students.student_type in step with registration payments when an admin
// edits or deletes a payment. Shared by the Payments page and the student editor.

require_once __DIR__ . '/db.php';

/**
 * Call after a payment has been recorded, edited or deleted. Only guest and
 * student ever change here: parents and instructors keep their type.
 *
 * Only a change that involves a registration payment can alter somebody's
 * status. Running the check on every payment — as this once did — demoted any
 * student with no registration payment on record (exempt, or registered before
 * the portal existed) to guest as soon as an unrelated tuition payment of
 * theirs was corrected or removed.
 *
 * @param string      $old_type payment_type before the change
 * @param string|null $new_type payment_type after an edit; null for a delete
 */
function sync_registration_status(int $student_id, string $old_type, ?string $new_type = null): void {
    if ($new_type === 'registration') {
        db()->prepare("UPDATE students SET student_type='student' WHERE id=? AND student_type='guest'")
             ->execute([$student_id]);
        return;
    }
    if ($old_type !== 'registration') return;

    // A registration payment went away — back to guest if it was the last one
    $stmt = db()->prepare("SELECT COUNT(*) FROM payments WHERE student_id=? AND payment_type='registration'");
    $stmt->execute([$student_id]);
    if ((int)$stmt->fetchColumn() === 0) {
        db()->prepare("UPDATE students SET student_type='guest' WHERE id=? AND student_type='student'")
             ->execute([$student_id]);
    }
}
