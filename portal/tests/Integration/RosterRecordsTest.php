<?php

use PHPUnit\Framework\TestCase;

/** Merging duplicates, saving attendance, staying active, and earning ranks. */
class RosterRecordsTest extends TestCase
{
    use Fixtures;

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    private function rankId(string $kyu_dan): int
    {
        return (int)$this->value('SELECT id FROM ranks WHERE kyu_dan = ?', $kyu_dan);
    }

    // ── Merging ──

    public function test_a_merge_keeps_what_was_on_the_duplicate(): void
    {
        $uid  = $this->makeUser('phpunit_merge');
        $real = $this->makeStudent('instructor', null, ['phone' => '801-555-0100']);
        $dup  = $this->makeStudent('guest', $uid, [
            'phone' => '801-555-0199', 'street_address' => '1 Main St', 'injury_waiver' => 1, 'injury_waiver_date' => '2026-05-01',
        ]);
        db()->prepare("INSERT INTO link_requests (user_id, student_id, request_type) VALUES (?,?,'needs_linking')")->execute([$uid, $dup]);
        db()->prepare("INSERT INTO injury_waiver_submissions (student_id, print_name, signature, signed_date) VALUES (?,'P','P','2026-05-01')")->execute([$dup]);
        db()->prepare("INSERT INTO payments (student_id, amount, payment_type, payment_method) VALUES (?,15,'registration','cash')")->execute([$dup]);
        $rank = $this->rankId('8th Kyu');
        $add  = db()->prepare('INSERT INTO student_ranks (student_id, rank_id, achieved_date) VALUES (?,?,?)');
        $add->execute([$real, $rank, '2020-01-01']);
        $add->execute([$dup, $rank, '2026-01-01']);
        $class = $this->makeClass('2099-01-03');
        $att   = db()->prepare('INSERT INTO attendance (student_id, session_id, present) VALUES (?,?,?)');
        $att->execute([$real, $class, 0]);
        $att->execute([$dup, $class, 1]);

        db()->beginTransaction();
        $this->assertSame($dup, link_user_to_student($uid, $real));
        db()->commit();

        $this->assertFalse($this->value('SELECT id FROM students WHERE id = ?', $dup));
        $this->assertSame("$uid|instructor|801-555-0100|1 Main St|1|2026-05-01", $this->value(
            "SELECT CONCAT_WS('|', user_id, student_type, phone, street_address, injury_waiver, injury_waiver_date)
             FROM students WHERE id = ?", $real
        ));
        $this->assertSame(1, (int)$this->value('SELECT COUNT(*) FROM injury_waiver_submissions WHERE student_id = ?', $real));
        $this->assertSame(1, (int)$this->value('SELECT COUNT(*) FROM payments WHERE student_id = ?', $real));
        $this->assertSame('2020-01-01', $this->value('SELECT achieved_date FROM student_ranks WHERE student_id = ?', $real));
        $this->assertSame(1, (int)$this->value('SELECT present FROM attendance WHERE student_id = ?', $real));
    }

    public function test_an_ordinary_record_is_unlinked_not_merged(): void
    {
        $uid = $this->makeUser('phpunit_move');
        $old = $this->makeStudent('student', $uid);
        $new = $this->makeStudent('student');
        $this->assertNull(link_user_to_student($uid, $new));
        $this->assertNull($this->value('SELECT user_id FROM students WHERE id = ?', $old));
        $this->assertSame($uid, (int)$this->value('SELECT user_id FROM students WHERE id = ?', $new));
    }

    public function test_the_database_refuses_two_records_on_one_login(): void
    {
        $uid = $this->makeUser('phpunit_two');
        $this->makeStudent('student', $uid);
        $this->expectException(PDOException::class);
        $this->makeStudent('student', $uid);
    }

    public function test_clearing_a_profile_email_keeps_the_logins_email(): void
    {
        $uid = $this->makeUser('phpunit_mail', false, 'keep@example.com');
        sync_login_identity($uid, 'New', 'Name', '');
        $this->assertSame('New|keep@example.com', $this->value("SELECT CONCAT_WS('|', first_name, email) FROM users WHERE id = ?", $uid));
        sync_login_identity($uid, 'New', 'Name', 'new@example.com');
        $this->assertSame('new@example.com', $this->value('SELECT email FROM users WHERE id = ?', $uid));
    }

    // ── Attendance ──

