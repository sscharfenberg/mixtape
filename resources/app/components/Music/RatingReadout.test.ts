import { flushPromises } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { defineComponent } from "vue";
import RatingReadout from "Components/Music/RatingReadout.vue";
import { RATING_WRITE_DELAY_MS, resetRatingAnswersForTests, useRating } from "Composables/useRating";
import { enterNewHistoryEntry, httpCalls, resetInertia } from "Testing/inertia";
import { iconNames, mountApp } from "Testing/mount";

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/*
 * The stars drawn read-only on a tile. Three things are this component's: as many glyphs lit as
 * were given (the same two glyphs StarRating draws, so the verdict looks the same everywhere),
 * ONE image to a screen reader, named with the whole verdict rather than five bare glyphs — and
 * on Back, the stars the reader has just given on the subject's own page rather than the ones
 * the tile's restored props still carry.
 */

/** Mount a readout for album-1. */
const readout = (stars: number | null) =>
    mountApp(RatingReadout, { props: { subject: "album", subjectId: "album-1", stars } });

describe("RatingReadout", () => {
    beforeEach(() => {
        resetInertia();
        resetRatingAnswersForTests();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it("lights as many of the five stars as were given", () => {
        expect(iconNames(readout(3))).toEqual(["star", "star", "star", "star_outline", "star_outline"]);
    });

    it("reads as one image named with the verdict", () => {
        // Pluralised by the catalogue, like StarRating's own star labels.
        const label = (stars: number) => readout(stars).get('[role="img"]').attributes("aria-label");

        expect(label(1)).toBe("Deine Bewertung: 1 Stern");
        expect(label(4)).toBe("Deine Bewertung: 4 Sterne");
    });

    it("draws nothing at all for a subject the reader has not rated", () => {
        expect(readout(null).find('[role="img"]').exists()).toBe(false);
    });

    describe("on the way back from the subject's own page", () => {
        /** Rate album-1 four stars on its own page, from a summary of two. */
        const rateOnItsPage = async (): Promise<void> => {
            vi.useFakeTimers();
            enterNewHistoryEntry();
            const page = mountApp(
                defineComponent({
                    setup() {
                        const { rate } = useRating(
                            () => "album",
                            () => "album-1",
                            () => ({ mine: 2, average: 2.5, count: 2 })
                        );
                        rate(4);

                        return () => null;
                    }
                })
            );
            vi.advanceTimersByTime(RATING_WRITE_DELAY_MS);
            await flushPromises();
            httpCalls[0].resolve({ mine: 4, average: 3.5, count: 2 });
            await flushPromises();
            page.unmount();
        };

        it("draws the stars just given, not the ones the tile's props were restored with", async () => {
            readout(2).unmount();
            await rateOnItsPage();

            expect(iconNames(readout(2)).filter(name => name === "star")).toHaveLength(4);
        });

        it("draws a tile that had no stars once the reader has given some", async () => {
            readout(null).unmount();
            await rateOnItsPage();

            expect(readout(null).find('[role="img"]').exists()).toBe(true);
        });

        it("lets a later visit's own stars win over the answer it kept", async () => {
            readout(2).unmount();
            await rateOnItsPage();

            // Rated again since, somewhere this tab never heard about.
            expect(iconNames(readout(5)).filter(name => name === "star")).toHaveLength(5);
        });
    });
});
