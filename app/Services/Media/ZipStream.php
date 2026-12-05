<?php

namespace App\Services\Media;

/**
 * A .zip archive written straight to the response, one file at a time.
 *
 * WHY NOT `ZipArchive`. PHP's own zip extension can only write to a FILE — it has no
 * streaming output at all — so using it means building the whole archive on disk and
 * then sending it. Measured against this collection that is a bad trade: the largest
 * album is 1.1 GB, so a temp file costs the media disk a full read, the system disk a
 * full write and a second full read, and it costs the reader 20–30 seconds of a browser
 * showing nothing before the first byte arrives. (It is also a trap on this box, where
 * `/tmp` is a 16 GB **tmpfs** — a gigabyte of RAM for a download.) And a temp file has to
 * be swept: `deleteFileAfterSend` does not reliably run when the client disconnects
 * mid-download, so the alternative ends up pruning a whole download directory before every
 * single export. Streaming has none of those problems, so the only thing bought by a
 * dependency (or by shelling out to `/usr/bin/zip`) is deflate — see next.
 *
 * STORED, NOT DEFLATED. Every byte in here is already compressed: mp3 audio, JPEG
 * artwork, PDF booklets. Deflate would spend a core per download to save approximately
 * nothing. Storing also makes the archive's size arithmetic EXACT before a byte is
 * written (see `contentLength`), which is what lets the response carry a real
 * `Content-Length` — so the browser shows a progress bar and a time estimate rather than
 * an endless spinner. That is a better download than the temp-file version, not a
 * compromise for it.
 *
 * NO DATA DESCRIPTORS. A streaming writer normally cannot fill in the CRC before the
 * data, and defers it to a trailing descriptor (general-purpose flag bit 3) — which some
 * readers handle poorly. This one computes each CRC with `hash_file` first, so every
 * local header is complete and ordinary. That reads each file twice, and the second read
 * comes off the page cache the first one just warmed.
 *
 * TWO KINDS OF ENTRY, and only one of them is a file. An album's archive is built from paths
 * on disk; a playlist export is built from text this app has just generated, which exists
 * nowhere else and has nothing to point at. Writing that text to a temp file first so it could
 * be added as a path would reintroduce, for kilobytes, the whole problem the streaming above
 * exists to avoid. So an entry carries either a path or a body, and the two differ in exactly
 * two places: where the CRC comes from (`hash_file` against `crc32`) and where the bytes come
 * from. Everything else — stored, exact `Content-Length`, no data descriptors — holds for both.
 *
 * STORED APPLIES TO THE TEXT TOO, where the "already compressed" argument does not: an .m3u
 * would deflate well. It stays stored because the exact length is worth more than the bytes are
 * — these archives are kilobytes, and deflating them would cost the progress bar to save
 * nothing anybody would notice.
 *
 * ZIP64 WHERE A FIELD WOULD OVERFLOW, AND ONLY THERE. The classic format stores sizes and
 * offsets in 32 bits and the entry count in 16, so past 4 GiB an offset written as-is WRAPS:
 * the `Content-Length` stays right, the download completes, and the archive is corrupt — a
 * reader seeks to the wrong place for every entry after the wrap. An audiobook is the case that
 * gets close (the largest in this collection is 3.0 GB). So each value is checked against its
 * field, and one that does not fit is written as the 0xFFFFFFFF sentinel with the real number in
 * a ZIP64 extended-information extra field (APPNOTE 4.5.3); an archive whose central directory
 * lies past the ceiling, or that holds 65,535 entries or more, also gets the ZIP64 end record
 * and its locator. Everything below the ceiling is written exactly as a classic archive — same
 * bytes, version 2.0 — because ZIP64 is still what an old reader is likeliest to refuse, and an
 * album has no reason to pay for a book's problem.
 *
 * WHICH ENTRIES NEED IT IS KNOWN BEFORE A BYTE IS WRITTEN, for the same reason the length is:
 * nothing is compressed, so every entry's size and therefore every offset follows from the
 * stat. {@see layout} works that out once, and both `contentLength()` and `stream()` read it —
 * which is what keeps the promised length and the written one from parting company where an
 * extra field changes a record's size.
 *
 * Every offset and field width below is from APPNOTE.TXT (the PKWARE .ZIP specification),
 * sections 4.3.7 (local header), 4.3.12 (central directory), 4.3.14 and 4.3.15 (ZIP64 end of
 * central directory record and locator), 4.3.16 (end of central directory) and 4.5.3 (ZIP64
 * extended information).
 */
