<?php

namespace Tests\Feature\Mixes;

use App\Enums\MixSort;
use App\Models\Artist;
use App\Models\Collection;
use App\Models\Genre;
use App\Models\Mix;
use App\Models\Share;
use App\Models\Track;
use App\Models\User;
use App\Services\Mixes\MixTracks;
use App\Services\Shares\ShareGrant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection as SupportCollection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A mix over HTTP (docs/mixes.md): the form in both directions, the page, the listing, the
 * three verbs on an existing mix, and the link that hands one to a guest.
 *
 * ONE OWNER: every route on an existing mix answers a stranger with a 404, never a 403 — nobody
 * else can know the id names a mix. Asserted once per route rather than once per trait, because a
 * route that forgot its request would still be green on a test of the trait.
 *
 * A LINK TO A MIX GRANTS WHAT THE MIX HOLDS, and only that: the page's rows and the stream
 * guard are asked about the same songs, including the one the size cut off.
 */
class MixPagesTest extends TestCase
{
    use RefreshDatabase;

    /** A complete, valid form body; tests override the field they are about. @return array<string, mixed> */
    private function body(array $overrides = []): array
    {
        return array_replace_recursive([
            'name' => 'Forgotten favourites',
            'description' => '',
            'sort' => 'random',
            'size' => 50,
            'rules' => [],
        ], $overrides);
    }

    // ---------------------------------------------------------------- the form

