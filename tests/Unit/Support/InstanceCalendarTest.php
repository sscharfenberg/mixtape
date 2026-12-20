<?php

namespace Tests\Unit\Support;

use App\Support\InstanceCalendar;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * THE INSTANCE'S CALENDAR — App\Support\InstanceCalendar, the one place a stored UTC instant
 * becomes a local day or year, and a local day or year becomes a stored range.
 *
 * What is pinned here is the arithmetic the two history pages stand on, without a request in
 * the way:
 *
 *   - DST IS THE ZONE'S, NOT AN OFFSET'S. Berlin's spring day is 23 hours and its autumn day 25;
 *     a range built by adding 24 hours, or a fixed "+01:00", is an hour wrong half the year.
 *   - A YEAR STARTS AT LOCAL MIDNIGHT, which in Berlin is 23:00 UTC on New Year's Eve.
 *   - ONLY A CANONICAL IDENTIFIER IS ACCEPTED, and blank means UTC like absent does. An offset or
 *     an abbreviation is refused rather than quietly used, and the message names the variable.
 *
 * The pages' own use of it — days, paging, the year's figures, "this year" — is pinned in
 * tests/Feature/History/.
 */
class InstanceCalendarTest extends TestCase
{
    /** The calendar for `$zone`, read the way the app reads it — through the config. */
    private function calendar(string $zone): InstanceCalendar
    {
        config(['mixtape.timezone' => $zone]);

        return InstanceCalendar::configured();
    }

    public function test_a_listen_after_local_midnight_is_the_next_days_in_winter_and_in_summer(): void
    {
        $berlin = $this->calendar('Europe/Berlin');

        // CET (+01:00): 23:30 UTC is 00:30 on the 15th; 22:30 UTC is still the 14th.
        $this->assertSame('2026-03-15', $berlin->dayOf('2026-03-14 23:30:00'));
        $this->assertSame('2026-03-14', $berlin->dayOf('2026-03-14 22:30:00'));
        // CEST (+02:00): the boundary moves an hour — 22:30 UTC is already July 2nd.
        $this->assertSame('2026-07-02', $berlin->dayOf('2026-07-01 22:30:00'));
        $this->assertSame('2026-07-01', $berlin->dayOf('2026-07-01 21:30:00'));
    }

    public function test_a_days_range_follows_the_dst_change_rather_than_adding_24_hours(): void
    {
        $berlin = $this->calendar('Europe/Berlin');

        // The spring change: 29 March is 23 hours long, midnight CET to midnight CEST.
        $this->assertSame(['2026-03-28 23:00:00', '2026-03-29 22:00:00'], $berlin->days('2026-03-29', '2026-03-29'));
        // The autumn change: 25 October is 25 hours long.
        $this->assertSame(['2026-10-24 22:00:00', '2026-10-25 23:00:00'], $berlin->days('2026-10-25', '2026-10-25'));
        // A span of days runs from the first one's midnight to the midnight ending the last.
        $this->assertSame(['2026-03-27 23:00:00', '2026-03-30 22:00:00'], $berlin->days('2026-03-28', '2026-03-30'));
    }

    public function test_a_year_runs_from_local_midnight_to_local_midnight(): void
    {
        $berlin = $this->calendar('Europe/Berlin');

        $this->assertSame(['2026-12-31 23:00:00', '2027-12-31 23:00:00'], $berlin->year(2027));
        $this->assertSame(2027, $berlin->yearOf('2026-12-31 23:30:00'));
        $this->assertSame(2026, $berlin->yearOf('2026-12-31 22:59:59'));
    }

    public function test_utc_cuts_at_utc_midnight(): void
    {
        // The default, and what every instance that sets nothing still gets.
        $utc = $this->calendar('UTC');

        $this->assertSame('2026-03-14', $utc->dayOf('2026-03-14 23:30:00'));
        $this->assertSame(['2026-03-14 00:00:00', '2026-03-15 00:00:00'], $utc->days('2026-03-14', '2026-03-14'));
        $this->assertSame(['2026-01-01 00:00:00', '2027-01-01 00:00:00'], $utc->year(2026));
    }

    public function test_the_current_year_is_the_instances_rather_than_utcs(): void
    {
        $this->travelTo('2026-12-31 23:30:00');

        $this->assertSame(2027, $this->calendar('Europe/Berlin')->currentYear());
        $this->assertSame(2026, $this->calendar('UTC')->currentYear());
    }

    public function test_today_is_the_instances_rather_than_utcs(): void
    {
        $this->travelTo('2026-03-14 23:30:00');

        $this->assertSame('2026-03-15', $this->calendar('Europe/Berlin')->today());
        $this->assertSame('2026-03-14', $this->calendar('UTC')->today());
    }

    public function test_a_days_timestamp_is_its_local_midnight(): void
    {
        // The second the stored range for the same day starts at, named as a Unix time: 23:00 UTC
        // the evening before in Berlin's winter, 22:00 UTC in its summer.
        $berlin = $this->calendar('Europe/Berlin');

        $this->assertSame(strtotime('2026-03-13 23:00:00 UTC'), $berlin->timestamp('2026-03-14'));
        $this->assertSame(strtotime('2026-07-13 22:00:00 UTC'), $berlin->timestamp('2026-07-14'));
        $this->assertSame(strtotime($berlin->days('2026-03-14', '2026-03-14')[0].' UTC'), $berlin->timestamp('2026-03-14'));
    }

    public function test_blank_is_utc_like_absent(): void
    {
        // A blank dotenv line arrives as an empty string, not null — and must not be an error.
        $this->assertSame('UTC', $this->calendar('')->timezone->getName());
        $this->assertSame('UTC', $this->calendar('  ')->timezone->getName());
    }

    /**
     * Names PHP would happily construct a DateTimeZone from, and which are still refused — plus
     * plain typos. Each is a way an instance could end up cutting days at the wrong midnight.
     *
     * @return array<string, array{string}>
     */
    public static function refusedNames(): array
    {
        return [
            'a typo' => ['Europe/Berln'],
            'a fixed offset, wrong half the year' => ['+01:00'],
            'an abbreviation' => ['CET'],
            'the wrong case' => ['europe/berlin'],
            'a city without its region' => ['Berlin'],
        ];
    }

    #[DataProvider('refusedNames')]
    public function test_anything_but_a_canonical_identifier_is_refused_by_name(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("MIXTAPE_TIMEZONE \"{$name}\" is not a canonical IANA timezone identifier");

        $this->calendar($name);
    }
}
