<?php

namespace App\Http\Controllers\Playlists;

use App\Http\Controllers\Controller;
use App\Http\Requests\Playlists\AddPlaylistCollaboratorRequest;
use App\Http\Requests\Playlists\RemovePlaylistCollaboratorRequest;
use App\Models\Playlist;
use App\Models\Share;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Who besides its owner may edit a playlist — adding a person at
 * `POST /playlists/{playlist}/collaborators` and taking one off (or leaving) at
 * `DELETE /playlists/{playlist}/collaborators/{collaborator}`. Both are pressed on the
 * playlist's edit page, which lists the people (docs/playlists.md → "Editing together").
 *
 * Nothing here validates or authorizes; the two requests carry who may do which.
 */
class PlaylistCollaboratorController extends Controller
{
    /**
     * Add the named account, and land back on the edit page with the list grown.
     *
     * `syncWithoutDetaching` rather than `attach`: the request has already refused somebody who
     * is on the list, but two presses racing past that check would otherwise meet the pivot's
     * unique index as a 500. Syncing makes the second one a no-op.
     */
    public function store(AddPlaylistCollaboratorRequest $request, Playlist $playlist): RedirectResponse
    {
        $collaborator = $request->collaborator();

        $playlist->collaborators()->syncWithoutDetaching([$collaborator->id]);

        return back()->with([
            'message' => __('flash.playlist.collaborator_added', ['user' => $collaborator->name, 'playlist' => $playlist->name]),
            'type' => 'success',
        ]);
    }

    /**
     * Take the person off, together with every share link THEY minted for this playlist.
     *
     * THE LINKS GO WITH THE ACCESS. A share is a capability resolved per request, so a link a
     * collaborator sent would otherwise keep playing the playlist to whoever holds it after its
     * owner had taken them off — and the owner cannot see or revoke it, because it is listed
     * only on the minter's own dashboard. One transaction, so nobody is left removed with
     * their links still live.
     *
     * Somebody who LEFT lands on the listing (the edit page they pressed it on is no longer
     * theirs and would 404); an owner removing somebody stays on the edit page.
     */
    public function destroy(RemovePlaylistCollaboratorRequest $request, Playlist $playlist, User $collaborator): RedirectResponse
    {
        DB::transaction(function () use ($playlist, $collaborator): void {
            $playlist->collaborators()->detach($collaborator->id);

            Share::query()
                ->where('playlist_id', $playlist->id)
                ->where('user_id', $collaborator->id)
                ->delete();
        });

        if ($request->isLeaving()) {
            return to_route('playlists')->with([
                'message' => __('flash.playlist.collaborator_left', ['playlist' => $playlist->name]),
                'type' => 'success',
            ]);
        }

        return back()->with([
            'message' => __('flash.playlist.collaborator_removed', ['user' => $collaborator->name, 'playlist' => $playlist->name]),
            'type' => 'success',
        ]);
    }
}
