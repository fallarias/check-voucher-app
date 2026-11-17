<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Working-time maths for the Duration column of the Voucher Logs page.
 *
 * Change the working hours HERE (the only place they are defined).
 */
class WorkingTime
{
    /** Normal day starts at [hour, minute]. Nothing before this is ever counted. */
    public const DAY_START = [8, 0];

    /** Normal day ends at [hour, minute]. A later employee click the same day extends it (overtime). */
    public const DAY_END = [17, 0];

    /** Normal working days, ISO numbers: 1 = Monday ... 7 = Sunday. Other days count only with an employee click. */
    public const WORK_DAYS = [1, 2, 3, 4, 5];

    /** What "1 day" means when the duration is displayed. */
    public const HOURS_PER_DAY = 8;

    /**
     * Counted seconds between $from and $to.
     *
     * @param  DateTimeInterface[]  $clicks  every employee click (Receive / To Be Advise / Release)
     *                                       of the same voucher; they extend the window of their day
     */
    public static function seconds(DateTimeInterface $from, DateTimeInterface $to, array $clicks = []): int
    {
        $from = DateTimeImmutable::createFromInterface($from);
        $to   = DateTimeImmutable::createFromInterface($to)->setTimezone($from->getTimezone());

        if ($to->getTimestamp() <= $from->getTimestamp()) {
            return 0;
        }

        // latest employee click of each calendar day: 'Y-m-d' => timestamp
        $latest = [];
        foreach ($clicks as $click) {
            $c   = DateTimeImmutable::createFromInterface($click)->setTimezone($from->getTimezone());
            $key = $c->format('Y-m-d');

            if (! isset($latest[$key]) || $c->getTimestamp() > $latest[$key]) {
                $latest[$key] = $c->getTimestamp();
            }
        }

        $total = 0;
        $day   = $from->setTime(0, 0);
        $last  = $to->setTime(0, 0);

        while ($day <= $last) {
            $click = $latest[$day->format('Y-m-d')] ?? null;
            $start = $day->setTime(...self::DAY_START)->getTimestamp();

            if (in_array((int) $day->format('N'), self::WORK_DAYS, true)) {
                $end = $day->setTime(...self::DAY_END)->getTimestamp();
                if ($click !== null && $click > $end) {
                    $end = $click; // overtime proven by an employee click
                }
            } elseif ($click !== null) {
                $end = $click;     // weekend work proven by an employee click
            } else {
                $day = $day->modify('+1 day');
                continue;          // weekend without a click: not counted
            }

            $s = max($from->getTimestamp(), $start);
            $e = min($to->getTimestamp(), $end);

            if ($e > $s) {
                $total += $e - $s;
            }

            $day = $day->modify('+1 day');
        }

        return $total;
    }

    /** 0 -> "< 1 min", 1920 -> "32 mins", 7800 -> "2 hrs 10 mins", 11 working hours -> "1 day 3 hrs" */
    public static function format(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), 60);

        if ($minutes < 1) {
            return '< 1 min';
        }

        $unit    = fn (int $n, string $word) => $n . ' ' . $word . ($n === 1 ? '' : 's');
        $dayMins = self::HOURS_PER_DAY * 60;

        if ($minutes < 60) {
            return $unit($minutes, 'min');
        }

        if ($minutes < $dayMins) {
            $h = intdiv($minutes, 60);
            $m = $minutes % 60;

            return $unit($h, 'hr') . ($m ? ' ' . $unit($m, 'min') : '');
        }

        $d = intdiv($minutes, $dayMins);
        $h = intdiv($minutes % $dayMins, 60);

        return $unit($d, 'day') . ($h ? ' ' . $unit($h, 'hr') : '');
    }
}
