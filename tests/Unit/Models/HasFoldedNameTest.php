<?php

namespace Tests\Unit\Models;

use App\Models\Playlist;
use PHPUnit\Framework\TestCase;

/**
 * The `name_fold` a name writes, at the edge where folding makes it LONGER than the name.
 *
 * A unit test because the mutator is pure: setting the attribute is the whole behaviour, and no
 * database is needed to see what it would write. sqlite would not refuse an overlong fold in any
 * case — Postgres's `varchar(255)` is what does, which is the reason the cut exists.
 */
class HasFoldedNameTest extends TestCase
{
    public function test_a_name_whose_fold_outgrows_the_column_is_cut_to_its_width(): void
    {
        // 200 "ß" fit a 255-wide name and fold to 400 characters ("ss" each).
        $playlist = new Playlist;
        $playlist->name = str_repeat('ß', 200);

        $this->assertSame(200, mb_strlen($playlist->name));
        $this->assertSame(Playlist::FOLD_WIDTH, mb_strlen($playlist->name_fold));
        $this->assertSame(str_repeat('s', Playlist::FOLD_WIDTH), $playlist->name_fold);
    }

    public function test_an_ordinary_name_folds_whole(): void
    {
        $playlist = new Playlist;
        $playlist->name = 'Sigur Rós';

        $this->assertSame('sigur ros', $playlist->name_fold);
    }
}
