/******************************************************************************
 * Registration-invite props, shared between the invites page and the row it draws.
 *
 * Mirrors Dashboard\InvitesController's row mapper. Like the share rows, it carries no
 * "expired" flag — the server sends two lists, and which one a row arrived in is the answer —
 * and, unlike them, NO URL: only the hash of an invite's code is stored, so the link exists
 * once, in the answer to the mint (see {@link MintedInvite}).
 *****************************************************************************/

/** One invite this reader minted, as Dashboard\InvitesController shapes it. */
export type InviteRow = {
    /** The invite's UUID — what the DELETE names. Not the code: that is never stored. */
    id: string;
    /** Who it is for, in the minter's own words; null when they left it blank. */
    note: string | null;
    /** When it was minted — ISO-8601, formatted in the reader's locale. */
    createdAt: string;
    /** When it stops registering anybody — ISO-8601, formatted in the reader's locale. */
    validUntil: string;
};

/** What `POST /invites` answers: the new row's id and the only copy of its link. */
export type MintedInvite = {
    /** The new invite's UUID. */
    id: string;
    /** The registration link, ABSOLUTE and carrying the plaintext code — shown once, never again. */
    url: string;
    /** When it stops working — ISO-8601. */
    validUntil: string;
};
