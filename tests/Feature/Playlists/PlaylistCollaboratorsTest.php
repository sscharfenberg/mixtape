<?php

namespace Tests\Feature\Playlists;

use App\Models\Playlist;
use App\Models\PlaylistTrack;
use App\Models\Share;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection as SupportCollection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Editing a playlist together (docs/playlists.md → "Editing together").
 *
 * WHAT A COLLABORATOR MAY DO is everything but delete — so this file walks the playlist routes as
 * one and asserts each answers as it would for the owner, and that delete alone refuses (with a
 * 403, because they can see the playlist, where a stranger still gets a 404).
 *
 * WHO MAY CHANGE THE LIST OF PEOPLE: any editor adds; the owner removes anybody; a collaborator
 * removes only themselves — and a removal takes the share links that person minted for the
 * playlist with it.
 *
 * EVERY READER OF "MY PLAYLISTS" SEES A SHARED ONE: the listing (in its own list, carrying its
 * owner), the shared `playlists` prop the add-to-playlist selects read, a detail page's
 * `addablePlaylists`, the search, and the share mint. A collaborator meeting a playlist in one of
 * those and being refused it in another is the failure this file exists to catch.
 */
class PlaylistCollaboratorsTest extends TestCase
{
    use RefreshDatabase;

    /** An owner, one of their playlists, and a second account already collaborating on it. */
    private function sharedPlaylist(string $name = 'Roadtrip'): array
    {
        $owner = User::factory()->create(['name' => 'owner']);
        $collaborator = User::factory()->create(['name' => 'helper']);
        $playlist = Playlist::factory()->for($owner)->create(['name' => $name]);
        $playlist->collaborators()->attach($collaborator->id);

        return [$owner, $collaborator, $playlist];
    }

    // ---------------------------------------------------------------- adding

    public function test_the_owner_adds_a_person_by_their_username(): void
    {
        $owner = User::factory()->create();
        $friend = User::factory()->create(['name' => 'friend']);
        $playlist = Playlist::factory()->for($owner)->create();

        $this->actingAs($owner)
            ->from("/playlists/{$playlist->id}/edit")
            // Trimmed first: a pasted "friend " is the account "friend".
            ->post("/playlists/{$playlist->id}/collaborators", ['name' => ' friend '])
            ->assertRedirect("/playlists/{$playlist->id}/edit")
            ->assertSessionHas('message', fn (string $message): bool => str_contains($message, 'friend'));

        $this->assertDatabaseHas('playlist_collaborators', ['playlist_id' => $playlist->id, 'user_id' => $friend->id]);
    }

    public function test_a_collaborator_may_add_a_further_person(): void
    {
        [, $collaborator, $playlist] = $this->sharedPlaylist();
        $third = User::factory()->create(['name' => 'third']);

        $this->actingAs($collaborator)
            ->post("/playlists/{$playlist->id}/collaborators", ['name' => 'third'])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('playlist_collaborators', ['playlist_id' => $playlist->id, 'user_id' => $third->id]);
    }

    public function test_a_stranger_cannot_add_anybody_and_learns_nothing(): void
    {
        $playlist = Playlist::factory()->create();
        $stranger = User::factory()->create(['name' => 'stranger']);

        $this->actingAs($stranger)
            ->post("/playlists/{$playlist->id}/collaborators", ['name' => 'stranger'])
            ->assertNotFound();

        $this->assertDatabaseCount('playlist_collaborators', 0);
    }

    public function test_it_refuses_a_name_that_is_blank_unknown_the_owner_or_already_on_it(): void
    {
        [$owner, , $playlist] = $this->sharedPlaylist();
        $url = "/playlists/{$playlist->id}/collaborators";

        foreach ([
            '' => 'Bitte gib den Benutzernamen der Person ein.',
            'nobody' => 'Es gibt kein Konto mit diesem Benutzernamen.',
            'owner' => 'Diesem Konto gehört die Wiedergabeliste bereits.',
            'helper' => 'Diese Person bearbeitet die Wiedergabeliste bereits mit.',
        ] as $name => $message) {
            $this->actingAs($owner)
                ->post($url, ['name' => $name])
                ->assertSessionHasErrors(['name' => $message]);
        }

        // An array body is a 422 with a field error, not a 500 from trimming it.
        $this->actingAs($owner)->postJson($url, ['name' => ['x']])->assertUnprocessable();

        $this->assertDatabaseCount('playlist_collaborators', 1);
    }

    // ---------------------------------------------------------------- what a collaborator may do

