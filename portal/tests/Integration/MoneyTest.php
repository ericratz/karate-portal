<?php

use PHPUnit\Framework\TestCase;

/** Recording PayPal payments and working out who has paid. */
class MoneyTest extends TestCase
{
    use Fixtures;

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanUp();
        db()->exec("DELETE FROM webhook_events WHERE event_id LIKE 'WH-PHPUNIT-%'");
    }

    private function item(string $type, float $amount, array $extra = []): array
    {
        return $extra + ['type' => $type, 'amount' => $amount, 'month_covered' => null, 'reason' => null, 'anonymous' => false];
    }

    // ── The clock ──

    public function test_the_database_keeps_the_dojos_time(): void
    {
        $this->assertSame('America/Denver', date_default_timezone_get());
        $this->assertEqualsWithDelta(time(), strtotime((string)$this->value('SELECT NOW()')), 5);
        $this->assertSame(date('Y-m-d'), $this->value('SELECT CURDATE()'));
    }

    // ── Recording a payment ──

    /** @dataProvider roles */
    public function test_a_registration_fee_only_ever_promotes_a_guest(string $before, string $after): void
    {
        $sid = $this->makeStudent($before);
        record_paypal_payment($sid, 'Phpunit Fixture', [$this->item('registration', REG_FEE)], 'TXN-PHPUNIT-1', '');
        $this->assertSame($after, $this->value('SELECT student_type FROM students WHERE id = ?', $sid));
    }

    public static function roles(): array
    {
        return [['guest', 'student'], ['student', 'student'], ['parent', 'parent'], ['instructor', 'instructor']];
    }

    public function test_a_payment_is_recorded_once_with_its_month(): void
    {
        $sid   = $this->makeStudent();
        $items = [
            $this->item('monthly_tuition', 30.0, ['month_covered' => '2026-11-01']),
            $this->item('donation', 5.0),
        ];
        record_paypal_payment($sid, 'Phpunit Fixture', $items, 'TXN-PHPUNIT-2', 'thanks');
        record_paypal_payment($sid, 'Phpunit Fixture', $items, 'TXN-PHPUNIT-2', 'thanks');

        $this->assertSame('1|30.00|2026-11-01|thanks', $this->value(
            "SELECT CONCAT_WS('|', COUNT(*), SUM(amount), MAX(month_covered), MAX(notes)) FROM payments WHERE student_id = ?", $sid
        ));
        $this->assertSame('1|5.00', $this->value(
            "SELECT CONCAT_WS('|', COUNT(*), SUM(amount)) FROM donations WHERE student_id = ?", $sid
        ));
    }

    public function test_a_payment_that_cannot_be_saved_leaves_nothing_behind(): void
    {
        $sid = $this->makeStudent();
        try {
            record_paypal_payment($sid, 'X', [
                $this->item('belt_test', 10.0), $this->item('no_such_type', 1.0),
            ], 'TXN-PHPUNIT-3', '');
            $this->fail('The bad item was accepted');
        } catch (PDOException) {
        }
        $this->assertSame(0, (int)$this->value('SELECT COUNT(*) FROM payments WHERE student_id = ?', $sid));
    }

    // ── Belt test fees ──

    private function beltTest(int $sid, string $when, int $paid = 0): int
    {
        db()->prepare(
            "INSERT INTO belt_tests (student_id, test_date, rank_testing_for, result, fee_paid)
             VALUES (?, ?, (SELECT MIN(id) FROM ranks), 'pending', ?)"
        )->execute([$sid, date('Y-m-d', (int)strtotime($when)), $paid]);
        return (int)db()->lastInsertId();
    }

    /** @return int[] the student's tests that are marked paid */
    private function paidTests(int $sid): array
    {
        $q = db()->prepare('SELECT id FROM belt_tests WHERE student_id = ? AND fee_paid = 1 ORDER BY id');
        $q->execute([$sid]);
        return array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }

    private function payTestFee(int $sid, string $txn): void
    {
        record_paypal_payment($sid, 'Phpunit Fixture', [$this->item('belt_test', TEST_FEE)], $txn, '');
    }

    public function test_a_test_fee_ticks_the_earliest_recent_unpaid_test(): void
    {
        $sid = $this->makeStudent();
        $this->beltTest($sid, '-3 years');               // never marked paid, and not what this is for
        $paid   = $this->beltTest($sid, '-20 days', 1);
        $second = $this->beltTest($sid, '+5 days');
        $first  = $this->beltTest($sid, '-7 days');

        $this->payTestFee($sid, 'TXN-PHPUNIT-B1');
        $this->payTestFee($sid, 'TXN-PHPUNIT-B1');       // the browser asked twice
        $this->assertSame([$paid, $first], $this->paidTests($sid));

        $this->payTestFee($sid, 'TXN-PHPUNIT-B2');
        $this->assertSame([$paid, $second, $first], $this->paidTests($sid));
    }

    public function test_other_payments_and_other_students_tick_nothing(): void
    {
        [$sid, $other] = [$this->makeStudent(), $this->makeStudent()];
        $this->beltTest($sid, 'today');
        $this->beltTest($other, 'today');
        record_paypal_payment($sid, 'Phpunit Fixture', [$this->item('seminar', 20.0)], 'TXN-PHPUNIT-B3', '');
        $this->assertSame([], $this->paidTests($sid));
        $this->payTestFee($sid, 'TXN-PHPUNIT-B4');
        $this->assertSame([], $this->paidTests($other));
    }

    public function test_a_fee_paid_ahead_waits_for_the_next_test(): void
    {
        $sid = $this->makeStudent();
        $this->beltTest($sid, '-3 months');
        $this->assertArrayNotHasKey($sid, belt_fee_prepaid_ids());

        $this->payTestFee($sid, 'TXN-PHPUNIT-B5');
        $this->assertSame([], $this->paidTests($sid));
        $this->assertArrayHasKey($sid, belt_fee_prepaid_ids());

        $this->beltTest($sid, 'today', 1);               // recorded with Fee Paid ticked
        $this->assertArrayNotHasKey($sid, belt_fee_prepaid_ids());
    }

    public function test_a_fee_paid_long_ago_is_not_held_forever(): void
    {
        $sid = $this->makeStudent();
        $this->payTestFee($sid, 'TXN-PHPUNIT-B6');
        db()->prepare('UPDATE payments SET payment_date = NOW() - INTERVAL 200 DAY WHERE student_id = ?')->execute([$sid]);
        $this->assertArrayNotHasKey($sid, belt_fee_prepaid_ids());
    }

    // ── Who has paid ──

    private function pay(int $sid, string $paid_on, ?string $month): void
    {
        db()->prepare(
            "INSERT INTO payments (student_id, amount, payment_type, payment_method, payment_date, month_covered)
             VALUES (?, 30, 'monthly_tuition', 'cash', ?, ?)"
        )->execute([$sid, $paid_on, $month]);
    }

    public function test_tuition_counts_for_the_month_it_covers(): void
    {
        $ahead = $this->makeStudent();   // paid in October for November
        $late  = $this->makeStudent();   // paid in November for October
        $plain = $this->makeStudent();   // paid in November, no month recorded
        $this->pay($ahead, '2026-10-20', '2026-11-01');
        $this->pay($late, '2026-11-03', '2026-10-01');
        $this->pay($plain, '2026-11-03', null);

        $paid = tuition_paid_ids('2026-11-01');
        $this->assertContains($ahead, $paid);
        $this->assertContains($plain, $paid);
        $this->assertNotContains($late, $paid);
    }

    public function test_exempt_people_do_not_owe_tuition(): void
    {
        $grant = db()->prepare(
            'INSERT INTO payment_waivers (student_id, waiver_type, granted_date, expires_date) VALUES (?,?,?,?)'
        );
        [$tuition, $all, $other, $expired] = [$this->makeStudent(), $this->makeStudent(), $this->makeStudent(), $this->makeStudent()];
        $grant->execute([$tuition, 'monthly_tuition', '2026-01-01', null]);
        $grant->execute([$all, 'all', '2026-01-01', null]);
        $grant->execute([$other, 'belt_test', '2026-01-01', null]);
        $grant->execute([$expired, 'monthly_tuition', '2020-01-01', '2020-12-31']);

        $exempt = tuition_exempt_ids();
        $this->assertContains($tuition, $exempt);
        $this->assertContains($all, $exempt);
        $this->assertNotContains($other, $exempt);
        $this->assertNotContains($expired, $exempt);
    }

    // ── Auto-pay charges ──

    private function subscribe(string $status): array
    {
        $sid = $this->makeStudent();
        $id  = 'I-PHPUNIT-' . bin2hex(random_bytes(4));
        db()->prepare('INSERT INTO subscriptions (student_id, paypal_subscription_id, status) VALUES (?,?,?)')
             ->execute([$sid, $id, $status]);
        return [$sid, $id];
    }

    private function charge(string $sub_id, string $event, string $txn): array
    {
        return ['id' => "WH-PHPUNIT-$event", 'event_type' => 'PAYMENT.SALE.COMPLETED', 'resource' => [
            'id' => $txn, 'billing_agreement_id' => $sub_id, 'amount' => ['total' => '30.00'],
            // 9 pm on 31 October in Utah
            'create_time' => '2026-11-01T03:00:00Z',
        ]];
    }

    /** @dataProvider subscriptionStatuses */
    public function test_a_charge_is_recorded_whatever_status_we_hold(string $before, string $after): void
    {
        [$sid, $sub] = $this->subscribe($before);
        $this->assertTrue(handle_paypal_event($this->charge($sub, 'A', 'TXN-PHPUNIT-A')));

        $this->assertSame('30.00|2026-10-31 21:00:00|2026-10-01', $this->value(
            "SELECT CONCAT_WS('|', amount, payment_date, month_covered) FROM payments WHERE student_id = ?", $sid
        ));
        $this->assertSame($after, $this->value('SELECT status FROM subscriptions WHERE student_id = ?', $sid));
    }

    public static function subscriptionStatuses(): array
    {
        return [['pending', 'active'], ['active', 'active'], ['suspended', 'suspended'], ['cancelled', 'cancelled']];
    }

    public function test_the_same_charge_is_recorded_once(): void
    {
        [$sid, $sub] = $this->subscribe('active');
        $this->assertTrue(handle_paypal_event($this->charge($sub, 'A', 'TXN-PHPUNIT-A')));
        $this->assertFalse(handle_paypal_event($this->charge($sub, 'A', 'TXN-PHPUNIT-A')));
        $this->assertTrue(handle_paypal_event($this->charge($sub, 'B', 'TXN-PHPUNIT-A')));
        $this->assertSame(1, (int)$this->value('SELECT COUNT(*) FROM payments WHERE student_id = ?', $sid));
    }

    public function test_an_event_that_failed_to_save_is_accepted_when_it_comes_again(): void
    {
        [$sid, $sub] = $this->subscribe('active');
        $event = $this->charge($sub, 'F', 'TXN-PHPUNIT-F');
        $broken = $event;
        $broken['resource']['amount']['total'] = '99999999999';   // does not fit the column
        try {
            handle_paypal_event($broken);
            $this->fail('The bad amount was accepted');
        } catch (PDOException) {
        }
        $this->assertTrue(handle_paypal_event($event));
        $this->assertSame(1, (int)$this->value('SELECT COUNT(*) FROM payments WHERE student_id = ?', $sid));
    }

    public function test_a_late_activation_does_not_undo_a_cancellation(): void
    {
        [$sid, $sub] = $this->subscribe('active');
        foreach (['CANCELLED', 'ACTIVATED'] as $n => $what) {
            handle_paypal_event(['id' => "WH-PHPUNIT-S$n", 'event_type' => "BILLING.SUBSCRIPTION.$what", 'resource' => ['id' => $sub]]);
        }
        $this->assertSame('cancelled', $this->value('SELECT status FROM subscriptions WHERE student_id = ?', $sid));
    }
}
