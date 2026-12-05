<script setup lang="ts">
/******************************************************************************
 * MixPicker
 * One of the mix form's two list rules — genres or artists — as the names chosen
 * so far, each a chip with its own remove button, over a select that adds one
 * more (docs/mixes.md → "The rules").
 *
 * A SELECT THAT ADDS rather than a multi-select listbox: the artist list is a few
 * hundred names, and a box of checkboxes that long is scrolled rather than read.
 * The app's Select already types ahead over a long list, and each pick lands as a
 * chip the reader can see and take back. A chosen name leaves the select, so the
 * same genre cannot be picked twice.
 *
 * THE FORM READS HIDDEN INPUTS, one per chosen id (`rules[genres][]`), because
 * Inertia's <Form> serialises the DOM at submit and the Select is not a form
 * control. With nothing chosen there is no input at all, which the server reads as
 * the rule not being set.
 *
 * The select's placeholder ("Add a genre") is its trigger's text, and so its
 * accessible name — the trigger is a button, which a form row's `for` cannot point at.
 *
 * The select is RE-KEYED after each pick so it opens empty again — it mirrors its
 * `selected` prop, and a prop that stays "" never tells it to clear.
 *
 * `change` FIRES AFTER THE RENDER, once the hidden inputs hold the new list — the
 * contract a native control's change event keeps. The page answers it with a
 * Precognition request, and Inertia's <Form> builds that request from the DOM, so
 * an event sent synchronously would validate the list as it was before the pick.
 *****************************************************************************/
import { computed, nextTick, ref } from "vue";
import { useI18n } from "vue-i18n";
import Select from "Components/Form/Select/Select.vue";
import Icon from "Components/UI/Icon.vue";
import type { MixChoice } from "Types/mixes";

const props = defineProps<{
    /** The form field the ids are posted under, without the `[]` — `rules[genres]`. */
    name: string;
    /** Every genre or artist there is to choose from, by name. */
    options: MixChoice[];
    /** The select's placeholder — "Add a genre". */
    addLabel: string;
    /** The glyph the chips and the select lead with. */
    icon: string;
    /** The most ids one rule may name — the select goes once the list is full. */
    max: number;
}>();

/** The chosen ids, in the order they were picked — owned by the page's remembered fields. */
const chosen = defineModel<string[]>({ required: true });

const emit = defineEmits<{
    /** Something was added or taken away, and the hidden inputs already say so (see the banner). */
    change: [];
}>();

const { t } = useI18n();

/** Bumped after each pick so the select remounts empty (see the banner). */
const resetKey = ref(0);

/** Names by id, for the chips. */
const byId = computed<Map<string, string>>(() => new Map(props.options.map(option => [option.id, option.name])));

/** The chips: chosen ids that still name something, in the order picked. */
const chips = computed<MixChoice[]>(() =>
    chosen.value.filter(id => byId.value.has(id)).map(id => ({ id, name: byId.value.get(id)! }))
);

/** What is left to pick: every option not yet chosen, as the Select wants them. */
const remaining = computed<{ value: string; label: string }[]>(() =>
    props.options
        .filter(option => !chosen.value.includes(option.id))
        .map(option => ({ value: option.id, label: option.name }))
);

/** Tell the page about a change once it has rendered into the hidden inputs (see the banner). */
const announce = (): void => {
    void nextTick(() => emit("change"));
};

/** Add the picked id, then clear the select for the next one. */
function add(id: string): void {
    if (id === "" || chosen.value.includes(id)) return;

    chosen.value = [...chosen.value, id];
    resetKey.value += 1;
    announce();
}

/** Take one id back out. */
function remove(id: string): void {
    chosen.value = chosen.value.filter(entry => entry !== id);
    announce();
}
</script>

<template>
    <div class="mix-picker">
        <ul v-if="chips.length" class="mix-picker__chips" :aria-label="t('mixes.form.chosen')">
            <li v-for="chip in chips" :key="chip.id" class="mix-picker__chip">
                <icon :name="icon" :size="0" />
                <span>{{ chip.name }}</span>
                <button
                    type="button"
                    class="mix-picker__remove"
                    :aria-label="t('mixes.form.remove', { name: chip.name })"
                    v-tooltip="t('mixes.form.remove', { name: chip.name })"
                    @click="remove(chip.id)"
                >
                    <icon name="close" :size="0" />
                </button>
                <input type="hidden" :name="`${name}[]`" :value="chip.id" />
            </li>
        </ul>
        <Select
            v-if="chips.length < max"
            :key="resetKey"
            :options="remaining"
            selected=""
            :placeholder="addLabel"
            :addon-icon="icon"
            sort
            @change="add"
        />
    </div>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

/* The chips over the select that adds to them. */
.mix-picker {
    display: flex;
    flex-direction: column;

    gap: map.get(s.$c-mix-picker, "stack-gap");
}

/* The chosen names wrap like words in a sentence. */
.mix-picker__chips {
    display: flex;
    flex-wrap: wrap;

    padding: 0;
    margin: 0;
    gap: map.get(s.$c-mix-picker, "chip-gap");

    list-style: none;
}

/* One chosen name: a quiet tag in the select's own colours, so it reads as part of the field. */
.mix-picker__chip {
    display: inline-flex;
    align-items: center;

    padding: map.get(s.$c-mix-picker, "chip-padding");
    border: map.get(s.$c-mix-picker, "chip-border") solid map.get(c.$c-mix-picker, "border");
    gap: map.get(s.$c-mix-picker, "chip-inner-gap");

    background-color: map.get(c.$c-mix-picker, "background");
    color: map.get(c.$c-mix-picker, "surface");

    border-radius: map.get(s.$c-mix-picker, "chip-radius");
}

/* The remove glyph: no button chrome, the chip is the frame. */
.mix-picker__remove {
    display: inline-flex;
    align-items: center;

    padding: 0;
    border: 0;

    background: none;
    color: inherit;

    cursor: pointer;
}
</style>
