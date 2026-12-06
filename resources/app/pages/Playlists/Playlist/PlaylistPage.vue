<script setup lang="ts">
/******************************************************************************
 * PlaylistPage
 * One playlist's detail page, at /playlists/{id} (route `playlists.show`) — where a row of
 * the Playlists listing leads. Nested under the listing's folder like the four Music detail
 * pages: the detail view lives inside the listing it came from, mirroring the URL.
 *
 * TWO blocks, the shape every detail page here has: the hero — the playlist's name, the
 * menu that acts on it as a whole, and a fan of a few of its covers — and below it the
 * entries themselves.
 *
 * THE FAN STANDS IN FOR ARTWORK A PLAYLIST DOES NOT HAVE. A playlist is a name over other
 * people's records, so there is nothing to photograph; three of its own sleeves, picked at
 * random per visit and fanned out (CoverSleeves, the same object the genre page's artist
 * cards lead with), say what is in it better than a placeholder would. It goes in the hero's
 * `#cover` slot, which is what puts it on the trailing edge — and when the playlist's tracks
 * carry no artwork at all the component renders a single placeholder, which is precisely
 * what makes the hero draw its dashed "no artwork on file" square around it.
 *
 * THE WHOLE PLAYLIST IS ALREADY HERE, unlike the Music detail pages, whose songs tables are
 * paginated and whose hero menus therefore fetch `queueTracks` on the first press. Every
 * entry of a playlist is on screen, so its queue payload IS the page's content — which is
 * why SubjectActions is handed the tracks rather than left to go back for them, and why each
 * row can carry its own play button (PlaylistController says the same from its end).
 *
 * IT WEARS THE MUSIC DETAIL PAGES' SHAPE: the name heads the page in the glowing <Headline>
 * every listing and detail page wears, the hero is left doing the one thing only it can — the
 * sleeves and the facts — and the two verbs are visible buttons in an ActionPanel rather than
 * entries behind a "…" popover. A page's two most likely actions should not need discovering.
 *****************************************************************************/
import { Head, Link } from "@inertiajs/vue3";
import { computed, ref, useTemplateRef } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import CoverSleeves from "Components/Music/CoverSleeves.vue";
import PlayCountFacts from "Components/Music/PlayCountFacts.vue";
import ShareButton from "Components/Music/ShareButton.vue";
import SubjectActions from "Components/Music/SubjectActions.vue";
import ActionPanel from "Components/UI/ActionPanel.vue";
import FactPair from "Components/UI/Card/FactPair.vue";
import Container from "Components/UI/Container.vue";
import Headline from "Components/UI/Headline.vue";
import HeroSection from "Components/UI/HeroSection.vue";
import Icon from "Components/UI/Icon.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs";
import { useToast } from "Composables/useToast";
import type { ExportPreset } from "Types/exportPresets";
import type { PlaylistAccess } from "Types/playlists";
import { formatDateTime, formatDuration } from "Utils/formatting";
import PlaylistDeleteModal from "./PlaylistDeleteModal.vue";
import PlaylistExportModal from "./PlaylistExportModal.vue";
import PlaylistTracks, { type PlaylistTrackRow } from "./PlaylistTracks.vue";

/** The playlist itself, as PlaylistController shaped it — every value raw. */
interface PlaylistDetail {
    id: string;
    name: string;
    /** The blurb, or null when nobody wrote one (the server stores "" as null). */
    description: string | null;
    /** How many entries it holds. 0 is the normal state right after creating one. */
    tracks: number;
    /** Total playing time in raw seconds, or null when it plays for no time at all. */
    duration: number | null;
    /** ISO-8601 instant, formatted here — the server knows neither the locale nor the timezone. */
    createdAt: string | null;
    /** ISO-8601 instant of the last change, or null when nothing has happened since it was created. */
    updatedAt: string | null;
}

