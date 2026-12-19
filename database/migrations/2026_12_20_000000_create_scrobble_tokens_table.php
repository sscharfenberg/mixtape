<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The tokens a scrobbler app sends listens with (docs/scrobbling.md) — one per device a reader
 * set up, so a lost phone is revoked without touching the others.
 */
return new class extends Migration
{
    /**
     * Create the table.
     *
     * ONLY THE HASH IS STORED, never the token: it is shown once, at minting, and a database dump
     * must not hand out working credentials. SHA-256 rather than a password hash, because the token
     * is 40 random characters — there is nothing to stretch, and the lookup has to be an index hit.
     *
     * The two counters are what the dashboard shows per device, and the reason they exist is the
     * one failure a reader could not otherwise see: a scrobbler that talks to the server fine while
     * none of what it sends matches a song here.
     */
    public function up(): void
    {
        Schema::create('scrobble_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();

            // What the reader calls the device ("Pixel 8") — the dashboard's only way to tell
            // two tokens apart, since the token itself is never shown again.
            $table->string('name', 60);

            $table->char('token_hash', 64)->unique();

            $table->unsignedInteger('matched_count')->default(0);
            $table->unsignedInteger('unmatched_count')->default(0);

            // Null until the app first talks to the server with it — "never used" on the dashboard.
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    /** Drop the table — every device stops scrobbling, and nothing else is touched. */
    public function down(): void
    {
        Schema::dropIfExists('scrobble_tokens');
    }
};
