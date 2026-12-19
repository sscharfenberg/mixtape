<?php

declare(strict_types=1);

namespace App\Services\Music;

use App\Enums\CollectionType;
use App\Enums\TrackType;
use App\Models\AudiobookBookmark;
use App\Models\Collection;
use App\Models\User;
use App\Support\InstanceCalendar;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The "pick up where you left off" card on /music: three short lists about what THIS READER has
 * been listening to, each a way back into something rather than a way to discover it
 * (docs/player.md → The continue-listening card).
 *
 *   recent      — the albums they played last, newest listen first
 *   audiobooks  — the books they are in the middle of, last touched first
 *   yearAgo     — the albums they played on this calendar day one year ago
 *
 * ALL THREE ARE THE READER'S OWN, never the household's: this is a card about where somebody
 * left off, and nobody left off in somebody else's book.
 *
 * AN ALBUM IS THE GRAIN of both music lists, not a song: "the record I was in the middle of" is
 * what a reader comes back for, and four songs of one album would fill the card with a single
 * thing. Only `album` collections take part — an audiobook has its own list, and its chapters'
 * plays must not surface it as an "album" too.
 */
class ContinueListening
{
    /** How many entries each list holds — the music page's widget length. */
    public const int LIMIT = 4;

    /**
     * How close to the end of a book's LAST chapter a bookmark may be and still count as finished.
     *
     * A bookmark is never deleted when a book ends, and the player stores the position only every
     * `mixtape.player.position_heartbeat` seconds of playback (30 by default) — so a finished
     * book's bookmark lands up to that far before the end. A minute is twice that, with nothing
     * real lost: a reader who stopped one minute before the end of a whole book has, for this
     * card's purposes, finished it.
     */
    private const int FINISHED_WITHIN_MS = 60_000;

    /**
     * How many of the newest bookmarks are looked at to find four unfinished books. Finished books
     * are dropped after the read, so the read takes more than four; a reader with more than this
     * many finished books on top of their stack sees fewer than four, which is not wrong.
     */
    private const int BOOKMARK_CANDIDATES = 16;

    /**
     * The three lists, keyed by the card's mode names.
     *
     * @return array{recent: list<array<string, mixed>>, audiobooks: list<array<string, mixed>>, yearAgo: list<array<string, mixed>>}
     */
    public static function for(User $reader): array
    {
        return [
            'recent' => self::recentAlbums($reader),
            'audiobooks' => self::audiobooksInProgress($reader),
            'yearAgo' => self::yearAgo($reader),
        ];
    }

    /**
     * The albums the reader played last, newest listen first, each with when that was.
     *
     * @return list<array{id: string, name: string, artist: ?string, playedAt: string, plays: int, href: string}>
     */
    public static function recentAlbums(User $reader): array
    {
        return self::albums(self::playsPerAlbum($reader), orderByLatest: true);
    }

    /**
     * The albums the reader played on this calendar day one year ago — the instance's calendar
     * (InstanceCalendar), most listens that day first. Empty on most days of a young library,
     * and the card hides the mode while it is.
     *
     * A MISTYPED `MIXTAPE_TIMEZONE` EMPTIES THIS LIST rather than failing /music. The setting
     * fails loudly on the history pages, which cut days and must not cut them in a silent UTC;
     * this is one optional mode of one card on a page that has nothing else to do with it, and
     * taking the whole Music page down with it is the "site down for a setting two pages read"
     * the calendar refuses to be. It is still reported, so the log names the setting.
     *
     * @return list<array{id: string, name: string, artist: ?string, playedAt: string, plays: int, href: string}>
     */
    public static function yearAgo(User $reader): array
    {
        try {
            $calendar = InstanceCalendar::configured();
        } catch (InvalidArgumentException $invalid) {
            report($invalid);

            return [];
        }

        $day = $calendar->sameDayLastYear();
        [$from, $until] = $calendar->days($day, $day);

        $plays = self::playsPerAlbum($reader)
            ->where('plays.played_at', '>=', $from)
            ->where('plays.played_at', '<', $until);

        return self::albums($plays, orderByLatest: false);
    }

