<?php

namespace App\Services\Library;

use App\Enums\CollectionType;
use App\Enums\MixRule;
use App\Enums\TrackType;
use App\Models\Artist;
use App\Models\AudiobookBookmark;
use App\Models\Author;
use App\Models\Collection as MediaCollection;
use App\Models\Genre;
use App\Models\Mix;
use App\Models\Narrator;
use App\Models\Play;
use App\Models\PlaylistTrack;
use App\Models\Rating;
use App\Models\Share;
use App\Models\Track;
use App\Services\Library\Contracts\TagReader;
use App\Services\Media\CoverService;
use App\Services\Mixes\MixTracks;
use App\Services\Music\ArtistCredits;
use App\Services\Search\FoldedSearch;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

/**
 * The library scanner — a content-hash *diff* rather than a truncate-and-rebuild
 * (data-model.md → "The one fact that colours everything").
 *
 * Per area, inside one transaction:
 *   1. Enumerate the audio files on disk.
 *   2. Pass 1 — match each file to an existing row by `path`:
 *        · path + size + mtime unchanged  → fast-path, keep the row untouched
 *          (no hashing — this is what keeps steady-state scans fast);
 *        · path matches, bytes changed    → a re-tag: re-read + UPDATE in place,
 *          id kept.
 *   3. Pass 2 — files whose path is new: hash the audio and look among the rows
 *      whose old path vanished this scan (rename candidates):
 *        · exactly one same-hash candidate → a rename/move: update path, id kept;
 *        · several                          → disambiguate on directory/filename;
 *        · none                             → genuinely new audio: INSERT.
 *   4. Orphans — rows whose file is gone → relink-then-cascade → hard delete, unless
 *      so many have gone that a missing mount is the likelier story
 *      (MASS_DELETE_MIN_ROWS): then they are all kept and the command alerts.
 *   5. Carry what hangs off a container or an artist the diff emptied to the one
 *      its tracks moved to, then prune orphaned taxonomy + empty collections the
 *      diff left behind.
 *   6. Record each surviving container's cover image as a path (see
 *      syncCollectionCovers) — the step that keeps cover lookup off the
 *      filesystem at request time — and reconcile its year (syncCollectionYears).
 *
 * Identity is the audio-frame hash, so a rename OR a re-tag keeps the row's id —
 * the guarantee every downstream feature (playlists, most-played, share links)
 * relies on. Two files with identical audio are two rows (clones) sharing a hash.
 */
final class LibraryScanService
{
    /**
     * The MASS-DELETE GUARD: a scan deletes the rows whose files have gone only while they are
     * at most this many rows, or at most {@see MASS_DELETE_MAX_SHARE} of the area. Past both, it
     * keeps every one of them, applies the rest of the diff, and the command alerts.
     *
     * WHY A SECOND GUARD, when an area that yields no files at all is already protected: that one
     * only sees the WHOLE area vanish. A folder under it that is a mount or a symlink of its own,
     * and is not there when the scan runs, leaves the rest of the area in place — so the scan finds
     * thousands of files, calls every row beneath the missing folder an orphan, and the cascades
     * take their plays, playlist entries, ratings, shares and bookmarks with them. Nothing brings
     * those back: when the folder returns, its files come back as new rows with new ids.
     *
     * BOTH LIMITS MUST BE EXCEEDED. The floor keeps a small library usable — culling one album
     * there can be a large share of the area — and the share keeps a large one protected, since
     * fifty rows is a single box set. Ordinary curation (an album, a discography) stays under a
     * tenth of a collection this size; a removal bigger than that is deliberate, and
     * `app:update --allow-mass-delete` says so.
     */
    public const MASS_DELETE_MIN_ROWS = 50;

    /** The share of an area's rows the mass-delete guard lets one scan delete — see {@see MASS_DELETE_MIN_ROWS}. */
    public const MASS_DELETE_MAX_SHARE = 0.10;

    /**
     * Column widths the scan writes into, from the migrations: `name` on tracks, collections and
     * every taxonomy table (and each table's `name_fold`), `composer`, `publisher` and `path`.
     *
     * Postgres REFUSES a longer value where sqlite stores it, and the refusal is an exception
     * inside the area's transaction — one over-long tag on one file would roll back the whole
     * area, every night, while the test suite stays green. So a tag is cut to fit before it is
     * written ({@see fit}), and a path that cannot fit is a per-file skip ({@see unstorablePath}).
     */
    private const NAME_WIDTH = 255;

    private const COMPOSER_WIDTH = 255;

    private const PUBLISHER_WIDTH = 128;

    private const PATH_WIDTH = 512;

    /**
     * The tag reader is injected (not `new`ed) so the scan tests can swap getID3 for a
     * fake reader. CoverService comes in for one method — the directory-image
     * resolution the cover routes also use — so the candidate-name rules have exactly
     * one implementation, whether they run per scan or (as a stale-path fallback) per
     * request.
     */
    public function __construct(
        private readonly TagReader $reader,
        private readonly CoverService $covers,
    ) {}

    /**
     * @param  TrackType[]  $areas  areas to scan
     * @param  (Closure(string):void)|null  $progress  headline milestones for the command to narrate
     * @param  bool  $reread  ignore the `(path, size, mtime)` fast path and read EVERY file's tags
     *                        again, rebuilding every derived value from them — see {@see scanArea}
     *                        for what that fixes and what it costs
     * @param  bool  $allowMassDelete  lift both deletion guards (an area found empty, and
     *                                 {@see MASS_DELETE_MIN_ROWS}) for a removal that is meant
     */
    public function scan(array $areas, ?Closure $progress = null, bool $reread = false, bool $allowMassDelete = false): ScanSummary
    {
        $results = [];

        foreach ($areas as $type) {
            $results[$type->value] = $this->scanArea($type, $progress, $reread, $allowMassDelete);
        }

        return new ScanSummary($results);
    }

