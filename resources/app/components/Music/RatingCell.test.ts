import { flushPromises } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { defineComponent, h } from "vue";
import { isRowNavigation } from "Components/DataTable/rowNavigation";
import RatingCell from "Components/Music/RatingCell.vue";
import { RATING_WRITE_DELAY_MS, resetRatingAnswersForTests } from "Composables/useRating";
import { httpCalls, resetInertia } from "Testing/inertia";
import { mountApp } from "Testing/mount";

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/*
 * A listing row's own stars. What is this component's rather than useRating's or StarRating's:
 * that the row's one number becomes the control's choice, that the group is named after the ROW
 * (fifty groups called "Deine Bewertung" are fifty identical stops for a screen reader), that a
 * choice is written for the row's own subject — and that a click inside the cell is never one
 * the row's guard takes for "open the song", while still reaching the row like any click.
 */

/** Mount a cell for "Paranoid Android" inside a parent that records the clicks it hears. */
const cell = (rating: number | null, rowClick: (event: MouseEvent) => void = () => undefined) =>
    mountApp(
        defineComponent({
            setup: () => () =>
                h("div", { onClick: rowClick }, [
                    h(RatingCell, { subject: "song", subjectId: "song-1", name: "Paranoid Android", rating })
                ])
        })
    );

describe("RatingCell", () => {
    beforeEach(() => {
        vi.useFakeTimers();
        resetInertia();
        resetRatingAnswersForTests();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it("draws the row's stars as the chosen one, in a group named after the row", () => {
        const wrapper = cell(3);

        expect(wrapper.get('[role="radiogroup"]').attributes("aria-label")).toBe(
            "Deine Bewertung von „Paranoid Android“"
        );
        expect(wrapper.findAll('[role="radio"]').map(radio => radio.attributes("aria-checked"))).toEqual([
            "false",
            "false",
            "true",
            "false",
            "false"
        ]);
    });

    it("writes a choice for the row's own subject", async () => {
        const wrapper = cell(null);

        await wrapper.findAll('[role="radio"]')[3].trigger("click");
        vi.advanceTimersByTime(RATING_WRITE_DELAY_MS);
        await flushPromises();

        expect(httpCalls).toHaveLength(1);
        expect(httpCalls[0]).toMatchObject({ method: "put", url: "/ratings/song/song-1", data: { stars: 4 } });
    });

    it("is never row navigation, so a near miss does not open the song", async () => {
        const navigations: boolean[] = [];
        const wrapper = cell(2, (event: MouseEvent) => navigations.push(isRowNavigation(event)));

        await wrapper.get(".rating-cell").trigger("click");
        await wrapper.findAll('[role="radio"]')[0].trigger("click");

        // Both clicks reach the row — nothing above it is kept from hearing them — and the
        // row's guard stands down for both.
        expect(navigations).toEqual([false, false]);
    });
});
