<?php

namespace App\Services\Library;

use App\Enums\Channel;
use App\Services\Library\Contracts\TagReader;
use getID3;
use RuntimeException;

/**
 * getID3-backed TagReader.
 *
 * The reason for getID3, over a lighter tag reader, is the identity hash: it
 * reports the audio-data byte range
 * (`avdataoffset` … `avdataend`) — the frames between the leading ID3v2 tag and
 * any trailing ID3v1/APE tag — so we can hash *only the audio*. That is what
 * makes a re-tag keep a track's id: the tag bytes change, the hashed range does
 * not (data-model.md → "identity = a hash of the audio stream").
 */
final class Id3TagReader implements TagReader
{
    /** Read the audio-frame range in 1 MiB chunks so a large file is never fully buffered. */
    private const HASH_CHUNK = 1_048_576;

    /**
     * Analyse one file with getID3 and normalise it into a TrackMetadata. Throws a
     * RuntimeException — carrying getID3's own errors *and* warnings — when the file
     * can't be parsed or has no locatable audio stream; the scanner turns that into
     * a logged, non-fatal skip. The identity hash covers only the audio frames
     * ([avdataoffset, avdataend)), so re-tagging a file never changes it.
     */
    public function read(string $absolutePath): TrackMetadata
    {
        $getID3 = new getID3;
        // We only need to KNOW a cover exists (stored as a bool), never its
        // bytes — so don't let getID3 hold embedded art in memory across 12k files.
        $getID3->option_save_attachments = false;

        $info = $getID3->analyze($absolutePath);

        // Surface getID3's OWN diagnosis, errors AND warnings, so a skip is never
        // silent: the useful "why" for an unlocatable stream lives in the warnings
        // (e.g. "garbage data for 49902 bytes between 522 and 50424"), not the
        // errors. The scan service prepends the path; we add the detail. The
        // exception message is what lands in storage/logs/library.log.
        $errors = $this->messages($info['error'] ?? []);
        $warnings = $this->messages($info['warning'] ?? []);

        if ($errors !== []) {
            throw new RuntimeException($this->problem('getID3 could not parse the file', $errors, $warnings));
        }

        if (! isset($info['avdataoffset'], $info['avdataend'])) {
            throw new RuntimeException($this->problem('getID3 found no locatable audio stream', $errors, $warnings));
        }

        // getID3 exposes parsed frames under `tags` (per source), not the merged
        // `comments` array (which stays empty unless tag-copying is invoked). Read
        // id3v2 with id3v1 as the fallback, so re-tagged v2 frames always win.
        $tags = array_merge($info['tags']['id3v1'] ?? [], $info['tags']['id3v2'] ?? []);
        $audio = $info['audio'] ?? [];
        $userText = $this->userText($tags);

        return new TrackMetadata(
            contentHash: $this->hashAudio($absolutePath, (int) $info['avdataoffset'], (int) $info['avdataend']),
            title: $this->tag($tags, 'title'),
            artist: $this->tag($tags, 'artist'),
            albumArtist: $this->tag($tags, 'band') ?? $this->tag($tags, 'artist'), // TPE2 ?? TPE1
            album: $this->tag($tags, 'album'),
            genre: $this->tag($tags, 'genre'),
            composer: $this->tag($tags, 'composer'),
            publisher: $this->tag($tags, 'publisher'),
            year: $this->year($tags),
            track: $this->num($this->tag($tags, 'track_number') ?? $this->tag($tags, 'track')),
            disc: $this->num($this->tag($tags, 'part_of_a_set')),
            codec: $this->codec($info),
            channel: $this->channel($audio['channelmode'] ?? null),
            duration: isset($info['playtime_seconds']) ? (float) $info['playtime_seconds'] : null,
            sampleRate: isset($audio['sample_rate']) ? (int) $audio['sample_rate'] : null,
            bitRate: isset($audio['bitrate']) ? (int) round((float) $audio['bitrate']) : null,
            vbr: ($audio['bitrate_mode'] ?? null) === 'vbr',
            // APIC (ID3v2.3/2.4) or PIC (ID3v2.2) — the frames an embedded picture lives in.
            hasCover: ! empty($info['id3v2']['APIC']) || ! empty($info['id3v2']['PIC']),
            trackGain: $this->gain($userText['replaygain_track_gain'] ?? null),
            trackPeak: $this->peak($userText['replaygain_track_peak'] ?? null),
            albumGain: $this->gain($userText['replaygain_album_gain'] ?? null),
            albumPeak: $this->peak($userText['replaygain_album_peak'] ?? null),
        );
    }

    /**
     * The file's user-defined text frames (ID3v2 `TXXX`), keyed by their description in lower case.
     *
     * CASE-INSENSITIVE ON PURPOSE, and getID3 is not: it recognises `replaygain_track_gain` only in
     * lower case, while `rsgain` — the tool this app's library is measured with — writes
     * `REPLAYGAIN_TRACK_GAIN` by default, which getID3 then reports nowhere but here. Both spellings
     * are in the wild, so neither may be the one that silently reads as "not measured".
     *
     * ONLY THESE FRAMES, never getID3's own `replay_gain` summary: that also picks up the gain a LAME
     * encoder stamped into the file's header at encode time, measured with an older algorithm against
     * a different reference, and it would pass for a measurement of this library.
     *
     * @return array<string, string>
     */
    private function userText(array $tags): array
    {
        $frames = [];
        foreach ((array) ($tags['text'] ?? []) as $description => $value) {
            $value = is_array($value) ? reset($value) : $value;
            if (is_scalar($value)) {
                $frames[strtolower((string) $description)] = trim((string) $value);
            }
        }

        return $frames;
    }

