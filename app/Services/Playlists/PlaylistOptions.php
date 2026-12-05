<?php

namespace App\Services\Playlists;

use App\Models\Playlist;
use App\Models\User;

/**
 * The playlists a reader may add tracks to, in the order every "add to playlist" select offers
 * them — the shared `playlists` prop (HandleInertiaRequests).
 *
 * THE SET IS `Playlist::editableBy`, asked once — the one definition of "may edit"
 * (docs/playlists.md → "One definition of 'may edit'"). Ownership only decides where a playlist
 * sits in the offer and how it is labelled, never whether it is in it; spelling the set as "mine,
 * plus the ones I collaborate on" here would be a second definition free to drift from the one
 * the authorization trait, the search and the share mint ask.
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
     * One query over the editable set, with both groups' orders spelled in its ORDER BY: the
     * first CASE puts the reader's own ahead, the second lets `position` count only among them
     * (a shared playlist's position is its owner's business), and `name` then `id` finish both.
     * Ordered in SQL rather than in PHP so names sort by the database's collation, the way the
     * listing page sorts them — PHP's byte comparison parts company with it on the first umlaut.
     *
     * @return list<array{id: string, name: string, owner: string|null}>
     */
    public static function for(User $user): array
    {
        return Playlist::query()
            ->editableBy($user)
            ->with('user:id,name')
            ->orderByRaw('CASE WHEN playlists.user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->orderByRaw('CASE WHEN playlists.user_id = ? THEN playlists.position ELSE 0 END', [$user->id])
            ->orderBy('playlists.name')
            ->orderBy('playlists.id')
            ->get(['playlists.id', 'playlists.name', 'playlists.user_id'])
            ->map(fn (Playlist $playlist): array => [
                'id' => $playlist->id,
                'name' => $playlist->name,
                'owner' => $playlist->user_id === $user->id ? null : $playlist->user->name,
            ])
            ->values()
            ->all();
    }
}
