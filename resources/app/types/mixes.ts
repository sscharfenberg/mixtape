/******************************************************************************
 * Mix props shared between the playlists listing, a mix's page and its form
 * (docs/mixes.md).
 *
 * Mirrors what the mix controllers put on the wire: the rules exactly as they are
 * stored — only the ones that are set, numbers as numbers, the two lists as ids —
 * and every count and instant raw, formatted on the page.
 *****************************************************************************/

/** Which of its matching songs a mix keeps, and in what order — App\Enums\MixSort. */
export type MixSort = "random" | "newest" | "most-played" | "album";

/**
 * The conditions a mix sets — App\Enums\MixRule, one optional key per case. A key that is
 * absent is no condition at all; every one present must hold.
 */
export type MixRules = {
    /** Songs in any of these genres (ids). */
    genres?: string[];
    /** Songs by any of these artists (ids), credited either way. */
    artists?: string[];
    /** Songs from records of this year or later. */
    yearFrom?: number;
    /** Songs from records of this year or earlier. */
    yearTo?: number;
    /** Songs the owner gave at least this many stars. */
    minStars?: number;
    /** Songs the owner has played at least this many times. */
    minPlays?: number;
    /** Songs the owner has not played in this many days, never-played ones included. */
    notPlayedDays?: number;
    /** Songs whose file arrived in the last this-many days. */
    addedDays?: number;
};

/** One mix on the playlists listing, as PlaylistsController shapes it. */
export type MixEntry = {
    /** UUID — the key, and the `{mix}` in its URLs. */
    id: string;
    /** Its name, unique among the reader's mixes. */
    name: string;
    /** The blurb, or null when nobody wrote one. */
    description: string | null;
    /** Which songs it keeps and in what order. */
    sort: MixSort;
    /** The most songs it may hold. */
    size: number;
    /** How many songs its rules come to right now — at most `size`. */
    tracks: number;
};

/** A name for an id the two list rules store — a genre or an artist. */
export type MixChoice = {
    /** The genre's or artist's UUID, as the rule stores it. */
    id: string;
    /** Its name, as the picker and the rules' sentence show it. */
    name: string;
};
