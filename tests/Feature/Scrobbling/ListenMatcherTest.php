<?php

namespace Tests\Feature\Scrobbling;

use App\Models\Artist;
use App\Models\Author;
use App\Models\Collection;
use App\Models\Genre;
use App\Models\Track;
use App\Services\Scrobbling\ListenMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Which file a scrobbled listen was (App\Services\Scrobbling\ListenMatcher, docs/scrobbling.md →
 * Matching).
 *
 * The rule is pinned from both sides, because both failures are silent: a match too strict drops a
 * reader's real listens with nothing but a counter to show for it, and a match too loose writes a
 * play nobody made into somebody's history. The title is required; then the artist, or the album
 * AND the length together.
 */
class ListenMatcherTest extends TestCase
{
    use RefreshDatabase;

    private ListenMatcher $matcher;

    /** The matcher under test, resolved the way the controller gets it. */
    protected function setUp(): void
    {
        parent::setUp();

        $this->matcher = app(ListenMatcher::class);
    }

    /** A music track on its own album, by its own artist unless one is passed. */
    private function track(string $title, string $artist, string $album, float $duration = 200.0, ?Artist $albumArtist = null): Track
    {
        return Track::factory()->create([
            'name' => $title,
            'artist_id' => Artist::factory()->create(['name' => $artist])->id,
            'collection_id' => Collection::factory()->create(['name' => $album, 'album_artist_id' => $albumArtist?->id])->id,
            'genre_id' => Genre::factory()->create()->id,
            'duration' => $duration,
        ]);
    }

    public function test_title_and_artist_are_enough(): void
    {
        $song = $this->track('Paranoid Android', 'Radiohead', 'OK Computer');

        $this->assertSame($song->id, $this->matcher->match('Radiohead', 'Paranoid Android', null, null));
    }

    public function test_names_compare_folded_as_the_search_folds_them(): void
    {
        $song = $this->track('Hoppípolla', 'Sigur Rós', 'Takk...');

        // Case and accents both: a player that strips one or the other still finds the file.
        $this->assertSame($song->id, $this->matcher->match('SIGUR ROS', 'hoppipolla', null, null));
    }

    public function test_the_album_artist_counts_as_the_artist(): void
    {
        $owner = Artist::factory()->create(['name' => 'Motörhead']);
        $song = $this->track('Ace of Spades', 'Motorhead', 'Ace of Spades', albumArtist: $owner);

        $this->assertSame($song->id, $this->matcher->match('Motörhead', 'Ace of Spades', null, null));
    }

    public function test_an_audiobook_chapter_matches_on_its_author(): void
    {
        $chapter = Track::factory()->audiobook()->create([
            'name' => 'Chapter 1',
            'author_id' => Author::factory()->create(['name' => 'H. P. Lovecraft'])->id,
        ]);

        $this->assertSame($chapter->id, $this->matcher->match('H. P. Lovecraft', 'Chapter 1', null, null));
    }

    public function test_album_and_length_together_stand_in_for_a_differently_spelled_artist(): void
    {
        // Several artists in one tag read one way by the scanner and another by the phone.
        $song = $this->track('Collaboration', 'Artist A/Artist B', 'Joint Album', 241.3);

        $this->assertSame($song->id, $this->matcher->match('Artist A; Artist B', 'Collaboration', 'Joint Album', 241_000));
    }

    public function test_the_album_alone_is_not_enough(): void
    {
        $this->track('Intro', 'Someone', 'Live', 120.0);

        // Same title on the same-named record, wrong artist and a length nowhere near: a different song.
        $this->assertNull($this->matcher->match('Somebody Else', 'Intro', 'Live', 300_000));
        $this->assertNull($this->matcher->match('Somebody Else', 'Intro', 'Live', null));
    }

