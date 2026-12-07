<script setup lang="ts">
/******************************************************************************
 * ArtistSongs
 * The songs tab of the artist page — every music track crediting this artist, in
 * the server-driven DataTable the listings use (sort / search / paginate all in
 * the URL). Lives beside ArtistPage.vue because it is that page's own part, not a
 * shared component (CLAUDE.md → Pages), and pairs with the shared Discography as the
 * other half of the same catalogue.
 *
 * It IS a DataTable where the discography tab deliberately is not, because the two
 * sets are different sizes: an artist can have hundreds of songs (406 is the
 * collection's current worst case, and 42 artists are over one page), so this one
 * needs real paging where a handful of albums does not. The consequence worth
 * knowing is that this component OWNS the page's query params — DataTableService
 * reads them unprefixed, so a second server-driven table on the page would drive
 * this one from the same `sort` / `dir` / `page` / `search`. See ArtistController.
 *
 * THE ARTIST COLUMN IS CONDITIONAL, on `showArtist` — the server's answer to "is anything
 * credited to this artist performed by somebody else?" (ArtistController::hasGuestCredits).
 * Most artists perform their whole catalogue, and there the column could only repeat the name
 * in the hero down every row; the ones it is for are a band whose collaborations tag as a
 * separate artist ("Bring Me The Horizon feat. BABYMETAL") and a compilation owner whose rows
 * name the individual performers, where without it the table says who nothing is by. The
 * decision is the WHOLE catalogue's, not this page of rows', so the column cannot appear and
 * vanish as a reader sorts or pages.
 *
 * The default order is the catalogue's own — newest year first, then album, disc and
 * track — so the tab opens on the most recent record and reads as a catalogue rather
 * than a bag of songs. Only the YEAR reverses: track 1 still precedes track 2 inside
 * each album, which is what makes it readable rather than merely backwards. That is
 * also what makes the disc and track columns worth their width here — they are the
 * reason consecutive rows sit in the order they do. See ArtistController.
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

/** One of the artist's songs, as ArtistController's rowMapper shaped it — every value raw. */
export interface SongRow {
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
    /** Who performs it — normally the artist whose page this is. Null for a file crediting nobody. */
    artist: string | null;
    /**
     * That performer's own page, or null when the file credits nobody. A third destination:
     * the row opens the song and the album cell opens the album (see the `#cell-artist` slot).
     */
    artistUrl: string | null;
    /** The album it is filed under, or null for a track belonging to no collection. */
    album: string | null;
    /** That album's release year, or null when the album is untagged or absent. */
    year: number | null;
    /**
     * That album's own page, or null when the track belongs to no collection. A different
     * destination from the row's own `href`, which is what makes the album cell a real link.
     */
    albumUrl: string | null;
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

const props = defineProps<{
    /** The songs, as the server-driven table payload (rows + pagination + sort + search). */
    table: TableResponse<SongRow>;
    /**
     * Whether to draw the ARTIST column — see the banner. Server-decided over the whole
     * catalogue rather than read off the rows in view, so it holds still across paging.
     */
    showArtist: boolean;
    /**
     * Where the table's own navigation goes — the artist page's URL. Passed in rather than
     * built here, so this component knows nothing about routes and the page keeps ownership
     * of its own address.
     */
    baseUrl: string;
}>();

const { t, locale } = useI18n();

/**
 * Column definitions for the table. A `computed` so the (already-translated) labels
 * re-evaluate on a locale switch — and so the conditional ARTIST column follows `showArtist`.
 *
 * Reading order is the song, then WHO it is by where that varies, then the album context
 * that places it — which album, from when, and where inside it — then the file's own facts.
 * That middle group is the table's default sort (year, album, disc, track), so the columns a
 * reader would use to explain why the rows are grouped as they are sit together.
 *
 * DISC is out of the CARD view while TRACK is in, the same split AlbumPage makes: the
 * track number is the album's running order and worth having, while most albums are one
 * disc and "CD 1" repeated down every card is noise. The desktop table keeps both, where a
 * narrow numeric column costs nothing.
 */
const columns = computed<ColumnDef<SongRow>[]>(() => [
    { key: "coverUrl", label: t("music.columns.cover"), width: "4rem", align: "center", cardMedia: true },
    { key: "name", label: t("music.columns.title"), sortable: true, visibleInCard: true, cardPrimary: true },
    ...(props.showArtist
        ? [{ key: "artist", label: t("music.columns.artist"), sortable: true, visibleInCard: true } as ColumnDef<SongRow>]
        : []),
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
    <!-- `base-url` is the artist page, so sorting / paging / searching navigate back there
         with the state in the URL — the same server-driven contract the listings use. Note
         the open TAB is not in that URL: reloading a sorted songs view lands on the albums
         tab again, which is the trade for keeping tab state out of the query string. -->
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
            <Link :href="row.href" class="artist-songs__title">{{ row.name }}</Link>
        </template>
        <!-- Present only when the column is (see `showArtist`); an unused slot costs nothing.
             Like the album cell below it, this navigates somewhere other than its row does, so
             it underlines on hover as well as on focus. -->
        <template #cell-artist="{ row }">
            <Link v-if="row.artistUrl" :href="row.artistUrl" class="artist-songs__artist">{{ row.artist }}</Link>
            <template v-else>{{ row.artist }}</template>
        </template>
        <!-- A cell leading somewhere OTHER than where its row leads: the row opens the
             song, this opens the album. Which is why it underlines on hover as well as on
             focus — a cell that looks like its neighbours but navigates elsewhere is a trap.
             Plain text when the track belongs to no collection. -->
        <template #cell-album="{ row }">
            <Link v-if="row.albumUrl" :href="row.albumUrl" class="artist-songs__album">{{ row.album }}</Link>
            <template v-else>{{ row.album }}</template>
        </template>
        <!-- Both read as "position in its set" — "1/1", "3/12" — rather than a bare number,
             so a row says how far into the record it sits without the reader holding the
             album's length in their head. The denominator is dropped where it would lie
             (see formatPosition), and the whole cell is blank for an untagged file. -->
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
.artist-songs__title {
    color: inherit;

    text-decoration: none;

    &:focus-visible {
        text-decoration: underline;
    }
}

/* The deliberate exception to the rule above, and the same one AlbumPage makes for its
   artist cell: these are the links that do NOT share their row's destination — the row
   opens the song, these open the album and the performer. So they have to say so BEFORE
   they are clicked, hence the underline on hover as well as on focus. Still `color:
   inherit`: on a prolific artist both cells are filled on every row, and two columns of
   coloured names would outshout the titles the table is actually about. No transition, so
   no reduced-motion guard is needed — the underline appears at once, which is what a
   pointer affordance should do. */
.artist-songs__album,
.artist-songs__artist {
    color: inherit;

    text-decoration: none;

    &:hover,
    &:focus-visible {
        text-decoration: underline;
    }
}
</style>
