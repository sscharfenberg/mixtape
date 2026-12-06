<?php

declare(strict_types=1);

namespace App\Services\History;

use App\Enums\CollectionType;
use App\Enums\TrackType;
use App\Models\Play;
use App\Models\Track;
use App\Models\User;
use App\Services\Music\ArtistCredits;
use App\Support\InstanceCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ONE READER'S YEAR IN LISTENING — every figure the `/history/year` page draws, from `plays`.
 *
 * THE SAME GRAIN AS EVERY OTHER PLAY COUNT: a listen is a row in `plays`, counted against the
 * track that was played (App\Services\Player\PlayCounts says why not the content hash). So an
 * artist's figure here is the year's share of the "von dir" tile on their own page, never a
 * second definition of it — and an ARTIST is credited the way the whole app credits one, as the
 * union of performer and album artist (App\Services\Music\ArtistCredits). A compilation owner
 * therefore ranks with the listens of the records it owns, exactly as its page counts them.
 *
 * LISTENING TIME IS THE TRACKS' LENGTHS, SUMMED PER LISTEN. A play is recorded once half a
 * track has been heard (or four minutes of a long one), so this is what the reader set out to
 * hear rather than a stopwatch — the honest reading of a log that stores events, not seconds,
 * and the same total the music stats card calls "listened". A track with no duration adds
 * nothing rather than guessing.
 *
 * THE YEAR IS THE INSTANCE'S CALENDAR YEAR — `mixtape.timezone` (MIXTAPE_TIMEZONE), while
 * `played_at` stays stored in UTC. In Berlin, New Year's first hour is 23:00–24:00 UTC on the
 * 31st and belongs to the new year; so do its days, months and "this year".
 * App\Support\InstanceCalendar owns the conversion, the same one the history page cuts its days
 * with, so a listen sits on the same day on both pages.
 *
 * ONE RANGE, `[local midnight 1 Jan, local midnight 1 Jan next year)` converted to stored time,
 * on `plays (user_id, played_at)` — the index the migration calls "a user's history feed" —
 * under every query here. The rankings and totals group in SQL inside it, since which listens
 * the range admits is the only calendar question they ask.
 *
 * THE CALENDAR FIGURES (the months, the busiest day, the longest run of days) come from ONE read
 * of the year's listens, bucketed into local days in PHP rather than a query each — so the three
 * cannot disagree about which day a listen fell on. In PHP because a local day is not one
 * portable SQL expression (`date(played_at)` is the UTC day, and the engines shift a timestamp
 * in different spellings), and one row per listen is cheap: measured on the live instance, the
 * heaviest reader has 549 listens in all.
 *
 * RANKINGS ARE TOTAL ORDERS — listens, then the name, then the id — so the top five of a tie are
 * the same five on every load (search.md argues the same for its `LIMIT 5`).
 *
 * @phpstan-type Ranked array{id: string, name: string, href: string, plays: int}
 */
final class ListeningYear
{
    /** How many entries each ranking shows — five, the length of every top list in the app. */
    public const int TOP = 5;

    /**
     * The calendar years in which this reader listened to anything, newest first — the page's
     * year switcher.
     *
     * The first and the last listen bound the span (two index probes), and each year inside it
     * is asked whether it holds a listen at all, so a gap year is not offered as a page that
     * could only say "nothing". A handful of probes for an app that has existed a few years.
     * Both ends are read as the instance's calendar years, so a first listen at 23:30 UTC on
     * New Year's Eve opens the span in the year Berlin was already in.
     *
     * @return list<int>
     */
    public static function years(User $user): array
    {
        $calendar = InstanceCalendar::configured();
        $plays = fn () => Play::query()->where('user_id', $user->id);
        $first = $plays()->min('played_at');
        $last = $plays()->max('played_at');

        if ($first === null || $last === null) {
            return [];
        }

        $years = [];
        for ($year = $calendar->yearOf((string) $last); $year >= $calendar->yearOf((string) $first); $year--) {
            [$from, $until] = $calendar->year($year);
            if ($plays()->where('played_at', '>=', $from)->where('played_at', '<', $until)->exists()) {
                $years[] = $year;
            }
        }

        return $years;
    }

