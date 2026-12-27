<?php

/** Rows for integration tests, removed again by cleanUp(). */
trait Fixtures
{
    /** @var int[] */
    private array $madeUsers = [];
    /** @var int[] */
    private array $madeStudents = [];
    /** @var string[] */
    private array $madeDates = [];

    private function makeUser(string $name, bool $admin = false, string $email = 'phpunit@example.com'): int
    {
        db()->prepare('INSERT INTO users (username, password_hash, email, is_admin) VALUES (?,?,?,?)')
             ->execute([$name . '_' . bin2hex(random_bytes(4)), 'phpunit-not-a-real-hash', $email, (int)$admin]);
        return $this->madeUsers[] = (int)db()->lastInsertId();
    }

    private function makeStudent(string $type = 'student', ?int $user_id = null, array $extra = []): int
    {
        $row = $extra + [
            'first_name' => 'Phpunit', 'last_name' => 'Fixture', 'email' => '', 'registration_date' => '2026-01-01',
            'student_type' => $type, 'user_id' => $user_id,
        ];
        $marks = implode(',', array_fill(0, count($row), '?'));
        db()->prepare('INSERT INTO students (' . implode(',', array_keys($row)) . ") VALUES ($marks)")
             ->execute(array_values($row));
        return $this->madeStudents[] = (int)db()->lastInsertId();
    }

    private function makeClass(string $date): int
    {
        db()->prepare('INSERT INTO class_sessions (session_date) VALUES (?)')->execute([$date]);
        $this->madeDates[] = $date;
        return (int)db()->lastInsertId();
    }

    /** One value from the database. */
    private function value(string $sql, mixed ...$params): mixed
    {
        $stmt = db()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }

    private function cleanUp(): void
    {
        if (db()->inTransaction()) db()->rollBack();
        foreach ($this->madeDates as $d) db()->prepare('DELETE FROM class_sessions WHERE session_date = ?')->execute([$d]);
        foreach ($this->madeStudents as $id) {
            db()->prepare('DELETE FROM donations WHERE student_id = ?')->execute([$id]);
            db()->prepare('DELETE FROM students WHERE id = ?')->execute([$id]);
        }
        foreach ($this->madeUsers as $id) db()->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
        $_SESSION = [];
    }
}
