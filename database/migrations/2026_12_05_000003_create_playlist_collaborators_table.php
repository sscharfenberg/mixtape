<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who besides its owner may edit a playlist (docs/playlists.md → "Editing together").
 *
 * A pivot of two real foreign keys, both cascading: delete the playlist and its collaborators go
 * with it, delete an account and it stops collaborating anywhere. One row per playlist per
 * person (the unique index), and the owner is never a row here — ownership is `playlists.user_id`,
 * which is what decides the one thing a collaborator may not do: delete the playlist.
 *
 * Indexed on `user_id` too, because "the playlists shared with me" is asked from that side on
 * every page (the shared `playlists` prop the add-to-playlist menus read).
 */
return new class extends Migration
{
    /** Create the pivot. */
    public function up(): void
    {
        Schema::create('playlist_collaborators', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('playlist_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['playlist_id', 'user_id']);
            $table->index('user_id');
        });
    }

    /** Drop it. */
    public function down(): void
    {
        Schema::dropIfExists('playlist_collaborators');
    }
};