    public function test_the_create_form_offers_every_genre_and_artist(): void
    {
        $genre = Genre::factory()->create(['name' => 'Doom']);
        $artist = Artist::factory()->create(['name' => 'Candlemass']);

        $this->actingAs(User::factory()->create())
            ->get('/mixes/create')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Playlists/MixMetadata/MixMetadataPage')
                ->where('mix', null)
                ->where('genres', [['id' => $genre->id, 'name' => 'Doom']])
                ->where('artists', [['id' => $artist->id, 'name' => 'Candlemass']])
                ->where('sorts', ['random', 'newest', 'most-played', 'album'])
                ->where('maxSize', Mix::MAX_SIZE)
                ->where('defaultSize', Mix::DEFAULT_SIZE));
    }

    public function test_creating_a_mix_stores_only_the_rules_that_are_set_and_lands_on_it(): void
    {
        $user = User::factory()->create();
        $genre = Genre::factory()->create();

        $response = $this->actingAs($user)->post('/mixes', $this->body([
            'name' => '  Doom, rated  ',
            'description' => '   ',
            'sort' => 'newest',
            'size' => '25',
            // As a form posts them: numbers as strings, blanks as nulls (ConvertEmptyStringsToNull).
            'rules' => ['genres' => [$genre->id], 'minStars' => '4', 'yearFrom' => null, 'artists' => []],
        ]));

        $mix = Mix::query()->sole();
        $response->assertRedirect("/mixes/{$mix->id}")->assertSessionHas('type', 'success');

        $this->assertSame($user->id, $mix->user_id);
        $this->assertSame('Doom, rated', $mix->name);
        $this->assertNull($mix->description);
        $this->assertSame(MixSort::Newest, $mix->sort);
        $this->assertSame(25, $mix->size);
        $this->assertSame(['genres' => [$genre->id], 'minStars' => 4], $mix->rules);
        $this->assertGreaterThan(0, $mix->seed);
    }

    public function test_a_mix_with_no_rules_at_all_is_allowed(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/mixes', $this->body(['rules' => null]))
            ->assertSessionHasNoErrors();

        $this->assertSame([], Mix::query()->sole()->rules);
    }

    public function test_the_form_refuses_what_cannot_be_meant(): void
    {
        $user = User::factory()->create();
        Mix::factory()->for($user)->create(['name' => 'Taken']);

        $this->actingAs($user)
            ->post('/mixes', $this->body([
                'name' => 'Taken',
                'sort' => 'loudest',
                'size' => Mix::MAX_SIZE + 1,
                'rules' => [
                    'genres' => ['9f1d6b0e-0000-4000-8000-000000000000'],
                    'minStars' => 6,
                    'notPlayedDays' => 0,
                    'yearFrom' => 2000,
                    'yearTo' => 1990,
                    'bitrate' => 320,
                ],
            ]))
            ->assertSessionHasErrors([
                'name', 'sort', 'size', 'rules', 'rules.genres.0', 'rules.minStars', 'rules.notPlayedDays', 'rules.yearTo',
            ]);

        $this->assertSame(1, Mix::query()->count());
    }

    public function test_names_are_unique_per_owner_only(): void
    {
        Mix::factory()->create(['name' => 'Workout']);

        $this->actingAs(User::factory()->create())
            ->post('/mixes', $this->body(['name' => 'Workout']))
            ->assertSessionHasNoErrors();
    }

    public function test_the_edit_form_drops_ids_a_rescan_removed(): void
    {
        $user = User::factory()->create();
        $genre = Genre::factory()->create();
        $mix = Mix::factory()->for($user)->create([
            'rules' => ['genres' => [$genre->id, '9f1d6b0e-0000-4000-8000-000000000000'], 'minPlays' => 2],
        ]);

        $this->actingAs($user)
            ->get("/mixes/{$mix->id}/edit")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('mix.id', $mix->id)
                ->where('mix.rules.genres', [$genre->id])
                ->where('mix.rules.minPlays', 2));
    }

    public function test_the_owner_updates_a_mix_and_a_rename_onto_its_own_name_is_no_clash(): void
    {
        $user = User::factory()->create();
        $mix = Mix::factory()->for($user)->create(['name' => 'Mine', 'rules' => ['minStars' => 5]]);

        $this->actingAs($user)
            ->put("/mixes/{$mix->id}", $this->body(['name' => 'Mine', 'sort' => 'album', 'size' => 10, 'rules' => ['addedDays' => 30]]))
            ->assertRedirect("/mixes/{$mix->id}");

        $mix->refresh();
        $this->assertSame(MixSort::Album, $mix->sort);
        $this->assertSame(['addedDays' => 30], $mix->rules);
    }

    // ---------------------------------------------------------------- the page

    public function test_the_page_shows_the_songs_the_rules_come_to_in_the_mixs_order(): void
    {
        $user = User::factory()->create();
        $genre = Genre::factory()->create(['name' => 'Doom']);
        $older = Track::factory()->create(['genre_id' => $genre->id, 'modified_at' => now()->subDays(9), 'duration' => 100.0]);
        $newer = Track::factory()->create(['genre_id' => $genre->id, 'modified_at' => now()->subDays(2), 'duration' => 50.5]);
        Track::factory()->create();
        $mix = Mix::factory()->for($user)->create(['rules' => ['genres' => [$genre->id]], 'sort' => MixSort::Newest]);

        $this->actingAs($user)
            ->get("/mixes/{$mix->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Playlists/Mix/MixPage')
                ->where('mix.tracks', 2)
                ->where('mix.duration', 150.5)
                ->where('mix.sort', 'newest')
                ->where('mix.updatedAt', null)
                ->where('ruleNames.genres', [$genre->id => 'Doom'])
                ->where('tracks.0.id', $newer->id)
                ->where('tracks.0.entryId', $newer->id)
                ->where('tracks.0.streamUrl', "/music/songs/{$newer->id}/stream")
                ->where('tracks.1.id', $older->id)
                ->has('exportPresets')
                // A mix is music only, so its export dialog asks nothing about audiobooks — the
                // absence of this prop is what keeps that field off the page.
                ->missing('exportAudiobookPrefix'));
    }

    public function test_a_mix_is_its_owners_alone_and_every_route_says_not_found(): void
    {
        $mix = Mix::factory()->create();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->get("/mixes/{$mix->id}")->assertNotFound();
        $this->actingAs($stranger)->get("/mixes/{$mix->id}/edit")->assertNotFound();
        $this->actingAs($stranger)->put("/mixes/{$mix->id}", $this->body())->assertNotFound();
        $this->actingAs($stranger)->post("/mixes/{$mix->id}/shuffle")->assertNotFound();
        $this->actingAs($stranger)->get("/mixes/{$mix->id}/export")->assertNotFound();
        $this->actingAs($stranger)->delete("/mixes/{$mix->id}")->assertNotFound();

        $this->assertModelExists($mix);
    }

    public function test_a_guest_is_sent_to_log_in(): void
    {
        $mix = Mix::factory()->create();

        $this->get("/mixes/{$mix->id}")->assertRedirect('/login');
        $this->get('/mixes/create')->assertRedirect('/login');
    }

    public function test_the_listing_carries_the_readers_mixes_with_what_they_hold(): void
    {
        $user = User::factory()->create();
        Track::factory()->count(3)->create();
        Mix::factory()->for($user)->create(['name' => 'B side', 'size' => 2]);
        Mix::factory()->for($user)->create(['name' => 'A side', 'size' => 10, 'sort' => MixSort::Album]);
        Mix::factory()->create(['name' => 'Somebody elses']);

        $this->actingAs($user)
            ->get('/playlists')
            ->assertInertia(fn (Assert $page) => $page
                ->has('mixes', 2)
                ->where('mixes.0.name', 'A side')
                ->where('mixes.0.tracks', 3)
                ->where('mixes.0.sort', 'album')
                ->where('mixes.1.name', 'B side')
                ->where('mixes.1.tracks', 2));
    }

    // ---------------------------------------------------------------- the verbs

    public function test_reshuffling_draws_a_new_seed(): void
    {
        $user = User::factory()->create();
        $mix = Mix::factory()->for($user)->create(['seed' => 7]);
        // Out of the creating second, so a bumped `updated_at` would differ from `created_at`
        // (timestamps store whole seconds).
        $this->travel(2)->seconds();

        $this->actingAs($user)
            ->post("/mixes/{$mix->id}/shuffle")
            ->assertRedirect("/mixes/{$mix->id}")
            ->assertSessionHas('type', 'success');

        $this->assertNotSame(7, $mix->fresh()->seed);
        // A redraw is not an edit: the page keeps saying nothing has changed since it was made.
        $this->assertEquals($mix->created_at, $mix->fresh()->updated_at);
        $this->actingAs($user)
            ->get("/mixes/{$mix->id}")
            ->assertInertia(fn (Assert $page) => $page->where('mix.updatedAt', null));
    }

    public function test_deleting_a_mix_takes_its_links_and_no_songs(): void
    {
        $user = User::factory()->create();
        $track = Track::factory()->create();
        $mix = Mix::factory()->for($user)->create();
        $share = Share::factory()->ofMix($mix)->create(['user_id' => $user->id]);

        $this->actingAs($user)
            ->delete("/mixes/{$mix->id}")
            ->assertRedirect('/playlists');

        $this->assertModelMissing($mix);
        $this->assertModelMissing($share);
        $this->assertModelExists($track);
    }

    public function test_the_export_writes_the_songs_the_mix_holds_in_its_order(): void
    {
        $user = User::factory()->create();
        $first = Track::factory()->create(['path' => 'A/one.mp3', 'modified_at' => now()->subDay()]);
        $second = Track::factory()->create(['path' => 'B/two.mp3', 'modified_at' => now()->subDays(2)]);
        Track::factory()->create(['path' => 'C/cut.mp3', 'modified_at' => now()->subDays(3)]);
        $mix = Mix::factory()->for($user)->create(['name' => 'Neu/est', 'sort' => MixSort::Newest, 'size' => 2]);

        $response = $this->actingAs($user)->get("/mixes/{$mix->id}/export?prefix=")->assertOk();

        $this->assertSame("A/one.mp3\r\nB/two.mp3\r\n", $response->getContent());
        $this->assertStringContainsString('Neu_est.m3u', (string) $response->headers->get('Content-Disposition'));
        $this->assertNotSame($first->id, $second->id);
    }

    // ---------------------------------------------------------------- sharing

    public function test_the_owner_may_share_a_mix_and_nobody_else_may(): void
    {
        $owner = User::factory()->create();
        $mix = Mix::factory()->for($owner)->create();

        $this->actingAs(User::factory()->create())
            ->postJson('/shares', ['subject' => 'mix', 'id' => $mix->id])
            ->assertJsonValidationErrorFor('id');

        $this->actingAs($owner)
            ->postJson('/shares', ['subject' => 'mix', 'id' => $mix->id])
            ->assertOk();

        $share = Share::query()->sole();
        $this->assertSame($mix->id, $share->mix_id);
        $this->assertNull($share->playlist_id);
    }

    public function test_a_link_plays_what_the_mix_holds_and_nothing_its_size_cut_off(): void
    {
        $owner = User::factory()->create();
        $kept = Track::factory()->create(['modified_at' => now()->subDay()]);
        $alsoKept = Track::factory()->create(['modified_at' => now()->subDays(2)]);
        $cut = Track::factory()->create(['modified_at' => now()->subDays(3)]);
        $chapter = Track::factory()->audiobook()->create(['modified_at' => now()]);
        $mix = Mix::factory()->for($owner)->create(['name' => 'Fresh', 'sort' => MixSort::Newest, 'size' => 2]);
        $share = Share::factory()->ofMix($mix)->create(['user_id' => $owner->id]);

        $this->get("/s/{$share->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('share.kind', 'mix')
                ->where('subject.name', 'Fresh')
                ->where('subject.songs', 2)
                ->where('tracks', fn (SupportCollection $tracks) => $tracks->pluck('id')->all() === [$kept->id, $alsoKept->id])
                ->where('tracks.0.streamUrl', "/s/{$share->id}/tracks/{$kept->id}/stream"));

        // The guard agrees song for song — the cut-off song passes the (empty) rules and is
        // still refused, which is the case a rules-only grant would get wrong.
        $grant = ShareGrant::for($share);
        $this->assertTrue($grant->contains($kept->id));
        $this->assertTrue($grant->contains($alsoKept->id));
        $this->assertFalse($grant->contains($cut->id));
        $this->assertFalse($grant->contains($chapter->id));
    }

    public function test_a_shared_mix_follows_its_owners_reshuffle(): void
    {
        $owner = User::factory()->create();
        $genre = Genre::factory()->create();
        $artist = Artist::factory()->create();
        $record = Collection::factory()->create();
        Track::factory()->count(30)->create(['genre_id' => $genre->id, 'artist_id' => $artist->id, 'collection_id' => $record->id]);
        $mix = Mix::factory()->for($owner)->create(['size' => 5, 'seed' => 1]);
        $share = Share::factory()->ofMix($mix)->create(['user_id' => $owner->id]);

        $before = ShareGrant::for($share->fresh())->tracks();
        $mix->update(['seed' => 2]);
        $after = ShareGrant::for($share->fresh())->tracks();

        $this->assertSame(array_column($after, 'id'), MixTracks::for($mix->fresh())->ids());
        $this->assertNotSame(array_column($before, 'id'), array_column($after, 'id'));
    }

    public function test_one_share_instance_resolves_its_mix_once_and_a_re_read_row_resolves_again(): void
    {
        /*
         * A guest page asks the grant through five services, each holding the route's one Share —
         * and for a mix every fresh grant would rank the whole draw again. So the grant is kept per
         * INSTANCE, and a re-read row is a new instance: the reshuffle test above relies on that.
         */
        $share = Share::factory()->ofMix(Mix::factory()->create())->create();

        $this->assertSame(ShareGrant::for($share), ShareGrant::for($share));
        $this->assertNotSame(ShareGrant::for($share), ShareGrant::for($share->fresh()));
    }

    public function test_only_the_owner_is_sent_from_the_link_to_the_mixs_own_page(): void
    {
        $owner = User::factory()->create();
        $mix = Mix::factory()->for($owner)->create();
        $share = Share::factory()->ofMix($mix)->create(['user_id' => $owner->id]);

        $this->actingAs($owner)->get("/s/{$share->id}")->assertRedirect("/mixes/{$mix->id}");

        // Anybody else signed in gets the guest page, since the mix's own page is a 404 for them.
        $this->actingAs(User::factory()->create())->get("/s/{$share->id}")->assertOk();
    }
}
