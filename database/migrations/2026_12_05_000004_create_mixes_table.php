<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mixes — playlists that fill themselves from a saved rule set (docs/mixes.md) — and the share
 * column that lets one be handed to a guest.
 *
 * A MIX STORES ITS QUESTION, NEVER ITS ANSWER. `rules` is a JSON object of the conditions that
 * were set (App\Enums\MixRule names every key it may hold), `sort` and `size` say which of the
 * matching songs it keeps and in what order, and `seed` fixes the order a random mix draws in
 * until its owner asks for another. There is no table of tracks: the songs are resolved on every
 * request (App\Services\Mixes\MixTracks), so a mix follows the library, the ratings and the
 * listening it is about.
 *
 * JSON rather than a column per rule, because the rules are one value that is only ever read
 * whole — nothing queries "every mix with a year rule" — and a new rule is then an enum case
 * rather than a migration.
 *
 * Owned and cascading like a playlist: deleting an account deletes its mixes, and `UNIQUE
 * (user_id, name)` is the same per-owner namespace (two listeners may both keep a "Workout").
 *
 * THE SHARES HALF adds a fifth subject column, `mix_id`, cascading for the reason the others do —
 * a link to a deleted mix grants nothing. On Postgres the one-subject CHECK is rebuilt to count
 * it; sqlite never had the CHECK (the shares migration says why), so there is nothing to rebuild.
 */
return new class extends Migration
{
    /** Create `mixes`, give `shares` its fifth subject, and widen the CHECK to count it. */
    public function up(): void
    {
        Schema::create('mixes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();

            $table->string('name', 255);
            $table->text('description')->nullable();

            $table->json('rules');
            $table->string('sort', 16);
            $table->unsignedSmallInteger('size');
            $table->unsignedInteger('seed');

            $table->timestamps();

            // Also serves "a user's mixes" and the account-delete cascade, so user_id needs no
            // index of its own — the same reasoning the playlists table records.
            $table->unique(['user_id', 'name']);
        });

        Schema::table('shares', function (Blueprint $table) {
            $table->foreignUuid('mix_id')->nullable()->constrained()->cascadeOnDelete();
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE shares DROP CONSTRAINT shares_one_subject_ck');
            DB::statement(
                'ALTER TABLE shares ADD CONSTRAINT shares_one_subject_ck CHECK ('
                .'(track_id IS NOT NULL)::int + (collection_id IS NOT NULL)::int + '
                .'(artist_id IS NOT NULL)::int + (playlist_id IS NOT NULL)::int + '
                .'(mix_id IS NOT NULL)::int = 1)'
            );
        }
    }

    /**
     * Undo it. Links to a mix are deleted first: the four-column CHECK that comes back would
     * refuse a row whose only subject is the column being dropped.
     */
    public function down(): void
    {
        $pgsql = DB::connection()->getDriverName() === 'pgsql';

        DB::table('shares')->whereNotNull('mix_id')->delete();

        if ($pgsql) {
            DB::statement('ALTER TABLE shares DROP CONSTRAINT shares_one_subject_ck');
        }

        Schema::table('shares', function (Blueprint $table) {
            $table->dropConstrainedForeignId('mix_id');
        });

        if ($pgsql) {
            DB::statement(
                'ALTER TABLE shares ADD CONSTRAINT shares_one_subject_ck CHECK ('
                .'(track_id IS NOT NULL)::int + (collection_id IS NOT NULL)::int + '
                .'(artist_id IS NOT NULL)::int + (playlist_id IS NOT NULL)::int = 1)'
            );
        }

        Schema::dropIfExists('mixes');
    }
};
