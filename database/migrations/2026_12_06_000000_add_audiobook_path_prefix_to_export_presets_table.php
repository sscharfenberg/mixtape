<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `export_presets.audiobook_path_prefix` — what an export puts in front of an audiobook
 * CHAPTER's path, beside `path_prefix`, which a song's path takes.
 *
 * TWO PREFIXES BECAUSE THERE ARE TWO ROOTS. A stored path is relative to its own area — a song
 * to the music root, a chapter to the audiobooks root — and a device keeps the two areas in two
 * places just as the server does: a phone under `/storage/emulated/0/Music` and
 * `/storage/emulated/0/Audiobooks`, the share under `/Volumes/media/music` and
 * `/Volumes/media/audiobooks`. One prefix for both would point every chapter in a playlist at a
 * file that is not there.
 *
 * THE SAME SHAPE AS `path_prefix`, for the same reason: not nullable, and '' is a real value —
 * the paths relative to wherever the playlist sits. Every existing preset takes '' here, which
 * is the one value a migration can give without guessing where somebody keeps their books; a
 * preset exports its chapters as bare relative paths until its owner fills the field in.
 */
return new class extends Migration
{
    /** Add the column, defaulting every row — existing and future — to the empty prefix. */
    public function up(): void
    {
        Schema::table('export_presets', function (Blueprint $table) {
            $table->string('audiobook_path_prefix', 255)->default('');
        });
    }

    /** Drop the column again, and with it every preset's audiobook prefix. */
    public function down(): void
    {
        Schema::table('export_presets', function (Blueprint $table) {
            $table->dropColumn('audiobook_path_prefix');
        });
    }
};
