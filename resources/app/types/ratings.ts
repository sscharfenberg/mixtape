/******************************************************************************
 * Star-rating props — what App\Services\Ratings\Ratings sends for a song, an album or an
 * audiobook, on its detail page, on Now Playing, and in answer to a rating write.
 *
 * Raw on purpose: the average is unrounded and formatted in the reader's locale
 * (Utils/formatting → formatAverageRating).
 *****************************************************************************/

/** The kinds of thing a listener can rate — `App\Enums\RatingSubject`, and nothing else. */
export type RatingSubject = "song" | "album" | "audiobook";

/** One subject's ratings, from the reader's point of view. */
export type RatingSummary = {
    /** The reader's own stars, 1–5, or null when they have given none. */
    mine: number | null;
    /** Everybody's average, the reader included — unrounded; null when nobody has rated it. */
    average: number | null;
    /** How many listeners that average is over. */
    count: number;
};