    /**
     * Everything the page draws for one year, raw: counts, seconds and ISO dates, formatted by
     * the client in the reader's locale like every number this app sends.
     *
     * @return array<string, mixed>
     */
    public static function of(User $user, int $year): array
    {
        $days = self::days($user, $year);
        $byType = self::byType($user, $year);

        return [
            'totals' => [
                'plays' => array_sum(array_column($days, 'plays')),
                'seconds' => array_sum(array_column($days, 'seconds')),
                'musicSeconds' => $byType[TrackType::Music->value] ?? 0,
                'audiobookSeconds' => $byType[TrackType::Audiobook->value] ?? 0,
                'songs' => self::distinctSongs($user, $year),
                'artists' => self::distinctArtists($user, $year),
                'days' => count($days),
            ],
            'months' => self::months($days),
            'busiestDay' => self::busiestDay($days),
            'streak' => self::longestStreak($days),
            'topSongs' => self::topSongs($user, $year),
            'topArtists' => self::topArtists($user, $year),
            'topAlbums' => self::topAlbums($user, $year),
            'topGenres' => self::topGenres($user, $year),
            'topAudiobooks' => self::topAudiobooks($user, $year),
        ];
    }

    /**
     * The reader's listens in the year, joined to the tracks they were of — the base every
     * figure here narrows and groups.
     *
     * The year is a half-open range of stored timestamps (InstanceCalendar::year), so a listen
     * at 23:59:59.5 local on New Year's Eve belongs to the year it happened in and nothing falls
     * between two years.
     */
    private static function plays(User $user, int $year): Builder
    {
        [$from, $until] = InstanceCalendar::configured()->year($year);

        return DB::table('plays')
            ->join('tracks', 'tracks.id', '=', 'plays.track_id')
            ->where('plays.user_id', $user->id)
            ->where('plays.played_at', '>=', $from)
            ->where('plays.played_at', '<', $until);
    }

    /**
     * Each local day of the year that had listening in it, oldest first, with its listens and
     * seconds — the one read every calendar figure on the page is derived from.
     *
     * One row per listen (its instant and its track's length), bucketed here rather than grouped
     * in SQL, because the day is the instance's local one and no single SQL spelling of that runs
     * on both engines (the class docblock has the measurement that makes the read cheap). Read in
     * `played_at` order, so the days arrive oldest first. A track with no duration adds a listen
     * and no seconds, as `coalesce` does in the grouped figures.
     *
     * @return list<array{date: string, plays: int, seconds: float}>
     */
    private static function days(User $user, int $year): array
    {
        $calendar = InstanceCalendar::configured();
        $days = [];

        $listens = self::plays($user, $year)
            ->orderBy('plays.played_at')
            ->get(['plays.played_at', 'tracks.duration']);

        foreach ($listens as $listen) {
            $date = $calendar->dayOf((string) $listen->played_at);
            $days[$date] ??= ['date' => $date, 'plays' => 0, 'seconds' => 0.0];
            $days[$date]['plays']++;
            $days[$date]['seconds'] += (float) ($listen->duration ?? 0);
        }

        return array_values($days);
    }

