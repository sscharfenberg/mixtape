import { usePage } from "@inertiajs/vue3";
import type { Ref } from "vue";
import { ref, shallowRef, watch } from "vue";
import { isQueueEphemeral, usePlayerQueue } from "Composables/usePlayerQueue";

/** Where a reader left off in one book, as AudiobookController sends it. */
export type AudiobookBookmark = {
    /** The chapter they were on. */
    trackId: string;
    /** How far into THAT CHAPTER, in milliseconds. */
    positionMs: number;
};

/** What the book page hands {@link useAudiobookBookmark}. */
export type UseAudiobookBookmarkOptions = {
    /** The book the page is about. */
    audiobookId: string;
    /** The bookmark the server sent with the page, or null for a book not started. */
    initial: AudiobookBookmark | null;
    /** Queue the whole book from its first chapter and start it — the page's `playSubject`. */
    play: () => Promise<boolean>;
    /** Queue the whole book and start at one chapter — the page's `playSubjectFrom`. */
    playFrom: (trackId: string) => Promise<boolean>;
    /**
     * Move the player's cursor, in seconds — usePlayerAudio's `seek`, handed in rather than
     * imported because usePlayerAudio imports THIS module (it starts the writer), and an import
     * back would be a cycle.
     */
    seek: (seconds: number) => void;
};

/** What {@link useAudiobookBookmark} hands the book page. */
export type UseAudiobookBookmarkReturn = {
    /** The bookmark as it stands, following the writer while the page is open. Null for an unstarted book. */
    bookmark: Ref<AudiobookBookmark | null>;
    /** Play the book, resuming at the bookmark when there is one. */
    resume: () => Promise<void>;
    /** Play the book from its first chapter, ignoring any bookmark. */
    restart: () => Promise<void>;
};

/*
 * Per-book resume — the feature the whole audiobook area exists for: put a 673-chapter book down
 * for a fortnight and come back to chapter 279 rather than to page one.
 *
 * IT IS NOT `player_states`, and the distinction is the point. That row is the LIVE player, one
 * per user, holding whatever is playing now; a bookmark is a row per (reader, BOOK), so three
 * books can be in flight and an evening spent on one costs you nothing in the others.
 *
 * TWO HALVES, and they live apart on purpose:
 *
 *   - THE WRITER ({@link watchAudiobookBookmarks}) belongs to the PLAYER, not to the book's page.
 *     "Play" queues the whole book while the page lists one table page of it, and a reader goes on
 *     listening on Now Playing, in the music area, with the tab in the background — so a writer
 *     that only ran while the page was mounted, and only for the chapters on its visible rows,
 *     stopped storing the moment the book played past that page or the reader looked elsewhere.
 *     The player starts it beside its own position heartbeat, and each chapter's queue entry
 *     carries its book (`QueueTrack.audiobookId`), so any chapter that plays moves its own book's
 *     bookmark wherever the reader is.
 *   - THE PAGE ({@link useAudiobookBookmark}) only reads: what to mark, and where to resume.
 */

/**
 * The newest bookmark this tab has STORED, as a signal for a book page that is open while it
 * happens. Replaced on every write, so a watcher fires for each.
 */
const lastStored = shallowRef<{ key: string; bookmark: AudiobookBookmark } | null>(null);

/**
 * The newest bookmark this tab has stored for each reader's book, with the write's number —
 * keyed `<user id>|<book id>`. See {@link arrivedBookmark} for what it is for.
 */
const remembered = new Map<string, { bookmark: AudiobookBookmark; write: number }>();

/**
 * Every bookmark value this tab has SEEN for each reader's book — sent with a page, or stored —
 * mapped to the number of writes made when it was first seen. What tells a stale prop from a
 * fresh one (see {@link arrivedBookmark}).
 */
const seenAt = new Map<string, Map<string, number>>();

/** Counts writes across the session — the clock {@link seenAt} and {@link remembered} share. */
let writes = 0;

/** The reader the two maps above belong to; a different one empties them. */
let owner: string | null = null;

/** The last write: whose and which book, which chapter, and where in it — what the heartbeat measures from. */
let lastWrite: { key: string; trackId: string; seconds: number } | null = null;

/**
 * The signed-in reader's id, or null for a guest on a share link. Read per call: the module
 * outlives a sign-out under the persistent layout, and the same tab can change reader.
 */
const readerId = (): string | null => {
    const user = usePage().props.auth?.user;

    return user ? String(user.id) : null;
};

/** Where a reader's book is kept in the maps above. */
const keyOf = (reader: string, audiobookId: string): string => `${reader}|${audiobookId}`;

