<script setup lang="ts">
/******************************************************************************
 * StarRating
 * Five stars to give a song, an album or an audiobook, and — once given — a button to take them
 * back. A controlled input: it draws `modelValue` and reports what the reader chose; saving is
 * the caller's (useRating).
 *
 * A RADIO GROUP, because that is what it is: one choice out of five, exactly one or none. Each
 * star is a `role="radio"` button inside a `role="radiogroup"`, so a screen reader announces
 * "3 stars, radio button, checked, 3 of 5" — and the keyboard behaves as a radio group does: ONE
 * tab stop (the chosen star, or the first), arrows to move AND choose, Home / End for the ends.
 * Five separate tab stops would be five presses to walk past a control most readers do not touch.
 *
 * NO ZERO. Taking the stars back is its own button, drawn only when there is something to take
 * back, rather than a sixth "no stars" radio or a second press on the chosen star — a toggle on a
 * radio is invisible until it surprises somebody, and "unrated" must never read as "one star".
 *
 * THE PREVIEW FOLLOWS THE POINTER: hovering a star lights it and every star before it, so a
 * reader sees the verdict before committing to it. Touch has no hover, and loses nothing.
 *****************************************************************************/
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";

const props = withDefaults(
    defineProps<{
        /** The chosen stars, 1–5, or null for none. */
        modelValue: number | null;
        /** The group's accessible name — what is being rated ("Deine Bewertung"). */
        label: string;
        /** The subject's name, for the clear button's label: "Bewertung von X entfernen". */
        name?: string;
    }>(),
    { name: "" }
);

const emit = defineEmits<{
    /** The reader chose this many stars. */
    "update:modelValue": [stars: number];
    /** The reader took their stars back. */
    clear: [];
}>();

const { t } = useI18n();

/** The scale. Fixed — App\Models\Rating::MAX_STARS and the CHECK constraint say the same. */
const STARS = [1, 2, 3, 4, 5] as const;

/** The star under the pointer, while there is one — drives the preview. */
const hovered = ref<number | null>(null);

/** The star buttons, by position, so the keyboard can move focus to the one it chose. */
const starButtons = ref<HTMLButtonElement[]>([]);

/** How many stars to light: the preview while pointing, the choice otherwise. */
const lit = computed<number>(() => hovered.value ?? props.modelValue ?? 0);

/** The one star that takes Tab — the chosen one, or the first when there is none (radio-group rule). */
const tabStop = computed<number>(() => props.modelValue ?? STARS[0]);

/** Choose `stars`, unless it is already the choice — a second press is not a second write. */
const choose = (stars: number): void => {
    if (stars !== props.modelValue) emit("update:modelValue", stars);
};

/**
 * Arrow keys move along the row and CHOOSE as they go, Home / End jump to the ends — the radio
 * group's keyboard contract. The focus follows the choice, so the next arrow starts from there.
 */
const onKeydown = (event: KeyboardEvent, current: number): void => {
    const target =
        {
            ArrowRight: current + 1,
            ArrowUp: current + 1,
            ArrowLeft: current - 1,
            ArrowDown: current - 1,
            Home: 1,
            End: STARS.length
        }[event.key] ?? null;
    if (target === null) return;

    event.preventDefault();
    const next = Math.min(Math.max(target, 1), STARS.length);
    choose(next);
    starButtons.value[next - 1]?.focus();
};

/**
 * Take the stars back, and move focus to the first star — the roving tab stop once nothing is
 * chosen. The clear button leaves with the choice (`v-if`), and a focused element that is removed
 * drops focus to `<body>`, which would send a keyboard reader back to the top of the page.
 */
const onClear = (): void => {
    emit("clear");
    starButtons.value[0]?.focus();
};
</script>

<template>
    <span class="star-rating">
        <span role="radiogroup" :aria-label="label" class="star-rating__stars" @mouseleave="hovered = null">
            <button
                v-for="stars in STARS"
                :key="stars"
                ref="starButtons"
                type="button"
                role="radio"
                class="star-rating__star"
                :class="{ 'star-rating__star--lit': stars <= lit }"
                :aria-checked="modelValue === stars"
                :aria-label="t('components.rating.stars', stars)"
                :tabindex="stars === tabStop ? 0 : -1"
                @click="choose(stars)"
                @mouseenter="hovered = stars"
                @keydown="onKeydown($event, stars)"
            >
                <icon :name="stars <= lit ? 'star' : 'star_outline'" :size="1" />
            </button>
        </span>
        <button
            v-if="modelValue !== null"
            type="button"
            class="star-rating__clear"
            v-tooltip="t('components.rating.clear')"
            :aria-label="name ? t('components.rating.clearNamed', { name }) : t('components.rating.clear')"
            @click="onClear"
        >
            <icon name="close" :size="1" />
        </button>
    </span>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;
@use "Abstracts/timings" as ti;

/* One unbreakable row: five stars and the clear button never wrap apart, or the clear button
   would land under the stars and read as belonging to whatever is below. */
.star-rating {
    display: inline-flex;
    align-items: center;

    gap: map.get(s.$c-star-rating, "clear-gap");

    white-space: nowrap;
}

.star-rating__stars {
    display: inline-flex;
    align-items: center;
}

/* Bare glyphs on padded buttons — the padding is the target (see the size tokens), and no
   surface, because five filled boxes in a row read as a toolbar rather than as a score. */
.star-rating__star,
.star-rating__clear {
    display: inline-flex;
    align-items: center;

    padding: map.get(s.$c-star-rating, "control-padding");
    border: 0;

    background: none;
    border-radius: map.get(s.$c-star-rating, "control-radius");

    cursor: pointer;

    @media (prefers-reduced-motion: no-preference) {
        transition: color ti.$c-star-rating ease-out;
    }
}

.star-rating__star {
    color: map.get(c.$c-star-rating, "empty");
}

.star-rating__star--lit {
    color: map.get(c.$c-star-rating, "filled");
}

.star-rating__clear {
    color: map.get(c.$c-star-rating, "clear");

    &:hover,
    &:focus-visible {
        color: map.get(c.$c-star-rating, "clear-active");
    }
}
</style>
