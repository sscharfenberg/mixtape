<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * One person allowed to edit somebody else's playlist — a row of `playlist_collaborators`.
 *
 * A pivot model only so the row gets a UUID key like every other table here (`HasUuids`); the
 * relations on Playlist and User are how it is read and written.
 */
class PlaylistCollaborator extends Pivot
{
    use HasUuids;

    /** The pivot's own table, named rather than guessed from the class. */
    protected $table = 'playlist_collaborators';

    /** Pivots default to no incrementing key; this one has a UUID. */
    public $incrementing = false;
}
