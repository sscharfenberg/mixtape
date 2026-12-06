<script setup lang="ts">
/******************************************************************************
 * MixPage
 * One mix's page, at /mixes/{id} (route `mixes.show`) — what its rules say, and
 * the songs they come to right now (docs/mixes.md). Reached from the third list
 * on the Playlists page, so it lives in that area's folder beside the playlist
 * page it is shaped like.
 *
 * IT WEARS THE PLAYLIST PAGE'S SHAPE: the name in the glowing heading, a hero
 * with a fan of the mix's own sleeves and its facts, the two things a reader came
 * for (play it, queue it) in the ActionPanel, and below that the rows — drawn by
 * the playlist's own PlaylistTracks, read-only, so a listed song looks the same
 * wherever it is listed.
 *
 * BETWEEN THE HERO AND THE SONGS, THE RULES IN WORDS (MixRules). A playlist's
 * contents explain themselves — somebody put them there. A mix's do not, and
 * "why these fifty?" is the first thing a reader asks of one.
 *
 * THE SONGS ARE RESOLVED ON EVERY VISIT, so the page is always the mix as it
 * stands; nothing here keeps it up to date. "Draw again" is the one write that
 * changes WHICH songs a random mix holds without changing its rules, and it is
 * offered on a random mix only — the other orders have nothing to redraw.
 *
 * EDITING IS A PLAIN LINK, never prefetched: it leads to a form (CLAUDE.md →
 * never prefetch a link to a form).
 *****************************************************************************/
import { Head, Link, router } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import CoverSleeves from "Components/Music/CoverSleeves.vue";
import ShareButton from "Components/Music/ShareButton.vue";
import SubjectActions from "Components/Music/SubjectActions.vue";
import ActionPanel from "Components/UI/ActionPanel.vue";
import FactPair from "Components/UI/Card/FactPair.vue";
import Container from "Components/UI/Container.vue";
import Headline from "Components/UI/Headline.vue";
import HeroSection from "Components/UI/HeroSection.vue";
import Icon from "Components/UI/Icon.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs";
import type { ExportPreset } from "Types/exportPresets";
import type { MixRules as MixRuleSet, MixSort } from "Types/mixes";
import { formatDateTime, formatDuration } from "Utils/formatting";
import PlaylistDeleteModal from "../Playlist/PlaylistDeleteModal.vue";
import PlaylistExportModal from "../Playlist/PlaylistExportModal.vue";
import PlaylistTracks, { type PlaylistTrackRow } from "../Playlist/PlaylistTracks.vue";
import MixRules from "./MixRules.vue";

/** The mix itself, as MixController shaped it — every value raw. */
interface MixDetail {
    id: string;
    name: string;
    /** The blurb, or null when nobody wrote one. */
    description: string | null;
    /** The rules exactly as stored — only the ones that are set. */
    rules: MixRuleSet;
    /** Which songs it keeps and in what order. */
    sort: MixSort;
    /** The most songs it may hold. */
    size: number;
    /** How many songs its rules come to right now. */
    tracks: number;
    /** Their total playing time in raw seconds, or null when none carries one. */
    duration: number | null;
    /** ISO-8601 instant, formatted here. */
    createdAt: string | null;
    /** ISO-8601 instant of the last change, or null when nothing changed since it was made. */
    updatedAt: string | null;
}

const props = defineProps<{
    /** The mix being shown, with the facts its hero prints. */
    mix: MixDetail;
    /** The names behind the ids its genre and artist rules store, keyed by id. */
    ruleNames: { genres: Record<string, string>; artists: Record<string, string> };
    /** Its songs in its own order, each already a queue entry shaped like a playlist's row. */
    tracks: PlaylistTrackRow[];
    /** Up to three cover URLs for the hero's fan, one per record. */
    covers: string[];
    /** The export dialog's prefix when the reader keeps no presets. */
    exportPrefix: string;
    /** The reader's export presets, default first. */
    exportPresets: ExportPreset[];
}>();

const { t, locale } = useI18n();
const { setBreadcrumbs } = useBreadcrumbs();
// The mix's own crumb is its name, raw — data, not a key. The parent is the listing it came from.
setBreadcrumbs([
    { labelKey: "header.siteMenu.playlists", href: "/playlists", icon: "playlist" },
    { label: props.mix.name }
]);

/** How long the songs play, as a human breakdown — empty for none, which drops the tile. */
const playtime = computed<string>(() =>
    props.mix.duration === null || props.mix.duration === 0
        ? ""
        : formatDuration(props.mix.duration, (key, count) => t(`common.duration.${key}`, count))
);

/** An ISO-8601 instant in the reader's locale and timezone, or "" for none (FactPair's contract). */
const dateOf = (iso: string | null): string => formatDateTime(iso, locale.value) ?? "";

/** Whether the export dialog is open. Mounted only while it is. */
const exporting = ref(false);

/** Whether the delete confirmation is open. Mounted only while it is. */
const deleting = ref(false);

/** Whether a redraw is in flight, so the button cannot send a second one. */
const shuffling = ref(false);

/**
 * Draw the mix again — a new seed on the server, then the page redrawn from it.
 *
 * An Inertia visit rather than a fetch: every prop on this page changes with the draw (the songs,
 * the sleeves, the playing time), which is a page, not a value. `preserveScroll` keeps the reader
 * where they pressed it.
 */
