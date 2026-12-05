<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesLibraryAreas;
use App\Mail\LibraryAreasEmpty;
use App\Mail\LibraryDeletionsWithheld;
use App\Mail\LibraryScanFailed;
use App\Mail\LibraryScanSkipped;
use App\Services\Library\LibraryCleanupService;
use App\Services\Library\LibraryScanService;
use App\Services\Library\ScanResult;
use App\Services\Media\CoverService;
use Illuminate\Console\Command;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * `app:update` — scan the media library into the database.
 *
 * Deliberately thin: it only orchestrates + narrates (the "starting scan …
 * found X files …" lines to both console and the `library` log channel) and owns
 * the failure path (log critical + e-mail the configured address + exit
 * non-zero). All the domain logic lives in the services:
 *   1. LibraryCleanupService — delete OS/Samba junk from the shares, and
 *      CoverService::pruneCache — drop cached covers nothing can reach.
 *   2. LibraryScanService     — the content-hash diff (insert/update/rename/
 *      delete + orphan prune), keeping stable ids across renames and re-tags.
 */
class UpdateLibrary extends Command
{
    use ResolvesLibraryAreas;

    protected $signature = 'app:update
                            {--area=* : Limit to one or more areas (music, audiobooks). Default: all}
                            {--skip-cleanup : Skip the junk-file cleanup step}
                            {--reread : Re-read every file\'s tags, ignoring the unchanged-file fast path (slow)}
                            {--allow-mass-delete : Delete the rows of missing files however many there are (lifts the empty-area and mass-delete guards)}';

    protected $description = 'Scan the media library into the database (cleanup, then a content-hash diff)';

    /**
     * Run one scan: resolve areas, optionally clean, then run the content-hash diff
     * and narrate the totals. Skipped (unreadable) files and guard-tripped areas —
     * found empty, or missing more files than one scan deletes — are reported by
     * e-mail + log but don't abort; a guard-tripped area still exits non-zero so it's
     * noticed. Any thrown error is the fatal path: log critical, e-mail the alert,
     * and return FAILURE so a broken nightly scan is never silent.
     */
    public function handle(LibraryCleanupService $cleanup, LibraryScanService $scanner, CoverService $covers): int
    {
        $areas = $this->resolveAreas();
        if ($areas === null) {
            return self::INVALID;
        }

        $startedAt = microtime(true);
        $this->narrate('Library scan started ('.$this->describeScope($areas).').');

        try {
            if (! $this->option('skip-cleanup')) {
                $removed = $cleanup->clean($areas);
                $this->narrate("Cleanup removed {$removed} junk file(s).");

                // Before the scan, deliberately: this sweep only removes entries whose
                // id has ALREADY left the database, and the scan drops its own as it
                // deletes and re-tags rows. Running it first therefore clears the
                // backlog without racing what is about to happen.
                $cache = $covers->pruneCache();
                if ($cache['removed'] > 0) {
                    $this->narrate("Cleanup dropped {$cache['removed']} stale cover cache entr(y|ies).");
                }
                // Refusals are the permission case (CoverService::cacheIsWritable) and get
                // said out loud, not just logged: a silently un-invalidatable cache serves
                // stale artwork indefinitely, and the scan's own "0 invalidated" cannot
                // distinguish that from a clean run.
                if ($cache['refused'] > 0) {
                    $this->narrate(
                        "Could not delete {$cache['refused']} stale cover cache entr(y|ies) — "
                        .'check the library log; artisan is probably not running as the cache owner.'
                    );
                }
            }

            /*
             * `--reread` drops the unchanged-file fast path, so every file's tags are read again and
             * everything derived from them is rebuilt. Three real cases need it, none of which an
             * ordinary scan can see: a tagger that PRESERVES mtimes (ID3v2 padding absorbs the edit
             * without moving the size either, so the file looks untouched in both fields); a value
             * that was read but had nowhere to be written, as the year was before `tracks.year`
             * existed; and a column added afterwards, NULL until its file is read again.
             *
             * Off by default because it is the difference between stat-ing the library and reading
             * it: the content hash is taken over the audio stream, so re-reading tags means reading
             * every byte of every file. A routine scan of 12,000 files takes under a second.
             */
            $reread = (bool) $this->option('reread');

            if ($reread) {
                $this->narrate('Re-reading every file, ignoring the unchanged-file fast path (slow).');
            }

            /*
             * `--allow-mass-delete` is for a removal that is MEANT: an area emptied on purpose, or more
             * of one deleted than the mass-delete guard lets a scan act on alone
             * (LibraryScanService::MASS_DELETE_MIN_ROWS). Said out loud, because a run that may
             * delete thousands of rows should not look like any other.
             */
            $allowMassDelete = (bool) $this->option('allow-mass-delete');

            if ($allowMassDelete) {
                $this->narrate('Deletion guards lifted: the rows of every missing file are deleted, however many.');
            }

            $summary = $scanner->scan($areas, fn (string $line) => $this->narrate('  '.$line), $reread, $allowMassDelete);

            $this->narrate(sprintf(
                'Library scan finished in %s — %d new, %d changed, %d re-read, %d moved, %d removed, '
                    .'%d skipped, %d cover(s) recorded, %d cached cover(s) invalidated, %d year(s) corrected.',
                $this->elapsed($startedAt),
                $summary->inserted(),
                $summary->updated(),
                // Untouched files read again under --reread. Apart from `changed`, because nothing
                // about them changed: this number is the work done, not the difference found.
                $summary->reread(),
                $summary->renamed(),
                $summary->deleted(),
                $summary->errors(),
                // Album covers whose recorded path changed. Reported because it is the
                // only way to see that step ran: on the scan right after the
                // cover_path migration it jumps to roughly the album count, and on
                // every steady-state scan afterwards it should read 0.
                $summary->covers(),
                // Cached JPEGs thrown away because their source was re-tagged or
                // deleted. Non-zero here is the visible half of a re-tag: it says the
                // next request will re-extract rather than serve the old artwork.
                $summary->coversForgotten(),
                // Albums and books whose stored year no longer matched what every one of
                // their files says. Reported because a corrected year is otherwise
                // invisible — it changes a number on a page nobody was looking at.
                $summary->years(),
            ));

            // Skipped (unreadable) files are non-fatal, but never silent: e-mail a
            // summary with each file + getID3's reason so they can be fixed.
            $skipped = array_merge(...array_map(fn (ScanResult $r) => $r->skipped, array_values($summary->results)));
            if ($skipped !== []) {
                $this->reportSkipped($skipped);
            }

            // A guard that tripped is not a crash — the data was protected — but it needs
            // attention, so alert + exit non-zero. Both guards are checked, since one run can
            // trip each in a different area and each has its own mail.
            $status = self::SUCCESS;

            $emptyAreas = array_filter($summary->results, fn (ScanResult $r) => $r->skippedEmpty);
            if ($emptyAreas !== []) {
                $status = $this->reportEmptyAreas($emptyAreas);
            }

            $withheld = array_filter($summary->results, fn (ScanResult $r) => $r->withheldDeletions > 0);
            if ($withheld !== []) {
                $status = $this->reportWithheldDeletions($withheld);
            }

            return $status;
        } catch (Throwable $e) {
            $message = 'Library scan aborted: '.$e->getMessage();
            Log::channel('library')->critical($message, ['exception' => $e]);
            $this->error($message);
            $this->notifyFailure($e);

            return self::FAILURE;
        }
    }

    /** Human-readable run time since $startedAt — `ms` under one second, else `s`. */
    private function elapsed(float $startedAt): string
    {
        $ms = (int) round((microtime(true) - $startedAt) * 1000);

        return $ms < 1000 ? "{$ms} ms" : round($ms / 1000, 1).' s';
    }

    /**
     * Build the fatal-scan alert from the exception — class, file:line, and a
     * bounded stack trace (the mail is plain-text; the untruncated detail stays in
     * the library log) — and hand it to sendAlert(), which owns the actual send and
     * the "no address configured" case.
     */
    private function notifyFailure(Throwable $e): void
    {
        $this->sendAlert(new LibraryScanFailed(
            summary: $e->getMessage(),
            exceptionClass: $e::class,
            location: $e->getFile().':'.$e->getLine(),
            host: gethostname() ?: 'unknown',
            trace: mb_substr($e->getTraceAsString(), 0, 4000),
        ), 'failure');
    }

    /**
     * E-mail an end-of-run summary of skipped (unreadable) files. Non-fatal, so
     * the exit code is unaffected — but the operator is told exactly what and why.
     *
     * @param  array<int, array{path: string, reason: string}>  $skipped
     */
    private function reportSkipped(array $skipped): void
    {
        $total = count($skipped);
        $this->warn("{$total} file(s) skipped as unreadable — logged to the library channel; sending summary.");

        // Cap the e-mailed list; the full set is always in storage/logs/library.log.
        $this->sendAlert(
            new LibraryScanSkipped(array_slice($skipped, 0, 200), $total, gethostname() ?: 'unknown'),
            'skipped-files',
        );
    }

    /**
     * Escalate guard-tripped areas (found empty while the DB has rows): log,
     * e-mail the alert, and return non-zero — without having touched the data.
     *
     * @param  array<string, ScanResult>  $results
     */
    private function reportEmptyAreas(array $results): int
    {
        $areas = array_values(array_map(
            fn (ScanResult $r) => ['area' => $r->type->value, 'rows' => $r->protectedRows],
            $results,
        ));
        $names = implode(', ', array_column($areas, 'area'));

        $message = "Library scan: area(s) [{$names}] found 0 files but still have DB entries — "
            .'pruning was skipped (likely a dropped mount). Data left intact.';
        Log::channel('library')->error($message);
        $this->error($message);

        $this->sendAlert(new LibraryAreasEmpty($areas, gethostname() ?: 'unknown'), 'empty-area');

        return self::FAILURE;
    }

    /**
     * Escalate areas where the mass-delete guard kept the rows of missing files: log, e-mail the
     * alert, and return non-zero. Nothing was deleted in those areas, so the operator's choice is
     * between fixing the mount and re-running with `--allow-mass-delete`.
     *
     * @param  array<string, ScanResult>  $results
     */
    private function reportWithheldDeletions(array $results): int
    {
        $areas = array_values(array_map(
            fn (ScanResult $r) => ['area' => $r->type->value, 'withheld' => $r->withheldDeletions, 'rows' => $r->areaRows],
            $results,
        ));
        $detail = implode(', ', array_map(fn (array $a) => "{$a['area']} {$a['withheld']} of {$a['rows']}", $areas));

        $message = "Library scan: too many rows have no file ({$detail}) — none were deleted "
            .'(likely a missing mount; re-run with --allow-mass-delete if the removal was meant).';
        Log::channel('library')->error($message);
        $this->error($message);

        $this->sendAlert(new LibraryDeletionsWithheld($areas, gethostname() ?: 'unknown'), 'withheld-deletions');

        return self::FAILURE;
    }

    /**
     * Send an alert e-mail to the configured address, if any. The non-zero exit
     * and the log entry happen regardless; this only adds the e-mail on top.
     */
    private function sendAlert(Mailable $mailable, string $kind): void
    {
        $to = config('mixtape.scan.alert_email');
        if (empty($to)) {
            $this->warn("No mixtape.scan.alert_email configured — skipping {$kind} e-mail.");

            return;
        }

        try {
            Mail::to($to)->send($mailable);
            $this->line("Alert e-mail ({$kind}) sent to {$to}.");
        } catch (Throwable $mailError) {
            Log::channel('library')->error("Could not send {$kind} alert e-mail: ".$mailError->getMessage());
            $this->error("Could not send {$kind} alert e-mail: {$mailError->getMessage()}");
        }
    }
}
