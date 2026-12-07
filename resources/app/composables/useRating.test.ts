import { flushPromises } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { defineComponent, nextTick, ref } from "vue";
import type { UseRatingReturn } from "Composables/useRating";
import { ownRating, RATING_WRITE_DELAY_MS, resetRatingAnswersForTests, useRating } from "Composables/useRating";
import { resetToastsForTests, useToast } from "Composables/useToast";
import { enterNewHistoryEntry, httpCalls, resetInertia, router, setPage } from "Testing/inertia";
import { mountApp, translate } from "Testing/mount";
import type { RatingSubject, RatingSummary } from "Types/ratings";

/*
 * The state behind every star control: what is drawn while the reader chooses, what is written,
 * and what wins when answers and props arrive out of order.
 *
 * None of it is visible from PHP — the server sees one request at a time and answers it — so this
 * is the layer that can say the sweep of an arrow key is ONE write, that writes go out one at a
 * time, that a slow answer cannot paint over a newer choice, that a DataTable re-sending the same
 * prop does not throw away a choice still waiting to be written, and that Back draws the stars
 * just given even when their answer landed mid-navigation.
 *
 * The stub's `useHttp` holds every request open until a test settles it (`httpCalls`), which is
 * what makes the order of answers the test's to choose.
 */

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/** A summary, unrated unless a test says otherwise. */
const summaryOf = (overrides: Partial<RatingSummary> = {}): RatingSummary => ({
    mine: null,
    average: null,
    count: 0,
    ...overrides
});

/** The props a page would hand the composable, as refs a test can change. */
const subject = ref<RatingSubject>("song");
const id = ref("song-1");
const initial = ref<RatingSummary>(summaryOf());

/**
 * Run the composable inside a mounted component, and hand back what it returns with the wrapper.
 * A component because it reports a failed write through `useI18n()`, which needs a setup scope.
 */
const rating = (): { api: UseRatingReturn; unmount: () => void } => {
    let api!: UseRatingReturn;
    const wrapper = mountApp(
        defineComponent({
            setup() {
                api = useRating(
                    () => subject.value,
                    () => id.value,
                    () => initial.value
                );

                return () => null;
            }
        })
    );

    return { api, unmount: () => wrapper.unmount() };
};

/** Let the stars come to rest, so the waiting write goes out. */
const settle = async (): Promise<void> => {
    vi.advanceTimersByTime(RATING_WRITE_DELAY_MS);
    await flushPromises();
};

/** The messages currently on screen. */
const toastMessages = (): string[] => useToast().activeToasts.value.map(toast => toast.message);

