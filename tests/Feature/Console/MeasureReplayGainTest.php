<?php

namespace Tests\Feature\Console;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * `app:replaygain` — the wrapper around rsgain that writes ReplayGain into the library's files.
 *
 * WHAT IS WORTH TESTING HERE is what it hands rsgain and when it refuses: rsgain is not installed
 * where this suite runs, and measuring audio is rsgain's own business. So `Process::fake()` stands
 * in for it, and the assertions are about the argv — easy mode, `-S` so a measured folder is not
 * rewritten, the area roots and nothing else — and about every case where the command must not
 * report success. The tags it produces are read by Id3TagReaderTest against real fixture files.
 *
 * The fake's patterns are wrapped in `*`, for the reason DatabaseBackupTest gives: a fake matches
 * Symfony's ESCAPED command line, so `rsgain*` would match nothing and the real binary would run.
 */
class MeasureReplayGainTest extends TestCase
{
    /** Two scratch directories standing in for the music and audiobook roots. */
    private function areas(): array
    {
        $root = storage_path('framework/testing/replaygain-'.uniqid());
        File::ensureDirectoryExists($root.'/music');
        File::ensureDirectoryExists($root.'/audiobooks');
        config()->set('mixtape.library.paths.music', $root.'/music');
        config()->set('mixtape.library.paths.audiobooks', $root.'/audiobooks/');

        return ['music' => $root.'/music', 'audiobooks' => $root.'/audiobooks'];
    }

    public function test_it_measures_every_area_in_easy_mode_skipping_what_is_measured(): void
    {
        $areas = $this->areas();
        Process::fake(['*rsgain*' => Process::result('')]);

        $this->artisan('app:replaygain')->assertExitCode(0);

        Process::assertRanTimes(fn (PendingProcess $process): bool => true, 2);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['rsgain', 'easy', '-S', '-m', '2', '-q', $areas['music']]);
        // The trailing slash on a configured root is not passed on.
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['rsgain', 'easy', '-S', '-m', '2', '-q', $areas['audiobooks']]);
    }

    public function test_it_measures_only_the_areas_asked_for_with_the_threads_asked_for(): void
    {
        $areas = $this->areas();
        Process::fake(['*rsgain*' => Process::result('')]);

        $this->artisan('app:replaygain', ['--area' => ['music'], '--threads' => '4'])->assertExitCode(0);

        Process::assertRanTimes(fn (PendingProcess $process): bool => true, 1);
        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['rsgain', 'easy', '-S', '-m', '4', '-q', $areas['music']]);
    }

    public function test_verbose_shows_rsgains_own_progress(): void
    {
        // The journal gets `-q`; a person watching the first, hours-long run gets the bar.
        $areas = $this->areas();
        Process::fake(['*rsgain*' => Process::result('')]);

        $this->artisan('app:replaygain', ['--area' => ['music'], '-v' => true])->assertExitCode(0);

        Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['rsgain', 'easy', '-S', '-m', '2', $areas['music']]);
    }

    public function test_a_trial_measures_the_scratch_copy_and_nothing_of_the_library(): void
    {
        $this->areas();
        $copy = storage_path('framework/testing/replaygain-trial-'.uniqid());
        File::ensureDirectoryExists($copy);
        Process::fake(['*rsgain*' => Process::result('')]);

        $this->artisan('app:replaygain', ['--path' => $copy.'/'])
            ->expectsOutputToContain('trial copy')
            ->assertExitCode(0);

        Process::assertRanTimes(fn (PendingProcess $process): bool => true, 1);
        Process::assertRan(fn (PendingProcess $process): bool => end($process->command) === $copy);
    }

    public function test_it_refuses_a_trial_path_that_is_not_there(): void
    {
        Process::fake();

        $this->artisan('app:replaygain', ['--path' => '/nonexistent/scratch'])->assertExitCode(2);

        Process::assertNothingRan();
    }

    public function test_it_refuses_an_area_with_no_directory_rather_than_skipping_it(): void
    {
        $this->areas();
        config()->set('mixtape.library.paths.audiobooks', null);
        Process::fake();

        $this->artisan('app:replaygain')->assertExitCode(2);

        // Refused before anything ran — not music measured and audiobooks quietly left out.
        Process::assertNothingRan();
    }

    public function test_it_refuses_an_unknown_area_and_a_thread_count_out_of_range(): void
    {
        $this->areas();
        Process::fake();

        $this->artisan('app:replaygain', ['--area' => ['podcasts']])->assertExitCode(2);
        $this->artisan('app:replaygain', ['--threads' => '0'])->assertExitCode(2);
        $this->artisan('app:replaygain', ['--threads' => 'many'])->assertExitCode(2);

        Process::assertNothingRan();
    }

    public function test_it_says_so_when_rsgain_is_not_installed(): void
    {
        $this->areas();
        Process::fake(['*rsgain*' => Process::result(exitCode: 127)]);

        $this->artisan('app:replaygain')
            ->expectsOutputToContain('apt install rsgain')
            ->assertExitCode(1);
    }

    public function test_a_failed_area_fails_the_run_and_leaves_the_next_one_alone(): void
    {
        // Exit non-zero so the unit's failure reporter fires; stop, so the next area is left
        // unmeasured rather than measured after something went wrong.
        $areas = $this->areas();
        Process::fake(['*rsgain*' => Process::result(errorOutput: 'Error: could not open file', exitCode: 1)]);

        $this->artisan('app:replaygain')
            ->expectsOutputToContain('could not open file')
            ->assertExitCode(1);

        Process::assertRanTimes(fn (PendingProcess $process): bool => true, 1);
        Process::assertRan(fn (PendingProcess $process): bool => end($process->command) === $areas['music']);
    }
}
