<?php

namespace Tests\Feature\Library;

use App\Enums\Channel;
use App\Services\Library\Id3TagReader;
use getID3;
use getid3_writetags;
use RuntimeException;
use Tests\TestCase;

/**
 * Exercises the REAL getID3-backed reader against committed synthetic fixtures
 * (1s of silence — no copyrighted audio). Unlike the scan tests (which fake the
 * reader), this guards the getID3 tag mapping and the audio-frame hashing itself
 * — the layer a fake can't cover, and where a real bug once hid.
 *
 * The fixtures share byte-identical audio frames; `retagged.mp3` differs only in
 * its ID3 tags (and their size), so it is the frozen proof that a re-tag keeps
 * the content hash — the anchor for stable track identity. `replaygain.mp3` and
 * `replaygain-lowercase.mp3` are `tagged.mp3` plus the four REPLAYGAIN_* frames, in
 * the two spellings found in the wild.
 */
class Id3TagReaderTest extends TestCase
{
    private function fixture(string $name): string
    {
        return base_path('tests/Fixtures/audio/'.$name);
    }

    public function test_it_extracts_id3_tags_and_stream_fields(): void
    {
        $meta = (new Id3TagReader)->read($this->fixture('tagged.mp3'));

        $this->assertSame('Fixture Song', $meta->title);
        $this->assertSame('Fixture Artist', $meta->artist);
        $this->assertSame('Fixture Album Artist', $meta->albumArtist); // TPE2
        $this->assertSame('Fixture Album', $meta->album);
        $this->assertSame('Testcore', $meta->genre);
        $this->assertSame('Fixture Composer', $meta->composer);
        $this->assertSame('Fixture Publisher', $meta->publisher);
        $this->assertSame(2021, $meta->year);
        $this->assertSame(3, $meta->track);   // parsed from "3/12"
        $this->assertSame(1, $meta->disc);     // parsed from "1/2" (TPOS)
        $this->assertSame(Channel::Stereo, $meta->channel);
        $this->assertSame(44100, $meta->sampleRate);
        $this->assertNotNull($meta->duration);
        $this->assertSame(64, strlen($meta->contentHash)); // sha256 hex
    }

    public function test_retagging_preserves_the_audio_content_hash(): void
    {
        $reader = new Id3TagReader;
        $original = $reader->read($this->fixture('tagged.mp3'));
        $retagged = $reader->read($this->fixture('retagged.mp3'));

        // The files really do differ on disk, and their tags differ…
        $this->assertNotSame(md5_file($this->fixture('tagged.mp3')), md5_file($this->fixture('retagged.mp3')));
        $this->assertNotSame($original->title, $retagged->title);

        // …yet the audio-frame hash is identical, so the row id would be kept.
        $this->assertSame($original->contentHash, $retagged->contentHash);
    }

    public function test_it_reads_replaygain_in_the_upper_case_rsgain_writes(): void
    {
        /*
         * `replaygain.mp3` carries the four TXXX frames the way rsgain writes them by default —
         * REPLAYGAIN_TRACK_GAIN and friends, in upper case. getID3 recognises only the lower-case
         * spelling, so this is the fixture that fails if the reader ever leans on getID3's own
         * summary again: the whole library would read as unmeasured, with nothing wrong anywhere.
         */
        $meta = (new Id3TagReader)->read($this->fixture('replaygain.mp3'));

        $this->assertSame(-7.52, $meta->trackGain);
        $this->assertSame(0.988525, $meta->trackPeak);
        $this->assertSame(-6.8, $meta->albumGain);
        $this->assertSame(1.023438, $meta->albumPeak);
    }

    public function test_it_reads_replaygain_in_lower_case_too(): void
    {
        $meta = (new Id3TagReader)->read($this->fixture('replaygain-lowercase.mp3'));

        $this->assertSame(-7.52, $meta->trackGain);
        $this->assertSame(1.023438, $meta->albumPeak);
    }

    public function test_an_unmeasured_file_has_no_replaygain_and_tagging_keeps_its_identity(): void
    {
        // The untagged original reads as unmeasured — null, never 0 dB, which would be a claim.
        $reader = new Id3TagReader;
        $plain = $reader->read($this->fixture('tagged.mp3'));

        $this->assertNull($plain->trackGain);
        $this->assertNull($plain->trackPeak);
        $this->assertNull($plain->albumGain);
        $this->assertNull($plain->albumPeak);

        // Measuring a file rewrites its tags and nothing else: same audio hash, same track row.
        $this->assertSame($plain->contentHash, $reader->read($this->fixture('replaygain.mp3'))->contentHash);
        // And the tags fitted the existing ID3 padding, so the file did not even change size —
        // which is why the scan must notice a measured file by its mtime, not its size.
        $this->assertSame(filesize($this->fixture('tagged.mp3')), filesize($this->fixture('replaygain.mp3')));
    }

    public function test_an_unreadable_file_throws_with_getid3_detail(): void
    {
        // A skip must never be silent: the exception carries getID3's own reason,
        // which the scanner logs + e-mails verbatim.
        try {
            (new Id3TagReader)->read($this->fixture('garbage.mp3'));
            $this->fail('expected a RuntimeException for an unreadable file');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('getID3', $e->getMessage());
            $this->assertStringContainsString('MPEG synch', $e->getMessage());
        }
    }

    public function test_a_number_no_smallint_can_hold_reads_as_no_number_and_zero_stays_zero(): void
    {
        /*
         * The disc and track columns are `smallint` on Postgres, which refuses 40000 inside the
         * area's transaction — one mistyped tag failing the whole area's scan every night, while
         * sqlite stored it happily. A date typed into the track frame is the real case. Zero stays
         * a number (a hidden track before track 1 is tagged 0). Written with getID3's own writer
         * onto a copy of the tagged fixture, so the bytes are a real ID3v2 tag rather than a fake
         * reader's say-so.
         */
        $cases = [['40000', '0/2', null, 0], ['20210512', '2/2', null, 2], ['32767/32767', '007', 32767, 7], ['00', '1', 0, 1]];

        foreach ($cases as [$track, $disc, $expectedTrack, $expectedDisc]) {
            $meta = (new Id3TagReader)->read($this->retaggedCopy(['track_number' => [$track], 'part_of_a_set' => [$disc]]));

            $this->assertSame($expectedTrack, $meta->track, "track tag {$track}");
            $this->assertSame($expectedDisc, $meta->disc, "disc tag {$disc}");
        }
    }

    /**
     * A temp copy of `tagged.mp3` with the given ID3v2.3 frames written over its tags.
     *
     * Through getID3's writer, so each case is a real tag on real audio — and a temp copy, so no
     * committed fixture changes and every case starts from the same file.
     *
     * @param  array<string, list<string>>  $frames  getID3 tag names → values
     */
    private function retaggedCopy(array $frames): string
    {
        $base = tempnam(sys_get_temp_dir(), 'mixtape-id3-');
        $path = $base.'.mp3';
        copy($this->fixture('tagged.mp3'), $path);
        $this->beforeApplicationDestroyed(fn () => array_map(fn (string $file) => @unlink($file), [$path, $base]));

        new getID3; // defines GETID3_INCLUDEPATH, which the writer requires
        $writer = new getid3_writetags;
        $writer->filename = $path;
        $writer->tagformats = ['id3v2.3'];
        $writer->overwrite_tags = true;
        $writer->remove_other_tags = true;
        $writer->tag_encoding = 'UTF-8';
        $writer->tag_data = ['title' => ['Numbers'], ...$frames];

        $this->assertTrue($writer->WriteTags(), implode('; ', $writer->errors));

        return $path;
    }
}
