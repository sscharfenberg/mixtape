<?php

namespace Tests\Feature\Playlists;

use App\Http\Requests\Playlists\ReorderPlaylistTracksRequest;
use App\Models\Playlist;
use App\Models\PlaylistTrack;
use App\Models\Track;
use App\Models\User;
use App\Services\Playlists\PlaylistAdditions;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * `PUT /playlists/{playlist}/tracks/order` — the running order inside one playlist, written by
 * the detail page's drag handles.
 *
 * The sibling of ReorderPlaylistsTest one level down, and the differences are what this file
 * is really about. Ownership is split across both halves: the PLAYLIST is authorized (404, so
 * a guessed uuid cannot confirm it exists) while each ENTRY is validated against it, so a
 * foreign entry id is a 422 on the field rather than a 404 on the request. And the ids are
 * pivot ids, not track ids — a track may sit in a playlist twice, so a track id does not
 * identify a position.
 *
 * The two invariants worth pinning are the ones a reader would notice going wrong: positions
 * come back CONTIGUOUS from 0, and a reorder counts as CHANGING the playlist — the query
 * builder fires no model events, so the controller has to touch the parent by hand or the one
 * edit that changes what a playlist is would be the only one its date ignored.
 *
 * Two costs are pinned as well, because the endpoint is open to every editor 60 times a minute:
 * checking the ids is ONE read however long the order (a per-id `exists` rule made a 673-chapter
 * playlist 673 queries), and a body past the bound is refused on its length before any id in it
 * is examined. And because a playlist has several editors, an entry removed between validation
 * and the write must not leave a gap behind.
 */
class ReorderPlaylistTracksTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_login(): void
    {
        $playlist = Playlist::factory()->create();

        $this->put("/playlists/{$playlist->id}/tracks/order", ['ids' => []])->assertRedirect('/login');
    }

    public function test_it_renumbers_the_entries_in_the_order_sent(): void
    {
        [$reader, $playlist, $entries] = $this->playlistOf(3);

        $reordered = [$entries[2]->id, $entries[0]->id, $entries[1]->id];

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", ['ids' => $reordered])
            ->assertRedirect();

        foreach ($reordered as $position => $id) {
            $this->assertSame($position, PlaylistTrack::query()->findOrFail($id)->position);
        }
    }

    public function test_positions_come_back_contiguous_from_zero(): void
    {
        // The migration calls `position` contiguous and the page renders by it, so a gap would
        // be a silent divergence between what is stored and what anything else assumes.
        [$reader, $playlist, $entries] = $this->playlistOf(4, startAt: 10);

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", [
                'ids' => collect($entries)->pluck('id')->all(),
            ])
            ->assertRedirect();

        $this->assertSame(
            [0, 1, 2, 3],
            PlaylistTrack::query()->where('playlist_id', $playlist->id)->orderBy('position')->pluck('position')->all()
        );
    }

    public function test_a_reorder_counts_as_changing_the_playlist(): void
    {
        /*
         * PlaylistTrack::$touches does NOT fire here: the controller renumbers through the
         * query builder, which raises no model events. Without the explicit touch, dragging a
         * playlist into a different order — the one edit that changes what it actually is —
         * would be the only change its "changed" date never noticed, on both playlist pages.
         */
        [$reader, $playlist, $entries] = $this->playlistOf(2);
        $before = $playlist->fresh()->updated_at;

        $this->travel(1)->minute();
        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", [
                'ids' => [$entries[1]->id, $entries[0]->id],
            ])
            ->assertRedirect();

        $this->assertTrue($playlist->fresh()->updated_at->greaterThan($before));
    }

    public function test_a_strangers_playlist_answers_404_rather_than_403(): void
    {
        // The disclosure rule the whole area follows: 403 would confirm the playlist exists.
        [, $playlist, $entries] = $this->playlistOf(2);

        $this->actingAs(User::factory()->create())
            ->put("/playlists/{$playlist->id}/tracks/order", [
                'ids' => [$entries[1]->id, $entries[0]->id],
            ])
            ->assertNotFound();

        // And nothing moved.
        $this->assertSame(0, PlaylistTrack::query()->findOrFail($entries[0]->id)->position);
    }

    public function test_an_entry_of_another_playlist_is_rejected(): void
    {
        // A 422 on the field rather than a 404 on the request: the playlist in the URL is the
        // reader's, so the request is legitimate — one of its ids simply is not one of theirs.
        [$reader, $playlist, $entries] = $this->playlistOf(2);
        $other = Playlist::factory()->create(['user_id' => $reader->id, 'name' => 'Elsewhere']);
        $foreign = PlaylistTrack::factory()->create(['playlist_id' => $other->id]);

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", [
                'ids' => [$entries[1]->id, $foreign->id],
            ])
            ->assertSessionHasErrors('ids.1');

        // NOTHING WAS RENUMBERED, and the row asserted on has to be one the rejected order would
        // have MOVED: `$entries[1]` is sent first, so a request that got through would put it at
        // position 0. Asserting on a row the order leaves where it already was proves nothing.
        $this->assertSame(1, PlaylistTrack::query()->findOrFail($entries[1]->id)->position);
        // …and the foreign entry keeps its own playlist's numbering.
        $this->assertSame($foreign->position, $foreign->fresh()->position);
    }

    public function test_a_partial_ordering_is_rejected(): void
    {
        // Renumbering only what was sent would leave the rest on their old numbers, interleaved
        // with the new ones — an order the reader never asked for and cannot see the logic of.
        [$reader, $playlist, $entries] = $this->playlistOf(3);

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", [
                'ids' => [$entries[1]->id, $entries[0]->id],
            ])
            ->assertSessionHasErrors('ids');
    }

    public function test_a_repeated_id_is_rejected(): void
    {
        // On the first copy: `distinct` flags every copy, and validation stops at the first
        // field that fails (the bound's reason — see the request).
        [$reader, $playlist, $entries] = $this->playlistOf(2);

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", [
                'ids' => [$entries[0]->id, $entries[0]->id],
            ])
            ->assertSessionHasErrors('ids.0');
    }

    public function test_a_stale_order_fails_on_the_entry_that_has_gone(): void
    {
        // A collaborator removed a row after this tab rendered: the order is one id longer than
        // the playlist, and the id that went is the one that says so.
        [$reader, $playlist, $entries] = $this->playlistOf(2);

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", [
                'ids' => [$entries[1]->id, $entries[0]->id, (string) Str::uuid7()],
            ])
            ->assertSessionHasErrors('ids.2');

        $this->assertSame(1, $entries[1]->fresh()->position);
    }

    public function test_an_order_past_the_bound_is_refused_on_its_length_alone(): void
    {
        [$reader, $playlist, $entries] = $this->playlistOf(2);
        $ids = array_map(fn (): string => (string) Str::uuid7(), range(0, PlaylistAdditions::MAX_TRACKS));

        $response = $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", ['ids' => $ids])
            ->assertSessionHasErrors('ids');

        // Refused on `ids` and nothing else: not one of the ten thousand ids was examined.
        $this->assertSame(['ids'], array_keys(session('errors')->getBag('default')->messages()));
        $this->assertSame(0, $entries[0]->fresh()->position);
    }

    public function test_the_bound_never_falls_below_the_playlists_own_size(): void
    {
        // Nothing stops a playlist growing past one add through several, and its own complete
        // order must still be accepted.
        $reader = User::factory()->create();
        $playlist = Playlist::factory()->create(['user_id' => $reader->id]);
        $track = Track::factory()->create();
        $count = PlaylistAdditions::MAX_TRACKS + 1;

        foreach (array_chunk(range(0, $count - 1), 500) as $chunk) {
            PlaylistTrack::insert(array_map(fn (int $position): array => [
                'id' => (string) Str::uuid7(),
                'playlist_id' => $playlist->id,
                'track_id' => $track->id,
                'position' => $position,
                'created_at' => now(),
            ], $chunk));
        }

        $ids = PlaylistTrack::query()->where('playlist_id', $playlist->id)->orderByDesc('position')->pluck('id')->all();

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", ['ids' => $ids])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, PlaylistTrack::query()->findOrFail($ids[0])->position);
    }

    public function test_checking_the_ids_costs_the_same_reads_however_long_the_order(): void
    {
        // A per-id `exists` rule was one query per entry. Reading the playlist's entries once
        // makes the number of reads a constant rather than a function of the playlist's length.
        $short = $this->entryReadsToReorder(3);

        $this->assertGreaterThan(0, $short, 'the listener saw no reads at all, so it measures nothing');
        $this->assertSame($short, $this->entryReadsToReorder(30));
    }

    public function test_an_entry_removed_between_validation_and_the_write_leaves_no_gap(): void
    {
        /*
         * The order [C, B, A] was valid when checked; then another editor removed B (the
         * playlist became A0 C1). Renumbering the three ids sent would write C0, A2 — a gap
         * where B was. Writing the order over what the playlist holds under the lock gives C0 A1.
         */
        [$reader, $playlist, $entries] = $this->playlistOf(3);

        $this->app->afterResolving(ReorderPlaylistTracksRequest::class, function () use ($entries): void {
            DB::table('playlist_tracks')->where('id', $entries[1]->id)->delete();
            DB::table('playlist_tracks')->where('id', $entries[2]->id)->update(['position' => 1]);
        });

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", [
                'ids' => [$entries[2]->id, $entries[1]->id, $entries[0]->id],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            [$entries[2]->id => 0, $entries[0]->id => 1],
            PlaylistTrack::query()->where('playlist_id', $playlist->id)->orderBy('position')->pluck('position', 'id')->all(),
        );
    }

    public function test_an_entry_appended_between_validation_and_the_write_keeps_its_place_at_the_end(): void
    {
        // The other half of the same race: an add lands after the check. The order sent is
        // applied, and the newcomer follows it rather than colliding with one of its numbers.
        [$reader, $playlist, $entries] = $this->playlistOf(2);
        $late = null;

        $this->app->afterResolving(ReorderPlaylistTracksRequest::class, function () use ($playlist, &$late): void {
            $late = PlaylistTrack::factory()->create([
                'playlist_id' => $playlist->id,
                'track_id' => Track::factory()->create()->id,
                'position' => 2,
            ]);
        });

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", [
                'ids' => [$entries[1]->id, $entries[0]->id],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            [$entries[1]->id => 0, $entries[0]->id => 1, $late->id => 2],
            PlaylistTrack::query()->where('playlist_id', $playlist->id)->orderBy('position')->pluck('position', 'id')->all(),
        );
    }

    /**
     * How many SELECTs against `playlist_tracks` one complete reorder of `$count` entries costs.
     *
     * Only reads are counted: the renumbering's one UPDATE per entry is the write itself, not
     * the validation this is measuring.
     */
    private function entryReadsToReorder(int $count): int
    {
        // One track for every entry: the factory's unique genre names run out long before the
        // longer playlist does, and what is measured here is entries, not tracks.
        $reader = User::factory()->create();
        $playlist = Playlist::factory()->create(['user_id' => $reader->id]);
        $track = Track::factory()->create();
        $entries = array_map(fn (int $position): PlaylistTrack => PlaylistTrack::factory()->create([
            'playlist_id' => $playlist->id, 'track_id' => $track->id, 'position' => $position,
        ]), range(0, $count - 1));
        $reads = 0;

        DB::listen(function (QueryExecuted $query) use (&$reads): void {
            if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'playlist_tracks')) {
                $reads++;
            }
        });

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", [
                'ids' => array_reverse(collect($entries)->pluck('id')->all()),
            ])
            ->assertSessionHasNoErrors();

        return $reads;
    }

    public function test_the_same_track_twice_can_still_be_reordered(): void
    {
        // The reason the ids are PIVOT ids: a track id would name two rows here, and the two
        // are genuinely at different positions.
        $reader = User::factory()->create();
        $playlist = Playlist::factory()->create(['user_id' => $reader->id]);
        $track = Track::factory()->create();
        $first = PlaylistTrack::factory()->create([
            'playlist_id' => $playlist->id, 'track_id' => $track->id, 'position' => 0,
        ]);
        $second = PlaylistTrack::factory()->create([
            'playlist_id' => $playlist->id, 'track_id' => $track->id, 'position' => 1,
        ]);

        $this->actingAs($reader)
            ->put("/playlists/{$playlist->id}/tracks/order", ['ids' => [$second->id, $first->id]])
            ->assertRedirect();

        $this->assertSame(0, $second->fresh()->position);
        $this->assertSame(1, $first->fresh()->position);
    }

    /**
     * A reader, a playlist of theirs, and `$count` entries at known positions.
     *
     * `startAt` exists for the contiguity test: entries that begin at 10 prove the renumbering
     * writes 0..n-1 rather than merely preserving whatever spacing it was handed.
     *
     * @return array{0: User, 1: Playlist, 2: array<int, PlaylistTrack>}
     */
    private function playlistOf(int $count, int $startAt = 0): array
    {
        $reader = User::factory()->create();
        $playlist = Playlist::factory()->create(['user_id' => $reader->id]);

        $entries = [];
        foreach (range(0, $count - 1) as $index) {
            $entries[] = PlaylistTrack::factory()->create([
                'playlist_id' => $playlist->id,
                'track_id' => Track::factory()->create()->id,
                'position' => $startAt + $index,
            ]);
        }

        return [$reader, $playlist, $entries];
    }
}
