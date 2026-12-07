<script setup lang="ts">
/******************************************************************************
 * GenreSongs
 * The songs tab of the genre page — every music track tagged with this genre, in
 * the server-driven DataTable the listings use (sort / search / paginate all in
 * the URL). Lives beside GenrePage.vue because it is that page's own part, not a
 * shared component (CLAUDE.md → Pages).
 *
 * It is the ONE server-driven table on the page, and that is a constraint rather
 * than a coincidence: DataTableService reads `sort` / `dir` / `page` / `search`
 * UNPREFIXED and every tab renders at once, so a second one would drive this from
 * the same params. The albums tab is a plain Discography list for that reason.
 *
 * No GENRE column, for the same reason ArtistSongs has no artist one: every row
 * carries the genre whose page this is. ARTIST and ALBUM take that space, and both
 * link out — on a genre page those are the two facts that tell one row from the
 * next, and they are the row's only cells that lead somewhere other than the song.
 *
 * Newest first by default, then each record in its own running order — year desc,
 * then album, disc and track. Only the YEAR reverses, so track 1 still precedes
 * track 2 inside an album. ALBUM is in that chain without being one of the keys the
 * order is named for, and has to be: a genre routinely holds several records from
 * the same year, and without it their tracks interleave. See GenreController.
 *****************************************************************************/
import { Link } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import DataTable from "Components/DataTable/DataTable.vue";
import CoverImage from "Components/Music/CoverImage/CoverImage.vue";
import RatingCell from "Components/Music/RatingCell.vue";
import SelectionActions from "Components/Music/SelectionActions.vue";
import type { ColumnDef, TableResponse } from "Types/dataTable";
import { formatClock, formatFileSize, formatPosition } from "Utils/formatting";

/** One of the genre's songs, as GenreController's rowMapper shaped it — every value raw. */
export interface GenreSongRow {
    id: string;
    name: string;
    /** Disc number, or null for a rip whose files carry no disc tag. */
    disc: number | null;
    /** How many discs the row's album has — the denominator in "1/2". Null when it has no album. */
    discTotal: number | null;
    /** Track number within its disc, or null when untagged. */
    track: number | null;
    /** How many tracks share the row's disc — the denominator in "3/12". Null as above. */
    trackTotal: number | null;
    /** The performer, or null when the file credits nobody. */
    artist: string | null;
    /** That artist's own page, or null as above — which makes the cell plain text. */
    artistUrl: string | null;
    /** The album it is filed under, or null for a track belonging to no collection. */
    album: string | null;
    /** That album's own page, or null as above. */
    albumUrl: string | null;
    /** The album's release year, or null when untagged or absent. */
    year: number | null;
    /** Playing time in seconds. */
    duration: number | null;
    /** File size in bytes. */
    size: number | null;
    /** The reader's own stars for the song, 1–5, or null — drawn as their StarRating by `cell-rating`. */
    rating: number | null;
    /** The track's OWN embedded art, or null when the file carries none. */
    coverUrl: string | null;
    /** The song's detail page — makes the row clickable and backs the title link. */
    href: string;
}

defineProps<{
    /** The songs, as the server-driven table payload (rows + pagination + sort + search). */
    table: TableResponse<GenreSongRow>;
    /**
     * Where the table's own navigation goes — the genre page's URL. Passed in rather than
     * built here, so this component knows nothing about routes and the page keeps ownership
     * of its own address.
     */
    baseUrl: string;
}>();

const { t, locale } = useI18n();

/**
 * Column definitions for the table. A `computed` so the (already-translated) labels
 * re-evaluate on a locale switch.
 *
 * Reading order is the song, then who made it and where it sits — artist, album, year, and
 * where inside the record — then the file's own facts. That middle group is the table's
 * default sort, so the columns a reader would use to explain why the rows are grouped as
 * they are sit together.
 *
 * DISC is out of the CARD view while TRACK is in, the same split AlbumPage and ArtistSongs
 * make: the track number is the album's running order and worth having, while most albums
 * are one disc and "CD 1" repeated down every card is noise.
 */
