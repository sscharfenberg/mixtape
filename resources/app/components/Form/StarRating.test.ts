import { describe, expect, it } from "vitest";
import StarRating from "Components/Form/StarRating.vue";
import { mountApp, translate } from "Testing/mount";

/*
 * The star control's own behaviour: a radio group's semantics and keyboard contract, the preview
 * under the pointer, and the clear button that exists only when there is something to clear.
 *
 * Saving is not this component's — it reports a choice and draws what it is given (useRating
 * owns the write), so every test here reads the emitted events and the DOM, nothing else.
 */

/** Mount the control with `modelValue` chosen, for a subject called "Luciferian Towers". */
const stars = (modelValue: number | null, attachTo?: HTMLElement) =>
    mountApp(StarRating, {
        props: { modelValue, label: "Deine Bewertung", name: "Luciferian Towers" },
        attachTo
    });

/** The five star buttons, in order. */
const radios = (wrapper: ReturnType<typeof stars>) => wrapper.findAll('[role="radio"]');

describe("StarRating", () => {
    it("is one labelled radio group of five, with the chosen star checked", () => {
        const wrapper = stars(3);

        expect(wrapper.get('[role="radiogroup"]').attributes("aria-label")).toBe("Deine Bewertung");
        expect(radios(wrapper)).toHaveLength(5);
        expect(radios(wrapper).map(radio => radio.attributes("aria-checked"))).toEqual([
            "false",
            "false",
            "true",
            "false",
            "false"
        ]);
        // Each star says how many it stands for, pluralised by the catalogue.
        expect(radios(wrapper)[0].attributes("aria-label")).toBe("1 Stern");
        expect(radios(wrapper)[4].attributes("aria-label")).toBe("5 Sterne");
    });

    it("lights every star up to the choice", () => {
        const wrapper = stars(2);

        expect(radios(wrapper).map(radio => radio.classes("star-rating__star--lit"))).toEqual([
            true,
            true,
            false,
            false,
            false
        ]);
    });

    it("offers ONE tab stop — the chosen star, or the first when there is none", () => {
        expect(radios(stars(4)).map(radio => radio.attributes("tabindex"))).toEqual(["-1", "-1", "-1", "0", "-1"]);
        expect(radios(stars(null)).map(radio => radio.attributes("tabindex"))).toEqual(["0", "-1", "-1", "-1", "-1"]);
    });

    it("reports a pressed star, and a press on the chosen one is not a second choice", async () => {
        const wrapper = stars(3);

        await radios(wrapper)[4].trigger("click");
        await radios(wrapper)[2].trigger("click");

        expect(wrapper.emitted("update:modelValue")).toEqual([[5]]);
    });

    it("moves and chooses with the arrows, jumps with Home / End, and stops at the ends", async () => {
        const wrapper = stars(3, document.body);

        await radios(wrapper)[2].trigger("keydown", { key: "ArrowRight" });
        expect(document.activeElement).toBe(radios(wrapper)[3].element);
        await radios(wrapper)[2].trigger("keydown", { key: "ArrowLeft" });
        await radios(wrapper)[2].trigger("keydown", { key: "Home" });
        await radios(wrapper)[2].trigger("keydown", { key: "End" });
        // Past the last star is still the last star — the chosen one, so nothing is reported.
        await wrapper.setProps({ modelValue: 5 });
        await radios(wrapper)[4].trigger("keydown", { key: "ArrowRight" });

        expect(wrapper.emitted("update:modelValue")).toEqual([[4], [2], [1], [5]]);
    });

    it("leaves every other key alone", async () => {
        const wrapper = stars(3);

        await radios(wrapper)[2].trigger("keydown", { key: "Tab" });

        expect(wrapper.emitted("update:modelValue")).toBeUndefined();
    });

    it("previews the stars under the pointer and goes back when it leaves", async () => {
        const wrapper = stars(1);
        const lit = () => radios(wrapper).filter(radio => radio.classes("star-rating__star--lit")).length;

        await radios(wrapper)[3].trigger("mouseenter");
        expect(lit()).toBe(4);

        await wrapper.get('[role="radiogroup"]').trigger("mouseleave");
        expect(lit()).toBe(1);
    });

    it("draws the clear button only when there are stars to take back, named for the subject", async () => {
        expect(stars(null).find(".star-rating__clear").exists()).toBe(false);

        const wrapper = stars(2);
        const clear = wrapper.get(".star-rating__clear");
        expect(clear.attributes("aria-label")).toBe(
            translate("components.rating.clearNamed").replace("{name}", "Luciferian Towers")
        );

        await clear.trigger("click");
        expect(wrapper.emitted("clear")).toHaveLength(1);
    });

    it("hands focus to the first star when the clear button takes itself away", async () => {
        const wrapper = stars(4, document.body);
        const clear = wrapper.get(".star-rating__clear");
        (clear.element as HTMLButtonElement).focus();

        await clear.trigger("click");
        // The parent takes the stars back, and the button goes with them.
        await wrapper.setProps({ modelValue: null });

        expect(wrapper.find(".star-rating__clear").exists()).toBe(false);
        // The first star is the group's tab stop once nothing is chosen — not <body>.
        expect(document.activeElement).toBe(radios(wrapper)[0].element);
        wrapper.unmount();
    });
});
