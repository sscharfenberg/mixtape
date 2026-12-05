<script setup lang="ts">
/******************************************************************************
 * YearPage
 * One reader's year in listening — at /history/year/{year?} (route `history.year`, behind
 * auth, rendered by History\ListeningYearController from App\Services\History\ListeningYear).
 *
 * THE HISTORY SUMMED RATHER THAN LISTED. The history page answers "what did I put on last
 * Saturday"; this one answers "what was my year": how much, what most, and when. Same rows in
 * `plays`, same grain as every other play count, so an artist's figure here is this year's share
 * of the "von dir" tile on their own page and never a second definition of it.
 *
 * FOUR BLOCKS, MOST GENERAL FIRST: the figures (stat tiles, the cards the Music page uses), the
 * shape of the year (MonthChart), then the top fives as the Music page's own widget lists — a
 * reader who knows that page already knows how to read these. A list with nothing in it is not
 * drawn: a reader of audiobooks alone has no top songs, and five empty cards would say so five
 * times.
 *
 * THE YEARS ARE LINKS, not a select: each year is a real URL a reader can bookmark or send back
 * to, the switcher is drawn only when there is another year to go to, and the year on screen is
 * marked `aria-current` so it is told apart without its colour.
 *
 * A YEAR WITH NO LISTENING IS A PAGE, with one sentence on it — reachable by typing a URL, or by
 * a new account in its first January. The figures are not drawn as a wall of zeros.
 *****************************************************************************/
import { Head, Link } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Card from "Components/UI/Card/Card.vue";
import Container from "Components/UI/Container.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import type { WidgetListItem } from "Components/UI/Widget/Consumers/WidgetList.vue";
import WidgetList from "Components/UI/Widget/Consumers/WidgetList.vue";
import type { StatTile } from "Components/UI/Widget/StatTiles.vue";
import StatTiles from "Components/UI/Widget/StatTiles.vue";
import Widget from "Components/UI/Widget/Widget.vue";
import WidgetGroup from "Components/UI/Widget/WidgetGroup.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs";
import type { ListeningYear, RankedEntry } from "Types/listeningYear";
import {
    formatDayOfYear,
    formatDecimals,
    formatDurationPieces,
    formatHoursOrMinutes,
    formatTimesPlayed
} from "Utils/formatting";
import MonthChart from "./MonthChart.vue";

const props = defineProps<{
    /** The year on screen. */
    year: number;
    /** Every year the reader listened in, newest first — the switcher's links. */
    years: number[];
    /** The year's figures, raw. */
    listening: ListeningYear;
}>();

const { t, locale } = useI18n();
const { setBreadcrumbs } = useBreadcrumbs();
// The year is data, so a raw label; switching year is a visit to a new URL, which mounts the
// page afresh and sets the trail again.
setBreadcrumbs([
    { labelKey: "history.title", href: "/history", icon: "plays" },
    { label: String(props.year), icon: "calendar" }
]);

/** The page's title and heading, which name the year. */
const title = computed<string>(() => t("history.year.title", { year: String(props.year) }));

/** Whether there is another year to switch to — the switcher's whole reason to be drawn. */
const switchable = computed<boolean>(() => props.years.some(year => year !== props.year));

/** Whether the year had any listening at all — the page's one empty state. */
const isEmpty = computed<boolean>(() => props.listening.totals.plays === 0);

/** A duration as the stats cards write it — "12 Tage, 3 Stunden, …", unbreakable per unit. */
const durationPieces = (seconds: number): string[] =>
    formatDurationPieces(seconds, (key, count) => t(`common.duration.${key}`, count));

/** "512 Titel gehört" — a count of listens as the history page words it. */
const playsPhrase = (plays: number): string =>
    t("history.playsTitle", { n: formatDecimals(plays, locale.value) }, plays);

/**
 * The year's figures as stat tiles: the counts first, the phrases last.
 *
 * LISTENING TIME IS A PHRASE, written out the way the Music page's "Hörzeit" tile writes it, so
 * the two read alike; the music/audiobook split joins it only when the year had BOTH, since
 * "of which music" beside a total that was all music only repeats the total.
 *
 * The streak and the busiest day are absent for a silent year, which never reaches here — the
 * page shows its empty state instead — so their nullness is only the type's.
 */
const tiles = computed<StatTile[]>(() => {
    const { totals, streak, busiestDay } = props.listening;
    const year = String(props.year);
    const count = (key: string, icon: string, value: number): StatTile => ({
        key,
        icon,
        value: [formatDecimals(value, locale.value)],
        label: t(`history.year.tiles.${key}.label`),
        hint: t(`history.year.tiles.${key}.hint`, { year })
    });

    const result: StatTile[] = [
        count("plays", "plays", totals.plays),
        count("songs", "song", totals.songs),
        count("artists", "artist", totals.artists),
        count("days", "calendar", totals.days)
    ];

    if (streak) {
        result.push({
            key: "streak",
            icon: "repeat",
            value: [t("common.duration.days", { n: formatDecimals(streak.days, locale.value) }, streak.days)],
            label: t("history.year.tiles.streak.label"),
            hint: t("history.year.tiles.streak.hint", {
                days: t("common.duration.days", { n: formatDecimals(streak.days, locale.value) }, streak.days),
                from: formatDayOfYear(streak.from, locale.value) ?? streak.from,
                to: formatDayOfYear(streak.to, locale.value) ?? streak.to
            })
        });
    }

    if (busiestDay) {
        result.push({
            key: "busiest",
            icon: "hot",
            value: [formatDayOfYear(busiestDay.date, locale.value) ?? busiestDay.date],
            label: t("history.year.tiles.busiest.label"),
            hint: t("history.year.tiles.busiest.hint", {
                time: formatHoursOrMinutes(busiestDay.seconds, locale.value),
                plays: playsPhrase(busiestDay.plays)
            })
        });
    }

    result.push({
        key: "listening",
        icon: "duration",
        value: durationPieces(totals.seconds),
        label: t("history.year.tiles.listening.label"),
        hint: t("history.year.tiles.listening.hint", { year }),
        wide: true
    });

    if (totals.musicSeconds > 0 && totals.audiobookSeconds > 0) {
        result.push(
            {
                key: "music",
                icon: "music",
                value: durationPieces(totals.musicSeconds),
                label: t("history.year.tiles.music.label"),
                hint: t("history.year.tiles.music.hint"),
                wide: true
            },
            {
                key: "audiobooks",
                icon: "audiobook",
                value: durationPieces(totals.audiobookSeconds),
                label: t("history.year.tiles.audiobooks.label"),
                hint: t("history.year.tiles.audiobooks.hint"),
                wide: true
            }
        );
    }

    return result;
});