    /**
     * Listening seconds split by kind of track, keyed by `TrackType` value — music and
     * audiobooks are both listening, but a reader thinks of the two hours apart.
     *
     * @return array<string, float>
     */
    private static function byType(User $user, int $year): array
    {
        return self::plays($user, $year)
            ->groupBy('tracks.type')
            ->selectRaw('tracks.type as type, coalesce(sum(tracks.duration), 0) as seconds')
            // `get()` before plucking: the builder's own `pluck` replaces the select list, and an
            // aggregate's alias is not a column it could select instead.
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->type => (float) $row->seconds])
            ->all();
    }

    /**
     * The twelve months, January first, each with its listens and seconds — a month with none
     * is a zero rather than a gap, because the chart draws twelve slots whatever happened.
     *
     * @param  list<array{date: string, plays: int, seconds: float}>  $days
     * @return list<array{month: int, plays: int, seconds: float}>
     */
    private static function months(array $days): array
    {
        $months = [];
        for ($month = 1; $month <= 12; $month++) {
            $months[$month] = ['month' => $month, 'plays' => 0, 'seconds' => 0.0];
        }

        foreach ($days as $day) {
            $month = (int) substr($day['date'], 5, 2);
            $months[$month]['plays'] += $day['plays'];
            $months[$month]['seconds'] += $day['seconds'];
        }

        return array_values($months);
    }

    /**
     * The day with the most listening TIME — the longest evening, which is what "busiest" means
     * to a listener, rather than the most tracks, which a run of short songs wins. A tie goes to
     * the earlier day, so the answer holds still. Null for a year with no listening.
     *
     * @param  list<array{date: string, plays: int, seconds: float}>  $days
     * @return array{date: string, plays: int, seconds: float}|null
     */
    private static function busiestDay(array $days): ?array
    {
        $busiest = null;
        foreach ($days as $day) {
            if ($busiest === null || $day['seconds'] > $busiest['seconds']) {
                $busiest = $day;
            }
        }

        return $busiest;
    }

    /**
     * The longest run of consecutive days with any listening in them, with where it began and
     * ended. A tie goes to the earlier run. Null for a year with no listening.
     *
     * Walked over the local days `days()` already bucketed: "consecutive" is calendar arithmetic
     * on at most 366 dates, which neither engine spells the same way. The dates are local DAYS,
     * not instants, so parsing them in the default zone and stepping a day is exact.
     *
     * @param  list<array{date: string, plays: int, seconds: float}>  $days
     * @return array{days: int, from: string, to: string}|null
     */
    private static function longestStreak(array $days): ?array
    {
        $best = null;
        $runStart = null;
        $previous = null;
        $length = 0;

        foreach ($days as $day) {
            $date = CarbonImmutable::parse($day['date']);
            $continues = $previous !== null && $previous->addDay()->isSameDay($date);
            $runStart = $continues ? $runStart : $date;
            $length = $continues ? $length + 1 : 1;

            if ($best === null || $length > $best['days']) {
                $best = ['days' => $length, 'from' => $runStart->toDateString(), 'to' => $date->toDateString()];
            }
            $previous = $date;
        }

        return $best;
    }

    /** How many different songs the reader heard in the year — music only, a chapter is not a song. */
    private static function distinctSongs(User $user, int $year): int
    {
        return (int) self::plays($user, $year)
            ->where('tracks.type', TrackType::Music->value)
            ->distinct()
            ->count('plays.track_id');
    }

    /** How many different artists the reader heard, credited the app's way (ArtistCredits). */
    private static function distinctArtists(User $user, int $year): int
    {
        return DB::query()->fromSub(self::perArtist($user, $year), 'per_artist')->count();
    }

    /**
     * The year's listens per credited artist: the credit union joined to the year's plays,
     * music only — the shape PlayCounts::ownPerArtist groups the all-time figure by.
     */
    private static function perArtist(User $user, int $year): Builder
    {
        return self::plays($user, $year)
            ->joinSub(ArtistCredits::relation(), 'credits', 'credits.track_id', '=', 'plays.track_id')
            ->join('artists', 'artists.id', '=', 'credits.artist_id')
            ->where('tracks.type', TrackType::Music->value)
            ->groupBy('artists.id', 'artists.name')
            ->select(['artists.id', 'artists.name'])
            ->selectRaw('count(*) as plays');
    }

    /**
     * The five songs heard most, each with its performer and where its page is.
     *
     * @return list<array{id: string, name: string, artist: string|null, href: string, plays: int}>
     */
    private static function topSongs(User $user, int $year): array
    {
        $rows = self::plays($user, $year)
            ->where('tracks.type', TrackType::Music->value)
            ->groupBy('tracks.id', 'tracks.name')
            ->select(['tracks.id', 'tracks.name'])
            ->selectRaw('count(*) as plays')
            ->orderByDesc('plays')
            ->orderBy('tracks.name')
            ->orderBy('tracks.id')
            ->limit(self::TOP)
            ->get();

        // The performers in one read for the five, rather than a join widening every group.
        $artists = Track::query()
            ->whereIn('tracks.id', $rows->pluck('id'))
            ->with('artist:id,name')
            ->get(['id', 'artist_id'])
            ->mapWithKeys(fn (Track $track): array => [$track->id => $track->artist?->name]);

        return $rows->map(fn (object $row): array => [
            'id' => (string) $row->id,
            'name' => (string) $row->name,
            'artist' => $artists[$row->id] ?? null,
            'href' => route('music.songs.show', $row->id, absolute: false),
            'plays' => (int) $row->plays,
        ])->all();
    }

    /**
     * The five artists heard most.
     *
     * @return list<Ranked>
     */
    private static function topArtists(User $user, int $year): array
    {
        return self::perArtist($user, $year)
            ->orderByDesc('plays')
            ->orderBy('artists.name')
            ->orderBy('artists.id')
            ->limit(self::TOP)
            ->get()
            ->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'href' => route('music.artists.show', $row->id, absolute: false),
                'plays' => (int) $row->plays,
            ])
            ->all();
    }

    /**
     * The five albums heard most, each with who it is by. Counted per listen of any of its
     * tracks — an album played through once is ten listens, which is what "heard most" means.
     *
     * @return list<array{id: string, name: string, artist: string|null, href: string, plays: int}>
     */
    private static function topAlbums(User $user, int $year): array
    {
        return self::plays($user, $year)
            ->join('collections', 'collections.id', '=', 'tracks.collection_id')
            ->leftJoin('artists', 'artists.id', '=', 'collections.album_artist_id')
            ->where('collections.type', CollectionType::Album->value)
            ->groupBy('collections.id', 'collections.name', 'artists.name')
            ->select(['collections.id', 'collections.name', 'artists.name as artist'])
            ->selectRaw('count(*) as plays')
            ->orderByDesc('plays')
            ->orderBy('collections.name')
            ->orderBy('collections.id')
            ->limit(self::TOP)
            ->get()
            ->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'artist' => $row->artist === null ? null : (string) $row->artist,
                'href' => route('music.albums.show', $row->id, absolute: false),
                'plays' => (int) $row->plays,
            ])
            ->all();
    }

    /**
     * The five genres heard most, off each track's own genre tag.
     *
     * @return list<Ranked>
     */
    private static function topGenres(User $user, int $year): array
    {
        return self::plays($user, $year)
            ->join('genres', 'genres.id', '=', 'tracks.genre_id')
            ->where('tracks.type', TrackType::Music->value)
            ->groupBy('genres.id', 'genres.name')
            ->select(['genres.id', 'genres.name'])
            ->selectRaw('count(*) as plays')
            ->orderByDesc('plays')
            ->orderBy('genres.name')
            ->orderBy('genres.id')
            ->limit(self::TOP)
            ->get()
            ->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'href' => route('music.genres.show', $row->id, absolute: false),
                'plays' => (int) $row->plays,
            ])
            ->all();
    }

    /**
     * The five audiobooks listened to longest — ranked by TIME rather than listens, because a
     * chapter is a slice of arbitrary length and "40 chapters" says less about a book than
     * "11 hours".
     *
     * @return list<array{id: string, name: string, href: string, plays: int, seconds: float}>
     */
    private static function topAudiobooks(User $user, int $year): array
    {
        return self::plays($user, $year)
            ->join('collections', 'collections.id', '=', 'tracks.collection_id')
            ->where('collections.type', CollectionType::Audiobook->value)
            ->groupBy('collections.id', 'collections.name')
            ->select(['collections.id', 'collections.name'])
            ->selectRaw('count(*) as plays')
            ->selectRaw('coalesce(sum(tracks.duration), 0) as seconds')
            ->orderByDesc('seconds')
            ->orderBy('collections.name')
            ->orderBy('collections.id')
            ->limit(self::TOP)
            ->get()
            ->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'href' => route('audiobooks.show', $row->id, absolute: false),
                'plays' => (int) $row->plays,
                'seconds' => (float) $row->seconds,
            ])
            ->all();
    }
}