const props = defineProps<{
    /** The playlist being shown, with the four numbers its hero prints. */
    playlist: PlaylistDetail;
    /**
     * Whose it is from where the reader stands — the "owned by you" / "shared by" tile, and
     * whether "delete" is offered at all (to the owner only; the server refuses anybody else
     * regardless).
     */
    access: PlaylistAccess;
    /** Its entries, in the reader's own order, each already a queue entry. */
    tracks: PlaylistTrackRow[];
    /**
     * How often this playlist has been listened to: the reader's own listens and everybody
     * else's, as listening events (App\Services\Player\PlayCounts). Its own prop rather than
     * a member of `playlist` because PlayCountFacts refreshes exactly this key in place when a
     * track finishes. Raw counts — a zero is something the tiles leave unsaid.
     */
    plays: { own: number; others: number };
    /**
     * What the export modal's prefix field opens with when the reader keeps no presets, from
     * config via the controller.
     */
    exportPrefix: string;
    /** The same for the modal's audiobook prefix field — where chapters live on the device. */
    exportAudiobookPrefix: string;
    /**
     * The reader's own export presets, for the modal's picker — default first, then by name,
     * the same order /dashboard/export-presets lists them in. Empty is normal and is what
     * makes the fallback above matter.
     */
    exportPresets: ExportPreset[];
    /**
     * Up to three cover URLs for the hero's fan, picked at random per request and one per
     * album (PlaylistController::fannedCovers). Empty when nothing in the playlist carries
     * artwork, which renders as the hero's dashed placeholder.
     */
    covers: string[];
}>();

const { t, locale } = useI18n();
const { setBreadcrumbs } = useBreadcrumbs();
// The playlist's own crumb is a raw label, not a key — its name is data. The parent chip is
// the listing this row came from, matching the trail the Music detail pages set.
setBreadcrumbs([
    { labelKey: "header.siteMenu.playlists", href: "/playlists", icon: "playlist" },
    { label: props.playlist.name }
]);

/**
 * How long the playlist plays, as a human breakdown ("1 Stunde, 12 Minuten").
 *
 * `formatDuration` rather than `formatClock`, and the same call the listing's row makes so
 * the two agree: a total is read as an amount of time, not as a position on a timeline, and
 * it grows an hours part on its own for a long playlist while still saying plain minutes for
 * a short one. The ROWS below use `formatClock`, deliberately — a single track's length is
 * read against a timeline.
 *
 * Empty for a playlist that plays for no time, which drops the tile: the server sends null
 * there, and "0 Sekunden" beside a track count of 0 says nothing twice.
 */
const playtime = computed<string>(() =>
    props.playlist.duration === null || props.playlist.duration === 0
        ? ""
        : formatDuration(props.playlist.duration, (key, count) => t(`common.duration.${key}`, count))
);

/**
 * An ISO-8601 instant in the reader's locale and timezone.
 *
 * Returns "" rather than null for a missing or unparseable one, because that is FactPair's
 * caller contract: an empty value is a tile the caller should not render, and `v-if` on ""
 * reads the same as on null without a second type.
 */
const dateOf = (iso: string | null): string => formatDateTime(iso, locale.value) ?? "";

/** The ownership tile's value: "owned by you", or whose it is. */
const ownership = computed<string>(() =>
    props.access.owned ? t("playlists.ownership.owned") : t("playlists.ownership.shared", { owner: props.access.owner })
);

/** Whether the export modal is open. Mounted only while it is, like the dashboard's. */
const exporting = ref(false);

/** Whether the delete confirmation is open. Mounted only while it is, like the export one. */
const deleting = ref(false);

/**
 * The list, so the hero's Sort button can reach the verb it exposes.
 *
 * The list owns the order — it must, since a drag has to show before the server agrees — and
 * the button that sorts it lives in the hero, one component up. Reaching down for a verb is
 * the smaller seam than lifting the order into this page and drilling it back with an event
 * per gesture; PlaylistTracks' `defineExpose` says the same from its side.
 */
const rows = useTemplateRef<InstanceType<typeof PlaylistTracks>>("rows");

const { addToast } = useToast();

/**
 * Put the playlist in file order.
 *
 * NO SPINNER AND NOTHING TO WAIT FOR, which is the point: the rows carry their own `path`, so
 * the new order is worked out and rendered inside this click, and the PUT that records it is
 * the same background write a drag does. The alternative — ask the server to sort, wait, and
 * re-render — is a round trip in front of an answer the page already had.
 *
 * The toast is what makes the change legible. A list that silently rearranges itself is hard
 * to read as a result of the button just pressed, and the two outcomes are genuinely
 * different: a playlist that was ALREADY in file order changes nothing, and saying so is more
 * honest than a success message about work that did not happen.
 */
function sort(): void {
    const moved = rows.value?.sortByPath() ?? false;

    addToast(t(moved ? "playlists.sort.done" : "playlists.sort.already"), moved ? "success" : "info", 3000);
}
</script>