    public function test_the_length_alone_is_not_enough(): void
    {
        $this->track('Hallelujah', 'Leonard Cohen', 'Various Positions', 279.0);

        // A cover of the right length, on another record, by another artist.
        $this->assertNull($this->matcher->match('Jeff Buckley', 'Hallelujah', 'Grace', 279_000));
    }

    public function test_a_wrong_title_never_matches(): void
    {
        $this->track('Paranoid Android', 'Radiohead', 'OK Computer');

        $this->assertNull($this->matcher->match('Radiohead', 'Karma Police', 'OK Computer', null));
    }

    public function test_the_album_decides_between_copies_of_one_song(): void
    {
        $artist = Artist::factory()->create(['name' => 'Radiohead']);
        $onBestOf = Track::factory()->create([
            'name' => 'Creep',
            'artist_id' => $artist->id,
            'collection_id' => Collection::factory()->create(['name' => 'The Best Of'])->id,
            'genre_id' => Genre::factory()->create()->id,
        ]);
        $onAlbum = Track::factory()->create([
            'name' => 'Creep',
            'artist_id' => $artist->id,
            'collection_id' => Collection::factory()->create(['name' => 'Pablo Honey'])->id,
            'genre_id' => Genre::factory()->create()->id,
        ]);

        $this->assertSame($onAlbum->id, $this->matcher->match('Radiohead', 'Creep', 'Pablo Honey', null));
        $this->assertSame($onBestOf->id, $this->matcher->match('Radiohead', 'Creep', 'The Best Of', null));
    }

    public function test_the_closer_length_decides_when_the_album_does_not(): void
    {
        $artist = Artist::factory()->create(['name' => 'Radiohead']);
        $collection = Collection::factory()->create(['name' => 'Live']);
        $short = Track::factory()->create([
            'name' => 'Creep', 'artist_id' => $artist->id, 'collection_id' => $collection->id,
            'genre_id' => Genre::factory()->create()->id, 'duration' => 236.0,
        ]);
        $long = Track::factory()->create([
            'name' => 'Creep', 'artist_id' => $artist->id, 'collection_id' => $collection->id,
            'genre_id' => Genre::factory()->create()->id, 'duration' => 301.0,
        ]);

        $this->assertSame($long->id, $this->matcher->match('Radiohead', 'Creep', 'Live', 300_000));
        $this->assertSame($short->id, $this->matcher->match('Radiohead', 'Creep', 'Live', 237_000));
    }

    public function test_a_full_tie_is_answered_the_same_way_every_time(): void
    {
        $artist = Artist::factory()->create(['name' => 'Radiohead']);
        $ids = collect(range(1, 3))->map(fn () => Track::factory()->create([
            'name' => 'Creep',
            'artist_id' => $artist->id,
            'collection_id' => Collection::factory()->create()->id,
            'genre_id' => Genre::factory()->create()->id,
            'duration' => 236.0,
        ])->id)->sort()->values();

        // The lowest id, so a resubmitted listen lands on the row it landed on the first time.
        $this->assertSame($ids->first(), $this->matcher->match('Radiohead', 'Creep', null, 236_000));
    }

    public function test_a_title_shared_by_dozens_of_files_still_finds_the_one_the_listen_was(): void
    {
        // Sixty other "Intro"s, every one of them created first and so lower in id order — a cap
        // on the title alone would weigh only those and never see the right file.
        // One genre for all of them: the genre factory's unique names run out long before sixty.
        $genre = Genre::factory()->create();
        for ($i = 0; $i < 60; $i++) {
            Track::factory()->create([
                'name' => 'Intro',
                'artist_id' => Artist::factory()->create(['name' => "Band {$i}"])->id,
                'collection_id' => Collection::factory()->create(['name' => "Record {$i}"])->id,
                'genre_id' => $genre->id,
            ]);
        }
        $song = $this->track('Intro', 'The xx', 'xx');

        $this->assertSame($song->id, $this->matcher->match('The xx', 'Intro', 'xx', null));
    }
}
