<script setup lang="ts">
/******************************************************************************
 * MonthChart
 * The year page's twelve columns — how much the reader listened in each month, January first.
 *
 * LISTENING TIME, NOT LISTENS. The page's headline is hours, and a month of audiobooks is a
 * dozen long chapters where a month of singles is two hundred short songs: counting listens
 * would make the second look ten times busier for the same evenings. The count still travels in
 * each column's tooltip and accessible name, beside the time.
 *
 * A CHART RATHER THAN TWELVE NUMBERS because the question is the SHAPE of the year — when it was
 * busy, when it went quiet — which a row of figures makes a reader work out. One series, so one
 * hue and no legend: the card's title names what is measured.
 *
 * ONE DIRECT LABEL, on the peak month only, and its figure in a text ink rather than the bar's
 * hue. A number on every column is a table drawn badly; the peak's is the one a reader looks
 * for, and every other month's figure is one hover or one Tab away. A tie for the peak labels
 * the earlier month, so the label holds still.
 *
 * EVERY COLUMN IS A TAB STOP carrying its month's whole sentence as its name — the tooltip on
 * hover and on keyboard focus, and the same words to a screen reader, which reads the list as
 * the table view this chart would otherwise need. The month names under the axis are hidden
 * from it for that reason: they are the visual half of a name the column already has.
 *
 * THE AXIS DROPS TO ONE-LETTER MONTHS in a narrow card (a container query on the chart's own
 * width), because German's "Sept." does not fit a phone's twelfth of a card. The narrow
 * names are a CSS swap rather than a measured choice, so nothing flickers on the first paint.
 *****************************************************************************/
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import type { ListeningMonth } from "Types/listeningYear";
import { formatDecimals, formatHoursOrMinutes, formatMonth } from "Utils/formatting";

const props = defineProps<{
    /** The twelve months, January first — the server always sends all twelve. */
    months: ListeningMonth[];
}>();

const { t, locale } = useI18n();

/** The most listening any month had — what a full-height column stands for. */
const peakSeconds = computed<number>(() => Math.max(0, ...props.months.map(month => month.seconds)));

/** The peak month's number (1–12), the earlier one on a tie; null when the year is silent. */
const peakMonth = computed<number | null>(() =>
    peakSeconds.value > 0 ? (props.months.find(month => month.seconds === peakSeconds.value)?.month ?? null) : null
);

/**
 * Which way the peak's figure hangs off its column — centred over it, except in the two months at
 * either end, where a centred figure wider than its column would stick out past the chart's
 * edge (measured on a phone: December's "3 Min." by 3px, and a longer figure by a dozen). There
 * it is pinned to the column's OUTER edge and reads inwards.
 */
const peakAlign = (month: number): "start" | "center" | "end" =>
    month <= 2 ? "start" : month >= 11 ? "end" : "center";

/**
 * A column's height as a CSS length — its share of the peak, never below a visible sliver for a
 * month with ANY listening (five minutes beside sixty hours would otherwise draw as nothing, the
 * same as a month with none), and zero for a month with none.
 */
const heightOf = (month: ListeningMonth): string =>
    month.seconds > 0 && peakSeconds.value > 0
        ? `max(var(--bar-min-height), ${((month.seconds / peakSeconds.value) * 100).toFixed(2)}%)`
        : "0";

/** One month's whole reading — "März: 42 Std., 512 Titel gehört" — its tooltip and its name. */
const describe = (month: ListeningMonth): string =>
    t("history.year.months.column", {
        month: formatMonth(month.month, locale.value),
        time: formatHoursOrMinutes(month.seconds, locale.value),
        plays: t("history.playsTitle", { n: formatDecimals(month.plays, locale.value) }, month.plays)
    });
</script>

