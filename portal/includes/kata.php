<?php
// Kata catalogue — the one place kata names and per-rank kata rules live.
// The grading chart receives both through api/v1/instructor/belt_test_edit.php,
// so the front end carries no copy of its own.
//
// Source: the test sheets at noji.com/karate/testing (Test-Kyu-NN.pdf /
// Test-Dan-NN.pdf), including their spellings (Empi, Jutte).

const HEIAN_KATAS = ['Heian Shodan', 'Heian Nidan', 'Heian Sandan', 'Heian Yondan', 'Heian Godan'];

/** Every kata on the test sheets, in the order they are normally learned. */
const ALL_KATAS = [
    ...HEIAN_KATAS,
    'Tekki Shodan', 'Tekki Nidan', 'Tekki Sandan',
    'Bassai Dai', 'Kanku Dai', 'Empi', 'Jion', 'Jutte',
    'Hangetsu', 'Gankaku', 'Chinte', 'Sochin',
];

/**
 * What the test sheet for a rank asks for: 'required' katas everybody performs,
 * and the 'choices' the student picks from. 10th and 9th Kyu have no kata
 * section; 3rd Dan has no test sheet.
 *
 * @return array{required: list<string>, choices: list<string>}
 */
function kata_rules(string $kyu_dan): array {
    $dan_choices = ['Empi', 'Bassai Dai', 'Hangetsu', 'Jion', 'Jutte', 'Gankaku', 'Chinte', 'Sochin', ...HEIAN_KATAS];
    [$required, $choices] = match ($kyu_dan) {
        '8th Kyu' => [['Heian Shodan'], []],
        '7th Kyu' => [['Heian Nidan'], []],
        '6th Kyu' => [['Heian Sandan'], []],
        '5th Kyu' => [['Heian Yondan'], []],
        '4th Kyu' => [['Heian Godan'], []],
        '3rd Kyu' => [['Tekki Shodan'], [...HEIAN_KATAS, 'Empi', 'Jion', 'Jutte']],
        '2nd Kyu' => [[], ['Empi', 'Jutte', 'Jion', 'Bassai Dai', 'Gankaku', 'Tekki Nidan', 'Tekki Sandan',
                           'Hangetsu', 'Kanku Dai', ...HEIAN_KATAS, 'Tekki Shodan']],
        '1st Kyu' => [['Bassai Dai'], ['Empi', 'Tekki Sandan', 'Hangetsu', 'Jion', 'Jutte', 'Gankaku', 'Sochin',
                                       ...HEIAN_KATAS]],
        '1st Dan' => [['Tekki Shodan', 'Kanku Dai'], $dan_choices],
        '2nd Dan' => [['Tekki Nidan', 'Kanku Dai'], $dan_choices],
        default   => [[], []],
    };
    return ['required' => $required, 'choices' => $choices];
}

/**
 * Submitted kata list → what belt_tests.katas stores: known names only, no
 * repeats, in catalogue order. Null when nothing valid is left.
 */
function katas_to_db(mixed $submitted): ?string {
    if (!is_array($submitted)) return null;
    $known = array_filter(ALL_KATAS, static fn(string $k): bool => in_array($k, $submitted, true));
    return $known ? implode(',', $known) : null;
}

/**
 * belt_tests.katas → list for the API.
 *
 * @return list<string>
 */
function katas_from_db(?string $stored): array {
    return $stored === null || $stored === '' ? [] : explode(',', $stored);
}
