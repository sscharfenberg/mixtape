/******************************************************************************
 * Music data — the Inertia prop shapes the Music controllers send: the browse
 * widgets on the Music page (MusicController) and one song's detail page
 * (SongController). Each widget receives every mode's set at once (WidgetModes)
 * so the header toggle can switch between them client-side.
 *
 * Every value here is RAW — seconds, bytes, Hz, ISO-8601 instants — because
 * sizes, rates, durations and dates all read differently per language; the pages
 * format them against the active locale via Utils/formatting.ts.
 *****************************************************************************/

/**
 * A browse widget's modes. The four browse widgets offer all three, and `popular` means the same
 * thing on each: the entries THIS READER has played, most listens first. A widget whose popular
 * set comes back empty says "not enough data" rather than showing the generic empty line.
 */
export type BrowseMode = "latest" | "random" | "popular";

/**
 * The continue-listening card's modes — `recent` (the albums played last), `audiobooks` (the books
 * in progress) and `yearAgo` (a year ago today).
 */
export type ContinueMode = "recent" | "audiobooks" | "yearAgo";

/**
 * Any segment of a widget's mode toggle. One union for both kinds of card, because the toggle,
 * its persistence and its icon map are the same machinery; each card narrows it to its own set.
 */
export type WidgetMode = BrowseMode | ContinueMode;

/**
 * The per-mode entry sets one widget receives. `popular` stays optional even
 * though every widget is sent one: a card falls back to `latest` for a mode whose
 * set is absent, which is what keeps it mountable from a partial prop.
 */
export interface WidgetModes<T> {
    latest: T[];
    random: T[];
    popular?: T[];
}

/**
 * One filter tile of a listing's stats strip: how many rows it counts, and the link there.
 *
 * Generic in its KEY and nothing else, because that is the only thing two listings' strips
 * differ by — the count, the href and the active flag mean the same in all of them, and a
 * second copy of this shape per listing is the copy that stops matching.
 */
export interface ListingFilterStat<Key extends string> {
    key: Key;
    /** How many rows match, over the WHOLE listing — never over the filtered table. */
    count: number;
    /**
     * Where the tile's link goes, or null for a tile that offers none.
     *
     * Three readings, all decided server-side (the listing's controller): the table filtered to
     * this count, the UNFILTERED table when this filter is the active one — the way back out —
     * and null for a count of zero, which has no table worth opening.
     */
    href: string | null;
    /** Whether this filter is the one currently narrowing the table. */
    active: boolean;
}

/** A listing's whole strip: its total, then one tile per filter, in the server's order. */
export interface ListingStats<Key extends string> {
    total: number;
    filters: ListingFilterStat<Key>[];
}

/**
 * The Songs listing's stat filters, by the value each one carries in `?filter=`.
 *
 * The same four strings as App\Enums\SongFilter's cases, which is what lets a tile look its own
 * label up (`music.songFilters.label[key]`) with no mapping table in between.
 */
export type SongFilterKey = "never-played" | "added-this-week" | "duplicates" | "no-cover";

/** One tile of the Songs strip. */
export type SongFilterStat = ListingFilterStat<SongFilterKey>;

/** The Songs listing's strip. */
export type SongStats = ListingStats<SongFilterKey>;

/**
 * The Albums listing's stat filters — App\Enums\AlbumFilter's cases, read the same way.
 *
 * TWO OF THE FOUR ARE ALBUM-SHAPED QUESTIONS the songs strip cannot ask: a gap in the track
 * numbering (a rip that never finished) and an album holding a single track (usually a loose
 * file that got its own folder). Neither is visible in the listing, which is the whole reason
 * this strip is worth its space.
 */
export type AlbumFilterKey = "never-played" | "added-this-week" | "incomplete" | "single-track";

/** One tile of the Albums strip. */
export type AlbumFilterStat = ListingFilterStat<AlbumFilterKey>;

/** The Albums listing's strip. */
export type AlbumStats = ListingStats<AlbumFilterKey>;

/**
 * The Artists listing's stat filters — App\Enums\ArtistFilter's cases.
 *
 * `lookalike-name` is the one no column can express: a credit that reads as several artists
 * ("… & The Bad Seeds", "A vs B"), which makes it a REVIEW queue rather than a fault list — two
 * thirds of what it finds is somebody's real name, and only the reader can say which.
 */
export type ArtistFilterKey = "never-played" | "compilations-only" | "added-this-month" | "lookalike-name";

/** One tile of the Artists strip. */
export type ArtistFilterStat = ListingFilterStat<ArtistFilterKey>;

