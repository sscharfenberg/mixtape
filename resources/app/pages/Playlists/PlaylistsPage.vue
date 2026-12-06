<script setup lang="ts">
/******************************************************************************
 * PlaylistsPage
 * The Playlists area, reached at /playlists (route `playlists`, behind auth) and
 * linked from the header site menu (useSiteAreas). Lists the reader's OWN saved
 * playlists over a primary link to the create form, and under them the ones somebody else
 * lets them edit (docs/playlists.md → "Editing together").
 *
 * The create link sits ABOVE the list rather than at its end, because the empty
 * state is the normal first visit: a new account has no playlists, and the one
 * action the page offers should not be below a paragraph explaining why the page
 * is blank. It stays in the same place once the list fills, so it never moves.
 *
 * TWO LISTS, because only one of them is the reader's to arrange. Their own carry the grip
 * and the drag that persists their order; a shared playlist's order among the owner's lists is
 * the owner's business, so the second list is sorted by name on the server and has no grip.
 * Each entry also says whose it is in words (PlaylistEntry), so the split is never the only
 * thing telling the two apart. "Export all" covers the reader's own — what they keep; a shared
 * playlist exports from its own row.
 *
 * THE EXPORT DIALOG IS THE PAGE'S, not the row's. A row's menu and the "export all" button
 * both raise it, and there is one of it: a modal per row would be one dialog per playlist in
 * the DOM, all but one of them shut. The endpoint it is handed is what decides whether the
 * browser receives one .m3u or a .zip of every playlist.
 *
 * THE PATHS IT WARNS FROM ARE FETCHED WHEN IT OPENS, not carried by the page. They are an
 * OPTIONAL Inertia prop, so an ordinary visit costs nothing and the reader pays one partial
 * reload at the moment they ask for a dialog (PlaylistsController explains the trade). Nothing
 * waits on it: the dialog opens immediately and its warning appears when the paths land.
 *****************************************************************************/
import { Head, Link, router } from "@inertiajs/vue3";
import { computed, ref, useTemplateRef } from "vue";
import { useI18n } from "vue-i18n";
import Container from "Components/UI/Container.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs";
import type { ExportPreset } from "Types/exportPresets";
import type { MixEntry } from "Types/mixes";
import type { PlaylistEntry as PlaylistRow } from "Types/playlists";
import PlaylistExportModal from "./Playlist/PlaylistExportModal.vue";
import PlaylistEntry from "./PlaylistEntry.vue";
import { usePlaylistReorder } from "./usePlaylistReorder";

const props = defineProps<{
    /**
     * The reader's own playlists, in their own order — empty for a fresh account. Not called
     * `playlists`, which is the SHARED add-to-playlist offer this page must not shadow.
     */
    ownPlaylists: PlaylistRow[];
    /** Other people's playlists the reader may edit, by name — empty for most readers. */
    sharedPlaylists: PlaylistRow[];
    /** The reader's mixes, by name, each with how many songs its rules come to now (docs/mixes.md). */
    mixes: MixEntry[];
    /** What the export dialog's prefix field opens with when the reader keeps no presets. */
    exportPrefix: string;
    /** The same for its audiobook prefix field — where chapters live on the device. */
    exportAudiobookPrefix: string;
    /** The reader's export presets, for that dialog's picker — default first. */
    exportPresets: ExportPreset[];
    /**
     * Every playlist's track titles and paths, keyed by playlist id — what the dialog's
     * Windows-1252 warning is computed from.
     *
     * OPTIONAL, and absent on an ordinary visit: the server only evaluates it for a partial
     * reload naming it, which is what `openExport` asks for. Undefined therefore means "not
     * fetched yet" rather than "no tracks", and both render the same — no warning.
     */
    exportPaths?: Record<string, { name: string; path: string }[]>;
}>();

/**
 * The listing element, and the order the page actually renders.
 *
 * `entries` rather than the prop directly: a drag has to show before the server has agreed
 * to it, and an Inertia prop cannot be written. usePlaylistReorder owns that copy, keeps it
 * seeded from the prop, and persists whatever the reader does to it.
 */
const list = useTemplateRef<HTMLUListElement>("list");
const { entries, onEntryKeydown, shortcutLabel } = usePlaylistReorder(list, () => props.ownPlaylists);

const { t } = useI18n();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([{ labelKey: "header.siteMenu.playlists", icon: "playlist" }]);

/**
 * Which playlists the open export dialog covers, or null while it is shut.
 *
 * A LIST RATHER THAN AN ID, because the same dialog serves one playlist and all of them — its
 * endpoint and its wording both hang off how many are in here, and holding an id would need a
 * second flag beside it to say which mode it was in.
 */