    /**
     * Reconcile one area against the database — the per-area body of the diff laid
     * out in the class docblock. Resolves and guards the configured root (an unused
     * area is skipped; a missing directory aborts; a suddenly-empty directory that
     * still has rows is protected, never pruned), then runs the two passes + orphan
     * cleanup inside a single transaction so a mid-scan crash can't leave the area
     * half-migrated. Returns the per-area tally.
     *
     * `$reread` DROPS THE FAST PATH, which is the cure for everything a scan cannot otherwise
     * see. The fast path skips a file whose `(path, size, mtime)` is what it was, and that is
     * normally exactly right — a file that has not moved cannot have new tags. It is wrong in
     * three cases, and all three are real: a tagger that PRESERVES mtimes (ID3v2 padding absorbs
     * a tag edit without changing the size either, so such an edit is invisible in both fields);
     * a value that was read but had nowhere to be written, the way the year was before it had a
     * column; and a column added afterwards, which is NULL on every row until its file is read
     * again. Re-reading fixes all three at once, because it puts every file back through the same
     * path a re-tag takes.
     *
     * It costs a full read of the library: the content hash is taken over the audio stream
     * (Id3TagReader::hashAudio), so reading a file's tags means reading the file. That is why it
     * is a flag and not a default.
     *
     * A FORCED RE-READ IS NOT A CHANGE, and the two are counted apart: a file whose bytes are
     * what they were keeps its cached cover (the picture cannot have moved) and is tallied as
     * `reread` rather than `updated`, so the summary never claims 12,000 files changed when none
     * did.
     *
     * `$allowMassDelete` lifts both deletion guards — the empty area below and the share-of-the-
     * area one before the orphan pass ({@see MASS_DELETE_MIN_ROWS}) — for an operator who has
     * removed that much on purpose.
     */
    private function scanArea(TrackType $type, ?Closure $progress, bool $reread = false, bool $allowMassDelete = false): ScanResult
    {
        $result = new ScanResult($type);

        $root = trim((string) config('mixtape.library.paths.'.$type->libraryPathKey()));

        // An unconfigured (empty) path means this area simply isn't in use on
        // this instance — skip it, touching no rows. A collection with no audiobooks
        // is the ordinary case. This is NOT the same as a configured path that has
        // gone missing (below).
        if ($root === '') {
            $this->announce($progress, "{$type->value}: not configured — skipped");

            return $result;
        }

        // A configured path that isn't a directory is a structural failure (a
        // typo, or a dropped mount) — abort so the command e-mails an alert,
        // rather than "finding zero files" and orphan-deleting the whole area.
        if (! is_dir($root)) {
            throw new RuntimeException("Library path for {$type->value} not found: {$root}");
        }

        $files = $this->enumerate($root);
        $result->discovered = count($files);
        $this->announce($progress, "{$type->value}: found {$result->discovered} file(s)");

        // Safety guard: a configured, existing directory that suddenly yields zero files is far
        // more likely a mount/permission problem than a real mass-deletion. Refuse
        // to prune — leave every row intact — so a dropped share can't wipe an
        // area, and flag it so the command alerts. (A genuine full-clear is rare;
        // it is `--allow-mass-delete`, never a scan that merely found nothing.) With no
        // existing rows there's nothing to protect, so the normal path runs and does nothing.
        $existingRows = Track::query()->where('type', $type)->count();
        if ($result->discovered === 0 && $existingRows > 0 && ! $allowMassDelete) {
            $result->skippedEmpty = true;
            $result->protectedRows = $existingRows;
            $this->announce($progress, "{$type->value}: found 0 files but {$existingRows} row(s) exist — skipped (no pruning; likely a mount problem)");
            Log::channel('library')->warning("scan: {$type->value} yielded 0 files but {$existingRows} rows exist — skipped to avoid wiping the area");

            return $result;
        }

        DB::transaction(function () use ($type, $files, $result, $root, $reread, $allowMassDelete, $progress) {
            /** @var Collection<string, Track> $existing keyed by area-relative path */
            $existing = Track::query()->where('type', $type)->get()->keyBy('path');

            /*
             * The year each file we actually READ this run claims, per container:
             * [collection id => [area-relative path => year|null]].
             *
             * Gathered here rather than queried afterwards because a track row does not store
             * its own year — a year is a fact about a release, so it lives on the collection
             * (data-model.md) — which means the only place a FILE's year exists is the metadata
             * the reader just returned. syncCollectionYears reconciles it after the diff.
             */
            $yearsSeen = [];

            // Each track's container BEFORE this scan, so a container a re-tag empties can hand
            // what hangs off it to the one its tracks moved to (relinkEmptiedCollections).
            $formerCollection = $existing->mapWithKeys(fn (Track $t) => [$t->getKey() => $t->collection_id])->all();

            // Each track's performer BEFORE this scan, and each container's owner, so an artist a
            // re-tag empties can hand its share links to the one its credits moved to
            // (relinkEmptiedArtists). Snapshots, because the walk saves into these same models.
            // The containers' keys double as the set that existed before the walk, which is how
            // syncCollectionYears tells a container this scan created from one with a stored year.
            $formerArtist = $existing->mapWithKeys(fn (Track $t) => [$t->getKey() => $t->artist_id])->all();
            // …and each track's genre, so a genre a re-tag empties can hand the mix rules naming it
            // to the one its tracks moved to (relinkEmptiedGenres).
            $formerGenre = $existing->mapWithKeys(fn (Track $t) => [$t->getKey() => $t->genre_id])->all();
            $formerContainers = MediaCollection::query()
                ->where('type', $type->collectionType())
                ->pluck('album_artist_id', 'id')
                ->all();

            $claimed = []; // [track id => true] — rows matched to a file this scan
            $newFiles = []; // files whose path isn't in the DB → pass 2

            // --- Pass 1: match by path (fast-path + same-path re-tag) ---------
            // `path` is stored RELATIVE to the area root, so moving the collection
            // (changing the configured root) still matches here — the read uses
            // the absolute path, only the stored/keyed value is relative.
            foreach ($files as $file) {
                $absPath = $file->getPathname();
                $relPath = $this->relativePath($root, $absPath);

                // Before the path is looked up or stored: Postgres would refuse it inside this
                // transaction, so it is skipped like an unreadable file instead of failing the area.
                // It is never claimed either — such a path cannot have been stored by a scan that
                // ran on Postgres in the first place.
                $unstorable = $this->unstorablePath($relPath);
                if ($unstorable !== null) {
                    $this->skip($absPath, $unstorable, $result);

                    continue;
                }

                $size = (int) $file->getSize();
                $mtime = (int) $file->getMTime();

                $row = $existing->get($relPath);

                if ($row === null) {
                    $newFiles[] = [$absPath, $relPath, $size, $mtime];

                    continue;
                }

                $claimed[$row->getKey()] = true;

                $untouched = $this->unchanged($row, $size, $mtime);

                if ($untouched && ! $reread) {
                    continue; // fast-path — untouched, no hashing
                }

                // Same path, changed bytes → a re-tag. Re-read and update in place. (Or the same
                // path and the same bytes, under `--reread`, which puts an untouched file through
                // the identical path so anything derived from its tags is rebuilt.)
                $meta = $this->readOrSkip($absPath, $result);
                if ($meta === null) {
                    continue;
                }

                $attributes = $this->buildAttributes($type, $meta, $relPath, $size, $mtime);
                $this->noteYear($yearsSeen, $attributes, $relPath, $meta);
                $row->fill($attributes)->save();

                if ($untouched) {
                    $result->reread++;

                    continue;
                }

                $result->updated++;

                // The file's bytes changed while its id did not — identity is the hash of
                // the audio frames alone — which is the ONE case the cover cache cannot notice
                // on its own: a re-tag that replaced the embedded picture would keep
                // being served from the old cached JPEG. Dropped here because this is
                // the exact moment we know it happened.
                //
                // Only for a real change: a forced re-read of untouched bytes cannot have moved
                // the picture, and throwing away every cached cover to prove it would make the
                // library slow for hours afterwards.
                if ($this->covers->forget($row)) {
                    $result->coversForgotten++;
                }
            }

            // Rename candidates = rows not claimed in pass 1, bucketed by hash.
            $byHash = $existing
                ->reject(fn (Track $t) => isset($claimed[$t->getKey()]))
                ->groupBy('content_hash');

            // --- Pass 2: new paths — hash, rename-match, else insert ----------
            foreach ($newFiles as [$absPath, $relPath, $size, $mtime]) {
                $meta = $this->readOrSkip($absPath, $result);
                if ($meta === null) {
                    continue;
                }

                $candidates = ($byHash->get($meta->contentHash) ?? collect())
                    ->reject(fn (Track $t) => isset($claimed[$t->getKey()]));

                $match = $this->pickRenameCandidate($candidates, $relPath);

                $attributes = $this->buildAttributes($type, $meta, $relPath, $size, $mtime);
                $this->noteYear($yearsSeen, $attributes, $relPath, $meta);

                if ($match !== null) {
                    $match->fill($attributes)->save();
                    $claimed[$match->getKey()] = true;
                    $result->renamed++;
                } else {
                    Track::create($attributes);
                    $result->inserted++;
                }
            }

            // --- Orphans: file gone → relink-then-cascade → delete ------------
            // Unless so many have gone that a missing mount is the likelier story — then every one
            // of them is kept, and the rest of the diff above stands (MASS_DELETE_MIN_ROWS).
            $orphans = $existing->reject(fn (Track $t) => isset($claimed[$t->getKey()]));

            if (! $allowMassDelete && $this->isMassDeletion($orphans->count(), $existing->count())) {
                $result->withheldDeletions = $orphans->count();
                $result->areaRows = $existing->count();
                $this->announce($progress, "{$type->value}: {$orphans->count()} of {$existing->count()} row(s) have no file — none deleted (likely a missing mount; --allow-mass-delete if it was meant)");
                Log::channel('library')->warning("scan: {$type->value} would delete {$orphans->count()} of {$existing->count()} rows — kept them all, past the mass-delete guard");
            } else {
                foreach ($orphans as $row) {
                    $this->relinkThenDelete($row);
                    $result->deleted++;
                }
            }

            // --- Carry what hangs off a container the diff emptied ---------------
            // Ratings, share links, bookmarks. Before the prune, whose cascade would otherwise
            // take them.
            $this->relinkEmptiedCollections($type, $formerCollection);

            // --- …and what hangs off an artist or a genre the diff emptied -------
            // Share links and the mix rules naming them, for the same reason and before the same
            // prune. Music only: an audiobook credits no artist and files under no genre, and
            // only the music prune deletes either.
            if ($type === TrackType::Music) {
                $this->relinkEmptiedArtists($formerArtist, $formerCollection, $formerContainers);
                $this->relinkEmptiedGenres($formerGenre);
            }

            // --- Prune taxonomy/collections the diff orphaned -----------------
            $this->pruneOrphans($type);

            // --- Record each container's cover image --------------------------
            // After the prune, so the collections still standing are the real ones.
            $result->covers = $this->syncCollectionCovers($type);

            // --- Reconcile each container's year against its files' tags -------
            // Also after the prune, and for the same reason.
            $result->years = $this->syncCollectionYears($root, $yearsSeen, $formerContainers);
        });

        $this->announce($progress, sprintf(
            '%s: %d new, %d changed, %d re-read, %d moved, %d removed, %d skipped, %d cover(s) recorded, %d year(s) corrected',
            $type->value, $result->inserted, $result->updated, $result->reread, $result->renamed, $result->deleted,
            $result->errors, $result->covers, $result->years
        ));

        return $result;
    }

