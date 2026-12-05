import { router, useHttp, usePage } from "@inertiajs/vue3";
import type { Ref } from "vue";
import { onScopeDispose, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import { useToast } from "Composables/useToast";
import type { RatingSubject, RatingSummary } from "Types/ratings";

/** How long the stars must sit still before the choice is written — see {@link useRating}. */
export const RATING_WRITE_DELAY_MS = 400;

/** What {@link useRating} hands its component: the summary to draw and the two verbs. */
export type UseRatingReturn = {
    /** What to draw: the reader's stars as they have just chosen them, and the server's average. */
    summary: Ref<RatingSummary>;
    /** Give the subject `stars` (1–5). Shown at once, written once the reader stops choosing. */
    rate: (stars: number) => void;
    /** Take the reader's stars back. Shown at once, written like `rate`. */
    clear: () => void;
};

/**
 * One subject's star rating, as the reader changes it — the state behind StarRating wherever it
 * appears (a detail page's hero, Now Playing's current track).
 *
 * THE READER'S OWN STARS MOVE AT ONCE; THE WRITE WAITS. A press, or an arrow key held along the
 * row, updates `summary.mine` immediately, and the server hears only the value the stars come to
 * rest on, {@link RATING_WRITE_DELAY_MS} later. Without that, a keyboard user sweeping from one
 * star to five would send five writes, and holding the key down would run into the route's
 * throttle — a rating control that answers 429 to being used.
 *
 * THE AVERAGE IS THE SERVER'S. It is never recomputed here: the answer to each write carries the
 * fresh summary — other listeners' latest stars included — and that is what replaces the local
 * one. An answer to an OLDER write than the latest is not drawn, so a slow response cannot paint a
 * choice the reader has already moved past — but it still counts as what the server last
 * confirmed, which is what a failed write falls back to, with a toast saying so. A 422 is a
 * failure too: `useHttp` resolves it with nothing rather than throwing.
 *
 * THE ANSWER IS REMEMBERED IN THE HISTORY ENTRY (`router.remember`). The page's own `rating`
 * prop is what it arrived with, and Back restores a page from its history entry, props and all —
 * so without this, stars given a minute ago vanish on the way back to the page they were given
 * on. The remembered summary wins over the prop on mount; Inertia clears it on a full reload,
 * where the server's prop is the fresher of the two.
 *
 * ONLY A NEW SUBJECT RESETS IT. The same subject's summary arrives again without the reader
 * having moved on: a detail page's DataTable visit re-sends every prop, and Now Playing rebuilds
 * its whole `facts` map whenever one of its three tracks changes. A summary that really changed —
 * another listener rated in between — is adopted only while no write is waiting or travelling,
 * because the reader's newer choice is what that write is about to make true. When the page
 * moves to a DIFFERENT subject (a reused component on the next song), a write still waiting is
 * sent at once for the subject it was chosen on — moving on is not taking the stars back — and
 * its answer is not drawn.
 *
 * @param subject which kind of thing this is — part of the URL
 * @param id      the subject's id, read through a getter so a reused component follows the props
 * @param initial the summary the page arrived with
 */
export const useRating = (
    subject: () => RatingSubject,
    id: () => string,
    initial: () => RatingSummary
): UseRatingReturn => {
    const { t } = useI18n();
    const { addToast } = useToast();
    const page = usePage();
    const http = useHttp<{ stars: number }, RatingSummary>({ stars: 1 });

    /** The URL a subject's rating is written to. */
    const urlOf = (): string => `/ratings/${subject()}/${id()}`;

    /** The key the subject's latest confirmed summary is remembered under in the history entry. */
    const rememberKey = (): string => `rating:${subject()}:${id()}`;

    /** What to start from: the summary remembered for this subject on Back, else the page's prop. */
    const arrived = (): RatingSummary => ({
        ...((router.restore(rememberKey()) as RatingSummary | undefined) ?? initial())
    });

    /**
     * Whether the address bar still shows the page Inertia has on screen. Between a navigation's
     * pushState and its page swap the two disagree, and a `router.remember` in that gap would
     * write this page — URL and all — over the history entry just pushed.
     */
    const historySettled = (): boolean => {
        const url = new URL(page.url, window.location.origin);

        return url.pathname + url.search === window.location.pathname + window.location.search;
    };

    const summary = ref<RatingSummary>(arrived());

    /** The newest summary the server confirmed — what a failed write falls back to. */
    let confirmed: RatingSummary = arrived();
    /** The ticket of the write that produced `confirmed`; an older answer never replaces it. */
    let confirmedTicket = 0;
    /** The waiting write — its timer and the URL it was chosen on — while the stars settle. */
    let pending: { timer: ReturnType<typeof setTimeout>; url: string } | null = null;
    /** Writes sent and not yet answered; while any is out, a refreshed prop is not drawn. */
    let inFlight = 0;
    /** Counts writes, so only the newest one's answer is drawn. */
    let sequence = 0;
    /** Set once the component is gone, after which nothing is drawn or remembered. */
    let disposed = false;

    /** Put back the last confirmed summary and say the choice was not saved. */
    const fail = (status: number | undefined): void => {
        summary.value = { ...confirmed };
        addToast(t(status === 429 ? "components.rating.tooMany" : "components.rating.failed"), "error", 4000);
    };

    /**
     * Send `stars` to `url`, record the answer as confirmed unless a newer one already is, and
     * draw and remember it if it is still the newest write.
     *
     * `stars === null` means the reader took their stars back, which is the DELETE.
     */
    const write = async (url: string, stars: number | null): Promise<void> => {
        const ticket = ++sequence;
        inFlight++;

        try {
            let answer: RatingSummary | undefined;
            if (stars === null) {
                answer = await http.delete(url);
            } else {
                http.stars = stars;
                answer = await http.put(url);
            }
            const current = ticket === sequence && !disposed;
            if (answer === undefined) {
                if (current) fail(422);
                return;
            }
            if (ticket > confirmedTicket) {
                confirmed = answer;
                confirmedTicket = ticket;
            }
            if (!current) return;
            summary.value = { ...answer };
            if (historySettled()) router.remember(answer, rememberKey());
        } catch (error) {
            if (ticket !== sequence || disposed) return;
            fail((error as { response?: { status?: number } }).response?.status);
        } finally {
            inFlight--;
        }
    };

    /** Send the waiting write now rather than when its timer runs out. */
    const flush = (): void => {
        if (pending === null) return;
        const { timer, url } = pending;
        clearTimeout(timer);
        pending = null;
        void write(url, summary.value.mine);
    };

    /** Show `mine` at once and (re)start the wait before writing it. */
    const choose = (mine: number | null): void => {
        summary.value = { ...summary.value, mine };
        if (pending !== null) clearTimeout(pending.timer);
        pending = { timer: setTimeout(flush, RATING_WRITE_DELAY_MS), url: urlOf() };
    };

    /** Give the subject `stars` — the public name for a choice of one to five. */
    const rate = (stars: number): void => choose(stars);
    /** Take the reader's stars back: a choice of none, written as the DELETE. */
    const clear = (): void => choose(null);

    // A different subject: the old one's waiting write goes out now, and nothing that answers
    // for it may be drawn over the new subject (the ticket bump).
    watch(urlOf, () => {
        flush();
        sequence++;
        confirmed = arrived();
        confirmedTicket = sequence;
        summary.value = arrived();
    });

    // The same subject, re-sent. Compared by value: Inertia keeps an unchanged TOP-LEVEL prop's
    // identity (preserveEqualProps), but a summary nested in a larger prop — Now Playing's
    // `facts[id].rating` — is a new object whenever anything else in that map changes. Ignored
    // while a write is waiting or out: its answer is the fresher word, other listeners included.
    watch(
        () => JSON.stringify(initial()),
        (next, previous) => {
            if (next === previous || pending !== null || inFlight > 0) return;
            confirmed = { ...initial() };
            summary.value = { ...initial() };
        }
    );

    // A component unmounted mid-wait still saves what the reader chose: leaving the page is not
    // taking the stars back. Its answer has nowhere to be drawn.
    onScopeDispose(() => {
        flush();
        disposed = true;
    });

    return { summary, rate, clear };
};
