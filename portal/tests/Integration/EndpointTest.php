<?php

use PHPUnit\Framework\TestCase;

/**
 * The real pages over real requests, signed in the way a person is, with
 * tests/paypal_stub.php standing in for PayPal. The rules themselves are tested
 * next door; this proves the pages use them.
 */
class EndpointTest extends TestCase
{
    use Fixtures;
    use LocalServer;

    private static string $state = '';
    private static string $site = '';
    private ?CurlHandle $browser = null;
    private string $csrf = '';

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::$state = (string)tempnam(sys_get_temp_dir(), 'paypal');
        $paypal = self::serve(__DIR__ . '/../paypal_stub.php', ['PAYPAL_STUB_STATE' => self::$state]);
        self::$site = self::serve(dirname(__DIR__, 2), [
            'APP_ENV' => 'dev', 'PAYPAL_API_BASE' => $paypal, 'SITE_URL' => 'http://localhost/karate/portal',
        ]);
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        self::stopServers();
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

    /** What PayPal answers when an order is captured. */
    private function order(string $amount, string $txn): array
    {
        return ['order' => ['status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [
            ['id' => $txn, 'status' => 'COMPLETED', 'amount' => ['value' => $amount]],
        ]]]]]];
    }

    /**
     * One request in this test's browser. An array body is sent as JSON, a string as a form.
     * @return array{int, string} status and body
     */
    private function send(string $path, array|string|null $body = null): array
    {
        $this->browser ??= curl_init() ?: null;
        $this->assertNotNull($this->browser);
        curl_setopt_array($this->browser, [
            CURLOPT_URL => self::$site . $path, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '',
            CURLOPT_HTTPHEADER => is_array($body)
                ? ['Content-Type: application/json', "X-CSRF-Token: $this->csrf"] : [],
        ] + ($body === null ? [CURLOPT_HTTPGET => true]
            : [CURLOPT_POST => true, CURLOPT_POSTFIELDS => is_array($body) ? (string)json_encode($body) : $body]));
        $text = (string)curl_exec($this->browser);
        return [(int)curl_getinfo($this->browser, CURLINFO_RESPONSE_CODE), $text];
    }

    private function signIn(int $user_id): void
    {
        $password = bin2hex(random_bytes(8));
        db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
             ->execute([password_hash($password, PASSWORD_BCRYPT), $user_id]);
        $name = $this->value('SELECT username FROM users WHERE id = ?', $user_id);
        $this->assertSame(302, $this->send('/login.php', http_build_query(['username' => $name, 'password' => $password]))[0]);
        $this->csrf = (string)json_decode($this->send('/api/v1/me.php')[1], true)['data']['csrf_token'];
    }

    private function edit(array $body): array
    {
        return $this->send('/api/v1/admin/student_edit.php', $body);
    }

    /** @dataProvider payerTypes */
    public function test_a_payment_goes_to_the_person_chosen(string $payer_type): void
    {
        $uid    = $this->makeUser('phpunit_payer');
        $payer  = $this->makeStudent($payer_type, $uid);
        $child  = $this->makeStudent('guest');
        $other  = $this->makeStudent();
        db()->prepare('INSERT INTO student_guardians (parent_student_id, child_student_id) VALUES (?,?)')->execute([$payer, $child]);
        $this->signIn($uid);

        $total = MONTHLY_FEE + REG_FEE + 5.0;
        $txn   = 'TXN-PHPUNIT-' . bin2hex(random_bytes(4));
        $this->paypal($this->order(number_format($total, 2, '.', ''), $txn));
        $order = ['total' => $total, 'student_id' => $child, 'note' => '', 'items' => [
            ['type' => 'monthly_tuition', 'amount' => 0.01, 'month_covered' => date('Y-m-01')],
            ['type' => 'registration'], ['type' => 'donation', 'amount' => 5],
        ]];
        $this->assertSame(403, $this->send('/api/paypal_create.php', ['student_id' => $other] + $order)[0]);
        $this->assertSame(400, $this->send('/api/paypal_create.php', ['total' => 0.01] + $order)[0]);

        $this->assertSame([200, '{"id":"ORDER-1"}'], $this->send('/api/paypal_create.php', $order));
        [$status, $body] = $this->send('/api/paypal_capture.php', ['orderID' => 'ORDER-1']);
        $this->assertSame(200, $status, $body);
        $this->assertTrue(json_decode($body, true)['success']);

        $this->assertSame("$child|2|" . number_format(MONTHLY_FEE + REG_FEE, 2, '.', ''), $this->value(
            "SELECT CONCAT_WS('|', student_id, COUNT(*), SUM(amount)) FROM payments WHERE transaction_id = ? GROUP BY student_id", $txn
        ));
        $this->assertSame($child, (int)$this->value('SELECT student_id FROM donations WHERE notes = ?', "PayPal: $txn"));
        $this->assertSame('student', $this->value('SELECT student_type FROM students WHERE id = ?', $child));
        $this->assertSame($payer_type, $this->value('SELECT student_type FROM students WHERE id = ?', $payer));
    }

    public static function payerTypes(): array
    {
        return [['parent'], ['instructor'], ['student'], ['guest']];
    }

    public function test_a_capture_for_another_amount_is_not_recorded(): void
    {
        $uid = $this->makeUser('phpunit_payer');
        $sid = $this->makeStudent('student', $uid);
        $this->signIn($uid);
        $this->paypal($this->order('0.05', 'TXN-PHPUNIT-LOW'));
        $this->send('/api/paypal_create.php', ['total' => TEST_FEE, 'items' => [['type' => 'belt_test']]]);
        $this->assertStringContainsString('mismatch', $this->send('/api/paypal_capture.php', ['orderID' => 'ORDER-1'])[1]);
        $this->assertSame(0, (int)$this->value('SELECT COUNT(*) FROM payments WHERE student_id = ?', $sid));
    }

    public function test_auto_pay_in_the_student_editor(): void
    {
        $admin = $this->makeUser('phpunit_admin', true);
        $sid   = $this->makeStudent();
        db()->prepare("INSERT INTO subscriptions (student_id, paypal_subscription_id, status) VALUES (?, ?, 'active')")
             ->execute([$sid, 'I-PHPUNIT-' . $sid]);
        $this->signIn($admin);

        // Nobody can be deleted while PayPal keeps charging them
        [$status, $body] = $this->edit(['action' => 'delete_profile', 'id' => $sid]);
        $this->assertSame(409, $status, $body);
        $this->assertStringContainsString('auto-pay', $body);

        // An auto-pay charge can be corrected, and stays an auto-pay charge
        db()->prepare(
            "INSERT INTO payments (student_id, amount, payment_type, payment_method) VALUES (?, 30, 'monthly_tuition', 'paypal_subscription')"
        )->execute([$sid]);
        $pid = (int)db()->lastInsertId();
        [$status, $body] = $this->edit(['action' => 'edit_payment', 'id' => $sid, 'payment_id' => $pid, 'amount' => '29',
            'payment_date' => '2026-11-02', 'payment_type' => 'monthly_tuition', 'payment_method' => 'paypal_subscription']);
        $this->assertSame(200, $status, $body);
        $this->assertSame('29.00|paypal_subscription', $this->value(
            "SELECT CONCAT_WS('|', amount, payment_method) FROM payments WHERE id = ?", $pid
        ));
    }

    public function test_records_the_student_editor_used_to_lose_or_choke_on(): void
    {
        $admin = $this->makeUser('phpunit_admin', true);
        $sid   = $this->makeStudent();
        $this->signIn($admin);

        // Donations have a table of their own
        $payment = ['action' => 'add_payment', 'id' => $sid, 'amount' => '12.50', 'payment_method' => 'cash'];
        [$status, $body] = $this->edit(['payment_type' => 'donation'] + $payment);
        $this->assertSame(200, $status, $body);
        $this->assertSame('12.50', $this->value('SELECT amount FROM donations WHERE student_id = ?', $sid));

        $rank = ['action' => 'add_rank', 'id' => $sid, 'new_rank_date' => '2026-05-01',
            'new_rank_id' => (int)$this->value('SELECT MIN(id) FROM ranks')];
        $this->assertSame(200, $this->edit($rank)[0]);
        [$status, $body] = $this->edit($rank);
        $this->assertSame(422, $status);
        $this->assertStringContainsString('already has that rank', $body);

        // Income records outlive a tidy-up
        $this->assertSame(200, $this->edit(['payment_type' => 'monthly_tuition'] + $payment)[0]);
        [$status, $body] = $this->edit(['action' => 'delete_profile', 'id' => $sid]);
        $this->assertSame(409, $status, $body);
        $this->assertSame(1, (int)$this->value('SELECT COUNT(*) FROM payments WHERE student_id = ?', $sid));
    }

    public function test_opening_the_cancel_link_cancels_nothing(): void
    {
        $uid = $this->makeUser('phpunit_payer');
        $sid = $this->makeStudent('student', $uid);
        db()->prepare("INSERT INTO subscriptions (student_id, paypal_subscription_id, status) VALUES (?, 'I-PHPUNIT-LINK', 'active')")
             ->execute([$sid]);
        $this->paypal(['subscriptions' => ['I-PHPUNIT-LINK' => 'ACTIVE']]);
        $this->signIn($uid);

        $this->assertSame(302, $this->send('/student/subscription_cancel.php')[0]);
        $this->assertSame('active', $this->value('SELECT status FROM subscriptions WHERE student_id = ?', $sid));
        $this->assertSame(302, $this->send('/student/subscription_cancel.php', http_build_query(['csrf_token' => $this->csrf]))[0]);
        $this->assertSame('cancelled', $this->value('SELECT status FROM subscriptions WHERE student_id = ?', $sid));
    }

    public function test_a_waiver_with_a_cleared_date_is_dated_today(): void
    {
        $uid = $this->makeUser('phpunit_parent');
        $sid = $this->makeStudent('student', $uid, ['date_of_birth' => date('Y-m-d', (int)strtotime('-9 years'))]);
        $this->signIn($uid);
        [$status, $body] = $this->send('/api/v1/parent/waiver.php', [
            'student_id' => $sid, 'print_name' => 'Phpunit Fixture', 'signed_date' => '', 'i_agree' => true,
            'guardian_signature' => 'Phpunit Parent', 'guardian_signed_date' => date('Y-m-d'), 'cell_phone' => '555-0100',
            'email' => 'phpunit@example.com', 'street_address' => '1 Main St', 'city_state_zip' => 'Provo, UT 84601',
        ]);
        $this->assertSame(200, $status, $body);
        $this->assertSame(date('Y-m-d'), $this->value('SELECT injury_waiver_date FROM students WHERE id = ?', $sid));
    }

    public function test_cleared_dates_never_reach_the_database(): void
    {
        $admin = $this->makeUser('phpunit_admin', true);
        $sid   = $this->makeStudent('student', null, ['registration_date' => '2024-05-06']);
        $this->signIn($admin);

        $profile = ['first_name' => 'Phpunit', 'last_name' => 'Fixture', 'account_type' => 'student', 'registration_date' => ''];
        [$status, $body] = $this->edit(['action' => 'update_profile', 'id' => $sid] + $profile);
        $this->assertSame(200, $status, $body);
        $this->assertSame('2024-05-06', $this->value('SELECT registration_date FROM students WHERE id = ?', $sid));

        [$status, $body] = $this->edit(['action' => 'add_student'] + $profile);
        $this->assertSame(200, $status, $body);
        $this->madeStudents[] = $new = (int)json_decode($body, true)['data']['id'];
        $this->assertSame(date('Y-m-d'), $this->value('SELECT registration_date FROM students WHERE id = ?', $new));

        [$status, $body] = $this->edit(['action' => 'add_waiver', 'id' => $sid, 'waiver_type' => 'all', 'granted_date' => '']);
        $this->assertSame(200, $status, $body);
        $this->assertSame(date('Y-m-d'), $this->value('SELECT granted_date FROM payment_waivers WHERE student_id = ?', $sid));

        // Browsers without a month picker show a plain text box
        $payment = ['action' => 'record', 'student_id' => $sid, 'amount' => '30', 'payment_type' => 'monthly_tuition', 'payment_method' => 'cash'];
        [$status, $body] = $this->send('/api/v1/admin/payments.php', ['month_covered' => 'September'] + $payment);
        $this->assertSame(422, $status);
        $this->assertStringContainsString('YYYY-MM', $body);
        $this->assertSame(200, $this->send('/api/v1/admin/payments.php', ['month_covered' => '2026-09'] + $payment)[0]);
        $pid = (int)$this->value('SELECT id FROM payments WHERE student_id = ?', $sid);
        $this->assertSame(422, $this->send('/api/v1/admin/payments.php',
            ['action' => 'edit', 'id' => $pid, 'payment_date' => '2026-09-01', 'month_covered' => '9/2026'] + $payment)[0]);
        $this->assertSame('2026-09-01', $this->value('SELECT month_covered FROM payments WHERE id = ?', $pid));
    }

    public function test_check_in_stays_shut_until_a_pin_is_set(): void
    {
        $pin = $this->value('SELECT pin FROM checkin_settings WHERE id = 1');
        db()->exec('DELETE FROM checkin_settings WHERE id = 1');
        try {
            [$status, $body] = $this->send('/checkin.php', 'action=pin&pin=');
            $this->assertSame(200, $status);
            $this->assertStringContainsString('not set up yet', $body);
            $this->assertStringNotContainsString('nameFilter', $this->send('/checkin.php')[1]);
        } finally {
            if ($pin !== false) db()->prepare('INSERT INTO checkin_settings (id, pin) VALUES (1, ?)')->execute([$pin]);
        }
    }
}