    /**
     * All audio files under a root, matched case-insensitively on the configured
     * extensions. Dotfiles are ignored (real junk is removed by the cleanup step
     * first); symlinks are followed, as the shares may link across mounts.
     *
     * @return SplFileInfo[]
     */
    private function enumerate(string $root): array
    {
        $extensions = (array) config('mixtape.scan.extensions', ['mp3']);
        $pattern = '/\.('.implode('|', array_map(fn ($e) => preg_quote((string) $e, '/'), $extensions)).')$/i';

        $finder = (new Finder)
            ->files()
            ->in($root)
            ->ignoreDotFiles(true)
            ->followLinks()
            ->name($pattern);

        return iterator_to_array($finder, false);
    }

    /**
     * The path of a file relative to its area root — what gets stored, so the
     * DB never bakes in the configured location and moving the collection is a
     * fast-path no-op. Finder guarantees the file is under $root; the fallback
     * (strip a leading slash) only guards a theoretical mismatch.
     */
    private function relativePath(string $root, string $absolute): string
    {
        $prefix = rtrim($root, '/').'/';

        return str_starts_with($absolute, $prefix)
            ? substr($absolute, strlen($prefix))
            : ltrim($absolute, '/');
    }

    /**
     * Whether deleting `$orphans` of an area's `$rows` is past the mass-delete guard — more than
     * {@see MASS_DELETE_MIN_ROWS} rows AND more than {@see MASS_DELETE_MAX_SHARE} of the area,
     * which is where a missing mount becomes likelier than somebody's curation.
     */
    private function isMassDeletion(int $orphans, int $rows): bool
    {
        return $orphans > self::MASS_DELETE_MIN_ROWS && $orphans > $rows * self::MASS_DELETE_MAX_SHARE;
    }

    /**
     * Why an area-relative path cannot be stored, or null when it can.
     *
     * Two ways for a real file to have one: bytes that are not UTF-8 (a name written in Latin-1 or
     * CP437 by an old tool or a zip), which Postgres refuses outright in a UTF-8 database, and a
     * path longer than the column. Either would fail the whole area's transaction rather than the
     * file, so the scan asks before it writes. The filename-fallback title is derived from the
     * path, so a path that passes here also yields a title that can be stored.
     */
    private function unstorablePath(string $relativePath): ?string
    {
        if (! mb_check_encoding($relativePath, 'UTF-8')) {
            return 'the path is not valid UTF-8 — rename the file or folder (app:audit lists every one)';
        }

        if (mb_strlen($relativePath) > self::PATH_WIDTH) {
            return 'the path is longer than '.self::PATH_WIDTH.' characters — shorten the file or folder name';
        }

        return null;
    }

    /**
     * Cut a tag to the width of the column it is written to, or null when nothing is left.
     *
     * Invalid UTF-8 is replaced rather than passed on, for the reason the widths exist: Postgres
     * refuses it, and the refusal fails the area. Trailing whitespace a cut exposes is trimmed, so
     * the stored value is the same string a dedup lookup will be asked for next time.
     *
     * `$folded` is for a column with a `name_fold` companion. The fold can be LONGER than the name
     * — ß folds to "ss", "…" to "..." — and both columns have the same width, so the name is
     * shortened until its fold fits too. Cutting the name rather than the fold keeps the fold
     * exactly `FoldedSearch::fold(name)`, which is what the mutator, the backfill and every search
     * assume it is. A pure-ASCII name folds to its own length, so it never enters the loop.
     */
    private function fit(?string $value, int $width, bool $folded = false): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = rtrim(mb_substr(mb_scrub($value, 'UTF-8'), 0, $width));

