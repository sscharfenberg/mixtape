<?php

namespace App\Services\Library;

use App\Enums\TrackType;

/**
 * Mutable per-area tally the scanner fills in as it reconciles one area against
 * the database. The four outcomes are mutually exclusive per file:
 *
 *  - inserted  — genuinely new audio (new id)
 *  - updated   — same path, changed bytes (a re-tag) → id kept
 *  - renamed   — new path, matched an existing row by content hash → id kept
 *  - deleted   — a row whose file vanished (relink-then-cascade, then removed)
 *
 * `errors` counts files skipped because they could not be read, or because their
 * path cannot be stored — non-fatal, so one bad file never aborts the run.
 */
final class ScanResult
{
    public int $discovered = 0;

    public int $inserted = 0;

    public int $updated = 0;

    public int $renamed = 0;

    public int $deleted = 0;

    /**
     * Containers whose recorded cover path CHANGED this scan (a new directory image, a
     * renamed one, or one that has gone). Reported separately from `updated` because
     * it counts collections, not tracks — and because a steady-state rescan is
     * expected to report 0 here, which is the cheap signal that the step is doing
     * nothing when nothing moved.
     */
    public int $covers = 0;

    /**
     * Cached cover JPEGs dropped because the file behind them was re-tagged or removed
     * — the invalidation the cache key cannot do itself (CoverService::forget explains
     * why a re-tag keeps the key). Counted separately from `covers` above: that one is
     * about which file an album POINTS at, this one about bytes thrown away.
     */
    public int $coversForgotten = 0;

    /**
     * Files re-read under `--reread` whose bytes were what they already were.
     *
     * Counted apart from `updated` because nothing about them CHANGED — the run chose to read
     * them again, which is how a value with nowhere to be written (the year, before it had a
     * column) or a column added after the fact gets filled in. A summary claiming 12,000 files
     * changed when none did would be a lie in the one place an operator looks.
     */
    public int $reread = 0;

    /**
     * Containers whose `year` was corrected from their files' tags this scan — see
     * LibraryScanService::syncCollectionYears for the unanimity rule that governs it.
     *
     * Counted like `covers`, and reported separately from `updated` for the same two reasons: it
     * counts collections rather than tracks, and a steady-state rescan is expected to report 0,
     * which is the cheap signal that the step does nothing when nothing moved.
     */
    public int $years = 0;

    public int $errors = 0;

    /**
     * Per-file skip detail (path + getID3's reason), so the command can log and
     * e-mail exactly what was skipped and why — never a silent drop.
     *
     * @var array<int, array{path: string, reason: string}>
     */
    public array $skipped = [];

    /**
     * Set when the empty-directory guard tripped: the area's configured
     * directory yielded zero files while the DB still had `protectedRows` rows,
     * so the destructive diff was skipped (likely a dropped mount). The command
     * escalates this to an alert + non-zero exit.
     */
    public bool $skippedEmpty = false;

    public int $protectedRows = 0;

    /**
     * Rows whose file has gone that the MASS-DELETE GUARD kept this scan — 0 when it did not trip.
     *
     * Set when more of the area vanished than one scan may delete on its own
     * (LibraryScanService::MASS_DELETE_MIN_ROWS): every such row stays, with its plays, playlist
     * entries, ratings, shares and bookmarks, while the rest of the diff is applied. The command
     * escalates it like an empty area — an alert and a non-zero exit — because the likeliest
     * cause is a folder under the area that is a mount or a symlink and was not there.
     */
    public int $withheldDeletions = 0;

    /** The area's row count when the mass-delete guard tripped — the "of N" the alert reports `withheldDeletions` against. */
    public int $areaRows = 0;

    /** One result per area; the scanner mutates the counters above in place as it reconciles (so they aren't readonly). */
    public function __construct(public readonly TrackType $type) {}
}