final class ZipStream
{
    /** Local file header: signature + 26 fixed bytes, before the name. APPNOTE 4.3.7. */
    private const LOCAL_HEADER_SIZE = 30;

    /** Central directory entry: signature + 42 fixed bytes, before the name. APPNOTE 4.3.12. */
    private const CENTRAL_HEADER_SIZE = 46;

    /** End of central directory record, with no archive comment. APPNOTE 4.3.16. */
    private const END_RECORD_SIZE = 22;

    /** ZIP64 end of central directory record, with no extensible data. APPNOTE 4.3.14. */
    private const ZIP64_END_RECORD_SIZE = 56;

    /** ZIP64 end of central directory locator. APPNOTE 4.3.15. */
    private const ZIP64_LOCATOR_SIZE = 20;

    /**
     * ZIP64 extra field in a LOCAL header: tag, length, then both sizes — APPNOTE 4.5.3 requires
     * both there whenever the field is present.
     */
    private const ZIP64_LOCAL_EXTRA_SIZE = 4 + 16;

    /** ZIP64 extra field in a CENTRAL record: tag, length, both sizes and the header offset. */
    private const ZIP64_CENTRAL_EXTRA_SIZE = 4 + 24;

    /** The ZIP64 extended-information extra field's header id. APPNOTE 4.5.2. */
    private const ZIP64_EXTRA_ID = 0x0001;

    /**
     * The largest value a 32-bit field holds — and the sentinel that says "see the ZIP64
     * field", which is why a value EQUAL to it already needs ZIP64.
     */
    private const MAX_32 = 0xFFFFFFFF;

    /** The 16-bit entry count's sentinel, for the same reason. */
    private const MAX_16 = 0xFFFF;

    /**
     * Bit 11 — the name is UTF-8. This collection's directories are full of umlauts, and
     * without this flag a reader is entitled to decode them as CP437.
     */
    private const FLAG_UTF8 = 0x0800;

    /** 2.0: the oldest version that reads a classic entry. */
    private const VERSION = 20;

    /** 4.5: the version that introduced ZIP64, needed by any entry or record using it. */
    private const VERSION_ZIP64 = 45;

    /**
     * "Made by" on a UNIX filesystem — what makes the mode bits below meaningful. The low byte
     * is the version the entry needs, added per record.
     */
    private const MADE_BY_UNIX = 0x0300;

    /**
     * The most of a file one write hands the output, in bytes — small enough that an output
     * buffer copying it whole costs nothing a worker notices (see writeEntry).
     */
    private const COPY_CHUNK = 8 * 1024 * 1024;

    /** `0100644` (regular file, rw-r--r--) in the high half, where a UNIX zip puts st_mode. */
    private const EXTERNAL_ATTRIBUTES = 0o100644 << 16;

    /**
     * What actually goes in — the sizes SNAPSHOT at construction so `contentLength()` and
     * `stream()` cannot disagree.
     *
     * `path` names a file on disk and `body` holds bytes already in memory; exactly one of the
     * two is set per entry.
     *
     * @var list<array{name: string, path: ?string, body: ?string, size: int, time: int}>
     */
    private array $files = [];

    /**
     * From what value a size or offset counts as too big for its 32-bit field.
     *
     * The field's own ceiling in every real use; a test passes something small, so the ZIP64
     * records can be written, read back and opened by a real reader without writing 4 GiB.
     */
    private readonly int $zip64From;