/** The Artists listing's strip. */
export type ArtistStats = ListingStats<ArtistFilterKey>;

/**
 * The Genres listing's stat filters — App\Enums\GenreFilter's cases.
 *
 * `one-artist` is NOT the listing's `artists` column with a filter on it: that column counts
 * artists whose MAIN genre this is, where the tile counts the distinct performers of its songs
 * (GenreFilter carries why the two disagree).
 */
export type GenreFilterKey = "never-played" | "one-artist" | "added-this-week" | "one-song";

/** One tile of the Genres strip. */
export type GenreFilterStat = ListingFilterStat<GenreFilterKey>;

/** The Genres listing's strip. */
export type GenreStats = ListingStats<GenreFilterKey>;

/** What every widget entry carries: something to name it and somewhere to go. */
interface WidgetEntry {
    id: string;
    name: string;
    /**
     * How many times THE READER has played this — 0 where they never have, and then the
     * widget draws no pip at all. The only per-viewer number on the Music page: every other
     * pip is a fact about the collection (MusicController).
     */
    plays: number;
    /** The entry's own page — the whole row is a link to it. Decided server-side. */
    href: string;
}

/** A music album — album-artist and release year, both nullable, shown as pips. */
export interface AlbumEntry extends WidgetEntry {
    artist: string | null;
    year: number | null;
}

/** A song — its performing artist and the release year of the album it sits on. */
export interface SongEntry extends WidgetEntry {
    artist: string | null;
    /** Off the ALBUM, since a track carries no year of its own. Null when it has no album. */
    year: number | null;
}

/** An artist — what they add up to across the whole collection. */
export interface ArtistEntry extends WidgetEntry {
    /** Albums credited to them as album-artist, not every album holding a track of theirs. */
    albums: number;
    /** Tracks they perform. */
    songs: number;
    /** Playing time of those tracks in seconds — raw, clocked by the widget. */
    duration: number;
}

/** A genre — counted by the same rules its own detail page uses (see GenreController). */
export interface GenreEntry extends WidgetEntry {
    /** Artists whose MAIN genre this is, not everyone who recorded a song in it. */
    artists: number;
    /** Albums whose MAIN genre this is. */
    albums: number;
    /** Every music track tagged with it — the literal reading. */
    songs: number;
}

/** Channel layout as the scanner stored it — the raw values of PHP's `App\Enums\Channel`. */
export type Channel = "stereo" | "joint_stereo" | "dual_mono" | "mono";

/**
 * One song with every stored fact about its file — the song detail page's prop
 * (SongController). Distinct from SongEntry (a widget's id/title/artist) and from
 * the listing's page-local SongRow: this is the full record, and the only shape
 * that carries the technical stream fields and the file's own metadata.
 */
