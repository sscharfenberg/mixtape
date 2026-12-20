<?php

declare(strict_types=1);

namespace App\Services\History;

use App\Enums\CollectionType;
use App\Enums\TrackType;
use App\Models\User;
use App\Services\Music\ArtistCredits;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * WHAT ONE READER HEARD MOST INSIDE A WINDOW OF TIME — the rankings the year in listening draws
 * (ListeningYear) and a scrobbler's charts read (docs/scrobbling.md → Charts), from `plays`.
 *
 * ONE DEFINITION FOR BOTH, because they answer the same question for overlapping windows: Pano's
 * "this year" chart and `/history/year` are the same twelve months, and two spellings of "top
 * artists" would drift into two different lists for them. Each method hands back a grouped,
 * ordered query rather than finished rows, so a caller takes five or pages through a thousand and
 * maps the rows into its own shape — the ranking itself is never re-derived.
 *
 * THE SAME GRAIN AS EVERY OTHER PLAY COUNT: a listen is a row in `plays`, counted against the
 * track that was played (App\Services\Player\PlayCounts says why). An ARTIST is credited the way
 * the whole app credits one, as the union of performer and album artist
 * (App\Services\Music\ArtistCredits), so a compilation's owner ranks with the listens of the
 * records it owns, exactly as its page counts them. A CHAPTER is listening but never a song: the
 * song and artist rankings are music only, and audiobooks rank on their own, by time.
 *
 * THE WINDOW IS A HALF-OPEN RANGE OF STORED TIMES, `[from, until)`, as App\Support\InstanceCalendar
 * builds them from two local midnights — so the window is the instance's calendar, and a listen
 * on a boundary belongs to exactly one window. It narrows `plays (user_id, played_at)`, the index
 * the migration calls "a user's history feed".
 *
 * EVERY RANKING IS A TOTAL ORDER — listens (or seconds), then the name, then the id — so a tie
 * reads the same on every load and a page taken with an offset never repeats or skips an entry
 * (search.md argues the same for its `LIMIT 5`).
 *
 * @phpstan-type Window array{string, string} `[from, until)` as stored-time strings
 */
final class ListeningRankings
{
    /**
     * The reader's listens inside the window, joined to the tracks they were of — the base every
     * ranking narrows and groups, and what the year page reads its calendar figures from.
     *
     * @param  Window  $window
     */
    public static function plays(User $user, array $window): Builder
    {
        [$from, $until] = $window;

        return DB::table('plays')
            ->join('tracks', 'tracks.id', '=', 'plays.track_id')
            ->where('plays.user_id', $user->id)
            ->where('plays.played_at', '>=', $from)
            ->where('plays.played_at', '<', $until);
    }

    /**
     * The songs heard, most first: `id`, `name`, `plays`. Music only — a chapter is not a song.
     *
     * @param  Window  $window
     */
    public static function songs(User $user, array $window): Builder
    {
        return self::plays($user, $window)
            ->where('tracks.type', TrackType::Music->value)
            ->groupBy('tracks.id', 'tracks.name')
            ->select(['tracks.id', 'tracks.name'])
            ->selectRaw('count(*) as plays')
            ->orderByDesc('plays')
            ->orderBy('tracks.name')
            ->orderBy('tracks.id');
    }

    /**
     * The artists heard, most first: `id`, `name`, `plays` — per credited artist, through the
     * credit union joined to the window's listens (the shape PlayCounts::ownPerArtist groups the
     * all-time figure by). Music only.
     *
     * @param  Window  $window
     */
    public static function artists(User $user, array $window): Builder
    {
        return self::plays($user, $window)
            ->joinSub(ArtistCredits::relation(), 'credits', 'credits.track_id', '=', 'plays.track_id')
            ->join('artists', 'artists.id', '=', 'credits.artist_id')
            ->where('tracks.type', TrackType::Music->value)
            ->groupBy('artists.id', 'artists.name')
            ->select(['artists.id', 'artists.name'])
            ->selectRaw('count(*) as plays')
            ->orderByDesc('plays')
            ->orderBy('artists.name')
            ->orderBy('artists.id');
    }

    /**
     * The albums heard, most first: `id`, `name`, `artist` (who the record is by, or null), `plays`.
     * Counted per listen of any of its tracks — an album played through once is ten listens,
     * which is what "heard most" means.
     *
     * @param  Window  $window
     */
    public static function albums(User $user, array $window): Builder
    {
        return self::plays($user, $window)
            ->join('collections', 'collections.id', '=', 'tracks.collection_id')
            ->leftJoin('artists', 'artists.id', '=', 'collections.album_artist_id')
            ->where('collections.type', CollectionType::Album->value)
            ->groupBy('collections.id', 'collections.name', 'artists.name')
            ->select(['collections.id', 'collections.name', 'artists.name as artist'])
            ->selectRaw('count(*) as plays')
            ->orderByDesc('plays')
            ->orderBy('collections.name')
            ->orderBy('collections.id');
    }

    /**
     * The genres heard, most first: `id`, `name`, `plays`, off each track's own genre tag. Music
     * only.
     *
     * @param  Window  $window
     */
    public static function genres(User $user, array $window): Builder
    {
        return self::plays($user, $window)
            ->join('genres', 'genres.id', '=', 'tracks.genre_id')
            ->where('tracks.type', TrackType::Music->value)
            ->groupBy('genres.id', 'genres.name')
            ->select(['genres.id', 'genres.name'])
            ->selectRaw('count(*) as plays')
            ->orderByDesc('plays')
            ->orderBy('genres.name')
            ->orderBy('genres.id');
    }

    /**
     * The audiobooks listened to, longest first: `id`, `name`, `plays`, `seconds` — ranked by
     * TIME rather than listens, because a chapter is a slice of arbitrary length and "40
     * chapters" says less about a book than "11 hours".
     *
     * @param  Window  $window
     */
    public static function audiobooks(User $user, array $window): Builder
    {
        return self::plays($user, $window)
            ->join('collections', 'collections.id', '=', 'tracks.collection_id')
            ->where('collections.type', CollectionType::Audiobook->value)
            ->groupBy('collections.id', 'collections.name')
            ->select(['collections.id', 'collections.name'])
            ->selectRaw('count(*) as plays')
            ->selectRaw('coalesce(sum(tracks.duration), 0) as seconds')
            ->orderByDesc('seconds')
            ->orderBy('collections.name')
            ->orderBy('collections.id');
    }

    /**
     * How many entries a ranking holds — the year's "artists heard" figure and a chart's total.
     *
     * Counted over the grouped query as a subquery, with its ordering dropped: an order changes
     * nothing about how many groups there are, and a copy is counted so the caller's query keeps
     * its order for the page it reads next.
     */
    public static function size(Builder $ranking): int
    {
        return DB::query()->fromSub((clone $ranking)->reorder(), 'ranked')->count();
    }
}
