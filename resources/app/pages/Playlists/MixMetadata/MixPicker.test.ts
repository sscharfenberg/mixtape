import { describe, expect, it } from "vitest";
import { nextTick, ref } from "vue";
import Select from "Components/Form/Select/Select.vue";
import { mountApp } from "Testing/mount";
import MixPicker from "./MixPicker.vue";

/*
 * One of the mix form's list rules: chosen names as chips over a select that adds one more.
 *
 * WHAT IS WORTH TESTING HERE is what reaches the form, because Inertia's <Form> serialises the
 * DOM at submit and the Select is not a form control — the chosen ids exist for the server only
 * as hidden inputs this component writes. The validation of what arrives (uuid, distinct, exists,
 * at most fifty) is pinned in tests/Feature/Mixes/MixPagesTest.php.
 *
 * The Select is driven through its own `change` event rather than through its listbox: what is
 * under test is what MixPicker does with a pick, and Select's UI has tests of its own.
 */

/** Three genres to choose from. */
const options = [
    { id: "g1", name: "Metal" },
    { id: "g2", name: "Doom" },
    { id: "g3", name: "Sludge" }
];

/**
 * Mount the picker over a model the test can read back, the way the page binds it.
 *
 * @param initial  the ids already chosen
 * @param max      the most the rule may name
 * @param onChange called on each `change` the picker emits
 */
const picker = (initial: string[] = [], max = 50, onChange?: () => void) => {
    const model = ref<string[]>(initial);
    const wrapper = mountApp(MixPicker, {
        props: {
            name: "rules[genres]",
            options,
            addLabel: "Add a genre",
            icon: "genre",
            max,
            modelValue: model.value,
            "onUpdate:modelValue": (value: string[]) => {
                model.value = value;
                void wrapper.setProps({ modelValue: value });
            },
            onChange
        },
        locale: "en"
    });

    return { wrapper, model };
};

/** The ids the form would submit, read off the hidden inputs in document order. */
const posted = (wrapper: ReturnType<typeof picker>["wrapper"]): string[] =>
    wrapper.findAll('input[type="hidden"][name="rules[genres][]"]').map(input => (input.element as HTMLInputElement).value);

describe("MixPicker", () => {
    it("writes one hidden input per chosen id, in the order picked", () => {
        const { wrapper } = picker(["g3", "g1"]);

        expect(posted(wrapper)).toEqual(["g3", "g1"]);
        expect(wrapper.findAll(".mix-picker__chip").map(chip => chip.text())).toEqual(["Sludge", "Metal"]);
    });

    it("posts nothing at all while nothing is chosen", () => {
        // No input is how the server reads the rule as not set — an empty value would arrive as
        // [null] and fail the uuid rule instead.
        const { wrapper } = picker();

        expect(wrapper.findAll('input[type="hidden"]')).toHaveLength(0);
    });

    it("adds a pick, offers only what is left, and announces the change", async () => {
        const { wrapper, model } = picker(["g1"]);

        expect(
            wrapper
                .findComponent(Select)
                .props("options")
                .map((option: { value: string }) => option.value)
        ).toEqual(["g2", "g3"]);

        wrapper.findComponent(Select).vm.$emit("change", "g2");
        await nextTick();

        expect(model.value).toEqual(["g1", "g2"]);
        expect(posted(wrapper)).toEqual(["g1", "g2"]);
        expect(
            wrapper
                .findComponent(Select)
                .props("options")
                .map((option: { value: string }) => option.value)
        ).toEqual(["g3"]);
        expect(wrapper.emitted("change")).toHaveLength(1);
    });

    it("announces a change only once the hidden inputs hold it", async () => {
        /*
         * The page answers `change` with a Precognition request, and Inertia's <Form> builds that
         * request from the DOM. An event sent before the render would validate the list as it was
         * before the pick — so what the inputs say AT THE MOMENT of the event is the assertion.
         */
        const seen: string[][] = [];
        const { wrapper } = picker(["g1"], 50, () => seen.push(posted(wrapper)));

        wrapper.findComponent(Select).vm.$emit("change", "g2");
        await nextTick();
        await wrapper.findAll(".mix-picker__remove")[0].trigger("click");
        await nextTick();

        expect(seen).toEqual([["g1", "g2"], ["g2"]]);
    });

    it("ignores a cleared select", async () => {
        // Select emits "" when its own clear button is pressed; that is not a genre.
        const { wrapper, model } = picker(["g1"]);

        wrapper.findComponent(Select).vm.$emit("change", "");
        await nextTick();

        expect(model.value).toEqual(["g1"]);
        expect(wrapper.emitted("change")).toBeUndefined();
    });

    it("takes a chip back out with its own button, named after it", async () => {
        const { wrapper, model } = picker(["g1", "g2"]);
        const remove = wrapper.findAll(".mix-picker__remove")[0];

        // A row of identical "×" buttons is unusable by ear; each says which name it removes.
        expect(remove.attributes("aria-label")).toBe("Remove Metal");

        await remove.trigger("click");

        expect(model.value).toEqual(["g2"]);
        expect(posted(wrapper)).toEqual(["g2"]);
        expect(wrapper.emitted("change")).toHaveLength(1);
    });

    it("drops the select once the rule names as many as it may", () => {
        const { wrapper } = picker(["g1", "g2"], 2);

        expect(wrapper.findComponent(Select).exists()).toBe(false);
    });

    it("draws no chip for an id that names nothing", () => {
        /*
         * The edit form already filters ids a rescan removed; this is the second line, so a stale
         * id can never be posted back unseen by the reader who is saving the form.
         */
        const { wrapper } = picker(["g1", "gone"]);

        expect(posted(wrapper)).toEqual(["g1"]);
    });
});
