<?php

namespace App\Domain\TimeTracking;

use InvalidArgumentException;

final class HoursParser
{
    /**
     * Parse a human-entered hours string into a float, rounded to the
     * nearest whole minute (to 6 decimal places, matching storage).
     *
     * Accepted formats:
     *   1.5      → 1.5
     *   1:30     → 1.5
     *   90m      → 1.5
     *   0:15     → 0.25
     *   :15      → 0.25
     *
     * @throws InvalidArgumentException on unrecognised input
     */
    public static function parse(string $input): float
    {
        return round(self::parseMinutes($input) / 60, 6);
    }

    /**
     * Parse a human-entered hours string into whole minutes. Time is stored
     * in whole minutes, so decimal input is rounded to the nearest minute.
     *
     * @throws InvalidArgumentException on unrecognised input
     */
    public static function parseMinutes(string $input): int
    {
        $input = trim($input);

        // hh:mm
        if (preg_match('/^(\d{0,3}):([0-5]\d)$/', $input, $m)) {
            return self::validate(($m[1] === '' ? 0 : (int) $m[1]) * 60 + (int) $m[2]);
        }

        // Nm  (e.g. 90m)
        if (preg_match('/^(\d+)m$/i', $input, $m)) {
            return self::validate((int) $m[1]);
        }

        // decimal / integer (allow leading dot: .5, .25)
        if (preg_match('/^\d*\.?\d+$/', $input)) {
            return self::validate((int) round((float) $input * 60));
        }

        throw new InvalidArgumentException("Cannot parse hours from: \"{$input}\"");
    }

    private static function validate(int $minutes): int
    {
        if ($minutes < 1 || $minutes > 24 * 60) {
            throw new InvalidArgumentException('Hours must be between 1 minute and 24 hours, got '.round($minutes / 60, 2));
        }

        return $minutes;
    }
}