function shuffle(): void {
    shuffling.value = true;
    router.post(
        `/mixes/${props.mix.id}/shuffle`,
        {},
        { preserveScroll: true, onFinish: () => (shuffling.value = false) }
    );
}
</script>

<template>
    <Head :title="mix.name" />
    <headline glow>
        <icon name="mix" :size="3" />
        {{ mix.name }}
    </headline>
    <container>
        <div class="mix-page">
            <hero-section unframed-cover>
                <!-- A mix has no artwork of its own either; three of its sleeves stand in, the
                     playlist page's reasoning. -->
                <template #cover><cover-sleeves :covers="covers" :title="mix.name" scale="hero" /></template>
                <template v-if="mix.description" #description>{{ mix.description }}</template>
                <template #metadata>
                    <!-- The count is unconditional: "0" is the answer when the rules match nothing,
                         and the empty list below says what to do about it. -->
                    <fact-pair :label="t('mixes.facts.tracks')" :value="String(mix.tracks)" icon="song" />
                    <fact-pair
                        v-if="playtime"
                        :label="t('playlists.facts.duration')"
                        :value="playtime"
                        icon="duration"
                    />
                    <!-- Which songs it keeps, and how many at most — together they say why the
                         count can be lower than the library's matches. -->
                    <fact-pair :label="t('mixes.facts.order')" :value="t(`mixes.sort.${mix.sort}`)" icon="sort" />
                    <fact-pair
                        :label="t('mixes.facts.size')"
                        :value="t('mixes.facts.sizeValue', { n: mix.size }, mix.size)"
                        icon="mix"
                    />
                    <fact-pair
                        v-if="dateOf(mix.createdAt)"
                        :label="t('playlists.facts.createdAt')"
                        :value="dateOf(mix.createdAt)"
                        icon="recent"
                    />
                    <fact-pair
                        v-if="dateOf(mix.updatedAt)"
                        :label="t('playlists.facts.updatedAt')"
                        :value="dateOf(mix.updatedAt)"
                        icon="refresh"
                    />
                </template>
                <!-- The playlist page's two rows: the panel for what a reader came for, the row
                     under it for what changes the mix or takes it somewhere else. `no-halo` on
                     everything standing on the hero's own surface (Button.vue). -->
                <template #actions>
                    <action-panel>
                        <subject-actions :tracks="tracks" />
                        <Button
                            variant="default"
                            no-halo
                            type="button"
                            v-tooltip="t('mixes.delete.tooltip')"
                            @click="deleting = true"
                        >
                            <icon name="delete" :size="1" />
                            <span>{{ t("mixes.delete.open") }}</span>
                        </Button>
                    </action-panel>
                    <!-- A plain link to the form, deliberately not prefetched — see the banner. -->
                    <Link :href="`/mixes/${mix.id}/edit`" class="btn btn-default btn--no-halo">
                        <icon name="settings" :size="1" />
                        <span>{{ t("mixes.detail.edit") }}</span>
                    </Link>
                    <!-- Random mixes only: the other orders are already decided by the library. The
                         tooltip says what the button cannot — a link sent out changes with it. -->
                    <Button
                        v-if="mix.sort === 'random'"
                        variant="default"
                        no-halo
                        type="button"
                        :disabled="shuffling"
                        v-tooltip="t('mixes.detail.shuffleHint')"
                        @click="shuffle"
                    >
                        <icon name="shuffle" :size="1" />
                        <span>{{ shuffling ? t("mixes.detail.shuffling") : t("mixes.detail.shuffle") }}</span>
                    </Button>
                    <Button
                        variant="default"
                        no-halo
                        type="button"
                        v-tooltip="t('playlists.export.tooltip')"
                        @click="exporting = true"
                    >
                        <icon name="file_export" :size="1" />
                        <span>{{ t("mixes.detail.export") }}</span>
                    </Button>
                    <!-- Shared like a playlist: a guest hears the mix as it stands on each visit. -->
                    <share-button subject="mix" :subject-id="mix.id" />
                </template>
            </hero-section>

            <mix-rules :rules="mix.rules" :names="ruleNames" />

            <!-- The playlist's own rows, read-only: no grip, no remove, the same play-from-here. -->
            <playlist-tracks
                v-if="tracks.length"
                :playlist-id="mix.id"
                :tracks="tracks"
                :editable="false"
                :label="t('mixes.detail.label')"
            />
            <p v-else>{{ t("mixes.detail.empty") }}</p>
        </div>
    </container>

    <!-- No `fallback-audiobook-prefix`: a mix holds songs only, so its dialog asks nothing
         about where audiobooks live. -->
    <playlist-export-modal
        v-if="exporting"
        :endpoint="`/mixes/${mix.id}/export`"
        :count="1"
        :fallback-prefix="exportPrefix"
        :presets="exportPresets"
        :tracks="tracks"
        @close="exporting = false"
    />

    <playlist-delete-modal v-if="deleting" :id="mix.id" :name="mix.name" kind="mix" @close="deleting = false" />
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/sizes" as s;

/* The page's blocks, spaced by the card gutter — the playlist page's rhythm. */
.mix-page {
    display: flex;
    flex-direction: column;

    gap: map.get(s.$c-card, "gap");
}
</style>
