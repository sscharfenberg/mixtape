<?php

namespace Tests\Feature\Music;

use App\Models\AudiobookBookmark;
use App\Models\Collection;
use App\Models\Play;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The Music page's continue-listening card — the reader's own way back into what they were
 * listening to (App\Services\Music\ContinueListening, MusicController's `continueListening`).
 *
 * Pinned: every list is the READER'S, an album is the grain (never a song, never an audiobook's
 * chapters posing as an album), a finished book drops out while one put down mid-chapter stays,
 * and "a year ago today" reads the instance's calendar day rather than the UTC one.
 */
class ContinueListeningTest extends TestCase
{
    use RefreshDatabase;

    private User $reader;

    /** A reader; the instance's calendar in a zone where the UTC day and the local day differ. */
    protected function setUp(): void
    {
        parent::setUp();

        config(['mixtape.timezone' => 'Europe/Berlin']);
        $this->reader = User::factory()->create();
    }

    /** A play of `$track` by the reader (or `$user`) at a UTC instant. */
    private function play(Track $track, string $at, ?User $user = null): void
    {
        Play::query()->create(['user_id' => ($user ?? $this->reader)->id, 'track_id' => $track->id, 'played_at' => Carbon::parse($at, 'UTC')]);
    }

    /** A bookmark of the reader's in `$chapter`'s book, `$positionMs` into it, last moved at `$at`. */
    private function bookmark(Track $chapter, int $positionMs, string $at): void
    {
        AudiobookBookmark::query()->insert([
            'user_id' => $this->reader->id,
            'collection_id' => $chapter->collection_id,
            'track_id' => $chapter->id,
            'position_ms' => $positionMs,
            'updated_at' => Carbon::parse($at, 'UTC'),
        ]);
    }

    public function test_recent_lists_the_albums_played_last_newest_listen_first_one_row_per_album(): void
    {
        $older = Track::factory()->create();
        $newer = Track::factory()->create();
        $sameAlbumAsNewer = Track::factory()->create(['collection_id' => $newer->collection_id]);
        $this->play($older, '2026-12-01 10:00:00');
        $this->play($newer, '2026-12-02 10:00:00');
        $this->play($sameAlbumAsNewer, '2026-12-03 10:00:00');
        // somebody else's newer listen is not this reader's
        $this->play(Track::factory()->create(), '2026-12-10 10:00:00', User::factory()->create());

        $this->actingAs($this->reader)
            ->get('/music')
            ->assertInertia(fn (Assert $page) => $page
                ->has('continueListening.recent', 2)
                ->where('continueListening.recent.0.id', $newer->collection_id)
                ->where('continueListening.recent.0.plays', 2)
                ->where('continueListening.recent.0.playedAt', Carbon::parse('2026-12-03 10:00:00', 'UTC')->toIso8601String())
                ->where('continueListening.recent.0.href', route('music.albums.show', $newer->collection_id, absolute: false))
                ->where('continueListening.recent.0.artist', $newer->collection->albumArtist->name)
                ->where('continueListening.recent.1.id', $older->collection_id));
    }

    public function test_an_audiobooks_chapters_never_surface_as_an_album(): void
    {
        $chapter = Track::factory()->audiobook()->create();
        $this->play($chapter, '2026-12-01 10:00:00');

        $this->actingAs($this->reader)
            ->get('/music')
            ->assertInertia(fn (Assert $page) => $page->has('continueListening.recent', 0));
    }