/**
 * Drop everything kept for a previous reader. A module-level map outlives a logout with the
 * persistent layout, so a reader's places must not linger for whoever signs in next — keyed by
 * reader, they could not be read by anybody else, but there is no reason to keep them either.
 */
const forgetOtherReaders = (reader: string | null): void => {
    if (owner === reader) return;

    owner = reader;
    remembered.clear();
    seenAt.clear();
    lastWrite = null;
};

/** The values seen for one key, created on first use. */
const seenFor = (key: string): Map<string, number> => {
    let seen = seenAt.get(key);
    if (seen === undefined) {
        seen = new Map();
        seenAt.set(key, seen);
    }

    return seen;
};

/** Note a value as seen, keeping the FIRST moment it was — later sightings change nothing. */
const noteSeen = (key: string, bookmark: AudiobookBookmark | null): void => {
    const seen = seenFor(key);
    const value = JSON.stringify(bookmark);
    if (!seen.has(value)) seen.set(value, writes);
};

/**
 * What a book page should start from: its prop, unless this tab has since stored a newer place.
 *
 * BACK SHOWS THE PLACE JUST REACHED. Back restores a page from its history entry, props and all,
 * and the writer keeps storing while the reader is elsewhere — so the prop on the way back can be
 * chapters behind, and "Resume" would throw the reader back to it. The newest stored place wins,
 * but ONLY over a prop this tab had already seen before that store (the rule useRating applies to
 * its answers): a prop never seen before is the server's word from a later visit — another device
 * moved the bookmark — and that always wins.
 */
const arrivedBookmark = (key: string, initial: AudiobookBookmark | null): AudiobookBookmark | null => {
    const latest = remembered.get(key);
    const first = seenFor(key).get(JSON.stringify(initial));
    noteSeen(key, initial);

    return latest !== undefined && first !== undefined && first < latest.write ? { ...latest.bookmark } : initial;
};

/**
 * How often to store the position, in seconds of playback — the operator's setting, the same one
 * the live player's own writes are spaced by. Read per call, because the props arrive with the
 * page. Zero or absent means no periodic write at all; a chapter change still stores at once.
 */
const heartbeatSeconds = (): number => usePage().props.player?.positionHeartbeat ?? 0;

/**
 * Store where the reader has got to in one book: remembered here, announced to an open page, and
 * PUT to the server.
 *
 * A PLAIN fetch, NOT AN INERTIA VISIT, the same decision `usePlayerQueue` made for
 * `/player/state`: a visit would re-render whatever page the reader is on, on a heartbeat, and the
 * endpoint answers 204, which carries no Inertia payload — `router.put` had nothing to swap in and
 * the write simply never landed. Inertia's own visits carry the CSRF token; a fetch sends it off
 * the shared prop.
 *
 * Failure is swallowed, as the queue's is: offline, a 419 after a session rotation. A player that
 * broke because a bookmark failed to save would be a worse bug than a bookmark one heartbeat behind.
 */
const store = (key: string, audiobookId: string, trackId: string, seconds: number): void => {
    const bookmark: AudiobookBookmark = { trackId, positionMs: Math.round(seconds * 1000) };

    lastWrite = { key, trackId, seconds };
    writes += 1;
    remembered.set(key, { bookmark, write: writes });
    noteSeen(key, bookmark);
    lastStored.value = { key, bookmark };

    try {
        void fetch(`/audiobooks/${audiobookId}/bookmark`, {
            method: "PUT",
            headers: {
                "Content-Type": "application/json",
                Accept: "application/json",
                "X-CSRF-TOKEN": usePage().props.csrfToken ?? ""
            },
            body: JSON.stringify(bookmark)
        }).catch(() => undefined);
    } catch {
        // `fetch` itself missing. The place is remembered for this tab; the next write tries again.
    }
};

/**
 * Keep the bookmark of whatever CHAPTER is playing, wherever the reader is — the writer, started
 * by usePlayerAudio on the teardown list of the element it owns, beside the position heartbeat.
 *
 * IT RIDES THE PLAYER'S OWN READING rather than a timer of its own: `position` is the element's
 * cursor, updated off `timeupdate`, which keeps firing in a backgrounded tab where a `setInterval`
 * is throttled to once a minute — exactly the tab somebody left a book playing in. So a paused
 * player writes nothing, and writes are spaced by `mixtape.player.position_heartbeat` seconds of
 * PLAYBACK. A new chapter is stored at once instead: it is the fact a reader most wants kept, and
 * waiting out a heartbeat loses it to a closed tab.
 *
 * THREE THINGS WRITE NOTHING, and each is checked at the moment of writing rather than when the
 * writer starts, because each can change under a player that stays mounted:
 *
 *   - A SONG, or a chapter filed under no book — no `audiobookId`, no bookmark to move. It does not
 *     reset the heartbeat either, so a song between two stretches of a chapter cannot leave a
 *     position measured from the song.
 *   - THE SHARE SPACE (`isQueueEphemeral`). A link's tracks are not the reader's listening, even
 *     when the reader who opened it is signed in — the same rule that keeps the queue unwritten.
 *   - NOBODY SIGNED IN: a guest has no account to write to, and a session that has just ended must
 *     not be written for on its way out.
 *
 * Returns the stop handle; stopping writes nothing and forgets the heartbeat's mark, so a new
 * element starts by storing its first chapter at once.
 *
 * @param position the player's cursor in seconds, read through a getter so this module never
 *                 imports usePlayerAudio (which imports it)
 */