<template>
    <Head :title="playlist.name" />
    <!-- Outside the Container like every other page heading — its glowing border has to reach
         the window edge so the seam hides off-screen (see Container). -->
    <headline glow>
        <icon name="playlist" :size="3" />
        {{ playlist.name }}
    </headline>
    <container>
        <div class="playlist-page">
            <!-- `unframed-cover`: the fan is a fixed size, so the hero's 240px square would
                 reserve height it cannot fill — see the prop. -->
            <hero-section unframed-cover>
                <!-- Not artwork, but where artwork would be — see the banner. `hero` scale:
                     a card's 96px sleeves read as an afterthought in a panel this wide. -->
                <template #cover><cover-sleeves :covers="covers" :title="playlist.name" scale="hero" /></template>
                <!-- No #title and no #menu: the name heads the page in the <Headline> above,
                     and the two verbs that were behind the menu are visible buttons in #actions
                     now — the same move the four Music heroes made (see the banner). -->
                <!-- Only when somebody wrote one. Between the title and the facts, because it
                     says what the playlist IS and the numbers only describe it. -->
                <template v-if="playlist.description" #description>{{ playlist.description }}</template>
                <!-- The same four facts the listing's row carries, so a playlist reads the
                     same in both places. Only the track count is unconditional: a count of 0
                     is an answer about the playlist, where the other three are facts that can
                     genuinely be absent — nothing to play, and nothing changed since it was
                     made. -->
                <template #metadata>
                    <!-- FIRST, because it changes what every button below means: on somebody
                         else's playlist "delete" is not offered, and anything changed here
                         changes it for its owner too. Said on the reader's own as well, so it
                         is a fact the hero always states rather than an exception. -->
                    <fact-pair
                        :label="t('playlists.ownership.label')"
                        :value="ownership"
                        :icon="access.owned ? 'account' : 'group'"
                    />
                    <!-- Only when somebody besides the owner edits it. -->
                    <fact-pair
                        v-if="access.collaborators > 0"
                        :label="t('playlists.ownership.collaborators')"
                        :value="t('playlists.ownership.collaboratorsValue', { n: access.collaborators }, access.collaborators)"
                        icon="group"
                    />
                    <fact-pair :label="t('playlists.facts.tracks')" :value="String(playlist.tracks)" icon="song" />
                    <fact-pair
                        v-if="playtime"
                        :label="t('playlists.facts.duration')"
                        :value="playtime"
                        icon="duration"
                    />
                    <fact-pair
                        v-if="dateOf(playlist.createdAt)"
                        :label="t('playlists.facts.createdAt')"
                        :value="dateOf(playlist.createdAt)"
                        icon="recent"
                    />
                    <fact-pair
                        v-if="dateOf(playlist.updatedAt)"
                        :label="t('playlists.facts.updatedAt')"
                        :value="dateOf(playlist.updatedAt)"
                        icon="refresh"
                    />
                    <!-- Last, and only when there is something to say: what has actually been
                         listened to comes after what the playlist IS. The same component and
                         the same position the four Music detail pages use. -->
                    <play-count-facts :plays="plays" subject="playlist" />
                </template>
                <!-- TWO ROWS, as on the Music detail pages: the tinted ActionPanel for what a
                     reader came for — play it, queue it — and under it the actions that change
                     or export the thing those facts have just identified. Handed the tracks, so
                     neither verb costs a request (see the banner).

                     `no-halo` on both of the lower pair, added with the rest of this treatment:
                     they stand on the hero's own surface rather than on the page, and a neon
                     pool spilling across it reads as a smudge (Button.vue). The panel's buttons
                     are already drawn that way. -->
                <template #actions>
                    <action-panel>
                        <subject-actions :tracks="tracks" />
                        <!-- THE ONE DESTRUCTIVE VERB, and it sits in the panel rather than on
                             the row below — a deliberate exception to what ActionPanel's
                             banner says it holds. Offered to the OWNER only: it is the one
                             thing a collaborator may not do (DeletePlaylistRequest), and a
                             button that could only answer "no" is worse than none. The lower row is for the
                             actions that take the playlist somewhere ELSE: export it, share
                             it. Deleting does not take it anywhere, it ends it, and grouping
                             that with "share" would put the most consequential button on the
                             page in the quietest row.
                             `no-halo` like every other button standing on the hero's own
                             surface, per Button.vue. -->
                        <Button
                            v-if="access.owned"
                            variant="default"
                            no-halo
                            type="button"
                            v-tooltip="t('playlists.delete.tooltip')"
                            @click="deleting = true"
                        >
                            <icon name="delete" :size="1" />
                            <span>{{ t("playlists.delete.open") }}</span>
                        </Button>
                    </action-panel>
                    <!-- BOTH LOWER BUTTONS CARRY A TOOLTIP, because both labels name a verb whose meaning is a decision the reader
                         cannot see: "export" says nothing about .m3u, about which of the two
                         shapes it can write, or about the device it is for, and "sort" does not
                         say by WHAT — and sorting a hand-made list by the wrong key is the one
                         action on this page that silently discards something the reader
                         arranged. The directive rather than the Tooltip wrapper, since neither
                         button ever disables itself; a disabled control emits no mouse events
                         and its hint would simply never appear (WidgetFooter documents that
                         trap). -->
                    <Button
                        variant="default"
                        no-halo
                        type="button"
                        v-tooltip="t('playlists.export.tooltip')"
                        @click="exporting = true"
                    >
                        <icon name="file_export" :size="1" />
                        <span>{{ t("playlists.export.open") }}</span>
                    </Button>
                    <!-- No spinner and no disabled state: the sort happens in this click — see
                         `sort()`. A button that cannot be pressed twice would be describing a
                         wait that does not exist. -->
                    <Button
                        variant="default"
                        no-halo
                        type="button"
                        v-tooltip="t('playlists.sort.tooltip')"
                        @click="sort"
                    >
                        <icon name="sort" :size="1" />
                        <span>{{ t("playlists.sort.open") }}</span>
                    </Button>
                    <!-- SHARE IT, exactly as an album or an artist is shared — the same button,
                         the same modal, the same `/s/` link. It
                         belongs in this lower row rather than in the panel above for the reason
                         the Music heroes put it there: the panel holds what a reader came to do
                         with the music, and these three take the playlist somewhere else.
                         Offered unconditionally here because a reader can only open a
                         playlist they may edit (ShowPlaylistRequest 404s on anybody else's),
                         and every editor may share it — the same question the server asks of
                         the share. -->
                    <share-button subject="playlist" :subject-id="playlist.id" />
                    <!-- THE WAY TO THE EDIT PAGE, after share, for anybody who can open this
                         page — every reader here may edit (see share, above). A link drawn as a
                         button, as on the mix page, because it goes somewhere rather than doing
                         something here. NOT PREFETCHED: it leads to a form, and a late prefetch
                         landing on that form re-creates it under the reader's typing (CLAUDE.md;
                         PlaylistMenu's entry to the same page says what was measured). The
                         tooltip names what the label does not: who edits it with you is
                         decided there too. -->
                    <Link
                        :href="`/playlists/${playlist.id}/edit`"
                        class="btn btn-default btn--no-halo"
                        v-tooltip="t('playlists.edit.tooltip')"
                    >
                        <icon name="settings" :size="1" />
                        <span>{{ t("playlists.edit.open") }}</span>
                    </Link>
                </template>
            </hero-section>

            <!-- The id goes down with the entries because the list owns its own reordering,
                 and the PUT that persists it is nested under this playlist. `ref` so the hero's
                 Sort button can reach the verb it exposes. -->
            <playlist-tracks ref="rows" :playlist-id="playlist.id" :tracks="tracks" />
        </div>
    </container>

    <!-- Mounted only while open, like the dashboard's modals: the form's three fields then
         start from the reader's default preset — or, with no presets, from the configured
         prefix — every time, rather than remembering the last export. -->
    <playlist-export-modal
        v-if="exporting"
        :endpoint="`/playlists/${playlist.id}/export`"
        :count="1"
        :fallback-prefix="exportPrefix"
        :fallback-audiobook-prefix="exportAudiobookPrefix"
        :presets="exportPresets"
        :tracks="tracks"
        @close="exporting = false"
    />

    <!-- Same treatment, and for a sharper reason than the export's: a confirmation that
         remembered it had been opened before would be a dialog whose button is already
         one press closer than the reader left it. -->
    <playlist-delete-modal
        v-if="deleting && access.owned"
        :id="playlist.id"
        :name="playlist.name"
        @close="deleting = false"
    />
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/sizes" as s;

/* Stacks the page's blocks and spaces them, taking the CardGroup's own gutter
   (s.$c-card "gap") so the rhythm down the page matches the rhythm between two cards — the
   same rule, for the same reason, as the four Music detail pages. */
.playlist-page {
    display: flex;
    flex-direction: column;

    gap: map.get(s.$c-card, "gap");
}
</style>