describe("useRating", () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetInertia();
        // The address bar and the page agree, as they do whenever no navigation is in flight.
        window.history.replaceState({}, "", "/");
        resetToastsForTests();
        resetRatingAnswersForTests();
        subject.value = "song";
        id.value = "song-1";
        initial.value = summaryOf();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it("draws the choice at once and writes only the value the stars come to rest on", async () => {
        const { api } = rating();

        // An arrow key swept from one star to five.
        for (const stars of [1, 2, 3, 4, 5]) {
            api.rate(stars);
            vi.advanceTimersByTime(RATING_WRITE_DELAY_MS - 1);
        }

        expect(api.summary.value.mine).toBe(5);
        expect(httpCalls).toHaveLength(0);

        await settle();

        expect(httpCalls).toHaveLength(1);
        expect(httpCalls[0]).toMatchObject({ method: "put", url: "/ratings/song/song-1", data: { stars: 5 } });
    });

    it("replaces its summary with the server's answer, other listeners' stars included", async () => {
        const { api } = rating();

        api.rate(4);
        await settle();
        httpCalls[0].resolve(summaryOf({ mine: 4, average: 3.5, count: 2 }));
        await flushPromises();

        expect(api.summary.value).toEqual({ mine: 4, average: 3.5, count: 2 });
    });

    it("takes the stars back with a DELETE", async () => {
        initial.value = summaryOf({ mine: 3, average: 3, count: 1 });
        const { api } = rating();

        api.clear();
        expect(api.summary.value.mine).toBeNull();
        await settle();

        expect(httpCalls[0]).toMatchObject({ method: "delete", url: "/ratings/song/song-1" });
    });

    it("sends one write at a time, the next choice only once the first is answered", async () => {
        const { api } = rating();

        api.rate(2);
        await settle();
        api.rate(5);
        await settle();

        // Two writes in flight could commit in either order; the second waits for the first.
        expect(httpCalls).toHaveLength(1);
        httpCalls[0].resolve(summaryOf({ mine: 2, average: 2, count: 1 }));
        await flushPromises();

        // The first answer is not drawn — "5" is the reader's newer word — and 5 goes out now.
        expect(api.summary.value.mine).toBe(5);
        expect(httpCalls).toHaveLength(2);
        expect(httpCalls[1]).toMatchObject({ data: { stars: 5 } });

        httpCalls[1].resolve(summaryOf({ mine: 5, average: 5, count: 1 }));
        await flushPromises();
        expect(api.summary.value).toEqual({ mine: 5, average: 5, count: 1 });
    });

    it("queues only the newest of the choices that came to rest behind a travelling write", async () => {
        const { api } = rating();

        api.rate(2);
        await settle();
        api.rate(4);
        await settle();
        api.rate(5);
        await settle();
        httpCalls[0].resolve(summaryOf({ mine: 2, average: 2, count: 1 }));
        await flushPromises();

        expect(httpCalls).toHaveLength(2);
        expect(httpCalls[1]).toMatchObject({ data: { stars: 5 } });
    });

    it("does not draw an answer over a choice still waiting out its delay, and writes that choice", async () => {
        const { api } = rating();

        api.rate(3);
        await settle();
        // Chosen while 3 travels, and not yet at rest.
        api.rate(5);
        httpCalls[0].resolve(summaryOf({ mine: 3, average: 3, count: 1 }));
        await flushPromises();

        expect(api.summary.value.mine).toBe(5);
        await settle();
        expect(httpCalls[1]).toMatchObject({ data: { stars: 5 } });
    });

    it("puts back the last confirmed stars when a write fails, and says which failure it was", async () => {
        initial.value = summaryOf({ mine: 3, average: 3, count: 1 });
        const { api } = rating();

        api.rate(1);
        await settle();
        httpCalls[0].reject({ response: { status: 500 } });
        await flushPromises();

        expect(api.summary.value.mine).toBe(3);
        expect(toastMessages()).toContain(translate("components.rating.failed"));

        api.rate(1);
        await settle();
        httpCalls[1].reject({ response: { status: 429 } });
        await flushPromises();

        expect(toastMessages()).toContain(translate("components.rating.tooMany"));
    });

    it("keeps a waiting choice when the page re-sends the same subject's prop", async () => {
        initial.value = summaryOf({ mine: 2, average: 2, count: 1 });
        const { api } = rating();

        api.rate(5);
        // The same values again, as a new object — how a summary nested in Now Playing's facts arrives.
        initial.value = summaryOf({ mine: 2, average: 2, count: 1 });
        await nextTick();
        // Even a CHANGED summary for the same subject waits behind the reader's choice.
        initial.value = summaryOf({ mine: 2, average: 3, count: 2 });
        await nextTick();

        expect(api.summary.value.mine).toBe(5);
        await settle();
        expect(httpCalls[0]).toMatchObject({ data: { stars: 5 } });
    });

    it("adopts a re-sent summary for the same subject while nothing is waiting", async () => {
        const { api } = rating();

        initial.value = summaryOf({ mine: null, average: 4, count: 3 });
        await nextTick();

        expect(api.summary.value).toEqual({ mine: null, average: 4, count: 3 });
    });

    it("sends a waiting write for the old subject at once when the props move to another", async () => {
        const { api } = rating();

        api.rate(4);
        id.value = "song-2";
        initial.value = summaryOf({ mine: 1, average: 1, count: 1 });
        await nextTick();

        // Written for the song it was chosen on, without waiting out the delay…
        expect(httpCalls).toHaveLength(1);
        expect(httpCalls[0]).toMatchObject({ url: "/ratings/song/song-1", data: { stars: 4 } });
        // …and its answer is not drawn over the song now showing.
        httpCalls[0].resolve(summaryOf({ mine: 4, average: 4, count: 1 }));
        await flushPromises();
        expect(api.summary.value).toEqual({ mine: 1, average: 1, count: 1 });
    });

    it("still saves a waiting choice when the component goes away", () => {
        const { api, unmount } = rating();

        api.rate(3);
        unmount();

        expect(httpCalls).toHaveLength(1);
        expect(httpCalls[0]).toMatchObject({ method: "put", data: { stars: 3 } });
    });
    it("falls back to an older write's success when the newer one fails, not to before it", async () => {
        const { api } = rating();

        api.rate(3);
        await settle();
        api.rate(5);
        await settle();

        // The server stored 3 — its answer is not drawn, because 5 is next in line…
        httpCalls[0].resolve(summaryOf({ mine: 3, average: 3, count: 1 }));
        await flushPromises();
        expect(api.summary.value.mine).toBe(5);

        // …and when 5 fails, the stars go back to what the server holds: 3, not unrated.
        httpCalls[1].reject({ response: { status: 500 } });
        await flushPromises();
        expect(api.summary.value).toEqual({ mine: 3, average: 3, count: 1 });
    });

    it("treats a 422 — which useHttp resolves with nothing — as a failure", async () => {
        initial.value = summaryOf({ mine: 2, average: 2, count: 1 });
        const { api } = rating();

        api.rate(4);
        await settle();
        httpCalls[0].resolve(undefined);
        await flushPromises();

        expect(api.summary.value.mine).toBe(2);
        expect(toastMessages()).toContain(translate("components.rating.failed"));
    });

    it("remembers the answer in the history entry, so Back draws the stars just given", async () => {
        const first = rating();
        first.api.rate(4);
        await settle();
        httpCalls[0].resolve(summaryOf({ mine: 4, average: 4, count: 1 }));
        await flushPromises();
        first.unmount();

        expect(router.restore("rating:song:song-1")).toEqual({ mine: 4, average: 4, count: 1 });

        // Back: the page comes out of history with the prop it first arrived with.
        initial.value = summaryOf();
        const back = rating();
        expect(back.api.summary.value).toEqual({ mine: 4, average: 4, count: 1 });
    });

    it("remembers nothing while a navigation has moved the address bar ahead of the page", async () => {
        const { api } = rating();

        api.rate(4);
        await settle();
        // The next page's entry is pushed; Inertia has not swapped the page in yet.
        window.history.pushState({}, "", "/music/albums/elsewhere");
        httpCalls[0].resolve(summaryOf({ mine: 4, average: 4, count: 1 }));
        await flushPromises();

        expect(router.restore("rating:song:song-1")).toBeUndefined();
    });

    it("still draws the stars on Back when their answer landed in the middle of a navigation", async () => {
        const first = rating();
        first.api.rate(4);
        await settle();
        window.history.pushState({}, "", "/music/albums/elsewhere");
        httpCalls[0].resolve(summaryOf({ mine: 4, average: 4, count: 1 }));
        await flushPromises();
        first.unmount();

        // Back: the page arrives with the very summary it showed before the stars were given.
        initial.value = summaryOf();
        const back = rating();
        expect(back.api.summary.value).toEqual({ mine: 4, average: 4, count: 1 });
    });

    it("lets a fresh summary from a later visit win over the answer it kept", async () => {
        const first = rating();
        first.api.rate(4);
        await settle();
        httpCalls[0].resolve(summaryOf({ mine: 4, average: 4, count: 1 }));
        await flushPromises();
        first.unmount();

        // A forward visit, later: a new history entry, and another listener has rated since — this
        // summary is newer than anything the tab was told.
        enterNewHistoryEntry();
        initial.value = summaryOf({ mine: 4, average: 4.5, count: 2 });
        const later = rating();
        expect(later.api.summary.value).toEqual({ mine: 4, average: 4.5, count: 2 });
    });

    it("keeps one reader's answer away from the next reader in the same tab", async () => {
        setPage({ props: { auth: { user: { id: "user-a" } } } });
        const first = rating();
        first.api.rate(4);
        await settle();
        window.history.pushState({}, "", "/music/albums/elsewhere");
        httpCalls[0].resolve(summaryOf({ mine: 4, average: 4, count: 1 }));
        await flushPromises();
        first.unmount();

        // Signed out and in as somebody else: the persistent layout — and this module — lived on.
        setPage({ props: { auth: { user: { id: "user-b" } } } });
        initial.value = summaryOf();
        expect(rating().api.summary.value).toEqual(summaryOf());
    });

    it("still draws the stars on Back when their answer arrived after the component was gone", async () => {
        // Leaving the page is what sends a choice still waiting out its delay, so this is the
        // ordinary order of events for a reader who rates and moves straight on.
        const first = rating();
        first.api.rate(4);
        first.unmount();
        window.history.pushState({}, "", "/music/albums/elsewhere");
        httpCalls[0].resolve(summaryOf({ mine: 4, average: 4, count: 1 }));
        await flushPromises();

        // Back: the page arrives with the very summary it showed before the stars were given.
        window.history.replaceState({}, "", "/");
        initial.value = summaryOf();
        const back = rating();
        expect(back.api.summary.value).toEqual({ mine: 4, average: 4, count: 1 });
    });

    it("draws the stars on Back to a LISTING when they were given on the subject's own page", async () => {
        // The listing row shows the reader's stars alone; the album page they were changed on
        // showed a whole summary. Different shapes, different pages — and still the same stars.
        initial.value = ownRating(2);
        rating().unmount();

        enterNewHistoryEntry();
        initial.value = summaryOf({ mine: 2, average: 2.5, count: 2 });
        const detail = rating();
        detail.api.rate(4);
        await settle();
        httpCalls[0].resolve(summaryOf({ mine: 4, average: 3.5, count: 2 }));
        await flushPromises();
        detail.unmount();

        // Back to the listing's entry, which remembered nothing for this subject: the row comes
        // back with the stars it was first drawn with.
        enterNewHistoryEntry();
        initial.value = ownRating(2);
        expect(rating().api.summary.value.mine).toBe(4);
    });

    it("lets a later switch to a subject draw its fresh summary rather than an answer kept for it", async () => {
        // An answer for song-2, from a control since gone.
        id.value = "song-2";
        const earlier = rating();
        earlier.api.rate(3);
        await settle();
        httpCalls[0].resolve(summaryOf({ mine: 3, average: 3, count: 1 }));
        await flushPromises();
        earlier.unmount();

        // A reused component moves from song-1 onto song-2, whose prop is newer than that answer.
        enterNewHistoryEntry();
        id.value = "song-1";
        initial.value = summaryOf();
        const { api } = rating();
        id.value = "song-2";
        initial.value = summaryOf({ mine: 3, average: 4, count: 2 });
        await nextTick();

        expect(api.summary.value).toEqual({ mine: 3, average: 4, count: 2 });
    });

    it("neither draws nor remembers an answer that arrives after the component is gone", async () => {
        const { api, unmount } = rating();

        api.rate(3);
        unmount();
        httpCalls[0].resolve(summaryOf({ mine: 3, average: 3, count: 1 }));
        await flushPromises();

        expect(api.summary.value.mine).toBe(3);
        expect(router.restore("rating:song:song-1")).toBeUndefined();
    });

    describe("two controls for one subject", () => {
        /*
         * A DataTable draws every cell twice — the table, and the cards the other screen width
         * shows — so one row's stars are two mounted controls with only one of them visible.
         * Without following each other, the hidden one keeps the stars from before the reader
         * chose, and resizing across the breakpoint shows them.
         */

        it("follows the answer the other one drew", async () => {
            const shown = rating();
            const hidden = rating();

            shown.api.rate(4);
            await settle();
            httpCalls[0].resolve(summaryOf({ mine: 4, average: 4, count: 1 }));
            await flushPromises();

            expect(hidden.api.summary.value.mine).toBe(4);
            // One write: following an answer is not a choice of its own.
            expect(httpCalls).toHaveLength(1);
        });

        it("keeps its own waiting choice over the other one's answer", async () => {
            const first = rating();
            const second = rating();

            first.api.rate(2);
            await settle();
            // The second control is chosen on while the first's write is still travelling.
            second.api.rate(5);
            httpCalls[0].resolve(summaryOf({ mine: 2, average: 2, count: 1 }));
            await flushPromises();

            expect(second.api.summary.value.mine).toBe(5);
        });

        it("never lets a late answer replace a newer one from the other control", async () => {
            const first = rating();
            const second = rating();

            first.api.rate(2);
            await settle();
            second.api.rate(5);
            await settle();
            // The newer write answers first; the older one straggles in after it.
            httpCalls[1].resolve(summaryOf({ mine: 5, average: 5, count: 1 }));
            await flushPromises();
            httpCalls[0].resolve(summaryOf({ mine: 2, average: 2, count: 1 }));
            await flushPromises();

            expect(first.api.summary.value.mine).toBe(5);
            expect(second.api.summary.value.mine).toBe(5);
            // …and Back draws the newer one too.
            first.unmount();
            second.unmount();
            initial.value = summaryOf();
            expect(rating().api.summary.value.mine).toBe(5);
        });

        it("leaves a different subject's control alone", async () => {
            const song = rating();
            // Its own fixed id: the helper's `id` ref is shared, so a second `rating()` would
            // follow it back to song-1.
            let other!: UseRatingReturn;
            mountApp(
                defineComponent({
                    setup() {
                        other = useRating(
                            () => "song",
                            () => "song-2",
                            () => summaryOf()
                        );

                        return () => null;
                    }
                })
            );

            song.api.rate(3);
            await settle();
            httpCalls[0].resolve(summaryOf({ mine: 3, average: 3, count: 1 }));
            await flushPromises();

            expect(song.api.summary.value.mine).toBe(3);
            expect(other.summary.value.mine).toBeNull();
        });
    });
});
