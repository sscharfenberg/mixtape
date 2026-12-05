<?php

namespace Tests\Unit\Media;

use App\Services\Media\ZipStream;
use Tests\TestCase;
use ZipArchive;

/**
 * The streamed .zip writer behind every download, at the level of its bytes.
 *
 * WHAT CAN GO WRONG HERE GOES WRONG SILENTLY. The response carries the length `contentLength()`
 * promised, so an archive whose records are wrong still downloads completely and only fails
 * when somebody opens it — which is exactly what an offset written as-is past 4 GiB does: it
 * wraps, the length stays right, and every entry after the wrap points at the wrong place.
 *
 * NOBODY WRITES 4 GiB IN A TEST, so the ZIP64 path is reached by lowering the point from which a
 * value counts as too big for its field (`$zip64From`). Everything else is the real code: the
 * records are the ones production writes, and each archive is handed to PHP's own reader
 * (`ZipArchive` with CHECKCONS, which compares every local header with its central record) as
 * well as read back field by field. The ENTRY COUNT is the one ceiling small enough to cross
 * for real — 65,535 entries is a few megabytes of empty files.
 */
class ZipStreamTest extends TestCase
{
    /** Temp files this test made, removed in tearDown. @var list<string> */
    private array $scratch = [];

    /** Remove every temp file the test wrote, so a failing run leaves nothing behind. */
    protected function tearDown(): void
    {
        foreach ($this->scratch as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function test_an_archive_under_the_ceiling_is_a_classic_one_and_opens(): void
    {
        $archive = ZipStream::ofContents(['one.m3u' => "#EXTM3U\nx.mp3\n", 'empty.m3u' => ''], 1700000000);
        $bytes = $this->capture($archive);

        $this->assertSame($archive->contentLength(), strlen($bytes));
        // No ZIP64 anywhere: an old reader is likeliest to refuse exactly that, and an album has
        // no reason to pay for a book's problem.
        $this->assertStringNotContainsString(pack('V', 0x06064B50), $bytes);
        $this->assertSame(20, $this->u16($bytes, 4), 'version needed to extract');

        $zip = $this->open($bytes);
        $this->assertSame(2, $zip->numFiles);
        $this->assertSame("#EXTM3U\nx.mp3\n", $zip->getFromName('one.m3u'));
        $this->assertSame('', $zip->getFromName('empty.m3u'));
    }

    public function test_a_size_past_the_ceiling_is_carried_by_zip64_fields_everywhere(): void
    {
        $body = str_repeat('A', 300);
        $archive = ZipStream::ofContents(['big.mp3' => $body], 1700000000, zip64From: 100);
        $bytes = $this->capture($archive);

        $this->assertSame($archive->contentLength(), strlen($bytes));

        // LOCAL HEADER: version 4.5, both sizes the sentinel, and a 20-byte ZIP64 field holding
        // the real size twice (APPNOTE 4.5.3 wants both in a local header).
        $this->assertSame(0x04034B50, $this->u32($bytes, 0));
        $this->assertSame(45, $this->u16($bytes, 4));
        $this->assertSame(0xFFFFFFFF, $this->u32($bytes, 18), 'compressed size');
        $this->assertSame(0xFFFFFFFF, $this->u32($bytes, 22), 'uncompressed size');
        $this->assertSame(20, $this->u16($bytes, 28), 'extra field length');
        $extra = 30 + strlen('big.mp3');
        $this->assertSame([0x0001, 16], [$this->u16($bytes, $extra), $this->u16($bytes, $extra + 2)]);
        $this->assertSame([300, 300], [$this->u64($bytes, $extra + 4), $this->u64($bytes, $extra + 12)]);

        // CENTRAL RECORD: sizes and offset the sentinel, the three real values in its ZIP64 field.
        $central = $extra + 20 + 300;
        $this->assertSame(0x02014B50, $this->u32($bytes, $central));
        $this->assertSame(0x032D, $this->u16($bytes, $central + 4), 'made by: UNIX, 4.5');
        $this->assertSame(45, $this->u16($bytes, $central + 6));
        $this->assertSame(0xFFFFFFFF, $this->u32($bytes, $central + 42), 'local header offset');
        $this->assertSame(28, $this->u16($bytes, $central + 30), 'extra field length');
        $field = $central + 46 + strlen('big.mp3');
        $this->assertSame([0x0001, 24], [$this->u16($bytes, $field), $this->u16($bytes, $field + 2)]);
        $this->assertSame([300, 300, 0], [
            $this->u64($bytes, $field + 4), $this->u64($bytes, $field + 12), $this->u64($bytes, $field + 20),
        ]);

        $this->assertZip64End($bytes, entries: 1, centralOffset: $central, centralSize: 46 + strlen('big.mp3') + 28);

        $this->assertSame($body, $this->open($bytes)->getFromName('big.mp3'));
    }

    public function test_an_offset_past_the_ceiling_moves_only_the_central_record_to_zip64(): void
    {
        // The realistic case: a book of many ordinary chapters whose SUM passes 4 GiB. No size
        // overflows, so every local header stays classic; what overflows is where the later
        // ones start, which only the central directory records.
        $archive = ZipStream::ofContents(['01.mp3' => str_repeat('a', 60), '02.mp3' => 'b'], 1700000000, zip64From: 80);
        $bytes = $this->capture($archive);

        $this->assertSame($archive->contentLength(), strlen($bytes));

        $second = 30 + 6 + 60;
        $this->assertSame(0x04034B50, $this->u32($bytes, $second));
        $this->assertSame(1, $this->u32($bytes, $second + 22), 'a size that fits is written as itself');
        $this->assertSame(0, $this->u16($bytes, $second + 28), 'no ZIP64 field in its local header');
        // …but it says 4.5, as its central record does, so a reader comparing the two finds
        // them equal.
        $this->assertSame(45, $this->u16($bytes, $second + 4));

        $firstCentral = $second + 30 + 6 + 1;
        $this->assertSame(0, $this->u16($bytes, $firstCentral + 30), 'the first entry starts at 0 and fits');
        $this->assertSame(0, $this->u32($bytes, $firstCentral + 42));

        $secondCentral = $firstCentral + 46 + 6;
        $this->assertSame(0xFFFFFFFF, $this->u32($bytes, $secondCentral + 42));
        $this->assertSame($second, $this->u64($bytes, $secondCentral + 46 + 6 + 20), 'the real offset');

        $zip = $this->open($bytes);
        $this->assertSame('b', $zip->getFromName('02.mp3'));
        $this->assertSame(str_repeat('a', 60), $zip->getFromName('01.mp3'));
    }

    public function test_files_on_disk_are_carried_the_same_way(): void
    {
        // The other kind of entry, from a path rather than a body — the album and book case.
        $one = $this->scratchFile(random_bytes(500));
        $two = $this->scratchFile('tail');
        $archive = new ZipStream(['Disc 1/01 - Ä.mp3' => $one, 'folder.jpg' => $two], zip64From: 100);
        $bytes = $this->capture($archive);

        $this->assertSame($archive->contentLength(), strlen($bytes));

        $zip = $this->open($bytes);
        $this->assertSame(file_get_contents($one), $zip->getFromName('Disc 1/01 - Ä.mp3'));
        $this->assertSame('tail', $zip->getFromName('folder.jpg'));
    }

    public function test_a_file_larger_than_one_write_arrives_whole(): void
    {
        // A file is copied in bounded pieces (so an output buffer never has to hold one whole),
        // and the piece boundary is where an off-by-one would cut a file short or pad it. Nine
        // megabytes crosses the eight-megabyte piece; the bytes at the far end are what a
        // truncation would lose and the CRC would then disagree with.
        $path = $this->scratchFile('');
        $handle = fopen($path, 'r+b');
        ftruncate($handle, 9 * 1024 * 1024);
        fseek($handle, 9 * 1024 * 1024 - 4);
        fwrite($handle, 'tail');
        fclose($handle);

        $archive = new ZipStream(['long.mp3' => $path]);
        $bytes = $this->capture($archive);

        $this->assertSame($archive->contentLength(), strlen($bytes));
        $this->assertSame(hash_file('crc32b', $path), hash('crc32b', (string) $this->open($bytes)->getFromName('long.mp3')));
    }

    public function test_a_file_that_shrinks_after_the_stat_is_padded_to_its_promise(): void
    {
        // The length was promised at the stat, so a file cut short before the download reaches
        // it is padded out — across more than one piece here, which is what keeps the padding
        // from being one allocation the size of the gap — and the entry after it still sits
        // where the central directory says.
        $shrinking = $this->scratchFile(str_repeat('x', 9 * 1024 * 1024));
        $after = $this->scratchFile('after');
        $archive = new ZipStream(['shrinks.mp3' => $shrinking, 'after.jpg' => $after]);

        file_put_contents($shrinking, 'abcd');
        $bytes = $this->capture($archive);

        $this->assertSame($archive->contentLength(), strlen($bytes));
        $zip = $this->open($bytes);
        $this->assertSame('after', $zip->getFromName('after.jpg'));
        $this->assertSame(9 * 1024 * 1024, $zip->statName('shrinks.mp3')['size']);
    }

    public function test_the_entry_count_takes_zip64_from_65535_entries(): void
    {
        // The one ceiling a test can cross for real. 65,534 entries still fit the classic
        // 16-bit count; 65,535 is the sentinel itself, so it is the first that cannot.
        $below = $this->capture(ZipStream::ofContents($this->emptyEntries(65534), 1700000000));
        $this->assertStringNotContainsString(pack('V', 0x06064B50), substr($below, -100));
        $this->assertSame(65534, $this->open($below)->numFiles);

        $archive = ZipStream::ofContents($this->emptyEntries(65535), 1700000000);
        $at = $this->capture($archive);
        $this->assertSame($archive->contentLength(), strlen($at));

        $centralOffset = 65535 * (30 + 9);
        $this->assertZip64End($at, entries: 65535, centralOffset: $centralOffset, centralSize: 65535 * (46 + 9));
        $this->assertSame(65535, $this->open($at)->numFiles);
    }

    /**
     * The archive's last 98 bytes: the ZIP64 end record, its locator, and a classic end record
     * whose count, size and offset are all the sentinel.
     */
    private function assertZip64End(string $bytes, int $entries, int $centralOffset, int $centralSize): void
    {
        $record = $centralOffset + $centralSize;

        $this->assertSame(0x06064B50, $this->u32($bytes, $record), 'ZIP64 end record signature');
        $this->assertSame(44, $this->u64($bytes, $record + 4), 'size of the rest of the record');
        $this->assertSame(45, $this->u16($bytes, $record + 14), 'version needed');
        $this->assertSame([$entries, $entries], [$this->u64($bytes, $record + 24), $this->u64($bytes, $record + 32)]);
        $this->assertSame($centralSize, $this->u64($bytes, $record + 40));
        $this->assertSame($centralOffset, $this->u64($bytes, $record + 48));

        $locator = $record + 56;
        $this->assertSame(0x07064B50, $this->u32($bytes, $locator), 'locator signature');
        $this->assertSame($record, $this->u64($bytes, $locator + 8), 'where the ZIP64 end record is');
        $this->assertSame(1, $this->u32($bytes, $locator + 16), 'total number of disks');

        $end = $locator + 20;
        $this->assertSame(strlen($bytes) - 22, $end, 'the classic end record closes the archive');
        $this->assertSame(0x06054B50, $this->u32($bytes, $end));
        $this->assertSame([0xFFFF, 0xFFFF], [$this->u16($bytes, $end + 8), $this->u16($bytes, $end + 10)]);
        $this->assertSame([0xFFFFFFFF, 0xFFFFFFFF], [$this->u32($bytes, $end + 12), $this->u32($bytes, $end + 16)]);
    }

    /**
     * `$count` empty entries with names of one fixed length (`00001.m3u`, nine bytes), so the
     * records' offsets are plain arithmetic.
     *
     * @return array<string, string>
     */
    private function emptyEntries(int $count): array
    {
        $entries = [];

        for ($i = 1; $i <= $count; $i++) {
            $entries[sprintf('%05d.m3u', $i)] = '';
        }

        return $entries;
    }

    /** Everything `stream()` writes, caught from the output buffer it writes into. */
    private function capture(ZipStream $archive): string
    {
        ob_start();
        $archive->stream();

        return (string) ob_get_clean();
    }

    /**
     * The bytes handed to PHP's own reader — on disk, because a file is all ZipArchive opens —
     * with CHECKCONS, so a local header that disagrees with its central record fails here.
     */
    private function open(string $bytes): ZipArchive
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($this->scratchFile($bytes), ZipArchive::CHECKCONS), 'The archive did not open.');

        return $zip;
    }

    /** A temp file holding `$contents`, removed again in tearDown. */
    private function scratchFile(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'zipstream');
        file_put_contents($path, $contents);
        $this->scratch[] = $path;

        return $path;
    }

    /** A little-endian 16-bit field at `$offset`. */
    private function u16(string $bytes, int $offset): int
    {
        return unpack('v', $bytes, $offset)[1];
    }

    /** A little-endian 32-bit field at `$offset`. */
    private function u32(string $bytes, int $offset): int
    {
        return unpack('V', $bytes, $offset)[1];
    }

    /** A little-endian 64-bit field at `$offset`. */
    private function u64(string $bytes, int $offset): int
    {
        return unpack('P', $bytes, $offset)[1];
    }
}
