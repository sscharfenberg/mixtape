<?php

declare(strict_types=1);

namespace App\Services\Ratings;

use App\Enums\RatingSubject;
use App\Models\Collection;
use App\Models\Rating;
use App\Models\Track;
use App\Models\User;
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
