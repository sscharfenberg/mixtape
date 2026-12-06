<?php

declare(strict_types=1);

namespace App\Services\Playlists;

use App\Enums\TrackType;
use App\Models\Playlist;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Renders a playlist as an .m3u file, for a listener who wants it somewhere this app is not
 * — a phone, a car head unit, a desktop player.
 *
 * Seven things about it are decisions rather than defaults, each of them guarding a real defect
 * that the obvious implementation walks into:
 *
 * 1. NOTHING IS WRITTEN TO DISK. Writing the file to `storage/app/downloads/{playlistId}.m3u`
 *    and downloading it from there needs something to delete it, or the directory grows a copy
 *    per playlist forever — and with the playlist's id as the name, two exports of one playlist
 *    at once write over each other mid-download. A playlist is a few kilobytes of text built
 *    from rows already in hand; it goes straight out (see {@see render}).
 * 2. THE SOURCE ENCODING IS DECLARED, NOT DETECTED. Asking `mb_detect_encoding` about a string
 *    this class just built is a guess by design — it reads pure-ASCII content as ASCII and
 *    can mistake one 8-bit encoding for another — and a wrong guess silently mangles every
 *    accent. The string comes from the database, so it is UTF-8, and saying so is both correct
 *    and cheaper.
 * 3. UNMAPPABLE CHARACTERS BECOME "?" ON PURPOSE. Windows-1252 cannot represent "Sigur Rós"'s
 *    neighbours in this collection — Japanese titles, "ø", "ł" — and mbstring's DEFAULT is to
 *    drop them without a trace, silently shortening a title. A visible "?" says something was
 *    lost. The setting is global and process-wide, so it is set and restored around the one
 *    conversion rather than left changed for whatever runs next in the worker.
 * 4. THE REQUEST IS VALIDATED, in ExportPlaylistRequest, so only an encoding from
 *    {@see ENCODINGS} ever reaches `mb_convert_encoding`.
 * 5. AN UNKNOWN DURATION IS `-1`, the value the extended-m3u convention reserves for it. A 0
 *    (what `floor(null)` gives) is read by players as a zero-length track.
 * 6. THE MIME TYPE IS REAL (`audio/x-mpegurl`), never a placeholder like `application/vnd`.
 * 7. A LINE BREAK NEVER REACHES THE FILE FROM A TAG OR A PATH. An m3u is line-oriented, so a
 *    title holding one would split its `#EXTINF` line and the half after it would read as a
 *    path; ExportPlaylistRequest refuses one in either prefix for the same reason. A label's
 *    line breaks collapse to a space ({@see extinf}); an entry whose PATH holds one is left out,
 *    because no rewriting of it names the file ({@see renderEntries}).
 *
 * THE PREFIX IS CHOSEN PER ENTRY, BY ITS AREA. A stored path is relative to its own area's
 * root — a song to the music root, an audiobook chapter to the audiobooks root — and a device
 * keeps the two areas in two places (a phone's `Music/` and `Audiobooks/`, the share's
 * `music/` and `audiobooks/`). So an export carries two prefixes, and each entry takes the one
 * its `type` names ({@see prefixFor}); one prefix for both would point every chapter at a file
 * that is not there. A chapter reaches a playlist through ticked rows or the play queue.
 *
 * THE LINE ENDING IS `\r\n`. Every player reads CRLF; some Windows-era ones do not read a bare
 * LF, and no player minds the extra byte.
 */
final class PlaylistExport
{
    /** The two shapes an .m3u comes in. `extended` adds the `#EXTM3U` header and `#EXTINF` lines. */
    public const FORMATS = ['simple', 'extended'];

    /**
     * The encodings offered.
     *
     * UTF-8 is right for everything modern. WINDOWS-1252 exists for one real device — the
     * owner's VW ID-7 head unit, which renders a UTF-8 playlist as mojibake — and is the reason
     * the choice is exposed at all rather than being decided here.
     */
    public const ENCODINGS = ['UTF-8', 'Windows-1252'];

    /** Every player reads CRLF; some old ones do not read a bare LF. */
    private const EOL = "\r\n";

    /**
     * The file's bytes, ready to send.
     *
     * Built as one string rather than streamed line by line: the biggest playlist this app can
     * hold is the library (12k tracks, well under a megabyte of text), and a string that exists
     * whole can be encoded in one pass and given a `Content-Length`.
     *
     * @param  string  $format  one of {@see FORMATS}
     * @param  string  $encoding  one of {@see ENCODINGS}
     * @param  string  $prefix  what to put in front of every SONG's stored path — see {@see line}
     * @param  string  $audiobookPrefix  the same in front of every audiobook CHAPTER's
     */
    public static function render(Playlist $playlist, string $format, string $encoding, string $prefix, string $audiobookPrefix): string
    {
        return self::renderEntries(self::entries($playlist), $format, $encoding, $prefix, $audiobookPrefix);
    }

    /**
     * The file's bytes for any list of entries already in the order they should play — what a
     * mix exports through (MixTracks::exportRows), since its songs are resolved rather than
     * stored in `playlist_tracks`.
     *
     * Each entry carries the five values a line needs: `path`, `name`, `duration`, `artist`, and
     * `type` — the stored TrackType value, which decides the prefix ({@see prefixFor}).
     *
     * @param  iterable<object>  $entries
     */
    public static function renderEntries(iterable $entries, string $format, string $encoding, string $prefix, string $audiobookPrefix): string
    {
        $extended = $format === 'extended';
        $body = $extended ? '#EXTM3U'.self::EOL : '';

        foreach ($entries as $entry) {
            if (preg_match('/[\r\n]/', $entry->path) === 1) {
                continue;
            }

            if ($extended) {
                $body .= self::extinf($entry).self::EOL;
            }

            $body .= self::line(self::prefixFor($entry, $prefix, $audiobookPrefix), $entry->path).self::EOL;
        }

        return self::encode($body, $encoding);
    }

