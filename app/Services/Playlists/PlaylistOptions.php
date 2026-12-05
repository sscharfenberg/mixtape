<?php

namespace App\Services\Playlists;

use App\Models\Playlist;
use App\Models\User;

/**
 * The playlists a reader may add tracks to, in the order every "add to playlist" select offers
 * them — the shared `playlists` prop (HandleInertiaRequests).
 *
 * TWO GROUPS, in two orders. The reader's OWN playlists come first, in the order they arranged
 * on the listing (`position`, then `name` for the ones never moved) — a select ordered
 * differently from the page they were arranged on would read as a different set. The ones they
 * COLLABORATE ON follow, by name: their `position` is the owner's arrangement of the owner's
 * lists, which means nothing to anybody else.
 *
 * A shared one carries its OWNER'S NAME and an own one carries null, because names are unique
 * per owner only: a reader may keep a "Rock" and help with somebody else's "Rock", and a select
 * showing two identical labels would be a coin toss.
 */
final class PlaylistOptions
{
    /**
     * The reader's offer — own first, then shared.
     *
     * Two queries rather than one ordered on a CASE: each group is one indexed read with its
     * own natural ORDER BY, and the shared one is usually empty.
     *
     * @return list<array{id: string, name: string, owner: string|null}>
     */
    public static function for(User $user): array
    {
        $own = Playlist::query()
            ->where('user_id', $user->id)
            ->orderBy('position')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Playlist $playlist): array => [
                'id' => $playlist->id,
                'name' => $playlist->name,
                'owner' => null,
            ]);

        $shared = $user->sharedPlaylists()
            ->with('user:id,name')
            ->orderBy('playlists.name')
            ->orderBy('playlists.id')
            ->get(['playlists.id', 'playlists.name', 'playlists.user_id'])
            ->map(fn (Playlist $playlist): array => [
                'id' => $playlist->id,
                'name' => $playlist->name,
                'owner' => $playlist->user->name,
            ]);

        return $own->concat($shared)->values()->all();
    }
}
