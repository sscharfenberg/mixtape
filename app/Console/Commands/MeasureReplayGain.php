<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesLibraryAreas;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * `app:replaygain` — measure the library's loudness with rsgain and write it INTO THE FILES.
 *
 * The player levels each track by its ReplayGain tags (docs/player.md → "ReplayGain"); this is
 * what puts them there. rsgain's easy mode does the measuring: every folder is one album, each
 * file gets a track gain and peak and the folder's album gain and peak, at the ReplayGain 2.0
 * reference of −18 LUFS — the one the player shifts from, so a preset with another target would
 * make every track play at the wrong level.
 *
 * INTO THE FILES rather than into the database, so the measurement survives what the database
 * does not (it is rebuilt from the files by `app:update`), travels with a file copied onto a
 * phone, and is read by any other player the collection is ever opened in.
 *
 * WHAT THIS COSTS, and why it runs weekly rather than nightly:
 *
 *   - IT REWRITES FILES IN PLACE, so their mtimes change. That is required, not merely
 *     tolerated: the scanner's fast path and `mt sync` both key on size + mtime, and a tag that
 *     fits the ID3 padding leaves the size alone — with the mtime restored, neither would notice
 *     the file had changed. The next `app:update` reads the tags in, keeping every track's id.
 *   - `-S` SKIPS WHAT IS MEASURED, so a steady-state run decodes only what arrived that week. It
 *     checks per FOLDER: one new file in an album re-measures the whole album, because its album
 *     gain has changed — and every file in that folder is rewritten again.
 *   - THE FIRST RUN DECODES EVERYTHING and rewrites the whole collection (13,000 files, 100 GB:
 *     17 minutes on eight cores at six threads). It is run by hand, after a verified restore and a
 *     trial against a scratch copy (`--path`), never left to the timer
 *     (docs/self-hosting/commands.md → "Measuring ReplayGain").
 *
 * The command itself never edits a tag; rsgain does, and this narrates and reports. A run that
 * fails exits non-zero so the unit's failure reporter fires.
 */
class MeasureReplayGain extends Command
{
    use ResolvesLibraryAreas;

    protected $signature = 'app:replaygain
                            {--area=* : Limit to one or more areas (music, audiobooks). Default: all}
                            {--path= : Measure this directory instead of the library — a scratch copy, for a trial run}
                            {--threads=2 : How many folders rsgain measures at once (1–16)}';

    protected $description = 'Write ReplayGain tags into the library\'s files with rsgain (album gain per folder; measured folders are skipped)';

    /** Exit status of a command the shell could not find — rsgain is not installed. */
    private const NOT_FOUND = 127;

    /**
     * Measure each target in turn, stopping at the first failure.
     *
     * One rsgain run per area rather than one over everything, so the narration says which area
     * failed and a failure in one leaves the next unmeasured rather than half-measured. rsgain's
     * progress bar is for a person watching (`-v`); the timer's journal gets `-q`, where a
     * bar redrawn on every file would be thousands of lines of carriage returns.
     */
    public function handle(): int
    {
        $threads = filter_var($this->option('threads'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 16]]);
        if ($threads === false) {
            $this->error('--threads must be a whole number from 1 to 16.');

            return self::INVALID;
        }

        $targets = $this->targets();
        if ($targets === null) {
            return self::INVALID;
        }

        foreach ($targets as $label => $directory) {
            $this->narrate("Measuring ReplayGain in {$label} ({$directory}).");

            $command = ['rsgain', 'easy', '-S', '-m', (string) $threads];
            if (! $this->output->isVerbose()) {
                $command[] = '-q';
            }
            $command[] = $directory;

            $result = Process::timeout(0)->run($command, function (string $type, string $output): void {
                $this->output->write($output);
            });

            if ($result->exitCode() === self::NOT_FOUND) {
                return $this->reportFailure('rsgain is not installed or not on PATH (Debian: apt install rsgain).');
            }

            if (! $result->successful()) {
                return $this->reportFailure(sprintf(
                    'rsgain failed in %s (exit %d): %s',
                    $label,
                    $result->exitCode() ?? -1,
                    trim($result->errorOutput()) ?: 'no error output'
                ));
            }
        }

        $this->narrate($this->option('path') !== null
            ? 'ReplayGain written into the trial copy. Check it before measuring the library.'
            : 'ReplayGain written. The next app:update reads it into the library.');

        return self::SUCCESS;
    }

    /**
     * What to measure, keyed by what to call it: the `--path` directory alone, or each requested
     * area's configured root. Null, with the reason printed, when a target is missing — a run
     * against a path that is not there must not report success, and an unconfigured area is a
     * mistake rather than something to skip.
     *
     * @return array<string, string>|null
     */
    private function targets(): ?array
    {
        $path = $this->option('path');

        if ($path !== null) {
            if (! is_dir($path)) {
                $this->error("No directory at {$path}.");

                return null;
            }

            return ['the trial copy' => rtrim($path, '/')];
        }

        $areas = $this->resolveAreas();
        if ($areas === null) {
            return null;
        }

        $targets = [];
        foreach ($areas as $area) {
            $root = (string) config('mixtape.library.paths.'.$area->libraryPathKey());

            if ($root === '' || ! is_dir($root)) {
                $this->error("The {$area->libraryPathKey()} area has no directory (MIXTAPE_".strtoupper($area->libraryPathKey()).'_PATH).');

                return null;
            }

            $targets[$area->libraryPathKey()] = rtrim($root, '/');
        }

        return $targets;
    }

    /**
     * Report a failed run to the console and the `library` log, and answer FAILURE — the log too,
     * because under the timer the console is a journal nobody reads until the reporter fires.
     */
    private function reportFailure(string $message): int
    {
        $this->error($message);
        Log::channel('library')->error($message);

        return self::FAILURE;
    }
}
