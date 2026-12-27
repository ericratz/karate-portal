<?php
// Belt advancement helpers — next rank, test homework URLs, test PDF URLs.
// Included by student dashboard and parent portal.

define('HW_BASE',        'https://noji.com/karate/class/homework/');
define('TEST_BASE',      'https://noji.com/karate/testing/');
define('HW_INDEX_ADULT', 'https://noji.com/karate/class/homework/homework.php');
define('HW_INDEX_YOUTH', 'https://noji.com/karate/class/homework/youth_homework.php');

function hw_index_url(?string $date_of_birth): string {
    if ($date_of_birth) {
        $age = (new DateTime($date_of_birth))->diff(new DateTime())->y;
        if ($age < 16) return HW_INDEX_YOUTH;
    }
    return HW_INDEX_ADULT;
}

// Test homework filenames, keyed by age group then kyu_dan.
// Some ranks share a single PDF across youth/adult; others are age-split.
function _belt_hw_file(string $kyu_dan, bool $is_youth): ?string {
    static $map = [
        'youth' => [
            '10th Kyu' => 'HW-Test-Kyu-10.pdf',
            '9th Kyu'  => 'HW-Test-Kyu-09.pdf',
            '8th Kyu'  => 'HW-Youth-Test-Kyu-08.pdf',
            '7th Kyu'  => 'HW-Youth-Test-Kyu-07.pdf',
            '6th Kyu'  => 'HW-Youth-Test-Kyu-06.pdf',
            '5th Kyu'  => 'HW-Youth-Test-Kyu-05.pdf',
            '4th Kyu'  => 'HW-Test-Kyu-04.pdf',
            '3rd Kyu'  => 'HW-Test-Kyu-03.pdf',
            '2nd Kyu'  => 'HW-Test-Kyu-02.pdf',
            '1st Kyu'  => 'HW-Test-Kyu-01.pdf',
        ],
        'adult' => [
            '10th Kyu' => 'HW-Test-Kyu-10.pdf',
            '9th Kyu'  => 'HW-Test-Kyu-09.pdf',
            '8th Kyu'  => 'HW-Adult-Test-Kyu-08.pdf',
            '7th Kyu'  => 'HW-Adult-Test-Kyu-07.pdf',
            '6th Kyu'  => 'HW-Adult-Test-Kyu-06.pdf',
            '5th Kyu'  => 'HW-Adult-Test-Kyu-05.pdf',
            '4th Kyu'  => 'HW-Test-Kyu-04.pdf',
            '3rd Kyu'  => 'HW-Test-Kyu-03.pdf',
            '2nd Kyu'  => 'HW-Test-Kyu-02.pdf',
            '1st Kyu'  => 'HW-Test-Kyu-01.pdf',
            '1st Dan'  => 'HW-Test-Dan-01.pdf',
            '2nd Dan'  => 'HW-Test-Dan-02.pdf',
        ],
    ];
    return $map[$is_youth ? 'youth' : 'adult'][$kyu_dan] ?? null;
}

function _belt_test_file(string $kyu_dan): ?string {
    static $map = [
        '10th Kyu' => 'Test-Kyu-10.pdf',
        '9th Kyu'  => 'Test-Kyu-09.pdf',
        '8th Kyu'  => 'Test-Kyu-08.pdf',
        '7th Kyu'  => 'Test-Kyu-07.pdf',
        '6th Kyu'  => 'Test-Kyu-06.pdf',
        '5th Kyu'  => 'Test-Kyu-05.pdf',
        '4th Kyu'  => 'Test-Kyu-04.pdf',
        '3rd Kyu'  => 'Test-Kyu-03.pdf',
        '2nd Kyu'  => 'Test-Kyu-02.pdf',
        '1st Kyu'  => 'Test-Kyu-01.pdf',
        '1st Dan'  => 'Test-Dan-01.pdf',
        '2nd Dan'  => 'Test-Dan-02.pdf',
    ];
    return $map[$kyu_dan] ?? null;
}

/**
 * The next certificate number. Kept in its own counter so a number that was
 * printed once is never handed out again, even after its rank is deleted.
 */
function next_cert_number(): string {
    db()->exec(
        'INSERT INTO certificate_counter (id, last_number)
         SELECT 1, COALESCE(MAX(CAST(SUBSTRING(cert_number, 6) AS UNSIGNED)), 999) + 1 FROM student_ranks
         ON DUPLICATE KEY UPDATE last_number = GREATEST(last_number + 1, VALUES(last_number))'
    );
    return sprintf('SKSD-%04d', (int)db()->query('SELECT last_number FROM certificate_counter WHERE id = 1')->fetchColumn());
}

/**
 * Give a student the rank a passed test earned, with its certificate number.
 *
 * A rank already on record is left as it is — its date may have been corrected
 * by hand — except when this is an edit of the very test it came from
 * ($old_date, the test's date before the edit): then it follows the test.
 */
function award_test_rank(int $student_id, int $rank_id, string $test_date, ?string $old_date = null): void {
    $q = db()->prepare('SELECT achieved_date FROM student_ranks WHERE student_id = ? AND rank_id = ? FOR UPDATE');
    $q->execute([$student_id, $rank_id]);
    $held = $q->fetchColumn();

    if ($held === false) {
        db()->prepare('INSERT INTO student_ranks (student_id, rank_id, achieved_date, cert_number) VALUES (?,?,?,?)')
             ->execute([$student_id, $rank_id, $test_date, next_cert_number()]);
        audit('belt_awarded', 'student', $student_id, "rank_id=$rank_id date=$test_date");
    } elseif ($held === $old_date && $test_date !== $old_date) {
        db()->prepare('UPDATE student_ranks SET achieved_date = ? WHERE student_id = ? AND rank_id = ?')
             ->execute([$test_date, $student_id, $rank_id]);
    }
}

