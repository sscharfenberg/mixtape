<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A track's ReplayGain, as its file's tags carry it (docs/player.md → "ReplayGain").
 *
 * FOUR NULLABLE COLUMNS, read by the scan from the `REPLAYGAIN_*` tags `rsgain` writes into the
 * files: the gain that brings this track, and the gain that brings its whole album, to the
 * −18 LUFS reference, each with the loudest sample it reached. Null until the file has been
 * measured, which is what tells the player to leave that track alone.
 *
 * Gains are dB (negative turns a loud master down) and peaks are linear amplitude, where 1.0 is
 * full scale and a lossy file can exceed it a little. Stored as the tags say them rather than as
 * a ready-made factor: the player's reference level and its album-or-track choice are decisions
 * about playback, and a stored factor would bake one of them into the library.
 *
 * Nothing to backfill: the next scan after the files are tagged fills them, because writing a
 * tag changes the file's mtime and the scan re-reads every file whose mtime moved.
 */
return new class extends Migration
{
    /** Add the four columns, all nullable — an unmeasured file has none of them. */
    public function up(): void
    {
        Schema::table('tracks', function (Blueprint $table) {
            $table->float('replaygain_track_gain')->nullable();
            $table->float('replaygain_track_peak')->nullable();
            $table->float('replaygain_album_gain')->nullable();
            $table->float('replaygain_album_peak')->nullable();
        });
    }

    /** Drop them again; the files still carry the tags, so the next scan would refill them. */
    public function down(): void
    {
        Schema::table('tracks', function (Blueprint $table) {
            $table->dropColumn(['replaygain_track_gain', 'replaygain_track_peak', 'replaygain_album_gain', 'replaygain_album_peak']);
        });
    }
};