    /**
     * The download's filename — the playlist's name, made safe for a header and a filesystem.
     *
     * A name is free text: a slash makes it a path, a
     * quote or a newline breaks the `Content-Disposition` header it is interpolated into, and a
     * leading dot hides the file. Anything outside a conservative set becomes an underscore,
     * runs are collapsed, and a name that reduces to nothing falls back to "playlist" rather
     * than producing a file called ".m3u".
     */
    public static function filename(Playlist $playlist): string
    {
        return self::filenameFor($playlist->name);
    }

    /**
     * A download's filename made from any name — the rule {@see filename} describes, for a mix as
     * much as a playlist. `$fallback` is what a name that reduces to nothing becomes.
     */
    public static function filenameFor(string $name, string $fallback = 'playlist'): string
    {
        $safe = preg_replace('/[^\p{L}\p{N} ._-]+/u', '_', $name) ?? '';
        $safe = trim(preg_replace('/_{2,}/', '_', $safe) ?? '', ' ._-');

        return ($safe === '' ? $fallback : $safe).'.m3u';
    }

    /**
     * The playlist's entries in the reader's own order, with just the five columns a line needs.
     *
     * A query rather than the relation, so an export of a long playlist does not hydrate a Track
     * model per row to read five strings off it.
     *
     * @return Collection<int, object>
     */
    private static function entries(Playlist $playlist): Collection
    {
        return DB::table('playlist_tracks')
            ->join('tracks', 'tracks.id', '=', 'playlist_tracks.track_id')
            ->leftJoin('artists', 'tracks.artist_id', '=', 'artists.id')
            ->where('playlist_tracks.playlist_id', $playlist->id)
            ->orderBy('playlist_tracks.position')
            // The same tiebreak the page renders by, so the file and the screen agree even
            // where two entries share a position.
            ->orderBy('playlist_tracks.id')
            ->select(['tracks.path', 'tracks.name', 'tracks.duration', 'tracks.type', 'artists.name as artist'])
            ->get();
    }

    /**
     * The prefix one entry's path is joined to: the audiobook prefix for a chapter, the music
     * prefix for anything else.
     *
     * Read off the row's own `type` because that is what says which area root its path is
     * relative to (the class docblock's per-area point). `tryFrom` over a string cast, so a raw
     * query row (a string) and a model-shaped one (the enum already) read the same; anything
     * that is not a chapter takes the music prefix, which is what every song and every mix
     * entry is.
     */
    private static function prefixFor(object $entry, string $prefix, string $audiobookPrefix): string
    {
        $type = $entry->type instanceof TrackType ? $entry->type : TrackType::tryFrom((string) $entry->type);

        return $type === TrackType::Audiobook ? $audiobookPrefix : $prefix;
    }

    /**
     * One `#EXTINF` line: the running time in whole seconds, then "Artist - Title".
     *
     * `-1` for a track whose tags carried no duration — the convention's own value for unknown,
     * where a 0 makes players show a zero-length track. A track crediting nobody is
     * its title alone rather than " - Title", which is what a bare concatenation produces.
     * Line breaks in the tags collapse to one space (point 7 in the class docblock).
     */
    private static function extinf(object $entry): string
    {
        $seconds = $entry->duration === null ? -1 : (int) floor((float) $entry->duration);
        $label = $entry->artist === null ? $entry->name : $entry->artist.' - '.$entry->name;

        return '#EXTINF:'.$seconds.','.(preg_replace('/[\r\n]+/', ' ', $label) ?? '');
    }

    /**
     * One path line: the prefix for the entry's area ({@see prefixFor}) joined to its stored,
     * area-relative path.
     *
     * THE JOIN IS THE FIDDLY PART. Stored paths are relative to the area root and carry no
     * leading slash (LibraryScanService::relativePath), while a prefix is typed by a person into
     * a text field and may or may not end in one — so both sides are trimmed and exactly one
     * separator is put back; a bare concatenation would double the slash for anyone who typed
     * the trailing one.
     *
     * An empty prefix yields the bare relative path, which is what a player wants when the file
     * sits beside the playlist.
     */
    private static function line(string $prefix, string $path): string
    {
        $prefix = rtrim($prefix, '/');
        $path = ltrim($path, '/');

        return $prefix === '' ? $path : $prefix.'/'.$path;
    }

    /**
     * Convert from UTF-8 — which is what the database gave us — to what the reader asked for.
     *
     * `mb_substitute_character` is global process state, so it is read, set and restored around
     * the one call: a php-fpm worker serves many requests, and leaving it changed would alter
     * how some later, unrelated conversion behaves. See point 3 in the class docblock for why
     * "?" rather than mbstring's silent default.
     */
    private static function encode(string $body, string $encoding): string
    {
        if ($encoding === 'UTF-8') {
            return $body;
        }

        $previous = mb_substitute_character();
        mb_substitute_character(0x3F); // "?"

        try {
            return mb_convert_encoding($body, $encoding, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }
}