    /** @return int[] who is present, in id order */
    private function present(string $date): array
    {
        $q = db()->prepare(
            'SELECT a.student_id FROM attendance a JOIN class_sessions cs ON cs.id = a.session_id
             WHERE cs.session_date = ? AND a.present = 1 ORDER BY a.student_id'
        );
        $q->execute([$date]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    public function test_a_check_in_made_while_the_sheet_was_open_survives(): void
    {
        $date = $this->madeDates[] = '2099-01-10';
        [$a, $b, $phone] = [$this->makeStudent(), $this->makeStudent(), $this->makeStudent()];
        save_class_attendance($date, 'class', [$a], [], [], null);
        // sheet opens showing $a; $phone checks in; then $a is swapped for $b
        db()->prepare('INSERT INTO attendance (student_id, session_id, present) VALUES (?,?,1)')
             ->execute([$phone, get_or_create_session($date)]);
        $this->assertSame(2, save_class_attendance($date, 'class', [$b], [$a], [], null));
        $this->assertSame([$b, $phone], $this->present($date));
    }

    public function test_somebody_deleted_since_does_not_wipe_the_class(): void
    {
        $date = $this->madeDates[] = '2099-01-11';
        $a = $this->makeStudent();
        $this->assertSame(1, save_class_attendance($date, 'class', [$a, 999999999], [], [], null));
        $this->assertSame([$a], $this->present($date));
    }

    public function test_unticking_everybody_removes_the_class(): void
    {
        $date = $this->madeDates[] = '2099-01-12';
        $a = $this->makeStudent();
        save_class_attendance($date, 'class', [$a], [], [], null);
        $this->assertSame(0, save_class_attendance($date, 'class', [], [$a], [], null));
        $this->assertFalse($this->value('SELECT id FROM class_sessions WHERE session_date = ?', $date));
    }

    public function test_an_inactive_teacher_stays_on_a_class_they_taught(): void
    {
        $date = $this->madeDates[] = '2099-01-13';
        $a = $this->makeStudent();
        $teacher = $this->makeStudent('instructor');
        save_class_attendance($date, 'class', [$a], [], ["s:$teacher"], null);
        db()->prepare('UPDATE students SET active = 0 WHERE id = ?')->execute([$teacher]);
        save_class_attendance($date, 'seminar', [$a], [$a], ["s:$teacher"], null);

        $session = (int)$this->value('SELECT id FROM class_sessions WHERE session_date = ?', $date);
        $this->assertSame(["s:$teacher"], session_instructor_keys($session));
        $this->assertContains("s:$teacher", array_column(instructor_options(["s:$teacher"]), 'key'));
        $this->assertNotContains("s:$teacher", array_column(instructor_options(), 'key'));
        // …but may not be added to a class they were not down for
        $this->assertSame([], filter_instructor_keys(["s:$teacher"]));
    }

    public function test_the_first_check_in_names_the_usual_teacher(): void
    {
        $date = $this->madeDates[] = '2099-01-14';
        $id = get_or_create_session($date);
        $this->assertSame($id, get_or_create_session($date));
        $this->assertSame(default_instructor_keys(), session_instructor_keys($id));
    }

    public function test_a_class_recorded_since_the_page_loaded_is_left_alone(): void
    {
        $sid = $this->makeStudent();
        [$old, $new] = [$this->makeClass('2099-01-15'), $this->makeClass('2099-01-16')];
        $att = db()->prepare('INSERT INTO attendance (student_id, session_id, present) VALUES (?,?,1)');
        $att->execute([$sid, $old]);
        $att->execute([$sid, $new]);
        save_student_attendance($sid, [], [$old], null);
        $this->assertSame([], $this->present('2099-01-15'));
        $this->assertSame([$sid], $this->present('2099-01-16'));
    }

    public function test_teaching_counts_as_being_active(): void
    {
        $uid     = $this->makeUser('phpunit_teacher', true);
        $teacher = $this->makeStudent('instructor', null, ['active' => 0]);
        $byLogin = $this->makeStudent('instructor', $uid, ['active' => 0]);
        $absent  = $this->makeStudent('instructor');
        $class   = $this->makeClass('2099-01-17');
        set_session_instructors($class, ["s:$teacher", "u:$uid"]);

        db()->beginTransaction();   // do not disturb anybody else's status
        apply_auto_inactive();
        $active = array_map(fn(int $id) => (int)$this->value('SELECT active FROM students WHERE id = ?', $id), [$teacher, $byLogin, $absent]);
        db()->rollBack();
        $this->assertSame([1, 1, 0], $active);
        $this->assertTrue(student_recently_active($teacher));
        $this->assertFalse(student_recently_active($absent));
    }

    // ── Ranks ──

    private function rank(int $sid, string $kyu_dan): string
    {
        return (string)$this->value(
            "SELECT CONCAT_WS('|', achieved_date, cert_number) FROM student_ranks WHERE student_id = ? AND rank_id = ?",
            $sid, $this->rankId($kyu_dan)
        );
    }

    public function test_a_passed_test_earns_a_certificate_number_never_used_before(): void
    {
        $sid = $this->makeStudent();
        award_test_rank($sid, $this->rankId('8th Kyu'), '2026-03-01');
        [, $first] = explode('|', $this->rank($sid, '8th Kyu'));
        $this->assertMatchesRegularExpression('/^SKSD-\d{4,}$/', $first);

        revoke_test_rank($sid, $this->rankId('8th Kyu'), '2026-03-01');
        award_test_rank($sid, $this->rankId('7th Kyu'), '2026-04-01');
        [, $second] = explode('|', $this->rank($sid, '7th Kyu'));
        $this->assertSame((int)substr($first, 5) + 1, (int)substr($second, 5));
    }

    public function test_a_date_corrected_by_hand_survives_editing_the_test(): void
    {
        $sid = $this->makeStudent();
        $rank = $this->rankId('8th Kyu');
        award_test_rank($sid, $rank, '2026-03-01');
        // the test's own date is fixed: the rank follows it
        award_test_rank($sid, $rank, '2026-03-08', '2026-03-01');
        $this->assertStringStartsWith('2026-03-08|', $this->rank($sid, '8th Kyu'));
        // the rank is corrected by hand: editing the test leaves it
        db()->prepare("UPDATE student_ranks SET achieved_date = '2026-03-15' WHERE student_id = ?")->execute([$sid]);
        award_test_rank($sid, $rank, '2026-03-08', '2026-03-08');
        award_test_rank($sid, $rank, '2026-03-09', '2026-03-08');
        $this->assertStringStartsWith('2026-03-15|', $this->rank($sid, '8th Kyu'));
    }
}
