<?php

use PHPUnit\Framework\TestCase;

class DatesTest extends TestCase
{
    public function test_the_last_twelve_months_on_the_31st(): void
    {
        $months = last_months(12, mktime(12, 0, 0, 12, 31, 2026));
        $this->assertSame([
            '2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06',
            '2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12',
        ], $months);
    }

    public function test_the_months_run_back_over_new_year(): void
    {
        $this->assertSame(['2025-11', '2025-12', '2026-01'], last_months(3, mktime(12, 0, 0, 1, 30, 2026)));
    }

    public function test_valid_date(): void
    {
        $this->assertTrue(valid_date('2028-02-29'));
        foreach (['', '2026-02-29', '2026-13-01', '26-01-01', '2026-01-01x', "2026-01-01\n"] as $bad) {
            $this->assertFalse(valid_date($bad), (string)json_encode($bad));
        }
    }

    public function test_a_cleared_date_box_falls_back(): void
    {
        $this->assertSame('2026-09-05', api_date(['d' => '2026-09-05'], 'd', '2026-01-01'));
        foreach (['', '0000-00-00', '2026-02-31', 'soon', ['x']] as $bad) {
            $this->assertSame('2026-01-01', api_date(['d' => $bad], 'd', '2026-01-01'));
        }
        $this->assertSame('2026-01-01', api_date([], 'd', '2026-01-01'));
    }

    public function test_valid_month(): void
    {
        $this->assertTrue(valid_month('2026-09'));
        foreach (['', '2026-9', '2026-13', '2026-00', 'September 2026', '2026-09-01', "2026-09\n"] as $bad) {
            $this->assertFalse(valid_month($bad), $bad);
        }
    }
}
