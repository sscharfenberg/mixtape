<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use LogicException;

/**
 * THE INSTANCE'S CALENDAR — which local DAY and which local YEAR a stored instant belongs to, and
 * back again: the stored-time range one local day, or one local year, covers.
 *
 * TWO TIMEZONES, AND NEITHER IS THE BROWSER'S. Every timestamp, `plays.played_at` included, is
 * stored and read in `app.timezone`, which stays UTC — changing it would shift every stored time
 * by the offset. The calendar a reader means by "last Saturday" or "my 2026" is the instance's,
 * `mixtape.timezone` (MIXTAPE_TIMEZONE), the zone its readers live in. Storage never converts;
 * only bucketing does, and this class is the one place it happens, so the history's days and
 * the year page's year are cut at the same midnight. A per-reader zone would need one sent up
 * with every request and would make two readers' "Saturday" different spans of the same rows;
 * an instance is a household and its friends, who share a clock.
 *
 * A REAL ZONE, NEVER AN OFFSET. "+01:00" is right for half of a German year, so the name must be
 * one of PHP's canonical IANA identifiers (`DateTimeZone::listIdentifiers()`: a Region/City, or
 * UTC), whose rules carry every DST change. A local day is therefore 23 or 25 hours long twice a
 * year, and every range here is built from two local midnights rather than by adding 24 hours.
 *
 * AN INVALID NAME FAILS LOUDLY, AND ONLY WHERE IT IS USED. A silent fallback to UTC would cut
 * every day at the wrong midnight with nothing anywhere saying so. A check at boot — in a service
 * provider, or by throwing from the config file — would be loud on the wrong pages: every request
 * would fail, the player and the share links friends are holding included (and `config:cache`
 * clears the old cache before it evaluates, so a deploy could not even fall back to it), all for
 * a typo in a setting two pages read. So `configured()` throws, naming the variable and the
 * value, and the history and year pages answer 500 with that message in the log while the rest
 * of the site keeps working.
 *
 * ONE CODE PATH FOR BOTH ENGINES. Postgres serves the app and sqlite its tests, and neither is
 * asked to convert anything: a boundary is computed here and handed to the database as a plain
 * stored-time string for a RANGE on `played_at` (which `plays (user_id, played_at)` serves), and
 * grouping into local days happens in PHP over rows that range has already narrowed. The
 * alternative — `AT TIME ZONE` on Postgres, `datetime(…, 'localtime')` or a hand-computed
 * offset on sqlite — is two spellings of one rule, and the production half would be the one no
 * test ever runs.
 */
