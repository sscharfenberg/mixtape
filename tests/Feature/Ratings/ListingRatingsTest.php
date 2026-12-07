<?php

namespace Tests\Feature\Ratings;

use App\Enums\AlbumFilter;
use App\Enums\RatingSubject;
use App\Enums\SongFilter;
use App\Models\Artist;
use App\Models\Author;
use App\Models\Collection;
use App\Models\Genre;
use App\Models\Track;
use App\Models\User;
use App\Services\Ratings\Ratings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * STARS ON A LISTING — the `rating` every songs and albums table row carries, and the one every
 * album and book tile carries (App\Services\Ratings\Ratings::withOwnStars).
 *
 * What is pinned here is what the server decides:
 *
 *   - IT IS THE READER'S OWN, never somebody else's and never the average. The table draws it as
 *     the reader's own control, and only one's own stars can be changed.
 *   - A SONG ROW CARRIES THE SONG'S STARS, never its album's — on the album page above all, where
 *     the hero rates the record and the column rates its tracks.
 *   - THE COLUMN SORTS, with unrated rows below one star in both directions' mirror image, on both
 *     engines (the fold to 0 is what makes that so).
 *   - THE JOIN BREAKS NOTHING: every filter of both strips still runs with it in place, since a
 *     filter spelling a column unqualified would turn ambiguous the moment a joined table carried
 *     the same name.
 */
class ListingRatingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_song_row_carries_the_readers_own_stars_and_nobody_elses(): void
    {
        $reader = User::factory()->create();
        $other = User::factory()->create();
        $rated = Track::factory()->create(['name' => 'Alpha']);
        $theirs = Track::factory()->create(['name' => 'Beta']);

        Ratings::rate($reader, RatingSubject::Song, $rated->id, 4);
        Ratings::rate($other, RatingSubject::Song, $rated->id, 1);
        Ratings::rate($other, RatingSubject::Song, $theirs->id, 5);

        $this->actingAs($reader)
            ->get('/music/songs?sort=name')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.rows.0.id', $rated->id)
                ->where('table.rows.0.rating', 4)
                // Somebody else's five stars are not the reader's to see as their own.
                ->where('table.rows.1.id', $theirs->id)
                ->where('table.rows.1.rating', null)
                // One row per song: the join cannot multiply a listing.
                ->where('table.total', 2)
            );
    }

    public function test_the_rating_column_sorts_with_unrated_songs_below_one_star(): void
    {
        $reader = User::factory()->create();
        $five = Track::factory()->create();
        $two = Track::factory()->create();
        $unrated = Track::factory()->create();

        Ratings::rate($reader, RatingSubject::Song, $five->id, 5);
        Ratings::rate($reader, RatingSubject::Song, $two->id, 2);

        $descending = $this->actingAs($reader)->get('/music/songs?sort=rating&dir=desc');
        $ascending = $this->actingAs($reader)->get('/music/songs?sort=rating&dir=asc');

        $this->assertSame(
            [$five->id, $two->id, $unrated->id],
            array_column($this->inertiaProp($descending, 'table.rows'), 'id'),
        );
        $this->assertSame(
            [$unrated->id, $two->id, $five->id],
            array_column($this->inertiaProp($ascending, 'table.rows'), 'id'),
        );
        $descending->assertInertia(fn (AssertableInertia $page) => $page->where('table.sort.key', 'rating'));
    }

    public function test_an_album_row_carries_the_records_own_stars(): void
    {
        $reader = User::factory()->create();
        $album = Collection::factory()->create();
        $song = Track::factory()->create(['collection_id' => $album->id]);

        Ratings::rate($reader, RatingSubject::Album, $album->id, 3);
        // A song on it rated differently: the album's stars are the record's, not its songs'.
        Ratings::rate($reader, RatingSubject::Song, $song->id, 5);

        $this->actingAs($reader)
            ->get('/music/albums?sort=rating&dir=desc')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.rows.0.id', $album->id)
                ->where('table.rows.0.rating', 3)
                ->where('table.sort.key', 'rating')
            );
    }

    public function test_the_album_pages_tracks_carry_each_songs_stars_not_the_albums(): void
    {
        $reader = User::factory()->create();
        $album = Collection::factory()->create();
        $first = Track::factory()->create(['collection_id' => $album->id, 'disc' => 1, 'track' => 1]);
        $second = Track::factory()->create(['collection_id' => $album->id, 'disc' => 1, 'track' => 2]);

        Ratings::rate($reader, RatingSubject::Album, $album->id, 5);
        Ratings::rate($reader, RatingSubject::Song, $second->id, 2);

        $this->actingAs($reader)
            ->get("/music/albums/{$album->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                // The hero is the record's…
                ->where('rating.mine', 5)
                // …and each row is the song's own.
                ->where('table.rows.0.id', $first->id)
                ->where('table.rows.0.rating', null)
                ->where('table.rows.1.id', $second->id)
                ->where('table.rows.1.rating', 2)
            );

        $this->actingAs($reader)
            ->get("/music/albums/{$album->id}?sort=rating&dir=desc")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.rows.0.id', $second->id)
                ->where('table.sort.key', 'rating')
            );
    }

    public function test_an_artists_songs_and_album_tiles_carry_the_readers_stars(): void
    {
        $reader = User::factory()->create();
        $artist = Artist::factory()->create();
        $album = Collection::factory()->create(['album_artist_id' => $artist->id]);
        $song = Track::factory()->create(['collection_id' => $album->id, 'artist_id' => $artist->id]);

        Ratings::rate($reader, RatingSubject::Song, $song->id, 4);
        Ratings::rate($reader, RatingSubject::Album, $album->id, 2);

        $this->actingAs($reader)
            ->get("/music/artists/{$artist->id}?sort=rating&dir=desc")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.rows.0.id', $song->id)
                ->where('table.rows.0.rating', 4)
                ->where('table.sort.key', 'rating')
                ->where('discography.0.id', $album->id)
                ->where('discography.0.rating', 2)
            );
    }

    public function test_a_genres_songs_and_album_tiles_carry_the_readers_stars(): void
    {
        $reader = User::factory()->create();
        $genre = Genre::factory()->create();
        $album = Collection::factory()->create();
        $song = Track::factory()->create(['collection_id' => $album->id, 'genre_id' => $genre->id]);
        $unratedAlbum = Collection::factory()->create();
        Track::factory()->create(['collection_id' => $unratedAlbum->id, 'genre_id' => $genre->id]);

        Ratings::rate($reader, RatingSubject::Song, $song->id, 5);
        Ratings::rate($reader, RatingSubject::Album, $album->id, 1);

        $response = $this->actingAs($reader)->get("/music/genres/{$genre->id}?sort=rating&dir=desc");

        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('table.rows.0.id', $song->id)
            ->where('table.rows.0.rating', 5)
            ->where('table.sort.key', 'rating')
            ->has('discography', 2)
        );

        $tiles = collect($this->inertiaProp($response, 'discography'))->pluck('rating', 'id');
        $this->assertSame(1, $tiles[$album->id]);
        $this->assertNull($tiles[$unratedAlbum->id]);
    }

    public function test_every_book_tile_carries_the_readers_stars_in_all_three_tabs(): void
    {
        $reader = User::factory()->create();
        $other = User::factory()->create();
        $author = Author::factory()->create();
        $book = Collection::factory()->audiobook()->create();
        $chapter = Track::factory()->audiobook()->create(['collection_id' => $book->id, 'author_id' => $author->id]);

        Ratings::rate($reader, RatingSubject::Audiobook, $book->id, 4);
        Ratings::rate($other, RatingSubject::Audiobook, $book->id, 1);

        $response = $this->actingAs($reader)->get('/audiobooks');

        $this->assertSame(4, $this->inertiaProp($response, 'books.0.rating'));
        $authors = collect($this->inertiaProp($response, 'authors'))->firstWhere('id', $author->id);
        $this->assertSame(4, $authors['books'][0]['rating']);
        $narrators = collect($this->inertiaProp($response, 'narrators'))->firstWhere('id', $chapter->narrator_id);
        $this->assertSame(4, $narrators['books'][0]['rating']);

        // The other listener sees their own, from the same rows.
        $this->assertSame(1, $this->inertiaProp($this->actingAs($other)->get('/audiobooks'), 'books.0.rating'));
    }

    public function test_every_filter_still_runs_with_the_stars_joined_in(): void
    {
        // A filter that names a column unqualified would turn ambiguous beside a joined table
        // carrying the same name — a 500 on one strip tile, found only by pressing it.
        $reader = User::factory()->create();
        $album = Collection::factory()->create();
        $song = Track::factory()->create(['collection_id' => $album->id]);
        Ratings::rate($reader, RatingSubject::Song, $song->id, 3);
        Ratings::rate($reader, RatingSubject::Album, $album->id, 3);

        foreach (SongFilter::cases() as $filter) {
            $this->actingAs($reader)
                ->get("/music/songs?filter={$filter->value}&sort=rating")
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('table.filters.filter', $filter->value));
        }

        foreach (AlbumFilter::cases() as $filter) {
            $this->actingAs($reader)
                ->get("/music/albums?filter={$filter->value}&sort=rating")
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('table.filters.filter', $filter->value));
        }
    }

    public function test_a_search_still_runs_with_the_stars_joined_in(): void
    {
        $reader = User::factory()->create();
        $song = Track::factory()->create(['name' => 'Searchable Song']);
        Ratings::rate($reader, RatingSubject::Song, $song->id, 5);

        $this->actingAs($reader)
            ->get('/music/songs?search=searchable&sort=rating&dir=desc')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('table.total', 1)
                ->where('table.rows.0.rating', 5)
            );
    }
}
