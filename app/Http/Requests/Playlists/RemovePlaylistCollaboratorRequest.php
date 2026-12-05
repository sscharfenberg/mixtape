<?php

namespace App\Http\Requests\Playlists;

use App\Http\Requests\Playlists\Concerns\AuthorizesPlaylistAccess;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * "This person no longer edits the playlist" — `DELETE /playlists/{playlist}/collaborators/{collaborator}`,
 * pressed from the edit page's list of people (docs/playlists.md → "Editing together").
 *
 * THE OWNER MAY REMOVE ANYBODY, A COLLABORATOR ONLY THEMSELVES. Adding is open to every editor
 * because it gives; removing takes a playlist away from somebody, and among collaborators that
 * would let any one of them shut the others out of a list that is the owner's to share. Leaving
 * is always one's own to do.
 *
 * Three questions, all answered from models binding has already resolved plus one indexed
 * lookup: may the caller edit this playlist at all (the trait), is the named account really one
 * of its collaborators, and is the caller the owner or that very account.
 *
 * NO `rules()`: the URL says everything, the same shape as removing a track.
 */
class RemovePlaylistCollaboratorRequest extends FormRequest
{
    use AuthorizesPlaylistAccess {
        authorize as private mayEditThePlaylist;
    }

    /** All three halves — see the class note. */
    public function authorize(): bool
    {
        $collaborator = $this->route('collaborator');
        $playlist = $this->editedPlaylist();

        return $this->mayEditThePlaylist()
            && $collaborator instanceof User
            && $playlist->collaborators()->whereKey($collaborator->id)->exists()
            && ($playlist->user_id === $this->user()->id || $collaborator->id === $this->user()->id);
    }

    /**
     * 403 where the caller can already SEE what they were refused, 404 everywhere else.
     *
     * A collaborator pressing "remove" beside somebody else on the edit page knows both the
     * playlist and that person's place on it — the page listed them — so the honest answer is
     * that removing others is the owner's to do. A stranger, or an account that is not on the
     * playlist, gets the trait's 404, which confirms nothing.
     */
    protected function failedAuthorization(): never
    {
        $collaborator = $this->route('collaborator');
        $playlist = $this->editedPlaylist();

        $visible = $this->mayEditThePlaylist()
            && $collaborator instanceof User
            && $playlist->collaborators()->whereKey($collaborator->id)->exists();

        abort($visible ? Response::HTTP_FORBIDDEN : Response::HTTP_NOT_FOUND);
    }

    /** Whether the caller is taking THEMSELVES off the playlist, which changes where they land. */
    public function isLeaving(): bool
    {
        $collaborator = $this->route('collaborator');

        return $collaborator instanceof User && $collaborator->id === $this->user()->id;
    }
}
