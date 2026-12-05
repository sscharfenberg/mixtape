import { router } from "@inertiajs/vue3";
import { onScopeDispose } from "vue";

/**
 * How long a burst of moves has to go quiet before its final order is sent, in ms.
 *
 * Long enough to span the gap between two Alt+↓ presses of somebody walking a row down a list,
 * short enough that a single move still reaches the server long before anyone could reload.
 */
const QUIET = 400;

/** What {@link useOrderWrite} is told: where the order goes, and what it currently is. */
export type UseOrderWriteOptions = {
    /** The endpoint the whole order is PUT to, read at send time. */
    url: () => string;
    /** The whole order as it stands, as ids — read at SEND time, never at schedule time. */
    ids: () => string[];
    /**
     * Called once nothing is waiting, queued or in flight any more: the moment the server's
     * order may be taken back over the local one (see {@link UseOrderWriteReturn.pending}).
     */
    onSettled: () => void;
};

/** What {@link useOrderWrite} hands back. */
export type UseOrderWriteReturn = {
    /** Note that the local order changed; the write follows on its own schedule. */
    schedule: () => void;
    /**
     * Whether the local order is ahead of the server's — a change not yet sent, or a write not yet
     * answered. While it is, a prop arriving from the server describes an OLDER order than the one
     * on screen, and must not replace it.
     */
    pending: () => boolean;
};

/**
 * Persist a reorderable list's WHOLE order, coalescing a burst of moves into few writes and never
 * more than one in flight.
 *
 * Shared by the playlist listing and a playlist's own entries (usePlaylistReorder,
 * usePlaylistTrackReorder), which reorder by the same two gestures and write the same way: the
 * ordering is a property of the set, so every write carries all of it, which is also what makes a
 * superseded write safe to skip.
 *
 * THE FIRST MOVE IS SENT AT ONCE; THE REST OF A BURST WAITS. A drag, a sort, a single keystroke is
 * one finished act and goes out immediately, so a reload straight after it still finds it saved.
 * Walking a row ten places with Alt+↓ is ten moves inside a second, and sent one by one that is ten
 * PUTs, each re-rendering the page on its answer — so moves arriving within {@link QUIET} of the
 * last are held, and only the order standing when the keys go quiet is sent.
 *
 * ONE WRITE IN FLIGHT. A second PUT sent before the first is answered can commit first, and the
 * older order would then be the one stored. A write due while one is out waits for its answer and
 * then sends the order as it stands by then.
 *
 * AN ASYNC VISIT, not a plain one, so a write never cancels a navigation the reader starts and a
 * navigation never cancels the write — two plain visits interrupt each other. Its answer is applied
 * only while the reader is still on the page that sent it (Inertia's own rule for async visits),
 * and it shows no progress bar, which is right for a write the list has already drawn.
 *
 * A held write is sent when the owning component goes away, so leaving the page inside the quiet
 * window still saves the last moves. A full reload inside it does not: nothing a page starts while
 * it is being torn down is guaranteed to arrive.
 */
export function useOrderWrite(options: UseOrderWriteOptions): UseOrderWriteReturn {
    let timer: ReturnType<typeof setTimeout> | null = null;
    // A change made inside the quiet window and not sent yet.
    let held = false;
    let inFlight = false;
    // A write came due while another was out; sent from its answer.
    let queued = false;
    let disposed = false;

    /** Whether nothing is held, queued or out — the condition {@link UseOrderWriteOptions.onSettled} waits for. */
    const settled = (): boolean => !held && !queued && !inFlight;

    /**
     * Send the order as it stands, or queue it behind the write already in flight.
     *
     * The order is read HERE rather than when the move happened, so a queued write carries every
     * move made while it waited — not the one that queued it.
     */
    function send(): void {
        if (inFlight) {
            queued = true;
            return;
        }

        inFlight = true;
        router.put(options.url(), { ids: options.ids() }, {
            async: true,
            // Nothing about the page should move: the reader is looking at the row they just
            // dropped, and `preserveState` keeps the caller's own array — without it the component
            // would be rebuilt and its order seeded from the prop again.
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                inFlight = false;
                if (queued) {
                    queued = false;
                    send();
                    return;
                }
                if (!disposed && settled()) options.onSettled();
            }
        });
    }

    /** Close the quiet window, sending whatever change was held inside it. */
    function release(): void {
        timer = null;
        if (!held) return;

        held = false;
        send();
    }

    /**
     * Note a change: sent now if the list has been quiet, held for the end of the burst otherwise.
     * Every change restarts the window, so a burst is sent once, after its last move.
     */
    function schedule(): void {
        if (timer === null) send();
        else {
            held = true;
            clearTimeout(timer);
        }

        timer = setTimeout(release, QUIET);
    }

    // Leaving the page inside the quiet window must not drop the moves made in it.
    onScopeDispose(() => {
        if (timer !== null) clearTimeout(timer);
        release();
        disposed = true;
    });

    return { schedule, pending: () => !settled() };
}
