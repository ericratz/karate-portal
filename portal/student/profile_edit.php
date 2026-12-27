<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/account_link.php';
require_login();

$user_id  = current_user_id();
$msg      = $error = '';
$pw_msg   = $pw_error = '';

// Load student record
$student = db()->prepare('SELECT * FROM students WHERE user_id = ?');
$student->execute([$user_id]);
$student = $student->fetch();

// ── Change password ───────────────────────────────────────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { verify_csrf(); }

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['change_password'])) {
    $current  = post_str('current_password');
    $new      = post_str('new_password');
    $confirm  = post_str('confirm_password');

    $user = db()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $user->execute([$user_id]);
    $user = $user->fetch();

    if (!password_verify($current, $user['password_hash'])) {
        $pw_error = 'Current password is incorrect.';
    } elseif (strlen($new) < 8) {
        $pw_error = 'New password must be at least 8 characters.';
    } elseif ($new !== $confirm) {
        $pw_error = 'New passwords do not match.';
    } else {
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
             ->execute([password_hash($new, PASSWORD_BCRYPT), $user_id]);
        header('Location: profile_edit.php?pw_changed=1');
        exit;
    }
}

if (isset($_GET['pw_changed'])) $pw_msg = 'Password updated successfully.';
if (isset($_GET['saved']))      $msg    = 'Profile saved successfully.';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !isset($_POST['change_password'])) {
    $first        = trim(post_str('first_name'));
    $last         = trim(post_str('last_name'));
    $dob          = post_str('date_of_birth');
    $phone        = trim(post_str('phone'));
    $email        = trim(post_str('email'));
    $ec_name      = trim(post_str('ec_name'));
    $ec_phone     = trim(post_str('ec_phone'));
    $street       = trim(post_str('street_address'));
    $csz          = trim(post_str('city_state_zip'));
    $medical_note = trim(post_str('medical_note'));
    $uniform_size = trim(post_str('uniform_size'));
    $belt_size    = trim(post_str('belt_size'));

    if (!$first || !$last || !$dob || !$email) {
        $error = 'First name, last name, date of birth, and email are required.';
    } else {
        if ($student) {
            db()->prepare(
                'UPDATE students SET
                    first_name=?, last_name=?, date_of_birth=?,
                    phone=?, email=?,
                    emergency_contact_name=?, emergency_contact_phone=?,
                    street_address=?, city_state_zip=?,
                    medical_note=?, uniform_size=?, belt_size=?
                 WHERE user_id=?'
            )->execute([$first,$last,$dob,$phone,$email,$ec_name,$ec_phone,$street?:null,$csz?:null,$medical_note?:null,$uniform_size?:null,$belt_size?:null,$user_id]);
        } else {
            db()->prepare(
                'INSERT INTO students
                 (user_id,first_name,last_name,date_of_birth,phone,email,
                  emergency_contact_name,emergency_contact_phone,
                  registration_date,student_type,active)
                 VALUES (?,?,?,?,?,?,?,?,CURDATE(),"guest",1)'
            )->execute([$user_id,$first,$last,$dob,$phone,$email,$ec_name,$ec_phone]);
        }
        // Also update users table name
        sync_login_identity((int)$user_id, $first, $last, $email);

        // Stay on this page — index.php is now a SPA redirect stub, so a
        // ?saved=1 flag sent there would never render
        header('Location: profile_edit.php?saved=1');
        exit;
    }
} // end profile POST

// Auto-pay status
$sub_stmt = db()->prepare(
    "SELECT paypal_subscription_id FROM subscriptions WHERE student_id=? AND status='active' LIMIT 1"
);
$sub_stmt->execute([$student['id'] ?? 0]);
$active_subscription = $student ? $sub_stmt->fetchColumn() : false;

$autopay_key = $_GET['autopay'] ?? '';
switch ($autopay_key) {
    case 'cancelled': $autopay_msg = ['type' => 'success', 'text' => 'Monthly auto-pay has been cancelled.']; break;
    case 'cancel_failed': $autopay_msg = ['type' => 'danger', 'text' => 'PayPal did not accept the cancellation, so auto-pay is still on. Please try again or contact Noji.']; break;
    default:          $autopay_msg = null;
}

$page_title = 'My Profile';
include __DIR__ . '/../includes/header.php';
?>

<div class="d-flex align-items-center gap-3 mb-4">
    <h4 class="mb-0">My Profile</h4>
</div>

<?php if ($autopay_msg): ?><div class="alert alert-<?= $autopay_msg['type'] ?>"><?= $autopay_msg['text'] ?></div><?php endif; ?>
<?php if ($msg):      ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
<?php if ($error):    ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
<?php if ($pw_msg):   ?><div class="alert alert-success"><?= htmlspecialchars($pw_msg) ?></div><?php endif; ?>
<?php if ($pw_error): ?><div class="alert alert-danger"><?= htmlspecialchars($pw_error) ?></div><?php endif; ?>