const exporting = ref<PlaylistRow[] | null>(null);

/**
 * Open the dialog over some playlists, and ask the server for the paths it warns from.
 *
 * THE RELOAD IS FIRED AND NOT AWAITED. `exportPaths` is an optional prop, so this is the
 * request that makes it exist — but the dialog must open now: the reader pressed a menu item,
 * and a dialog that appeared a round trip later would read as a dropped click. The warning is a
 * computed over the prop, so it fills in by itself.
 *
 * `reload` FORCES `preserveState` and `preserveScroll` — its option type omits both, precisely
 * so a caller cannot turn them off — which is what keeps this ref, the dialog it has just
 * opened and the drag order alive across the round trip. A plain visit would rebuild the page
 * component and shut the dialog the instant it appeared.
 *
 * Asked once: the prop is undefined only until the first dialog fetches it, and the answer does
 * not go stale while the reader is on the page (adding tracks happens elsewhere).
 */
function openExport(playlists: PlaylistRow[]): void {
    exporting.value = playlists;

    if (props.exportPaths === undefined) {
        router.reload({ only: ["exportPaths"] });
    }
}

/**
 * The tracks of whichever playlists the dialog covers, flattened and DE-DUPLICATED BY PATH.
 *
 * The de-duplication is the load-bearing half, and only "export all" needs it: one track can sit
 * in three playlists, and the dialog's warning counts and names what it is given. Left flat, a
 * single unplayable file in three lists reads as "3 Titel enthalten Zeichen …: Björk, Björk,
 * Björk" — a count that is wrong about how many FILES are at risk and a list that repeats itself.
 * The path is the identity because it is what the warning is about.
 *
 * Empty until the paths arrive, and empty for a playlist with nothing in it — the warning treats
 * both the same, which is right: neither can name a track that will be missing.
 */
const exportingTracks = computed<{ name: string; path: string }[]>(() => {
    const seen = new Set<string>();

    return (exporting.value ?? [])
        .flatMap(playlist => props.exportPaths?.[playlist.id] ?? [])
        .filter(track => {
            if (seen.has(track.path)) return false;

            seen.add(track.path);

            return true;
        });
});

/**
 * Where the dialog submits: one playlist's own export, or the collection route that answers
 * with a .zip of every one of them.
 *
 * Read off the same list the dialog's wording is, so the two cannot disagree — a dialog saying
 * "all playlists" while posting to one playlist's URL is the failure this avoids by
 * construction.
 */
const exportEndpoint = computed<string>(() =>
    exporting.value?.length === 1 ? `/playlists/${exporting.value[0].id}/export` : "/playlists/export"
);

/**
 * Which edge the mixes heading's tab hugs. The page's headings alternate, starting on the left
 * with the reader's own playlists, so the mixes take the left again under a shared list (the
 * right-hand one) and the right when there is none — otherwise two tabs on one side would stack.
 */
const mixesAlign = computed<"left" | "right">(() => (props.sharedPlaylists.length ? "left" : "right"));
</script>

