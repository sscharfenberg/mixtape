<script setup lang="ts">
/******************************************************************************
 * RatingCell
 * The reader's own stars for one row of a listing — a song in a songs table, an album in the
 * albums table — changeable right there, without opening the row. A DataTable `#cell-rating`
 * slot draws one per row.
 *
 * THE SAME CONTROL AND THE SAME STATE AS THE HERO'S: a StarRating driven by useRating, so a
 * choice is drawn at once, written once the stars come to rest, and survives Back exactly as it
 * does on a detail page. Only the reader's own stars are here; everybody's average stays on the
 * subject's own page, beside its count — a column of averages "from one listener" would read
 * as a verdict the listing cannot qualify.
 *
 * THE ROW SENDS ONE NUMBER, not a summary (App\Services\Ratings\Ratings::withOwnStars), so this
 * makes the summary useRating starts from out of it, with no average. The write's answer brings
 * the real one; nothing here draws it.
 *
 * A CLICK HERE IS NOT A ROW CLICK. The stars and the clear button are controls, which the row's
 * navigation guard already stands down for — but the padding between them is not, and a press
 * that just misses a star must not throw the listing away for the song's page. So the cell
 * carries the guard's `data-own-clicks` mark rather than stopping the event, which would also
 * hide the click from whatever listens above the row.
 *****************************************************************************/
import { useI18n } from "vue-i18n";
import StarRating from "Components/Form/StarRating.vue";
import { ownRating, useRating } from "Composables/useRating";
import type { RatingSubject } from "Types/ratings";

const props = defineProps<{
    /** What kind of thing the row is — decides the URL the stars are written to. */
    subject: RatingSubject;
    /** The row's id. */
    subjectId: string;
    /** The row's name — the stars' accessible label, so fifty groups on a page are told apart. */
    name: string;
    /** The reader's own stars as the row arrived with them, or null for none. */
    rating: number | null;
}>();

const { t } = useI18n();
const { summary, rate, clear } = useRating(
    () => props.subject,
    () => props.subjectId,
    () => ownRating(props.rating)
);
</script>

<template>
    <span class="rating-cell" data-own-clicks>
        <star-rating
            :model-value="summary.mine"
            :label="t('components.rating.mineNamed', { name })"
            :name="name"
            @update:model-value="rate"
            @clear="clear"
        />
    </span>
</template>

<style scoped lang="scss">
/* One line, whatever the column's width: five stars that wrapped would read as two ratings. */
.rating-cell {
    display: inline-flex;

    white-space: nowrap;
}
</style>