<template>
    <figure class="month-chart">
        <ol class="month-chart__plot" :aria-label="t('history.year.months.label')">
            <li
                v-for="month in props.months"
                :key="month.month"
                v-tooltip="describe(month)"
                class="month-chart__month"
                tabindex="0"
                :aria-label="describe(month)"
            >
                <span class="month-chart__column">
                    <span class="month-chart__bar" :style="{ blockSize: heightOf(month) }">
                        <span
                            v-if="month.month === peakMonth"
                            class="month-chart__peak"
                            :class="`month-chart__peak--${peakAlign(month.month)}`"
                            aria-hidden="true"
                        >
                            {{ formatHoursOrMinutes(month.seconds, locale) }}
                        </span>
                    </span>
                </span>
                <span class="month-chart__axis" aria-hidden="true">
                    <span class="month-chart__axis-short">{{ formatMonth(month.month, locale, "short") }}</span>
                    <span class="month-chart__axis-narrow">{{ formatMonth(month.month, locale, "narrow") }}</span>
                </span>
            </li>
        </ol>
    </figure>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.month-chart {
    margin: 0;

    container-type: inline-size;
}

/* Twelve EQUAL tracks — `minmax(0, 1fr)`, so a long month name can never widen its own track
   and push the columns off their even spacing. NO GAP between the tracks: the surface gap
   between two fills is padding inside each column instead (see there), so the baseline under
   them runs as one unbroken hairline rather than twelve dashes. */
.month-chart__plot {
    display: grid;
    grid-template-columns: repeat(12, minmax(0, 1fr));

    padding: 0;
    margin: 0;

    list-style: none;
}

/* The whole track is the hit target, not the thin bar in it: a 24px column is a small thing to
   aim at, and the tooltip belongs to the month, not to the paint. */
.month-chart__month {
    display: flex;
    align-items: stretch;
    flex-direction: column;

    gap: map.get(s.$c-month-chart, "axis-gap");

    outline: none;

    border-radius: map.get(s.$c-month-chart, "band-radius");

    --bar-min-height: #{map.get(s.$c-month-chart, "bar-min-height")};

    &:hover,
    &:focus-visible {
        background-color: map.get(c.$c-month-chart, "hover-band");
    }

    &:focus-visible {
        box-shadow: 0 0 0 2px map.get(c.$c-month-chart, "focus");
    }
}

/* The plot area of one month: a fixed height whose CONTENT box is what a column's percentage
   resolves against, with the label room padded off the top so the peak's figure always fits
   above the tallest column. The baseline is this box's bottom edge, and its border spans the
   side padding too — which is where the gap between two fills lives, half on each side, so
   neighbouring bars stay apart on a phone (where a bar fills its track) while the hairline
   under them stays whole. */
.month-chart__column {
    display: flex;
    align-items: flex-end;
    justify-content: center;

    box-sizing: border-box;
    padding-block-start: map.get(s.$c-month-chart, "label-room");
    padding-inline: map.get(s.$c-month-chart, "gap") * 0.5;

    border-block-end: map.get(s.$c-month-chart, "baseline") solid map.get(c.$c-month-chart, "baseline");

    block-size: map.get(s.$c-month-chart, "plot-height");
}

/* Thin, rounded at the data end and square on the baseline. */
.month-chart__bar {
    position: relative;

    max-inline-size: map.get(s.$c-month-chart, "bar-max-width");

    inline-size: 100%;

    background-color: map.get(c.$c-month-chart, "bar");
    border-radius: map.get(s.$c-month-chart, "bar-radius") map.get(s.$c-month-chart, "bar-radius") 0 0;
}

/* Riding on top of the peak column, centred over it and free to be wider than it — except at
   the chart's two ends, where it is pinned to the column's outer edge (see `peakAlign`). */
.month-chart__peak {
    position: absolute;
    inset-block-end: 100%;
    inset-inline-start: 50%;

    padding-block-end: map.get(s.$c-month-chart, "axis-gap");

    color: map.get(c.$c-month-chart, "label");

    font-size: map.get(s.$c-month-chart, "label-font-size");
    font-variant-numeric: tabular-nums;
    white-space: nowrap;

    translate: -50% 0;

    &--start {
        inset-inline-start: 0;

        translate: none;
    }

    &--end {
        inset-inline: auto 0;

        translate: none;
    }
}

.month-chart__axis {
    overflow: hidden;

    color: map.get(c.$c-month-chart, "label");

    font-size: map.get(s.$c-month-chart, "label-font-size");
    text-align: center;
    white-space: nowrap;
}

.month-chart__axis-narrow {
    display: none;
}

@container (width < #{map.get(s.$c-month-chart, "narrow-below")}) {
    .month-chart__axis-short {
        display: none;
    }

    .month-chart__axis-narrow {
        display: inline;
    }
}
</style>