<div class="row g-4">
<div class="col-md-7">
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white fw-semibold">Profile</div>
    <div class="card-body">
        <form method="post" class="row g-3">
            <?= csrf_input() ?>
            <div class="col-6">
                <label class="form-label">First Name *</label>
                <input type="text" name="first_name" class="form-control" required
                       value="<?= htmlspecialchars($student['first_name'] ?? $_SESSION['username'] ?? '') ?>">
            </div>
            <div class="col-6">
                <label class="form-label">Last Name *</label>
                <input type="text" name="last_name" class="form-control" required
                       value="<?= htmlspecialchars($student['last_name'] ?? '') ?>">
            </div>
            <div class="col-6">
                <label class="form-label">Date of Birth *</label>
                <input type="date" name="date_of_birth" class="form-control" required
                       value="<?= htmlspecialchars($student['date_of_birth'] ?? '') ?>">
            </div>
            <div class="col-6">
                <label class="form-label">Phone</label>
                <input type="tel" name="phone" class="form-control"
                       value="<?= htmlspecialchars($student['phone'] ?? '') ?>">
            </div>
            <div class="col-12">
                <label class="form-label">Email *</label>
                <input type="email" name="email" class="form-control" required
                       value="<?= htmlspecialchars($student['email'] ?? '') ?>">
            </div>
            <div class="col-6">
                <label class="form-label">Emergency Contact</label>
                <input type="text" name="ec_name" class="form-control"
                       value="<?= htmlspecialchars($student['emergency_contact_name'] ?? '') ?>">
            </div>
            <div class="col-6">
                <label class="form-label">Emergency Phone</label>
                <input type="tel" name="ec_phone" class="form-control"
                       value="<?= htmlspecialchars($student['emergency_contact_phone'] ?? '') ?>">
            </div>
            <div class="col-12">
                <label class="form-label">Street Address</label>
                <input type="text" name="street_address" class="form-control"
                       value="<?= htmlspecialchars($student['street_address'] ?? '') ?>">
            </div>
            <div class="col-12">
                <label class="form-label">City, State, ZIP</label>
                <input type="text" name="city_state_zip" class="form-control"
                       value="<?= htmlspecialchars($student['city_state_zip'] ?? '') ?>">
            </div>
            <div class="col-12"><hr class="my-1"></div>
            <div class="col-6">
                <label class="form-label">Uniform Size</label>
                <select name="uniform_size" class="form-select">
                    <option value="">— not set —</option>
                    <?php foreach (['000','00','0','1','2','3','4','5','6','7','8'] as $us): ?>
                    <option value="<?= $us ?>" <?= ($student['uniform_size'] ?? '') === $us ? 'selected' : '' ?>><?= $us ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label">Belt Size</label>
                <select name="belt_size" class="form-select">
                    <option value="">— not set —</option>
                    <?php foreach (['2','3','4','5','6','7','8'] as $bs): ?>
                    <option value="<?= $bs ?>" <?= ($student['belt_size'] ?? '') === $bs ? 'selected' : '' ?>><?= $bs ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12"><hr class="my-1"></div>
            <div class="col-12">
                <label class="form-label">Medical Note</label>
                <textarea name="medical_note" class="form-control" rows="2"
                          placeholder="Allergies, conditions, medications, etc."><?= htmlspecialchars($student['medical_note'] ?? '') ?></textarea>
            </div>
            <div class="col-12">
                <button class="btn btn-action">Save Profile</button>
            </div>
        </form>
    </div>
</div>
</div><!-- /col-md-7 -->

<!-- Change Password + Contact -->
<div class="col-md-5 d-flex flex-column gap-4">
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white d-flex justify-content-between align-items-center">
        <span class="fw-semibold">Change Password</span>
        <button class="btn btn-sm btn-danger"
                type="button"
                data-bs-toggle="collapse"
                data-bs-target="#changePasswordForm">
            Change Password
        </button>
    </div>
    <div class="collapse <?= $pw_error || $pw_msg ? 'show' : '' ?>" id="changePasswordForm">
    <div class="card-body">
        <form method="post" class="row g-3">
            <?= csrf_input() ?>
            <input type="hidden" name="change_password" value="1">
            <div class="col-12">
                <label class="form-label">Current Password *</label>
                <input type="password" name="current_password" class="form-control" required>
            </div>
            <div class="col-6">
                <label class="form-label">New Password *</label>
                <input type="password" name="new_password" class="form-control"
                       required minlength="8" placeholder="Min. 8 characters">
            </div>
            <div class="col-6">
                <label class="form-label">Confirm New Password *</label>
                <input type="password" name="confirm_password" class="form-control" required>
            </div>
            <div class="col-12">
                <button class="btn btn-action">Update Password</button>
            </div>
        </form>
    </div>
    </div><!-- /collapse -->
</div>


<!-- Auto-Pay -->
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white fw-semibold">Monthly Auto-Pay</div>
    <div class="card-body">
        <?php if ($active_subscription): ?>
            <p class="text-success fw-semibold mb-2">✓ Active</p>
            <p class="text-muted small mb-3">
                PayPal automatically charges $<?= number_format(MONTHLY_FEE, 2) ?> each month.
            </p>
            <form method="post" action="subscription_cancel.php" id="cancelAutoPayForm">
                <?= csrf_input() ?>
                <button type="submit" class="btn btn-sm btn-danger">Cancel Auto-Pay</button>
            </form>
        <?php else: ?>
            <p class="text-muted small mb-3">
                No auto-pay set up. <a href="pay.php">Set up monthly auto-pay</a> to have PayPal charge $<?= number_format(MONTHLY_FEE, 2) ?> automatically each month.
            </p>
        <?php endif; ?>
    </div>
</div>

</div><!-- /col-md-5 -->
</div><!-- /row -->

<script nonce="<?= csp_nonce() ?>">
var cancelAutoPayForm = document.getElementById('cancelAutoPayForm');
if (cancelAutoPayForm) {
    cancelAutoPayForm.addEventListener('submit', function(e) {
        if (!confirm('Cancel your monthly auto-pay? You will need to pay manually each month.')) {
            e.preventDefault();
        }
    });
}
</script>

<?php include __DIR__ . '/../includes/footer.php'; ?>