    /**
     * The books the reader is in the middle of, the one they touched last first — each with the
     * chapter they are on, and when they were last in it.
     *
     * A book whose bookmark sits at the very end of its last chapter is FINISHED, and left out:
     * bookmarks outlive the book ending, and a card that kept offering a finished book would
     * crowd out the one actually in progress.
     *
     * @return list<array{id: string, name: string, chapter: string, listenedAt: ?string, href: string}>
     */
    public static function audiobooksInProgress(User $reader): array
    {
        return AudiobookBookmark::query()
            ->where('user_id', $reader->id)
            ->with(['audiobook:id,name', 'chapter:id,name,duration,collection_id'])
            ->orderByDesc('updated_at')
            ->orderBy('collection_id')
            ->limit(self::BOOKMARK_CANDIDATES)
            ->get()
            ->filter(fn (AudiobookBookmark $bookmark): bool => $bookmark->audiobook !== null && ! self::finished($bookmark))
            ->take(self::LIMIT)
            ->map(fn (AudiobookBookmark $bookmark): array => [
                'id' => $bookmark->collection_id,
                'name' => $bookmark->audiobook->name,
                'chapter' => (string) $bookmark->chapter?->name,
                // Raw instant; the card formats it in the reader's locale.
                'listenedAt' => $bookmark->updated_at?->toIso8601String(),
                'href' => route('audiobooks.show', $bookmark->collection_id, absolute: false),
            ])
            ->values()
            ->all();
    }

    /**
     * Whether a bookmark marks a finished book: on the book's last chapter, within
     * {@see FINISHED_WITHIN_MS} of its end.
     *
     * "Last" is the playing order (QueuePayload::inPlayingOrder) read backwards — numbered discs
     * and tracks before unnumbered ones, then name, then id — so the chapter this asks about is
     * the one the player ends the book on. A chapter of unknown length is never "at its end".
     */
    private static function finished(AudiobookBookmark $bookmark): bool
    {
        $duration = $bookmark->chapter?->duration;
        if ($duration === null || ($duration * 1000) - $bookmark->position_ms > self::FINISHED_WITHIN_MS) {
            return false;
        }

        $lastChapter = DB::table('tracks')
            ->where('collection_id', $bookmark->collection_id)
            ->orderByRaw('disc is null desc')
            ->orderByDesc('disc')
            ->orderByRaw('track is null desc')
            ->orderByDesc('track')
            ->orderByDesc('name')
            ->orderByDesc('id')
            ->value('id');

        return $lastChapter === $bookmark->track_id;
    }

    /**
     * The reader's music listens grouped per album: how many, and the latest.
     *
     * Music tracks only, so a chapter's plays never count towards an album; the `type` on the
     * collection join below is the other half of that rule.
     */
    private static function playsPerAlbum(User $reader): QueryBuilder
    {
        return DB::table('plays')
            ->join('tracks', 'tracks.id', '=', 'plays.track_id')
            ->where('plays.user_id', $reader->id)
            ->where('tracks.type', TrackType::Music->value)
            ->groupBy('tracks.collection_id')
            ->select('tracks.collection_id')
            ->selectRaw('count(*) as plays')
            ->selectRaw('max(plays.played_at) as last_played_at');
    }

    /**
     * Four albums out of a grouped play set, in the order the list wants: newest listen first, or
     * most listens first. Both end on the album's id, so equal counts or equal seconds — a
     * single bulk import of plays — cannot change which four appear between two loads.
     *
     * @return list<array{id: string, name: string, artist: ?string, playedAt: string, plays: int, href: string}>
     */
    private static function albums(QueryBuilder $plays, bool $orderByLatest): array
    {
        return Collection::query()
            ->where('collections.type', CollectionType::Album)
            ->joinSub($plays, 'listened', 'listened.collection_id', '=', 'collections.id')
            ->select(['collections.id', 'collections.name', 'collections.album_artist_id'])
            ->addSelect(['listened.plays', 'listened.last_played_at'])
            ->with('albumArtist:id,name')
            ->when(
                $orderByLatest,
                fn ($query) => $query->orderByDesc('listened.last_played_at'),
                fn ($query) => $query->orderByDesc('listened.plays')->orderByDesc('listened.last_played_at'),
            )
            ->orderBy('collections.id')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (Collection $album): array => [
                'id' => $album->id,
                'name' => $album->name,
                'artist' => $album->albumArtist?->name,
                // The aggregate arrives as the column's raw string in app.timezone; sent as an
                // ISO instant so the client formats it in the reader's locale.
                'playedAt' => Carbon::parse((string) $album->getAttribute('last_played_at'), (string) config('app.timezone'))->toIso8601String(),
                'plays' => (int) $album->getAttribute('plays'),
                'href' => route('music.albums.show', $album->id, absolute: false),
            ])
            ->all();
    }
}