<template>
    <Head :title="t('header.siteMenu.playlists')" />
    <headline glow>
        <icon name="playlist" :size="3" />
        {{ t("header.siteMenu.playlists") }}
    </headline>

    <container>
        <p class="playlists__actions">
            <Link href="/playlists/create" class="btn btn-primary">
                <icon name="playlist" :size="1" />
                <span>{{ t("playlists.createLink") }}</span>
            </Link>

            <!-- Beside "new playlist" rather than inside the mixes list, so a reader with no mix
                 yet can find the way to make one. A plain link: it leads to a form, which is never
                 prefetched (CLAUDE.md). -->
            <Link href="/mixes/create" class="btn btn-default">
                <icon name="mix" :size="1" />
                <span>{{ t("mixes.createLink") }}</span>
            </Link>

            <!-- Only once there is more than one, which is the whole of its reason to exist: with
                 a single playlist it would hand over a .zip holding one file, where the row's own
                 menu hands over that file. Absent rather than disabled, since a control that
                 cannot do anything explains itself worse than no control. -->
            <button v-if="entries.length > 1" type="button" class="btn btn-default" @click="openExport(entries)">
                <icon name="file_export" :size="1" />
                <span>{{ t("playlists.exportAllLink") }}</span>
            </button>
        </p>

        <ul v-if="entries.length" ref="list" class="playlist__list">
            <playlist-entry
                v-for="(playlist, index) in entries"
                :key="playlist.id"
                :playlist="playlist"
                :index="index"
                reorderable
                :shortcut-label="shortcutLabel"
                @keydown="onEntryKeydown($event, index)"
                @export="openExport([playlist])"
            />
        </ul>

        <template v-else>
            <headline :size="3">{{ t("playlists.empty.headline") }}</headline>
            <p>{{ t("playlists.empty.text") }}</p>
        </template>
    </container>

    <!-- THE TWO LISTS BELOW ARE SECTIONS OF THE PAGE, so they open with the page's own heading:
         the glowing h2 the reader's playlists start under, OUTSIDE a container of its own because
         its border has to reach the window edge (see Container). Each section is a full-width
         block, so the heading inside it still does. The tabs alternate down the page, the run of
         headings the shares page has too — which side a heading takes depends on what is above
         it, so the mixes heading asks whether the shared list is there (`mixesAlign`). -->

    <!-- Somebody else's playlists the reader may edit. Absent entirely for a reader with none,
         which is most of them — an empty "shared with you" heading would announce a feature by
         its emptiness. No `ref` and no keydown: nothing here is the reader's to put in order. -->
    <section v-if="sharedPlaylists.length" class="playlists__shared" aria-labelledby="playlists-shared">
        <headline glow align="right" anchor-id="playlists-shared">
            <icon name="group" :size="3" />
            {{ t("playlists.sharedList.headline") }}
        </headline>
        <container>
            <p>{{ t("playlists.sharedList.text") }}</p>
            <ul class="playlist__list">
                <playlist-entry
                    v-for="(playlist, index) in sharedPlaylists"
                    :key="playlist.id"
                    :playlist="playlist"
                    :index="entries.length + index"
                    :reorderable="false"
                    @export="openExport([playlist])"
                />
            </ul>
        </container>
    </section>

    <!-- The reader's mixes: playlists that fill themselves from rules. Absent for a reader with
         none, like the shared list — "new mix" above is the way in. Not reorderable: a mix is
         found by its name, and its songs are ordered by its rules. The ring phase carries on
         from the lists above so the panels keep drifting rather than restarting. -->
    <section v-if="mixes.length" class="playlists__mixes" aria-labelledby="playlists-mixes">
        <headline glow :align="mixesAlign" anchor-id="playlists-mixes">
            <icon name="mix" :size="3" />
            {{ t("mixes.listHeadline") }}
        </headline>
        <container>
            <p>{{ t("mixes.listText") }}</p>
            <ul class="playlist__list">
                <playlist-entry
                    v-for="(mix, index) in mixes"
                    :key="mix.id"
                    :playlist="mix"
                    :index="entries.length + sharedPlaylists.length + index"
                    :reorderable="false"
                />
            </ul>
        </container>
    </section>

    <!-- Mounted only while open, like the dashboard's modals: the three fields then start from
         the reader's default preset every time rather than remembering the last export. -->
    <playlist-export-modal
        v-if="exporting"
        :endpoint="exportEndpoint"
        :count="exporting.length"
        :fallback-prefix="exportPrefix"
        :fallback-audiobook-prefix="exportAudiobookPrefix"
        :presets="exportPresets"
        :tracks="exportingTracks"
        @close="exporting = null"
    />
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/sizes" as s;

.playlists__actions {
    /* Two controls now — create, and export all — so they lay out rather than sit in running
       text, and wrap on a narrow screen instead of squeezing. */
    display: flex;
    align-items: center;
    flex-wrap: wrap;

    /* BETWEEN the two, the gap ActionPanel puts between the buttons in a detail page's hero —
       the token of the component that already answers "how far apart do two of these sit",
       which is what a page reads rather than minting a duplicate. Neighbouring haloes
       overlapping is what a row of these buttons looks like everywhere else in the app;
       `halo-clearance` below answers a different question and would push these 56px apart. */
    gap: map.get(s.$c-action-panel, "gap");

    /* UNDER them, the BUTTON's own clearance token rather than a spacing rung: the neon halo
       and its reflection paint well outside the button's box and take part in no layout, so
       this is the button's metric, not a gap the page chose. */
    margin-block: 0 map.get(s.$c-button, "halo-clearance");
}

/* A column of panels. The UA marker and padding go (normalize.css leaves lists alone). */
.playlist__list {
    display: flex;
    flex-direction: column;

    padding: 0;
    margin: 0;
    gap: map.get(s.$c-playlist, "list-gap");

    list-style: none;
}

/* A later list starts well clear of the panels above it, so its glowing heading reads as the
   start of a new list rather than as one more entry — the listing's own section gap. */
.playlists__shared,
.playlists__mixes {
    margin-block-start: map.get(s.$c-playlist, "section-gap");
}
</style>
