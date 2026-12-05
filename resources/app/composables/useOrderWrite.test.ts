import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { effectScope } from "vue";
import { useOrderWrite } from "Composables/useOrderWrite";
import { resetInertia, routerCalls } from "Testing/inertia";

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/*
 * The write behind every reorder of a playlist and of the playlist listing. What it decides is
 * WHEN a PUT goes and WHAT it carries — the gestures that call it are covered beside their pages,
 * and whether the server stores the order is ReorderPlaylistTracksTest's business.
 *
 * Two promises, each with a failure that looks fine on screen: a burst of keystrokes must not
 * become a burst of PUTs, and a PUT must never overtake the one before it, because whichever
 * commits last is the order stored.
 */

/** The order the "list" currently shows; moves below replace it. */
let order: string[] = [];

/** How often the caller was told the writes have settled. */
let settledCount = 0;

/** Build the writer inside a scope, so a test can end it the way an unmount would. */
const writer = () => {
    const scope = effectScope();
    const handle = scope.run(() =>
        useOrderWrite({
            url: () => "/playlists/order",
            ids: () => [...order],
            onSettled: () => settledCount++
        })
    )!;

    return { ...handle, stop: () => scope.stop() };
};

/** The PUTs sent so far. */
const puts = () => routerCalls.filter(call => call.method === "put");

/** Answer the nth PUT, the way Inertia ends every visit — success or not. */
const answer = (index: number): void => {
    (puts()[index].options?.onFinish as () => void)();
};

describe("useOrderWrite", () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetInertia();
        order = ["a", "b", "c"];
        settledCount = 0;
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it("sends a lone move at once, so a reload straight after it finds it saved", () => {
        const { schedule } = writer();

        order = ["b", "a", "c"];
        schedule();

        expect(puts()).toHaveLength(1);
        expect(puts()[0]).toMatchObject({ url: "/playlists/order", data: { ids: ["b", "a", "c"] } });
    });

    it("sends a burst of keystrokes as one more write, carrying the order the keys stopped at", () => {
        const { schedule } = writer();

        order = ["b", "a", "c"];
        schedule();
        answer(0);
        order = ["b", "c", "a"];
        schedule();
        vi.advanceTimersByTime(100);
        order = ["c", "b", "a"];
        schedule();

        expect(puts()).toHaveLength(1);

        vi.advanceTimersByTime(399);
        expect(puts()).toHaveLength(1);

        vi.advanceTimersByTime(1);
        expect(puts()).toHaveLength(2);
        expect(puts()[1].data).toStrictEqual({ ids: ["c", "b", "a"] });
    });

    it("never has two writes in flight, and sends the latest order once the first is answered", () => {
        const { schedule } = writer();

        schedule();
        order = ["b", "a", "c"];
        schedule();
        vi.advanceTimersByTime(400);
        order = ["b", "c", "a"];
        schedule();
        vi.advanceTimersByTime(400);

        // The first PUT is still out, so nothing else has gone.
        expect(puts()).toHaveLength(1);

        answer(0);

        expect(puts()).toHaveLength(2);
        expect(puts()[1].data).toStrictEqual({ ids: ["b", "c", "a"] });
    });

    it("sends as an async visit, so it neither cancels a navigation nor is cancelled by one", () => {
        const { schedule } = writer();

        schedule();

        expect(puts()[0].options).toMatchObject({ async: true, preserveScroll: true, preserveState: true });
    });

    it("counts as pending from the move until the last write is answered, and says when it settles", () => {
        const { schedule, pending } = writer();

        expect(pending()).toBe(false);

        schedule();
        expect(pending()).toBe(true);

        order = ["b", "a", "c"];
        schedule();
        answer(0);
        // The second move is still held in the quiet window.
        expect(pending()).toBe(true);
        expect(settledCount).toBe(0);

        vi.advanceTimersByTime(400);
        answer(1);

        expect(pending()).toBe(false);
        expect(settledCount).toBe(1);
    });

    it("sends a held move when the page goes away inside the quiet window", () => {
        const { schedule, stop } = writer();

        schedule();
        answer(0);
        order = ["c", "b", "a"];
        schedule();

        stop();

        expect(puts()).toHaveLength(2);
        expect(puts()[1].data).toStrictEqual({ ids: ["c", "b", "a"] });
        // Nothing left on a timer to fire into a page that is gone.
        vi.advanceTimersByTime(1_000);
        expect(puts()).toHaveLength(2);
    });

    it("sends nothing on the way out when nothing was held", () => {
        const { schedule, stop } = writer();

        schedule();
        stop();
        vi.advanceTimersByTime(1_000);

        expect(puts()).toHaveLength(1);
    });
});