const columns = computed<ColumnDef<GenreSongRow>[]>(() => [
    { key: "coverUrl", label: t("music.columns.cover"), width: "4rem", align: "center", cardMedia: true },
    { key: "name", label: t("music.columns.title"), sortable: true, visibleInCard: true, cardPrimary: true },
    { key: "artist", label: t("music.columns.artist"), sortable: true, visibleInCard: true },
    { key: "album", label: t("music.columns.album"), sortable: true, visibleInCard: true },
    { key: "year", label: t("music.columns.year"), sortable: true, align: "right" },
    { key: "disc", label: t("music.song.labels.disc"), sortable: true, align: "right" },
    { key: "track", label: t("music.song.labels.track"), sortable: true, visibleInCard: true, align: "right" },
    { key: "duration", label: t("music.columns.duration"), sortable: true, visibleInCard: true, align: "right" },
    { key: "size", label: t("music.song.labels.size"), sortable: true, visibleInCard: true, align: "right" },
    { key: "rating", label: t("music.columns.rating"), sortable: true, visibleInCard: true }
]);
</script>

<template>
    <data-table :columns="columns" :response="table" :base-url="baseUrl" :has-actions="false" selectable>
        <template #toolbar-actions>
            <selection-actions subject="song" />
        </template>
        <!-- `decorative`: the title is in the next cell, so naming the art again makes a
             screen reader read every row twice. -->
        <template #cell-coverUrl="{ row }">
            <cover-image :src="row.coverUrl" :title="row.name" size="small" decorative />
        </template>
        <template #cell-name="{ row }">
            <Link :href="row.href" class="genre-songs__title">{{ row.name }}</Link>
        </template>
        <!-- The two cells leading somewhere OTHER than where their row leads: the row opens
             the song, these open its performer and its album. Which is why they underline on
             hover as well as on focus — a cell that looks like its neighbours but navigates
             elsewhere is a trap. Plain text when the file names neither. -->
        <template #cell-artist="{ row }">
            <Link v-if="row.artistUrl" :href="row.artistUrl" class="genre-songs__link">{{ row.artist }}</Link>
            <template v-else>{{ row.artist }}</template>
        </template>
        <template #cell-album="{ row }">
            <Link v-if="row.albumUrl" :href="row.albumUrl" class="genre-songs__link">{{ row.album }}</Link>
            <template v-else>{{ row.album }}</template>
        </template>
        <!-- Both read as "position in its set" — "1/1", "3/12" — rather than a bare number,
             so a row says how far into the record it sits without the reader holding the
             album's length in their head. The denominator is dropped where it would lie (see
             formatPosition), and the cell is blank for an untagged file. -->
        <template #cell-disc="{ row }">{{ formatPosition(row.disc, row.discTotal) }}</template>
        <template #cell-track="{ row }">{{ formatPosition(row.track, row.trackTotal) }}</template>
        <template #cell-duration="{ row }">{{ formatClock(row.duration) }}</template>
        <template #cell-size="{ row }">{{ row.size === null ? "" : formatFileSize(row.size, locale) }}</template>
        <template #cell-rating="{ row }">
            <rating-cell subject="song" :subject-id="row.id" :name="row.name" :rating="row.rating" />
        </template>
        <template #empty>
            <p>{{ t("components.datatable.no_results") }}</p>
        </template>
    </data-table>
</template>

<style scoped lang="scss">
/* The title link deliberately does NOT look like a link — the whole row is the click
   target and already signals it. Same rule as every listing; see SongsPage for the
   reasoning, including why only focus draws an underline. */
.genre-songs__title {
    color: inherit;

    text-decoration: none;

    &:focus-visible {
        text-decoration: underline;
    }
}

/* The deliberate exception, and the same one AlbumPage and ArtistSongs make: these are the
   cells that do NOT share their row's destination, so they have to say so BEFORE being
   clicked — hence the underline on hover as well as on focus. Still `color: inherit`: on a
   genre page both columns are filled on nearly every row, and two columns of coloured names
   would outshout the titles the table is actually about. No transition, so no
   reduced-motion guard is needed — the underline appears at once, which is what a pointer
   affordance should do. */
.genre-songs__link {
    color: inherit;

    text-decoration: none;

    &:hover,
    &:focus-visible {
        text-decoration: underline;
    }
}
</style>
