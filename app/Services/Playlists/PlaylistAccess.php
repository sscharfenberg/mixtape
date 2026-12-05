<?php

namespace App\Services\Playlists;

use App\Models\Playlist;
use App\Models\User;

/**
 * Whose a playlist is, from where the reader stands — the `access` prop the playlist's own page
 * and its edit page receive (docs/playlists.md → "Editing together").
 *
 * ONE SHAPE FOR BOTH PAGES, so "owned by you" and "shared by Ash" are decided once. The badge
 * every playlist wears says exactly that, and the pages hang two decisions on it: only an owner
 * is offered "delete", and only an owner may take somebody ELSE off the list of people.
 *
 * The owner travels by NAME — the username, the identifier a family instance already shares —
 * and never by e-mail, which is the account's own business.
 */
final class PlaylistAccess
{
    /**
     * The reader's standing on `$playlist`, with the list of people when the page draws it.
     *
     * The people are the edit page's alone (`withPeople`): the detail page shows a count, and
     * the names ride only where somebody may act on them. Ordered by name, then id, so the list
     * holds still between two loads.
     *
     * @return array{owned: bool, owner: string, collaborators: int, people?: list<array{id: string, name: string}>}
     */
    public static function of(Playlist $playlist, User $reader, bool $withPeople = false): array
    {
        $people = $playlist->collaborators()
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->get(['users.id', 'users.name'])
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])
            ->values();

        return [
            'owned' => $playlist->user_id === $reader->id,
            'owner' => $playlist->user->name,
            'collaborators' => $people->count(),
        ] + ($withPeople ? ['people' => $people->all()] : []);
    }
}