/** One top-five card: what it ranks, its glyph, and its entries as widget-list rows. */
type TopList = { key: string; icon: string; items: WidgetListItem[] };

/** The listens pip every music list carries — "12×", the Music page's own play-count pip. */
const playsPip = (entry: RankedEntry) => ({
    icon: "plays",
    value: formatTimesPlayed(entry.plays),
    label: t("music.pips.playCount")
});

/** Who an entry is by, as a pip — absent when the tags name nobody. */
const artistPip = (entry: RankedEntry) =>
    entry.artist ? [{ icon: "artist", value: entry.artist, label: t("music.columns.artist") }] : [];

/**
 * The top fives, in the order a reader thinks of them — songs, the artists and albums they come
 * from, the genres, then the books — with the empty ones dropped (see the banner).
 *
 * An audiobook's pips are its TIME first, because that is what it is ranked by, and its
 * chapters second, named as chapters: "12×" beside a book reads as twelve times through it.
 */
const lists = computed<TopList[]>(() => {
    const { topSongs, topArtists, topAlbums, topGenres, topAudiobooks } = props.listening;
    const row = (entry: RankedEntry, pips: WidgetListItem["pips"]): WidgetListItem => ({
        id: entry.id,
        name: entry.name,
        href: entry.href,
        pips
    });

    return [
        { key: "songs", icon: "song", items: topSongs.map(e => row(e, [...artistPip(e), playsPip(e)])) },
        { key: "artists", icon: "artist", items: topArtists.map(e => row(e, [playsPip(e)])) },
        { key: "albums", icon: "album", items: topAlbums.map(e => row(e, [...artistPip(e), playsPip(e)])) },
        { key: "genres", icon: "genre", items: topGenres.map(e => row(e, [playsPip(e)])) },
        {
            key: "audiobooks",
            icon: "audiobook",
            items: topAudiobooks.map(e =>
                row(e, [
                    {
                        icon: "duration",
                        value: formatHoursOrMinutes(e.seconds ?? 0, locale.value),
                        label: t("history.year.pips.time")
                    },
                    {
                        icon: "track",
                        value: formatDecimals(e.plays, locale.value),
                        label: t("history.year.pips.chapters")
                    }
                ])
            )
        }
    ].filter(list => list.items.length > 0);
});
</script>

<template>
    <Head :title="title" />
    <!-- Outside the Container like every other page heading — the glowing border has to reach
         the window edge so its seam hides off-screen (see Container). -->
    <headline glow align="left">
        <icon name="calendar" :size="3" />
        {{ title }}
    </headline>
    <container>
        <p class="year__intro">{{ t("history.year.intro", { year: String(props.year) }) }}</p>

        <nav v-if="switchable" class="year__switcher" :aria-label="t('history.year.switcher')">
            <ul class="year__years">
                <li v-for="year in props.years" :key="year">
                    <Link
                        :href="`/history/year/${year}`"
                        class="btn"
                        :class="year === props.year ? 'btn-primary' : 'btn-default'"
                        :aria-current="year === props.year ? 'page' : undefined"
                    >
                        {{ year }}
                    </Link>
                </li>
            </ul>
        </nav>

        <card v-if="isEmpty">
            <p class="year__empty">{{ t("history.year.empty", { year: String(props.year) }) }}</p>
        </card>

        <widget-group v-else>
            <widget wide>
                <template #title>
                    <icon name="plays" />
                    {{ t("history.year.overview") }}
                </template>
                <stat-tiles :tiles="tiles" />
            </widget>

            <widget wide>
                <template #title>
                    <icon name="calendar" />
                    {{ t("history.year.months.title") }}
                </template>
                <month-chart :months="props.listening.months" />
            </widget>

            <widget v-for="list in lists" :key="list.key">
                <template #title>
                    <icon :name="list.icon" />
                    {{ t(`history.year.top.${list.key}`) }}
                </template>
                <widget-list :items="list.items" />
            </widget>
        </widget-group>
    </container>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/sizes" as s;

/* Every gap on the page is the card's own between-blocks gap, read from the component that
   defines it rather than minted here — the history page spaces its intro the same way. */
.year__intro {
    margin-block: 0 map.get(s.$c-card, "gap");
}

.year__switcher {
    margin-block-end: map.get(s.$c-card, "gap");
}

.year__years {
    display: flex;
    flex-wrap: wrap;

    padding: 0;
    margin: 0;
    gap: map.get(s.$c-card, "gap");

    list-style: none;
}

.year__empty {
    margin: 0;
}
</style>
