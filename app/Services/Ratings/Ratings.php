<?php

declare(strict_types=1);

namespace App\Services\Ratings;

use App\Enums\RatingSubject;
use App\Models\Collection;
use App\Models\Rating;
use App\Models\Track;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every read and write of star ratings — one class, so a page, Now Playing and the endpoint that
 * changes a rating cannot disagree about what "the average" is.
 *
 * WHAT A PAGE GETS is always the same three facts, raw: the reader's own stars (null when they
 * have given none), the AVERAGE over every listener who rated it — the reader included — and how
 * many that is. The average is not rounded here; the client formats it in the reader's locale,
 * as it does every number this app sends.
 *
 * THE AVERAGE IS EVERYBODY'S, OWN STARS INCLUDED, and the count travels beside it on purpose: on a
 * family instance an average of one is simply somebody's rating, and the count is what lets a
 * reader tell "4.0 from one person" from "4.0 from nine".
 *
 * @phpstan-type RatingSummary array{mine: int|null, average: float|null, count: int}
 */
final class Ratings
{
    /**
     * The three facts for a song.
     *
     * @return RatingSummary
     */
    public static function forTrack(Track $track, ?User $user): array
    {
        return self::summary(RatingSubject::Song, $track->id, $user);
    }

    /**
     * The three facts for an album or an audiobook — one column holds both.
     *
     * @return RatingSummary
     */
    public static function forCollection(Collection $collection, ?User $user): array
    {
        return self::summary(RatingSubject::Album, $collection->id, $user);
    }

    /**
     * The three facts for several songs at once, keyed by track id — Now Playing's three cards.
     *
     * Two queries for the lot rather than two per track: one grouped average, one lookup of the
     * reader's own. An id nobody rated still gets an entry, with a null average and a zero count,
     * so the caller never has to tell "unrated" from "not asked".
     *
     * @param  list<string>  $trackIds
     * @return array<string, RatingSummary>
     */
    public static function forTracks(array $trackIds, ?User $user): array
    {
        if ($trackIds === []) {
            return [];
        }

        $totals = Rating::query()
            ->whereIn('track_id', $trackIds)
            ->groupBy('track_id')
            ->selectRaw('track_id, AVG(stars) AS average, COUNT(*) AS total')
            ->get()
            ->keyBy('track_id');

        $mine = $user === null ? collect() : Rating::query()
            ->where('user_id', $user->id)
            ->whereIn('track_id', $trackIds)
            ->pluck('stars', 'track_id');

        return collect($trackIds)
            ->mapWithKeys(fn (string $id): array => [$id => [
                'mine' => isset($mine[$id]) ? (int) $mine[$id] : null,
                'average' => isset($totals[$id]) ? (float) $totals[$id]->average : null,
                'count' => isset($totals[$id]) ? (int) $totals[$id]->total : 0,
            ]])
            ->all();
    }

