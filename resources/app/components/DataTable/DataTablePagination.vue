<script setup lang="ts">
/******************************************************************************
 * DataTablePagination
 * The pagination bar for DataTable: first/prev/next/last buttons, a windowed set
 * of page numbers with ellipsis truncation, a jump-to-page field, the "from–to /
 * total" info, and a page-size Select (25/50/100). All navigation is emitted up
 * to DataTable, which owns the URL. The page-numbers and jump field only appear
 * when there's more than one page; the info + page-size Select always show.
 * Styling lives in the scoped block (c/s/ti.$c-datatable).
 *
 * A NEW PAGE SIZE KEEPS THE READER'S PLACE: the size change is emitted together with
 * the page that holds the first row now on screen (see `onPageSizeChange`), so every
 * caller turns "50 → 25 on page 3" into the same "page 5" without doing the sums
 * itself. Decided here because this is the one place that knows the page AND the
 * size it is leaving — and because two callers each doing their own arithmetic is
 * how one of them ends up dumping the reader on page 1.
 *
 * `fixedPageSize` DROPS THE SELECT for a caller whose page size is not the reader's
 * to choose — the listening history, which pages over DAYS at twenty-five a page.
 * A prop rather than a second component, because everything else about the control
 * is wanted there: the same buttons, the same window of numbers, the same "from–to
 * / total" in the same place, so a reader meets one pager throughout the app. What
 * a size Select would offer on a list with one column is a setting nobody came for.
 *****************************************************************************/
import { computed, ref, watch } from "vue";
import { useI18n } from "vue-i18n";
import Select from "Components/Form/Select/Select.vue";
import Icon from "Components/UI/Icon.vue";
import { formatDecimals } from "Utils/formatting";
const props = withDefaults(
    defineProps<{
        /** Current page number (1-based). */
        page: number;
        /** Number of rows per page. */
        pageSize: number;
        /** Total number of rows across all pages. */
        total: number;
        /**
         * Hide the page-size Select, for a caller whose page size the server fixes.
         *
         * Defaults false, so every DataTable keeps the control it has always had; the one
         * caller that passes it is the listening history (see the component banner).
         */
        fixedPageSize?: boolean;
    }>(),
    { fixedPageSize: false }
);
const emit = defineEmits<{
    /** Emitted when the user navigates to a different page. */
    navigate: [page: number];
    /**
     * Emitted when the user changes the page size, with the page that keeps the first row
     * currently shown on screen at that size — never a blanket page 1.
     */
    pageSizeChange: [size: number, page: number];
}>();
const { locale } = useI18n();
/** Total number of pages for the current total + page size. */
const totalPages = computed(() => Math.ceil(props.total / props.pageSize));
/** First row number displayed on the current page (1-based). */
const from = computed(() => (props.page - 1) * props.pageSize + 1);
/** Last row number displayed on the current page. */
const to = computed(() => Math.min(props.page * props.pageSize, props.total));
/**
 * The "from–to / total" readout in the reader's locale — "1–25 / 9.949" in German. Grouped like
 * every other count in the app, so the total under a listing reads as the same number as the
 * stats tile above it rather than as a bare "9949".
 */
const readout = computed(() => {
    const count = (value: number): string => formatDecimals(value, locale.value);
    return `${count(from.value)}–${count(to.value)} / ${count(props.total)}`;
});
/**
 * Visible page numbers with ellipsis truncation — a sliding window of NEIGHBORS
 * pages either side of the current page. First/last already have dedicated icon
 * buttons, so they aren't repeated here; an "…" marks more pages in a direction.
 * Example for page 5 of 20: ["…", 3, 4, 5, 6, 7, "…"].
 */
const NEIGHBORS = 2;
const visiblePages = computed(() => {
    const pages: (number | "...")[] = [];
    const total = totalPages.value;
    const current = props.page;
    if (total <= 1) return pages;
    const start = Math.max(1, current - NEIGHBORS);
    const end = Math.min(total, current + NEIGHBORS);
    if (start > 1) pages.push("...");
    for (let i = start; i <= end; i++) pages.push(i);
    if (end < total) pages.push("...");
    return pages;
});
/**
 * A key for one entry of the strip. A page's own number is unique, but the two gaps would both
 * be "...", and duplicate keys let Vue patch one gap's node into the other's place — so each gap
 * is named for the side it stands on (the leading one is always first, the trailing one never).
 */
