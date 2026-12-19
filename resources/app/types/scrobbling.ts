/******************************************************************************
 * Scrobbling props (docs/scrobbling.md) — the devices a reader connected to the scrobble endpoint,
 * as Dashboard\ScrobblingController shapes them, and what minting one answers.
 *
 * Like the invites, a row carries NO TOKEN: only its hash is stored, so the plaintext exists once,
 * in the answer to the mint ({@link MintedScrobbleToken}).
 *****************************************************************************/

/** One connected device, as Dashboard\ScrobblingController shapes it. */
export type ScrobbleTokenRow = {
    /** The token's UUID — what the DELETE names. Not the token itself: that is never stored. */
    id: string;
    /** What the reader called the device ("Pixel 8"). */
    name: string;
    /** Listens it reported that matched a song here, and were stored. */
    matched: number;
    /** Listens it reported that are no song here — counted, and dropped. */
    unmatched: number;
    /** When it was connected — ISO-8601, formatted in the reader's locale. */
    createdAt: string;
    /** When the device last talked to the server — ISO-8601, or null for never. */
    lastUsedAt: string | null;
};

/** What `POST /scrobble-tokens` answers: the new row and the only copy of its token. */
export type MintedScrobbleToken = {
    /** The new token's UUID. */
    id: string;
    /** The device name, as stored (trimmed). */
    name: string;
    /** The token in plaintext — shown once, never again. */
    token: string;
    /** The address to enter in the scrobbler app, built from the instance's canonical URL. */
    endpoint: string;
};
