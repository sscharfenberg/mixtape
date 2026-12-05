<?php

namespace App\Models;

use App\Models\Concerns\HasFoldedDescription;
use App\Models\Concerns\HasFoldedName;
use Database\Factories\PlaylistFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A user-owned, saved playlist (data-model.md → "playlists as a first-class
 * concept"). Distinct from the ephemeral play queue, which lives client-side +
 * in `player_states`. Because `tracks` is unified, a playlist can freely mix
 * music and audiobook chapters — its rows are just `track_id`s.
 *
 * THE ONLY MODEL THAT FOLDS TWO COLUMNS (docs/search.md): the cross-kind search
 * matches a playlist on its blurb as well as its name, so both carry a `_fold` companion and
 * both mutators are mixed in. It is also the only searchable kind that is USER-SCOPED, which
 * is what makes the search response reader-specific and therefore uncacheable.
 *
 * EDITED TOGETHER (docs/playlists.md → "Editing together"): its owner may name COLLABORATORS,
 * who may do everything to it but delete it. {@see editableBy} is the one definition of who may
 * open and change a playlist; every reader of "my playlists" that a collaborator should see asks
 * it rather than `user_id`.
 */
#[Fillable(['name', 'description', 'position'])]
class Playlist extends Model
{
    /** @use HasFactory<PlaylistFactory> */
    use HasFactory, HasFoldedDescription, HasFoldedName, HasUuids;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The people besides its owner who may edit it — everything but deleting it.
     *
     * @return BelongsToMany<User, $this>
     */
    public function collaborators(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'playlist_collaborators')
            ->using(PlaylistCollaborator::class)
            ->withTimestamps();
    }

    /**
     * Narrow to the playlists `$user` may open and edit: their own, and those they collaborate
     * on. The ONE definition of it — the authorization trait, the shared `playlists` prop, the
     * add-to-playlist offer, the search and the share mint all ask this, so a collaborator can
     * never meet a playlist in one place and be refused it in another.
     *
     * A correlated EXISTS rather than a join, so a playlist with several collaborators is still
     * one row, and the pivot's `(playlist_id, user_id)` unique index answers it.
     *
     * @param  Builder<Playlist>  $query
     */
    public function scopeEditableBy(Builder $query, User $user): void
    {
        self::constrainToEditor($query, $user->id);
    }

    /**
     * The condition behind {@see scopeEditableBy}, for a query that is not an Eloquent one — a
     * validation rule's `exists` lookup hands its callback a plain query builder on `playlists`.
     * Wrapped in its own parenthesised group, so the OR cannot leak into whatever else the
     * caller has constrained.
     *
     * @param  Builder<Playlist>|QueryBuilder  $query
     */
    public static function constrainToEditor(Builder|QueryBuilder $query, string $userId): void
    {
        $query->where(fn (Builder|QueryBuilder $mine) => $mine
            ->where('playlists.user_id', $userId)
            ->orWhereExists(fn (QueryBuilder $pivot) => $pivot
                ->selectRaw('1')
                ->from('playlist_collaborators')
                ->whereColumn('playlist_collaborators.playlist_id', 'playlists.id')
                ->where('playlist_collaborators.user_id', $userId)));
    }

    /** Whether `$user` may open and edit it — the per-row form of {@see scopeEditableBy}. */
    public function isEditableBy(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $this->user_id === $user->id
            || $this->collaborators()->whereKey($user->id)->exists();
    }

    /** Ordered entries. @return HasMany<PlaylistTrack, $this> */
    public function playlistTracks(): HasMany
    {
        return $this->hasMany(PlaylistTrack::class)->orderBy('position');
    }

    /**
     * The tracks themselves, in playlist order — convenience over the pivot.
     *
     * @return BelongsToMany<Track, $this>
     */
    public function tracks(): BelongsToMany
    {
        return $this->belongsToMany(Track::class, 'playlist_tracks')
            ->withPivot(['id', 'position'])
            ->orderBy('playlist_tracks.position');
    }
}