        if ($folded && strlen($value) !== mb_strlen($value)) {
            while ($value !== '' && mb_strlen((string) FoldedSearch::fold($value)) > $width) {
                $value = rtrim(mb_substr($value, 0, mb_strlen($value) - 1));
            }
        }

        return $value === '' ? null : $value;
    }

    /** The steady-state fast-path: same path, same size, same mtime → untouched. */
    private function unchanged(Track $row, int $size, int $mtime): bool
    {
        return $row->size !== null
            && $row->modified_at !== null
            && (int) $row->size === $size
            && $row->modified_at->getTimestamp() === $mtime;
    }

    /** Read metadata, or record a non-fatal skip and return null so the scan continues. */
    private function readOrSkip(string $path, ScanResult $result): ?TrackMetadata
    {
        try {
            return $this->reader->read($path);
        } catch (\Throwable $e) {
            $this->skip($path, $e->getMessage(), $result);

            return null;
        }
    }

    /**
     * Record one file the scan could not take — counted, logged, and listed for the alert mail,
     * never a silent drop. Shared by an unreadable file and an unstorable path, so the operator
     * gets one list of everything to fix.
     *
     * The path is scrubbed to valid UTF-8 on the way in: it is about to go into a log line and a
     * mail, and a path that is not UTF-8 is exactly one of the reasons a file lands here.
     */
    private function skip(string $path, string $reason, ScanResult $result): void
    {
        $path = mb_scrub($path, 'UTF-8');

        $result->errors++;
        $result->skipped[] = ['path' => $path, 'reason' => $reason];
        Log::channel('library')->warning("scan: skipped file {$path} — {$reason}");
    }

    /**
     * The full attribute set for a track, resolving taxonomy + collection per
     * area. Used for both INSERT and UPDATE, so a re-tag re-points FKs correctly
     * (and any taxonomy it abandons is swept up by pruneOrphans afterwards).
     *
     * @param  string  $relativePath  path relative to the area root (what we store)
     * @return array<string, mixed>
     */
    private function buildAttributes(TrackType $type, TrackMetadata $meta, string $relativePath, int $size, int $mtime): array
    {
        $attributes = [
            'type' => $type,
            // Fall back to the filename when a file carries no title tag, so a
            // track is never nameless in the UI (the whole basename for a stem that is only
            // spaces). Cut to the column, fold and all (`fit`).
            'name' => $this->fit($meta->title, self::NAME_WIDTH, folded: true)
                ?? $this->fit(pathinfo($relativePath, PATHINFO_FILENAME), self::NAME_WIDTH, folded: true)
                ?? (string) $this->fit(basename($relativePath), self::NAME_WIDTH, folded: true),
            'path' => $relativePath,
            'content_hash' => $meta->contentHash,
            'size' => $size,
            'modified_at' => Carbon::createFromTimestamp($mtime),
            'codec' => $meta->codec,
            'channel' => $meta->channel,
            'duration' => $meta->duration,
            'sample_rate' => $meta->sampleRate,
            'bit_rate' => $meta->bitRate,
            'vbr' => $meta->vbr,
            'cover' => $meta->hasCover,
            // Written on every read, so a file whose tags lose their ReplayGain loses it here too.
            'replaygain_track_gain' => $meta->trackGain,
            'replaygain_track_peak' => $meta->trackPeak,
            'replaygain_album_gain' => $meta->albumGain,
            'replaygain_album_peak' => $meta->albumPeak,
            'track' => $meta->track,
            'disc' => $meta->disc,
            // The year THIS FILE claims, which is not the same question as the year its album
            // claims: a container's year is a conclusion drawn from its files (see
            // syncCollectionYears), and a conclusion cannot be the only copy of its evidence.
            // Storing it here is also what lets a corrected tag survive a scan at all — before
            // this column there was nowhere to put it, so it was read and dropped.
            'year' => $meta->year,
            // Taxonomy filled per type below; the tracks CHECK constraint pins
            // which FKs may be set for which type.
            'collection_id' => null,
            'artist_id' => null,
            'genre_id' => null,
            'narrator_id' => null,
            'author_id' => null,
            'composer' => null,
            'publisher' => null,
        ];

        switch ($type) {
            case TrackType::Music:
                $artist = $this->taxonomy(Artist::class, $meta->artist);
                $albumArtist = $this->taxonomy(Artist::class, $meta->albumArtist ?? $meta->artist);
                $genre = $this->taxonomy(Genre::class, $meta->genre);
                $collection = $this->collection(CollectionType::Album, $meta->album, ['album_artist_id' => $albumArtist?->id], $meta->year);

                $attributes['artist_id'] = $artist?->id;
                $attributes['genre_id'] = $genre?->id;
                $attributes['composer'] = $this->fit($meta->composer, self::COMPOSER_WIDTH);
                $attributes['publisher'] = $this->fit($meta->publisher, self::PUBLISHER_WIDTH);
                $attributes['collection_id'] = $collection?->id;
                break;

            case TrackType::Audiobook:
                // An audiobook reads two tags differently: composer (TCOM) is the author,
                // artist (TPE1) the narrator.
                //
                // BOTH LAND ON THE CHAPTER, and the book is keyed on its title alone. TCOM is
                // a per-file tag and an anthology uses it per story: "Necrophobia 1" names
                // six authors across its 32 chapters. With the author in the collection key,
                // that book scans as six rows sharing a name — measured, on a real library.
                // So the author is a fact about the chapter, exactly as the narrator is.
                $author = $this->taxonomy(Author::class, $meta->composer);
                $narrator = $this->taxonomy(Narrator::class, $meta->artist);
                $collection = $this->collection(CollectionType::Audiobook, $meta->album, [], $meta->year);

                $attributes['author_id'] = $author?->id;
                $attributes['narrator_id'] = $narrator?->id;
                $attributes['collection_id'] = $collection?->id;
                break;
        }

        return $attributes;
    }

    /**
     * firstOrCreate a taxonomy row by name — case-insensitively, via the column's own
     * collation. Blank/absent tag → no row. The name is cut to the column first (`fit`), so the
     * lookup asks for exactly the string that would be stored.
     *
     * @param  class-string<Model>  $model
     */
    private function taxonomy(string $model, ?string $name): ?object
    {
        $name = $this->fit($name !== null ? trim($name) : null, self::NAME_WIDTH, folded: true) ?? '';
        if ($name === '') {
            return null;
        }

        $row = $model::firstOrCreate(['name' => $name]);
        $this->adoptSpelling($row, $name);

        return $row;
    }

    /**
     * Rewrite a found row's name when the tag spells it differently — which, the lookup
     * being case-insensitive, means A CHANGE OF CASE.
     *
     * WITHOUT THIS, RENAMING AN ARTIST DOES NOTHING: re-tag "NARGAROTH" to "Nargaroth", run
     * `app:update`, and the app goes on saying NARGAROTH. The dedup that makes "Rock" and
     * "rock" one genre is a column collation, so
     * `firstOrCreate(['name' => 'Nargaroth'])` FINDS the all-caps row and hands it back
     * unchanged — no insert, no update, nothing to notice. Every other kind of rename works,
     * because a genuinely different name misses the lookup, mints a row and leaves the old one
     * to be pruned; only the case-only edit falls through the gap between those two paths.
     *
     * THE TAGS ARE THE SOURCE OF TRUTH, so the incoming spelling wins. The cost is
     * last-writer-wins where two files disagree — "NARGAROTH" on one and "Nargaroth" on
     * another leaves the row on whichever was read last. That is a tagging inconsistency
     * rather than a rule to invent around, and it stays narrow in practice because this only
     * runs for files the scan actually re-read: an untouched all-caps file elsewhere in the
     * library does not fight the rename on the next scan.
     *
     * Through Eloquent rather than the query builder, so the HasFoldedName mutator refreshes
     * `name_fold` with it — a stale fold is a silent search miss.
     */
    private function adoptSpelling(Model $row, string $name): void
    {
        if ($row->name === $name) {
            return;
        }

        $row->update(['name' => $name]);
    }

    /**
     * Remember what year one file claimed, against the container it was filed under.
     *
     * @param  array<string, array<string, int|null>>  $seen  [collection id => [path => year]]
     * @param  array<string, mixed>  $attributes  the track attributes just built (for its collection)
     */
    private function noteYear(array &$seen, array $attributes, string $relativePath, TrackMetadata $meta): void
    {
        $collectionId = $attributes['collection_id'] ?? null;

        if ($collectionId === null) {
            return;
        }

        $seen[$collectionId][$relativePath] = $meta->year;
    }

    /**
     * Bring each touched container's `year` back in line with what its files' tags say.
     *
     * WHY THIS EXISTS. `collection()` writes a year only when it creates the row, so without this
     * step correcting a mis-tagged album's year would change nothing a reader can see: the files
     * would say 1992, the page 1982, and the only cure would be deleting the row and rescanning.
     * Every other tag follows an edit — a re-tagged file's row is rebuilt from `buildAttributes`
     * — and the year has to as well, or it is the one fact in the library that cannot be
     * corrected by correcting the source.
     *
     * IT TAKES UNANIMITY, NEVER A LAST WRITE: one mis-tagged file must not be able to re-date a
     * record. So a year moves only when EVERY file of the container agrees on the same one, which
     * also makes the outcome independent of the order the walk happened to read them in. Where
     * the files of an existing container disagree, its stored year stays and the disagreement is
     * the reader's to fix — guessing a winner would be inventing a fact about a release out of a
     * tagging mistake.
     *
     * UNANIMITY IS OVER THE WHOLE CONTAINER, not over the files this run read, and that is what
     * the extra reads below are for. An incremental scan sees only what changed, so correcting
     * one file of a fifteen-track album shows this method a single year — enough to contradict
     * the stored one, never enough to decide. When the files it saw DO contradict the stored
     * year, it reads the rest of the container's files before committing; when they agree with
     * it, there is nothing to decide and nothing is read. So the common rescan costs no I/O at
     * all, and the correcting one costs the album it corrects.
     *
     * WHICH LEAVES ONE CASE AN ORDINARY SCAN CANNOT SEE: a discrepancy that ALREADY exists. A row
     * created from tags that have since been corrected disagrees with every one of its files, and
     * no file has changed since — so nothing is read, nothing contradicts anything, and the wrong
     * year survives every rescan. Measured on the dev library: *Check Your Head* stored 1982 while
     * all fifteen files said 1992. The cure is `app:update --reread`, which needs nothing from
     * this method: dropping the fast path hands it every file, so coverage is complete and the
     * ordinary rule decides.
     *
     * A NULL YEAR IS A VALUE, both ways round: tags that no longer carry a year clear it, because
     * the tags are the source of truth and a stale year nobody can remove is the bug this fixes
     * pointing the other way. And a file with no year is a vote like any other, so one untagged
     * file among dated ones is a disagreement — the "Files with no year" audit check names it.
     *
     * A CONTAINER THIS SCAN CREATED HAS NO STORED YEAR TO KEEP. Its row carries the year of
     * whichever file created it (`collection()`), which is a fact only when every file agrees;
     * where they disagree, keeping it would date the record by directory order, forever, since the
     * rule above then protects it. So a new container whose files disagree — on two years, or on
     * a year and none — ends with no year at all, and one whose files agree keeps theirs. Every
     * one of its files was read this run (a track is filed under a container only by being read),
     * so nothing else needs reading to know. Not counted as a correction: the row was born inside
     * this transaction, and nobody has seen the year it loses. Fixing the odd file out later is an
     * ordinary correction — that file contradicts the NULL, the rest are read, and they agree.
     *
     * @param  string  $root  the area root, for turning a stored relative path back into a file
     * @param  array<string, array<string, int|null>>  $seen  [collection id => [path => year]]
     * @param  array<string, string|null>  $formerContainers  the area's containers before the
     *                                                        walk, keyed by id (values unused here)
     * @return int existing containers whose year changed
     */
    private function syncCollectionYears(string $root, array $seen, array $formerContainers): int
    {
        $corrected = 0;

        // One query for every container the walk touched rather than a find() per id: a first
        // scan touches all of them, and 900-odd point lookups to establish that nothing needs
        // correcting is a cost the steady-state case should not pay either.
        $collections = MediaCollection::query()->findMany(array_keys($seen));

        foreach ($collections as $collection) {
            $years = $seen[$collection->getKey()] ?? [];
            $candidate = $this->unanimousYear($years);

            // Created by this walk: the unanimous year, or none. `array_key_exists` rather than
            // `isset`, because an album with no album artist and every book has a NULL owner.
            if (! array_key_exists($collection->getKey(), $formerContainers)) {
                $decided = $candidate === false ? null : $candidate;

                if ($decided !== $collection->year) {
                    $collection->update(['year' => $decided]);
                }

                continue;
            }

            // The files we read disagree among themselves, or they already say what the row
            // says. Either way there is nothing to decide and no reason to read anything.
            if ($candidate === false || $candidate === $collection->year) {
                continue;
            }

            $unseen = Track::query()
                ->where('collection_id', $collection->getKey())
                ->whereNotIn('path', array_keys($years))
                ->pluck('path');

            foreach ($unseen as $path) {
                try {
                    $years[$path] = $this->reader->read(rtrim($root, '/').'/'.$path)->year;
                } catch (\Throwable $e) {
                    // A file we cannot read is a file that cannot vote, and one silent voice is
                    // enough to make unanimity a guess — so the container is left alone. Logged
                    // rather than counted as a scan error: nothing about the TRACK failed here.
                    Log::channel('library')->warning("scan: year check skipped {$path} — {$e->getMessage()}");
                    $years = [];

                    break;
                }
            }

            $agreed = $this->unanimousYear($years);

            if ($agreed === false || $agreed === $collection->year) {
                continue;
            }

            $collection->update(['year' => $agreed]);
            $corrected++;
        }

        return $corrected;
    }

    /**
     * The one year a set of files agrees on, or `false` where they do not.
     *
     * `false` for "no agreement" rather than null, because NULL is itself an answer — a
     * container whose files carry no year at all agrees on having none.
     *
     * @param  array<string, int|null>  $years
     */
    private function unanimousYear(array $years): int|null|false
    {
        if ($years === []) {
            return false;
        }

        $distinct = array_unique($years, SORT_REGULAR);

        return count($distinct) === 1 ? reset($distinct) : false;
    }

    /**
     * firstOrCreate a collection, keyed on (type, name, owner) — the same tuple
     * the DB dedup index enforces.
     *
     * `year` is written HERE only on creation, and only provisionally, because a single file is
     * the wrong voice to date a release with: the file being read is whichever one the walk
     * reached first, so letting it decide would make an album's year depend on directory order
     * and let one typo re-date a record. It is the right year whenever the container's files
     * agree, which is nearly always; {@see syncCollectionYears} asks the whole container after the
     * diff, clears it from a new container whose files turn out to disagree, and keeps it current
     * from then on.
     *
     * @param  array{album_artist_id?: ?string}  $owner  empty for an audiobook, which has no
     *                                                   owner column — its author is per chapter
     */
    private function collection(CollectionType $type, ?string $name, array $owner, ?int $year): ?MediaCollection
    {
        // Cut to the column like a taxonomy name, so the dedup lookup and the INSERT agree.
        $name = $this->fit($name !== null ? trim($name) : null, self::NAME_WIDTH, folded: true) ?? '';
        if ($name === '') {
            return null;
        }

        $collection = MediaCollection::firstOrCreate(
            [
                'type' => $type,
                'name' => $name,
                'album_artist_id' => $owner['album_artist_id'] ?? null,
            ],
            ['year' => $year],
        );

        // An album's name is deduped case-insensitively too, so a re-cased album title is
        // invisible here for exactly the reason it was invisible for an artist — see
        // adoptSpelling. Renaming in place cannot collide: any row the new spelling could clash
        // with is the row the lookup just returned.
        $this->adoptSpelling($collection, $name);

        return $collection;
    }

    /**
     * Choose which unclaimed same-hash row an incoming new path is a rename of.
     * One candidate is unambiguous. Several means duplicate audio moved this scan
     * — prefer a match on parent directory, then filename; failing both, pick any
     * (the audio is identical, so an id swap between clones is invisible unless a
     * playlist pinned one specifically — data-model.md's accepted "known limit").
     *
     * @param  Collection<int, Track>  $candidates
     */
    private function pickRenameCandidate(Collection $candidates, string $path): ?Track
    {
        if ($candidates->isEmpty()) {
            return null;
        }

        if ($candidates->count() === 1) {
            return $candidates->first();
        }

        $dir = basename(dirname($path));
        $base = pathinfo($path, PATHINFO_BASENAME);

        return $candidates->first(fn (Track $t) => basename(dirname($t->path)) === $dir)
            ?? $candidates->first(fn (Track $t) => pathinfo($t->path, PATHINFO_BASENAME) === $base)
            ?? $candidates->first();
    }

    /**
     * Before hard-deleting an orphaned track, repoint its playlist entries, plays and
     * star ratings to a surviving clone (another row with the same audio) so a curated
     * playlist — or a listener's verdict — survives culling one of two identical files.
     * With no clone, the FK `cascade` drops them when the row is deleted (data-model.md
     * → "Foreign keys").
     *
     * Ratings are one row per listener per track (a unique index), so a listener who
     * already rated the survivor keeps the stars they gave THAT row and the orphan's are
     * dropped: the survivor is the copy they will meet from now on.
     *
     * An audiobook BOOKMARK follows only to a clone in the SAME BOOK. A bookmark is a place in one
     * book (its `collection_id` is half its key), so a clone of the chapter filed under another
     * book is somewhere else entirely — resuming there would land the reader in the wrong story,
     * and the cascade is the honest answer. That is also why a clone in the row's own collection
     * is preferred when there are several: every other relink is indifferent to which copy
     * survives, and the bookmark is not. Through the base query, so the bookmark's `updated_at`
     * (when its reader was last in the book) does not move — the same rule
     * relinkEmptiedCollections follows.
     */
    private function relinkThenDelete(Track $row): void
    {
        $survivor = Track::query()
            ->where('content_hash', $row->content_hash)
            ->whereKeyNot($row->getKey())
            ->when($row->collection_id !== null, fn ($query) => $query
                ->orderByRaw('case when collection_id = ? then 0 else 1 end', [$row->collection_id]))
            ->first();

        if ($survivor !== null) {
            PlaylistTrack::query()->where('track_id', $row->getKey())->update(['track_id' => $survivor->getKey()]);
            Play::query()->where('track_id', $row->getKey())->update(['track_id' => $survivor->getKey()]);
            Rating::query()
                ->where('track_id', $row->getKey())
                ->whereIn('user_id', Rating::query()->where('track_id', $survivor->getKey())->select('user_id'))
                ->delete();
            Rating::query()->where('track_id', $row->getKey())->update(['track_id' => $survivor->getKey()]);

            if ($survivor->collection_id !== null) {
                AudiobookBookmark::query()
                    ->where('track_id', $row->getKey())
                    ->where('collection_id', $survivor->collection_id)
                    ->toBase()
                    ->update(['track_id' => $survivor->getKey()]);
            }
        }

        // The row is going, so its cached cover is dead weight — nothing will ever ask
        // for that id again. Safe even when a clone survives: the cache is keyed by
        // ROW id, so the survivor has (or will extract) its own entry.
        $this->covers->forget($row);

        $row->delete();
    }

    /**
     * Hand what hangs off every container this scan EMPTIED — its star ratings, the share links
     * sent for it, the readers' bookmarks in it — to the container its tracks moved to, before
     * the prune deletes it and the FK cascade takes them all.
     *
     * A container is keyed on its type, name and owner (`collection()`), so correcting an ALBUM
     * tag, an album-artist tag or a book title does not rename the row — it files the same
     * tracks under a new one and leaves the old one empty. Track-grain data (plays, playlist
     * entries, track ratings, track shares) follows the track ids, which a same-path re-tag
     * keeps; whatever names the container would be lost with it. For a share that is the worst
     * of the three: the link is already in somebody's chat, and it would stop working with
     * nothing to say why — the guest cannot know the album was renamed, and the sender never
     * sees the link die.
     *
     * Only when the emptied container's surviving tracks ALL went to one container: an album
     * split across two by the re-tag, or one whose files are simply gone, has nowhere obvious to
     * send any of it, and the cascade is the honest answer.
     *
     * Ratings and bookmarks are one per reader per container (a unique index; the bookmark's
     * primary key), so a reader who already has one on the new container keeps THAT one — the
     * same rule relinkThenDelete applies to a track's clone. Shares carry no such rule: a link is
     * a sent thing rather than a reader's state, and two links to one album both keep working.
     * An artist's links follow the same way, from {@see relinkEmptiedArtists}.
     *
     * Written through the base query, so no row's `updated_at` moves: a bookmark's is when its
     * reader was last in the book, which orders what they are in the middle of, and a relink is
     * nobody's visit or edit.
     *
     * @param  array<string, string|null>  $formerCollection  track id => its container before this scan
     */
    private function relinkEmptiedCollections(TrackType $type, array $formerCollection): void
    {
        $emptied = MediaCollection::query()
            ->where('type', $type->collectionType())
            ->whereDoesntHave('tracks')
            ->where(fn ($referenced) => $referenced
                ->whereIn('id', Rating::query()->whereNotNull('collection_id')->select('collection_id'))
                ->orWhereIn('id', Share::query()->whereNotNull('collection_id')->select('collection_id'))
                ->orWhereIn('id', AudiobookBookmark::query()->select('collection_id')))
            ->pluck('id');

        foreach ($emptied as $from) {
            $moved = array_keys(array_filter($formerCollection, fn (?string $was): bool => $was === $from));
            $targets = Track::query()->whereKey($moved)->whereNotNull('collection_id')->distinct()->pluck('collection_id');

            if ($targets->count() !== 1) {
                continue;
            }

            $to = $targets->first();

            foreach ([Rating::class, AudiobookBookmark::class] as $perReader) {
                $perReader::query()
                    ->where('collection_id', $from)
                    ->whereIn('user_id', $perReader::query()->where('collection_id', $to)->select('user_id'))
                    ->delete();
                $perReader::query()->where('collection_id', $from)->toBase()->update(['collection_id' => $to]);
            }

            Share::query()->where('collection_id', $from)->toBase()->update(['collection_id' => $to]);
        }
    }

    /**
     * Hand the share links sent for every artist this scan EMPTIED, and the mix rules naming it, to
     * the one artist its credits moved to, before the prune deletes it — the artist counterpart of
     * {@see relinkEmptiedCollections}, and for the same reason: the link is already in somebody's
     * chat, and it would stop working with nothing to say why. A mix rule has no foreign key to
     * cascade (`mixes.rules` is JSON), so left alone it would keep the dead id and quietly match
     * nothing: the mix, and every link to it, loses that artist's songs.
     *
     * An artist is keyed on its name, so correcting a performer or album-artist tag by more than
     * a change of case (which {@see adoptSpelling} handles in place) does not rename the row — it
     * credits the same tracks to a new one, leaves the old one credited with nothing, and the
     * prune deletes it.
     *
     * "EMPTIED" IS ArtistCredits' QUESTION: an artist credited with no track by either arm. Asked
     * before the prune, while the containers the re-tag emptied still stand — they hold no tracks,
     * so the relation already reads nothing through them, which makes this exactly the set of
     * artists the prune is about to delete.
     *
     * WHERE THE CREDITS WENT IS ASKED PER ARM, and that is the one departure from the union. A
     * re-tag moves the two arms independently: a performer credit follows the file's performer
     * tag, an album-artist credit follows the record's owner — a new album-artist tag files the
     * record under a new container keyed on the new owner (`collection()`). Asking instead
     * which artists the old tracks are credited to NOW, through the union, would count every
     * performer on a compilation as somewhere its owner's link might have meant, so a corrected
     * "Various Artists" could never relink — nor could a "feat." row, whose track still sits on the
     * band's own record. So each track that credited the artist as its performer contributes its
     * performer now, each track that credited it through its container contributes the owner of
     * the container it sits in now, and the links move only when that comes to exactly ONE artist.
     * The pre-scan side is read from snapshots rather than from ArtistCredits because the walk has
     * already rewritten the tables it reads; the two arms are its two arms.
     *
     * An artist split across two names by the re-tag, or one whose files are simply gone, has
     * nowhere obvious to send its links, and the cascade is the honest answer — the rule
     * relinkEmptiedCollections follows. A track that lost the tag outright (no performer, no
     * album) contributes nothing, as there.
     *
     * No per-reader rule: two links to one artist both keep working, and a mix already naming the
     * new artist names it once ({@see relinkMixRule}). Nothing it writes moves an `updated_at` — a
     * relink is nobody's edit.
     *
     * @param  array<string, string|null>  $formerArtist  track id => its performer before this scan
     * @param  array<string, string|null>  $formerCollection  track id => its container before this scan
     * @param  array<string, string|null>  $formerContainers  container id => its owner before this scan
     */
    private function relinkEmptiedArtists(array $formerArtist, array $formerCollection, array $formerContainers): void
    {
        $emptied = Share::query()
            ->whereNotNull('artist_id')
            ->whereNotIn('artist_id', ArtistCredits::artistIds())
            ->distinct()
            ->pluck('artist_id')
            ->merge(Artist::query()
                ->whereKey($this->mixRuleIds(MixRule::Artists))
                ->whereNotIn('id', ArtistCredits::artistIds())
                ->pluck('id'))
            ->unique();

        foreach ($emptied as $from) {
            $performed = array_keys(array_filter($formerArtist, fn (?string $was): bool => $was === $from));
            $owned = array_keys(array_filter(
                $formerCollection,
                fn (?string $was): bool => $was !== null && ($formerContainers[$was] ?? null) === $from,
            ));

            $targets = Track::query()
                ->whereKey($performed)
                ->whereNotNull('artist_id')
                ->distinct()
                ->pluck('artist_id')
                ->merge(MediaCollection::query()
                    ->whereIn('id', Track::query()->whereKey($owned)->select('collection_id'))
                    ->whereNotNull('album_artist_id')
                    ->distinct()
                    ->pluck('album_artist_id'))
                ->unique();

            if ($targets->count() !== 1) {
                continue;
            }

            Share::query()->where('artist_id', $from)->toBase()->update(['artist_id' => $targets->first()]);
            $this->relinkMixRule(MixRule::Artists, $from, $targets->first());
        }
    }

    /**
     * Point every mix rule naming a genre this scan EMPTIED at the one genre its tracks moved to,
     * before the prune deletes it — {@see relinkEmptiedArtists}' rule for the other list a mix
     * keeps. A genre is keyed on its name like an artist, so correcting a genre tag by more than a
     * change of case files the tracks under a new row and the prune deletes the old one, and a
     * mix of "Postrock" would stop matching the songs it was made for once they read "Post-Rock".
     *
     * Only when the emptied genre's tracks ALL went to one genre: split across two, or gone, there
     * is no genre the rule obviously meant, and it keeps the dead id — which matches nothing, and
     * which the edit form leaves out (docs/mixes.md → "The rules"). No share names a genre, so mix
     * rules are all there is to move.
     *
     * @param  array<string, string|null>  $formerGenre  track id => its genre before this scan
     */
    private function relinkEmptiedGenres(array $formerGenre): void
    {
        $emptied = Genre::query()
            ->whereKey($this->mixRuleIds(MixRule::Genres))
            ->whereDoesntHave('tracks')
            ->pluck('id');

        foreach ($emptied as $from) {
            $moved = array_keys(array_filter($formerGenre, fn (?string $was): bool => $was === $from));
            $targets = Track::query()->whereKey($moved)->whereNotNull('genre_id')->distinct()->pluck('genre_id');

            if ($targets->count() === 1) {
                $this->relinkMixRule(MixRule::Genres, $from, $targets->first());
            }
        }
    }

    /**
     * Every id any mix names in one list rule, so the relinks can ask which of them a scan emptied.
     *
     * Read in PHP rather than with a JSON operator, because `json` columns answer containment
     * differently on Postgres and sqlite, and a reader keeps a handful of mixes — the whole table is
     * a few rows, read once per scan of the music area.
     *
     * @return list<string>
     */
    private function mixRuleIds(MixRule $rule): array
    {
        return Mix::query()
            ->pluck('rules')
            ->flatMap(fn (array $rules): array => (array) ($rules[$rule->value] ?? []))
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Replace `$from` with `$to` in one list rule of every mix that names it.
     *
     * In place, so the order the owner chose is kept, and DEDUPLICATED, so a mix that already named
     * the artist a rename folded into names it once — the list is an either-of, and a repeat would
     * only be refused by the next save's `distinct`. Saved with timestamps off, through the model so
     * the `array` cast writes the JSON: a relink is nobody's edit, and `updated_at` is when the
     * OWNER last changed the mix. The share space's cache needs no help either way — it keys on the
     * rules themselves ({@see MixTracks::cachedFor}).
     */
    private function relinkMixRule(MixRule $rule, string $from, string $to): void
    {
        foreach (Mix::query()->get(['id', 'rules']) as $mix) {
            $ids = (array) ($mix->rules[$rule->value] ?? []);

            if (! in_array($from, $ids, true)) {
                continue;
            }

            $mix->rules = [
                ...$mix->rules,
                $rule->value => array_values(array_unique(array_map(fn (string $id): string => $id === $from ? $to : $id, $ids))),
            ];
            $mix->timestamps = false;
            $mix->save();
        }
    }

    /**
     * Delete taxonomy/collections the diff left with no referrers. A diff (unlike
     * truncate) leaves these behind, and a browse list full of zero-track artists
     * is bad UX (data-model.md → "Foreign keys"). Order matters: empty collections first,
     * then the contributors they referenced — a `restrict` FK would otherwise
     * block deleting a still-referenced artist.
     */
    private function pruneOrphans(TrackType $type): void
    {
        MediaCollection::query()
            ->where('type', $type->collectionType())
            ->whereDoesntHave('tracks')
            ->delete();

        switch ($type) {
            case TrackType::Music:
                Genre::query()->whereDoesntHave('tracks')->delete();
                // An artist is reachable as a performer (tracks) AND as an
                // album-artist (collections) — both must be empty to prune.
                Artist::query()->whereDoesntHave('tracks')->whereDoesntHave('albums')->delete();
                break;

            case TrackType::Audiobook:
                // Both are reachable only through tracks now that the author sits on the
                // chapter, so the two read identically — an author with no chapter left
                // anywhere is an orphan, even if a book they contributed to survives.
                Narrator::query()->whereDoesntHave('tracks')->delete();
                Author::query()->whereDoesntHave('tracks')->delete();
                break;
        }
    }

    /**
     * Record each container's cover image, and return how many rows changed.
     *
     * This is the scan step that exists so a page render never has to touch the
     * filesystem: `collections.cover_path` holds the area-relative path of the
     * directory image, resolved by the one implementation the request side also uses
     * (CoverService::directoryImage — candidate names in configured order, matched
     * case-insensitively, then a lone unrecognised image). Nothing is extracted or
     * written; the column holds a filename, so the cost is one directory read per
     * album rather than 12060 image decodes.
     *
     * The directory comes from each container's FIRST track by `(disc, track, name)`,
     * which is deliberately the same rule CoverService applies when it has to resolve
     * live: a multi-disc set whose discs sit in subdirectories then resolves to disc
     * 1's, where a ripper puts the album art. One query gets every container plus that
     * path — a correlated subselect, not a query per row — so the whole step costs one
     * SELECT and one directory read per container (923 of each on the live collection),
     * against the 12060 files the scan has already stat'ed by this point.
     *
     * Only rows whose value actually CHANGED are written, so a steady-state rescan of
     * a 923-album collection issues no UPDATEs at all — matching the fast-path
     * philosophy of pass 1.
     */
    private function syncCollectionCovers(TrackType $type): int
    {
        $containers = MediaCollection::query()
            ->where('type', $type->collectionType())
            ->select(['id', 'cover_path'])
            ->addSelect(['sample_path' => Track::query()
                ->select('path')
                ->whereColumn('tracks.collection_id', 'collections.id')
                ->orderBy('disc')
                ->orderBy('track')
                ->orderBy('name')
                ->limit(1),
            ])
            ->get();

        $root = $this->areaRoot($type);
        $seen = []; // absolute directory → resolved image path (or null), per scan
        $changed = 0;

        foreach ($containers as $container) {
            $resolved = null;

            if ($container->sample_path !== null) {
                $absolute = Track::absolutePathFor($container->sample_path, $type);
                $directory = dirname($absolute);

                // Memoised because two containers CAN share a directory — a folder
                // holding tracks tagged with two different album names, which is what a
                // mis-tagged compilation looks like on disk. `array_key_exists` rather
                // than `??=`, since "no image here" memoises as NULL and `??=` would
                // read that directory again for the second album.
                if (! array_key_exists($directory, $seen)) {
                    $seen[$directory] = $this->covers->directoryImage($absolute);
                }

                // Stored area-relative, like every other path here, so moving the
                // collection to another root doesn't invalidate the column.
                $resolved = $seen[$directory] === null
                    ? null
                    : $this->relativePath($root, $seen[$directory]);

                // An image whose path cannot be stored (not UTF-8, or longer than the column) is
                // recorded as no image rather than failing the area's transaction — the same
                // per-file rule the tracks get. The cover route still finds embedded art.
                $unstorable = $resolved === null ? null : $this->unstorablePath($resolved);
                if ($unstorable !== null) {
                    Log::channel('library')->warning('scan: cover image not recorded for '.mb_scrub($directory, 'UTF-8')." — {$unstorable}");
                    $resolved = null;
                }
            }

            if ($container->cover_path !== $resolved) {
                $container->update(['cover_path' => $resolved]);
                $changed++;

                // The album's art is a different file now (or gone), so every scaled
                // copy cached under its id is stale — including the mtime variants no
                // key will ever match again. The next request rebuilds exactly one.
                $this->covers->forgetAlbum($container);
            }
        }

        return $changed;
    }

    /** The configured, trailing-slash-trimmed root of an area — the prefix a stored path hangs off. */
    private function areaRoot(TrackType $type): string
    {
        return rtrim(trim((string) config('mixtape.library.paths.'.$type->libraryPathKey())), '/');
    }

    /** Forward a milestone line to the optional progress callback — a no-op when the caller (e.g. a test) passed none. */
    private function announce(?Closure $progress, string $line): void
    {
        if ($progress !== null) {
            $progress($line);
        }
    }
}