    public function test_a_collaborator_may_open_rename_fill_reorder_prune_and_export_it(): void
    {
        [, $collaborator, $playlist] = $this->sharedPlaylist();
        [$one, $two] = Track::factory()->count(2)->create()->all();
        $first = PlaylistTrack::factory()->for($playlist)->for($one)->create(['position' => 0]);
        $second = PlaylistTrack::factory()->for($playlist)->for($two)->create(['position' => 1]);
        $added = Track::factory()->create();

        $this->actingAs($collaborator);

        $this->get("/playlists/{$playlist->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('access', ['owned' => false, 'owner' => 'owner', 'collaborators' => 1])
                ->etc());
        $this->get("/playlists/{$playlist->id}/edit")->assertOk();
        $this->put("/playlists/{$playlist->id}", ['name' => 'Renamed', 'description' => null])->assertSessionHasNoErrors();
        $this->post("/playlists/{$playlist->id}/tracks", ['tracks' => [$added->id]])->assertSessionHasNoErrors();
        $this->put("/playlists/{$playlist->id}/tracks/order", ['ids' => [$second->id, $first->id, PlaylistTrack::query()->where('track_id', $added->id)->value('id')]])
            ->assertSessionHasNoErrors();
        $this->delete("/playlists/{$playlist->id}/tracks/{$first->id}")->assertSessionHasNoErrors();
        $this->get("/playlists/{$playlist->id}/export")->assertOk();

        $this->assertSame('Renamed', $playlist->fresh()->name);
        // Still the owner's: a collaborator's save never moves the playlist into their account.
        $this->assertSame($playlist->user_id, $playlist->fresh()->user_id);
        $this->assertSame(
            [$two->id, $added->id],
            PlaylistTrack::query()->where('playlist_id', $playlist->id)->orderBy('position')->pluck('track_id')->all()
        );
    }

    public function test_a_collaborator_may_not_delete_it_and_is_told_so_honestly(): void
    {
        [, $collaborator, $playlist] = $this->sharedPlaylist();

        // 403, not the stranger's 404: they have the playlist open, so its existence is no secret.
        $this->actingAs($collaborator)->delete("/playlists/{$playlist->id}")->assertForbidden();
        $this->actingAs(User::factory()->create())->delete("/playlists/{$playlist->id}")->assertNotFound();

        $this->assertDatabaseHas('playlists', ['id' => $playlist->id]);
    }

