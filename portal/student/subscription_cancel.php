<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/subscriptions.php';
require_login();
// Only a submitted form may cancel: a plain link carries no CSRF token
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    redirect(has_role('parent') ? '/parent/pay.php' : '/student/profile_edit.php');
}
verify_csrf();

$student = db()->prepare('SELECT id FROM students WHERE user_id = ?');
$student->execute([current_user_id()]);
$own_id = (int)$student->fetchColumn();

if (!$own_id) {
    header('Location: index.php');
    exit;
}

// Target defaults to the caller's own record; parents may cancel a linked child's
$student_id = post_int('student_id') ?: $own_id;
if ($student_id !== $own_id) {
    $ch = db()->prepare(
        'SELECT 1 FROM student_guardians WHERE parent_student_id = ? AND child_student_id = ?'
    );
    $ch->execute([$own_id, $student_id]);
    if (!$ch->fetchColumn()) {
        log_event('warning', 'security', 'Subscription cancel attempted for non-family student', [
            'user_id' => current_user_id(), 'target_student_id' => $student_id,
        ]);
        header('Location: index.php');
        exit;
    }
}

$result = 'cancelled';
try {
    cancel_subscriptions($student_id);
} catch (RuntimeException $e) {
    log_event('error', 'payment', 'PayPal subscription cancel failed', [
        'message' => $e->getMessage(), 'student_id' => $student_id,
    ]);
    $result = 'cancel_failed';
}

redirect((has_role('parent') ? '/parent/pay.php' : '/student/profile_edit.php') . "?autopay=$result");
