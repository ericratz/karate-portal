<?php

use PHPUnit\Framework\TestCase;

/** Integration tests for revoke_test_rank() — undoing the rank a test awarded. */
class RevokeTestRankTest extends TestCase
{
    private int $sid = 0;
    private int $rank = 0;

    #[\Override]
    protected function setUp(): void
    {
        $this->rank = (int)db()->query("SELECT id FROM ranks WHERE kyu_dan='8th Kyu'")->fetchColumn();
        db()->prepare(
            "INSERT INTO students (first_name, last_name, email, registration_date)
             VALUES ('Phpunit', 'Revoke', '', '2026-01-01')"
        )->execute();
        $this->sid = (int)db()->lastInsertId();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // belt_tests and student_ranks cascade with the student
        db()->prepare('DELETE FROM students WHERE id=?')->execute([$this->sid]);
        db()->prepare("DELETE FROM activity_log WHERE action='belt_revoked' AND target_id=?")->execute([$this->sid]);
    }

    private function recordRank(string $date): void
    {
        db()->prepare('INSERT INTO student_ranks (student_id, rank_id, achieved_date) VALUES (?,?,?)')
             ->execute([$this->sid, $this->rank, $date]);
    }

    private function rankDate(): ?string
    {
        $q = db()->prepare('SELECT achieved_date FROM student_ranks WHERE student_id=? AND rank_id=?');
        $q->execute([$this->sid, $this->rank]);
        return $q->fetchColumn() ?: null;
    }

    public function test_removes_the_rank_the_test_awarded(): void
    {
        $this->recordRank('2026-03-01');
        revoke_test_rank($this->sid, $this->rank, '2026-03-01');
        $this->assertNull($this->rankDate());
    }

    public function test_keeps_a_rank_recorded_by_hand_for_another_day(): void
    {
        $this->recordRank('2025-06-15');
        revoke_test_rank($this->sid, $this->rank, '2026-03-01');
        $this->assertSame('2025-06-15', $this->rankDate());
    }

    public function test_keeps_the_rank_when_another_test_still_passes(): void
    {
        $this->recordRank('2026-03-01');
        db()->prepare(
            "INSERT INTO belt_tests (student_id, test_date, rank_testing_for, result, belt_awarded)
             VALUES (?, '2026-02-01', ?, 'pass', 1)"
        )->execute([$this->sid, $this->rank]);
        revoke_test_rank($this->sid, $this->rank, '2026-03-01');
        $this->assertSame('2026-02-01', $this->rankDate());
    }
}
