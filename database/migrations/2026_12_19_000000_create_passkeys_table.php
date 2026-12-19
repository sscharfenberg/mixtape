<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * `passkeys` — one WebAuthn credential a reader may sign in with, beside their password.
     *
     * THE SHAPE IS laravel/passkeys', whose actions read and write it (`StorePasskey`,
     * `VerifyPasskey`): `credential` is the library's serialised credential record — public key,
     * signature counter, AAGUID, the user handle it was minted for — and `credential_id` is the
     * same id base64url-encoded, unique, because it is what an assertion names and therefore
     * what a sign-in looks the row up by. Nothing secret is stored; a passkey's private half
     * never leaves the reader's device.
     *
     * TWO DEPARTURES FROM THE PACKAGE'S OWN MIGRATION, both to fit this schema:
     *
     * - A UUID KEY rather than an auto-increment, as on every table a route names. The id
     *   travels in the rename and delete URLs, and a counter there would tell a reader how many
     *   passkeys the whole instance holds.
     * - `credential_id` IS 1364 LONG, not 255. WebAuthn allows a credential id of up to 1023
     *   bytes and this column holds it base64url-encoded; platform passkeys use 16–64, but a
     *   hardware key is free to use more, and a 255 cap would refuse it with a database error.
     *
     * Ownership cascades — deleting an account deletes its passkeys — as on `shares` and
     * `export_presets`.
     */
    public function up(): void
    {
        Schema::create('passkeys', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();

            // What the dashboard calls it — named after the password manager that holds it
            // when its AAGUID says which one, renamable by the reader.
            $table->string('name', 60);

            $table->string('credential_id', 1364)->unique();
            $table->json('credential');

            // Null until the first sign-in with it, which the dashboard shows as "never used".
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    /** Drop the table — every reader's passkeys with it. */
    public function down(): void
    {
        Schema::dropIfExists('passkeys');
    }
};