const pageKey = (entry: number | "...", index: number): string | number =>
    entry === "..." ? (index === 0 ? "gap-before" : "gap-after") : entry;
/**
 * What the reader has typed into the "jump to page" input. A string as well as a number,
 * because `v-model.number` hands back the raw text whenever it cannot parse it ("abc").
 */
const jumpToPage = ref<number | string>(props.page);
/**
 * Keep the field on the page being shown. The bar survives every visit (they are all
 * `preserveState`), so a value seeded once would still read "1" after two presses of Next — and
 * Enter in it would jump straight back there.
 */
watch(
    () => props.page,
    page => {
        jumpToPage.value = page;
    }
);
/**
 * Navigate to the entered page, read as a whole number and clamped to the pages that exist.
 *
 * Anything that is not a number (blank, "abc") is refused and the field reset to the current
 * page, rather than sent on — `Number("abc")` is NaN, and NaN goes into the URL as `?page=NaN`.
 */
function onJumpToPage() {
    const raw = String(jumpToPage.value).trim();
    const entered = raw === "" ? Number.NaN : Math.trunc(Number(raw));
    if (!Number.isFinite(entered)) {
        jumpToPage.value = props.page;
        return;
    }
    const clamped = Math.max(1, Math.min(totalPages.value, entered));
    jumpToPage.value = clamped;
    emit("navigate", clamped);
}
/** Page-size choices for the Select (values are strings; `onPageSizeChange` re-casts to number). */
const pageSizeOptions = [25, 50, 100].map(s => ({ value: String(s), label: String(s) }));
/**
 * Emit a new page size together with the page on which the first row now on screen lands.
 *
 * Worth the arithmetic because the sizes on offer are far apart (25 → 100): a reader on rows
 * 101–150 who narrows to 25 wants rows 101–125 (page 5), not rows 1–25, and widening to 100
 * should show 101–200 (page 2). Working from the first visible row rather than scaling the page
 * number is what keeps that row on screen in both directions.
 *
 * @param value - The Select's chosen value, a string like "25".
 */
function onPageSizeChange(value: string) {
    const size = Number(value);
    const firstVisible = (props.page - 1) * props.pageSize;
    emit("pageSizeChange", size, Math.max(1, Math.floor(firstVisible / size) + 1));
}
</script>

<template>
    <nav class="dt-pagination" :aria-label="$t('components.datatable.pagination')">
        <div v-if="totalPages > 1" class="dt-pagination__col">
            <button
                :disabled="page <= 1"
                @click="emit('navigate', 1)"
                :aria-label="$t('components.datatable.first')"
                class="dt-pagination__page"
            >
                <icon name="first-page" :size="1" />
            </button>
            <button
                :disabled="page <= 1"
                @click="emit('navigate', page - 1)"
                :aria-label="$t('components.datatable.previous')"
                class="dt-pagination__page"
            >
                <icon name="chevron" :size="1" :additional-classes="['left']" />
            </button>
            <template v-for="(p, index) in visiblePages" :key="pageKey(p, index)">
                <span v-if="p === '...'" class="dt-pagination__ellipsis">…</span>
                <button
                    v-else
                    :class="{ 'dt-pagination__current': p === page }"
                    :aria-current="p === page ? 'page' : undefined"
                    @click="emit('navigate', p)"
                    class="dt-pagination__page"
                >
                    {{ p }}
                </button>
            </template>
            <button
                :disabled="page >= totalPages"
                @click="emit('navigate', page + 1)"
                :aria-label="$t('components.datatable.next')"
                class="dt-pagination__page"
            >
                <icon name="chevron" :size="1" :additional-classes="['right']" />
            </button>
            <button
                :disabled="page >= totalPages"
                @click="emit('navigate', totalPages)"
                :aria-label="$t('components.datatable.last')"
                class="dt-pagination__page"
            >
                <icon name="last-page" :size="1" />
            </button>
        </div>
        <div v-if="totalPages > 1" class="dt-pagination__col">
            <label for="jumpToPage">{{ $t("components.datatable.jump_to_page") }}</label>
            <input
                type="text"
                inputmode="numeric"
                :min="1"
                :max="totalPages"
                id="jumpToPage"
                v-model.number="jumpToPage"
                @keydown.enter="onJumpToPage"
                class="dt-pagination__jump"
                :aria-label="$t('components.datatable.jump_to_page')"
            />
        </div>
        <div class="dt-pagination__col">
            <span class="dt-pagination__info">{{ readout }}</span>
            <Select
                v-if="!fixedPageSize"
                :options="pageSizeOptions"
                :selected="String(pageSize)"
                :sort="false"
                :ariaLabel="$t('components.datatable.page_size')"
                @change="onPageSizeChange"
                :clearable="false"
                max="6rem"
            />
        </div>
    </nav>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;