    /**
     * A ReplayGain gain tag ("-7.52 dB") as a number of decibels, or null when it is missing or
     * nonsense. Bounded at ±60 dB, past which no measurement of music lands: a value out there is a
     * broken tag, and turning a track up by it would be the loudest bug this player could have.
     */
    private function gain(?string $value): ?float
    {
        if ($value === null || ! preg_match('/^([+-]?\d+(?:\.\d+)?)\s*(?:dB)?$/i', $value, $match)) {
            return null;
        }

        $gain = (float) $match[1];

        return abs($gain) <= 60 ? $gain : null;
    }

    /**
     * A ReplayGain peak tag ("0.988525") as linear amplitude, or null when it is missing or
     * nonsense. Must be above zero (the player divides by it to cap a boost) and is bounded at 10,
     * twenty decibels over full scale, which no decoded file reaches.
     */
    private function peak(?string $value): ?float
    {
        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        $peak = (float) $value;

        return $peak > 0 && $peak <= 10 ? $peak : null;
    }

    /**
     * sha256 over the audio frames only — the bytes in [$offset, $end). Streams
     * the range so memory stays flat regardless of file size.
     */
    private function hashAudio(string $path, int $offset, int $end): string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Could not open for hashing: '.$path);
        }

        $context = hash_init('sha256');

        try {
            if (fseek($handle, $offset) !== 0) {
                throw new RuntimeException('Could not seek to audio data in '.$path);
            }

            $remaining = max(0, $end - $offset);
            while ($remaining > 0 && ! feof($handle)) {
                $chunk = fread($handle, (int) min(self::HASH_CHUNK, $remaining));
                if ($chunk === false) {
                    throw new RuntimeException('Read error while hashing '.$path);
                }
                if ($chunk === '') {
                    break;
                }
                hash_update($context, $chunk);
                $remaining -= strlen($chunk);
            }
        } finally {
            fclose($handle);
        }

        return hash_final($context);
    }

    /** First non-empty value of a getID3 tag key (values arrive as arrays), trimmed. */
    private function tag(array $tags, string $key): ?string
    {
        foreach ((array) ($tags[$key] ?? []) as $value) {
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Leading integer of a tag, so `"3/12"` → `3` and a bare `"5"` → `5` — or null above 32767.
     *
     * BOUNDED BECAUSE THE COLUMNS ARE `smallint` on Postgres, and a digit run can be anything: a
     * tag reading "20210512" is a date somebody typed into the wrong frame. Postgres refuses it,
     * inside the area's transaction, so one such file would fail the whole area's scan every
     * night while sqlite stored it happily. Zero stays a number: track 0 is how a hidden track
     * before the first one is tagged, and it belongs ahead of track 1.
     */
    private function num(?string $value): ?int
    {
        if ($value === null || ! preg_match('/\d+/', $value, $m)) {
            return null;
        }

        $number = ltrim($m[0], '0');

        if ($number === '') {
            return 0;
        }

        return strlen($number) <= 5 && (int) $number <= 32767 ? (int) $number : null;
    }

    /** First 4-digit year found in the year/date/recording-time frames. */
    private function year(array $tags): ?int
    {
        foreach (['year', 'date', 'recording_time', 'creation_date'] as $key) {
            $value = $this->tag($tags, $key);
            if ($value !== null && preg_match('/\d{4}/', $value, $m)) {
                return (int) $m[0];
            }
        }

        return null;
    }

    /** A compact codec label, capped at the `codec` column's 14 chars. */
    private function codec(array $info): ?string
    {
        $mpeg = $info['mpeg']['audio'] ?? null;
        if (isset($mpeg['version'], $mpeg['layer'])) {
            return mb_substr(sprintf('MPEG%s L%s', $mpeg['version'], $mpeg['layer']), 0, 14);
        }

        $format = $info['audio']['dataformat'] ?? null;

        return $format !== null ? mb_substr(strtoupper((string) $format), 0, 14) : null;
    }

    /** Map getID3's `channelmode` string to the Channel enum. */
    private function channel(?string $mode): ?Channel
    {
        return match ($mode) {
            'stereo' => Channel::Stereo,
            'joint stereo' => Channel::JointStereo,
            'dual channel' => Channel::DualMono,
            'mono' => Channel::Mono,
            default => null,
        };
    }

    /**
     * Normalise a getID3 error/warning bag (array of strings, sometimes nested)
     * to a flat list of trimmed, non-empty messages.
     *
     * @return string[]
     */
    private function messages(mixed $bag): array
    {
        $flat = [];
        $bag = (array) $bag; // array_walk_recursive needs a by-ref variable, not a cast expression
        array_walk_recursive($bag, function ($m) use (&$flat) {
            $m = trim((string) $m);
            if ($m !== '') {
                $flat[] = $m;
            }
        });

        return $flat;
    }

    /**
     * Compose a detailed problem string from a headline plus getID3's own errors
     * and warnings — everything we know about why the file couldn't be read.
     *
     * @param  string[]  $errors
     * @param  string[]  $warnings
     */
    private function problem(string $headline, array $errors, array $warnings): string
    {
        $parts = [$headline];
        if ($errors !== []) {
            $parts[] = 'getID3 errors: '.implode(' | ', $errors);
        }
        if ($warnings !== []) {
            $parts[] = 'getID3 warnings: '.implode(' | ', $warnings);
        }

        return implode('; ', $parts);
    }
}
