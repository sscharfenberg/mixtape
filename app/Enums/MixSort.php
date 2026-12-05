<?php

declare(strict_types=1);

namespace App\Enums;

use App\Models\User;
use App\Services\Player\PlayCounts;
use Illuminate\Database\Query\Builder;

/**
 * Which of a mix's matching songs it keeps, and in what order (docs/mixes.md → "Order and size").
 *
 * A mix keeps at most `size` songs, so the order is also the SELECTION: "the fifty newest" and
 * "fifty at random" are different songs, not the same songs shuffled. Shuffling what is kept is
 * the player's job and needs nothing here.
 *
 * The cases are the order the form offers them in, and RANDOM comes first because it is the
 * reading most mixes want — a rule set narrows the library, the draw picks from what is left.
 */
enum MixSort: string
{
    /**
     * A random draw that holds still: the same songs in the same order on every visit, until the
     * owner reshuffles. See {@see rank}.
     */
    case Random = 'random';

    /** The newest files first — the same column "added" reads (MixRule::AddedDays). */
    case Newest = 'newest';

    /** The owner's most played first. */
    case MostPlayed = 'most-played';

    /** Record by record, in the order an album plays — the order QueuePayload gives a whole artist. */
    case Album = 'album';

    /**
     * Order a query over `tracks` for this sort, or leave it alone for {@see Random}, whose order
     * is decided in PHP (see {@see rank}).
     *
     * Every order ends on `tracks.id`, so two songs that tie on everything else cannot swap
     * places between two loads — with a `LIMIT` behind it, a partial order would change WHICH
     * songs a mix holds, not just where they sit.
     *
     * Most played joins the owner's grouped play counts once rather than counting per row, the
     * trade PlayCounts::ownPerArtist measured. The album order spells QueuePayload's year, record,
     * disc, track order against a join of its own, because this query selects ids and the
     * payload's `year_sort` alias would not exist in it — record meaning the name AND the row, so
     * two records sharing a title and a year play one after the other rather than interleaved
     * (QueuePayload::inPlayingOrder has the case), and an unnumbered disc or track last on both
     * engines (it has that case too).
     */
    public function order(Builder $tracks, User $owner): Builder
    {
        return match ($this) {
            self::Random => $tracks,
            self::Newest => $tracks
                ->orderByDesc('tracks.modified_at')
                ->orderBy('tracks.id'),
            self::MostPlayed => $tracks
                ->leftJoinSub(PlayCounts::ownPerTrack($owner), 'own_plays', 'own_plays.subject_id', '=', 'tracks.id')
                ->orderByRaw('coalesce(own_plays.plays, 0) desc')
                ->orderBy('tracks.name')
                ->orderBy('tracks.id'),
            self::Album => $tracks
                ->leftJoin('collections', 'collections.id', '=', 'tracks.collection_id')
                ->orderByRaw('coalesce(collections.year, 0) desc')
                ->orderBy('collections.name')
                ->orderBy('tracks.collection_id')
                ->orderByRaw('tracks.disc is null')
                ->orderBy('tracks.disc')
                ->orderByRaw('tracks.track is null')
                ->orderBy('tracks.track')
                ->orderBy('tracks.name')
                ->orderBy('tracks.id'),
        };
    }

    /**
     * Where a song falls in a random mix's draw.
     *
     * A HASH OF THE SEED AND THE SONG, not a shuffle of the list, and the difference is what a
     * listener notices. A shuffled list is a different permutation the moment one song joins the
     * library or one rating changes — the whole mix would turn over for one new file. A per-song
     * hash gives every song a place of its own: a new song slots in at its place, pushes the last
     * one out, and leaves the other forty-nine where they were. A reshuffle changes the seed, and
     * with it every place at once.
     *
     * In PHP rather than SQL because neither engine has a seeded random of its own and the two
     * do not share a hash function. The candidate ids are one column of at most the library.
     */
    public static function rank(int $seed, string $trackId): string
    {
        return hash('xxh3', $seed.':'.$trackId);
    }
}
