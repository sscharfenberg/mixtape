import { describe, expect, it } from "vitest";
import { mountApp } from "Testing/mount";
import FormLegend from "./FormLegend.vue";

/*
 * The legend's own choices: an item renders only when its slot has content, and the box is
 * see-through unless a caller asks for an opaque one (a legend over something that would
 * otherwise shine through, such as a neon button's halo).
 */

/** Mount a two-item legend with only the first slot filled. */
const legend = (props: Record<string, unknown> = {}) =>
    mountApp(FormLegend, {
        props: { items: [{ slot: "first", icon: "info" }, { slot: "second", icon: "warning" }], ...props },
        slots: { first: "Erste Zeile" }
    });

describe("FormLegend", () => {
    it("draws an item only for a slot that has content", () => {
        const items = legend().findAll("li");

        expect(items.map(item => item.text())).toStrictEqual(["Erste Zeile"]);
    });

    it("is see-through by default", () => {
        expect(legend().classes()).not.toContain("form-legend--opaque");
    });

    it("is opaque when asked to have no transparency", () => {
        expect(legend({ hasTransparency: false }).classes()).toContain("form-legend--opaque");
    });
});
