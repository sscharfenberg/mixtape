<?php

namespace Tests\Feature\Library;

use App\Mail\LibraryAreasEmpty;
use App\Mail\LibraryDeletionsWithheld;
use App\Mail\LibraryScanFailed;
use App\Mail\LibraryScanSkipped;
use App\Models\Collection;
use App\Models\Track;
use App\Services\Library\Contracts\TagReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The thin `app:update` command: it narrates + orchestrates, and on a fatal
 * error logs, e-mails the configured alert address, and exits non-zero.
 */
class UpdateLibraryCommandTest extends TestCase
{
    use InteractsWithLibraryFiles, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeLibraryRoot();
        $this->app->instance(TagReader::class, new FakeTagReader);
    }

    protected function tearDown(): void
    {
        $this->removeLibraryRoot();
        parent::tearDown();
    }

    public function test_happy_path_scans_and_sends_no_alert(): void
    {
        Mail::fake();
        $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb']);
        $this->media('a/02.mp3', ['hash' => 'h2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Alb']);

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])
            ->assertExitCode(0);

        $this->assertSame(2, Track::count());
        Mail::assertNothingSent();
    }

    public function test_reread_reaches_the_scan_and_says_it_is_doing_so(): void
    {
        // The flag's BEHAVIOUR belongs to LibraryScanServiceTest; what this pins is that the
        // option reaches the service at all, and that a run which reads every byte of the library
        // announces itself rather than looking like a slow ordinary scan.
        Mail::fake();
        $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb', 'year' => 1992]);
        $this->media('a/02.mp3', ['hash' => 'h2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Alb', 'year' => 1992]);

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])->assertExitCode(0);

        // A row left disagreeing with every one of its files — the state an ordinary rescan cannot
        // see, because nothing has changed for it to read.
        Collection::query()->where('name', 'Alb')->update(['year' => 1982]);

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])
            ->doesntExpectOutputToContain('Re-reading every file')
            ->assertExitCode(0);

        $this->assertSame(1982, Collection::query()->where('name', 'Alb')->value('year'));

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true, '--reread' => true])
            ->expectsOutputToContain('Re-reading every file')
            ->assertExitCode(0);

        $this->assertSame(1992, Collection::query()->where('name', 'Alb')->value('year'));
    }

    public function test_a_missing_area_path_aborts_and_emails_the_alert(): void
    {
        Mail::fake();
        config([
            'mixtape.library.paths.music' => '/no/such/mixtape/path',
            'mixtape.scan.alert_email' => 'ops@example.com',
        ]);

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])
            ->assertExitCode(1);

        Mail::assertSent(LibraryScanFailed::class);
    }

    public function test_failure_without_a_configured_address_sends_no_email(): void
    {
        Mail::fake();
        config([
            'mixtape.library.paths.music' => '/no/such/mixtape/path',
            'mixtape.scan.alert_email' => null,
        ]);

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])
            ->assertExitCode(1);

        Mail::assertNothingSent();
    }

    public function test_unknown_area_is_rejected(): void
    {
        $this->artisan('app:update', ['--area' => ['bogus']])
            ->assertExitCode(2); // Command::INVALID
    }

    public function test_skipped_files_trigger_a_summary_email_but_succeed(): void
    {
        Mail::fake();
        config(['mixtape.scan.alert_email' => 'ops@example.com']);
        $this->media('a/good.mp3', ['hash' => 'h1', 'title' => 'Good', 'artist' => 'A', 'album' => 'Alb']);
        $this->media('a/bad.mp3', ['__fail' => true]); // FakeTagReader throws for this

        // Skipped files are non-fatal — the run still succeeds (exit 0)…
        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])
            ->assertExitCode(0);

        $this->assertSame(1, Track::count()); // the good file imported
        Mail::assertSent(LibraryScanSkipped::class, fn (LibraryScanSkipped $m) => $m->total === 1);
    }

    public function test_a_suspiciously_empty_area_alerts_and_exits_nonzero(): void
    {
        Mail::fake();
        config(['mixtape.scan.alert_email' => 'ops@example.com']);
        $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb']);
        $this->media('a/02.mp3', ['hash' => 'h2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Alb']);

        // First run populates the DB.
        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])->assertExitCode(0);
        $this->assertSame(2, Track::count());

        // The directory is now empty (a dropped mount) — the second run must
        // protect the rows AND alert.
        unlink($this->root.'/a/01.mp3');
        unlink($this->root.'/a/02.mp3');

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])
            ->assertExitCode(1);

        $this->assertSame(2, Track::count()); // rows left intact
        Mail::assertSent(LibraryAreasEmpty::class);
    }

    /** `$count` files under one folder of the temp library, for the mass-delete cases. */
    private function folderOf(string $folder, int $count): void
    {
        foreach (range(1, $count) as $n) {
            $this->media(sprintf('%s/%03d.mp3', $folder, $n), ['hash' => "{$folder}-{$n}", 'title' => "Song {$n}", 'artist' => 'A', 'album' => $folder]);
        }
    }

    public function test_withheld_deletions_alert_and_exit_nonzero(): void
    {
        // The mass-delete guard protected the rows — not a crash — but a folder under the area
        // is probably missing, so it is escalated exactly like an empty area: mail + exit 1.
        Mail::fake();
        config(['mixtape.scan.alert_email' => 'ops@example.com']);
        $this->folderOf('mount', 60);
        $this->folderOf('local', 10);
        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])->assertExitCode(0);

        $this->removeDir($this->root.'/mount');

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])
            ->expectsOutputToContain('--allow-mass-delete')
            ->assertExitCode(1);

        $this->assertSame(70, Track::count());
        Mail::assertSent(LibraryDeletionsWithheld::class, fn (LibraryDeletionsWithheld $m) => $m->areas === [['area' => 'music', 'withheld' => 60, 'rows' => 70]]);
    }

    public function test_allow_mass_delete_reaches_the_scan_and_says_so(): void
    {
        Mail::fake();
        config(['mixtape.scan.alert_email' => 'ops@example.com']);
        $this->folderOf('mount', 60);
        $this->folderOf('local', 10);
        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])->assertExitCode(0);

        $this->removeDir($this->root.'/mount');

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true, '--allow-mass-delete' => true])
            ->expectsOutputToContain('Deletion guards lifted')
            ->assertExitCode(0);

        $this->assertSame(10, Track::count());
        Mail::assertNothingSent();
    }

    public function test_empty_area_still_exits_nonzero_without_a_configured_address(): void
    {
        Mail::fake();
        config(['mixtape.scan.alert_email' => null]);
        $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb']);

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])->assertExitCode(0);
        unlink($this->root.'/a/01.mp3');

        $this->artisan('app:update', ['--area' => ['music'], '--skip-cleanup' => true])
            ->assertExitCode(1);

        Mail::assertNothingSent();
    }

    public function test_default_run_skips_unconfigured_areas_without_failing(): void
    {
        // The reported scenario: a default (all-areas) run with an area left
        // unconfigured.
        Mail::fake();
        $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb']);
        config([
            'mixtape.library.paths.audiobooks' => '',
            'mixtape.scan.alert_email' => 'ops@example.com',
        ]);

        $this->artisan('app:update', ['--skip-cleanup' => true]) // no --area → all areas
            ->assertExitCode(0);

        $this->assertSame(1, Track::count());
        Mail::assertNothingSent();
    }
}
