<?php

namespace Tests\Feature\History;

use App\Models\Artist;
use App\Models\Collection;
use App\Models\Genre;
use App\Models\Play;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * THE YEAR IN LISTENING — `GET /history/year/{year?}` and App\Services\History\ListeningYear.
 *
 * What is pinned here is what the server decides:
 *
 *   - THE YEAR IS A HALF-OPEN RANGE. A listen at New Year's Eve 23:59:59 is that year's, one at
 *     midnight is the next one's, and nothing falls between.
 *   - MIDNIGHT IS THE INSTANCE'S (`mixtape.timezone`), for the year, its days, its months, its
 *     longest run and "this year" alike. Stored times stay UTC; the tests that set Berlin write
 *     UTC instants and read local days back.
 *   - IT IS THE READER'S OWN. Nobody else's listens move a single figure.
 *   - THE FIGURES AGREE WITH THE REST OF THE APP: a listen is counted against the track played,
 *     an artist is credited as the performer-plus-album-artist union, a chapter is listening
 *     time but never a song, and an audiobook ranks by time.
 *   - RANKINGS ARE TOTAL ORDERS, so a tie reads the same five on every load.
 *   - THE CALENDAR FIGURES — months, busiest day, longest run — come from the same days.
 */
class ListeningYearTest extends TestCase
{
    use RefreshDatabase;

    /** A song of `$seconds`, by `$artist`, on `$album`, in `$genre` — each made if not given. */
    private function song(string $name, float $seconds = 200, ?Artist $artist = null, ?Collection $album = null, ?Genre $genre = null): Track
    {
        return Track::factory()->create([
            'name' => $name,
            'duration' => $seconds,
            'artist_id' => ($artist ?? Artist::factory()->create())->id,
            'collection_id' => ($album ?? Collection::factory()->create())->id,
            'genre_id' => ($genre ?? Genre::factory()->create())->id,
        ]);
    }

    /** Record one listen of `$track` by `$user` at `$at`, a stored instant in `app.timezone` (UTC). */
    private function listen(User $user, Track $track, string $at): void
    {
        Play::factory()->create(['user_id' => $user->id, 'track_id' => $track->id, 'played_at' => $at]);
    }

