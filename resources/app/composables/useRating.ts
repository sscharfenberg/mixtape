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
 * The newest answer this tab has had for each reader's rating of each subject, with every
 * summary of that subject the page had shown BEFORE it — the summaries the answer supersedes.
 * Keyed `<user id>|<subject>:<id>`. See {@link useRating} → "Back draws the stars just given".
 */
const answers = new Map<string, { superseded: Set<string>; summary: RatingSummary }>();

/**
 * Forget every kept answer. For tests only: the map is module state, so it outlives a test case
 * exactly as it outlives a page (docs/testing.md → module-singleton leakage).
 */
export const resetRatingAnswersForTests = (): void => answers.clear();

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
 * ONE WRITE AT A TIME. A choice that comes to rest while an earlier write is still travelling
 * waits for that write's answer and then goes out — only the newest such choice, an older one
 * waiting beside it is simply replaced. Two writes in flight at once would reach php-fpm in
 * parallel and could COMMIT in either order, leaving the stars drawn here and the row stored
 * there disagreeing until the next reload.
 *
 * THE AVERAGE IS THE SERVER'S. It is never recomputed here: the answer to each write carries the
 * fresh summary — other listeners' latest stars included — and that is what replaces the local
 * one. An answer is drawn only while it is the newest word on the stars: not while a later
 * choice is waiting out its delay or queued behind it, which the stars already show. It still
 * counts as what the server last confirmed, which is what a failed write falls back to, with a
 * toast saying so. A 422 is a failure too: `useHttp` resolves it with nothing rather than
 * throwing.
 *
 * BACK DRAWS THE STARS JUST GIVEN. The page's own `rating` prop is what it arrived with, and Back
 * restores a page from its history entry, props and all — so without help, stars given a minute
 * ago vanish on the way back to the page they were given on. Two things carry the answer across:
 *
 *   - THE HISTORY ENTRY (`router.remember`), which survives a reload of a later page. It can only
 *     be written while the address bar still shows this page: Inertia pushes the next page's entry
 *     BEFORE it swaps the page component out, and a remember in that gap would write onto the
 *     wrong entry.
 *   - AN IN-MEMORY ANSWER per reader and subject ({@link answers}), which covers that gap — an
 *     answer landing mid-navigation is exactly what a loaded machine produces. It is used only
 *     when the page comes back with a summary this tab has already SEEN BEFORE that answer, so a
 *     genuinely fresh prop from a later visit — another listener rated in between — always wins.
 *     Keyed by the reader, because the persistent layout outlives a logout and a module-level map
 *     with it.
 *
 * Inertia clears remembered state on a full reload, and the module starts empty, so after one the
 * server's prop is all there is — and the fresher of the three anyway.
 *
 * ONLY A NEW SUBJECT RESETS IT. The same subject's summary arrives again without the reader
 * having moved on: a detail page's DataTable visit re-sends every prop, and Now Playing rebuilds
 * its whole `facts` map whenever one of its three tracks changes. A summary that really changed —
 * another listener rated in between — is adopted only while no write is waiting or travelling,
 * because the reader's newer choice is what that write is about to make true. When the page
 * moves to a DIFFERENT subject (a reused component on the next song), a write still waiting is
 * sent for the subject it was chosen on — at once, or behind the write already travelling —
 * because moving on is not taking the stars back, and its answer is not drawn.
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

    /** Where this reader's newest answer for the subject is kept in {@link answers}. */
    const answerKey = (): string => {
        const user = (page.props as { auth?: { user?: { id?: string } | null } }).auth?.user;

        return `${user?.id ?? ""}|${subject()}:${id()}`;
    };

    /**
     * What to start from, freshest first: this tab's newest answer if the page came back with a
     * summary that answer already superseded, else the summary remembered in the history entry,
     * else the page's prop.
     */
    const arrived = (): RatingSummary => {
        const answer = answers.get(answerKey());
        if (answer?.superseded.has(JSON.stringify(initial()))) return { ...answer.summary };

        return { ...((router.restore(rememberKey()) as RatingSummary | undefined) ?? initial()) };
    };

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
    /** The choice waiting out its delay — its timer, the URL and the stars chosen. */
    let pending: { timer: ReturnType<typeof setTimeout>; url: string; stars: number | null } | null = null;
    /** Whether a write is travelling; the next one waits for its answer (see "One write at a time"). */
    let sending = false;
    /** The newest choice that came to rest while a write was travelling, sent when it answers. */
    let queued: { url: string; stars: number | null; ticket: number } | null = null;
    /** Counts writes and subject changes, so only the newest write's answer is drawn. */
    let sequence = 0;
    /**
     * Set once the component is gone, after which nothing is drawn or written into the history
     * entry — though the newest answer is still kept in {@link answers}, for Back.
     */
    let disposed = false;
    /** Every summary of the current subject the page has shown — what a new answer supersedes. */
    let seen = new Set<string>([JSON.stringify(initial())]);

    /** Put back the last confirmed summary and say the choice was not saved. */
    const fail = (status: number | undefined): void => {
        summary.value = { ...confirmed };
        addToast(t(status === 429 ? "components.rating.tooMany" : "components.rating.failed"), "error", 4000);
    };

    /**
     * Send `stars` to `url` as write number `ticket`, record the answer as confirmed unless a
     * newer one already is, draw and keep it if it is still the newest word on the stars — and
     * then send whatever choice queued up behind it.
     *
     * `stars === null` means the reader took their stars back, which is the DELETE.
     */
    const write = async (url: string, stars: number | null, ticket: number): Promise<void> => {
        sending = true;
        // Read now, while the reader and the subject are still the ones this write is for.
        const key = answerKey();

        try {
            let answer: RatingSummary | undefined;
            if (stars === null) {
                answer = await http.delete(url);
            } else {
                http.stars = stars;
                answer = await http.put(url);
            }
            // The newest word on the stars: no later write, no later choice still waiting.
            const latest = ticket === sequence && pending === null;
            // …and a component still there to draw it.
            const current = latest && !disposed;
            if (answer === undefined) {
                if (current) fail(422);
                return;
            }
            if (ticket > confirmedTicket) {
                confirmed = answer;
                confirmedTicket = ticket;
            }
            if (!latest) return;
            // Kept even once the component is gone: leaving the page is what sends a waiting
            // choice, so its answer often lands after the unmount — and Back must still draw it.
            answers.set(key, { superseded: new Set(seen), summary: { ...answer } });
            if (!current) return;
            summary.value = { ...answer };
            if (historySettled()) router.remember(answer, rememberKey());
        } catch (error) {
            if (ticket !== sequence || pending !== null || disposed) return;
            fail((error as { response?: { status?: number } }).response?.status);
        } finally {
            sending = false;
            const next = queued;
            queued = null;
            if (next !== null) void write(next.url, next.stars, next.ticket);
        }
    };

    /**
     * Send the waiting choice now rather than when its timer runs out — or, while a write is
     * travelling, queue it behind that write in place of anything queued before it.
     */
    const flush = (): void => {
        if (pending === null) return;
        const { timer, url, stars } = pending;
        clearTimeout(timer);
        pending = null;
        const ticket = ++sequence;
        if (sending) queued = { url, stars, ticket };
        else void write(url, stars, ticket);
    };

    /** Show `mine` at once and (re)start the wait before writing it. */
    const choose = (mine: number | null): void => {
        summary.value = { ...summary.value, mine };
        if (pending !== null) clearTimeout(pending.timer);
        pending = { timer: setTimeout(flush, RATING_WRITE_DELAY_MS), url: urlOf(), stars: mine };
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
        seen = new Set([JSON.stringify(initial())]);
        confirmed = arrived();
        confirmedTicket = sequence;
        summary.value = arrived();
    });

    // The same subject, re-sent. Compared by value: Inertia keeps an unchanged TOP-LEVEL prop's
    // identity (preserveEqualProps), but a summary nested in a larger prop — Now Playing's
    // `facts[id].rating` — is a new object whenever anything else in that map changes. Every
    // summary shown joins `seen`, so a later answer knows it supersedes it. Not adopted while a
    // choice is waiting, queued or travelling: its answer is the fresher word, other listeners
    // included.
    watch(
        () => JSON.stringify(initial()),
        (next, previous) => {
            if (next === previous) return;
            seen.add(next);
            if (pending !== null || sending || queued !== null) return;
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
