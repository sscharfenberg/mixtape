/******************************************************************************
 * Playlist props shared between the Playlists pages.
 *
 * Mirrors what PlaylistsController's row mapper puts on the wire — nothing is
 * pre-formatted there, so the raw shapes (an ISO-8601 instant, a plain count)
 * arrive here and the page renders them against the viewer's locale.
 *****************************************************************************/

/** One row of the playlists listing, as PlaylistsController shapes it. */
export type PlaylistEntry = {
    /** UUID — the key for :key and, once the detail page lands, its route parameter. */
    id: string;
    /** The playlist's name, unique per owner. */
    name: string;
    /** The blurb, or null when nobody wrote one (the server stores "" as null). */
    description: string | null;
    /**
     * Null for the reader's own playlist; the owner's username for one somebody else lets them
     * edit — the "owned by you" / "shared by" badge every entry wears.
     */
    owner: string | null;
    /** How many people besides the owner may edit it — the reader included, on a shared one. */
    collaborators: number;
    /** How many entries the playlist holds. 0 is the normal state right after creating one. */
    tracks: number;
    /** Total playing time in raw seconds, or null for an empty playlist (SUM over no rows). */
    duration: number | null;
    /** ISO-8601 instant, formatted on the page — the server knows neither the locale nor the timezone. */
    createdAt: string | null;
    /**
     * ISO-8601 instant of the last change, or null when nothing has happened since it was
     * created. The server answers "was it changed at all", because that is a fact about the
     * data; the page only decides how the date reads.
     */
    updatedAt: string | null;
};

/** One person who edits a playlist with its owner, as the edit page lists them. */
export type PlaylistPerson = {
    /** The account's UUID — the `{collaborator}` in the URL that takes them off. */
    id: string;
    /** Their username, the name everybody on the instance knows them by. */
    name: string;
};

/**
 * Whose a playlist is, from where the reader stands — App\Services\Playlists\PlaylistAccess.
 * The detail page and the edit page both receive it; only the edit page gets `people`.
 */
export type PlaylistAccess = {
    /** Whether the reader owns it — the only one offered "delete", and the only one who may take somebody else off. */
    owned: boolean;
    /** The owner's username, the reader's own included. */
    owner: string;
    /** How many people besides the owner may edit it. */
    collaborators: number;
    /** Those people by name, ordered by name — on the edit page only. */
    people?: PlaylistPerson[];
};