    public function test_books_in_progress_are_listed_last_touched_first_and_a_finished_one_drops_out(): void
    {
        $book = Collection::factory()->audiobook()->create(['name' => 'Earthsea']);
        $first = Track::factory()->audiobook()->create(['collection_id' => $book->id, 'disc' => 1, 'track' => 1, 'name' => 'Chapter One', 'duration' => 600.0]);
        Track::factory()->audiobook()->create(['collection_id' => $book->id, 'disc' => 1, 'track' => 2, 'name' => 'Chapter Two', 'duration' => 600.0]);
        $this->bookmark($first, 599_000, '2026-12-02 10:00:00');

        $finishedBook = Collection::factory()->audiobook()->create();
        Track::factory()->audiobook()->create(['collection_id' => $finishedBook->id, 'disc' => 1, 'track' => 1, 'duration' => 300.0]);
        $last = Track::factory()->audiobook()->create(['collection_id' => $finishedBook->id, 'disc' => 1, 'track' => 2, 'duration' => 300.0]);
        $this->bookmark($last, 280_000, '2026-12-03 10:00:00');

        $older = Track::factory()->audiobook()->create(['duration' => 1200.0]);
        $this->bookmark($older, 10_000, '2026-12-01 10:00:00');

        $this->actingAs($this->reader)
            ->get('/music')
            ->assertInertia(fn (Assert $page) => $page
                // the finished book — on its last chapter, 20 s from the end — is not offered;
                // the one at the end of its FIRST chapter is, as is a book barely started
                ->has('continueListening.audiobooks', 2)
                ->where('continueListening.audiobooks.0.id', $book->id)
                ->where('continueListening.audiobooks.0.name', 'Earthsea')
                ->where('continueListening.audiobooks.0.chapter', 'Chapter One')
                ->where('continueListening.audiobooks.0.listenedAt', Carbon::parse('2026-12-02 10:00:00', 'UTC')->toIso8601String())
                ->where('continueListening.audiobooks.0.href', route('audiobooks.show', $book->id, absolute: false))
                ->where('continueListening.audiobooks.1.id', $older->collection_id));
    }

    public function test_a_year_ago_today_is_the_instances_calendar_day_one_year_back(): void
    {
        // 19 Dec 2026, 00:30 in Berlin — still the 18th in UTC
        $this->travelTo(Carbon::parse('2026-12-18 23:30:00', 'UTC'));

        $thatDay = Track::factory()->create();
        $alsoThatDay = Track::factory()->create();
        $dayBefore = Track::factory()->create();
        // 19 Dec 2025 in Berlin runs from 18 Dec 23:00 UTC to 19 Dec 23:00 UTC
        $this->play($thatDay, '2025-12-18 23:10:00');
        $this->play($thatDay, '2025-12-19 12:00:00');
        $this->play($alsoThatDay, '2025-12-19 22:59:00');
        $this->play($dayBefore, '2025-12-18 22:50:00');

        $this->actingAs($this->reader)
            ->get('/music')
            ->assertInertia(fn (Assert $page) => $page
                ->has('continueListening.yearAgo', 2)
                // most listens that day first
                ->where('continueListening.yearAgo.0.id', $thatDay->collection_id)
                ->where('continueListening.yearAgo.0.plays', 2)
                ->where('continueListening.yearAgo.1.id', $alsoThatDay->collection_id));
    }

    public function test_a_reader_who_has_played_nothing_gets_three_empty_lists(): void
    {
        $this->play(Track::factory()->create(), '2026-12-01 10:00:00', User::factory()->create());

        $this->actingAs($this->reader)
            ->get('/music')
            ->assertInertia(fn (Assert $page) => $page
                ->where('continueListening.recent', [])
                ->where('continueListening.audiobooks', [])
                ->where('continueListening.yearAgo', []));
    }

    public function test_a_mistyped_timezone_empties_a_year_ago_and_leaves_the_rest_of_the_card(): void
    {
        // The history pages fail loudly on it (HistoryPageTest); one optional mode of one card
        // must not take the Music page down with them.
        config(['mixtape.timezone' => 'Europe/Berln']);
        $this->play(Track::factory()->create(), '2026-12-01 10:00:00');

        $this->actingAs($this->reader)
            ->get('/music')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('continueListening.recent', 1)
                ->where('continueListening.yearAgo', []));
    }
}