    public function test_a_rename_clashes_with_the_owners_names_not_the_collaborators(): void
    {
        [$owner, $collaborator, $playlist] = $this->sharedPlaylist();
        Playlist::factory()->for($owner)->create(['name' => 'Taken by owner']);
        Playlist::factory()->for($collaborator)->create(['name' => 'Mine elsewhere']);

        // The owner's name is the clash, told in the owner's name rather than "you already have…".
        $this->actingAs($collaborator)
            ->put("/playlists/{$playlist->id}", ['name' => 'Taken by owner'])
            ->assertSessionHasErrors(['name' => 'owner hat bereits eine Wiedergabeliste mit diesem Namen.']);

        // The collaborator's own list of the same name is in another account, so no clash.
        $this->actingAs($collaborator)
            ->put("/playlists/{$playlist->id}", ['name' => 'Mine elsewhere'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Mine elsewhere', $playlist->fresh()->name);
    }

    public function test_the_edit_page_lists_the_people_and_who_owns_it(): void
    {
        [$owner, $collaborator, $playlist] = $this->sharedPlaylist();

        $this->actingAs($owner)
            ->get("/playlists/{$playlist->id}/edit")
            ->assertInertia(fn (Assert $page) => $page
                ->where('access', [
                    'owned' => true,
                    'owner' => 'owner',
                    'collaborators' => 1,
                    'people' => [['id' => $collaborator->id, 'name' => 'helper']],
                ])
                ->etc());
    }

    // ---------------------------------------------------------------- removing and leaving

    public function test_the_owner_removes_a_person_and_the_links_they_sent_go_with_them(): void
    {
        [$owner, $collaborator, $playlist] = $this->sharedPlaylist();
        $theirs = Share::factory()->for($collaborator)->ofPlaylist($playlist)->create();
        $ownersOwn = Share::factory()->for($owner)->ofPlaylist($playlist)->create();
        $elsewhere = Share::factory()->for($collaborator)->ofSong()->create();

        $this->actingAs($owner)
            ->from("/playlists/{$playlist->id}/edit")
            ->delete("/playlists/{$playlist->id}/collaborators/{$collaborator->id}")
            ->assertRedirect("/playlists/{$playlist->id}/edit");

        $this->assertDatabaseMissing('playlist_collaborators', ['user_id' => $collaborator->id]);
        // Their link to THIS playlist stops; the owner's own link and their other links do not.
        $this->assertDatabaseMissing('shares', ['id' => $theirs->id]);
        $this->assertDatabaseHas('shares', ['id' => $ownersOwn->id]);
        $this->assertDatabaseHas('shares', ['id' => $elsewhere->id]);
        // And the playlist is closed to them from then on.
        $this->actingAs($collaborator)->get("/playlists/{$playlist->id}")->assertNotFound();
    }

    public function test_a_collaborator_may_leave_and_lands_on_the_listing(): void
    {
        [, $collaborator, $playlist] = $this->sharedPlaylist();

        // The listing, not `back()`: the edit page they pressed it on is no longer theirs.
        $this->actingAs($collaborator)
            ->from("/playlists/{$playlist->id}/edit")
            ->delete("/playlists/{$playlist->id}/collaborators/{$collaborator->id}")
            ->assertRedirect('/playlists');

        $this->assertDatabaseCount('playlist_collaborators', 0);
    }

    public function test_a_collaborator_may_not_take_somebody_else_off(): void
    {
        [, $collaborator, $playlist] = $this->sharedPlaylist();
        $other = User::factory()->create();
        $playlist->collaborators()->attach($other->id);

        // 403: the page listed that person beside them, so the refusal discloses nothing.
        $this->actingAs($collaborator)
            ->delete("/playlists/{$playlist->id}/collaborators/{$other->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('playlist_collaborators', ['user_id' => $other->id]);
    }

    public function test_a_stranger_or_somebody_not_on_it_answers_404(): void
    {
        [$owner, $collaborator, $playlist] = $this->sharedPlaylist();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->delete("/playlists/{$playlist->id}/collaborators/{$collaborator->id}")
            ->assertNotFound();
        // The owner is never a collaborator row, and neither is an account that was never added.
        $this->actingAs($owner)
            ->delete("/playlists/{$playlist->id}/collaborators/{$stranger->id}")
            ->assertNotFound();

        $this->assertDatabaseCount('playlist_collaborators', 1);
    }

    public function test_the_list_of_people_goes_with_the_playlist_and_with_an_account(): void
    {
        [, $collaborator, $playlist] = $this->sharedPlaylist();
        $other = Playlist::factory()->create();
        $other->collaborators()->attach($collaborator->id);

        $playlist->delete();
        $this->assertDatabaseMissing('playlist_collaborators', ['playlist_id' => $playlist->id]);

        $collaborator->delete();
        $this->assertDatabaseCount('playlist_collaborators', 0);
    }

    // ---------------------------------------------------------------- every reader of "my playlists"

    public function test_the_listing_keeps_shared_playlists_in_a_list_of_their_own_with_their_owner(): void
    {
        [$owner, $collaborator, $playlist] = $this->sharedPlaylist('Zebra');
        Playlist::factory()->for($collaborator)->create(['name' => 'My own']);
        Playlist::factory()->for($owner)->create(['name' => 'Not shared']);

        $this->actingAs($collaborator)
            ->get('/playlists')
            ->assertInertia(fn (Assert $page) => $page
                ->where('ownPlaylists', fn (SupportCollection $rows): bool => $rows->pluck('name')->all() === ['My own']
                    && $rows->first()['owner'] === null)
                ->where('sharedPlaylists.0.id', $playlist->id)
                ->where('sharedPlaylists.0.owner', 'owner')
                ->where('sharedPlaylists.0.collaborators', 1)
                ->count('sharedPlaylists', 1)
                // The SHARED offer survives on this page too: the listing's own list must not
                // be sent under its name, or the queue's add dialog here would lose "Zebra".
                ->where('playlists', fn (SupportCollection $offer): bool => $offer->pluck('name')->all() === ['My own', 'Zebra']));

        // The owner sees the same playlist as their own, with its one collaborator counted.
        $this->actingAs($owner)
            ->get('/playlists')
            ->assertInertia(fn (Assert $page) => $page
                ->where('ownPlaylists', fn (SupportCollection $rows): bool => $rows->firstWhere('name', 'Zebra')['collaborators'] === 1)
                ->count('sharedPlaylists', 0));
    }

    public function test_the_add_to_playlist_offer_holds_shared_playlists_after_the_readers_own(): void
    {
        [, $collaborator, $playlist] = $this->sharedPlaylist('Aardvark');
        $own = Playlist::factory()->for($collaborator)->create(['name' => 'Zulu']);
        $song = Track::factory()->create();

        $this->actingAs($collaborator)
            ->get("/music/songs/{$song->id}")
            ->assertInertia(fn (Assert $page) => $page
                // Own first, whatever the alphabet says; the shared one says whose it is.
                ->where('playlists', [
                    ['id' => $own->id, 'name' => 'Zulu', 'owner' => null],
                    ['id' => $playlist->id, 'name' => 'Aardvark', 'owner' => 'owner'],
                ])
                // Ids only, in no promised order — the select orders by the list above.
                ->where('addablePlaylists', fn (SupportCollection $ids): bool => $ids->sort()->values()->all() === collect([$own->id, $playlist->id])->sort()->values()->all())
                ->etc());
    }

    public function test_search_finds_a_shared_playlist(): void
    {
        [, $collaborator, $playlist] = $this->sharedPlaylist('Blackout');

        $this->actingAs($collaborator)
            ->getJson('/search?q=black&kinds=playlist')
            ->assertOk()
            ->assertJsonPath('groups.0.rows.0.href', "/playlists/{$playlist->id}");
    }

    public function test_a_collaborator_may_share_it(): void
    {
        [, $collaborator, $playlist] = $this->sharedPlaylist();

        $this->actingAs($collaborator)
            ->postJson('/shares', ['subject' => 'playlist', 'id' => $playlist->id])
            ->assertSuccessful();

        $this->assertDatabaseHas('shares', ['playlist_id' => $playlist->id, 'user_id' => $collaborator->id]);
    }
}
