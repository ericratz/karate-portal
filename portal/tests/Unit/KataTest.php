<?php

use PHPUnit\Framework\TestCase;

/** Unit tests for includes/kata.php — the kata catalogue and storage format. */
class KataTest extends TestCase
{
    private const RANKS = [
        '10th Kyu', '9th Kyu', '8th Kyu', '7th Kyu', '6th Kyu', '5th Kyu', '4th Kyu',
        '3rd Kyu', '2nd Kyu', '1st Kyu', '1st Dan', '2nd Dan', '3rd Dan',
    ];

    public function test_catalogue_has_seventeen_distinct_katas_that_fit_the_column(): void
    {
        $this->assertCount(17, ALL_KATAS);
        $this->assertSame(ALL_KATAS, array_values(array_unique(ALL_KATAS)));
        // belt_tests.katas is VARCHAR(255) and must hold every kata at once
        $this->assertLessThanOrEqual(255, strlen((string)katas_to_db(ALL_KATAS)));
    }

    public function test_every_rule_names_a_known_kata_and_never_offers_a_required_one_twice(): void
    {
        foreach (self::RANKS as $rank) {
            $rules = kata_rules($rank);
            $all   = [...$rules['required'], ...$rules['choices']];
            $this->assertSame([], array_diff($all, ALL_KATAS), "$rank names an unknown kata");
            $this->assertSame($all, array_values(array_unique($all)), "$rank lists a kata twice");
        }
    }

    public function test_required_katas_match_the_test_sheets(): void
    {
        $expected = [
            '10th Kyu' => [], '9th Kyu' => [],
            '8th Kyu' => ['Heian Shodan'], '7th Kyu' => ['Heian Nidan'], '6th Kyu' => ['Heian Sandan'],
            '5th Kyu' => ['Heian Yondan'], '4th Kyu' => ['Heian Godan'],
            '3rd Kyu' => ['Tekki Shodan'], '2nd Kyu' => [], '1st Kyu' => ['Bassai Dai'],
            '1st Dan' => ['Tekki Shodan', 'Kanku Dai'], '2nd Dan' => ['Tekki Nidan', 'Kanku Dai'],
            '3rd Dan' => [],
        ];
        foreach ($expected as $rank => $required) {
            $this->assertSame($required, kata_rules($rank)['required'], $rank);
        }
    }

    public function test_round_trip_is_in_catalogue_order_without_repeats(): void
    {
        $stored = katas_to_db(['Empi', 'Heian Shodan', 'Empi']);
        $this->assertSame('Heian Shodan,Empi', $stored);
        $this->assertSame(['Heian Shodan', 'Empi'], katas_from_db($stored));
    }

    public function test_unknown_or_malformed_input_is_dropped(): void
    {
        $this->assertNull(katas_to_db(null));
        $this->assertNull(katas_to_db('Empi'));
        $this->assertNull(katas_to_db([]));
        $this->assertNull(katas_to_db(['<script>', 0, true, ['Empi']]));
        $this->assertSame('Empi', katas_to_db(['Made Up', 'Empi']));
    }

    public function test_tests_recorded_before_katas_existed_read_as_empty(): void
    {
        $this->assertSame([], katas_from_db(null));
        $this->assertSame([], katas_from_db(''));
    }
}