final readonly class InstanceCalendar
{
    /** The format `played_at` is stored, read and compared in — the query grammar's own. */
    private const string STORED = 'Y-m-d H:i:s';

    /** Both zones are resolved once, so each conversion below is arithmetic on two objects. */
    private function __construct(
        public DateTimeZone $timezone,
        private DateTimeZone $storage,
    ) {}

    /**
     * The calendar `mixtape.timezone` names, with `app.timezone` as the zone stored times are in.
     *
     * Blank is UTC, like absent: a blank dotenv line arrives as an empty STRING rather than null,
     * and the two must not mean different things. Anything that is not a canonical identifier
     * throws — the class docblock says why loudly, and why here rather than at boot. Read per
     * call rather than cached in a static, so a test (or `config:cache`) that changes the setting
     * is seen at once; resolving it costs microseconds.
     *
     * @throws InvalidArgumentException when MIXTAPE_TIMEZONE is not a canonical IANA identifier
     */
    public static function configured(): self
    {
        $name = trim((string) config('mixtape.timezone'));
        $name = $name === '' ? 'UTC' : $name;

        if (! in_array($name, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException(sprintf(
                'MIXTAPE_TIMEZONE "%s" is not a canonical IANA timezone identifier. Use a Region/City name '
                .'such as "Europe/Berlin", or "UTC"; fixed offsets and abbreviations ("+01:00", "CET") are '
                .'refused because they are wrong for half of the year.',
                $name,
            ));
        }

        return new self(new DateTimeZone($name), new DateTimeZone((string) config('app.timezone')));
    }

    /**
     * The local calendar day, `YYYY-MM-DD`, that a stored instant falls on.
     *
     * Takes the column's raw string as well as a Carbon, because the history's day list reads the
     * whole of a reader's `played_at` column and should not pay for a model per row. Measured:
     * under a microsecond a conversion (87 ms for 100,000), so even a decade of daily listening is
     * a few milliseconds.
     *
     * @param  DateTimeInterface|string  $stored  a Carbon off a model, or the column's raw value in `app.timezone`
     */
    public function dayOf(DateTimeInterface|string $stored): string
    {
        return $this->local($stored)->format('Y-m-d');
    }

    /** The local calendar year a stored instant falls in — New Year's first hour is the new year's. */
    public function yearOf(DateTimeInterface|string $stored): int
    {
        return (int) $this->local($stored)->format('Y');
    }

    /**
     * The stored-time range covering the local days `$first` to `$last`, both whole — half-open,
     * `[midnight starting $first, midnight ending $last)`, so a listen at 23:59:59.5 local is the
     * day's own and nothing falls between two days.
     *
     * Built from the two local midnights, never by adding hours, which is what keeps a DST day
     * the 23 or 25 hours it really is.
     *
     * @param  string  $first  the earliest local day, `YYYY-MM-DD`
     * @param  string  $last  the latest local day, `YYYY-MM-DD` — may equal `$first`
     * @return array{string, string} `[from, until)` as stored-time strings, for a range on `played_at`
     */
    public function days(string $first, string $last): array
    {
        return [$this->stored($this->midnight($first)), $this->stored($this->midnight($last)->modify('+1 day'))];
    }

    /**
     * The stored-time range covering one local calendar year, `[1 Jan, 1 Jan next year)` at local
     * midnight — so in Berlin a year begins at 23:00 UTC on the 31st, and in summer-time zones of
     * the south it ends at a different offset from the one it began at.
     *
     * @return array{string, string} `[from, until)` as stored-time strings, for a range on `played_at`
     */
    public function year(int $year): array
    {
        return [
            $this->stored($this->midnight(sprintf('%04d-01-01', $year))),
            $this->stored($this->midnight(sprintf('%04d-01-01', $year + 1))),
        ];
    }

    /**
     * The year it is now on this instance's calendar — what `/history/year` opens on. Through
     * `now()` rather than a bare `DateTimeImmutable`, so a test's `travelTo` reaches it.
     */
    public function currentYear(): int
    {
        return (int) now($this->timezone)->format('Y');
    }

    /**
     * This day one year ago on this instance's calendar, `YYYY-MM-DD` — the day "a year ago today"
     * reads. A leap day maps to 28 February rather than overflowing into March: the reader asked
     * about the day a year back, and 1 March is a different day of the year.
     */
    public function sameDayLastYear(): string
    {
        return now($this->timezone)->subYearNoOverflow()->format('Y-m-d');
    }

    /**
     * Today on this instance's calendar, `YYYY-MM-DD` — what "this week" and "last month" are
     * counted from. Through `now()`, so a test's `travelTo` reaches it.
     */
    public function today(): string
    {
        return now($this->timezone)->format('Y-m-d');
    }

    /**
     * The Unix second at which local day `$day` begins — how a window or a bar of a chart is
     * named to a client that speaks timestamps (the scrobbler's charts), from the same local
     * midnight a stored-time range is cut at.
     *
     * @param  string  $day  a local calendar day, `YYYY-MM-DD`
     */
    public function timestamp(string $day): int
    {
        return $this->midnight($day)->getTimestamp();
    }

    /**
     * A stored instant as an immutable in the instance's zone. A string is read in `app.timezone`
     * (the zone it was written in); one that carries its own offset keeps it, which is PHP's rule.
     */
    private function local(DateTimeInterface|string $stored): DateTimeImmutable
    {
        $instant = is_string($stored)
            ? new DateTimeImmutable($stored, $this->storage)
            : DateTimeImmutable::createFromInterface($stored);

        return $instant->setTimezone($this->timezone);
    }

    /**
     * The local midnight that begins `$day`. Where a zone skips midnight itself for DST, PHP moves
     * to the first instant that exists, which is still where that day begins.
     *
     * @param  string  $day  a local calendar day, `YYYY-MM-DD` — only ever this class's own output or a year it formatted
     */
    private function midnight(string $day): DateTimeImmutable
    {
        $midnight = DateTimeImmutable::createFromFormat('!Y-m-d', $day, $this->timezone);

        if ($midnight === false) {
            throw new LogicException("Not a calendar day: \"{$day}\".");
        }

        return $midnight;
    }

    /** A local instant as the stored-time string a range on `played_at` compares against. */
    private function stored(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone($this->storage)->format(self::STORED);
    }
}
