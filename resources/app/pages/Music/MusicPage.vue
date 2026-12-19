<script setup lang="ts">
/******************************************************************************
 * MusicPage
 * The Music browse area (/music, route `music`, behind auth; linked from the
 * header site menu). Lays out a wide collection-stats widget, the reader's own
 * continue-listening card, and four browse widgets — Albums, Artists, Genres, Songs —
 * in a WidgetGroup. The continue card is drawn only when one of its lists holds
 * something, so a reader who has played nothing yet meets no empty card. Each browse
 * widget toggles between latest, random and (for artists/genres/songs) a
 * "popular" set. The data arrives as Inertia props from MusicController; each
 * browse widget's full mode set is forwarded with `v-bind` (not key-by-key) so a
 * widget always receives every mode it supports — omitting a key here silently
 * drops that mode to the `latest` fallback in the widget.
 *****************************************************************************/
import { Head } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Container from "Components/UI/Container.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import AlbumsWidget from "Components/UI/Widget/Consumers/AlbumsWidget.vue";
import ArtistsWidget from "Components/UI/Widget/Consumers/ArtistsWidget.vue";
import ContinueWidget from "Components/UI/Widget/Consumers/ContinueWidget.vue";
import GenresWidget from "Components/UI/Widget/Consumers/GenresWidget.vue";
import SongsWidget from "Components/UI/Widget/Consumers/SongsWidget.vue";
import StatsWidget from "Components/UI/Widget/Consumers/StatsWidget.vue";
import WidgetGroup from "Components/UI/Widget/WidgetGroup.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs";
import type {
    AlbumEntry,
    ArtistEntry,
    CollectionStats,
    ContinueListening,
    GenreEntry,
    SongEntry,
    WidgetModes
} from "Types/music";

const { t } = useI18n();
const { setBreadcrumbs } = useBreadcrumbs();
// Top of the Music branch — one crumb, so the trail is just "home → Music".
setBreadcrumbs([{ labelKey: "header.siteMenu.music", icon: "music" }]);

const props = defineProps<{
    albums: WidgetModes<AlbumEntry>;
    artists: WidgetModes<ArtistEntry>;
    genres: WidgetModes<GenreEntry>;
    songs: WidgetModes<SongEntry>;
    stats: CollectionStats;
    /** The reader's own lists for the continue-listening card. */
    continueListening: ContinueListening;
}>();

/** Whether the continue-listening card has anything to offer — see the banner. */
const hasContinue = computed<boolean>(
    () =>
        props.continueListening.recent.length > 0 ||
        props.continueListening.audiobooks.length > 0 ||
        props.continueListening.yearAgo.length > 0
);
</script>

<template>
    <Head :title="t('header.siteMenu.music')" />
    <headline glow>
        <icon name="music" :size="3" />
        {{ t("header.siteMenu.music") }}
    </headline>

    <container>
        <widget-group>
            <stats-widget v-bind="stats" />
            <continue-widget v-if="hasContinue" v-bind="continueListening" />
            <albums-widget v-bind="albums" />
            <artists-widget v-bind="artists" />
            <genres-widget v-bind="genres" />
            <songs-widget v-bind="songs" />
        </widget-group>
    </container>
</template>
