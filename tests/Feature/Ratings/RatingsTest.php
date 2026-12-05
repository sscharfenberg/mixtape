<?php

namespace Tests\Feature\Ratings;

use App\Models\Collection;
use App\Models\Rating;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * STAR RATINGS — `PUT` / `DELETE /ratings/{song|album|audiobook}/{id}`, and the `rating` prop the
 * three detail pages and Now Playing carry.
 *
 * What is pinned here is what the server decides:
 *
 *   - ONE ROW PER LISTENER PER SUBJECT. Rating again replaces; nobody can stack a song's average.
 *   - THE AVERAGE IS EVERYBODY'S, the reader included, and its count travels with it.
 *   - THE URL'S KIND IS CHECKED AGAINST THE ROW. An audiobook is not an album, a chapter is not a
 *     song — each answers 404 through the other's route, as does an id that names nothing.
 *   - CLEARING TOUCHES ONLY THE READER'S OWN, and clearing nothing is not an error.
 *   - EVERY READER SEES THE SAME THREE FACTS, on the page, on Now Playing and in the write's
 *     answer — one class computes them (App\Services\Ratings\Ratings).
 */
class RatingsTest extends TestCase
{
    use RefreshDatabase;

    /** Give `$stars` to a subject on `$user`'s behalf, the way the star control does. */
    private function rate(User $user, string $subject, string $id, mixed $stars): TestResponse
    {
        return $this->actingAs($user)->putJson("/ratings/{$subject}/{$id}", ['stars' => $stars]);
    }

    public function test_a_guest_may_not_rate(): void
    {
        $song = Track::factory()->create();

        $this->putJson("/ratings/song/{$song->id}", ['stars' => 4])->assertUnauthorized();
        $this->deleteJson("/ratings/song/{$song->id}")->assertUnauthorized();

        $this->assertSame(0, Rating::query()->count());
    }

    public function test_rating_answers_the_fresh_summary_and_rating_again_replaces_the_first(): void
    {
        $user = User::factory()->create();
        $song = Track::factory()->create();

        $this->rate($user, 'song', $song->id, 4)
            ->assertOk()
            ->assertExactJson(['mine' => 4, 'average' => 4.0, 'count' => 1]);

        // A second press is a change of mind, not a second vote.
        $this->rate($user, 'song', $song->id, 2)
            ->assertOk()
            ->assertExactJson(['mine' => 2, 'average' => 2.0, 'count' => 1]);

        $this->assertSame(1, Rating::query()->count());
        $this->assertSame(2, Rating::query()->sole()->stars);
    }

    public function test_the_average_is_over_every_listener_and_the_reader_is_one_of_them(): void
    {
        $song = Track::factory()->create();
        $this->rate(User::factory()->create(), 'song', $song->id, 5);
        $this->rate(User::factory()->create(), 'song', $song->id, 4);

        $response = $this->rate(User::factory()->create(), 'song', $song->id, 1)->assertOk();

        $this->assertSame(1, $response->json('mine'));
        $this->assertSame(3, $response->json('count'));
        $this->assertEqualsWithDelta(10 / 3, $response->json('average'), 0.0001);
    }

    public function test_an_album_and_an_audiobook_are_rated_as_themselves_not_through_their_tracks(): void
    {
        $user = User::factory()->create();
        $album = Collection::factory()->create();
        $book = Collection::factory()->audiobook()->create();
        $songOnTheAlbum = Track::factory()->create(['collection_id' => $album->id]);

        $this->rate($user, 'album', $album->id, 3)->assertOk()->assertJson(['mine' => 3, 'count' => 1]);
        $this->rate($user, 'audiobook', $book->id, 5)->assertOk()->assertJson(['mine' => 5, 'count' => 1]);
        // The same listener's song on that album is a separate row on a separate column, so the
        // two unique indexes never collide on the one each leaves empty.
        $this->rate($user, 'song', $songOnTheAlbum->id, 1)->assertOk()->assertJson(['mine' => 1, 'count' => 1]);

        $this->assertSame(3, Rating::query()->count());
        $this->assertSame(3, Rating::query()->where('collection_id', $album->id)->value('stars'));
    }

    public function test_the_stars_are_a_whole_number_from_one_to_five(): void
    {
        $user = User::factory()->create();
        $song = Track::factory()->create();

        foreach ([0, 6, 3.5, 'many', null] as $stars) {
            $this->rate($user, 'song', $song->id, $stars)
                ->assertUnprocessable()
                ->assertJsonValidationErrors('stars');
        }

        $this->assertSame(0, Rating::query()->count());
    }

