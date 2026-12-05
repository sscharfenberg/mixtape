<?php

namespace App\Models;

use App\Enums\Channel;
use App\Enums\TrackType;
use App\Models\Concerns\HasFoldedName;
use Database\Factories\TrackFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A playable row — one unified table for music and audiobook chapters. Identity is the
 * audio-stream `content_hash`, not the `path`, so a rename or re-tag keeps the id
 * (data-model.md → "The one fact that colours everything"); two files with identical
 * audio are two rows (clones) sharing a hash.
 *
 * `path` is stored RELATIVE to the area root (e.g. `Artist/Album/01.mp3`), never
 * the absolute server path, so relocating the collection doesn't touch the DB.
 * Use `absolutePath()` to get the real file location. Uniqueness is `(type,
 * path)` — one file per area.
 */
#[Fillable([
    'type', 'collection_id', 'artist_id', 'genre_id', 'narrator_id', 'author_id',
    'composer', 'publisher', 'name', 'path', 'content_hash', 'size',
    'modified_at', 'codec', 'channel', 'duration', 'sample_rate', 'bit_rate',
    'vbr', 'cover', 'track', 'disc', 'year',
    'replaygain_track_gain', 'replaygain_track_peak', 'replaygain_album_gain', 'replaygain_album_peak',
])]
class Track extends Model
{
    /** @use HasFactory<TrackFactory> */
    use HasFactory, HasFoldedName, HasUuids;

    /**
     * Only `created_at` is tracked (a stable insert-time "date added"); there is
     * no `updated_at` column — re-tags/renames are UPDATEs we don't want to bump
     * a modified timestamp on (data-model.md → "Indexes").
     */
    const UPDATED_AT = null;

    /**
     * Enums for the two coded columns, numbers as numbers and the flags as booleans — so a page
     * reading a track never compares a numeric string, and the four ReplayGain values arrive as
     * the floats the player multiplies with.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => TrackType::class,
            'channel' => Channel::class,
            'duration' => 'float',
            'size' => 'integer',
            'sample_rate' => 'integer',
            'bit_rate' => 'integer',
            'track' => 'integer',
            'disc' => 'integer',
            'year' => 'integer',
            'vbr' => 'boolean',
            'cover' => 'boolean',
            'replaygain_track_gain' => 'float',
            'replaygain_track_peak' => 'float',
            'replaygain_album_gain' => 'float',
            'replaygain_album_peak' => 'float',
            'modified_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * The absolute path to the file on disk, rebuilt from the configured area
     * root and the stored area-relative `path`. Everything that touches the real
     * file — the scanner, and (later) the player and cover-art extraction —
     * resolves it through here rather than assuming `path` is absolute.
     */
    public function absolutePath(): string
    {
        return self::absolutePathFor($this->path, $this->type);
    }

    /**
     * The same resolution for a path a caller is holding WITHOUT its Track row.
     *
     * Exists for the listings: the Albums table needs one file's directory per album
     * (to look for the sibling folder image) and gets that path out of the same query
     * as the rest of the row, so hydrating a representative Track per row would cost a
     * query per row for a string it already has. Instance method delegates here, so
     * there is still one place that knows how a stored path becomes a real one.
     */
    public static function absolutePathFor(string $path, TrackType $type): string
    {
        $root = rtrim((string) config('mixtape.library.paths.'.$type->libraryPathKey()), '/');

        return $root.'/'.$path;
    }

    /** @return BelongsTo<Collection, $this> */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    /** @return BelongsTo<Artist, $this> */
    public function artist(): BelongsTo
    {
        return $this->belongsTo(Artist::class);
    }

    /** @return BelongsTo<Genre, $this> */
    public function genre(): BelongsTo
    {
        return $this->belongsTo(Genre::class);
    }

    /** @return BelongsTo<Narrator, $this> */
    public function narrator(): BelongsTo
    {
        return $this->belongsTo(Narrator::class);
    }

    /**
     * Who WROTE this chapter — per-track like the narrator, since an anthology has both.
     *
     * @return BelongsTo<Author, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(Author::class);
    }

    /** @return HasMany<PlaylistTrack, $this> */
    public function playlistTracks(): HasMany
    {
        return $this->hasMany(PlaylistTrack::class);
    }

    /** @return HasMany<Play, $this> */
    public function plays(): HasMany
    {
        return $this->hasMany(Play::class);
    }

    /**
     * Other rows with byte-identical audio — the "x clones" feature (same
     * `content_hash`, different id). Powers "also appears in N other places", the
     * scanner's relink-to-clone on delete, and most-played-by-recording.
     *
     * Not an Eloquent relationship (there is no FK between clones), so it returns
     * a query builder rather than a Relation.
     *
     * @return Builder<Track>
     */
    public function clones(): Builder
    {
        return static::query()
            ->where('content_hash', $this->content_hash)
            ->whereKeyNot($this->getKey());
    }
}
