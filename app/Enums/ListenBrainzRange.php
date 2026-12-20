<?php

declare(strict_types=1);

namespace App\Enums;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * THE PERIODS A SCROBBLER'S CHARTS ASK FOR — ListenBrainz's `range` parameter
 * (docs/scrobbling.md → Charts). A case's value is the word on the wire.
 *
 * WHICH DAYS EACH ONE COVERS is ListenBrainz's own reading, so a chart the app titles "last month"
 * covers what the app means by it: a `this_…` range is the period today falls in, the bare words
 * are the whole period BEFORE it (`week` is last Monday to this Monday, not the past seven days),
 * and `all_time` is every calendar year the reader has listened in. Weeks start on Monday, as they
 * do in ListenBrainz and in Pano Scrobbler.
 *
 * THE DAYS ARE THE INSTANCE'S LOCAL CALENDAR DAYS, handled here as plain dates; InstanceCalendar
 * turns them into stored times and timestamps. A date has no time of day and no zone, so stepping
 * one is exact whichever zone the Carbon holding it happens to carry.
 *
 * WHAT ITS ACTIVITY CHART DRAWS is the picked period alone, in ListenBrainz's bar sizes: a day for
 * a week, a month or a quarter, a month for half a year or a year, a year for all time. The sizes
 * are not ours to choose, because Pano reads them off the range rather than off the bars — it
 * titles a quarter's axis "days" and names each bar after the day it starts on, so a week-long bar
 * would read as one day's listening; its chart scrolls, so ninety-odd bars are fine. ListenBrainz
 * sends the period before as well, for a comparison its own site overlays; Pano draws every bar it
 * receives in one row, so there the extra half would read as listening inside the picked period.
 */
enum ListenBrainzRange: string
{
    case ThisWeek = 'this_week';
    case Week = 'week';
    case ThisMonth = 'this_month';
    case Month = 'month';
    case Quarter = 'quarter';
    case HalfYearly = 'half_yearly';
    case ThisYear = 'this_year';
    case Year = 'year';
    case AllTime = 'all_time';

    /**
     * The local days the range covers, `[from, until)` — its first day and the day after its last.
     *
     * `all_time` is whole calendar years, so its chart's bars and its window share their edges:
     * from New Year of the first listen's year to the New Year after the later of today and the
     * last listen (a phone whose clock runs fast may report a listen a little ahead of today).
     *
     * @param  CarbonImmutable  $today  the instance's today, at midnight
     * @param  int  $firstYear  the calendar year of the reader's first listen (today's when there is none)
     * @param  int  $lastYear  the later of today's calendar year and the last listen's
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    public function days(CarbonImmutable $today, int $firstYear, int $lastYear): array
    {
        $monday = $today->startOfWeek(CarbonInterface::MONDAY);
        $month = $today->startOfMonth();
        $quarter = $today->firstOfQuarter();
        $half = $today->month <= 6 ? $today->startOfYear() : $today->startOfYear()->setMonth(7);
        $year = $today->startOfYear();

        return match ($this) {
            self::ThisWeek => [$monday, $monday->addWeek()],
            self::Week => [$monday->subWeek(), $monday],
            self::ThisMonth => [$month, $month->addMonthNoOverflow()],
            self::Month => [$month->subMonthNoOverflow(), $month],
            self::Quarter => [$quarter->subMonthsNoOverflow(3), $quarter],
            self::HalfYearly => [$half->subMonthsNoOverflow(6), $half],
            self::ThisYear => [$year, $year->addYear()],
            self::Year => [$year->subYear(), $year],
            self::AllTime => [$year->setDate($firstYear, 1, 1), $year->setDate($lastYear + 1, 1, 1)],
        };
    }

    /**
     * The activity chart's bars over `[from, until)`, oldest first, each as `[first day, day after
     * its last)`. Every window starts and ends on a bar's edge, so the bars tile it exactly.
     *
     * @return list<array{CarbonImmutable, CarbonImmutable}>
     */
    public function bars(CarbonImmutable $from, CarbonImmutable $until): array
    {
        $bars = [];

        for ($start = $from; $start < $until; $start = $end) {
            $end = $this->barAfter($start);
            $bars[] = [$start, $end];
        }

        return $bars;
    }

    /**
     * The first day of the bar a listening day falls in — the key a listen is counted under, and
     * the first day of one of {@see bars()}'s bars for any day inside the window.
     */
    public function barOf(CarbonImmutable $day): CarbonImmutable
    {
        return match ($this->unit()) {
            'day' => $day,
            'month' => $day->startOfMonth(),
            'year' => $day->startOfYear(),
        };
    }

    /**
     * A bar's name in words, in ListenBrainz's English spelling ("Monday 27 April 2026",
     * "April 2026", "2026"). Pano names its bars itself from their timestamps in the phone's
     * language, so this is the fallback a client without that logic shows.
     */
    public function label(CarbonImmutable $start): string
    {
        return $start->format(match ($this->unit()) {
            'day' => 'l d F Y',
            'month' => 'F Y',
            'year' => 'Y',
        });
    }

    /** The first day of the bar after the one that `$start` begins. */
    private function barAfter(CarbonImmutable $start): CarbonImmutable
    {
        return match ($this->unit()) {
            'day' => $start->addDay(),
            'month' => $start->startOfMonth()->addMonthNoOverflow(),
            'year' => $start->startOfYear()->addYear(),
        };
    }

    /**
     * How long one bar of this range's activity chart is — ListenBrainz's sizes, which Pano
     * assumes (see the enum's note).
     *
     * @return 'day'|'month'|'year'
     */
    private function unit(): string
    {
        return match ($this) {
            self::ThisWeek, self::Week, self::ThisMonth, self::Month, self::Quarter => 'day',
            self::HalfYearly, self::ThisYear, self::Year => 'month',
            self::AllTime => 'year',
        };
    }
}
