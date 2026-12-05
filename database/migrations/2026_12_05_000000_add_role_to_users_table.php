<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `users.role` — `admin` or `user` (App\Enums\UserRole).
 *
 * EVERY EXISTING ACCOUNT BECOMES A `user`, the owner's included, and that is deliberate: a
 * migration cannot know which account belongs to the person who runs the box, and guessing
 * (the oldest row, the first id) would hand invite rights to whoever happened to sign up first.
 * The operator promotes themselves once, with `php artisan app:role <name> admin`.
 *
 * A plain string with a default rather than a database enum: see UserRole for why a third role
 * should cost a case, not a migration.
 */
return new class extends Migration
{
    /** Add the column, defaulting every row — existing and future — to the listener role. */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 16)->default('user');
        });
    }

    /** Drop the column again. */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
