<?php

use PHPUnit\Framework\TestCase;

/** Signing up, signing in with a second factor, and staying signed in. */
class SignInTest extends TestCase
{
    use Fixtures;

    #[\Override]
    protected function setUp(): void
    {
        $_SESSION = [];
        $_COOKIE  = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    private function register(array $sel, array $matches): array
    {
        $done = complete_registration([
            'username' => 'phpunit_reg_' . bin2hex(random_bytes(4)), 'password_hash' => 'phpunit-not-a-real-hash',
            'email' => 'phpunit_reg@example.com', 'first_name' => 'Phpunit', 'last_name' => 'Register',
            'date_of_birth' => '1990-01-01',
        ], $sel, $matches);
        $this->madeUsers[] = $done['user_id'];
        return $done;
    }

    // ── Sign-up ──

    public function test_a_record_that_was_never_offered_cannot_be_claimed(): void
    {
        $victim = $this->makeStudent('instructor');
        $offered = $this->makeStudent();
        try {
            $this->register(['type' => 'claim', 'student_id' => $victim], [['id' => $offered]]);
            $this->fail('The claim went through');
        } catch (RegistrationError $e) {
            $this->assertStringContainsString('from the list', $e->getMessage());
        }
        $this->assertNull($this->value('SELECT user_id FROM students WHERE id = ?', $victim));
    }

    /** @dataProvider automaticTypes */
    public function test_students_parents_and_guests_are_linked_at_once(string $type): void
    {
        $sid  = $this->makeStudent($type);
        $done = $this->register(['type' => 'claim', 'student_id' => $sid], [['id' => $sid]]);

        $this->assertSame('claimed_existing', $done['alert_type']);
        $this->assertSame($done['user_id'], (int)$this->value('SELECT user_id FROM students WHERE id = ?', $sid));
        $this->assertSame($type, role_for_user($done['user_id'], false));
    }

    public static function automaticTypes(): array
    {
        return [['guest'], ['student'], ['parent']];
    }

    public function test_an_instructor_claim_waits_for_an_admin(): void
    {
        $sid  = $this->makeStudent('instructor');
        $done = $this->register(['type' => 'claim', 'student_id' => $sid], [['id' => $sid]]);

        $this->assertSame('needs_linking', $done['alert_type']);
        $this->assertNull($this->value('SELECT user_id FROM students WHERE id = ?', $sid));
        $this->assertSame('guest', role_for_user($done['user_id'], false));
        $this->assertSame($sid, (int)$this->value(
            'SELECT claimed_student_id FROM link_requests WHERE user_id = ? AND resolved = 0', $done['user_id']
        ));

        // The admin confirms it: one record, instructor access, request closed
        db()->beginTransaction();
        link_user_to_student($done['user_id'], $sid);
        db()->commit();
        $this->assertSame('instructor', role_for_user($done['user_id'], false));
        $this->assertSame(1, (int)$this->value('SELECT COUNT(*) FROM students WHERE user_id = ?', $done['user_id']));
        $this->assertSame(1, (int)$this->value('SELECT resolved FROM link_requests WHERE user_id = ?', $done['user_id']));
    }

    // ── Second factor ──

    public function test_every_sign_in_route_asks_an_enrolled_admin_for_a_code(): void
    {
        $uid = $this->makeUser('phpunit_admin', true);
        twofa_enable($uid, 'JBSWY3DPEHPK3PXP');

        // What google-callback.php calls once Google has vouched for the email
        $this->assertSame('twofa', complete_login($uid, 'phpunit_admin', true, 'google_login_success'));
        $this->assertNull(current_user_id());
        $this->assertSame($uid, twofa_pending()['user_id'] ?? null);
    }

    public function test_google_sign_in_does_not_set_up_a_session_of_its_own(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../google-callback.php');
        $this->assertStringContainsString('complete_login(', $src);
        $this->assertStringNotContainsString("\$_SESSION['user_id']", $src);
    }

    // ── Staying signed in ──

    public function test_a_deactivated_login_is_signed_out(): void
    {
        $uid = $this->makeUser('phpunit_off');
        $_SESSION = ['user_id' => $uid, 'role' => 'student', 'csrf_token' => 'x'];
        refresh_session();
        $this->assertSame($uid, current_user_id());

        db()->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$uid]);
        refresh_session();
        $this->assertSame([], $_SESSION);
    }

    public function test_a_deleted_login_is_signed_out(): void
    {
        $uid = $this->makeUser('phpunit_gone');
        $_SESSION = ['user_id' => $uid, 'role' => 'admin'];
        db()->prepare('DELETE FROM users WHERE id = ?')->execute([$uid]);
        refresh_session();
        $this->assertNull(current_user_id());
    }

    public function test_a_changed_role_takes_effect_at_once(): void
    {
        $uid = $this->makeUser('phpunit_role');
        $sid = $this->makeStudent('instructor', $uid);
        $_SESSION = ['user_id' => $uid, 'role' => 'instructor'];
        db()->prepare("UPDATE students SET student_type = 'student' WHERE id = ?")->execute([$sid]);
        refresh_session();
        $this->assertTrue(has_role('student'));
    }
}
