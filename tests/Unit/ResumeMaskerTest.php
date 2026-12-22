<?php

use App\Services\ResumeMasker;

/**
 * Which words of a resume page the interviewer's copy blacks out (owner, 2026-12-22): every phone number and email address,
 * however it is written or read, and nothing that only looks like a number.
 */

/**
 * The words of a line laid out left to right, each 10 pixels a letter with a space of 10 between them.
 *
 * @return list<array{text: string, box: array{0: float, 1: float, 2: float, 3: float}}>
 */
function resumeLine(string $line): array
{
    $left = 0;

    return array_map(function (string $word) use (&$left): array {
        $box = [(float) $left, 0.0, (float) ($left + 10 * mb_strlen($word)), 20.0];
        $left += 10 * mb_strlen($word) + 10;

        return ['text' => $word, 'box' => $box];
    }, explode(' ', $line));
}

/**
 * The words of the line that end up under a black box, in their order.
 */
function blackedOutOf(string $line): string
{
    $words = resumeLine($line);
    $boxes = ResumeMasker::sensitiveBoxes([$words]);

    return collect($words)
        ->filter(fn (array $word): bool => collect($boxes)->contains(fn (array $box): bool => $box[0] <= $word['box'][0] && $box[2] >= $word['box'][2]))
        ->pluck('text')
        ->implode(' ');
}

test('a phone number is blacked out however it is written', function (string $line, string $hidden): void {
    expect(blackedOutOf($line))->toBe($hidden);
})->with([
    'ten digits' => ['Asha Verma 9876543210', '9876543210'],
    'in groups, with the country code' => ['Phone: +91 98765 43210 | Pune', '+91 98765 43210'],
    'a landline with its area code' => ['Office 080-2345 6789', '080-2345 6789'],
    'a shorter number after a phone label' => ['Phone 2345678', '2345678'],
    'in one word with its label' => ['Ph:9876543210 Pune', 'Ph:9876543210'],
    'two numbers in one word' => ['Mobile 9876543210/9123456780', '9876543210/9123456780'],
    'with a letter read for a digit' => ['Contact 98765 4321O', '98765 4321O'],
    'an Aadhaar number' => ['Aadhaar 9999 4105 7058', '9999 4105 7058'],
    'two numbers in a line' => ['9876543210, 9123456780', '9876543210, 9123456780'],
]);

test('an email address is blacked out, also when the @ was misread or not read', function (string $line, string $hidden): void {
    expect(blackedOutOf($line))->toBe($hidden);
})->with([
    'an address' => ['Email: asha.verma@example.com', 'asha.verma@example.com'],
    'spaced around the @' => ['Email asha.verma @ example.com Pune', 'asha.verma @ example.com'],
    'the @ not read' => ['Email asha.verma gmail.com Pune', 'asha.verma gmail.com'],
    'the @ read as ©' => ['Email asha.verma©gmail.com', 'asha.verma©gmail.com'],
    'written with (at)' => ['asha.verma(at)example.com Pune', 'asha.verma(at)example.com'],
]);

test('years, dates, amounts and other numbers stay readable', function (string $line): void {
    expect(blackedOutOf($line))->toBe('');
})->with([
    'spans of years' => ['Example Travels 2016 - 2019, Pune 2019 - 2023'],
    'spans of years in a row' => ['2015 - 2019 2019 - 2023'],
    'dates' => ['12/05/2019 to 15/06/2021'],
    'an amount' => ['CTC 4,50,000 a year'],
    'a pin code' => ['Pune 411001'],
    'seven digits without a phone label' => ['Order 2345678'],
    'a short number in a line with a phone label' => ['Mobile app used by 120000 people'],
]);
