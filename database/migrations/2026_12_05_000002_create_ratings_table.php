<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `ratings` — one listener's stars (1–5) for one song, album or audiobook (App\Enums\RatingSubject).
 *
 * TWO NULLABLE FOREIGN KEYS AND A CHECK, the shape `shares` has: `track_id` for a song,
 * `collection_id` for an album or an audiobook (one table holds both), exactly one of them set.
 * Real foreign keys rather than a polymorphic pair, so a rescan that drops a file or an album
 * cascades its ratings away instead of leaving stars pointing at nothing.
 *
 * ONE ROW PER LISTENER PER SUBJECT, by two unique indexes. They are also what the write upserts
 * against (`ON CONFLICT`), and they lead with `user_id` so "what did I give this?" is an index
 * lookup. NULLs are distinct in a unique index on both engines, so a song row and an album row of
 * the same listener never collide on the column they leave empty.
 *
 * A second index per subject column serves the other question every page asks — the average over
 * everybody — without scanning the table.
 */
return new class extends Migration
{
    /** Create the table, its uniqueness, and on Postgres the exactly-one-subject and 1–5 checks. */
    public function up(): void
    {
        Schema::create('ratings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('track_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUuid('collection_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('stars');
            $table->timestamps();

            $table->unique(['user_id', 'track_id']);
            $table->unique(['user_id', 'collection_id']);
            $table->index('track_id');
            $table->index('collection_id');
        });

        // sqlite cannot add a constraint to an existing table, and the suite's sqlite never
        // writes a row the request classes would refuse — the same split `shares` makes.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement(
                'ALTER TABLE ratings ADD CONSTRAINT ratings_one_subject_ck CHECK ('
                .'(track_id IS NOT NULL)::int + (collection_id IS NOT NULL)::int = 1)'
            );
            DB::statement('ALTER TABLE ratings ADD CONSTRAINT ratings_stars_ck CHECK (stars BETWEEN 1 AND 5)');
        }
    }

    /** Drop the table. */
    public function down(): void
    {
        Schema::dropIfExists('ratings');
    }
};
