<?php

use PHPUnit\Framework\TestCase;

/** Auto-pay and captures against a stand-in for PayPal (tests/paypal_stub.php). */
class PayPalApiTest extends TestCase
{
    use Fixtures;
    use LocalServer;

    private static string $state = '';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$state = (string)tempnam(sys_get_temp_dir(), 'paypal');
        $url = self::serve(__DIR__ . '/../paypal_stub.php', ['PAYPAL_STUB_STATE' => self::$state]);
        putenv('APP_ENV=dev');
        putenv("PAYPAL_API_BASE=$url");
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::stopServers();
        putenv('APP_ENV');
        putenv('PAYPAL_API_BASE');
        @unlink(self::$state);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    private function paypal(array $state): void
    {
        file_put_contents(self::$state, (string)json_encode($state));
    }

    private function subscriber(?string $sub_id = null, string $status = 'pending'): array
    {
        $sid = $this->makeStudent();
        if ($sub_id !== null) {
            db()->prepare('INSERT INTO subscriptions (student_id, paypal_subscription_id, status) VALUES (?,?,?)')
                 ->execute([$sid, $sub_id, $status]);
        }
        return ['id' => $sid, 'first_name' => 'Phpunit', 'last_name' => 'Fixture', 'email' => ''];
    }

    private function statuses(array $student): string
    {
        return (string)$this->value(
            "SELECT GROUP_CONCAT(status ORDER BY id) FROM subscriptions WHERE student_id = ?", $student['id']
        );
    }

    public function test_backing_out_at_paypal_does_not_block_a_new_start(): void
    {
        $this->paypal(['subscriptions' => ['I-OLD' => 'APPROVAL_PENDING'], 'new_subscription' => 'I-NEW']);
        $student = $this->subscriber('I-OLD');
        $this->assertSame('https://paypal.test/approve', start_subscription($student, 'payer@example.com'));
        $this->assertSame('expired,pending', $this->statuses($student));
    }

    public function test_auto_pay_that_resumed_at_paypal_is_not_started_twice(): void
    {
        $this->paypal(['subscriptions' => ['I-PHPUNIT-S' => 'ACTIVE'], 'new_subscription' => 'I-PHPUNIT-NEW']);
        $student = $this->subscriber('I-PHPUNIT-S', 'suspended');
        $this->assertNull(start_subscription($student, 'phpunit@example.com'));
        $this->assertSame('active', $this->statuses($student));
    }

    public function test_a_set_up_that_was_approved_counts_as_active(): void
    {
        $this->paypal(['subscriptions' => ['I-OK' => 'ACTIVE']]);
        $student = $this->subscriber('I-OK');
        $this->assertNull(start_subscription($student, 'payer@example.com'));
        $this->assertSame('active', $this->statuses($student));
    }

    public function test_cancelling(): void
    {
        $this->paypal(['subscriptions' => ['I-OK' => 'ACTIVE']]);
        $student = $this->subscriber('I-OK', 'active');
        $this->assertTrue(cancel_subscriptions($student['id']));
        $this->assertSame('cancelled', $this->statuses($student));
        $this->assertFalse(cancel_subscriptions($student['id']));
    }

    public function test_a_refused_cancellation_is_reported_and_auto_pay_stays_on(): void
    {
        $this->paypal(['subscriptions' => ['I-OK' => 'ACTIVE'], 'refuse_cancel' => true]);
        $student = $this->subscriber('I-OK', 'active');
        try {
            cancel_subscriptions($student['id']);
            $this->fail('The refusal was not reported');
        } catch (RuntimeException) {
        }
        $this->assertSame('active', $this->statuses($student));
    }

    public function test_one_already_cancelled_at_paypal_can_be_cancelled_here(): void
    {
        $this->paypal(['subscriptions' => ['I-OK' => 'CANCELLED']]);
        $student = $this->subscriber('I-OK', 'active');
        $this->assertTrue(cancel_subscriptions($student['id']));
        $this->assertSame('cancelled', $this->statuses($student));
    }

    /** @dataProvider captureTroubles */
    public function test_a_capture_whose_answer_got_lost_is_looked_up(string $trouble): void
    {
        $order = ['status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [
            ['id' => 'TXN-1', 'status' => 'COMPLETED', 'amount' => ['value' => '30.00']],
        ]]]]];
        $this->paypal([$trouble => true, 'order' => $order]);
        $capture = paypal_capture_order('ORDER-1');
        $this->assertSame('COMPLETED', $capture['status']);
        $this->assertSame(30.0, paypal_captured_amount($capture));
    }

    public static function captureTroubles(): array
    {
        return [['lose_capture_answer'], ['already_captured']];
    }

    public function test_the_stand_in_is_ignored_outside_development(): void
    {
        putenv('APP_ENV');
        try {
            $this->assertStringEndsWith('paypal.com', paypal_base_url());
        } finally {
            putenv('APP_ENV=dev');
        }
    }
}
