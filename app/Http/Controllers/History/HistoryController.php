<?php

declare(strict_types=1);

namespace App\Http\Controllers\History;

use App\Enums\TrackType;
use App\Http\Controllers\Controller;
use App\Http\Requests\History\ShowHistoryRequest;
use App\Models\Play;
use App\Support\InstanceCalendar;
use Illuminate\Database\Eloquent\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * WHAT THIS READER HAS LISTENED TO, AND WHEN (`GET /history`, route `history`, behind auth).
 *
 * The other half of `plays`, which the player WRITES and every other reader sums — the
 * most-played widgets count these rows without ever saying what any of them were. This page is the one place the events themselves are
 * shown, which is also what makes a half-finished evening easy to pick up again.
 *
 * IT PAGES OVER DAYS, NOT OVER PLAYS, and that is the whole shape of it. A listening history
 * read as a flat feed answers "what did I play recently" and nothing else; read as days it
 * answers "what did I put on last Saturday", which is the question somebody actually arrives
 * with. So the unit of the page — of the accordion, of the pager, of `LIMIT` — is a day that
 * had listening in it. Twenty-five of them is about a month for a daily listener and a year
 * for an occasional one, which is the right amount of scrolling for both.
 *
 * A DAY IS THE INSTANCE'S LOCAL DAY — `mixtape.timezone` (MIXTAPE_TIMEZONE), not the stored
 * UTC and not the reader's browser. A listen at 00:30 in Berlin belongs to that morning, and a
 * day is cut at that zone's midnight, DST included. App\Support\InstanceCalendar owns the rule
 * (and argues the instance zone against a per-reader one); the page receives the zone's name as
 * `timezone`, so the clock on each row is read on the same calendar as the heading above it.
 *
 * THE DAYS ARE BUCKETED IN PHP, from the reader's `played_at` column alone. A local day is not
 * something one portable SQL expression can say: `date(played_at)` is the UTC day, and the
 * spellings that shift it (`AT TIME ZONE`, sqlite's modifiers) differ per engine, so the
 * production half would be the one no test runs. Reading one timestamp per listen instead is
 * one code path for Postgres and sqlite, and it is cheap at this instance's scale — measured on
 * the live instance: three readers have listened, the heaviest 549 times in all, and a
 * conversion costs under a microsecond. It walks `plays (user_id, played_at)` in order, so the
 * days come out newest first and a repeat is always the previous one.
 *
 * TWO QUERIES, AND THE SECOND IS A RANGE. Having the page's days, their plays are fetched as
 * `[local midnight starting the oldest, local midnight ending the newest)`, converted to stored
 * time: the days on a page are CONSECUTIVE in the descending sequence of days that have plays,
 * so everything inside that span belongs to one of them. A range on `played_at` answers exactly
 * those rows and rides `plays (user_id, played_at)`, the index the migration calls "a user's
 * history feed" — where a `whereIn` on an expression of the column could only scan.
 */
class HistoryController extends Controller
{
    /**
     * How many DAYS one page holds. Not the reader's to change — see the request.
     */
    private const DAYS_PER_PAGE = 25;

    /**
     * The reader's own listening, newest day first, with each day's plays newest first.
     *
     * Every play on the page's days travels WITH the page rather than being fetched when a
     * section is opened. One request rather than one per day: the accordion's panels are
     * `v-if`, so nothing is built until it is opened, and the payload is bounded by the number
     * of listens a person can physically have — a day of solid listening is a few hundred
     * three-field rows. A per-day endpoint would trade that for a spinner on every click.
     */
    public function __invoke(ShowHistoryRequest $request): Response
    {
        $userId = $request->user()->id;
        $calendar = InstanceCalendar::configured();

        // The days themselves — the thing being paged. The day is all that is kept: the count
        // each section's header shows is taken from the rows that section actually opens onto,
        // so a count here would be a second answer to the same question and could disagree
        // with the first (see `plays()`, which drops a play whose track has gone).
        $days = $this->listeningDays($userId, $calendar);
        // Validated as an integer of at least 1, or absent / `?page=` (null): the first page.
        $page = (int) ($request->validated('page') ?? 1);

        return Inertia::render('History/HistoryPage', [
            'days' => $this->days($this->pageOf($days, $page), $userId, $calendar),
            'page' => $page,
            'perPage' => self::DAYS_PER_PAGE,
            // DAYS, not plays: it is what the pager counts, and what "1–25 / 63" has to mean
            // for the numbers either side of it to agree.
            'totalDays' => count($days),
            // The zone the days were cut in, as an IANA name — raw, like every value this app
            // sends: the row formats its clock in it, so a listen at 00:30 under the heading
            // for the 15th does not read 23:30 in a browser somewhere else.
            'timezone' => $calendar->timezone->getName(),
        ]);
    }

    /**
     * Every local day this reader listened on, newest first, as `YYYY-MM-DD`.
     *
     * The raw column through `toBase()`, not models: Eloquent's `pluck` would build a Carbon per
     * listen through the cast, for a value that is converted once and thrown away. The walk is in
     * `played_at` order, and a local day is monotonic in the instant, so a repeated day is always
     * the previous one — no set needed to keep the list distinct.
     *
     * @param  string  $userId  whose listening — the only scope this read has
     * @return list<string>
     */
    private function listeningDays(string $userId, InstanceCalendar $calendar): array
    {
        $days = [];
        $previous = null;

        $instants = Play::query()
            ->where('user_id', $userId)
            ->orderByDesc('played_at')
            ->toBase()
            ->pluck('played_at');

        foreach ($instants as $instant) {
            $day = $calendar->dayOf((string) $instant);
            if ($day !== $previous) {
                $days[] = $day;
                $previous = $day;
            }
        }

        return $days;
    }

    /**
     * The days one page shows — empty past the last page, so a stale `?page=7` is an empty page
     * rather than an error.
     *
     * The bounds are checked BEFORE the offset is multiplied out: the request lets through any
     * integer PHP can hold, and `(page - 1) * 25` near PHP_INT_MAX is a float that `array_slice`
     * would refuse with a TypeError.
     *
     * @param  list<string>  $days  every listening day, newest first
     * @param  int  $page  1-based, already validated as at least 1
     * @return list<string>
     */
    private function pageOf(array $days, int $page): array
    {
        $pages = intdiv(count($days) + self::DAYS_PER_PAGE - 1, self::DAYS_PER_PAGE);

        return $page > $pages ? [] : array_slice($days, ($page - 1) * self::DAYS_PER_PAGE, self::DAYS_PER_PAGE);
    }

    /**
     * The page's days, each carrying its own listens.
     *
     * The plays are fetched once for the whole page and handed out by day here rather than a
     * query per section — twenty-five queries to draw one page is the N+1 this shape exists to
     * avoid, and the range they come back in is exactly the page's own span.
     *
     * @param  list<string>  $days  the page's local days, newest first
     * @param  string  $userId  whose history this is — the plays query is scoped again, since a
     *                          range on its own would answer for everybody
     * @return list<array<string, mixed>> days in the shape `HistoryDay` expects
     */
    private function days(array $days, string $userId, InstanceCalendar $calendar): array
    {
        if ($days === []) {
            return [];
        }

        // Newest first, so the last entry is the oldest day on this page. The window is the
        // whole of both: from the local midnight starting the oldest to the one ending the newest.
        [$from, $until] = $calendar->days($days[array_key_last($days)], $days[0]);

        $plays = Play::query()
            ->where('user_id', $userId)
            ->where('played_at', '>=', $from)
            ->where('played_at', '<', $until)
            // The FKs are selected alongside the names because the relations are resolved
            // through them — a column list that leaves one out silently loads null.
            ->with([
                'track:id,name,type,artist_id,author_id,collection_id',
                'track.artist:id,name',
                'track.author:id,name',
                'track.collection:id,name',
            ])
            ->orderByDesc('played_at')
            ->get()
            ->groupBy(fn (Play $play): string => $calendar->dayOf($play->played_at));

        return array_map(function (string $day) use ($plays): array {
            $rows = $this->plays($plays->get($day) ?? new Collection);

            return [
                'date' => $day,
                // COUNTED OFF THE ROWS THEMSELVES rather than asked of the database: a header
                // saying "12 Titel" over a section that opens onto eleven is worse than either
                // number alone, and the two can differ — `plays()` drops a listen whose track
                // has gone, in the window between a scan removing a file and the FK cascade.
                'count' => count($rows),
                'plays' => $rows,
            ];
        }, $days);
    }

    /**
     * One day's listens as rows the page can draw.
     *
     * A ROW IS FOR READING, NOT FOR PLAYING, which is why this is shaped here rather than
     * through `QueuePayload::entry()`. Nothing on this page starts audio — a row is a link to
     * the thing that was listened to — so it carries no stream URL, no cover and no duration,
     * and it carries one thing a queue entry has no use for: an audiobook chapter's AUTHOR.
     * That is the field the two shapes genuinely disagree about (docs/audiobooks.md — an
     * audiobook's author hangs off the chapter, beside the narrator, where a song's credit is
     * its artist), and it is exactly what a history row wants to show.
     *
     * A play whose track has gone is dropped rather than drawn blank. `plays.track_id` cascades
     * on delete, so this is only reachable for the moment between a scan removing a file and the
     * cascade landing — but a row naming nothing, linking nowhere, is worse than one fewer row.
     *
     * @param  Collection<int, Play>  $plays  one day's plays, already newest first
     * @return list<array<string, mixed>> rows in the shape `HistoryPlay` expects
     */
    private function plays(Collection $plays): array
    {
        return $plays
            ->map(function (Play $play): ?array {
                $track = $play->track;

                if ($track === null) {
                    return null;
                }

                // Compared as the ENUM rather than parsed out of a string, unlike
                // QueuePayload's identical-looking line: that one shapes a raw query row where
                // `type` is still the column's text, and this is an Eloquent model where the
                // cast has already turned it into a TrackType.
                $audiobook = $track->type === TrackType::Audiobook;

                return [
                    'id' => $play->id,
                    // Raw, like every instant this app sends — the page prints the clock in the
                    // reader's own locale, in the instance's timezone (the `timezone` prop).
                    'playedAt' => $play->played_at->toIso8601String(),
                    'kind' => $audiobook ? TrackType::Audiobook->value : TrackType::Music->value,
                    'name' => $track->name,
                    // The credit this KIND of thing is known by, under one key: a song is its
                    // artist's, a chapter is its author's. One field rather than two, because the
                    // row shows one pip and `kind` already says which of the two it is holding.
                    'creator' => $audiobook ? $track->author?->name : $track->artist?->name,
                    'container' => $track->collection?->name,
                    // A chapter has no page of its own, so it points at its BOOK — the same
                    // destination, and the same fallback, a queue row uses.
                    'href' => $audiobook
                        ? ($track->collection_id === null
                            ? route('audiobooks', absolute: false)
                            : route('audiobooks.show', $track->collection_id, absolute: false))
                        : route('music.songs.show', $track->id, absolute: false),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }
}
