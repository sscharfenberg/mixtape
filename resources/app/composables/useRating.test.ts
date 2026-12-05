import { flushPromises } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { defineComponent, nextTick, ref } from "vue";
import type { UseRatingReturn } from "Composables/useRating";
import { RATING_WRITE_DELAY_MS, useRating } from "Composables/useRating";
import { resetToastsForTests, useToast } from "Composables/useToast";
import { httpCalls, resetInertia, router } from "Testing/inertia";
import { mountApp, translate } from "Testing/mount";
import type { RatingSubject, RatingSummary } from "Types/ratings";

/*
 * The state behind every star control: what is drawn while the reader chooses, what is written,
 * and what wins when answers and props arrive out of order.
 *
 * None of it is visible from PHP — the server sees one request at a time and answers it — so this
 * is the layer that can say the sweep of an arrow key is ONE write, that a slow answer cannot
 * paint over a newer choice, and that a DataTable re-sending the same prop does not throw away a
 * choice still waiting to be written.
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

    it("drops an answer to an older write than the latest", async () => {
        const { api } = rating();

        api.rate(2);
        await settle();
        api.rate(5);
        await settle();

        httpCalls[1].resolve(summaryOf({ mine: 5, average: 5, count: 1 }));
        await flushPromises();
        // The first write's answer lands last, and must not paint "2" over the reader's "5".
        httpCalls[0].resolve(summaryOf({ mine: 2, average: 2, count: 1 }));
        await flushPromises();

        expect(api.summary.value.mine).toBe(5);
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

        // The server stored 3 — its answer is not drawn, because 5 is already on the way…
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

    it("neither draws nor remembers an answer that arrives after the component is gone", async () => {
        const { api, unmount } = rating();

        api.rate(3);
        unmount();
        httpCalls[0].resolve(summaryOf({ mine: 3, average: 3, count: 1 }));
        await flushPromises();

        expect(api.summary.value.mine).toBe(3);
        expect(router.restore("rating:song:song-1")).toBeUndefined();
    });
});