@use "Abstracts/timings" as ti;

@layer components {
    .dt-pagination {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;

        padding: map.get(s.$c-datatable, "pagination", "padding");
        border: map.get(s.$c-datatable, "pagination", "border") solid map.get(c.$c-datatable, "pagination", "border");
        margin: map.get(s.$c-datatable, "pagination", "margin");
        gap: map.get(s.$c-datatable, "pagination", "gap");

        background-color: map.get(c.$c-datatable, "pagination", "background");
        color: map.get(c.$c-datatable, "pagination", "surface");
        border-radius: map.get(s.$c-datatable, "pagination", "radius");

        &__col {
            display: flex;
            align-items: center;
            flex-wrap: wrap;

            gap: 0.5rem;
        }

        &__jump {
            width: map.get(s.$c-datatable, "pagination", "jump", "width");
            padding: map.get(s.$c-datatable, "pagination", "jump", "padding");
            border: map.get(s.$c-datatable, "pagination", "page", "border") solid
                map.get(c.$c-datatable, "pagination", "page", "border");

            background-color: map.get(c.$c-datatable, "pagination", "page", "background");
            color: map.get(c.$c-datatable, "pagination", "page", "surface");
            border-radius: map.get(s.$c-datatable, "pagination", "page", "radius");

            text-align: center;
        }

        &__page {
            display: flex;
            align-items: center;
            justify-content: center;

            min-width: map.get(s.$c-datatable, "pagination", "page", "min-width");
            padding: map.get(s.$c-datatable, "pagination", "page", "padding");
            border: map.get(s.$c-datatable, "pagination", "page", "border") solid
                map.get(c.$c-datatable, "pagination", "page", "border");

            background-color: map.get(c.$c-datatable, "pagination", "page", "background");
            color: map.get(c.$c-datatable, "pagination", "page", "surface");
            border-radius: map.get(s.$c-datatable, "pagination", "page", "radius");

            @media (prefers-reduced-motion: no-preference) {
                transition:
                    background-color ti.$c-datatable linear,
                    color ti.$c-datatable linear;
            }

            // the chevron icon points down by default; rotate for prev / next.
            :deep(.icon.left) {
                transform: rotate(90deg);
            }

            :deep(.icon.right) {
                transform: rotate(-90deg);
            }

            &:not([disabled], .dt-pagination__current):hover {
                background-color: map.get(c.$c-datatable, "pagination", "page-hover", "background");
                color: map.get(c.$c-datatable, "pagination", "page-hover", "surface");

                cursor: pointer;
            }

            &[disabled] {
                opacity: 0.5;

                cursor: not-allowed;
            }
        }

        &__current {
            background-color: map.get(c.$c-datatable, "pagination", "page-current", "background");
            color: map.get(c.$c-datatable, "pagination", "page-current", "surface");
            border-color: map.get(c.$c-datatable, "pagination", "page-current", "surface");
        }
    }
}
</style>
