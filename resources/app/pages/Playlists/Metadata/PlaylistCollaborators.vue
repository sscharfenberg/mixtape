<script setup lang="ts">
/******************************************************************************
 * PlaylistCollaborators
 * The edit page's "editing together" section — who besides its owner may edit this playlist,
 * a way to add somebody, and a way to take somebody off or to leave
 * (docs/playlists.md → "Editing together").
 *
 * ON THE EDIT PAGE, not the playlist's own page, because it is a form: the detail page is
 * prefetched from the listing, and a prefetched page that holds a form loses what is typed
 * into it (the rule in CLAUDE.md). The edit page is the one reached without a prefetch, and it
 * is where a reader already goes to change the playlist as a whole.
 *
 * WHO MAY PRESS WHAT is the server's to enforce and this component's to draw honestly:
 * anybody here may add a person; the owner sees "remove" beside everybody, and a collaborator
 * sees only "leave", beside their own name. Both tooltips say the consequence the button does
 * not — the links that person shared from this playlist stop working
 * (PlaylistCollaboratorController::destroy).
 *
 * The OWNER heads the list as a row of its own, not a collaborator: they cannot be removed,
 * and a list that left them out would read as though the playlist belonged to nobody. That row
 * is also why there is no "nobody yet" sentence: a list holding the owner alone already says it.
 *
 * Both writes are ordinary Inertia visits: the server redirects back, flashes the outcome for
 * the toast bridge, and re-sends `access` — so the list redraws itself from the answer rather
 * than from a guess. A collaborator who leaves is redirected to the listing instead.
 *****************************************************************************/
import { Form, router, usePage } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import FormInput from "Components/Form/FormInput.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import FormRow from "Components/Form/FormRow.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import type { PlaylistAccess, PlaylistPerson } from "Types/playlists";

const props = defineProps<{
    /** The playlist's id — the URL both writes go to. */
    playlistId: string;
    /** Whose it is and who edits it with them, with `people` (the edit page always sends it). */
    access: PlaylistAccess;
}>();

const { t } = useI18n();
const page = usePage();

/** The username being typed into the add form, cleared once the person is added. */
const name = ref("");

/** The entry whose removal is in flight, so its button cannot be pressed twice. */
const removing = ref<string | null>(null);

/** The signed-in reader's id — what decides which row is "you". */
const me = computed<string | undefined>(() => page.props.auth.user?.id);

/** A name as the list shows it: "(you)" after the reader's own. */
const shown = (person: { id?: string; name: string }, isMe: boolean): string =>
    isMe ? t("playlists.collaborators.you", { name: person.name }) : person.name;

/**
 * Whether this row offers a button, and which: the owner may remove anybody, a collaborator
 * may only leave. Null for a row with nothing the reader may do to it.
 */
const actionFor = (person: PlaylistPerson): "remove" | "leave" | null =>
    person.id === me.value ? "leave" : props.access.owned ? "remove" : null;

/**
 * Take a person off — or, on the reader's own row, leave.
 *
 * `preserveScroll` so the page does not jump to the top when the list redraws; leaving lands
 * on the listing (the server's redirect), where scroll is moot.
 */
function remove(person: PlaylistPerson): void {
    removing.value = person.id;
    router.delete(`/playlists/${props.playlistId}/collaborators/${person.id}`, {
        preserveScroll: true,
        onFinish: () => (removing.value = null)
    });
}
</script>