    /**
     * Take the file list and stat it once.
     *
     * Anything unreadable or gone is dropped here rather than at write time, because by
     * then the `Content-Length` has been promised: a file that vanishes between the scan
     * and the click must not truncate the archive. Entry names are the array KEYS, so a
     * collision (the same name from two directories) resolves to one entry instead of
     * producing a zip with two files of the same name.
     *
     * `$zip64From` is never raised above the 32-bit ceiling — past it a value would be packed
     * into a field it does not fit, the very wrap this class exists to prevent.
     *
     * @param  array<string, string>  $entries  entry name inside the archive => absolute path on disk
     * @param  int  $zip64From  bytes; leave it alone outside a test (see the property)
     */
    public function __construct(array $entries, int $zip64From = self::MAX_32)
    {
        $this->zip64From = max(1, min($zip64From, self::MAX_32));

        foreach ($entries as $name => $path) {
            $size = @filesize($path);

            if ($size === false || ! is_file($path) || ! is_readable($path)) {
                continue;
            }

            $this->files[] = [
                'name' => $name,
                'path' => $path,
                'body' => null,
                'size' => $size,
                'time' => @filemtime($path) ?: time(),
            ];
        }
    }

    /**
     * An archive of GENERATED text — one entry per string, nothing read from disk.
     *
     * The playlist export's shape: every .m3u is rendered on the way past and exists only in
     * memory, so there is no file to stat and nothing to drop. An EMPTY string is kept rather
     * than skipped, unlike a missing file above: a playlist with no tracks renders to no lines,
     * and a reader who exports twelve playlists should receive twelve files — one of them empty
     * — rather than eleven and no explanation.
     *
     * `$time` is one instant for the whole archive, passed in rather than read from a clock
     * here, so a caller's tests can pin it and every entry carries the same stamp.
     *
     * @param  array<string, string>  $entries  entry name inside the archive => its bytes
     * @param  int  $zip64From  bytes; as the constructor's
     */
    public static function ofContents(array $entries, int $time, int $zip64From = self::MAX_32): self
    {
        $archive = new self([], $zip64From);

        foreach ($entries as $name => $body) {
            $archive->files[] = [
                'name' => $name,
                'path' => null,
                'body' => $body,
                'size' => strlen($body),
                'time' => $time,
            ];
        }

        return $archive;
    }

    /** Whether anything survived the stat — an archive of nothing is a 404, not an empty zip. */
    public function isEmpty(): bool
    {
        return $this->files === [];
    }

    /**
     * The exact byte length of the archive this will write.
     *
     * Possible only because nothing is compressed: each entry costs its local header, its
     * name, any ZIP64 field and its bytes, plus a central-directory record, its name and any
     * ZIP64 field again, and the whole thing ends with the end records. Read off
     * {@see layout}, the same sums `stream()` writes by. Worth the arithmetic — it is the
     * difference between a download the browser can put a progress bar on and one it cannot.
     */
    public function contentLength(): int
    {
        $layout = $this->layout();

        return $layout['centralOffset'] + $layout['centralSize']
            + ($layout['zip64End'] ? self::ZIP64_END_RECORD_SIZE + self::ZIP64_LOCATOR_SIZE : 0)
            + self::END_RECORD_SIZE;
    }

