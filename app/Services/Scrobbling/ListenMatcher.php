<?php

declare(strict_types=1);

namespace App\Services\Scrobbling;

use App\Models\Track;
use App\Services\Search\FoldedSearch;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which file in the library a scrobbled listen was (docs/scrobbling.md → Matching).
 *
 * A scrobbler knows only what the player told it: artist, title, album, and usually a length. The
 * player read those from the same tags the scanner did — the files on the phone are a copy of
 * this library (`mt sync`) — so the match is an EQUALITY on the folded names the search already
 * keeps (`name_fold`), never a fuzzy search. A guess that lands on the wrong song writes a play
 * nobody made, which is worse than a listen that counts nowhere.
 *
 * THE TITLE IS REQUIRED, and then one of two things has to agree:
 *
 *   - the ARTIST — the track's performer, the record's album artist, or for an audiobook chapter
 *     its author or narrator, since a player reports whichever of those the file's artist tag
 *     holds; or
 *   - the ALBUM AND THE LENGTH together (within {@see DURATION_TOLERANCE}), for a file whose
 *     artist the player spelled differently from the scanner — several values joined with a
 *     separator getID3 reads another way. Either half alone is too weak: a title on its album
 *     is a different recording on a compilation, and a title of the right length is a cover.
 *
 * WHEN SEVERAL FILES QUALIFY — the same song on the album and on a best-of — the album decides,
 * then the closer length, then the id, so the answer is total and a resubmitted listen lands on
 * the same row it did the first time (which is what lets the endpoint recognise it as a retry).
 */
final class ListenMatcher
{
    /** How far a reported length may sit from the scanned one, in seconds, and still be the same file. */
    private const float DURATION_TOLERANCE = 3.0;

    /**
     * How many files are weighed at most — files that carry the title AND agree on the artist or
     * the album, so this is a backstop against a pathological tag set, never what decides a match.
     */
    private const int CANDIDATES = 50;

    /**
     * The id of the track this listen was, or null when nothing in the library is it.
     *
     * @param  int|null  $durationMs  what the scrobbler reported, if anything
     */
    public function match(string $artist, string $title, ?string $album, ?int $durationMs): ?string
    {
        $titleFold = self::fold($title);
        $artistFold = self::fold($artist);

        if ($titleFold === null || $titleFold === '' || $artistFold === null) {
            return null;
        }

        $albumFold = $album === null ? null : self::fold($album);
        $seconds = $durationMs === null ? null : $durationMs / 1000;

        $best = null;
        $bestRank = null;

        foreach ($this->candidates($titleFold, $artistFold, $albumFold) as $candidate) {
            $artistAgrees = in_array($artistFold, [
                $candidate->artist_fold,
                $candidate->album_artist_fold,
                $candidate->author_fold,
                $candidate->narrator_fold,
            ], true);
            $albumAgrees = $albumFold !== null && $albumFold !== '' && $candidate->album_fold === $albumFold;
            $gap = $seconds === null || $candidate->duration === null ? null : abs((float) $candidate->duration - $seconds);
            $lengthAgrees = $gap !== null && $gap <= self::DURATION_TOLERANCE;

            if (! $artistAgrees && ! ($albumAgrees && $lengthAgrees)) {
                continue;
            }

            // A missing gap ranks behind any measured one, so a file whose length the scanner never
            // read does not beat one that is known to fit. Candidates arrive in id order, so a
            // strict "better" keeps the lowest id on a full tie.
            $rank = [$artistAgrees ? 0 : 1, $albumAgrees ? 0 : 1, $gap ?? INF];

            if ($bestRank === null || self::outranks($rank, $bestRank)) {
                $best = $candidate->id;
                $bestRank = $rank;
            }
        }

        return $best;
    }

    /**
     * Whether one candidate's rank beats another's — field by field, lower first.
     *
     * Spelled out rather than left to PHP's array comparison, whose rules for mixed ints and
     * floats are exactly the kind of thing a reader should not have to look up.
     *
     * @param  array{0: int, 1: int, 2: float}  $rank
     * @param  array{0: int, 1: int, 2: float}  $than
     */
    private static function outranks(array $rank, array $than): bool
    {
        foreach ([0, 1, 2] as $field) {
            if ($rank[$field] !== $than[$field]) {
                return $rank[$field] < $than[$field];
            }
        }

        return false;
    }

    /**
     * The files carrying this folded title that agree on the artist or the album, with the folded
     * names a listen is compared against.
     *
     * THE AGREEMENT IS ASKED IN SQL, before the cap rather than after it. A title such as "Intro"
     * is carried by dozens of files, and a cap applied to the title alone would keep whichever
     * came first by id — leaving out the very file the listen was, and counting a song the library
     * holds as "not counted". The title equality is the indexed narrowing; the OR across the
     * joined names only ever runs over that handful.
     *
     * LEFT joins throughout: an untagged file has no artist, a loose file no album, and a music
     * track neither author nor narrator — each a NULL that simply never equals a reported name.
     *
     * @return iterable<object{id: string, duration: float|string|null, artist_fold: ?string, album_artist_fold: ?string, author_fold: ?string, narrator_fold: ?string, album_fold: ?string}>
     */
    private function candidates(string $titleFold, string $artistFold, ?string $albumFold): iterable
    {
        return DB::table('tracks')
            ->leftJoin('artists', 'artists.id', '=', 'tracks.artist_id')
            ->leftJoin('collections', 'collections.id', '=', 'tracks.collection_id')
            ->leftJoin('artists as album_artists', 'album_artists.id', '=', 'collections.album_artist_id')
            ->leftJoin('authors', 'authors.id', '=', 'tracks.author_id')
            ->leftJoin('narrators', 'narrators.id', '=', 'tracks.narrator_id')
            ->where('tracks.name_fold', $titleFold)
            ->where(function (Builder $agrees) use ($artistFold, $albumFold): void {
                $agrees->where('artists.name_fold', $artistFold)
                    ->orWhere('album_artists.name_fold', $artistFold)
                    ->orWhere('authors.name_fold', $artistFold)
                    ->orWhere('narrators.name_fold', $artistFold);

                if ($albumFold !== null && $albumFold !== '') {
                    $agrees->orWhere('collections.name_fold', $albumFold);
                }
            })
            ->orderBy('tracks.id')
            ->limit(self::CANDIDATES)
            ->get([
                'tracks.id',
                'tracks.duration',
                'artists.name_fold as artist_fold',
                'album_artists.name_fold as album_artist_fold',
                'authors.name_fold as author_fold',
                'narrators.name_fold as narrator_fold',
                'collections.name_fold as album_fold',
            ]);
    }

    /**
     * A reported name folded the way the library's names are, cut to the column's width.
     *
     * The same cut the stored fold gets (HasFoldedName), so a name long enough to be shortened in
     * the column is shortened identically here and still compares equal.
     */
    private static function fold(string $value): ?string
    {
        $fold = FoldedSearch::fold(trim($value));

        return $fold === null ? null : mb_substr($fold, 0, Track::FOLD_WIDTH);
    }
}
