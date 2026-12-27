<?php
// Shared helpers for the registration flow (register.php and google-register.php)

function mask_email(string $email): string {
    if (strpos($email, '@') === false) return '***';
    $parts  = explode('@', $email, 2);
    $local  = $parts[0];
    $domain = $parts[1] ?? '';
    return substr($local, 0, 1) . '***@' . $domain;
}

function find_matches(string $first, string $last, string $dob, string $email): array {
    $stmt = db()->prepare(
        'SELECT s.id, s.first_name, s.last_name, s.date_of_birth,
                s.city_state_zip, s.email, s.student_type,
                (SELECT r.name FROM student_ranks sr
                 JOIN ranks r ON r.id = sr.rank_id
                 WHERE sr.student_id = s.id
                 ORDER BY r.rank_order DESC LIMIT 1) AS rank_name
         FROM students s
         WHERE s.user_id IS NULL
           AND (
               (LOWER(s.first_name) = LOWER(?) AND LOWER(s.last_name) = LOWER(?))
               OR (? != \'\' AND s.date_of_birth IS NOT NULL AND s.date_of_birth = ?)
               OR (? != \'\' AND s.email IS NOT NULL AND s.email != \'\' AND LOWER(s.email) = LOWER(?))
           )
         ORDER BY
             (LOWER(s.first_name) = LOWER(?) AND LOWER(s.last_name) = LOWER(?)) DESC,
             s.first_name, s.last_name'
    );
    $stmt->execute([$first, $last, $dob, $dob, $email, $email, $first, $last]);
    return $stmt->fetchAll();
}

/** A sign-up problem worth showing to the visitor; anything else is only logged. */
class RegistrationError extends Exception {}

/** The offered match with this id, or null if it was never offered to this visitor. */
function offered_match(array $matches, int $student_id): ?array {
    foreach ($matches as $m) {
        if ((int)$m['id'] === $student_id) return $m;
    }
    return null;
}

/** Records that carry staff access: an admin must confirm who is claiming one. */
function claim_needs_approval(string $student_type): bool {
    return in_array($student_type, ['instructor', 'admin'], true);
}

/**
 * Create the login and connect it to a roster record.
 *
 * A claimed student, parent or guest record is linked straight away. A claimed
 * instructor record is not: the person gets a temporary guest record, and the
 * dashboard's Needs Manual Linking list asks an admin to confirm the merge.
 *
 * @param array $reg     validated form data, password already hashed
 * @param array $sel     ['type' => claim|new|not_listed, 'student_id' => ?int]
 * @param array $matches the records offered to this visitor
 * @return array{user_id:int, alert_type:string}
 */
function complete_registration(array $reg, array $sel, array $matches): array {
    $claimed_id = $sel['type'] === 'claim' ? (int)$sel['student_id'] : 0;
    if ($claimed_id && offered_match($matches, $claimed_id) === null) {
        log_event('warning', 'security', 'Sign-up claimed a record it was not offered', ['student_id' => $claimed_id]);
        throw new RegistrationError('Please select your record from the list.');
    }

    $db = db();
    $db->beginTransaction();
    try {
        $needs_approval = false;
        if ($claimed_id) {
            $rs = $db->prepare('SELECT student_type FROM students WHERE id = ? AND user_id IS NULL FOR UPDATE');
            $rs->execute([$claimed_id]);
            $type = $rs->fetchColumn();
            if ($type === false) {
                throw new RegistrationError('That student record was already claimed. Please go back and try again.');
            }
            $needs_approval = claim_needs_approval((string)$type);
        }

        try {
            $db->prepare(
                'INSERT INTO users (username, password_hash, email, first_name, last_name, date_of_birth, last_login)
                 VALUES (?, ?, ?, ?, ?, ?, NOW())'
            )->execute([
                $reg['username'], $reg['password_hash'], $reg['email'],
                $reg['first_name'], $reg['last_name'], $reg['date_of_birth'] ?: null,
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() == 23000) {
                throw new RegistrationError('That username is already taken. Please choose another.');
            }
            throw $e;
        }
        $user_id = (int)$db->lastInsertId();

        if ($claimed_id && !$needs_approval) {
            $db->prepare('UPDATE students SET user_id = ? WHERE id = ?')->execute([$user_id, $claimed_id]);
            $student_id = $claimed_id;
            $alert_type = 'claimed_existing';
        } else {
            $db->prepare(
                'INSERT INTO students
                     (user_id, first_name, last_name, date_of_birth, email,
                      student_type, registration_date, waiver_signed, injury_waiver, active)
                 VALUES (?, ?, ?, ?, ?, \'guest\', CURDATE(), 0, 0, 1)'
            )->execute([
                $user_id, $reg['first_name'], $reg['last_name'], $reg['date_of_birth'] ?: null, $reg['email'],
            ]);
            $student_id = (int)$db->lastInsertId();
            $alert_type = $sel['type'] === 'new' ? 'new_student' : 'needs_linking';
        }

        $db->prepare(
            'INSERT INTO link_requests (user_id, student_id, claimed_student_id, request_type) VALUES (?, ?, ?, ?)'
        )->execute([$user_id, $student_id, $needs_approval ? $claimed_id : null, $alert_type]);

        $db->commit();
        return ['user_id' => $user_id, 'alert_type' => $alert_type];
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
