<?php

namespace App\Http\Requests\Playlists\Concerns;

use App\Models\Playlist;
use Symfony\Component\HttpFoundation\Response;

/**
 * "This playlist is the reader's own" — the guard on the one act a collaborator may not perform:
 * deleting it. Everything else asks {@see AuthorizesPlaylistAccess}.
 *
 * The model arrives already resolved: route-model binding is substituted in middleware,
 * before the controller — and therefore before this request — is constructed, so
 * `$this->route('playlist')` is the Playlist itself rather than an id.
 *
 * A trait beside its sibling rather than a branch inside it, so a request says by what it
 * `use`s which of the two questions it asks.
 */
trait AuthorizesPlaylistOwnership
{
    /** The routed playlist must belong to the caller — owning it, not merely editing it. */
    public function authorize(): bool
    {
        $playlist = $this->route('playlist');

        return $playlist instanceof Playlist && $playlist->user_id === $this->user()?->id;
    }

    /**
     * 404 for a stranger, 403 for a collaborator.
     *
     * This box is deliberately reachable from the internet and shared with family and
     * friends, and "you may not delete that" confirms the playlist EXISTS to someone who
     * could not otherwise know — so a stranger gets the same 404 as for an id that names
     * nothing. A collaborator already has the playlist open; for them the existence is no
     * secret, and the honest answer is that deleting it is its owner's to do.
     */
    protected function failedAuthorization(): never
    {
        $playlist = $this->route('playlist');

        abort($playlist instanceof Playlist && $playlist->isEditableBy($this->user())
            ? Response::HTTP_FORBIDDEN
            : Response::HTTP_NOT_FOUND);
    }

    /** The playlist this request is about, for the rules and the controller. */
    protected function editedPlaylist(): ?Playlist
    {
        $playlist = $this->route('playlist');

        return $playlist instanceof Playlist ? $playlist : null;
    }
}
