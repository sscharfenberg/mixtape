import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";
import { mountApp } from "Testing/mount";
import DataTableToolbar from "./DataTableToolbar.vue";

/*
 * The search field is the reader's, and every search it sends comes straight back as the `search`
 * prop. Written into the field, that echo undoes the reader in two ways, both silent in a demo and
 * both obvious to anyone who types at an ordinary speed:
 *
 *   - IN FLIGHT. Letters typed while the request for the first few is still out are replaced
 *     by the older query when its answer lands, and the watcher then sends that old query
 *     again, so the new letters never reach the server at all.
 *   - TRIMMED. Laravel's TrimStrings hands "black " back as "black", so the space just typed
 *     vanishes and the next word runs into the last: "blacksabbath".
 *
 * What still has to work is the reason the prop is watched at all: a change the toolbar did NOT
 * make (Back / Forward) is written into the field — and is not sent back, because it is already
 * what the server is showing.
 *
 * The prop is driven with `setProps`, exactly as DataTable passes the server's `response.search`.
 */

/** The debounce the toolbar waits out before it sends a search. */
const DEBOUNCE = 600;

/** Mount the toolbar over a server-side query, as DataTable does. */
const toolbar = (search: string | null = null) => mountApp(DataTableToolbar, { props: { search, selectedCount: 0 } });

/** The search input's current text. */
const field = (wrapper: ReturnType<typeof toolbar>): string =>
    (wrapper.find("input").element as HTMLInputElement).value;

/** Type into the field and let the debounce run out, as a reader pausing would. */
const typeAndWait = async (wrapper: ReturnType<typeof toolbar>, text: string): Promise<void> => {
    await wrapper.find("input").setValue(text);
    vi.advanceTimersByTime(DEBOUNCE);
};

/** The server answering a search: the prop changes, Vue re-renders. */
const answer = async (wrapper: ReturnType<typeof toolbar>, search: string | null): Promise<void> => {
    await wrapper.setProps({ search });
    await nextTick();
};

describe("DataTableToolbar", () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it("sends what was typed once the reader pauses, not on every keystroke", async () => {
        const wrapper = toolbar();

        await wrapper.find("input").setValue("bl");
        await wrapper.find("input").setValue("black");
        expect(wrapper.emitted("search")).toBeUndefined();

        vi.advanceTimersByTime(DEBOUNCE);
        expect(wrapper.emitted("search")).toStrictEqual([["black"]]);
    });

    it("keeps what was typed while a search was in flight, and sends it", async () => {
        const wrapper = toolbar();

        await typeAndWait(wrapper, "bla");
        // Still typing when the answer to "bla" lands.
        await wrapper.find("input").setValue("black");
        await answer(wrapper, "bla");

        expect(field(wrapper)).toBe("black");

        vi.advanceTimersByTime(DEBOUNCE);
        // The new letters reach the server, and the old query is not sent a second time.
        expect(wrapper.emitted("search")).toStrictEqual([["bla"], ["black"]]);
    });

    it("keeps a trailing space the server trimmed off, so the next word does not run into the last", async () => {
        const wrapper = toolbar();

        await typeAndWait(wrapper, "black ");
        await answer(wrapper, "black");

        expect(field(wrapper)).toBe("black ");

        await typeAndWait(wrapper, "black sabbath");
        expect(wrapper.emitted("search")).toStrictEqual([["black "], ["black sabbath"]]);
    });

    it("treats an all-blank query coming back empty as its own answer", async () => {
        // TrimStrings and ConvertEmptyStringsToNull turn "  " into null on the way through. Starts
        // from a real query, or null → null would never reach the watcher and prove nothing.
        const wrapper = toolbar("black");

        await typeAndWait(wrapper, "  ");
        await answer(wrapper, null);

        expect(field(wrapper)).toBe("  ");
    });

    it("writes in a change it did not make — Back or Forward — without sending it back", async () => {
        const wrapper = toolbar("black");

        await answer(wrapper, "rock");
        expect(field(wrapper)).toBe("rock");

        vi.advanceTimersByTime(DEBOUNCE);
        // Sending it would reset the table to page one and push a history entry over the one
        // Back just restored.
        expect(wrapper.emitted("search")).toBeUndefined();
    });

    it("lets an outside change win over a search the reader had not finished typing", async () => {
        const wrapper = toolbar("black");

        await wrapper.find("input").setValue("blackx");
        await answer(wrapper, "rock");
        vi.advanceTimersByTime(DEBOUNCE);

        expect(field(wrapper)).toBe("rock");
        expect(wrapper.emitted("search")).toBeUndefined();
    });

    it("writes in a later return to its own query, once that query's answer has been spent", async () => {
        // Search "rock", Back to "black", Forward to "rock" again: the third is an outside change
        // even though it matches what this toolbar once sent.
        const wrapper = toolbar("black");

        await typeAndWait(wrapper, "rock");
        await answer(wrapper, "rock");
        await answer(wrapper, "black");
        expect(field(wrapper)).toBe("black");

        await answer(wrapper, "rock");
        expect(field(wrapper)).toBe("rock");
    });

    it("still sends typing that follows an outside change", async () => {
        const wrapper = toolbar("black");

        await answer(wrapper, "rock");
        await typeAndWait(wrapper, "rocks");

        expect(wrapper.emitted("search")).toStrictEqual([["rocks"]]);
    });
});
