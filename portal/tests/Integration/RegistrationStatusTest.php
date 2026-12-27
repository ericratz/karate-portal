<?php

use PHPUnit\Framework\TestCase;

/**
 * Integration tests for sync_registration_status().
 *
 * Regression: it used to run on every payment change, so deleting a mistaken
 * tuition payment turned a student with no registration payment on record into
 * a guest.
 */
class RegistrationStatusTest extends TestCase
{
    private int $sid = 0;

    #[\Override]
    protected function setUp(): void
    {
        db()->prepare(
            "INSERT INTO students (first_name, last_name, email, registration_date, student_type)
             VALUES ('Phpunit', 'Regstatus', '', '2026-01-01', 'student')"
        )->execute();
        $this->sid = (int)db()->lastInsertId();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // payments cascade with the student
        db()->prepare('DELETE FROM students WHERE id=?')->execute([$this->sid]);
    }

    private function type(): string
    {
        $q = db()->prepare('SELECT student_type FROM students WHERE id=?');
        $q->execute([$this->sid]);
        return (string)$q->fetchColumn();
    }

    private function setType(string $type): void
    {
        db()->prepare('UPDATE students SET student_type=? WHERE id=?')->execute([$type, $this->sid]);
    }

    private function addRegistration(): void
    {
        db()->prepare(
            "INSERT INTO payments (student_id, amount, payment_type, payment_method) VALUES (?, 20, 'registration', 'cash')"
        )->execute([$this->sid]);
    }

    public function test_deleting_tuition_does_not_demote_a_student_without_a_registration_payment(): void
    {
        sync_registration_status($this->sid, 'monthly_tuition');
        $this->assertSame('student', $this->type());
    }

    public function test_editing_tuition_does_not_demote_either(): void
    {
        sync_registration_status($this->sid, 'monthly_tuition', 'belt_test');
        $this->assertSame('student', $this->type());
    }

    public function test_deleting_the_last_registration_payment_reverts_to_guest(): void
    {
        sync_registration_status($this->sid, 'registration');
        $this->assertSame('guest', $this->type());
    }

    public function test_another_registration_payment_keeps_the_student(): void
    {
        $this->addRegistration();
        sync_registration_status($this->sid, 'registration');
        $this->assertSame('student', $this->type());
    }

    public function test_changing_registration_to_another_type_reverts_to_guest(): void
    {
        sync_registration_status($this->sid, 'registration', 'monthly_tuition');
        $this->assertSame('guest', $this->type());
    }

    public function test_changing_a_payment_to_registration_promotes_a_guest(): void
    {
        $this->setType('guest');
        sync_registration_status($this->sid, 'monthly_tuition', 'registration');
        $this->assertSame('student', $this->type());
    }

    public function test_parents_are_never_changed(): void
    {
        $this->setType('parent');
        sync_registration_status($this->sid, 'registration');
        sync_registration_status($this->sid, 'other', 'registration');
        $this->assertSame('parent', $this->type());
    }
}
