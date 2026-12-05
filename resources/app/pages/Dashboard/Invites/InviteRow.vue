<script setup lang="ts">
/******************************************************************************
 * InviteRow
 * One registration invite on the invites page: who it is for, when it stops working (or that it
 * already has), and the button that withdraws it.
 *
 * DRAWN LIKE A SHARE-LINK ROW and built from the same tokens (`$c-shares`), because it is the same
 * kind of object — a capability this account handed to somebody else — on a page shaped the same
 * way. A reader who knows one list knows the other.
 *
 * NO COPY BUTTON, which is the visible difference from a share row: the invite's link carries a
 * code that is stored only as a hash, so there is nothing here to copy. The page says so once,
 * above the list, rather than every row carrying a disabled control.
 *
 * WITHDRAW OPENS THE PAGE'S DIALOG rather than acting: a withdrawn invite is a link in somebody's
 * inbox that stops working, and that sentence does not fit on a button.
 *****************************************************************************/
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import type { InviteRow } from "Types/invites";

const props = withDefaults(
    defineProps<{
        /** The invite this row draws. */
        invite: InviteRow;
        /** Its expiry, already formatted by the page; empty on an expired row, which says so in words. */
        expiry?: string;
        /** Whether it arrived in the expired list — decides between a date and the word. */
        expired?: boolean;
    }>(),
    { expiry: "", expired: false }
);

const emit = defineEmits<{
    /** The reader asked to withdraw this invite; the page owns the confirmation. */
    revoke: [invite: InviteRow];
}>();

const { t } = useI18n();
</script>

<template>
    <li class="invites__row" :class="{ 'invites__row--expired': expired }">
        <!-- The note is the minter's own words and printed as data. With none, the row still needs
             a name for the dialog and the screen reader, so it says "no note" in the app's voice
             — italic, so it cannot be mistaken for a note somebody typed. -->
        <span class="invites__name" :class="{ 'invites__name--empty': !props.invite.note }">
            {{ props.invite.note ?? t("dashboard.invites.noNote") }}
        </span>

        <span class="invites__validity">
            <icon name="calendar" :size="1" />
            <template v-if="expired">{{ t("dashboard.invites.expired") }}</template>
            <template v-else-if="expiry">{{ t("dashboard.invites.validUntil", { date: expiry }) }}</template>
        </span>

        <span class="invites__controls">
            <button
                type="button"
                class="invites__revoke"
                v-tooltip="t('dashboard.invites.revoke.open')"
                :aria-label="
                    t('dashboard.invites.revoke.label', { name: props.invite.note ?? t('dashboard.invites.noNote') })
                "
                @click="emit('revoke', props.invite)"
            >
                <icon name="delete" :size="1" />
            </button>
        </span>
    </li>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;
@use "Abstracts/timings" as ti;

/* The share row's box, read from the share row's tokens: the two lists are one kind of thing, and
   minting a second set of tokens to keep in step would be how they drift apart. */
.invites__row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;

    box-sizing: border-box;

    padding: map.get(s.$c-shares, "row-padding");
    border: map.get(s.$c-shares, "border") solid map.get(c.$c-shares, "border");
    gap: map.get(s.$c-shares, "row-gap");

    background-color: map.get(c.$c-shares, "background");
    border-radius: map.get(s.$c-shares, "radius");
}

/* Muted text, not a greyed row: the withdraw button keeps its contrast, since tidying up is what a
   reader comes to an expired row to do. */
.invites__row--expired {
    color: map.get(c.$c-shares, "surface-muted");
}

/* The name takes the slack and may wrap — a note is a person's name or a sentence, and cutting it
   with an ellipsis would hide exactly the part that tells two relatives apart. */
.invites__name {
    overflow-wrap: anywhere;
    min-width: min-content;
    flex: 1 1 auto;
}

.invites__name--empty {
    font-style: italic;
}

/* The share row's validity pip, for the same fact. `nowrap` on the pip, never on the row. */
.invites__validity {
    display: inline-flex;
    align-items: center;

    padding: map.get(s.$c-shares, "chip-padding");
    gap: map.get(s.$c-shares, "chip-gap");

    background-color: map.get(c.$c-shares, "chip");
    color: map.get(c.$c-shares, "surface-muted");
    border-radius: map.get(s.$c-shares, "chip-radius");

    font-size: map.get(s.$c-shares, "font-size");
    white-space: nowrap;
}

.invites__controls {
    display: inline-flex;
    align-items: center;

    margin-inline-start: auto;
}

/* The share row's revoke button — a surface that reads as a button, because what it breaks is in
   somebody else's hands (ShareLinkRow explains the choice at length). */
.invites__revoke {
    display: inline-flex;
    align-items: center;

    padding: map.get(s.$c-shares, "control-padding");
    border: 0;

    background-color: map.get(c.$c-shares, "control-background");
    color: map.get(c.$c-shares, "control");
    border-radius: map.get(s.$c-shares, "control-radius");

    cursor: pointer;

    @media (prefers-reduced-motion: no-preference) {
        transition:
            background-color ti.$c-shares ease-out,
            color ti.$c-shares ease-out;
    }

    &:hover,
    &:focus-visible {
        background-color: map.get(c.$c-shares, "control-background-active");
        color: map.get(c.$c-shares, "control-active");
    }
}
</style>
