<?php

namespace Tests\Feature\Library;

use App\Enums\CollectionType;
use App\Enums\TrackType;
use App\Models\Artist;
use App\Models\AudiobookBookmark;
use App\Models\Author;
use App\Models\Collection;
use App\Models\Genre;
use App\Models\Mix;
use App\Models\Play;
use App\Models\PlaylistTrack;
use App\Models\Rating;
use App\Models\Share;
use App\Models\Track;
use App\Models\User;
use App\Services\Library\Contracts\TagReader;
use App\Services\Library\LibraryScanService;
use App\Services\Mixes\MixTracks;
use App\Services\Search\FoldedSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The content-hash diff. These are the behaviours truncate-and-rebuild could not
 * give (data-model.md → "the one fact"): stable ids across renames and re-tags,
 * clones as distinct rows, orphan pruning, relink-then-cascade, and per-file
 * resilience. Driven by a FakeTagReader so no real audio is needed.
 */
class LibraryScanServiceTest extends TestCase
{
    use InteractsWithLibraryFiles, RefreshDatabase;

    private LibraryScanService $scanner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeLibraryRoot();
        $this->app->instance(TagReader::class, new FakeTagReader);
        $this->scanner = $this->app->make(LibraryScanService::class);
    }

    /**
     * Take the temp media area with us, and the cover cache too: the invalidation tests
     * plant real files under `storage/app/private/covers`, which is app storage rather
     * than a temp dir — left behind they would leak into the next test and into the
     * working tree.
     */
    protected function tearDown(): void
    {
        $this->removeLibraryRoot();
        $this->removeDir(storage_path('app/private/covers'));
        parent::tearDown();
    }

    private function scan(): void
    {
        $this->scanner->scan([TrackType::Music]);
    }

    /**
     * An album of two files that agree, so every year test below starts from a settled row.
     *
     * @return array{0: string, 1: string} the two files' absolute paths
     */
    private function albumTaggedYear(int $year): array
    {
        return [
            $this->media('rock/01.mp3', ['hash' => 'y1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 1, 'year' => $year]),
            $this->media('rock/02.mp3', ['hash' => 'y2', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 2, 'year' => $year]),
        ];
    }

    /** The album every year test works on. */
    private function datedAlbum(): Collection
    {
        return Collection::query()->where('name', 'Dated')->sole();
    }

    /** Re-tag a file in place, moving its mtime so the scan cannot fast-path past it. */
    private function retag(string $absolutePath, array $meta): void
    {
        file_put_contents($absolutePath, json_encode($meta));
        touch($absolutePath, time() + 10);
    }

    public function test_a_corrected_year_reaches_the_album_when_every_file_agrees(): void
    {
        // THE BUG THIS CLOSES. A collection's year used to be written on creation and never
        // revisited, so an album mis-dated by its tags stayed mis-dated however often the tags
        // were corrected and the library rescanned — the one fact in the library that could not
        // be fixed at the source.
        [$one, $two] = $this->albumTaggedYear(1982);
        $this->scan();

        $this->assertSame(1982, $this->datedAlbum()->year);

        $this->retag($one, ['hash' => 'y1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 1, 'year' => 1992]);
        $this->retag($two, ['hash' => 'y2', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 2, 'year' => 1992]);
        $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1992, $this->datedAlbum()->year);
    }

    public function test_one_mis_tagged_file_cannot_re_date_the_album(): void
    {
        // The rule the old write-once behaviour was defending, and it still holds: a year moves
        // only on unanimity, so a single typo in one file leaves the record alone.
        [$one] = $this->albumTaggedYear(1992);
        $this->scan();

        $this->retag($one, ['hash' => 'y1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 1, 'year' => 1892]);
        $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1992, $this->datedAlbum()->year, 'the outlier must not win');
    }

    public function test_correcting_one_file_of_an_album_reads_the_others_before_deciding(): void
    {
        // The incremental case, and the reason unanimity is measured over the whole album rather
        // than over the files this run happened to read. Only file 2 is re-tagged, so the walk
        // sees one year — enough to contradict the stored one, never enough to decide. It reads
        // file 1 before committing, finds it says 1992 too, and corrects the album.
        [$one, $two] = $this->albumTaggedYear(1992);
        $this->scan();

        // File 1 already says 1992; the row says 1982 because that is what it was created with.
        Collection::query()->whereKey($this->datedAlbum()->getKey())->update(['year' => 1982]);
        $this->retag($two, ['hash' => 'y2', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 2, 'year' => 1992]);

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1992, $this->datedAlbum()->year);
        $this->assertSame(1, $summary->years(), 'the correction is reported, not silent');
    }

    public function test_a_year_removed_from_every_tag_is_removed_from_the_album(): void
    {
        // The same rule pointing the other way: the tags are the source of truth, so a stored
        // year that no file claims any more has to go, or it is the original bug in reverse —
        // a wrong number nobody can remove.
        [$one, $two] = $this->albumTaggedYear(1999);
        $this->scan();

        $this->retag($one, ['hash' => 'y1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 1]);
        $this->retag($two, ['hash' => 'y2', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 2]);
        $this->scanner->scan([TrackType::Music]);

        $this->assertNull($this->datedAlbum()->year);
    }

    public function test_a_steady_state_rescan_corrects_nothing(): void
    {
        // The cheap signal that the step is idle when nothing moved — and that it reads no files
        // to establish that, since the years it saw already match the row.
        $this->albumTaggedYear(2001);
        $this->scan();

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(0, $summary->years());
        $this->assertSame(2001, $this->datedAlbum()->year);
    }

    public function test_a_discrepancy_that_predates_the_scan_needs_a_reread(): void
    {
        // THE CASE AN ORDINARY SCAN CANNOT SEE, and the reason the flag exists. Every file says
        // 1992 and the row says 1982 — a row created from tags that were corrected before this
        // reconciliation existed. No file has changed since, so nothing is read, nothing
        // contradicts anything, and a rescan reports 0. Measured on the real library: *Check Your
        // Head*, fifteen files at 1992 against a stored 1982.
        $this->albumTaggedYear(1992);
        $this->scan();
        Collection::query()->whereKey($this->datedAlbum()->getKey())->update(['year' => 1982]);

        $quiet = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(0, $quiet->years(), 'an ordinary scan reads nothing, so it sees nothing');
        $this->assertSame(1982, $this->datedAlbum()->year);

        $rechecked = $this->scanner->scan([TrackType::Music], null, reread: true);

        $this->assertSame(1, $rechecked->years());
        $this->assertSame(1992, $this->datedAlbum()->year);
    }

    public function test_a_reread_still_refuses_an_album_whose_files_disagree(): void
    {
        // The flag decides WHICH files are read, never the rule the years are judged by: reading
        // every one of them cannot turn a tagging disagreement into a fact about a release.
        [$one] = $this->albumTaggedYear(1992);
        $this->retag($one, ['hash' => 'y1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 1, 'year' => 1892]);
        $this->scan();

        $summary = $this->scanner->scan([TrackType::Music], null, reread: true);

        $this->assertSame(0, $summary->years());
    }

    public function test_a_track_stores_the_year_its_own_file_claims(): void
    {
        // Beside the album's, never instead of it: the container's year is what a page shows and is
        // reconciled FROM these values (see the migration). What the column buys is that a
        // corrected tag now lands somewhere at all.
        $this->albumTaggedYear(1999);
        $this->scan();

        $this->assertSame([1999, 1999], Track::query()->orderBy('track')->pluck('year')->all());
        $this->assertSame(1999, $this->datedAlbum()->year);
    }

    public function test_a_reread_fills_a_column_added_after_the_files_were_scanned(): void
    {
        // What a new column looks like on an existing library: NULL until its file is read again,
        // and a fast-path scan never reads it. This is the shape of every future column too, which
        // is why the flag is general rather than about years.
        $this->albumTaggedYear(2005);
        $this->scan();
        Track::query()->update(['year' => null]);

        $quiet = $this->scanner->scan([TrackType::Music]);

        $this->assertSame([null, null], Track::query()->orderBy('track')->pluck('year')->all());
        $this->assertSame(0, $quiet->reread(), 'the fast path read nothing');

        $summary = $this->scanner->scan([TrackType::Music], null, reread: true);

        $this->assertSame([2005, 2005], Track::query()->orderBy('track')->pluck('year')->all());
        $this->assertSame(2, $summary->reread(), 'both files were read again');
        $this->assertSame(0, $summary->updated(), 'and neither of them CHANGED');
    }

    public function test_an_unreadable_neighbour_leaves_the_year_alone(): void
    {
        // A file that cannot be read cannot vote, and one silent voice makes unanimity a guess.
        [$one, $two] = $this->albumTaggedYear(1992);
        $this->scan();

        Collection::query()->whereKey($this->datedAlbum()->getKey())->update(['year' => 1982]);
        $this->retag($two, ['hash' => 'y2', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 2, 'year' => 1992]);
        // File 1 is now unreadable, so the run cannot complete the picture.
        file_put_contents($one, '{"__fail": true}');

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1982, $this->datedAlbum()->year);
        $this->assertSame(0, $summary->years());
    }

    public function test_a_new_album_whose_files_disagree_gets_no_year(): void
    {
        // A new row is created with the year of whichever file the walk reached first, and the
        // unanimity rule then protects a stored year against disagreement — so without this, the
        // directory order would date the record for good. Which file comes first does not matter
        // here: either one would have left a year behind.
        $this->media('rock/01.mp3', ['hash' => 'y1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 1, 'year' => 1999]);
        $this->media('rock/02.mp3', ['hash' => 'y2', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 2, 'year' => 2001]);

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertNull($this->datedAlbum()->year);
        $this->assertSame(0, $summary->years(), 'nobody saw the row with a year, so nothing was corrected');
        $this->assertSame([1999, 2001], Track::query()->orderBy('track')->pluck('year')->all(), 'the evidence stays on the tracks');
    }

    public function test_a_new_album_whose_files_agree_takes_their_year(): void
    {
        $this->albumTaggedYear(2001);

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(2001, $this->datedAlbum()->year);
        $this->assertSame(0, $summary->years());
    }

    public function test_an_untagged_file_is_a_vote_so_a_new_album_with_one_gets_no_year(): void
    {
        // A NULL year is a value — the same rule that lets an album whose tags all lost their
        // year lose it too — so a file with none disagrees with a dated one like any other year
        // would. "Files with no year" in app:audit names it; tagging it dates the album.
        //
        // Two albums tagged as mirror images, because a single one passes on the old behaviour
        // whenever the walk happens to reach the untagged file first: whichever way round the
        // filesystem lists the two names, one of these albums would have kept 2001.
        $this->media('rock/01.mp3', ['hash' => 'y1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 1, 'year' => 2001]);
        $this->media('rock/02.mp3', ['hash' => 'y2', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 2]);
        $this->media('pop/01.mp3', ['hash' => 'y3', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Mirrored', 'track' => 1]);
        $this->media('pop/02.mp3', ['hash' => 'y4', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Mirrored', 'track' => 2, 'year' => 2001]);

        $this->scan();

        $this->assertNull($this->datedAlbum()->year);
        $this->assertNull(Collection::query()->where('name', 'Mirrored')->sole()->year);
    }

    public function test_fixing_the_odd_file_out_dates_a_new_album_on_the_next_scan(): void
    {
        // The way out of the NULL is an ordinary correction: the re-tagged file contradicts it,
        // the scan reads the rest before deciding, and they agree.
        [$one] = $this->albumTaggedYear(2001);
        $this->retag($one, ['hash' => 'y1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 1, 'year' => 1999]);
        $this->scan();
        $this->assertNull($this->datedAlbum()->year);

        // A later mtime than retag()'s, which the fast path would otherwise take as untouched.
        $this->media('rock/01.mp3', ['hash' => 'y1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 1, 'year' => 2001], time() + 20);
        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(2001, $this->datedAlbum()->year);
        $this->assertSame(1, $summary->years());
    }

    public function test_an_existing_album_keeps_its_year_when_one_file_loses_it(): void
    {
        // The new-album rule stops at the new album: an existing one keeps its stored year
        // against any disagreement — an untagged file included, the same vote as above — exactly
        // as it keeps it against a mis-typed one.
        [$one] = $this->albumTaggedYear(2001);
        $this->scan();

        $this->retag($one, ['hash' => 'y1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Dated', 'track' => 1]);
        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(2001, $this->datedAlbum()->year);
        $this->assertSame(0, $summary->years());
    }

    public function test_first_scan_inserts_tracks_collections_and_taxonomy(): void
    {
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Debut', 'genre' => 'Rock', 'track' => 1, 'year' => 1999]);
        $this->media('rock/02.mp3', ['hash' => 'h2', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Debut', 'genre' => 'Rock', 'track' => 2, 'year' => 1999]);

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(2, $summary->inserted());
        $this->assertSame(2, Track::count());
        // Two tracks, same album+artist → one deduped collection + one artist + one genre.
        $this->assertSame(1, Collection::count());
        $this->assertSame(1, Artist::count());
        $this->assertSame(1, Genre::count());

        $album = Collection::first();
        $this->assertSame('Debut', $album->name);
        $this->assertSame(1999, $album->year);
        $this->assertSame(Artist::first()->id, $album->album_artist_id);
    }

    public function test_unchanged_file_is_skipped_on_rescan_keeping_its_id(): void
    {
        $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb']);
        $this->scan();
        $id = Track::first()->id;

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(0, $summary->inserted() + $summary->updated() + $summary->renamed() + $summary->deleted());
        $this->assertSame($id, Track::first()->id);
    }

    public function test_retag_at_the_same_path_keeps_id_and_updates_tags(): void
    {
        $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'Old Title', 'artist' => 'A', 'album' => 'Alb', 'genre' => 'Rock']);
        $this->scan();
        $id = Track::first()->id;

        // Same audio (hash h1), new tags — and a bumped mtime so it misses the fast-path.
        $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'New Title', 'artist' => 'A', 'album' => 'Alb', 'genre' => 'Jazz'], time() + 5);

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1, $summary->updated());
        $this->assertSame(0, $summary->inserted() + $summary->renamed() + $summary->deleted());
        $track = Track::first();
        $this->assertSame($id, $track->id, 'the re-tag must keep the same row id');
        $this->assertSame('New Title', $track->name);
        $this->assertSame('Jazz', $track->genre->name);
        // The abandoned "Rock" genre is now orphaned and pruned.
        $this->assertNull(Genre::where('name', 'Rock')->first());
    }

    public function test_measuring_a_file_in_place_keeps_its_id_and_stores_its_replaygain(): void
    {
        /*
         * What the Saturday rsgain run does to every file: the same audio, four new tags, a new
         * mtime. The track must keep its row (and with it every playlist, play and rating that
         * points at it) and come out carrying the four values.
         */
        $tags = ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb'];
        $this->media('a/01.mp3', $tags);
        $this->scan();
        $id = Track::first()->id;
        $this->assertNull(Track::first()->replaygain_track_gain);

        $this->media('a/01.mp3', [...$tags, 'trackGain' => -7.52, 'trackPeak' => 0.988525, 'albumGain' => -6.8, 'albumPeak' => 1.023438], time() + 5);
        $this->scanner->scan([TrackType::Music]);

        $track = Track::first();
        $this->assertSame($id, $track->id);
        $this->assertSame(-7.52, $track->replaygain_track_gain);
        $this->assertSame(0.988525, $track->replaygain_track_peak);
        $this->assertSame(-6.8, $track->replaygain_album_gain);
        $this->assertSame(1.023438, $track->replaygain_album_peak);

        // Tags taken off again take the values with them: the row follows the file.
        $this->media('a/01.mp3', $tags, time() + 10);
        $this->scanner->scan([TrackType::Music]);

        $this->assertNull(Track::first()->replaygain_track_gain);
        $this->assertNull(Track::first()->replaygain_album_peak);
    }

    public function test_moved_file_keeps_id_via_content_hash(): void
    {
        $old = $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb']);
        $this->scan();
        $id = Track::first()->id;

        // Move: same audio, new path.
        unlink($old);
        $this->media('b/99.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb']);

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1, $summary->renamed());
        $this->assertSame(0, $summary->inserted() + $summary->deleted());
        $this->assertSame(1, Track::count());
        $track = Track::first();
        $this->assertSame($id, $track->id, 'the move must keep the same row id');
        $this->assertStringEndsWith('b/99.mp3', $track->path);
    }

    public function test_deleted_file_is_removed_and_orphan_taxonomy_pruned(): void
    {
        $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'AlbA', 'genre' => 'Rock']);
        $keep = $this->media('b/01.mp3', ['hash' => 'h2', 'title' => 'Two', 'artist' => 'B', 'album' => 'AlbB', 'genre' => 'Jazz']);
        $this->scan();
        $this->assertSame(2, Track::count());

        unlink($this->root.'/a/01.mp3');

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1, $summary->deleted());
        $this->assertSame(1, Track::count());
        // A's taxonomy is orphaned → pruned; B's survives.
        $this->assertNull(Artist::where('name', 'A')->first());
        $this->assertNull(Collection::where('name', 'AlbA')->first());
        $this->assertNull(Genre::where('name', 'Rock')->first());
        $this->assertNotNull(Artist::where('name', 'B')->first());
        $this->assertNotNull(Genre::where('name', 'Jazz')->first());
        $this->assertFileExists($keep);
    }

    public function test_identical_audio_in_two_files_is_two_rows_sharing_a_hash(): void
    {
        $this->media('album/01.mp3', ['hash' => 'dup', 'title' => 'Song', 'artist' => 'A', 'album' => 'Album']);
        $this->media('bestof/01.mp3', ['hash' => 'dup', 'title' => 'Song', 'artist' => 'A', 'album' => 'Best Of']);

        $this->scan();

        $this->assertSame(2, Track::count());
        $tracks = Track::all();
        $this->assertSame(['dup', 'dup'], $tracks->pluck('content_hash')->all());
        $this->assertSame(1, $tracks->first()->clones()->count());
    }

    public function test_orphan_relinks_playlist_and_plays_to_a_surviving_clone(): void
    {
        $doomed = $this->media('a/01.mp3', ['hash' => 'dup', 'title' => 'Song', 'artist' => 'A', 'album' => 'Album']);
        $this->media('b/01.mp3', ['hash' => 'dup', 'title' => 'Song', 'artist' => 'A', 'album' => 'Best Of']);
        $this->scan();

        $doomedRow = Track::where('path', 'a/01.mp3')->firstOrFail();      // stored relative
        $survivor = Track::where('path', 'b/01.mp3')->firstOrFail();

        $user = User::factory()->create();
        $playlist = $user->playlists()->create(['name' => 'Mix', 'position' => 0]);
        $playlist->playlistTracks()->create(['track_id' => $doomedRow->id, 'position' => 0]);
        Play::create(['user_id' => $user->id, 'track_id' => $doomedRow->id, 'played_at' => now()]);

        // The surviving clone remains on disk; the doomed one is deleted.
        unlink($doomed);
        $this->scanner->scan([TrackType::Music]);

        $this->assertNull(Track::find($doomedRow->id), 'the orphaned row is hard-deleted');
        // The playlist entry and the play were repointed to the surviving clone, not cascaded away.
        $this->assertSame(1, PlaylistTrack::count());
        $this->assertSame($survivor->id, PlaylistTrack::first()->track_id);
        $this->assertSame(1, Play::count());
        $this->assertSame($survivor->id, Play::first()->track_id);
    }

    public function test_orphan_hands_its_ratings_to_a_surviving_clone_unless_the_listener_rated_that_too(): void
    {
        $doomed = $this->media('a/01.mp3', ['hash' => 'dup', 'title' => 'Song', 'artist' => 'A', 'album' => 'Album']);
        $this->media('b/01.mp3', ['hash' => 'dup', 'title' => 'Song', 'artist' => 'A', 'album' => 'Best Of']);
        $this->scan();

        $doomedRow = Track::where('path', 'a/01.mp3')->firstOrFail();
        $survivor = Track::where('path', 'b/01.mp3')->firstOrFail();

        // One listener rated only the doomed copy; another rated both, differently.
        $onlyDoomed = User::factory()->create();
        $both = User::factory()->create();
        Rating::create(['user_id' => $onlyDoomed->id, 'track_id' => $doomedRow->id, 'stars' => 4]);
        Rating::create(['user_id' => $both->id, 'track_id' => $doomedRow->id, 'stars' => 1]);
        Rating::create(['user_id' => $both->id, 'track_id' => $survivor->id, 'stars' => 5]);

        unlink($doomed);
        $this->scanner->scan([TrackType::Music]);

        $this->assertNull(Track::find($doomedRow->id));
        // The verdict moved with the audio, and the unique index held: the stars a listener gave
        // the surviving copy are the ones they keep.
        $this->assertSame(2, Rating::count());
        $this->assertSame(4, Rating::where('user_id', $onlyDoomed->id)->where('track_id', $survivor->id)->value('stars'));
        $this->assertSame(5, Rating::where('user_id', $both->id)->where('track_id', $survivor->id)->value('stars'));
    }

    public function test_correcting_an_album_tag_carries_its_ratings_to_the_album_it_becomes(): void
    {
        // A container is keyed on its name, so a corrected ALBUM tag files the same tracks under
        // a NEW collection and empties the old one, which the prune then deletes.
        $one = $this->media('a/01.mp3', ['hash' => 'r1', 'title' => 'One', 'artist' => 'A', 'album' => 'Chek Your Head', 'track' => 1]);
        $two = $this->media('a/02.mp3', ['hash' => 'r2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Chek Your Head', 'track' => 2]);
        $this->media('b/01.mp3', ['hash' => 'r3', 'title' => 'Other', 'artist' => 'A', 'album' => 'Check Your Head', 'track' => 9]);
        $this->scan();

        $typo = Collection::where('name', 'Chek Your Head')->sole();
        $right = Collection::where('name', 'Check Your Head')->sole();
        $onlyTypo = User::factory()->create();
        $both = User::factory()->create();
        Rating::create(['user_id' => $onlyTypo->id, 'collection_id' => $typo->id, 'stars' => 4]);
        Rating::create(['user_id' => $both->id, 'collection_id' => $typo->id, 'stars' => 1]);
        Rating::create(['user_id' => $both->id, 'collection_id' => $right->id, 'stars' => 5]);

        $this->retag($one, ['hash' => 'r1', 'title' => 'One', 'artist' => 'A', 'album' => 'Check Your Head', 'track' => 1]);
        $this->retag($two, ['hash' => 'r2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Check Your Head', 'track' => 2]);
        $this->scan();

        $this->assertNull(Collection::find($typo->id), 'the emptied container is still pruned');
        // The verdicts followed the tracks; a listener who rated both keeps the one they gave
        // the album that remains.
        $this->assertSame(2, Rating::count());
        $this->assertSame(4, Rating::where('user_id', $onlyTypo->id)->where('collection_id', $right->id)->value('stars'));
        $this->assertSame(5, Rating::where('user_id', $both->id)->where('collection_id', $right->id)->value('stars'));
    }

    public function test_correcting_an_album_tag_keeps_the_links_sent_for_it_working(): void
    {
        // A link to the album is already in somebody's chat. Were it to cascade with the emptied
        // row, it would stop working with nothing to say why — the guest cannot know the album
        // was renamed, and the sender never sees the link die.
        $one = $this->media('a/01.mp3', ['hash' => 'k1', 'title' => 'One', 'artist' => 'A', 'album' => 'Chek Your Head', 'track' => 1]);
        $this->media('b/01.mp3', ['hash' => 'k2', 'title' => 'Other', 'artist' => 'A', 'album' => 'Check Your Head', 'track' => 9]);
        $this->scan();

        $typo = Collection::where('name', 'Chek Your Head')->sole();
        $right = Collection::where('name', 'Check Your Head')->sole();
        $sender = User::factory()->create();
        // Both albums already shared by one sender: two links, and neither may swallow the other.
        $toTypo = Share::factory()->for($sender)->ofAlbum($typo)->create(['updated_at' => now()->subDay()]);
        $toRight = Share::factory()->for($sender)->ofAlbum($right)->create();
        $expired = Share::factory()->ofAlbum($typo)->expired()->create();

        $this->retag($one, ['hash' => 'k1', 'title' => 'One', 'artist' => 'A', 'album' => 'Check Your Head', 'track' => 1]);
        $this->scan();

        $this->assertNull(Collection::find($typo->id), 'the emptied container is still pruned');
        $this->assertSame(3, Share::count());
        $this->assertSame($right->id, $toTypo->fresh()->collection_id, 'the link names the album its tracks moved to');
        $this->assertSame($right->id, $toRight->fresh()->collection_id);
        // A dead link moves too, so renewing it brings back the URL that was sent.
        $this->assertSame($right->id, $expired->fresh()->collection_id);
        $this->assertTrue($toTypo->fresh()->updated_at->equalTo($toTypo->updated_at), 'a relink is nobody\'s edit');
    }

    public function test_correcting_a_book_title_keeps_each_readers_place_in_it(): void
    {
        // The audiobook area exists so a reader picks up where they left off; a corrected TALB
        // files the chapters under a new book, and the bookmark would cascade with the old one.
        $ab = $this->makeAudiobookRoot();
        @mkdir($ab.'/Stand', 0777, true);
        $chapter = fn (string $file, string $book) => file_put_contents($ab.'/Stand/'.$file, json_encode([
            'hash' => 'b'.$file, 'title' => 'Chapter '.$file, 'composer' => 'King', 'artist' => 'Reader', 'album' => $book,
        ]));
        $chapter('01.mp3', 'The Stnad');
        $chapter('02.mp3', 'The Stnad');
        $this->scanner->scan([TrackType::Audiobook]);

        $typo = Collection::query()->where('type', CollectionType::Audiobook)->sole();
        $second = Track::where('path', 'Stand/02.mp3')->sole();
        $reader = User::factory()->create();
        $lastHere = now()->subWeeks(2)->startOfSecond();
        AudiobookBookmark::create(['user_id' => $reader->id, 'collection_id' => $typo->id, 'track_id' => $second->id, 'position_ms' => 61_000]);
        AudiobookBookmark::query()->where('user_id', $reader->id)->toBase()->update(['updated_at' => $lastHere]);

        $chapter('01.mp3', 'The Stand');
        $chapter('02.mp3', 'The Stand');
        touch($ab.'/Stand/01.mp3', time() + 10);
        touch($ab.'/Stand/02.mp3', time() + 10);
        $this->scanner->scan([TrackType::Audiobook]);

        $book = Collection::query()->where('type', CollectionType::Audiobook)->sole();
        $this->assertSame('The Stand', $book->name);
        $bookmark = AudiobookBookmark::query()->where('user_id', $reader->id)->sole();
        $this->assertSame($book->id, $bookmark->collection_id);
        $this->assertSame($second->id, $bookmark->track_id);
        $this->assertSame(61_000, $bookmark->position_ms);
        // Still a fortnight old: the shelf of books in progress is ordered by it.
        $this->assertTrue($bookmark->updated_at->equalTo($lastHere));
    }

    public function test_an_album_split_in_two_by_a_retag_lets_its_ratings_and_links_go(): void
    {
        $one = $this->media('a/01.mp3', ['hash' => 's1', 'title' => 'One', 'artist' => 'A', 'album' => 'Both', 'track' => 1]);
        $two = $this->media('a/02.mp3', ['hash' => 's2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Both', 'track' => 2]);
        $this->scan();
        $both = Collection::where('name', 'Both')->sole();
        Rating::create(['user_id' => User::factory()->create()->id, 'collection_id' => $both->id, 'stars' => 3]);
        Share::factory()->ofAlbum($both)->create();

        // Half to one album, half to another: neither is obviously the record that was rated.
        $this->retag($one, ['hash' => 's1', 'title' => 'One', 'artist' => 'A', 'album' => 'Left', 'track' => 1]);
        $this->retag($two, ['hash' => 's2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Right', 'track' => 2]);
        $this->scan();

        $this->assertNull(Collection::find($both->id));
        $this->assertSame(0, Rating::count());
        $this->assertSame(0, Share::count());
    }

    public function test_renaming_an_artist_keeps_the_links_sent_for_them_working(): void
    {
        // An artist is keyed on its name, so a rename beyond a change of case credits the tracks
        // to a NEW row, and the prune deletes the old one — the share's cascade with it, unless
        // the links move first. That ordering is what this pins: the old row IS pruned, and the
        // links outlive it.
        $one = $this->media('a/01.mp3', ['hash' => 'p1', 'title' => 'One', 'artist' => 'The Bnad', 'album' => 'Debut', 'track' => 1]);
        $two = $this->media('a/02.mp3', ['hash' => 'p2', 'title' => 'Two', 'artist' => 'The Bnad', 'album' => 'Debut', 'track' => 2]);
        $this->scan();

        $typo = Artist::where('name', 'The Bnad')->sole();
        $live = Share::factory()->ofArtist($typo)->create(['updated_at' => now()->subDay()]);
        $expired = Share::factory()->ofArtist($typo)->expired()->create();

        $this->retag($one, ['hash' => 'p1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Debut', 'track' => 1]);
        $this->retag($two, ['hash' => 'p2', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Debut', 'track' => 2]);
        $this->scan();

        $right = Artist::where('name', 'The Band')->sole();
        $this->assertNull(Artist::find($typo->id), 'the emptied artist is still pruned');
        $this->assertSame(2, Share::count());
        $this->assertSame($right->id, $live->fresh()->artist_id, 'the link names the artist the tracks moved to');
        // A dead link moves too, so renewing it brings back the URL that was sent.
        $this->assertSame($right->id, $expired->fresh()->artist_id);
        $this->assertTrue($live->fresh()->updated_at->equalTo($live->updated_at), 'a relink is nobody\'s edit');
    }

    public function test_renaming_a_featured_credit_moves_its_links_to_the_new_credit_rather_than_the_band(): void
    {
        // THE ARM DECIDES. The "feat." row performs one track on the band's own record. Renamed,
        // that track is credited to the new row as performer AND to the band through its album —
        // two artists, if the question were the union, and the link would die. Asked per arm, the
        // performer credit went to exactly one place.
        $this->media('a/01.mp3', ['hash' => 'f1', 'title' => 'Parasite Eve', 'artist' => 'Bring Me The Horizon', 'album' => 'Post Human', 'track' => 1]);
        $feature = $this->media('a/02.mp3', ['hash' => 'f2', 'title' => 'Kingslayer', 'artist' => 'Bring Me The Horizon feat. BABYMETAL', 'albumArtist' => 'Bring Me The Horizon', 'album' => 'Post Human', 'track' => 2]);
        $this->scan();

        $old = Artist::where('name', 'Bring Me The Horizon feat. BABYMETAL')->sole();
        $share = Share::factory()->ofArtist($old)->create();

        $this->retag($feature, ['hash' => 'f2', 'title' => 'Kingslayer', 'artist' => 'Bring Me The Horizon & BABYMETAL', 'albumArtist' => 'Bring Me The Horizon', 'album' => 'Post Human', 'track' => 2]);
        $this->scan();

        $this->assertNull(Artist::find($old->id));
        $this->assertSame(Artist::where('name', 'Bring Me The Horizon & BABYMETAL')->sole()->id, $share->fresh()->artist_id);
    }

    public function test_correcting_a_compilation_owner_moves_its_links_to_the_new_owner(): void
    {
        // An artist credited only through its records: it performs nothing. A corrected
        // album-artist tag files each record under a new container keyed on the new owner, and
        // that owner is where the link goes — every record of theirs went there, and the
        // performers on them never come into it.
        $tags = fn (string $hash, string $artist, string $album, string $owner) => ['hash' => $hash, 'title' => $hash, 'artist' => $artist, 'albumArtist' => $owner, 'album' => $album];
        $one = $this->media('c/01.mp3', $tags('v1', 'Somebody', 'Hits', 'Various Artsits'));
        $two = $this->media('c/02.mp3', $tags('v2', 'Somebody Else', 'Hits', 'Various Artsits'));
        $three = $this->media('d/01.mp3', $tags('v3', 'A Third Act', 'More Hits', 'Various Artsits'));
        $this->scan();

        $typo = Artist::where('name', 'Various Artsits')->sole();
        $share = Share::factory()->ofArtist($typo)->create();

        $this->retag($one, $tags('v1', 'Somebody', 'Hits', 'Various Artists'));
        $this->retag($two, $tags('v2', 'Somebody Else', 'Hits', 'Various Artists'));
        $this->retag($three, $tags('v3', 'A Third Act', 'More Hits', 'Various Artists'));
        $this->scan();

        $this->assertNull(Artist::find($typo->id));
        $this->assertSame(Artist::where('name', 'Various Artists')->sole()->id, $share->fresh()->artist_id);
    }

    public function test_an_album_artist_corrected_into_an_existing_artist_hands_over_its_links(): void
    {
        // The "Motorhead" shape from the real library: a row that owns one record whose files all
        // tag "Motörhead" as performer, so it reads as an artist with one album and no songs of
        // its own. Corrected, the record joins the artist who already performs it. A sender who
        // had shared both ends up with two links to one artist, and both keep working.
        $one = $this->media('m/01.mp3', ['hash' => 'm1', 'title' => 'Ace of Spades', 'artist' => 'Motörhead', 'albumArtist' => 'Motorhead', 'album' => 'Ace of Spades', 'track' => 1]);
        $two = $this->media('m/02.mp3', ['hash' => 'm2', 'title' => 'Love Me Like a Reptile', 'artist' => 'Motörhead', 'albumArtist' => 'Motorhead', 'album' => 'Ace of Spades', 'track' => 2]);
        $this->scan();

        $wrong = Artist::where('name', 'Motorhead')->sole();
        $right = Artist::where('name', 'Motörhead')->sole();
        $sender = User::factory()->create();
        $toWrong = Share::factory()->for($sender)->ofArtist($wrong)->create();
        $toRight = Share::factory()->for($sender)->ofArtist($right)->create();

        $this->retag($one, ['hash' => 'm1', 'title' => 'Ace of Spades', 'artist' => 'Motörhead', 'albumArtist' => 'Motörhead', 'album' => 'Ace of Spades', 'track' => 1]);
        $this->retag($two, ['hash' => 'm2', 'title' => 'Love Me Like a Reptile', 'artist' => 'Motörhead', 'albumArtist' => 'Motörhead', 'album' => 'Ace of Spades', 'track' => 2]);
        $this->scan();

        $this->assertNull(Artist::find($wrong->id));
        $this->assertSame(2, Share::count());
        $this->assertSame($right->id, $toWrong->fresh()->artist_id);
        $this->assertSame($right->id, $toRight->fresh()->artist_id);
    }

    public function test_an_artist_split_in_two_by_a_retag_lets_its_links_go(): void
    {
        // Half to one name, half to another: neither is obviously the artist the link meant.
        $one = $this->media('a/01.mp3', ['hash' => 'x1', 'title' => 'One', 'artist' => 'Both', 'album' => 'Alb', 'track' => 1]);
        $two = $this->media('a/02.mp3', ['hash' => 'x2', 'title' => 'Two', 'artist' => 'Both', 'album' => 'Alb', 'track' => 2]);
        $this->scan();
        $both = Artist::where('name', 'Both')->sole();
        Share::factory()->ofArtist($both)->create();

        $this->retag($one, ['hash' => 'x1', 'title' => 'One', 'artist' => 'Left', 'album' => 'Alb', 'track' => 1]);
        $this->retag($two, ['hash' => 'x2', 'title' => 'Two', 'artist' => 'Right', 'album' => 'Alb', 'track' => 2]);
        $this->scan();

        $this->assertNull(Artist::find($both->id));
        $this->assertSame(0, Share::count());
    }

    public function test_an_artist_whose_files_are_gone_lets_its_links_go(): void
    {
        // Nothing moved anywhere, so there is nowhere to send the link: the cascade stands.
        $gone = $this->media('a/01.mp3', ['hash' => 'g1', 'title' => 'One', 'artist' => 'Gone', 'album' => 'Alb']);
        $this->media('b/01.mp3', ['hash' => 'g2', 'title' => 'Two', 'artist' => 'Stays', 'album' => 'Other']);
        $this->scan();
        Share::factory()->ofArtist(Artist::where('name', 'Gone')->sole())->create();

        unlink($gone);
        $this->scan();

        $this->assertNull(Artist::where('name', 'Gone')->first());
        $this->assertSame(0, Share::count());
    }

    public function test_a_link_to_an_artist_the_scan_did_not_empty_stays_where_it_is(): void
    {
        // Every track's PERFORMER moved, but the record is still theirs by its album-artist tag,
        // so the artist is still credited with all of it and the link still means it. "Emptied"
        // is the union's question, not the performer's.
        $tags = fn (string $hash, string $artist) => ['hash' => $hash, 'title' => $hash, 'artist' => $artist, 'albumArtist' => 'Stays', 'album' => 'Alb'];
        $one = $this->media('a/01.mp3', $tags('s1', 'Stays'));
        $two = $this->media('a/02.mp3', $tags('s2', 'Stays'));
        $this->scan();
        $stays = Artist::where('name', 'Stays')->sole();
        $share = Share::factory()->ofArtist($stays)->create();

        $this->retag($one, $tags('s1', 'Stays feat. Someone'));
        $this->retag($two, $tags('s2', 'Stays feat. Someone'));
        $this->scan();

        $this->assertNotNull(Artist::find($stays->id));
        $this->assertSame($stays->id, $share->fresh()->artist_id);
    }

    public function test_renaming_an_artist_carries_the_mixes_that_name_them(): void
    {
        // A mix rule has no foreign key: left alone it keeps the dead id, and the mix — and every
        // link to it — silently loses the artist's songs. No share names the artist here, so the
        // mix alone is what makes the scan look.
        $one = $this->media('a/01.mp3', ['hash' => 'q1', 'title' => 'One', 'artist' => 'The Bnad', 'album' => 'Debut', 'track' => 1, 'year' => 1994]);
        $two = $this->media('a/02.mp3', ['hash' => 'q2', 'title' => 'Two', 'artist' => 'The Bnad', 'album' => 'Debut', 'track' => 2, 'year' => 1994]);
        $this->media('b/01.mp3', ['hash' => 'q3', 'title' => 'Three', 'artist' => 'Another', 'album' => 'Other', 'year' => 1994]);
        $this->scan();

        $typo = Artist::where('name', 'The Bnad')->sole();
        $another = Artist::where('name', 'Another')->sole();
        $mix = Mix::factory()->create([
            'rules' => ['artists' => [$typo->id, $another->id], 'yearFrom' => 1990],
            'updated_at' => now()->subDay(),
        ]);

        $this->retag($one, ['hash' => 'q1', 'title' => 'One', 'artist' => 'The Band', 'album' => 'Debut', 'track' => 1, 'year' => 1994]);
        $this->retag($two, ['hash' => 'q2', 'title' => 'Two', 'artist' => 'The Band', 'album' => 'Debut', 'track' => 2, 'year' => 1994]);
        $this->scan();

        $right = Artist::where('name', 'The Band')->sole();
        $this->assertNull(Artist::find($typo->id), 'the emptied artist is still pruned');
        $fresh = $mix->fresh();
        $this->assertSame([$right->id, $another->id], $fresh->rules['artists'], 'renamed in place, order kept');
        $this->assertSame(1990, $fresh->rules['yearFrom'], 'the other rules are untouched');
        $this->assertTrue($fresh->updated_at->equalTo($mix->updated_at), 'a relink is nobody\'s edit');
        $this->assertSame(3, MixTracks::for($fresh)->count(), 'the mix still holds the renamed artist\'s songs');
    }

    public function test_an_artist_folded_into_one_a_mix_already_names_is_named_once(): void
    {
        // The Motorhead shape again: a mix that named both rows ends up naming the survivor once.
        // A repeat would match nothing more, and the next save's `distinct` would refuse it.
        $one = $this->media('m/01.mp3', ['hash' => 'n1', 'title' => 'Ace of Spades', 'artist' => 'Motörhead', 'albumArtist' => 'Motorhead', 'album' => 'Ace of Spades', 'track' => 1]);
        $this->scan();

        $wrong = Artist::where('name', 'Motorhead')->sole();
        $right = Artist::where('name', 'Motörhead')->sole();
        $mix = Mix::factory()->create(['rules' => ['artists' => [$wrong->id, $right->id]]]);

        $this->retag($one, ['hash' => 'n1', 'title' => 'Ace of Spades', 'artist' => 'Motörhead', 'albumArtist' => 'Motörhead', 'album' => 'Ace of Spades', 'track' => 1]);
        $this->scan();

        $this->assertNull(Artist::find($wrong->id));
        $this->assertSame([$right->id], $mix->fresh()->rules['artists']);
    }

    public function test_an_artist_split_in_two_leaves_the_mix_rule_alone(): void
    {
        // Neither half is obviously the artist the rule meant. The dead id stays, matches nothing,
        // and the edit form leaves it out — the same answer the cascade gives a share link.
        $one = $this->media('a/01.mp3', ['hash' => 'w1', 'title' => 'One', 'artist' => 'Both', 'album' => 'Alb', 'track' => 1]);
        $two = $this->media('a/02.mp3', ['hash' => 'w2', 'title' => 'Two', 'artist' => 'Both', 'album' => 'Alb', 'track' => 2]);
        $this->scan();
        $both = Artist::where('name', 'Both')->sole();
        $mix = Mix::factory()->create(['rules' => ['artists' => [$both->id]]]);

        $this->retag($one, ['hash' => 'w1', 'title' => 'One', 'artist' => 'Left', 'album' => 'Alb', 'track' => 1]);
        $this->retag($two, ['hash' => 'w2', 'title' => 'Two', 'artist' => 'Right', 'album' => 'Alb', 'track' => 2]);
        $this->scan();

        $this->assertNull(Artist::find($both->id));
        $this->assertSame([$both->id], $mix->fresh()->rules['artists']);
    }

    public function test_renaming_a_genre_carries_the_mixes_that_name_it(): void
    {
        // A genre is keyed on its name too, so "Postrock" → "Post-Rock" files the songs under a new
        // row and prunes the old one. A mix of "Postrock" must still be a mix of those songs.
        $one = $this->media('a/01.mp3', ['hash' => 'r1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb', 'track' => 1, 'genre' => 'Postrock']);
        $two = $this->media('a/02.mp3', ['hash' => 'r2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Alb', 'track' => 2, 'genre' => 'Postrock']);
        $this->media('b/01.mp3', ['hash' => 'r3', 'title' => 'Three', 'artist' => 'B', 'album' => 'Other', 'genre' => 'Doom']);
        $this->scan();

        $typo = Genre::where('name', 'Postrock')->sole();
        $doom = Genre::where('name', 'Doom')->sole();
        $mix = Mix::factory()->create([
            'rules' => ['genres' => [$doom->id, $typo->id]],
            'updated_at' => now()->subDay(),
        ]);

        $this->retag($one, ['hash' => 'r1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb', 'track' => 1, 'genre' => 'Post-Rock']);
        $this->retag($two, ['hash' => 'r2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Alb', 'track' => 2, 'genre' => 'Post-Rock']);
        $this->scan();

        $right = Genre::where('name', 'Post-Rock')->sole();
        $this->assertNull(Genre::find($typo->id), 'the emptied genre is still pruned');
        $fresh = $mix->fresh();
        $this->assertSame([$doom->id, $right->id], $fresh->rules['genres']);
        $this->assertTrue($fresh->updated_at->equalTo($mix->updated_at));
        $this->assertSame(3, MixTracks::for($fresh)->count());
    }

    public function test_a_genre_split_in_two_leaves_the_mix_rule_alone(): void
    {
        $one = $this->media('a/01.mp3', ['hash' => 't1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb', 'track' => 1, 'genre' => 'Mixed']);
        $two = $this->media('a/02.mp3', ['hash' => 't2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Alb', 'track' => 2, 'genre' => 'Mixed']);
        $this->scan();
        $mixed = Genre::where('name', 'Mixed')->sole();
        $mix = Mix::factory()->create(['rules' => ['genres' => [$mixed->id]]]);

        $this->retag($one, ['hash' => 't1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb', 'track' => 1, 'genre' => 'Rock']);
        $this->retag($two, ['hash' => 't2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Alb', 'track' => 2, 'genre' => 'Pop']);
        $this->scan();

        $this->assertNull(Genre::find($mixed->id));
        $this->assertSame([$mixed->id], $mix->fresh()->rules['genres']);
    }

    public function test_unreadable_file_is_skipped_and_does_not_abort_the_scan(): void
    {
        $this->media('a/good.mp3', ['hash' => 'h1', 'title' => 'Good', 'artist' => 'A', 'album' => 'Alb']);
        $this->media('a/bad.mp3', ['__fail' => true]);

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1, $summary->inserted());
        $this->assertSame(1, $summary->errors());
        $this->assertSame(1, Track::count());

        // The skip is captured with its path + reason (never a silent drop).
        $skipped = $summary->results[TrackType::Music->value]->skipped;
        $this->assertCount(1, $skipped);
        $this->assertStringEndsWith('a/bad.mp3', $skipped[0]['path']);
        $this->assertNotSame('', $skipped[0]['reason']);
    }

    public function test_an_unconfigured_area_is_skipped_not_failed(): void
    {
        // The common "I have no audiobooks" case: an empty path is not an error.
        config(['mixtape.library.paths.audiobooks' => '']);

        $summary = $this->scanner->scan([TrackType::Audiobook]);

        $this->assertSame(0, $summary->discovered());
        $this->assertSame(0, $summary->inserted() + $summary->deleted());
    }

    public function test_a_configured_but_missing_path_still_aborts(): void
    {
        // A non-empty path that isn't a directory is a real problem (typo /
        // dropped mount) — it must throw so the command alerts, never silently
        // scan zero files and orphan-delete the area.
        config(['mixtape.library.paths.music' => '/no/such/mixtape/dir']);

        $this->expectException(\RuntimeException::class);
        $this->scanner->scan([TrackType::Music]);
    }

    public function test_zero_files_in_a_populated_area_skips_pruning(): void
    {
        $a = $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb']);
        $b = $this->media('a/02.mp3', ['hash' => 'h2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Alb']);
        $this->scan();
        $this->assertSame(2, Track::count());

        // The directory still exists but is now empty (e.g. a dropped mount).
        unlink($a);
        unlink($b);

        $summary = $this->scanner->scan([TrackType::Music]);

        // Guard: nothing is deleted or pruned — the library is left intact…
        $this->assertSame(0, $summary->discovered());
        $this->assertSame(0, $summary->deleted());
        $this->assertSame(2, Track::count());
        $this->assertNotNull(Artist::where('name', 'A')->first());
        // …and it is flagged so the command can escalate to an alert.
        $this->assertTrue($summary->results[TrackType::Music->value]->skippedEmpty);
        $this->assertSame(2, $summary->results[TrackType::Music->value]->protectedRows);
    }

    public function test_zero_files_with_no_existing_rows_is_a_harmless_noop(): void
    {
        // Empty area, empty DB → nothing to protect, nothing to do, no error.
        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(0, $summary->discovered());
        $this->assertSame(0, Track::count());
    }

    public function test_path_is_stored_relative_to_the_area_root(): void
    {
        $this->media('Artist/Album/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb']);
        $this->scan();

        $track = Track::firstOrFail();
        $this->assertSame('Artist/Album/01.mp3', $track->path);           // relative, no server prefix
        $this->assertSame($this->root.'/Artist/Album/01.mp3', $track->absolutePath());
    }

    public function test_relocating_the_root_is_a_fast_path_noop(): void
    {
        $this->media('a/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Alb']);
        $this->media('a/02.mp3', ['hash' => 'h2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Alb']);
        $this->scan();

        $before = Track::query()->orderBy('path')->pluck('id', 'path')->all();
        $this->assertSame(['a/01.mp3', 'a/02.mp3'], array_keys($before));

        // Actually move the whole collection to a new root (rename preserves the
        // files' mtimes + contents), then point the config there.
        $moved = $this->root.'-moved';
        rename($this->root, $moved);
        $this->root = $moved;                          // so tearDown cleans the new location
        config(['mixtape.library.paths.music' => $moved]);

        $summary = $this->scanner->scan([TrackType::Music]);

        // Relative paths still match on (path, size, mtime): nothing changes.
        $this->assertSame(0, $summary->inserted() + $summary->updated() + $summary->renamed() + $summary->deleted());
        $this->assertSame($before, Track::query()->orderBy('path')->pluck('id', 'path')->all());
    }

    public function test_same_relative_path_in_two_areas_are_distinct_rows(): void
    {
        // music/Foo/01.mp3 and audiobooks/Foo/01.mp3 — identical relative path,
        // different areas. UNIQUE(path) would have collided; UNIQUE(type, path)
        // keeps them as two rows.
        $this->media('Foo/01.mp3', ['hash' => 'm1', 'title' => 'Song', 'artist' => 'A', 'album' => 'Alb']);

        $ab = $this->makeAudiobookRoot();
        @mkdir($ab.'/Foo', 0777, true);
        file_put_contents($ab.'/Foo/01.mp3', json_encode([
            'hash' => 'b1', 'title' => 'Chapter', 'composer' => 'Author', 'artist' => 'Narrator', 'album' => 'Book',
        ]));

        $this->scanner->scan([TrackType::Music, TrackType::Audiobook]);

        $this->assertSame(2, Track::count());
        $this->assertSame(1, Track::where('type', TrackType::Music)->where('path', 'Foo/01.mp3')->count());
        $this->assertSame(1, Track::where('type', TrackType::Audiobook)->where('path', 'Foo/01.mp3')->count());
    }

    public function test_an_anthology_is_one_book_however_many_authors_its_chapters_name(): void
    {
        /*
         * THE CASE A REAL LIBRARY FINDS. TCOM is a per-FILE tag and an anthology uses it per
         * story: "Necrophobia 1" names four authors across its 33 chapters and "Necrophobia 2"
         * names five, and some chapters carry no author tag at all.
         *
         * With `author_id` in the collection's dedup key, each of those authors opens a book
         * of its own — eleven collection rows sharing two names, which is what
         * a reader would have seen in the listing. The author belongs on the chapter.
         */
        $ab = $this->makeAudiobookRoot();
        @mkdir($ab.'/Necrophobia', 0777, true);

        $chapters = [
            ['01.mp3', 'Lovecraft'],
            ['02.mp3', 'Lumley'],
            ['03.mp3', 'Meyrink'],
            ['04.mp3', 'Lovecraft'],   // an author may write more than one story
            ['05.mp3', null],          // and a chapter may name nobody at all
        ];

        foreach ($chapters as [$file, $author]) {
            file_put_contents($ab.'/Necrophobia/'.$file, json_encode(array_filter([
                'hash' => 'n'.$file,
                'title' => 'Story '.$file,
                'composer' => $author,
                'artist' => 'Lutz Riedel',
                'album' => 'Necrophobia 1',
            ], fn ($value) => $value !== null)));
        }

        $this->scanner->scan([TrackType::Audiobook]);

        // ONE book, not one per author.
        $book = Collection::query()->where('type', CollectionType::Audiobook)->sole();
        $this->assertSame('Necrophobia 1', $book->name);
        $this->assertSame(5, $book->tracks()->count());

        // Three authors exist, each pinned to the chapters they wrote, and the untagged
        // chapter is null rather than borrowing a neighbour's name.
        $this->assertSame(3, Author::count());
        $this->assertSame(3, $book->authors()->count('authors.id'));
        $this->assertSame(2, Track::query()->whereRelation('author', 'name', 'Lovecraft')->count());
        $this->assertSame(1, Track::query()->where('type', TrackType::Audiobook)->whereNull('author_id')->count());

        // The narrator is unchanged in shape — one name across the book here.
        $this->assertSame(1, $book->narrators()->count('narrators.id'));
    }

    public function test_a_music_track_never_takes_an_author(): void
    {
        // The other half of the moved column: `author_id` is audiobook-only, and the tracks
        // CHECK says so on Postgres. The scanner must not hand a music track its composer
        // tag as an author — TCOM stays free text in `composer` for music.
        $this->media('metal/01.mp3', [
            'hash' => 'm1', 'title' => 'Song', 'artist' => 'A', 'album' => 'Alb', 'composer' => 'Some Composer',
        ]);

        $this->scan();

        $track = Track::sole();
        $this->assertNull($track->author_id);
        $this->assertSame('Some Composer', $track->composer);
        $this->assertSame(0, Author::count());
    }

    public function test_a_scan_populates_the_folded_search_columns(): void
    {
        // The guarantee behind "migrate:fresh + app:update on a clean database":
        // every row the scanner writes must come out searchable, with no backfill
        // step. The scanner never touches these columns itself — HasFoldedName
        // hangs them off the `name` mutator, and this is what proves the scanner's
        // write paths all go through it (Track::create + firstOrCreate here).
        $this->media('metal/01.mp3', [
            'hash' => 'f1', 'title' => 'Kroniksy', 'artist' => 'Mgła', 'album' => 'Straße der Besten', 'genre' => 'Métal',
        ]);

        $this->scan();

        $track = Track::sole();
        $this->assertSame('kroniksy', $track->name_fold);
        $this->assertSame('mgla', Artist::sole()->name_fold);
        $this->assertSame('strasse der besten', Collection::sole()->name_fold);
        $this->assertSame('metal', Genre::sole()->name_fold);
    }

    public function test_a_retag_refolds_the_name(): void
    {
        // The other half: a re-tag is an UPDATE through fill()->save(), so the fold
        // must follow the new title. A stale fold is a silent search miss — the row
        // simply stops being findable under its own name, with nothing failing.
        $this->media('metal/01.mp3', ['hash' => 'f1', 'title' => 'Wrong Titel', 'artist' => 'Mgła', 'album' => 'Exercises']);
        $this->scan();

        $this->media('metal/01.mp3', ['hash' => 'f1', 'title' => 'Gruzia', 'artist' => 'Mgła', 'album' => 'Exercises']);
        $this->scan();

        $this->assertSame('gruzia', Track::sole()->name_fold);
    }

    /**
     * A CASE-ONLY RENAME IS STILL A RENAME: an artist tagged "NARGAROTH" is re-tagged
     * "Nargaroth", `app:update` runs, and without this the app goes on saying NARGAROTH.
     *
     * It fell exactly between the scanner's two working paths. A genuinely different name misses
     * the case-insensitive lookup, so it mints a row and the old one is pruned; an identical name
     * finds its row and needs nothing. A re-cased name FINDS the row — dedup is a column
     * collation — and `firstOrCreate` then hands it back untouched: no insert, no update, nothing
     * to notice.
     *
     * The id is asserted as hard as the name. Renaming in place is the whole point: minting a new
     * artist would break every URL to them, and any share pointing at the old id with it.
     */
    public function test_a_case_only_retag_renames_the_artist_in_place(): void
    {
        $this->media('metal/01.mp3', ['hash' => 'n1', 'title' => 'Black Metal ist Krieg', 'artist' => 'NARGAROTH', 'album' => 'Dedication']);
        $this->scan();

        $id = Artist::sole()->id;

        $this->media('metal/01.mp3', ['hash' => 'n1', 'title' => 'Black Metal ist Krieg', 'artist' => 'Nargaroth', 'album' => 'Dedication'], time() + 5);
        $this->scan();

        $artist = Artist::sole();
        $this->assertSame('Nargaroth', $artist->name, 'the tags are the source of truth for the spelling too');
        $this->assertSame($id, $artist->id, 'the artist must be renamed, not replaced');
        // Through Eloquent, so the fold follows — it happens to be identical for a case change,
        // and asserting it keeps the write on the mutator's path rather than the builder's.
        $this->assertSame('nargaroth', $artist->name_fold);
    }

    /** The album-artist link is resolved through the same lookup, so it renames with it. */
    public function test_a_case_only_retag_renames_the_album_artist_too(): void
    {
        $this->media('metal/01.mp3', ['hash' => 'n1', 'title' => 'One', 'artist' => 'NARGAROTH', 'albumArtist' => 'NARGAROTH', 'album' => 'Dedication']);
        $this->scan();

        $albumId = Collection::sole()->id;

        $this->media('metal/01.mp3', ['hash' => 'n1', 'title' => 'One', 'artist' => 'Nargaroth', 'albumArtist' => 'Nargaroth', 'album' => 'Dedication'], time() + 5);
        $this->scan();

        // One artist, not two: the album-artist and the performer are the same row, and both
        // resolutions adopted the same new spelling.
        $this->assertSame(1, Artist::count());
        $this->assertSame('Nargaroth', Artist::sole()->name);
        // And the album stayed put rather than being re-created under a new owner.
        $this->assertSame($albumId, Collection::sole()->id);
        $this->assertSame(Artist::sole()->id, Collection::sole()->album_artist_id);
    }

    /** The same gap, one table over: an album's own title is deduped case-insensitively too. */
    public function test_a_case_only_retag_renames_the_album_in_place(): void
    {
        $this->media('metal/01.mp3', ['hash' => 'n1', 'title' => 'One', 'artist' => 'Nargaroth', 'album' => 'BLACK METAL IST KRIEG']);
        $this->scan();

        $id = Collection::sole()->id;

        $this->media('metal/01.mp3', ['hash' => 'n1', 'title' => 'One', 'artist' => 'Nargaroth', 'album' => 'Black Metal ist Krieg'], time() + 5);
        $this->scan();

        $album = Collection::sole();
        $this->assertSame('Black Metal ist Krieg', $album->name);
        $this->assertSame($id, $album->id, 'the album must be renamed, not replaced');
    }

    /**
     * THE PRECONDITION THE THREE TESTS ABOVE REST ON, asserted so it cannot rot silently.
     *
     * The suite runs on sqlite, whose DEFAULT collation is `BINARY` — case-sensitive — while
     * production is Postgres with a case-insensitive ICU collation. Left at the default, the two
     * engines did the opposite thing with a re-cased tag (Postgres reused the row and kept the
     * old spelling; sqlite minted a second row and pruned the first), so the bug above was
     * structurally invisible here and a test written against sqlite would have been asserting
     * the wrong engine's answer. The taxonomy migration now pins `nocase`; this is the assertion
     * that says so out loud.
     */
    public function test_the_test_database_dedupes_names_case_insensitively_like_production(): void
    {
        Artist::query()->create(['name' => 'NARGAROTH']);

        $this->assertNotNull(
            Artist::query()->where('name', 'Nargaroth')->first(),
            'the taxonomy name columns must be case-insensitive on this driver too, or the scanner tests above test nothing',
        );
    }

    /**
     * Plant a cached cover for a track id, as if someone had viewed it. Returns the
     * cache path so a test can assert on its fate.
     */
    private function cachedCover(string $id): string
    {
        $path = storage_path('app/private/covers/'.$id.'.jpg');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, 'cached-jpeg');

        return $path;
    }

    public function test_a_retag_drops_the_files_cached_cover(): void
    {
        // The invalidation the cache key cannot do itself: a track's id is a hash of
        // the audio FRAMES, so re-tagging (which is how embedded art is replaced) keeps
        // the id and therefore the cache key. Without this the old picture would be
        // served for good — the file's bytes changed, the key did not.
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut']);
        $this->scan();

        $track = Track::sole();
        $cached = $this->cachedCover($track->id);

        // Same path, different bytes → pass 1 sees a re-tag.
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One (Remastered)', 'artist' => 'A', 'album' => 'Debut']);
        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1, $summary->updated());
        $this->assertSame(1, $summary->coversForgotten());
        $this->assertFileDoesNotExist($cached);
        // The row itself is untouched by the invalidation — same id, so playlists and
        // play history still point at it.
        $this->assertSame($track->id, Track::sole()->id);
    }

    public function test_an_unchanged_file_keeps_its_cached_cover(): void
    {
        // The other side of the same coin: the fast-path must not throw away work. A
        // scan that changes nothing may not cost every viewed cover a re-extraction.
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut']);
        $this->scan();

        $cached = $this->cachedCover(Track::sole()->id);

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(0, $summary->coversForgotten());
        $this->assertFileExists($cached);
    }

    public function test_a_deleted_track_takes_its_cached_cover_with_it(): void
    {
        // TWO files, because deleting the only one leaves the area empty and trips the
        // "found 0 files but rows exist" guard, which protects every row instead of
        // pruning — nothing would be deleted and the test would be measuring the guard.
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut']);
        $this->media('rock/02.mp3', ['hash' => 'h2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Debut']);
        $this->scan();

        $doomed = Track::query()->where('path', 'rock/01.mp3')->sole();
        $survivor = Track::query()->where('path', 'rock/02.mp3')->sole();
        $cached = $this->cachedCover($doomed->id);
        $keep = $this->cachedCover($survivor->id);

        unlink($this->root.'/rock/01.mp3');
        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1, $summary->deleted());
        $this->assertFileDoesNotExist($cached);
        // And only that one: the surviving track's cover is untouched.
        $this->assertFileExists($keep);
    }

    public function test_changing_an_albums_art_drops_its_cached_variants(): void
    {
        // An album's cache key carries the source image's mtime, so a *replaced* image
        // lands on a new key on its own. What needs dropping is the old variants, which
        // no request can reach again — the album's recorded path changing is the signal.
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut']);
        $this->rawFile('rock/folder.jpg', 'jpeg-bytes');
        $this->scan();

        $album = Collection::sole();
        $stale = storage_path('app/private/covers/album-'.$album->id.'-1700000000.jpg');
        @mkdir(dirname($stale), 0777, true);
        file_put_contents($stale, 'old-scaled-copy');

        unlink($this->root.'/rock/folder.jpg');
        $this->rawFile('rock/cover.jpg', 'jpeg-bytes');
        $this->scan();

        $this->assertFileDoesNotExist($stale);
    }

    public function test_the_scan_records_the_albums_directory_image(): void
    {
        // The step that keeps cover lookup off the filesystem at request time: the
        // resolved image is stored AREA-RELATIVE, like every other path here, so
        // moving the collection to a new root doesn't invalidate it.
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut']);
        $this->rawFile('rock/folder.jpg', 'jpeg-bytes');

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1, $summary->covers());
        $this->assertSame('rock/folder.jpg', Collection::sole()->cover_path);
    }

    public function test_it_records_a_lone_differently_named_image(): void
    {
        // Art named after the album, which is only safe to take because it is the
        // directory's ONLY image — the same rule CoverService applies live.
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut']);
        $this->rawFile('rock/Debut.jpg', 'jpeg-bytes');

        $this->scan();

        $this->assertSame('rock/Debut.jpg', Collection::sole()->cover_path);
    }

    public function test_it_records_nothing_for_a_directory_with_no_image(): void
    {
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut']);

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertNull(Collection::sole()->cover_path);
        // Nothing to record is not a change — an all-null area must report 0, or the
        // counter would read as work done on every scan of a coverless library.
        $this->assertSame(0, $summary->covers());
    }

    public function test_a_multi_disc_set_records_the_first_discs_image(): void
    {
        // Discs in subdirectories: the album resolves to disc 1's image, where a
        // ripper puts the album art — and deterministically, not "whichever file the
        // storage engine returned first".
        $this->media('rock/[Disc 1]/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut', 'disc' => 1, 'track' => 1]);
        $this->media('rock/[Disc 2]/01.mp3', ['hash' => 'h2', 'title' => 'Two', 'artist' => 'A', 'album' => 'Debut', 'disc' => 2, 'track' => 1]);
        $this->rawFile('rock/[Disc 1]/folder.jpg', 'disc-one');
        $this->rawFile('rock/[Disc 2]/folder.jpg', 'disc-two');

        $this->scan();

        $this->assertSame('rock/[Disc 1]/folder.jpg', Collection::sole()->cover_path);
    }

    public function test_a_steady_state_rescan_records_no_cover_changes(): void
    {
        // The counter is the cheap signal that this step does nothing when nothing
        // moved — the same philosophy as pass 1's fast-path.
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut']);
        $this->rawFile('rock/folder.jpg', 'jpeg-bytes');
        $this->scan();

        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(0, $summary->covers());
        $this->assertSame('rock/folder.jpg', Collection::sole()->cover_path);
    }

    public function test_removing_the_image_clears_the_recorded_path(): void
    {
        // A recorded path that has gone must be UNRECORDED, not left behind: a
        // listing decides whether to show a thumbnail from this column, and a
        // lingering path would advertise an image that 404s.
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut']);
        $this->rawFile('rock/folder.jpg', 'jpeg-bytes');
        $this->scan();

        unlink($this->root.'/rock/folder.jpg');
        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1, $summary->covers());
        $this->assertNull(Collection::sole()->cover_path);
    }

    public function test_a_renamed_image_is_re_recorded(): void
    {
        $this->media('rock/01.mp3', ['hash' => 'h1', 'title' => 'One', 'artist' => 'A', 'album' => 'Debut']);
        $this->rawFile('rock/folder.jpg', 'jpeg-bytes');
        $this->scan();

        unlink($this->root.'/rock/folder.jpg');
        $this->rawFile('rock/cover.jpg', 'jpeg-bytes');
        $summary = $this->scanner->scan([TrackType::Music]);

        $this->assertSame(1, $summary->covers());
        $this->assertSame('rock/cover.jpg', Collection::sole()->cover_path);
    }

    /**
     * Write `$count` files under `$folder`, one album's worth of tags each, so a mass-delete test
     * can make a whole folder vanish the way an unmounted share does.
     *
     * @return list<string> the files' absolute paths
     */
    private function folderOf(string $folder, int $count): array
    {
        return array_map(fn (int $n) => $this->media(sprintf('%s/%03d.mp3', $folder, $n), [
            'hash' => "{$folder}-{$n}", 'title' => "Song {$n}", 'artist' => ucfirst($folder), 'album' => ucfirst($folder), 'track' => $n,
        ]), range(1, $count));
    }

    public function test_a_folder_vanishing_past_the_mass_delete_guard_deletes_nothing(): void
    {
        /*
         * THE DATA LOSS THIS GUARD EXISTS FOR. A folder under the area that is its own mount (or a
         * symlink) is down at scan time: the area still yields files, so the empty-area guard never
         * trips, and every row beneath the folder reads as an orphan. The cascades would take their
         * plays, playlist entries, ratings, shares and bookmarks — and when the folder comes back,
         * its files return as new rows with new ids. 60 of 70 rows is past both limits.
         */
        $this->folderOf('mount', 60);
        $this->folderOf('local', 10);
        $this->scan();

        $doomed = Track::where('path', 'mount/001.mp3')->sole();
        $listener = User::factory()->create();
        Play::create(['user_id' => $listener->id, 'track_id' => $doomed->id, 'played_at' => now()]);

        $this->removeDir($this->root.'/mount');
        $this->media('local/new.mp3', ['hash' => 'brand-new', 'title' => 'New', 'artist' => 'Local', 'album' => 'Local']);

        $summary = $this->scanner->scan([TrackType::Music]);
        $result = $summary->results[TrackType::Music->value];

        $this->assertSame(0, $summary->deleted());
        $this->assertSame(60, $result->withheldDeletions);
        $this->assertSame(70, $result->areaRows);
        $this->assertSame(71, Track::count(), 'every row kept, and the rest of the diff still applied');
        $this->assertNotNull(Track::find($doomed->id));
        $this->assertSame(1, Play::count());
    }

    public function test_the_flag_lets_a_deliberate_mass_removal_through(): void
    {
        $this->folderOf('mount', 60);
        $this->folderOf('local', 10);
        $this->scan();

        $this->removeDir($this->root.'/mount');

        $summary = $this->scanner->scan([TrackType::Music], allowMassDelete: true);

        $this->assertSame(60, $summary->deleted());
        $this->assertSame(0, $summary->results[TrackType::Music->value]->withheldDeletions);
        $this->assertSame(10, Track::count());
    }

    public function test_a_removal_within_either_limit_still_deletes(): void
    {
        // BOTH limits must be passed. 40 of 45 is nearly the whole area but within the 50-row floor,
        // which is what keeps a small library curatable; a large share of rows alone is not enough.
        $this->folderOf('gone', 40);
        $this->folderOf('kept', 5);
        $this->scan();
        $this->removeDir($this->root.'/gone');

        $this->assertSame(40, $this->scanner->scan([TrackType::Music])->deleted());

        // And past the floor but within a tenth: 51 of 520 rows is a box set out of a library, the
        // ordinary curation the share exists to leave alone.
        $this->folderOf('box', 51);
        $this->folderOf('rest', 464);
        $this->scan();
        $this->removeDir($this->root.'/box');

        $this->assertSame(51, $this->scanner->scan([TrackType::Music])->deleted());
        $this->assertSame(469, Track::count());
    }

    public function test_the_flag_also_empties_an_area_on_purpose(): void
    {
        // The empty-area guard has the same release: a deliberate clear is the flag, never a scan
        // that merely found nothing.
        $this->folderOf('all', 3);
        $this->scan();
        $this->removeDir($this->root.'/all');

        $summary = $this->scanner->scan([TrackType::Music], allowMassDelete: true);

        $this->assertFalse($summary->results[TrackType::Music->value]->skippedEmpty);
        $this->assertSame(3, $summary->deleted());
        $this->assertSame(0, Track::count());
    }

    public function test_tags_longer_than_their_columns_are_cut_to_fit(): void
    {
        /*
         * Postgres refuses a value wider than its column, inside the area's transaction — so one
         * over-long tag failed the WHOLE area's scan every night, while sqlite (which ignores the
         * width) stored it and kept this suite green. The widths are the migrations'.
         */
        $long = str_repeat('Longer', 70); // 420 characters
        $this->media('a/01.mp3', [
            'hash' => 'w1', 'title' => $long, 'artist' => $long, 'album' => $long, 'genre' => $long,
            'composer' => $long, 'publisher' => $long,
        ]);

        $this->scan();

        $track = Track::query()->sole();
        $this->assertSame(255, mb_strlen($track->name));
        $this->assertSame(mb_substr($long, 0, 255), $track->name);
        $this->assertSame(255, mb_strlen($track->composer));
        $this->assertSame(128, mb_strlen($track->publisher));
        $this->assertLessThanOrEqual(255, mb_strlen(Artist::query()->sole()->name));
        $this->assertLessThanOrEqual(255, mb_strlen(Collection::query()->sole()->name));
        $this->assertLessThanOrEqual(255, mb_strlen(Genre::query()->sole()->name));

        // The cut name is the lookup as well as the INSERT, so reading the file again finds the
        // same rows instead of minting a second, differently truncated set.
        $this->scanner->scan([TrackType::Music], reread: true);
        $this->assertSame(1, Artist::count());
        $this->assertSame(1, Collection::count());
        $this->assertSame(1, Genre::count());
    }

    public function test_a_name_whose_fold_grows_is_cut_until_the_fold_fits_too(): void
    {
        // `name_fold` has the name's width, and folding can LENGTHEN a name: ß → "ss", … → "...".
        // 200 ß fit the name column and fold to 400 characters, so the name is shortened until its
        // fold fits — keeping the fold exactly the fold of the stored name.
        $this->media('a/01.mp3', ['hash' => 'f1', 'title' => str_repeat('ß', 200), 'artist' => str_repeat('…', 200), 'album' => 'Fold']);

        $this->scan();

        foreach ([Track::query()->sole(), Artist::query()->sole()] as $row) {
            $this->assertLessThanOrEqual(255, mb_strlen($row->name_fold));
            $this->assertSame(FoldedSearch::fold($row->name), $row->name_fold);
        }

        $this->assertSame(str_repeat('ß', 127), Track::query()->sole()->name);
    }

    public function test_a_path_longer_than_its_column_is_skipped_and_not_fatal(): void
    {
        // A path cannot be cut — it is the scan's anchor — so one that cannot be stored is a
        // per-file skip, listed for the alert mail like an unreadable file, and the area scans on.
        $folder = implode('/', array_fill(0, 3, str_repeat('d', 180)));
        $this->media($folder.'/01.mp3', ['hash' => 'p1', 'title' => 'Deep', 'artist' => 'A', 'album' => 'Alb']);
        $this->media('a/01.mp3', ['hash' => 'p2', 'title' => 'Shallow', 'artist' => 'A', 'album' => 'Alb']);

        $summary = $this->scanner->scan([TrackType::Music]);
        $skipped = $summary->results[TrackType::Music->value]->skipped;

        $this->assertSame(['Shallow'], Track::query()->pluck('name')->all());
        $this->assertSame(1, $summary->errors());
        $this->assertStringContainsString('longer than 512', $skipped[0]['reason']);
    }

    public function test_a_path_that_is_not_utf8_is_skipped_and_not_fatal(): void
    {
        // Postgres refuses bytes that are not UTF-8 outright, so such a name failed the whole
        // area. Skipped like an unreadable file instead, its path scrubbed for the log and the mail.
        if (@file_put_contents($this->root."/Caf\xE9.mp3", json_encode(['hash' => 'u1', 'title' => 'Latin-1'])) === false) {
            $this->markTestSkipped('this filesystem refuses a name that is not UTF-8');
        }
        $this->media('a/01.mp3', ['hash' => 'u2', 'title' => 'Fine', 'artist' => 'A', 'album' => 'Alb']);

        $summary = $this->scanner->scan([TrackType::Music]);
        $skipped = $summary->results[TrackType::Music->value]->skipped;

        $this->assertSame(['Fine'], Track::query()->pluck('name')->all());
        $this->assertSame(1, $summary->errors());
        $this->assertTrue(mb_check_encoding($skipped[0]['path'], 'UTF-8'));
        $this->assertStringContainsString('not valid UTF-8', $skipped[0]['reason']);
    }

    public function test_a_bookmark_follows_a_culled_chapter_to_its_clone_in_the_same_book(): void
    {
        /*
         * The relink path saves playlists, plays and ratings by repointing them to a surviving
         * copy of the same audio — and a reader's place too, but only to a copy in the SAME book.
         * A bookmark is a place in one book; a clone filed under another book is somewhere else,
         * so there the cascade is right.
         */
        $ab = $this->makeAudiobookRoot();
        @mkdir($ab.'/Stand', 0777, true);
        @mkdir($ab.'/Anthology', 0777, true);
        $chapter = fn (string $path, string $hash, string $book) => file_put_contents($ab.'/'.$path, json_encode([
            'hash' => $hash, 'title' => basename($path), 'composer' => 'King', 'artist' => 'Reader', 'album' => $book,
        ]));
        $chapter('Stand/07.mp3', 'dup-same', 'The Stand');
        $chapter('Stand/07 (copy).mp3', 'dup-same', 'The Stand');
        $chapter('Stand/08.mp3', 'dup-other', 'The Stand');
        $chapter('Anthology/08.mp3', 'dup-other', 'Anthology');
        $this->scanner->scan([TrackType::Audiobook]);

        $stand = Collection::query()->where('name', 'The Stand')->sole();
        $copy = Track::where('path', 'Stand/07 (copy).mp3')->sole();
        $sameBookReader = User::factory()->create();
        $otherBookReader = User::factory()->create();
        AudiobookBookmark::create(['user_id' => $sameBookReader->id, 'collection_id' => $stand->id, 'track_id' => Track::where('path', 'Stand/07.mp3')->sole()->id, 'position_ms' => 5_000]);
        AudiobookBookmark::create(['user_id' => $otherBookReader->id, 'collection_id' => $stand->id, 'track_id' => Track::where('path', 'Stand/08.mp3')->sole()->id, 'position_ms' => 9_000]);

        unlink($ab.'/Stand/07.mp3');
        unlink($ab.'/Stand/08.mp3');
        $this->scanner->scan([TrackType::Audiobook]);

        $kept = AudiobookBookmark::query()->where('user_id', $sameBookReader->id)->sole();
        $this->assertSame($copy->id, $kept->track_id);
        $this->assertSame(5_000, $kept->position_ms);
        $this->assertSame(0, AudiobookBookmark::query()->where('user_id', $otherBookReader->id)->count(), 'a clone in another book is another story');
    }
}
