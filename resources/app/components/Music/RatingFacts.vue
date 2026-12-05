<script setup lang="ts">
/******************************************************************************
 * RatingFacts
 * The two hero tiles about stars: the reader's own rating, which they can change right there,
 * and everybody's average with how many listeners it is over. For a song, an album or an
 * audiobook — and on Now Playing, for the track that is playing.
 *
 * FACT TILES, LIKE THE PLAY COUNTS BESIDE THEM, so it drops straight into a HeroSection's
 * `#metadata` list. The reader's tile holds a CONTROL rather than a value (FactPair's `#value`
 * slot): the place a reader looks to learn a subject's standing is the place they give it theirs.
 *
 * THE AVERAGE TILE FOLLOWS THE PLAY COUNTS' ZERO RULE: nobody has rated it, so it is not drawn,
 * rather than "Ø –" on every page of a fresh library. The reader's own tile is always drawn —
 * it is the way in.
 *
 * THE COUNT TRAVELS WITH THE AVERAGE, because on a family instance "4,0" from one listener is
 * simply that listener's opinion, and the reader deserves to tell it from "4,0" over nine.
 *****************************************************************************/
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import StarRating from "Components/Form/StarRating.vue";
import FactPair from "Components/UI/Card/FactPair.vue";
import { useRating } from "Composables/useRating";
import type { RatingSubject, RatingSummary } from "Types/ratings";
import { formatAverageRating } from "Utils/formatting";

const props = defineProps<{
    /** What kind of thing is rated — decides the URL the stars are written to. */
    subject: RatingSubject;
    /** The subject's id. */
    subjectId: string;
    /** Its name, for the clear button's accessible label. */
    name: string;
    /** The summary the page arrived with (App\Services\Ratings\Ratings). */
    rating: RatingSummary;
}>();

const { t, locale } = useI18n();
const { summary, rate, clear } = useRating(
    () => props.subject,
    () => props.subjectId,
    () => props.rating
);

/** "4,3 · 7 Bewertungen" — the average to one place and the count beside it; empty when unrated. */
const average = computed<string>(() =>
    summary.value.average === null
        ? ""
        : `${formatAverageRating(summary.value.average, locale.value)} · ${t("components.rating.count", summary.value.count)}`
);
</script>

<template>
    <fact-pair icon="star" :label="t('components.rating.mine')">
        <template #value>
            <star-rating
                :model-value="summary.mine"
                :label="t('components.rating.mine')"
                :name="name"
                @update:model-value="rate"
                @clear="clear"
            />
        </template>
    </fact-pair>
    <fact-pair
        v-if="summary.count > 0"
        v-tooltip="t('components.rating.averageHint')"
        icon="star"
        :label="t('components.rating.average')"
        :value="average"
        :description="t('components.rating.averageHint')"
    />
</template>
