<?php

namespace App\Http\Requests\Playlists\Concerns;

use App\Models\Playlist;
use Symfony\Component\HttpFoundation\Response;

/**
 * "The reader may edit this playlist" — its owner or one of its collaborators — for every request
 * that takes a playlist from the URL, except deleting it ({@see AuthorizesPlaylistOwnership}).
 *
 * A collaborator may do everything to a playlist but delete it (docs/playlists.md → "Editing
 * together"): open it, rename it, reorder and change its tracks, export it, share it and name
 * further collaborators. So this, not ownership, is the guard almost every playlist route
 * wants, and Playlist::isEditableBy is the one definition of it.
 *
 * The model arrives already resolved: route-model binding is substituted in middleware, before
 * the controller — and therefore before this request — is constructed, so
 * `$this->route('playlist')` is the Playlist itself rather than an id.
 *
 * A trait, not a parent class, for the reason {@see ValidatesPlaylistMetadata} records: the edit
 * form needs this and no fields, the save needs this AND the fields, and one chain cannot serve
 * both.
 */
trait AuthorizesPlaylistAccess
{
    /** The routed playlist must be one the caller owns or collaborates on. */
    public function authorize(): bool
    {
        $playlist = $this->route('playlist');

        return $playlist instanceof Playlist && $playlist->isEditableBy($this->user());
    }

    /**
     * 404, not the FormRequest default of 403.
     *
     * This box is deliberately reachable from the internet and shared with family and friends,
     * and "you may not edit that" confirms the playlist EXISTS — enough to walk the id space and
     * learn what other people keep. A 404 answers the same way whether the playlist never
     * existed or simply isn't one the caller may touch.
     */
    protected function failedAuthorization(): never
    {
        abort(Response::HTTP_NOT_FOUND);
    }

    /** The playlist this request is about, for the rules and the controller. */
    protected function editedPlaylist(): ?Playlist
    {
        $playlist = $this->route('playlist');

        return $playlist instanceof Playlist ? $playlist : null;
    }
}