export function watchAudiobookBookmarks(position: () => number): () => void {
    const queue = usePlayerQueue();

    const stop = watch(position, seconds => {
        const track = queue.current.value;
        const audiobookId = track?.audiobookId;
        if (track === null || audiobookId === undefined) return;
        if (isQueueEphemeral()) return;

        const reader = readerId();
        if (reader === null) return;
        forgetOtherReaders(reader);

        const key = keyOf(reader, audiobookId);

        if (lastWrite === null || lastWrite.key !== key || lastWrite.trackId !== track.id) {
            store(key, audiobookId, track.id, seconds);

            return;
        }

        // Never a bare comparison against zero — `< 0` is true of nothing, so "off" would turn
        // into a write on every `timeupdate`. `Math.abs`, because a seek backwards is a change too.
        const heartbeat = heartbeatSeconds();
        if (heartbeat <= 0) return;
        if (Math.abs(seconds - lastWrite.seconds) < heartbeat) return;

        store(key, audiobookId, track.id, seconds);
    });

    return () => {
        stop();
        lastWrite = null;
    };
}

/**
 * Forget every place this tab has kept, and the writer's mark. For tests only: the state is module
 * level, so it outlives a test case exactly as it outlives a page (docs/testing.md → module
 * singletons).
 */
export function resetAudiobookBookmarksForTests(): void {
    lastStored.value = null;
    remembered.clear();
    seenAt.clear();
    writes = 0;
    owner = null;
    lastWrite = null;
}

/**
 * The book page's half: which chapter to mark, and the two ways to press play.
 *
 * IT ONLY READS. The bookmark starts from the page's prop — or from a newer place this tab stored
 * while the reader was away, see {@link arrivedBookmark} — and follows every write the player
 * makes for THIS book while the page is open, so the marked row moves as the book plays on.
 */
export const useAudiobookBookmark = (options: UseAudiobookBookmarkOptions): UseAudiobookBookmarkReturn => {
    const { audiobookId, initial, play, playFrom, seek } = options;

    const reader = readerId();
    forgetOtherReaders(reader);
    const key = keyOf(reader ?? "", audiobookId);

    const bookmark = ref<AudiobookBookmark | null>(arrivedBookmark(key, initial));

    // A write for this reader's copy of this book, made while the page is open. The page's scope
    // owns the watcher, so leaving the page stops it.
    watch(lastStored, stored => {
        if (stored?.key === key) bookmark.value = { ...stored.bookmark };
    });

    /**
     * Play the book, picking up where the reader left off.
     *
     * The seek happens AFTER the chapter is loaded and only if it really is the bookmarked one:
     * `playFrom` resolves false when the payload and the page have gone out of step, and seeking a
     * track that never started would move whatever was playing before.
     *
     * IT DOES NOT WAIT FOR METADATA, and does not need to. A `currentTime` written while the
     * element is still at HAVE_NOTHING becomes its default playback start position and survives
     * loading — measured, and pinned in the player's own spec. The queue's restored position is
     * applied on `loadedmetadata` instead, but for a different reason: its near-the-end guard
     * needs a total that a file with no scanned duration only has once metadata arrives. A chapter
     * always carries one, so there is nothing here to wait for.
     *
     * No bookmark means the book's FIRST chapter — the whole book's, not the first row of whatever
     * table page is on screen, which on a page opened at the bookmark is chapter 276.
     */
    const resume = async (): Promise<void> => {
        const mark = bookmark.value;

        if (mark === null) {
            await play();

            return;
        }

        const started = await playFrom(mark.trackId);
        if (started && mark.positionMs > 0) seek(mark.positionMs / 1000);
    };

    /** Play the whole book from its first chapter; the writer moves the bookmark once it plays. */
    const restart = async (): Promise<void> => {
        await play();
    };

    return { bookmark, resume, restart };
};
