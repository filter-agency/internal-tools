<?php

use App\Domain\TimeTracking\HoursParser;

test('parses decimal hours', function () {
    expect(HoursParser::parse('1.5'))->toBe(1.5)
        ->and(HoursParser::parse('0.25'))->toBe(0.25)
        ->and(HoursParser::parse('8'))->toBe(8.0)
        ->and(HoursParser::parse('0.01'))->toBe(round(1 / 60, 6));
});

test('parses hh:mm format', function () {
    expect(HoursParser::parse('1:30'))->toBe(1.5)
        ->and(HoursParser::parse('0:15'))->toBe(0.25)
        ->and(HoursParser::parse(':15'))->toBe(0.25)
        ->and(HoursParser::parse('8:00'))->toBe(8.0)
        ->and(HoursParser::parse('0:01'))->toBe(round(1 / 60, 6))
        ->and(HoursParser::parse('0:05'))->toBe(0.083333);
});

test('parses to whole minutes', function () {
    expect(HoursParser::parseMinutes('0:05'))->toBe(5)
        ->and(HoursParser::parseMinutes('90m'))->toBe(90)
        ->and(HoursParser::parseMinutes('1.5'))->toBe(90)
        ->and(HoursParser::parseMinutes('0.08'))->toBe(5)
        ->and(HoursParser::parseMinutes('24'))->toBe(1440);
});

test('throws on hours exceeding 24', function () {
    HoursParser::parse('24.01');
})->throws(InvalidArgumentException::class);

test('throws on less than a minute', function () {
    HoursParser::parse('0.005');
})->throws(InvalidArgumentException::class);