    /**
     * Put the reader's own stars on every row of a LISTING — a songs or albums table, a grid of
     * album or book tiles — as two selected columns:
     *
     *   - `own_stars`, the stars (1–5) or NULL when the reader gave none — what the row carries;
     *   - `own_stars_sort`, the same with "none" folded to 0 — what a sortable column orders by.
     *
     * THE READER'S OWN, NOT THE AVERAGE, because a row's stars are a CONTROL: the table draws
     * them as the reader's own StarRating, and only one's own stars can be changed. The detail
     * page is where everybody's average lives, with its count beside it.
     *
     * A JOIN, NOT A SUBQUERY PER ROW. The ratings table's (user_id, track_id) and (user_id,
     * collection_id) unique indexes give at most one row per subject, so the join cannot
     * multiply a listing's rows, and a sortable column has to be computed for every row before
     * the sort can run — the trade PlayCounts measures for the plays column beside it.
     *
     * JOINED AS A NARROWED SUBQUERY, naming only `subject_id` and `stars`, rather than the bare
     * table. A listing's filters spell some columns unqualified (SongFilter says as much), and the
     * bare table would bring an `id`, a `user_id` and a `created_at` along to collide with them.
     *
     * NEVER-NULL SORT, for the reason the artist page's `year_sort` gives: Postgres and SQLite put
     * NULLs at opposite ends, so ordering the raw column would sort unrated rows first on one
     * engine and last on the other. Folded to 0, they sit below one star on both.
     *
     * A guest — nobody to have given stars — joins nothing, through an impossible predicate, so
     * every caller gets one query shape whether or not somebody is signed in.
     *
     * @param  string  $outerKey  the outer query's qualified key the stars belong to
     *                            (`tracks.id` for a song, `collections.id` for an album or book)
     */
    public static function withOwnStars(Builder $query, RatingSubject $subject, string $outerKey, ?User $user): Builder
    {
        $column = $subject->foreignKey();

        $own = DB::table('ratings')
            ->selectRaw("{$column} as subject_id")
            ->addSelect('stars')
            ->whereNotNull($column);

        $user === null ? $own->whereRaw('1 = 0') : $own->where('user_id', $user->id);

        // An outer query with no select of its own would otherwise come back as ONLY these two
        // columns: a plain addSelect on an empty select list replaces the implicit `*`.
        if ($query->getQuery()->columns === null) {
            $query->select($query->getModel()->getTable().'.*');
        }

        return $query
            ->leftJoinSub($own, 'own_rating', 'own_rating.subject_id', '=', $outerKey)
            ->addSelect('own_rating.stars as own_stars')
            ->selectRaw('coalesce(own_rating.stars, 0) as own_stars_sort');
    }

    /**
     * The `own_stars` column {@see withOwnStars} selected, as the row sends it: an integer, or
     * null for "not rated by you". Cast here because the driver hands an aggregate-free joined
     * column back as whatever it likes (a string on some PDO configurations).
     */
    public static function ownStarsOf(object $row): ?int
    {
        return $row->own_stars === null ? null : (int) $row->own_stars;
    }

    /**
     * Give `$stars` to a subject on the reader's behalf, replacing whatever they gave before.
     *
     * AN UPSERT against the (user, subject) unique index rather than a read-then-write, so two
     * presses racing each other — a reader tapping fast on a slow connection — end as one row
     * holding whichever landed last, never as a unique-violation 500.
     *
     * @return RatingSummary
     */
    public static function rate(User $user, RatingSubject $subject, string $id, int $stars): array
    {
        $column = $subject->foreignKey();
        $now = now();

        Rating::query()->upsert(
            [[
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'track_id' => $column === 'track_id' ? $id : null,
                'collection_id' => $column === 'collection_id' ? $id : null,
                'stars' => $stars,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['user_id', $column],
            ['stars', 'updated_at'],
        );

        return self::summary($subject, $id, $user);
    }

    /**
     * Take the reader's stars back. Clearing a rating nobody gave is not an error — the end state,
     * "no stars from me", is what was asked for.
     *
     * @return RatingSummary
     */
    public static function clear(User $user, RatingSubject $subject, string $id): array
    {
        Rating::query()
            ->where('user_id', $user->id)
            ->where($subject->foreignKey(), $id)
            ->delete();

        return self::summary($subject, $id, $user);
    }

    /**
     * The reader's own stars and everybody's average for one subject: two indexed reads.
     *
     * @return RatingSummary
     */
    private static function summary(RatingSubject $subject, string $id, ?User $user): array
    {
        $column = $subject->foreignKey();

        $totals = Rating::query()
            ->where($column, $id)
            ->selectRaw('AVG(stars) AS average, COUNT(*) AS total')
            ->first();

        $mine = $user === null ? null : Rating::query()
            ->where('user_id', $user->id)
            ->where($column, $id)
            ->value('stars');

        $count = (int) ($totals->total ?? 0);

        return [
            'mine' => $mine === null ? null : (int) $mine,
            'average' => $count === 0 ? null : (float) $totals->average,
            'count' => $count,
        ];
    }
}
