<script setup lang="ts">
/******************************************************************************
 * ContinueWidget
 * The Music page's "Weiterhören" card — the reader's own way back into what they were
 * listening to, in three lists behind the header WidgetModeToggle (MusicController →
 * App\Services\Music\ContinueListening):
 *
 *   recent      the albums they played last, with the day of the latest listen
 *   audiobooks  the books they are in the middle of, with the chapter they are on
 *   yearAgo     the albums they played on this day a year ago, with that day's listens
 *
 * `yearAgo` IS OFFERED ONLY WHILE IT HOLDS SOMETHING. On most days of a young library it is
 * empty, and a segment that opened onto "nothing a year ago" every time would teach a reader to
 * ignore it; when there is something, the segment appears. The other two stay, because their
 * empty lines say something true and useful ("no book in progress").
 *
 * The page draws the card only when at least one list holds something (MusicPage), so a reader
 * who has played nothing yet meets no card at all rather than three empty ones.
 *****************************************************************************/
import { Link } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import Widget from "Components/UI/Widget/Widget.vue";
import WidgetModeToggle from "Components/UI/Widget/WidgetModeToggle.vue";
import { useWidgetMode } from "Composables/useWidgetMode";
import type { ContinueListening, ContinueMode } from "Types/music";
import { formatDate, formatTimesPlayed } from "Utils/formatting";
import WidgetList, { type WidgetListItem } from "./WidgetList.vue";

const props = defineProps<ContinueListening>();

const { t, locale } = useI18n();

/**
 * The modes on offer, in display order — `yearAgo` only while it holds anything (see the banner).
 * Read once: the persisted mode is validated against this list when the card mounts.
 */
const modes: ContinueMode[] = props.yearAgo.length > 0 ? ["recent", "audiobooks", "yearAgo"] : ["recent", "audiobooks"];

/** Active mode — restored from localStorage, defaulting to the albums played last. */
const mode = useWidgetMode("continue", "recent", modes);

/**
 * The active mode's entries as list rows.
 *
 * An album's pips are its artist, then a mode-specific fact: WHEN for `recent` (the day of the
 * latest listen — the order of the list), HOW OFTEN for `yearAgo` (every row is the same day, so
 * the day would say nothing). A book's are the chapter the reader is on and when they last were.
 */
const items = computed<WidgetListItem[]>(() => {
    if (mode.value === "audiobooks") {
        return props.audiobooks.map(book => ({
            id: book.id,
            name: book.name,
            href: book.href,
            pips: [
                book.chapter ? { icon: "bookmark", value: book.chapter, label: t("music.continue.chapter") } : null,
                book.listenedAt
                    ? { icon: "recent", value: formatDate(book.listenedAt, locale.value) ?? "", label: t("music.continue.lastListened") }
                    : null
            ].filter(pip => pip !== null)
        }));
    }

    const yearAgo = mode.value === "yearAgo";
    return (yearAgo ? props.yearAgo : props.recent).map(album => ({
        id: album.id,
        name: album.name,
        href: album.href,
        pips: [
            album.artist ? { icon: "artist", value: album.artist, label: t("music.columns.artist") } : null,
            yearAgo
                ? { icon: "plays", value: formatTimesPlayed(album.plays), label: t("music.continue.playsThatDay") }
                : { icon: "recent", value: formatDate(album.playedAt, locale.value) ?? "", label: t("music.continue.lastPlayed") }
        ].filter(pip => pip !== null)
    }));
});

/** The empty line for the mode on screen — each says what is missing rather than "nothing here". */
const emptyText = computed<string>(() =>
    mode.value === "audiobooks" ? t("music.continue.emptyAudiobooks") : t("music.continue.emptyRecent")
);
</script>

<template>
    <widget refresh="continueListening" skeleton="entries">
        <template #title>
            <icon name="play" />
            {{ t("music.widgets.continue") }}
            <widget-mode-toggle v-model="mode" name="continue-mode" :modes="modes" />
        </template>
        <widget-list :items="items" :empty-text="emptyText" />
        <template #footer>
            <Link href="/history" class="btn btn-primary" prefetch>{{ t("music.continue.toHistory") }}</Link>
        </template>
    </widget>
</template>