<template>
    <section class="playlist-collaborators" aria-labelledby="playlist-collaborators">
        <headline :size="3" anchor-id="playlist-collaborators" glow>
            <icon name="group" />
            {{ t("playlists.collaborators.headline") }}
        </headline>
        <!-- ONE FORM FOR THE WHOLE SECTION, so the list of people sits in the same label/field
             grid as the field that adds to it rather than running the container's full width
             beside a form that does not. The remove buttons inside it are `type="button"`
             visits of their own and never submit it.

             `reset-on-success` and the v-model cleared on success, for the reason
             DashboardPassword gives: the DOM reset alone only covers fields <Form> can see as
             changed. -->
        <Form
            :action="`/playlists/${playlistId}/collaborators`"
            method="post"
            class="form"
            reset-on-success
            :options="{ preserveScroll: true }"
            @success="name = ''"
            #default="{ errors, processing }"
        >
            <form-legend :items="[{ slot: 'intro', icon: 'info' }]">
                <template #intro>{{ t("playlists.collaborators.intro") }}</template>
            </form-legend>

            <form-row :label="t('playlists.collaborators.peopleLabel')">
                <ul class="playlist-collaborators__list" :aria-label="t('playlists.collaborators.listLabel')">
                    <li class="playlist-collaborators__person">
                        <icon name="account" :size="1" />
                        <span class="playlist-collaborators__name">
                            {{ shown({ name: access.owner }, access.owned) }}
                        </span>
                        <span class="playlist-collaborators__tag">{{ t("playlists.collaborators.ownerTag") }}</span>
                    </li>
                    <li v-for="person in access.people ?? []" :key="person.id" class="playlist-collaborators__person">
                        <icon name="group" :size="1" />
                        <span class="playlist-collaborators__name">{{ shown(person, person.id === me) }}</span>
                        <!-- `no-halo`: a row of a list, with the add field right under it — a neon
                             pool spilling across that field reads as a smudge (Button.vue). -->
                        <Button
                            v-if="actionFor(person)"
                            variant="default"
                            no-halo
                            type="button"
                            :disabled="removing === person.id"
                            :aria-label="
                                actionFor(person) === 'remove'
                                    ? t('playlists.collaborators.removeLabel', { name: person.name })
                                    : undefined
                            "
                            v-tooltip="
                                actionFor(person) === 'remove'
                                    ? t('playlists.collaborators.removeTooltip', { name: person.name })
                                    : t('playlists.collaborators.leaveTooltip')
                            "
                            @click="remove(person)"
                        >
                            <icon name="close" :size="1" />
                            <span>
                                {{
                                    actionFor(person) === "remove"
                                        ? t("playlists.collaborators.remove")
                                        : t("playlists.collaborators.leave")
                                }}
                            </span>
                        </Button>
                    </li>
                </ul>
            </form-row>

            <form-row
                for-id="collaborator-name"
                :label="t('playlists.collaborators.nameLabel')"
                :error="errors.name ?? ''"
                :invalid="!!errors.name"
                addon-icon="account"
                :required="true"
            >
                <form-input
                    id="collaborator-name"
                    v-model="name"
                    type="text"
                    name="name"
                    autocomplete="off"
                    autocapitalize="none"
                    spellcheck="false"
                    maxlength="80"
                />
                <template #text>{{ t("playlists.collaborators.nameHint") }}</template>
            </form-row>
            <form-row>
                <Button variant="primary" type="submit" :disabled="processing || name.trim() === ''">
                    <icon name="group" :size="1" />
                    <span>
                        {{
                            processing ? t("playlists.collaborators.submitting") : t("playlists.collaborators.submit")
                        }}
                    </span>
                </Button>
            </form-row>
        </Form>
    </section>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

/* One block below the metadata form — the gap two cards keep, read rather than minted. */
.playlist-collaborators {
    margin-block-start: map.get(s.$c-card, "gap");
}

/* The people as ONE PANEL, so the list reads as a thing the playlist has rather than one more
   field among the form rows around it: name, the owner's tag or the row's one button, on one
   line that wraps on a phone rather than squeezing the button. `flex-grow`, because FormRow's
   field cell is a flex row: grown like the input under it, the panel spans the same column and
   each row's button reaches the trailing edge, where it would otherwise hug the longest name. */
.playlist-collaborators__list {
    display: flex;
    flex-grow: 1;
    flex-direction: column;

    box-sizing: border-box;

    padding: map.get(s.$c-playlist-collaborators, "padding");
    border: map.get(s.$c-playlist-collaborators, "border") solid map.get(c.$c-playlist-collaborators, "border");
    margin: 0;
    gap: map.get(s.$c-playlist-collaborators, "row-gap");

    background-color: map.get(c.$c-playlist-collaborators, "background");

    list-style: none;
    border-radius: map.get(s.$c-playlist-collaborators, "radius");
}

.playlist-collaborators__person {
    display: flex;
    align-items: center;
    flex-wrap: wrap;

    gap: map.get(s.$c-playlist-collaborators, "column-gap");

    /* A hairline between two people, sitting in the middle of the row gap, so a name and the
       button at the far end of its line are read as one row. */
    & + & {
        padding-block-start: map.get(s.$c-playlist-collaborators, "row-gap");
        border-block-start: map.get(s.$c-playlist-collaborators, "border") solid
            map.get(c.$c-playlist-collaborators, "border");
    }
}

/* The name takes the room; the button keeps to the trailing edge. `min-width: min-content`
   rather than 0, so a long username keeps its padding instead of being crushed under it. */
.playlist-collaborators__name {
    min-width: min-content;
    flex: 1 1 auto;
}

/* The owner's tag as a pip, like the kind and validity on a share row: a label on the row, quieter
   than the name beside it. */
.playlist-collaborators__tag {
    padding: map.get(s.$c-playlist-collaborators, "chip-padding");

    background-color: map.get(c.$c-playlist-collaborators, "chip");
    color: map.get(c.$c-playlist-collaborators, "surface-muted");
    border-radius: map.get(s.$c-playlist-collaborators, "chip-radius");

    font-size: map.get(s.$c-playlist-collaborators, "chip-font-size");
    white-space: nowrap;
}
</style>