/**
 * Undo the rank a passed test awarded, once that pass is gone — the test was
 * deleted, no longer passes, or now belongs to another rank or student. Call it
 * after the belt_tests row has been changed.
 *
 * Only the entry that test created is touched, recognised by its date: a rank
 * recorded by hand for another day stays. If another test for the same rank
 * still passes, the entry stays too and takes that test's date.
 */
function revoke_test_rank(int $student_id, int $rank_id, string $test_date): void {
    $other = db()->prepare(
        'SELECT MAX(test_date) FROM belt_tests
         WHERE student_id=? AND rank_testing_for=? AND belt_awarded=1'
    );
    $other->execute([$student_id, $rank_id]);
    $other_date = $other->fetchColumn();

    if ($other_date) {
        db()->prepare('UPDATE student_ranks SET achieved_date=? WHERE student_id=? AND rank_id=? AND achieved_date=?')
             ->execute([$other_date, $student_id, $rank_id, $test_date]);
        return;
    }
    $del = db()->prepare('DELETE FROM student_ranks WHERE student_id=? AND rank_id=? AND achieved_date=?');
    $del->execute([$student_id, $rank_id, $test_date]);
    if ($del->rowCount() > 0) {
        audit('belt_revoked', 'student', $student_id, "rank_id=$rank_id date=$test_date");
    }
}

// A fee paid online belongs to a test up to this many days before the payment,
// or to a later one. Most older tests were never marked paid, so without a limit
// a payment would land on one from years ago.
const BELT_FEE_LATE_DAYS  = 30;
// How long a fee paid ahead waits for its test to be recorded
const BELT_FEE_AHEAD_DAYS = 180;

/** A test fee was just paid online: tick Fee Paid on the earliest recent test still missing it. */
function mark_belt_fee_paid(int $student_id): void {
    $q = db()->prepare(
        'SELECT id FROM belt_tests
         WHERE student_id = ? AND fee_paid = 0 AND test_date >= CURDATE() - INTERVAL ' . BELT_FEE_LATE_DAYS . ' DAY
         ORDER BY test_date, id LIMIT 1 FOR UPDATE'
    );
    $q->execute([$student_id]);
    $test_id = $q->fetchColumn();
    if ($test_id === false) return;   // paid ahead: see belt_fee_prepaid_ids()

    db()->prepare('UPDATE belt_tests SET fee_paid = 1 WHERE id = ?')->execute([$test_id]);
    audit('belt_fee_paid', 'student', $student_id, "test_id=$test_id via PayPal");
}

/**
 * Students who paid a test fee online that no test has used yet, so the grading
 * chart can start with Fee Paid ticked.
 *
 * @return array<int, true> keyed by student id
 */
function belt_fee_prepaid_ids(): array {
    $ids = db()->query(
        "SELECT DISTINCT p.student_id FROM payments p
         WHERE p.payment_type = 'belt_test' AND p.payment_method = 'paypal'
           AND p.payment_date >= CURDATE() - INTERVAL " . BELT_FEE_AHEAD_DAYS . " DAY
           AND NOT EXISTS (
               SELECT 1 FROM belt_tests bt
               WHERE bt.student_id = p.student_id AND bt.fee_paid = 1
                 AND bt.test_date >= DATE(p.payment_date) - INTERVAL " . BELT_FEE_LATE_DAYS . " DAY)"
    )->fetchAll(PDO::FETCH_COLUMN);
    return array_fill_keys(array_map('intval', $ids), true);
}

/**
 * Returns info about a student's next rank, or null if at highest rank.
 *
 * @param string|null $current_kyu_dan  e.g. "7th Kyu", or null for unranked
 * @param string|null $date_of_birth    YYYY-MM-DD; null treated as adult
 * @return array|null ['kyu_dan', 'hw_url', 'test_url']
 */
function belt_next_rank(?string $current_kyu_dan, ?string $date_of_birth): ?array {
    static $all_ranks = null;
    if ($all_ranks === null) {
        // Keyed by kyu_dan => name for display
        $rows = db()->query('SELECT kyu_dan, name FROM ranks ORDER BY rank_order ASC')->fetchAll();
        $all_ranks = [];
        foreach ($rows as $r) {
            $all_ranks[] = ['kyu_dan' => $r['kyu_dan'], 'name' => $r['name']];
        }
    }

    $is_youth = false;
    if ($date_of_birth) {
        $age = (new DateTime($date_of_birth))->diff(new DateTime())->y;
        $is_youth = ($age < 16);
    }

    $kyu_dan_list = array_column($all_ranks, 'kyu_dan');

    if ($current_kyu_dan === null) {
        // Unranked: adults start at 8th Kyu, youth start at 10th Kyu
        $next_kyu_dan = $is_youth ? '10th Kyu' : '8th Kyu';
    } else {
        $idx = array_search($current_kyu_dan, $kyu_dan_list, true);
        if ($idx === false || $idx === count($all_ranks) - 1) return null;
        $next_kyu_dan = $kyu_dan_list[$idx + 1];
    }

    $next_name = $all_ranks[array_search($next_kyu_dan, $kyu_dan_list, true)]['name'];
    $hw_file   = _belt_hw_file($next_kyu_dan, $is_youth);
    $test_file = _belt_test_file($next_kyu_dan);

    return [
        'kyu_dan'  => $next_kyu_dan,
        'name'     => $next_name,
        'hw_url'   => $hw_file   ? HW_BASE   . $hw_file   : null,
        'test_url' => $test_file ? TEST_BASE . $test_file : null,
    ];
}