export interface SongDetail {
    /** The track's UUID — the id in the page's own URL. */
    id: string;
    /** Track title, straight from the file's tags. */
    name: string;
    /** Performing artist's name, or null for a file whose tags carried none. */
    artist: string | null;
    /**
     * The artist's own page, or null when the file credits no performer. Same
     * server-decided shape as `albumUrl` below.
     */
    artistUrl: string | null;
    /** Album (collection) name, or null when the song isn't filed under one. */
    album: string | null;
    /**
     * The album's own page, or null when there is no album. Decided server-side like a
     * DataTable row's `href`, so the page links the name when it is given a URL and
     * prints it plainly when it isn't.
     */
    albumUrl: string | null;
    /**
     * Who the ALBUM is credited to — a different fact from `artist`, which is who
     * performed this track. They diverge on a compilation (album artist "Various
     * Artists", each track its own performer) and on a guest appearance. Null when the
     * song is filed under no album, or when the album carries no credit of its own.
     */
    albumArtist: string | null;
    /** That artist's own page, or null as above. Same server-decided shape as the URLs around it. */
    albumArtistUrl: string | null;
    /** Genre name, or null when untagged. */
    genre: string | null;
    /**
     * That genre's own page, or null when the file carried no genre. Same
     * server-decided shape as the two URLs above.
     */
    genreUrl: string | null;
    /** The album's release year, or null when unknown. */
    year: number | null;
    /** Composer tag, or null — set on classical rips far more often than on pop. */
    composer: string | null;
    /** Publisher / label tag, or null. */
    publisher: string | null;
    /** Playing time in seconds, or null when the file carried no duration. */
    duration: number | null;
    /** Track number within its disc, or null when the file carried no track tag. */
    track: number | null;
    /** How many tracks share this song's disc — the "/8" in "2/8"; null without an album. */
    trackTotal: number | null;
    /** Disc number in a multi-disc set, or null when untagged. */
    disc: number | null;
    /** How many discs the album has; 1 (or 0, when untagged) means the disc row is hidden. */
    discTotal: number | null;
    /** Compact codec label, e.g. "MPEG1 L3". */
    codec: string | null;
    /** Channel layout, or null when the stream didn't say. */
    channel: Channel | null;
    /** Sample rate in Hz (e.g. 44100). */
    sampleRate: number | null;
    /** Bit rate in BITS per second (e.g. 320000) — displayed as kbit/s. */
    bitRate: number | null;
    /** Whether the file is variable-bit-rate, in which case `bitRate` is the average. */
    vbr: boolean;
    /** Whether the mp3 carries embedded cover art (an APIC frame). */
    cover: boolean;
    /**
     * Where to load the cover from (SongCoverController), or null when the song has
     * no cover at all — neither embedded nor a Folder.jpg beside the file. Null is
     * the hero's cue to draw its placeholder, so the page never requests an image
     * that 404s.
     */
    coverUrl: string | null;
    /**
     * Where the player loads the audio from (SongStreamController). Never null,
     * unlike `coverUrl` — a track always has bytes — so the page can hand it
     * straight to the play queue, which stores whole tracks rather than ids.
     */
    streamUrl: string;
    /**
     * Where the hero's download button points (SongDownloadController) — the same bytes as
     * `streamUrl`, sent as an attachment under the file's own name. Never null, and for the
     * same reason: a track always has a file, and a row whose file has gone is the route's
     * 404 rather than a stat call on every page view.
     */
    downloadUrl: string;
    /** File size in bytes. */
    sizeBytes: number | null;
    /**
     * The file's mtime as an ISO-8601 instant (with offset), or null. A string, not
     * a number: JSON has no date type, and an offset-carrying ISO string is
     * self-describing and parses straight into `new Date()`, where a unix integer
     * would drop the offset.
     */
    modifiedAt: string | null;
    /** When the scan first inserted the row, ISO-8601 — the real "date added". */
    addedAt: string | null;
    /** Path relative to the library root — i.e. the path on the Samba share. */
    path: string;
}


/**
 * Collection totals for the stats widget (music only). Raw numbers — the widget
 * formats `sizeBytes` (→ GB) and both durations (→ months/days/…) for display.
 */
export interface CollectionStats {
    /** Number of music files (music-type tracks). */
    songs: number;
    /** Combined size of all music files, in bytes. */
    sizeBytes: number;
    /** Combined duration of all music files, in seconds. */
    playtimeSeconds: number;
    /**
     * How long EVERYBODY has listened to music, together, in seconds — each play counted at its
     * song's full length, because a play row records that a track was heard, not for how long.
     * The same number for every viewer, which is what lets a guest be shown it.
     */
    listenedSeconds: number;
    /** Number of music albums. */
    albums: number;
    /** Number of artists with at least one track. */
    artists: number;
    /** Number of genres with at least one track. */
    genres: number;
    /**
     * The oldest year any album carries, or null when none of them is tagged with one — the card
     * draws the pair as a range ("1965–2024") and skips the tile entirely when it is null.
     *
     * Two numbers rather than a formatted range, per the app's raw-values rule; and note a year is
     * NOT locale-formatted like the counts beside it, since "1.994" is a thousand-separated quantity
     * rather than a year.
     */
    firstYear: number | null;
    /** The newest year any album carries, or null on the same condition as {@link firstYear}. */
    lastYear: number | null;
}

/** An album on the continue-listening card — one the reader played (ContinueListening::albums). */
export interface ContinueAlbumEntry {
    id: string;
    name: string;
    /** The album artist, or null for a record tagged without one. */
    artist: string | null;
    /** The reader's latest listen to it, as an ISO-8601 instant. */
    playedAt: string;
    /** How many listens the list counted — all of them, or that day's for `yearAgo`. */
    plays: number;
    href: string;
}

/** A book on the continue-listening card — one the reader is in the middle of. */
export interface ContinueAudiobookEntry {
    id: string;
    name: string;
    /** The chapter the bookmark is on. */
    chapter: string;
    /** When the bookmark last moved, as an ISO-8601 instant, or null if it never recorded one. */
    listenedAt: string | null;
    href: string;
}

/** Everything the continue-listening card is sent: one list per mode (App\Services\Music\ContinueListening). */
export interface ContinueListening {
    recent: ContinueAlbumEntry[];
    audiobooks: ContinueAudiobookEntry[];
    yearAgo: ContinueAlbumEntry[];
}
