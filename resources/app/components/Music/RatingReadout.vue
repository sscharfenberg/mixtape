<script setup lang="ts">
/******************************************************************************
 * RatingReadout
 * The reader's own stars, drawn and nothing more — five small glyphs, as many lit as were given.
 * For a place that shows a rating but cannot hold the control: an album or book TILE, which is
 * one link from edge to edge (Discography), and a button inside an anchor is invalid HTML the
 * browser silently un-nests. Changing the stars is a hop to the subject's own page.
 *
 * THE SAME FIVE GLYPHS AS StarRating, in the same two colours, so a reader recognises their own
 * verdict at a glance wherever it turns up — a "4/5" here and stars on the page behind it would
 * be two ways of saying one thing.
 *
 * ONE IMAGE TO A SCREEN READER: the group is `role="img"` with the whole verdict as its name
 * ("Your rating: 4 stars"), rather than five unlabelled glyphs read out one by one.
 *
 * THE STARS JUST GIVEN, NOT THE PROP. Back restores a page's props from its history entry, so a
 * tile left for the album's own page and returned to would show the stars from before the
 * reader changed them there. useKeptStars draws this tab's newest answer in that case — the
 * same rule a rating control applies — which is why the readout names its subject.
 *
 * NOTHING AT ALL WITHOUT STARS, rather than five grey glyphs on every tile of a new library — so
 * a caller's chip class goes on this root, and the chip vanishes with it.
 *****************************************************************************/
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import { useKeptStars } from "Composables/useRating";
import type { RatingSubject } from "Types/ratings";

const props = defineProps<{
    /** What kind of thing the stars are for — part of the key a newer answer is kept under. */
    subject: RatingSubject;
    /** The subject's id. */
    subjectId: string;
    /** The reader's stars as the page arrived with them, 1–5, or null for none. */
    stars: number | null;
}>();

const { t } = useI18n();

/** The stars to draw: the prop, or this tab's newer answer for the subject (see the banner). */
const shown = useKeptStars(
    () => props.subject,
    () => props.subjectId,
    () => props.stars
);

/** The scale — the same five StarRating offers. */
const STARS = [1, 2, 3, 4, 5] as const;
</script>

<template>
    <span v-if="shown !== null" class="rating-readout" role="img" :aria-label="t('components.rating.mineStars', shown)">
        <icon
            v-for="star in STARS"
            :key="star"
            :name="star <= shown ? 'star' : 'star_outline'"
            :size="0"
            :additional-classes="[star <= shown ? 'rating-readout__star--lit' : 'rating-readout__star']"
        />
    </span>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;

/* One unbreakable row, centred on the text line it sits in. INLINE, not inline-flex: a flex box
   of glyphs has no text baseline and would sit above the line, and as an inline it leaves the
   line box — and so a chip around it — exactly as tall as one holding a word. */
.rating-readout {
    white-space: nowrap;

    :deep(.icon) {
        vertical-align: middle;
    }
}

.rating-readout :deep(.rating-readout__star) {
    color: map.get(c.$c-rating-readout, "empty");
}

.rating-readout :deep(.rating-readout__star--lit) {
    color: map.get(c.$c-rating-readout, "filled");
}
</style>
