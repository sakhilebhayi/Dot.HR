<?php

namespace App\Support\Hr;

/**
 * EA-7 (F-09): South Africa's national public holidays (Public Holidays Act 36 of 1994), computed for any year, so leave
 * is never deducted on one by default. Includes Good Friday and Family Day (Easter Monday), and the Act's rule that a
 * holiday falling on a Sunday makes the following Monday a holiday. Once-off holidays the President declares (an
 * election day, say) are not predictable: add them with HR_PUBLIC_HOLIDAYS.
 */
final class SouthAfricanHolidays
{
    private const FIXED = ['01-01', '03-21', '04-27', '05-01', '06-16', '08-09', '09-24', '12-16', '12-25', '12-26'];

    /** @var array<int, array<string, true>> */
    private static array $cache = [];

    /** @return array<string, true> Y-m-d => true */
    public static function forYear(int $year): array
    {
        if (isset(self::$cache[$year])) {
            return self::$cache[$year];
        }

        $days = array_map(fn (string $md) => $year.'-'.$md, self::FIXED);
        $easter = self::easterSunday($year);
        $days[] = $easter->modify('-2 days')->format('Y-m-d'); // Good Friday
        $days[] = $easter->modify('+1 day')->format('Y-m-d');  // Family Day

        $all = [];
        foreach ($days as $day) {
            $all[$day] = true;
            $date = new \DateTimeImmutable($day);
            if ((int) $date->format('N') === 7) {
                $all[$date->modify('+1 day')->format('Y-m-d')] = true; // Sunday -> Monday (s2(1))
            }
        }

        return self::$cache[$year] = $all;
    }

    /** Anonymous Gregorian algorithm (Meeus/Jones/Butcher); no calendar extension needed. */
    private static function easterSunday(int $year): \DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }
}
