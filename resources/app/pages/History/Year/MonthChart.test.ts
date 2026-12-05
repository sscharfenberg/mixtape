import { describe, expect, it } from "vitest";
import { mountApp } from "Testing/mount";
import type { ListeningMonth } from "Types/listeningYear";
import MonthChart from "./MonthChart.vue";

/*
 * The year page's twelve columns.
 *
 * The months themselves — twelve of them, zeros for a quiet one — are the server's and pinned by
 * tests/Feature/History/ListeningYearTest.php. What is the chart's own:
 *
 *   - A COLUMN MEASURES TIME, NOT LISTENS, so a month of long chapters is not dwarfed by a month
 *     of short songs.
 *   - ONE DIRECT LABEL, on the peak, the earlier month on a tie, none for a silent year — and
 *     pinned inwards at either end of the year (whether it then FITS is layout: Playwright's).
 *   - A MONTH WITH ANY LISTENING IS VISIBLE, and one with none is not drawn at all.
 *   - EVERY COLUMN CARRIES ITS WHOLE SENTENCE as its accessible name, in the reader's locale,
 *     and the axis words stay out of the accessibility tree because the name already says them.
 *
 * What it LOOKS like — the thin columns, the hairline, the narrow axis on a phone — is layout,
 * which happy-dom does not do; the Playwright spec and a screenshot are where that is checked.
 */

/** Twelve silent months with `filled` laid over them, by month number. */
const year = (filled: Record<number, Partial<ListeningMonth>> = {}): ListeningMonth[] =>
    Array.from({ length: 12 }, (_, index) => ({
        month: index + 1,
        plays: 0,
        seconds: 0,
        ...filled[index + 1]
    }));

/** Mount the chart over `months`. */
const chart = (months: ListeningMonth[]) => mountApp(MonthChart, { props: { months } });

/** The inline height a month's column was given. */
const heightOf = (wrapper: ReturnType<typeof chart>, month: number): string =>
    (wrapper.findAll(".month-chart__bar")[month - 1].element as HTMLElement).style.blockSize;

describe("MonthChart", () => {
    it("names every column with its month's whole reading, in the reader's locale", () => {
        const wrapper = chart(year({ 3: { plays: 1234, seconds: 42 * 3600 } }));
        const columns = wrapper.findAll(".month-chart__month");

        expect(columns).toHaveLength(12);
        expect(columns[2].attributes("aria-label")).toBe("März: 42 Std., 1.234 Titel gehört");
        // A silent month still has a column and a name: the year has twelve months whatever happened.
        expect(columns[0].attributes("aria-label")).toBe("Januar: 0 Min., 0 Titel gehört");
        expect(columns[2].attributes("tabindex")).toBe("0");
        // The axis is the visual half of a name the column already carries.
        expect(wrapper.find(".month-chart__axis").attributes("aria-hidden")).toBe("true");
        expect(wrapper.find(".month-chart__plot").attributes("aria-label")).toBe(
            "Hörzeit pro Monat, Januar bis Dezember"
        );
    });

    it("sizes a column by listening TIME, not by how many listens it held", () => {
        // February: two hundred short songs. March: four long chapters, twice the time.
        const wrapper = chart(year({ 2: { plays: 200, seconds: 10 * 3600 }, 3: { plays: 4, seconds: 20 * 3600 } }));

        expect(heightOf(wrapper, 3)).toContain("100.00%");
        expect(heightOf(wrapper, 2)).toContain("50.00%");
    });

    it("keeps a month with any listening visible, and draws a month with none as nothing", () => {
        const wrapper = chart(year({ 1: { plays: 1, seconds: 120 }, 2: { plays: 900, seconds: 300 * 3600 } }));

        // Two minutes beside three hundred hours would round to nothing; the floor keeps it a sliver.
        expect(heightOf(wrapper, 1)).toMatch(/^max\(var\(--bar-min-height\), 0\.0\d%\)$/);
        expect(heightOf(wrapper, 4)).toMatch(/^0(px)?$/);
    });

    it("labels the peak month alone, the earlier one on a tie", () => {
        const wrapper = chart(
            year({ 4: { plays: 10, seconds: 7200 }, 9: { plays: 30, seconds: 7200 }, 6: { plays: 5, seconds: 600 } })
        );
        const peaks = wrapper.findAll(".month-chart__peak");

        expect(peaks).toHaveLength(1);
        expect(wrapper.findAll(".month-chart__month")[3].find(".month-chart__peak").text()).toBe("2 Std.");
    });

    it("pins the peak's figure inwards at the chart's two ends, so it cannot stick out past them", () => {
        const peakClass = (month: number): string =>
            chart(year({ [month]: { plays: 1, seconds: 3600 } }))
                .find(".month-chart__peak")
                .classes()
                .join(" ");

        expect(peakClass(1)).toContain("month-chart__peak--start");
        expect(peakClass(2)).toContain("month-chart__peak--start");
        expect(peakClass(6)).toContain("month-chart__peak--center");
        expect(peakClass(11)).toContain("month-chart__peak--end");
        expect(peakClass(12)).toContain("month-chart__peak--end");
    });

    it("labels nothing in a silent year", () => {
        const wrapper = chart(year());

        expect(wrapper.findAll(".month-chart__peak")).toHaveLength(0);
        expect(heightOf(wrapper, 6)).toMatch(/^0(px)?$/);
    });
});
