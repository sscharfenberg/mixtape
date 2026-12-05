/******************************************************************************
 * The year in listening — what App\Services\History\ListeningYear sends to the `/history/year`
 * page: one reader's listening in one calendar year, summed.
 *
 * Raw on purpose, like every figure this app sends: seconds, counts and `YYYY-MM-DD` days,
 * formatted by the client in the reader's locale (Utils/formatting).
 *****************************************************************************/

/** The year's headline figures. */
export type ListeningTotals = {
    /** Listens, music and audiobook chapters alike. */
    plays: number;
    /** Listening time — the lengths of the tracks listened to, summed per listen. */
    seconds: number;
    /** The part of `seconds` that was music. */
    musicSeconds: number;
    /** The part of `seconds` that was audiobook chapters. */
    audiobookSeconds: number;
    /** Different songs heard — music only; a chapter is not a song. */
    songs: number;
    /** Different artists heard, credited as performer or album artist. */
    artists: number;
    /** Days with any listening in them. */
    days: number;
};

/** One month of the year — all twelve are always sent, a quiet month as zeros. */
export type ListeningMonth = {
    /** 1–12, January first. */
    month: number;
    plays: number;
    seconds: number;
};

/** One day's listening, for the busiest day. */
export type ListeningDay = {
    /** `YYYY-MM-DD` — a calendar day, not an instant. */
    date: string;
    plays: number;
    seconds: number;
};

/** The longest run of consecutive days with listening, both ends inclusive. */
export type ListeningStreak = {
    days: number;
    from: string;
    to: string;
};

/** One entry of a top-five list: what it is, where its page is, and how often it was heard. */
export type RankedEntry = {
    id: string;
    name: string;
    href: string;
    plays: number;
    /** Who it is by — a song's performer, an album's album artist; absent for artists and genres. */
    artist?: string | null;
    /** Listening time — sent for audiobooks, which rank by it. */
    seconds?: number;
};

/** Everything the page draws for the year. */
export type ListeningYear = {
    totals: ListeningTotals;
    months: ListeningMonth[];
    /** The day with the most listening time; null for a year with none. */
    busiestDay: ListeningDay | null;
    /** Null for a year with no listening. */
    streak: ListeningStreak | null;
    topSongs: RankedEntry[];
    topArtists: RankedEntry[];
    topAlbums: RankedEntry[];
    topGenres: RankedEntry[];
    /** Ranked by listening time rather than by listens. */
    topAudiobooks: RankedEntry[];
};