    /**
     * Where every entry sits and which records need ZIP64 — worked out from the sizes alone.
     *
     * An entry's LOCAL header needs the ZIP64 field when its size does not fit 32 bits; its
     * CENTRAL record needs it when the size or the offset of its local header does not, and
     * then carries all three in the field (the sizes and offset in the record itself become
     * the sentinel). The END needs the ZIP64 record and locator when the central directory's
     * offset or size does not fit 32 bits, or the entry count does not fit 16. An entry that
     * uses ZIP64 anywhere says version 4.5 in both of its headers, so the two agree.
     *
     * One pass in archive order, because an entry's offset is the sum of everything before it
     * and a ZIP64 field in a local header moves every later offset by its own length.
     *
     * @return array{entries: list<array{offset: int, local: bool, central: bool}>, centralOffset: int, centralSize: int, zip64End: bool}
     */
    private function layout(): array
    {
        $entries = [];
        $offset = 0;
        $centralSize = 0;

        foreach ($this->files as $file) {
            $name = strlen($file['name']);
            $local = $file['size'] >= $this->zip64From;
            $central = $local || $offset >= $this->zip64From;

            $entries[] = ['offset' => $offset, 'local' => $local, 'central' => $central];

            $offset += self::LOCAL_HEADER_SIZE + $name + ($local ? self::ZIP64_LOCAL_EXTRA_SIZE : 0) + $file['size'];
            $centralSize += self::CENTRAL_HEADER_SIZE + $name + ($central ? self::ZIP64_CENTRAL_EXTRA_SIZE : 0);
        }

        return [
            'entries' => $entries,
            'centralOffset' => $offset,
            'centralSize' => $centralSize,
            'zip64End' => count($this->files) >= self::MAX_16
                || $offset >= $this->zip64From
                || $centralSize >= $this->zip64From,
        ];
    }

    /**
     * Write the archive to the output stream.
     *
     * `set_time_limit(0)` because the clock would otherwise run out on a gigabyte over a
     * home uplink — this is a copy waiting on a socket, not a computation. The connection
     * dropping still stops it: `ignore_user_abort` stays at its default, so a reader who
     * cancels stops the reads immediately rather than leaving php-fpm copying a
     * gigabyte to nobody.
     */
    public function stream(): void
    {
        set_time_limit(0);

        $output = fopen('php://output', 'wb');

        if ($output === false) {
            return;
        }

        $layout = $this->layout();
        $central = '';

        foreach ($this->files as $index => $file) {
            $central .= $this->writeEntry($output, $file, $layout['entries'][$index]);
        }

        fwrite($output, $central);

        if ($layout['zip64End']) {
            fwrite($output, $this->zip64EndRecord($layout['centralSize'], $layout['centralOffset']));
            fwrite($output, $this->zip64Locator($layout['centralOffset'] + $layout['centralSize']));
        }

        fwrite($output, $this->endRecord($layout['centralSize'], $layout['centralOffset'], $layout['zip64End']));
        fclose($output);
    }

    /**
     * Write one entry — its local header and its bytes — and return that entry's central
     * directory record, for `stream()` to write once every entry is out.
     *
     * The CRC is taken FIRST (see the class docblock: it is what removes the need for a
     * trailing data descriptor), and the copy is then capped at the size promised in
     * `contentLength()`. A file that has GROWN since is truncated to that promise and a
     * file that has SHRUNK is padded out to it, because the alternative is a response
     * whose length disagrees with its header — which a browser reports as a failed
     * download of everything, rather than as one bad file inside an otherwise good
     * archive. Holding every entry to its promised length is also what keeps each later
     * offset where {@see layout} put it.
     *
     * @param  resource  $output
     * @param  array{name: string, path: ?string, body: ?string, size: int, time: int}  $file
     * @param  array{offset: int, local: bool, central: bool}  $entry  this entry's place in {@see layout}
     */
    private function writeEntry($output, array $file, array $entry): string
    {
        // The two kinds of entry part company here and in nowhere else: bytes in hand are
        // summed directly, a file is hashed off the disk it is about to be read from.
        $crc = $file['body'] !== null
            ? crc32($file['body'])
            : (int) hexdec(hash_file('crc32b', (string) $file['path']) ?: '0');

        [$time, $date] = $this->dosTimestamp($file['time']);

        $header = $this->localHeader($file, $entry, $crc, $time, $date);
        $written = fwrite($output, $header) ?: 0;

        if ($file['body'] !== null) {
            $written += fwrite($output, $file['body']) ?: 0;
        } elseif (($source = fopen((string) $file['path'], 'rb')) !== false) {
            // In bounded pieces rather than one call for the whole file: PHP maps up to 512 MB
            // of the source per write, and an output buffer (php-fpm's `output_buffering`, on
            // by default) copies each write whole before flushing it — so one call on a large
            // file asks for a buffer that size, against a 256 MB `memory_limit`, and the
            // download dies mid-file. A bounded write keeps that buffer at COPY_CHUNK.
            for ($left = $file['size']; $left > 0; $left -= $copied) {
                $copied = stream_copy_to_stream($source, $output, min(self::COPY_CHUNK, $left)) ?: 0;

                if ($copied === 0) {
                    break;
                }

                $written += $copied;
            }

            fclose($source);
        }

        // Padded in the same bounded pieces as the copy: a gigabyte file truncated mid-download
        // is a gigabyte short, and one `str_repeat` of that is the allocation the chunking
        // above exists to avoid.
        for ($short = strlen($header) + $file['size'] - $written; $short > 0; $short -= $padded) {
            $padded = fwrite($output, str_repeat("\0", min(self::COPY_CHUNK, $short))) ?: 0;

            if ($padded === 0) {
                break;
            }

            $written += $padded;
        }

        // Push the entry out now rather than at the end of the archive: on a slow link the
        // buffer is what stands between a reader and a progress bar that moves.
        flush();

        return $this->centralHeader($file, $entry, $crc, $time, $date);
    }

