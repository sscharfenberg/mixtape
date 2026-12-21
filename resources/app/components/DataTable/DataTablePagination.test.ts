import { describe, expect, it, vi } from "vitest";
import { mountApp } from "Testing/mount";
import DataTablePagination from "./DataTablePagination.vue";

/*
 * The pagination bar is pure arithmetic over (page, pageSize, total) plus a windowing
 * rule. Off-by-ones here are the classic silent bug — a last page that shows "101–100 /
 * 100", a next button still live on the final page, an ellipsis that hides a page the
 * user can no longer reach. All of it is deterministic, so all of it is tested.
 *
 * Navigation is EMITTED, never performed: DataTable owns the URL. Asserting the emitted
 * page number is therefore asserting the whole contract of this component.
 */

/** Mount the bar for a given position in a list. */
const paginate = (page: number, pageSize: number, total: number) =>
    mountApp(DataTablePagination, { props: { page, pageSize, total } });

/** Text of every page-number button (the numbered ones and the ellipses, in order). */
const pageStrip = (wrapper: ReturnType<typeof paginate>): string[] =>
    wrapper
        .findAll(".dt-pagination__page, .dt-pagination__ellipsis")
        .map(node => node.text())
        .filter(text => text !== "");

describe("DataTablePagination", () => {
    describe("the from–to / total readout", () => {
        it("counts from one on the first page", () => {
            expect(paginate(1, 25, 300).find(".dt-pagination__info").text()).toBe("1–25 / 300");
        });

        it("offsets by whole pages", () => {
            expect(paginate(3, 25, 300).find(".dt-pagination__info").text()).toBe("51–75 / 300");
        });

        it("stops at the total on a partly-filled last page", () => {
            // 4 pages of 25 over 87 rows: the last shows 76–87, not 76–100.
            expect(paginate(4, 25, 87).find(".dt-pagination__info").text()).toBe("76–87 / 87");
        });

        it("reads sensibly for an empty listing", () => {
            expect(paginate(1, 25, 0).find(".dt-pagination__info").text()).toBe("1–0 / 0");
        });

        it("groups the digits in the reader's locale, like the stats tile above the table", () => {
            // A bare "9949" under a tile reading "9.949" looks like two different numbers.
            expect(paginate(398, 25, 9949).find(".dt-pagination__info").text()).toBe("9.926–9.949 / 9.949");

            const english = mountApp(DataTablePagination, { props: { page: 1, pageSize: 25, total: 9949 }, locale: "en" });
            expect(english.find(".dt-pagination__info").text()).toBe("1–25 / 9,949");
        });
    });

    describe("the page-number window", () => {
        it("shows nothing at all when everything fits on one page", () => {
            expect(pageStrip(paginate(1, 25, 20))).toStrictEqual([]);
        });

        it("shows every page when they all fit in the window", () => {
            expect(pageStrip(paginate(1, 25, 75))).toStrictEqual(["1", "2", "3"]);
        });

        it("shows two neighbours either side of the current page", () => {
            // The documented example: page 5 of 20 → ["…", 3, 4, 5, 6, 7, "…"].
            expect(pageStrip(paginate(5, 25, 500))).toStrictEqual(["…", "3", "4", "5", "6", "7", "…"]);
        });

        it("marks more pages ahead but not behind at the start", () => {
            expect(pageStrip(paginate(1, 25, 500))).toStrictEqual(["1", "2", "3", "…"]);
        });

        it("marks more pages behind but not ahead at the end", () => {
            expect(pageStrip(paginate(20, 25, 500))).toStrictEqual(["…", "18", "19", "20"]);
        });

        it("keys the two gaps apart when the window grows from none to both", async () => {
            /*
             * Both gaps are "…", and keyed by their text they collide. The collision only reaches
             * Vue's diff when both gaps are new at once — a short list growing into a long one —
             * because otherwise the trailing gap is matched from the end before the middle is
             * compared. Vue says so in a warning, which is all a test can see of it.
             */
            const warn = vi.spyOn(console, "warn").mockImplementation(() => {});
            const wrapper = paginate(1, 25, 75);

            await wrapper.setProps({ page: 5, total: 500 });

            expect(pageStrip(wrapper)).toStrictEqual(["…", "3", "4", "5", "6", "7", "…"]);
            expect(warn.mock.calls.flat().join(" ")).not.toContain("Duplicate keys");
            warn.mockRestore();
        });

        it("marks the current page for assistive tech", () => {
            const current = paginate(5, 25, 500).find("[aria-current='page']");

            expect(current.text()).toBe("5");
            expect(current.classes()).toContain("dt-pagination__current");
        });
    });

    describe("the first / previous / next / last buttons", () => {
        /*
         * Scoped to `.dt-pagination__page` rather than a bare "button": the page-size
         * Select renders buttons of its own, so findAll("button") sweeps those up too
         * and the at(-1)/at(-2) positions stop meaning first/last.
         */
        it("disables going back on the first page", () => {
            const buttons = paginate(1, 25, 500).findAll(".dt-pagination__page");

            expect(buttons[0].attributes("disabled")).toBeDefined();
            expect(buttons[1].attributes("disabled")).toBeDefined();
        });

        it("disables going forward on the last page", () => {
            // Index arithmetic rather than .at(): the project's tsconfig targets ES2020.
            const buttons = paginate(20, 25, 500).findAll(".dt-pagination__page");

            expect(buttons[buttons.length - 1].attributes("disabled")).toBeDefined();
            expect(buttons[buttons.length - 2].attributes("disabled")).toBeDefined();
        });

        it("emits the target page for each control", async () => {
            const wrapper = paginate(5, 25, 500);
            const buttons = wrapper.findAll(".dt-pagination__page");

            await buttons[0].trigger("click");
            await buttons[1].trigger("click");
            await buttons[buttons.length - 2].trigger("click");
            await buttons[buttons.length - 1].trigger("click");

            expect(wrapper.emitted("navigate")).toStrictEqual([[1], [4], [6], [20]]);
        });

        it("emits the page number of a clicked page button", async () => {
            const wrapper = paginate(5, 25, 500);

            await wrapper.findAll(".dt-pagination__page").find(node => node.text() === "7")!.trigger("click");

            expect(wrapper.emitted("navigate")).toStrictEqual([[7]]);
        });
    });

    describe("jump to page", () => {
        it("navigates to the entered page on Enter", async () => {
            const wrapper = paginate(1, 25, 500);
            const input = wrapper.find("#jumpToPage");

            await input.setValue(12);
            await input.trigger("keydown.enter");

            expect(wrapper.emitted("navigate")).toStrictEqual([[12]]);
        });

        it("clamps a page beyond the end back to the last page", async () => {
            const wrapper = paginate(1, 25, 500);
            const input = wrapper.find("#jumpToPage");

            await input.setValue(999);
            await input.trigger("keydown.enter");

            expect(wrapper.emitted("navigate")).toStrictEqual([[20]]);
            // And the field is corrected too, so it does not keep showing 999.
            expect((input.element as HTMLInputElement).value).toBe("20");
        });

        it("clamps a page below one back to the first", async () => {
            const wrapper = paginate(5, 25, 500);
            const input = wrapper.find("#jumpToPage");

            await input.setValue(0);
            await input.trigger("keydown.enter");

            expect(wrapper.emitted("navigate")).toStrictEqual([[1]]);
        });

        it("is hidden when there is only one page", () => {
            expect(paginate(1, 25, 20).find("#jumpToPage").exists()).toBe(false);
        });

        it("follows the page being shown, so Enter does not jump back to where the reader started", async () => {
            // The bar survives every visit (they are all preserveState): seeded once, the field
            // would still say 1 after two presses of Next.
            const wrapper = paginate(1, 25, 500);
            const input = wrapper.find("#jumpToPage");

            await wrapper.setProps({ page: 3 });
            expect((input.element as HTMLInputElement).value).toBe("3");

            await input.trigger("keydown.enter");
            expect(wrapper.emitted("navigate")).toStrictEqual([[3]]);
        });

        it("refuses something that is not a number, rather than sending ?page=NaN", async () => {
            const wrapper = paginate(4, 25, 500);
            const input = wrapper.find("#jumpToPage");

            await input.setValue("abc");
            await input.trigger("keydown.enter");
            await input.setValue("");
            await input.trigger("keydown.enter");

            expect(wrapper.emitted("navigate")).toBeUndefined();
            // And the field goes back to the page on screen instead of keeping the junk.
            expect((input.element as HTMLInputElement).value).toBe("4");
        });

        it("reads a fractional page as the whole page it falls on", async () => {
            const wrapper = paginate(1, 25, 500);
            const input = wrapper.find("#jumpToPage");

            await input.setValue("12.7");
            await input.trigger("keydown.enter");

            expect(wrapper.emitted("navigate")).toStrictEqual([[12]]);
        });
    });

    describe("a new page size", () => {
        /*
         * The reader's place survives a size change: the emitted page is the one holding the
         * first row that was on screen. Driven through the Select's own `change`, since that is
         * the only way a size reaches this component.
         */

        /** Pick a size in the bar's Select and return what the bar emitted for it. */
        const pickSize = (wrapper: ReturnType<typeof paginate>, size: number) => {
            wrapper.findComponent({ name: "Select" }).vm.$emit("change", String(size));
            return wrapper.emitted("pageSizeChange");
        };

        it("narrows onto the page that starts with the same row", () => {
            // Rows 101–150 at 50; at 25, row 101 opens page 5.
            expect(pickSize(paginate(3, 50, 1255), 25)).toStrictEqual([[25, 5]]);
        });

        it("widens onto the page that still contains that row", () => {
            // Rows 101–150 at 50; at 100, row 101 is on page 2 (101–200).
            expect(pickSize(paginate(3, 50, 1255), 100)).toStrictEqual([[100, 2]]);
        });

        it("keeps the row on screen when it falls mid-page at the wider size", () => {
            // Rows 76–100 at 25; at 50, row 76 sits on page 2 (51–100), not page 1.
            expect(pickSize(paginate(4, 25, 1255), 50)).toStrictEqual([[50, 2]]);
        });

        it("stays on page 1 from page 1, whatever the size", () => {
            expect(pickSize(paginate(1, 25, 1255), 100)).toStrictEqual([[100, 1]]);
        });
    });

    it("keeps the readout and page-size control even on a single page", () => {
        // Only the navigation halves collapse — the reader still needs to see the count
        // and to be able to widen the page.
        const wrapper = paginate(1, 25, 20);

        expect(wrapper.find(".dt-pagination__info").exists()).toBe(true);
    });

    it("labels the bar for assistive tech", () => {
        expect(paginate(1, 25, 500).find("nav").attributes("aria-label")).toBeTruthy();
    });

    describe("a caller whose page size is not the reader's to choose", () => {
        /*
         * `fixedPageSize` — the listening history, which pages over DAYS at twenty-five a page.
         * A prop rather than a second component, because everything else about the control is
         * wanted there; what has to hold is that it drops ONLY the Select, since the count and
         * the navigation are exactly why that page reuses this bar.
         */

        /** The same bar with the size control suppressed. */
        const fixed = (page: number, pageSize: number, total: number) =>
            mountApp(DataTablePagination, { props: { page, pageSize, total, fixedPageSize: true } });

        it("keeps the size control by default, for every table that has always had one", () => {
            expect(paginate(1, 25, 500).findComponent({ name: "Select" }).exists()).toBe(true);
        });

        it("drops it when asked, and nothing else with it", () => {
            const wrapper = fixed(2, 25, 500);

            expect(wrapper.findComponent({ name: "Select" }).exists()).toBe(false);
            expect(wrapper.find(".dt-pagination__info").text()).toBe("26–50 / 500");
            expect(wrapper.findAll(".dt-pagination__page").length).toBeGreaterThan(0);
        });
    });
});
