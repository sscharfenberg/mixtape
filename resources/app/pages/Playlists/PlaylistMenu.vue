<script setup lang="ts">
/******************************************************************************
 * PlaylistMenu
 * The per-row actions menu on the playlists listing — everything you can do to one
 * playlist as a whole. Two items: "edit metadata", which opens the same form the playlist was
 * created through (Playlists/Metadata), and the export dialog, which is the same one its own
 * page opens. Delete / play / enqueue land here rather than as more buttons on the row, which
 * is the point of it being a menu.
 *
 * THE EXPORT ITEM RAISES AN EVENT WHERE THE EDIT ONE IS A LINK, and the asymmetry is the whole
 * of what this component knows about either: editing is a page, exporting is a dialog, and a
 * dialog per row would be one popover's worth of modal per playlist. The page owns it, so
 * there is one.
 *
 * It sits BESIDE the row's <a>, never inside it. An <a> may not contain interactive
 * content, and a <button> nested in one is not merely invalid markup — the click runs
 * the button and follows the link, and assistive tech announces one control where there
 * are two. So the row's anchor and this trigger are siblings; where the trigger sits
 * visually is the row's styling problem, not a reason to nest it.
 *
 * A MIX'S ENTRY USES IT TOO, with `base="/mixes"`: "edit" then opens the mix's rules, and there is
 * no export item — a mix exports from its own page, where its songs are in hand for the dialog's
 * Windows-1252 warning (the listing has no paths for a mix to warn from).
 *
 * `reference` is derived from the playlist's id, not left to PopOver's random default.
 * That default exists precisely so several popovers on a page do not collide, and a
 * listing is many popovers — but the id is already unique per row, and a STABLE
 * reference is one a test can name and one that survives a re-render (the random default
 * is regenerated on remount, so the DOM id a trigger points at would change under it).
 *****************************************************************************/
import { Link } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import PopOver from "Components/UI/PopOver.vue";

const props = withDefaults(
    defineProps<{
        /** The playlist or mix this menu acts on — its id keys the popover, its name names the trigger. */
        playlist: { id: string; name: string };
        /** Where it lives: a playlist's URLs, or a mix's — which also drops the export item. */
        base?: "/playlists" | "/mixes";
    }>(),
    { base: "/playlists" }
);

const emit = defineEmits<{
    /**
     * Ask the page to open the export dialog over this playlist. The dialog is the page's, so
     * it is one dialog rather than one per row.
     */
    export: [playlist: { id: string; name: string }];
}>();

const { t } = useI18n();

/**
 * DOM id of this row's popover, and the CSS anchor name its panel positions against.
 *
 * Prefixed rather than the bare uuid: PopOver builds a CSS `anchor-name` as "--" + this,
 * and a name that reads `--playlist-menu-<uuid>` says what it belongs to in devtools,
 * where a bare uuid says nothing.
 */
const reference = computed<string>(() => `playlist-menu-${props.playlist.id}`);

/**
 * Shut the menu, then ask the page for the export dialog.
 *
 * IN THAT ORDER, because a popover left open sits in the browser's top layer with the modal
 * over it — the reader closes the dialog and finds the menu still standing where they left it,
 * which reads as the press having failed.
 */
function closeAndExport(): void {
    document.getElementById(reference.value)?.hidePopover();
    emit("export", props.playlist);
}
</script>

<template>
    <!-- `--rounded --subtle`: the quiet variant, a flat grey pill rather than the site
         menu's navy gradient. The same pair SubjectMenu passes, and for the same reason —
         this trigger opens a PANEL's own menu, so it should sit quietly inside it. -->
    <pop-over
        icon="more"
        :reference="reference"
        class-string="popover-button--rounded popover-button--subtle"
        :ariaLabel="t('playlists.menu.actions', { name: playlist.name })"
        width="20ch"
    >
        <ul class="popover-list">
            <li>
                <!-- The metadata form, over this playlist. A real Inertia <Link>, so the visit is
                     client-side like every other navigation.

                     NO `prefetch`, AND THAT IS MEASURED. Warming two fields and no query looks
                     cheap, and it buys the flakiest failure this suite has had: a click that
                     outruns the hover timer sends its own request, so the prefetch is neither
                     cached nor consumed — and when its response lands, Inertia applies it to the
                     page you are NOW on (`Response.handlePrefetch()` calls `handle()` whenever
                     the URL matches the current location), which RE-CREATES the page component.
                     Caught at 10ms resolution: the `<form>` element replaced 20ms after a field
                     had been typed into, and the save then writing the value the server sent.

                     A form is the worst place to buy 150ms that way — the reader is about to sit
                     there for seconds, and the page being rebuilt underneath them costs their
                     caret and their typing. PlaylistMetadataPage's `useRemember` is the belt to
                     this braces — with it, a swap arriving from anywhere else is harmless too. -->
                <Link class="popover-list-item" :href="`${base}/${playlist.id}/edit`">
                    <icon name="settings" :size="1" />
                    {{ base === "/mixes" ? t("mixes.menu.edit") : t("playlists.menu.editMetadata") }}
                </Link>
            </li>
            <li v-if="base === '/playlists'">
                <!-- A button, not a link: the download is a dialog away rather than a page away,
                     and the three choices in front of it are what make the file usable on the
                     device it is for. The popover closes with the press, so the modal opens onto
                     the listing rather than through a menu still standing over it. -->
                <button type="button" class="popover-list-item" @click="closeAndExport">
                    <icon name="file_export" :size="1" />
                    {{ t("playlists.menu.export") }}
                </button>
            </li>
        </ul>
    </pop-over>
</template>
