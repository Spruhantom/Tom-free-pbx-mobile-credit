<?php
declare(strict_types=1);

namespace TomFMC\Billing;

use InvalidArgumentException;

/** Deterministic integer-pence tariff calculations. */
final class CallRating
{
    public static function roundedSeconds(int $seconds, int $incrementSeconds): int
    {
        if ($seconds < 0 || $incrementSeconds < 1 || $incrementSeconds > 3600) {
            throw new InvalidArgumentException('Invalid call duration or billing increment.');
        }
        if ($seconds === 0) return 0;
        return intdiv($seconds + $incrementSeconds - 1, $incrementSeconds) * $incrementSeconds;
    }

    public static function chargePence(int $seconds, int $ratePencePerMinute, int $connectionFeePence, int $incrementSeconds): int
    {
        if ($ratePencePerMinute < 0 || $connectionFeePence < 0) {
            throw new InvalidArgumentException('Tariff amounts cannot be negative.');
        }
        $billable = self::roundedSeconds($seconds, $incrementSeconds);
        if ($billable === 0) return 0;
        if ($ratePencePerMinute > 0 && $billable > intdiv(PHP_INT_MAX - 59, $ratePencePerMinute)) {
            throw new InvalidArgumentException('Call charge exceeds supported integer range.');
        }
        $usage = intdiv($billable * $ratePencePerMinute + 59, 60);
        if ($connectionFeePence > PHP_INT_MAX - $usage) {
            throw new InvalidArgumentException('Call charge exceeds supported integer range.');
        }
        return $connectionFeePence + $usage;
    }
}
