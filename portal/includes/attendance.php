<?php
// Saving attendance. Phones check in while a sheet is open on another screen,
// so a save applies what the instructor changed, not a copy of the whole page.

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/instructors.php';

/**
 * Save one class. $shown is who was marked present when the page was loaded:
 * only the differences between that and $present are applied, so a check-in
 * made in the meantime survives. Without it the list replaces what is stored.
 * All or nothing.
 *
 * @param list<int>          $present         ticked when saving
 * @param list<int>|null     $shown           ticked when the page loaded
 * @param array<array-key,mixed> $instructor_keys
 * @return int how many are present; 0 means the empty class was removed
 */
function save_class_attendance(
    string $date, string $class_type, array $present, ?array $shown, array $instructor_keys, ?int $recorded_by
): int {
    $db = db();
    $db->beginTransaction();
    try {
        $db->prepare(
            'INSERT INTO class_sessions (session_date, class_type) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE class_type = VALUES(class_type)'
        )->execute([$date, $class_type]);
        $sid_q = $db->prepare('SELECT id FROM class_sessions WHERE session_date = ? FOR UPDATE');
        $sid_q->execute([$date]);
        $session_id = (int)$sid_q->fetchColumn();

        if ($shown === null) {
            $q = $db->prepare('SELECT student_id FROM attendance WHERE session_id = ? AND present = 1');
            $q->execute([$session_id]);
            $shown = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        }

        $remove = $db->prepare('DELETE FROM attendance WHERE session_id = ? AND student_id = ?');
        foreach (array_diff($shown, $present) as $student_id) {
            $remove->execute([$session_id, $student_id]);
        }
        // SELECT rather than VALUES: somebody deleted since the page loaded is
        // skipped instead of failing the whole save
        $add = $db->prepare(
            'INSERT INTO attendance (student_id, session_id, present, recorded_by)
             SELECT id, ?, 1, ? FROM students WHERE id = ?
             ON DUPLICATE KEY UPDATE present = 1'
        );
        foreach (array_diff($present, $shown) as $student_id) {
            $add->execute([$session_id, $recorded_by, $student_id]);
        }

        set_session_instructors($session_id,
            filter_instructor_keys($instructor_keys, session_instructor_keys($session_id)));

        $count = $db->prepare('SELECT COUNT(*) FROM attendance WHERE session_id = ? AND present = 1');
        $count->execute([$session_id]);
        $saved = (int)$count->fetchColumn();
        if ($saved === 0) {
            // An empty class isn't worth keeping; the taught-by rows go with it
            $db->prepare('DELETE FROM class_sessions WHERE id = ?')->execute([$session_id]);
        }
        $db->commit();
        return $saved;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/**
 * Set one student's attendance from a list of their classes. Only the classes
 * that were on the page ($shown) are touched; one recorded since is left alone.
 *
 * @param list<int>      $present
 * @param list<int>|null $shown null = every class
 */
function save_student_attendance(int $student_id, array $present, ?array $shown, ?int $recorded_by): void {
    $ids = array_map('intval', db()->query('SELECT id FROM class_sessions')->fetchAll(PDO::FETCH_COLUMN));
    if ($shown !== null) $ids = array_intersect($ids, $shown);
    $upsert = db()->prepare(
        // recorded_by first: it compares against the old value of present
        'INSERT INTO attendance (student_id, session_id, present, recorded_by) VALUES (?,?,?,?)
         ON DUPLICATE KEY UPDATE recorded_by = IF(present = VALUES(present), recorded_by, VALUES(recorded_by)),
                                 present = VALUES(present)'
    );
    foreach ($ids as $session_id) {
        $upsert->execute([$student_id, $session_id, in_array($session_id, $present, true) ? 1 : 0, $recorded_by]);
    }
}

/**
 * Today's class for the phone check-in, created on the first arrival with the
 * same taught-by default the attendance page uses.
 */
function get_or_create_session(string $date): int {
    $ins = db()->prepare("INSERT IGNORE INTO class_sessions (session_date, class_type) VALUES (?, 'class')");
    $ins->execute([$date]);
    $created = $ins->rowCount() > 0;
    $stmt = db()->prepare('SELECT id FROM class_sessions WHERE session_date = ?');
    $stmt->execute([$date]);
    $id = (int)$stmt->fetchColumn();
    if ($created) set_session_instructors($id, default_instructor_keys());
    return $id;
}
