<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a listener can give stars to: a song, an album, an audiobook.
 *
 * Three kinds over TWO columns, because `collections` holds albums and audiobooks alike — the
 * same shape ShareSubject has, and for the same reason the type narrowing below is the half that
 * matters: an audiobook's id named as an `album` would otherwise rate something no album page
 * could have shown.
 *
 * NOT A CHAPTER, deliberately: a chapter of a 673-part book is a slice of one work, and the book
 * is what a listener has an opinion about. Not an artist, a genre or a playlist either — an
 * artist's standing is what their songs and albums earn, and a playlist is somebody's own list.
 */
enum RatingSubject: string
{
    case Song = 'song';
    case Album = 'album';
    case Audiobook = 'audiobook';

    /** The `ratings` column that names this kind of subject. */
    public function foreignKey(): string
    {
        return match ($this) {
            self::Song => 'track_id',
            self::Album, self::Audiobook => 'collection_id',
        };
    }

    /** The table the subject lives in. */
    public function table(): string
    {
        return match ($this) {
            self::Song => 'tracks',
            self::Album, self::Audiobook => 'collections',
        };
    }

    /**
     * The `type` value a row in {@see table()} must carry to be this kind — the narrowing that
     * keeps an audiobook from being rated through the album route, a chapter through the song one.
     */
    public function type(): string
    {
        return match ($this) {
            self::Song => TrackType::Music->value,
            self::Album => CollectionType::Album->value,
            self::Audiobook => CollectionType::Audiobook->value,
        };
    }
}
