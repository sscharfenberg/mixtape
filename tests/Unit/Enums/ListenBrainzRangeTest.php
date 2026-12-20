<?php

namespace Tests\Unit\Enums;

use App\Enums\ListenBrainzRange;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * THE PERIODS A SCROBBLER'S CHARTS ASK FOR — App\Enums\ListenBrainzRange, as calendar arithmetic
 * without a request in the way. The instance's calendar and the charts that read these windows
 * are pinned in tests/Feature/Scrobbling/UserStatsTest.php.
 *
 *   - A BARE WORD IS THE WHOLE PERIOD BEFORE, never "the past seven days": `week` on a Wednesday
 *     is last Monday to this Monday, and `month` on 31 March is February (a month subtracted from
 *     the 31st overflows into March).
 *   - WEEKS START ON MONDAY, and a Monday is its own week's start.
 *   - THE ACTIVITY CHART IS THE PICKED PERIOD ALONE, in ListenBrainz's bar sizes — a quarter in
 *     days, because Pano titles its axis "days" — and the bars tile it exactly.
 */
class ListenBrainzRangeTest extends TestCase
{
    /** A calendar day as the enum receives it. */
    private static function day(string $day): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC');
    }

    /**
     * `[today, range, first day, day after the last]` — across a Wednesday, a Monday, New Year's
     * Day, the first of July and the 31st of a month.
     *
     * @return array<string, array{string, ListenBrainzRange, string, string}>
     */
    public static function windows(): array
    {
        return [
            'this week, midweek' => ['2026-12-16', ListenBrainzRange::ThisWeek, '2026-12-14', '2026-12-21'],
            'last week, midweek' => ['2026-12-16', ListenBrainzRange::Week, '2026-12-07', '2026-12-14'],
            'this week, on its Monday' => ['2026-12-14', ListenBrainzRange::ThisWeek, '2026-12-14', '2026-12-21'],
            'last week, on a Monday' => ['2026-12-14', ListenBrainzRange::Week, '2026-12-07', '2026-12-14'],
            'this month' => ['2026-12-16', ListenBrainzRange::ThisMonth, '2026-12-01', '2027-01-01'],
            'last month' => ['2026-12-16', ListenBrainzRange::Month, '2026-11-01', '2026-12-01'],
            'last month, on the 31st' => ['2026-03-31', ListenBrainzRange::Month, '2026-02-01', '2026-03-01'],
            'last month, on New Year' => ['2026-01-01', ListenBrainzRange::Month, '2025-12-01', '2026-01-01'],
            'last quarter' => ['2026-12-16', ListenBrainzRange::Quarter, '2026-07-01', '2026-10-01'],
            'last quarter, on New Year' => ['2026-01-01', ListenBrainzRange::Quarter, '2025-10-01', '2026-01-01'],
            'last quarter, on 1 July' => ['2026-07-01', ListenBrainzRange::Quarter, '2026-04-01', '2026-07-01'],
            'last half year, in the second half' => ['2026-12-16', ListenBrainzRange::HalfYearly, '2026-01-01', '2026-07-01'],
            'last half year, in the first half' => ['2026-03-31', ListenBrainzRange::HalfYearly, '2025-07-01', '2026-01-01'],
            'last half year, on 1 July' => ['2026-07-01', ListenBrainzRange::HalfYearly, '2026-01-01', '2026-07-01'],
            'this year' => ['2026-12-16', ListenBrainzRange::ThisYear, '2026-01-01', '2027-01-01'],
            'last year' => ['2026-12-16', ListenBrainzRange::Year, '2025-01-01', '2026-01-01'],
            'last year, on New Year' => ['2026-01-01', ListenBrainzRange::Year, '2025-01-01', '2026-01-01'],
        ];
    }

    #[DataProvider('windows')]
    public function test_each_range_covers_its_own_days(string $today, ListenBrainzRange $range, string $from, string $until): void
    {
        [$first, $after] = $range->days(self::day($today), 2026, 2026);

        $this->assertSame([$from, $until], [$first->toDateString(), $after->toDateString()]);
    }

    public function test_all_time_is_every_calendar_year_from_the_first_listen_to_the_last(): void
    {
        [$first, $after] = ListenBrainzRange::AllTime->days(self::day('2026-12-16'), 2023, 2026);

        $this->assertSame(['2023-01-01', '2027-01-01'], [$first->toDateString(), $after->toDateString()]);
    }

    public function test_a_quarters_bars_are_its_days(): void
    {
        // Pano draws a quarter's chart as days whatever arrives, so a bar must be one.
        $bars = ListenBrainzRange::Quarter->bars(self::day('2026-07-01'), self::day('2026-10-01'));

        $this->assertCount(92, $bars);
        $this->assertSame(['2026-07-01', '2026-07-02'], [$bars[0][0]->toDateString(), $bars[0][1]->toDateString()]);
        $this->assertSame(['2026-09-30', '2026-10-01'], [$bars[91][0]->toDateString(), $bars[91][1]->toDateString()]);
        $this->assertSame('2026-07-03', ListenBrainzRange::Quarter->barOf(self::day('2026-07-03'))->toDateString());
    }

    public function test_a_month_is_the_bar_of_any_of_its_days(): void
    {
        $this->assertSame('2026-07-01', ListenBrainzRange::Year->barOf(self::day('2026-07-31'))->toDateString());
        $this->assertSame('2026-01-01', ListenBrainzRange::AllTime->barOf(self::day('2026-07-31'))->toDateString());
    }

    public function test_the_bars_tile_the_picked_period_alone(): void
    {
        $this->assertCount(7, ListenBrainzRange::ThisWeek->bars(self::day('2026-12-14'), self::day('2026-12-21')));
        $this->assertCount(28, ListenBrainzRange::Month->bars(self::day('2026-02-01'), self::day('2026-03-01')));
        $this->assertCount(6, ListenBrainzRange::HalfYearly->bars(self::day('2026-01-01'), self::day('2026-07-01')));
        $this->assertCount(12, ListenBrainzRange::ThisYear->bars(self::day('2026-01-01'), self::day('2027-01-01')));
        $this->assertCount(4, ListenBrainzRange::AllTime->bars(self::day('2023-01-01'), self::day('2027-01-01')));
    }

    public function test_a_bar_is_named_in_listenbrainzs_english(): void
    {
        $this->assertSame('Monday 14 December 2026', ListenBrainzRange::ThisWeek->label(self::day('2026-12-14')));
        $this->assertSame('Monday 06 July 2026', ListenBrainzRange::Quarter->label(self::day('2026-07-06')));
        $this->assertSame('July 2026', ListenBrainzRange::Year->label(self::day('2026-07-01')));
        $this->assertSame('2026', ListenBrainzRange::AllTime->label(self::day('2026-01-01')));
    }
}