    /** The page's props for `$year`, as `$user`. */
    private function year(User $user, ?int $year = null): AssertableInertia
    {
        $page = null;
        $this->actingAs($user)
            ->get($year === null ? '/history/year' : "/history/year/{$year}")
            ->assertOk()
            ->assertInertia(function (AssertableInertia $inertia) use (&$page) {
                $page = $inertia->component('History/Year/YearPage');
            });

        return $page;
    }

    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/history/year')->assertRedirect('/login');
        $this->get('/history/year/2026')->assertRedirect('/login');
    }

    public function test_the_year_is_half_open_and_only_the_readers_own_listening_counts(): void
    {
        $reader = User::factory()->create();
        $song = $this->song('Airbag', 100);

        $this->listen($reader, $song, '2025-01-01 00:00:00');
        $this->listen($reader, $song, '2025-12-31 23:59:59');
        $this->listen($reader, $song, '2024-12-31 23:59:59');
        $this->listen($reader, $song, '2026-01-01 00:00:00');
        // Somebody else's listen, inside the year: it must move nothing.
        $this->listen(User::factory()->create(), $song, '2025-06-01 12:00:00');

        $this->actingAs($reader)
            ->get('/history/year/2025')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('year', 2025)
                ->where('listening.totals.plays', 2)
                ->where('listening.totals.seconds', 200)
                ->where('listening.totals.days', 2)
                ->where('listening.months.0.plays', 1)
                ->where('listening.months.11.plays', 1)
                ->where('listening.months.5.plays', 0)
                // Every year the reader listened in, newest first.
                ->where('years', [2026, 2025, 2024])
            );
    }

    public function test_new_years_first_hour_in_the_instance_timezone_belongs_to_the_new_year(): void
    {
        /*
         * THE YEAR IS THE INSTANCE'S. In Berlin, 23:30 UTC on New Year's Eve is half past
         * midnight on New Year's Day — 2027's listen, its first day and its January — while an
         * hour earlier is still 2026's last evening. Cut at UTC midnight, both would be 2026's.
         */
        config(['mixtape.timezone' => 'Europe/Berlin']);
        $reader = User::factory()->create();
        $song = $this->song('Airbag', 100);

        $this->listen($reader, $song, '2026-12-31 22:30:00');
        $this->listen($reader, $song, '2026-12-31 23:30:00');

        $this->actingAs($reader)
            ->get('/history/year/2027')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('years', [2027, 2026])
                ->where('listening.totals.plays', 1)
                ->where('listening.totals.days', 1)
                ->where('listening.months.0.plays', 1)
                ->where('listening.busiestDay.date', '2027-01-01')
                ->where('listening.streak', ['days' => 1, 'from' => '2027-01-01', 'to' => '2027-01-01'])
                ->where('listening.topSongs.0.plays', 1)
            );

        $this->actingAs($reader)
            ->get('/history/year/2026')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('listening.totals.plays', 1)
                ->where('listening.months.11.plays', 1)
                ->where('listening.busiestDay.date', '2026-12-31')
            );
    }

    public function test_the_days_months_and_longest_run_are_the_instances_local_days(): void
    {
        // Summer time, +02:00: 22:30 UTC on 30 June is 00:30 on 1 July, so the month and the run
        // move with the day — two days in July, none in June. In UTC it would be one of each.
        config(['mixtape.timezone' => 'Europe/Berlin']);
        $reader = User::factory()->create();
        $song = $this->song('Airbag', 100);

        $this->listen($reader, $song, '2026-06-30 22:30:00');
        $this->listen($reader, $song, '2026-07-01 10:00:00');
        $this->listen($reader, $song, '2026-07-01 22:30:00');

        $this->actingAs($reader)
            ->get('/history/year/2026')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('listening.totals.days', 2)
                ->where('listening.months.5.plays', 0)
                ->where('listening.months.6.plays', 3)
                ->where('listening.months.6.seconds', 300)
                ->where('listening.busiestDay.date', '2026-07-01')
                ->where('listening.busiestDay.plays', 2)
                ->where('listening.streak', ['days' => 2, 'from' => '2026-07-01', 'to' => '2026-07-02'])
            );
    }

    public function test_this_year_is_the_instances_while_utc_is_still_in_the_old_one(): void
    {
        // Half past midnight on New Year's Day in Berlin, 23:30 on New Year's Eve in UTC: the
        // page without a year opens on the year the reader is in.
        config(['mixtape.timezone' => 'Europe/Berlin']);
        $this->travelTo('2026-12-31 23:30:00');
        $reader = User::factory()->create();
        $song = $this->song('Airbag');
        $this->listen($reader, $song, '2026-06-01 12:00:00');
        $this->listen($reader, $song, '2026-12-31 23:30:00');

        $this->actingAs($reader)->get('/history/year')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('year', 2027)->where('years', [2027, 2026]));
    }

    public function test_without_a_year_it_opens_on_this_year_or_else_the_latest_one_listened_in(): void
    {
        $this->travelTo('2027-01-03 10:00:00');
        $reader = User::factory()->create();
        $song = $this->song('Airbag');
        $this->listen($reader, $song, '2026-11-01 20:00:00');
        $this->listen($reader, $song, '2024-03-01 20:00:00');

        // Early January, nothing yet this year: the page means last year.
        $this->actingAs($reader)->get('/history/year')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('year', 2026)->where('years', [2026, 2024]));

        // A gap year is not offered, and once this year has a listen it is the default.
        $this->listen($reader, $song, '2027-01-02 09:00:00');
        $this->actingAs($reader)->get('/history/year')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('year', 2027)->where('years', [2027, 2026, 2024]));
    }

    public function test_a_year_without_listening_is_a_page_rather_than_an_error(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/history/year/2019')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('year', 2019)
                ->where('years', [])
                ->where('listening.totals.plays', 0)
                ->where('listening.busiestDay', null)
                ->where('listening.streak', null)
                ->where('listening.topSongs', [])
                ->has('listening.months', 12)
            );

        $this->actingAs(User::factory()->create())->get('/history/year/20x6')->assertNotFound();
        $this->actingAs(User::factory()->create())->get('/history/year/202')->assertNotFound();
        // Postgres has no year 0: a range starting at '0000-01-01' is a 500 there, not a page.
        $this->actingAs(User::factory()->create())->get('/history/year/0000')->assertNotFound();
        $this->actingAs(User::factory()->create())->get('/history/year/9999')->assertNotFound();
    }

    public function test_songs_rank_by_listens_with_a_total_tie_break_and_carry_their_performer(): void
    {
        $reader = User::factory()->create();
        $radiohead = Artist::factory()->create(['name' => 'Radiohead']);
        $karma = $this->song('Karma Police', 260, $radiohead);
        $airbag = $this->song('Airbag', 280, $radiohead);
        $bends = $this->song('The Bends', 240, $radiohead);

        foreach (range(1, 3) as $day) {
            $this->listen($reader, $karma, "2025-05-0{$day} 20:00:00");
        }
        // Airbag and The Bends tie on two: the name decides, so the order never flickers.
        foreach (range(1, 2) as $day) {
            $this->listen($reader, $bends, "2025-05-0{$day} 21:00:00");
            $this->listen($reader, $airbag, "2025-05-0{$day} 22:00:00");
        }

        $this->actingAs($reader)
            ->get('/history/year/2025')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('listening.topSongs.0.name', 'Karma Police')
                ->where('listening.topSongs.0.plays', 3)
                ->where('listening.topSongs.0.artist', 'Radiohead')
                ->where('listening.topSongs.0.href', "/music/songs/{$karma->id}")
                ->where('listening.topSongs.1.name', 'Airbag')
                ->where('listening.topSongs.2.name', 'The Bends')
                ->where('listening.totals.songs', 3)
            );
    }

    public function test_an_artist_is_credited_as_performer_and_album_artist_like_everywhere_else(): void
    {
        // A guest spot on somebody else's record counts for the guest AND for the record's
        // owner — ArtistCredits' union, which is what the owner's own page counts too.
        $reader = User::factory()->create();
        $owner = Artist::factory()->create(['name' => 'Sigur Rós']);
        $guest = Artist::factory()->create(['name' => 'Jónsi']);
        $record = Collection::factory()->create(['album_artist_id' => $owner->id]);
        $ownTrack = $this->song('Svefn-g-englar', 600, $owner, $record);
        $guestTrack = $this->song('Boy 1904', 300, $guest, $record);

        $this->listen($reader, $ownTrack, '2025-02-01 20:00:00');
        $this->listen($reader, $guestTrack, '2025-02-01 21:00:00');

        $this->actingAs($reader)
            ->get('/history/year/2025')
            ->assertInertia(fn (AssertableInertia $page) => $page
                // The owner has both listens, the guest one; each counted once.
                ->where('listening.topArtists.0.name', 'Sigur Rós')
                ->where('listening.topArtists.0.plays', 2)
                ->where('listening.topArtists.1.name', 'Jónsi')
                ->where('listening.topArtists.1.plays', 1)
                ->where('listening.totals.artists', 2)
                // The album is counted per listen of any of its tracks, with who it is by.
                ->where('listening.topAlbums.0.id', $record->id)
                ->where('listening.topAlbums.0.plays', 2)
                ->where('listening.topAlbums.0.artist', 'Sigur Rós')
            );
    }

    public function test_genres_rank_off_each_tracks_own_tag(): void
    {
        $reader = User::factory()->create();
        $postRock = Genre::factory()->create(['name' => 'Post-Rock']);
        $jazz = Genre::factory()->create(['name' => 'Jazz']);
        $this->listen($reader, $this->song('One', 100, genre: $postRock), '2025-03-01 10:00:00');
        $this->listen($reader, $this->song('Two', 100, genre: $postRock), '2025-03-01 11:00:00');
        $this->listen($reader, $this->song('Three', 100, genre: $jazz), '2025-03-01 12:00:00');

        $this->actingAs($reader)
            ->get('/history/year/2025')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('listening.topGenres.0.name', 'Post-Rock')
                ->where('listening.topGenres.0.plays', 2)
                ->where('listening.topGenres.0.href', "/music/genres/{$postRock->id}")
                ->where('listening.topGenres.1.name', 'Jazz')
            );
    }

    public function test_a_chapter_is_listening_time_and_ranks_its_book_by_time_but_is_never_a_song(): void
    {
        $reader = User::factory()->create();
        $long = Collection::factory()->audiobook()->create(['name' => 'Berge des Wahnsinns']);
        $short = Collection::factory()->audiobook()->create(['name' => 'Necrophobia 1']);
        // Three short chapters against one long one: the long book wins on time.
        foreach (range(1, 3) as $n) {
            $chapter = Track::factory()->audiobook()->create(['collection_id' => $short->id, 'duration' => 300]);
            $this->listen($reader, $chapter, "2025-04-0{$n} 22:00:00");
        }
        $this->listen($reader, Track::factory()->audiobook()->create(['collection_id' => $long->id, 'duration' => 3600]), '2025-04-04 22:00:00');
        $this->listen($reader, $this->song('Airbag', 200), '2025-04-04 23:00:00');

        $this->actingAs($reader)
            ->get('/history/year/2025')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('listening.topAudiobooks.0.name', 'Berge des Wahnsinns')
                ->where('listening.topAudiobooks.0.seconds', 3600)
                ->where('listening.topAudiobooks.1.name', 'Necrophobia 1')
                ->where('listening.topAudiobooks.1.plays', 3)
                ->where('listening.totals.seconds', 4700)
                ->where('listening.totals.audiobookSeconds', 4500)
                ->where('listening.totals.musicSeconds', 200)
                ->where('listening.totals.songs', 1)
                ->has('listening.topSongs', 1)
                // A chapter's book is not an album.
                ->where('listening.topAlbums.0.name', fn (string $name) => $name !== 'Necrophobia 1')
            );
    }

    public function test_the_busiest_day_is_the_longest_listening_and_the_longest_run_is_consecutive_days(): void
    {
        $reader = User::factory()->create();
        $short = $this->song('Short', 60);
        $long = $this->song('Long', 1200);

        // A run of three (Mar 1–3), a gap, then a run of two (Mar 10–11). Mar 2 has the most
        // TRACKS; Mar 10 the most TIME — and time is what "busiest" means here.
        foreach (['2025-03-01', '2025-03-03', '2025-03-11'] as $day) {
            $this->listen($reader, $short, "{$day} 20:00:00");
        }
        foreach (range(1, 4) as $n) {
            $this->listen($reader, $short, "2025-03-02 2{$n}:00:00");
        }
        $this->listen($reader, $long, '2025-03-10 20:00:00');

        $this->actingAs($reader)
            ->get('/history/year/2025')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('listening.busiestDay.date', '2025-03-10')
                ->where('listening.busiestDay.seconds', 1200)
                ->where('listening.streak', ['days' => 3, 'from' => '2025-03-01', 'to' => '2025-03-03'])
                ->where('listening.months.2.plays', 8)
                ->where('listening.totals.days', 5)
            );
    }

    public function test_a_run_carries_across_the_end_of_a_month(): void
    {
        $reader = User::factory()->create();
        $song = $this->song('Airbag');
        foreach (['2025-01-31', '2025-02-01', '2025-02-02'] as $day) {
            $this->listen($reader, $song, "{$day} 20:00:00");
        }

        $this->actingAs($reader)
            ->get('/history/year/2025')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('listening.streak', ['days' => 3, 'from' => '2025-01-31', 'to' => '2025-02-02'])
            );
    }
}
