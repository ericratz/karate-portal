<?php
// Creates a PayPal subscription and redirects to PayPal for approval.
// Called via form POST from student/pay.php (own record) or parent/pay.php
// (own record or a linked child, selected via the student_id field).

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/subscriptions.php';
require_login();
verify_csrf();

// In-app landing page — root-relative, so it is not tied to the hostname in
// SITE_URL. (The URLs PayPal itself calls back on must stay absolute; those
// live in includes/paypal.php.)
$back = app_url(has_role('parent') ? '/parent/pay.php' : '/student/pay.php');

$own = db()->prepare(
    'SELECT s.id, s.first_name, s.last_name, s.email FROM students s WHERE s.user_id = ?'
);
$own->execute([current_user_id()]);
$own = $own->fetch();

if (!$own) {
    header("Location: $back?autopay=no_profile");
    exit;
}

// Target defaults to the caller's own record; parents may pass a linked child
$target_id = post_int('student_id') ?: (int)$own['id'];

$allowed_ids = [(int)$own['id']];
$ch = db()->prepare('SELECT child_student_id FROM student_guardians WHERE parent_student_id = ?');
$ch->execute([(int)$own['id']]);
foreach ($ch->fetchAll(PDO::FETCH_COLUMN) as $cid) $allowed_ids[] = (int)$cid;

if (!in_array($target_id, $allowed_ids, true)) {
    log_event('warning', 'security', 'Subscription create attempted for non-family student', [
        'user_id' => current_user_id(), 'target_student_id' => $target_id,
    ]);
    header("Location: $back?autopay=error");
    exit;
}

$student = db()->prepare('SELECT id, first_name, last_name, email FROM students WHERE id = ?');
$student->execute([$target_id]);
$student = $student->fetch();

if (!$student) {
    header("Location: $back?autopay=no_profile");
    exit;
}

try {
    $approve_url = start_subscription($student, (string)($own['email'] ?? ''));
    header('Location: ' . ($approve_url ?? "$back?autopay=already"));
    exit;
} catch (RuntimeException $e) {
    log_event('error', 'payment', 'PayPal subscription create failed', ['message' => $e->getMessage(), 'student_id' => $student['id']]);
    header("Location: $back?autopay=error");
    exit;
}
