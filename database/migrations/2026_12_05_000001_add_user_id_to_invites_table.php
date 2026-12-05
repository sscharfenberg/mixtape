<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `invites.user_id` — the account that minted an invite, so its dashboard can list it.
 *
 * NULLABLE, because `php artisan app:invite` mints too, and an invite made at the shell belongs
 * to the operator rather than to any account: it has no owner, appears on no dashboard, and its
 * link is printed once, by the command.
 *
 * CASCADES ON DELETE, like `shares.user_id`: an outstanding invite is a thing the account made,
 * and nobody else could see or withdraw it once the account is gone — so it goes with it rather
 * than lingering as a working link nobody answers for.
 */
return new class extends Migration
{
    /** Add the owner column; existing rows keep null, which is what a shell-minted invite is. */
    public function up(): void
    {
        Schema::table('invites', function (Blueprint $table) {
            $table->foreignUuid('user_id')->nullable()->constrained()->cascadeOnDelete();
        });
    }

    /** Drop the column and its foreign key. */
    public function down(): void
    {
        Schema::table('invites', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
