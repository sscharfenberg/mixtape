<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pin `mixes.name` to the sorted-column collation, as every other name a listing sorts by is.
 *
 * The mixes listing is ordered by this column, and a column that takes the DATABASE default
 * sorts differently on two boxes created with different locales — the reason
 * 2026_08_15_000001_pin_the_sort_collation records, measured on the live cluster. That migration
 * cannot cover a table created after it, so a new sorted name column pins its own; the export
 * presets table does it inside its own create, and this does the same for `mixes` as a step of
 * its own.
 *
 * The locale is guaranteed present: the sort-collation migration refuses to run without it, and
 * it has run before this one on every box. A libc collation is deterministic, so equality — and
 * with it the `UNIQUE (user_id, name)` index, which Postgres rebuilds under the new collation —
 * means exactly what it meant before.
 *
 * SQLITE IS LEFT ALONE, for the reason the sort-collation migration gives: it offers no
 * locale-aware collation to pin.
 */
return new class extends Migration
{
    /** Restate the column's type with the collation production already sorts in. */
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE mixes ALTER COLUMN name TYPE varchar(255) COLLATE "en_GB.utf8"');
    }

    /**
     * Hand the column back to the database default — "stop pinning", not "restore what was
     * there", since the default differs per install.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE mixes ALTER COLUMN name TYPE varchar(255) COLLATE pg_catalog."default"');
    }
};
