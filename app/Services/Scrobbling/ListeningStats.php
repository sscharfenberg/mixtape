<?php

declare(strict_types=1);

namespace App\Services\Scrobbling;

use App\Enums\ListenBrainzRange;
use App\Models\Play;
use App\Models\User;
use App\Services\History\ListeningRankings;
use App\Support\InstanceCalendar;
use Carbon\CarbonImmutable;

/**
 * ONE READER'S CHARTS FOR ONE PERIOD, as a scrobbler asks for them (docs/scrobbling.md → Charts):
 * the window a ListenBrainz `range` covers on this instance's calendar, and the listening
 * activity drawn over it.
 *
 * THE WINDOW IS RESOLVED ONCE, here, and everything a chart reads is cut by it — the rankings
 * through App\Services\History\ListeningRankings, the activity bars below, and the timestamps the
 * answer names its period with — so a chart's list and its totals describe the same days.
 *
 * LOCAL DAYS, AS THE HISTORY PAGES HAVE THEM. "This week" is the instance's Monday to Monday
 * (App\Support\InstanceCalendar), not UTC's, so a listen on Sunday evening in Berlin is in the
 * week the history page shows it in. Pano labels the bars from their timestamps in the phone's
 * own zone; on a phone in the instance's zone the two calendars are one.
 *
 * WORKED OUT ON EVERY REQUEST, where ListenBrainz precomputes. A reader's listens are hundreds to
 * a few thousand rows, the queries are the year page's, and the scrobbler caches a chart itself —
 * a cache here would only make a listen just sent missing from the chart a reader opens to check it.
 */
final readonly class ListeningStats
{
    /** The window's edges and the calendar they were cut on, resolved by {@see for()}. */
    private function __construct(
        public User $user,
        public ListenBrainzRange $range,
        private InstanceCalendar $calendar,
        private CarbonImmutable $from,
        private CarbonImmutable $until,
    ) {}

    /**
     * The period `$range` names for `$user`, on today's instance calendar.
     *
     * Only `all_time` asks the database where it begins: the first and the last listen are two
     * probes of `plays (user_id, played_at)`, and every other range is calendar arithmetic on today.
     */
    public static function for(User $user, ListenBrainzRange $range): self
    {
        $calendar = InstanceCalendar::configured();
        $today = self::date($calendar->today());
        $firstYear = $lastYear = $today->year;

        if ($range === ListenBrainzRange::AllTime) {
            $plays = fn () => Play::query()->where('user_id', $user->id);
            $first = $plays()->min('played_at');
            $last = $plays()->max('played_at');

            if ($first !== null && $last !== null) {
                $firstYear = min($firstYear, $calendar->yearOf((string) $first));
                $lastYear = max($lastYear, $calendar->yearOf((string) $last));
            }
        }

        [$from, $until] = $range->days($today, $firstYear, $lastYear);

        return new self($user, $range, $calendar, $from, $until);
    }

    /**
     * The window as stored times, `[from, until)` — what a ranking's `played_at` range compares
     * against.
     *
     * @return array{string, string}
     */
    public function window(): array
    {
        return $this->calendar->days($this->from->toDateString(), $this->until->subDay()->toDateString());
    }

    /** The Unix second the window opens at — its first local midnight. */
    public function fromTimestamp(): int
    {
        return $this->calendar->timestamp($this->from->toDateString());
    }

    /** The Unix second the window closes at, exclusive — the local midnight after its last day. */
    public function untilTimestamp(): int
    {
        return $this->calendar->timestamp($this->until->toDateString());
    }

    /**
     * The listening activity: every bar of the period with the listens inside it, oldest first, in
     * ListenBrainz's shape. A bar with none is a zero rather than a gap, and so is a bar of a
     * `this_…` period that has not happened yet, because the chart draws the whole period.
     *
     * EVERY LISTEN COUNTS, a chapter as much as a song — this is how much the reader listened,
     * the same figure as the year page's months. One read of the window's instants, bucketed into
     * local days in PHP, as ListeningYear does and for its reason: a local day is not one portable
     * SQL expression. A bar's `to_ts` is its last second, as ListenBrainz writes it.
     *
     * @return list<array{from_ts: int, to_ts: int, listen_count: int, time_range: string}>
     */
    public function activity(): array
    {
        $bars = [];
        $counts = [];

        $instants = ListeningRankings::plays($this->user, $this->window())->pluck('plays.played_at');

        foreach ($instants as $playedAt) {
            $day = $this->calendar->dayOf((string) $playedAt);
            $bars[$day] ??= $this->range->barOf(self::date($day))->toDateString();
            $counts[$bars[$day]] = ($counts[$bars[$day]] ?? 0) + 1;
        }

        return array_map(fn (array $bar): array => [
            'from_ts' => $this->calendar->timestamp($bar[0]->toDateString()),
            'to_ts' => $this->calendar->timestamp($bar[1]->toDateString()) - 1,
            'listen_count' => $counts[$bar[0]->toDateString()] ?? 0,
            'time_range' => $this->range->label($bar[0]),
        ], $this->range->bars($this->from, $this->until));
    }

    /** A local calendar day as a date to step through — midnight, in UTC, which is only a container here. */
    private static function date(string $day): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC');
    }
}