    /**
     * The local file header — APPNOTE 4.3.7.
     *
     * Compressed and uncompressed size are the same number because nothing is deflated. The
     * extra field is empty unless the size does not fit 32 bits; then both size fields hold the
     * sentinel and the ZIP64 field carries the real size, twice, as APPNOTE 4.5.3 requires of
     * a local header.
     *
     * @param  array{name: string, path: ?string, body: ?string, size: int, time: int}  $file
     * @param  array{offset: int, local: bool, central: bool}  $entry
     */
    private function localHeader(array $file, array $entry, int $crc, int $time, int $date): string
    {
        $extra = $entry['local']
            ? pack('vvPP', self::ZIP64_EXTRA_ID, 16, $file['size'], $file['size'])
            : '';
        $size = $entry['local'] ? self::MAX_32 : $file['size'];

        return pack(
            'VvvvvvVVVvv',
            0x04034B50,          // signature
            $this->versionNeeded($entry),
            self::FLAG_UTF8,     // general purpose bit flag
            0,                   // compression method: stored
            $time,
            $date,
            $crc,
            $size,               // compressed size
            $size,               // uncompressed size
            strlen($file['name']),
            strlen($extra),      // extra field length
        ).$file['name'].$extra;
    }

    /**
     * One central directory record — APPNOTE 4.3.12.
     *
     * Repeats the local header's fields and adds where that header sits in the archive,
     * which is what a reader uses to jump straight to a single file inside a gigabyte. When
     * the size or that offset does not fit 32 bits, all three are written as the sentinel and
     * the ZIP64 field carries them in APPNOTE 4.5.3's fixed order — uncompressed size,
     * compressed size, offset — each present because its field says 0xFFFFFFFF.
     *
     * @param  array{name: string, path: ?string, body: ?string, size: int, time: int}  $file
     * @param  array{offset: int, local: bool, central: bool}  $entry
     */
    private function centralHeader(array $file, array $entry, int $crc, int $time, int $date): string
    {
        $extra = $entry['central']
            ? pack('vvPPP', self::ZIP64_EXTRA_ID, 24, $file['size'], $file['size'], $entry['offset'])
            : '';
        $size = $entry['central'] ? self::MAX_32 : $file['size'];
        $version = $this->versionNeeded($entry);

        return pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014B50,               // signature
            self::MADE_BY_UNIX | $version,
            $version,                 // version needed to extract
            self::FLAG_UTF8,
            0,                        // compression method: stored
            $time,
            $date,
            $crc,
            $size,                    // compressed size
            $size,                    // uncompressed size
            strlen($file['name']),
            strlen($extra),           // extra field length
            0,                        // file comment length
            0,                        // disk number where the file starts
            0,                        // internal file attributes
            self::EXTERNAL_ATTRIBUTES,
            $entry['central'] ? self::MAX_32 : $entry['offset'], // where the local header is
        ).$file['name'].$extra;
    }

    /**
     * The version an entry needs to be extracted — 4.5 if either of its headers uses ZIP64,
     * 2.0 otherwise. One answer for both headers, so a reader comparing them finds them equal.
     *
     * @param  array{offset: int, local: bool, central: bool}  $entry
     */
    private function versionNeeded(array $entry): int
    {
        return $entry['central'] ? self::VERSION_ZIP64 : self::VERSION;
    }

    /**
     * The ZIP64 end of central directory record — APPNOTE 4.3.14, written straight after the
     * central directory when its offset, its size or the entry count overflows the classic
     * end record. Carries all three at full width.
     */
    private function zip64EndRecord(int $centralSize, int $centralOffset): string
    {
        $count = count($this->files);

        return pack(
            'VPvvVVPPPP',
            0x06064B50,                                 // signature
            self::ZIP64_END_RECORD_SIZE - 12,           // size of the rest of this record
            self::MADE_BY_UNIX | self::VERSION_ZIP64,   // version made by
            self::VERSION_ZIP64,                        // version needed to extract
            0,                                          // number of this disk
            0,                                          // disk where the central directory starts
            $count,                                     // entries on this disk
            $count,                                     // entries in total
            $centralSize,
            $centralOffset,
        );
    }

    /**
     * The ZIP64 end of central directory locator — APPNOTE 4.3.15. A reader finds the classic
     * end record first and looks for THIS immediately before it, which is how it learns there
     * is a ZIP64 record and where.
     */
    private function zip64Locator(int $zip64EndOffset): string
    {
        return pack(
            'VVPV',
            0x07064B50,       // signature
            0,                // disk where the ZIP64 end record is
            $zip64EndOffset,  // where the ZIP64 end record is
            1,                // total number of disks
        );
    }

    /**
     * The end of central directory record — APPNOTE 4.3.16, and the last 22 bytes of the
     * archive. A reader looks for THIS first and works backwards, which is why an
     * archive is unopenable until it has arrived.
     *
     * Behind a ZIP64 end record, the count, size and offset are all written as their sentinels,
     * as Go's archive/zip writes them: every reader then takes all three from the
     * ZIP64 record, rather than mixing a field that happened to fit with one that did not.
     */
    private function endRecord(int $centralSize, int $centralOffset, bool $zip64): string
    {
        $count = $zip64 ? self::MAX_16 : count($this->files);

        return pack(
            'VvvvvVVv',
            0x06054B50,      // signature
            0,               // number of this disk
            0,               // disk where the central directory starts
            $count,          // entries on this disk
            $count,          // entries in total
            $zip64 ? self::MAX_32 : $centralSize,
            $zip64 ? self::MAX_32 : $centralOffset,
            0,               // archive comment length
        );
    }

    /**
     * A UNIX timestamp as the MS-DOS date and time pair the format still stores.
     *
     * Two-second resolution and an epoch of 1980 — both are the format's, not a
     * simplification: a file older than 1980 (which a wrongly-stamped rip can be) would
     * encode as a negative year, so it is clamped to the epoch rather than written as
     * garbage a reader may refuse.
     *
     * @return array{0: int, 1: int} [time, date]
     */
    private function dosTimestamp(int $timestamp): array
    {
        $parts = getdate(max($timestamp, 315532800)); // 1980-01-01 UTC

        if ($parts['year'] < 1980) {
            return [0, (1 << 5) | 1]; // 1980-01-01 00:00:00
        }

        return [
            ($parts['hours'] << 11) | ($parts['minutes'] << 5) | intdiv($parts['seconds'], 2),
            (($parts['year'] - 1980) << 9) | ($parts['mon'] << 5) | $parts['mday'],
        ];
    }
}
