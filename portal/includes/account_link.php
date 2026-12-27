<?php
// Connecting a login to a roster record, and folding a duplicate roster record
// into the real one. Shared by the Resolve Linking, Compare & Link and User
// Profile endpoints, so all three treat a sign-up's temporary record the same.

require_once __DIR__ . '/db.php';

/** Account types from least to most access — a merge never lowers one. */
const STUDENT_TYPE_ORDER = ['guest', 'student', 'parent', 'instructor', 'admin'];

/**
 * Move everything on record $from onto record $into, then delete $from.
 * Where both have a value the record being kept wins; blanks are filled in.
 * Call inside a transaction.
 */
function merge_student_records(int $from, int $into): void {
    if ($from === $into) return;
    $load = db()->prepare('SELECT * FROM students WHERE id = ? FOR UPDATE');
    $load->execute([$from]);
    $dup = $load->fetch();
    $load->execute([$into]);
    $real = $load->fetch();
    if (!$dup || !$real) throw new RuntimeException('Student record not found');

    foreach (['injury_waiver_submissions', 'belt_tests', 'payments', 'payment_waivers',
              'student_notes', 'donations', 'subscriptions', 'link_requests'] as $table) {
        db()->prepare("UPDATE $table SET student_id = ? WHERE student_id = ?")->execute([$into, $from]);
    }
    db()->prepare('UPDATE link_requests SET claimed_student_id = ? WHERE claimed_student_id = ?')
         ->execute([$into, $from]);

    // Present on either record counts as present
    db()->prepare(
        'UPDATE attendance a JOIN attendance d ON d.session_id = a.session_id AND d.student_id = ?
         SET a.present = GREATEST(a.present, d.present) WHERE a.student_id = ?'
    )->execute([$from, $into]);
    // One row per student per rank/class: where both have one, the real record's
    // stays and the duplicate's goes with the delete below
    foreach (['student_ranks', 'attendance', 'class_session_instructors'] as $table) {
        db()->prepare("UPDATE IGNORE $table SET student_id = ? WHERE student_id = ?")->execute([$into, $from]);
    }
    db()->prepare(
        'DELETE FROM student_guardians
         WHERE (parent_student_id = ? AND child_student_id = ?) OR (parent_student_id = ? AND child_student_id = ?)'
    )->execute([$from, $into, $into, $from]);
    db()->prepare('UPDATE IGNORE student_guardians SET parent_student_id = ? WHERE parent_student_id = ?')
         ->execute([$into, $from]);
    db()->prepare('UPDATE IGNORE student_guardians SET child_student_id = ? WHERE child_student_id = ?')
         ->execute([$into, $from]);

    $values = [];
    foreach (['date_of_birth', 'phone', 'email', 'emergency_contact_name', 'emergency_contact_phone',
              'street_address', 'city_state_zip', 'notes', 'medical_note', 'uniform_size', 'belt_size'] as $col) {
        $values[$col] = ($real[$col] ?? '') !== '' ? $real[$col] : $dup[$col];
    }
    foreach (['waiver_signed' => 'waiver_date', 'injury_waiver' => 'injury_waiver_date'] as $flag => $date) {
        $source         = $real[$flag] ? $real : $dup;
        $values[$flag]  = (int)$source[$flag];
        $values[$date]  = $source[$date];
    }
    $values['active'] = max((int)$real['active'], (int)$dup['active']);
    $values['student_type'] = array_search($dup['student_type'], STUDENT_TYPE_ORDER, true)
                            > array_search($real['student_type'], STUDENT_TYPE_ORDER, true)
        ? $dup['student_type'] : $real['student_type'];

    $set = implode(', ', array_map(static fn(string $c): string => "$c = ?", array_keys($values)));
    db()->prepare("UPDATE students SET $set WHERE id = ?")->execute([...array_values($values), $into]);
    db()->prepare('DELETE FROM students WHERE id = ?')->execute([$from]);
}

/**
 * The temporary roster record a sign-up created for this login, if that is what
 * the login is still attached to.
 */
function signup_record_id(int $user_id): ?int {
    $stmt = db()->prepare(
        "SELECT s.id FROM students s
         JOIN link_requests lr ON lr.student_id = s.id AND lr.user_id = s.user_id
         WHERE s.user_id = ? AND lr.request_type IN ('new_student','needs_linking') LIMIT 1"
    );
    $stmt->execute([$user_id]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int)$id;
}

/**
 * Attach a login to a roster record. One login has one record: a temporary
 * sign-up record is merged into the chosen one, anything else is just unlinked.
 * Call inside a transaction. Returns the id of the merged record, if any.
 */
function link_user_to_student(int $user_id, int $student_id): ?int {
    $user = db()->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE');
    $user->execute([$user_id]);
    $stu = db()->prepare('SELECT id FROM students WHERE id = ? FOR UPDATE');
    $stu->execute([$student_id]);
    if (!$user->fetch() || !$stu->fetch()) throw new RuntimeException('That login or student record no longer exists.');

    $merged = signup_record_id($user_id);
    if ($merged === $student_id) $merged = null;
    if ($merged !== null) merge_student_records($merged, $student_id);

    db()->prepare('UPDATE students SET user_id = NULL WHERE user_id = ? AND id <> ?')->execute([$user_id, $student_id]);
    db()->prepare('UPDATE students SET user_id = ? WHERE id = ?')->execute([$user_id, $student_id]);
    db()->prepare(
        "UPDATE link_requests SET resolved = 1, resolved_at = NOW(), resolved_by = ?
         WHERE user_id = ? AND request_type = 'needs_linking' AND resolved = 0"
    )->execute([$_SESSION['user_id'] ?? null, $user_id]);
    return $merged;
}

/**
 * Copy a roster record's name and email to its login. A blank email leaves the
 * login's own address alone — every login needs one for password resets.
 */
function sync_login_identity(int $user_id, string $first, string $last, string $email): void {
    db()->prepare("UPDATE users SET first_name = ?, last_name = ?, email = COALESCE(NULLIF(?, ''), email) WHERE id = ?")
         ->execute([$first, $last, $email, $user_id]);
}
