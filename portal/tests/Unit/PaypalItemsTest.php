<?php

use PHPUnit\Framework\TestCase;

/** What the server accepts from the Pay page before any money moves. */
class PaypalItemsTest extends TestCase
{
    /** @dataProvider badItems */
    public function test_refuses(mixed $items): void
    {
        $this->expectException(InvalidArgumentException::class);
        paypal_clean_items($items);
    }

    public static function badItems(): array
    {
        $tuition = ['type' => 'monthly_tuition', 'amount' => 30];
        return [
            'nothing'            => [[]],
            'not a list'         => ['x'],
            'not an item'        => [['x']],
            'unknown type'       => [[['type' => 'free_stuff']]],
            'array as type'      => [[['type' => ['monthly_tuition']]]],
            'negative other'     => [[$tuition, ['type' => 'other', 'amount' => -29.99]]],
            'negative donation'  => [[$tuition, ['type' => 'donation', 'amount' => -29.99]]],
            'zero'               => [[['type' => 'other', 'amount' => 0]]],
            'less than a cent'   => [[['type' => 'other', 'amount' => 0.004]]],
            'infinite'           => [[['type' => 'donation', 'amount' => INF]]],
            'words'              => [[['type' => 'donation', 'amount' => 'lots']]],
            'month from long ago' => [[$tuition + ['month_covered' => '2001-01-01']]],
            'not a month'        => [[$tuition + ['month_covered' => 'soon']]],
            'same thing twice'   => [[$tuition, $tuition]],
        ];
    }

    public function test_uses_the_servers_prices(): void
    {
        $items = paypal_clean_items([
            ['type' => 'monthly_tuition', 'amount' => 0.01, 'month_covered' => date('Y-m-01')],
            ['type' => 'other', 'amount' => '12.345', 'reason' => str_repeat('é', 400)],
            ['type' => 'donation', 'amount' => 5, 'anonymous' => true],
        ]);
        $this->assertSame([MONTHLY_FEE, 12.35, 5.0], array_column($items, 'amount'));
        $this->assertSame(47.35, paypal_items_total($items));
        $this->assertSame(date('Y-m-01'), $items[0]['month_covered']);
        $this->assertSame(255, mb_strlen((string)$items[1]['reason']));
        $this->assertTrue($items[2]['anonymous']);
    }

    public function test_tuition_without_a_month_is_for_this_one(): void
    {
        $this->assertSame(date('Y-m-01'), paypal_clean_items([['type' => 'monthly_tuition']])[0]['month_covered']);
    }
}