    public function test_a_subject_named_through_the_wrong_kind_is_not_found(): void
    {
        $user = User::factory()->create();
        $album = Collection::factory()->create();
        $book = Collection::factory()->audiobook()->create();
        $chapter = Track::factory()->audiobook()->create();
        $song = Track::factory()->create();

        // Same table, other kind: each would otherwise rate something its page never showed.
        $this->rate($user, 'album', $book->id, 4)->assertNotFound();
        $this->rate($user, 'audiobook', $album->id, 4)->assertNotFound();
        $this->rate($user, 'song', $chapter->id, 4)->assertNotFound();
        // A song's id is not a collection's, and an id naming nothing is nothing.
        $this->rate($user, 'album', $song->id, 4)->assertNotFound();
        $this->rate($user, 'song', '0b0a7c9e-5a1d-4a8e-9c3b-1d2e3f4a5b6c', 4)->assertNotFound();
        // Kinds the router does not know, and ids that are not uuids, never reach the request.
        $this->rate($user, 'genre', $song->id, 4)->assertNotFound();
        $this->rate($user, 'chapter', $chapter->id, 4)->assertNotFound();
        $this->rate($user, 'song', 'not-a-uuid', 4)->assertNotFound();
        $this->actingAs($user)->deleteJson("/ratings/album/{$book->id}")->assertNotFound();

        $this->assertSame(0, Rating::query()->count());
    }

    public function test_clearing_takes_back_only_the_readers_own_stars(): void
    {
        $user = User::factory()->create();
        $song = Track::factory()->create();
        $this->rate(User::factory()->create(), 'song', $song->id, 5);
        $this->rate($user, 'song', $song->id, 1);

        $this->actingAs($user)
            ->deleteJson("/ratings/song/{$song->id}")
            ->assertOk()
            ->assertExactJson(['mine' => null, 'average' => 5.0, 'count' => 1]);

        // Clearing what is not there is the same end state, so it answers the same way.
        $this->actingAs($user)
            ->deleteJson("/ratings/song/{$song->id}")
            ->assertOk()
            ->assertExactJson(['mine' => null, 'average' => 5.0, 'count' => 1]);

        $this->assertSame(1, Rating::query()->count());
    }

    public function test_an_unrated_subject_reads_as_no_average_rather_than_zero(): void
    {
        $user = User::factory()->create();
        $song = Track::factory()->create();
        $this->rate($user, 'song', $song->id, 3);

        $this->actingAs($user)
            ->deleteJson("/ratings/song/{$song->id}")
            ->assertExactJson(['mine' => null, 'average' => null, 'count' => 0]);
    }

    public function test_the_three_detail_pages_carry_the_readers_stars_and_everybodys_average(): void
    {
        $reader = User::factory()->create();
        $other = User::factory()->create();
        $album = Collection::factory()->create();
        $book = Collection::factory()->audiobook()->create();
        $song = Track::factory()->create(['collection_id' => $album->id]);
        Track::factory()->audiobook()->create(['collection_id' => $book->id]);

        $this->rate($reader, 'song', $song->id, 4);
        $this->rate($other, 'song', $song->id, 2);
        $this->rate($other, 'album', $album->id, 5);

        $this->actingAs($reader)
            ->get("/music/songs/{$song->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rating.mine', 4)
                ->where('rating.average', fn ($average) => abs($average - 3.0) < 0.0001)
                ->where('rating.count', 2)
            );

        // The reader has not rated the album, and the other listener's stars are the average.
        $this->actingAs($reader)
            ->get("/music/albums/{$album->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rating.mine', null)
                ->where('rating.average', fn ($average) => abs($average - 5.0) < 0.0001)
                ->where('rating.count', 1)
            );

        $this->actingAs($reader)
            ->get("/audiobooks/{$book->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rating', ['mine' => null, 'average' => null, 'count' => 0])
            );
    }

    public function test_now_playing_rates_a_song_and_leaves_a_chapter_to_its_book(): void
    {
        $reader = User::factory()->create();
        $song = Track::factory()->create();
        $chapter = Track::factory()->audiobook()->create();
        $this->rate($reader, 'song', $song->id, 5);

        $this->actingAs($reader)
            ->get('/now-playing?'.http_build_query(['tracks' => [$song->id, $chapter->id]]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where("facts.{$song->id}.rating.mine", 5)
                ->where("facts.{$song->id}.rating.count", 1)
                ->where("facts.{$chapter->id}.rating", null)
            );
    }

    public function test_a_removed_file_or_account_takes_its_ratings_with_it(): void
    {
        $user = User::factory()->create();
        $song = Track::factory()->create();
        $album = Collection::factory()->create();
        $this->rate($user, 'song', $song->id, 4);
        $this->rate($user, 'album', $album->id, 4);
        $this->rate(User::factory()->create(), 'album', $album->id, 2);

        // A rescan that drops the file drops its stars, rather than leaving them pointing at nothing.
        $song->delete();
        $this->assertSame(0, Rating::query()->whereNotNull('track_id')->count());

        $user->delete();
        $this->assertSame(1, Rating::query()->count());
    }
}
