<script setup lang="ts">
/******************************************************************************
 * PasskeyRow
 * One of the reader's passkeys in the dashboard's passkey section: what it is called, when it
 * was added and last used, and the two things a reader does with one — rename it, remove it.
 *
 * THE NAME IS USUALLY A PASSWORD MANAGER ("iCloud Keychain", "Google Password Manager"), which is
 * the most useful thing a row can say: a synced passkey lives in that manager on all of the
 * reader's devices, so "which device is this?" is the wrong question and the manager is the
 * right answer. "Passkey" is what one is called when its AAGUID names nothing.
 *
 * "LAST USED" IS THE FACT A READER CHECKS before removing one — a passkey never used is safe to
 * drop, one used this morning is the one they actually sign in with — so it is always shown,
 * "never" included.
 *
 * THE ROW IS NOT A LINK, for ExportPresetRow's reason: every part of it is a fact or one of two
 * controls, so there is no single thing a whole-row click could mean.
 *****************************************************************************/
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import type { Passkey } from "Types/passkeys";
import { formatDate } from "Utils/formatting";

const props = defineProps<{
    /** The passkey this row is about, as DashboardController sends it. */
    passkey: Passkey;
    /** An add or remove is in flight — the controls wait for it. */
    disabled?: boolean;
}>();

const emit = defineEmits<{
    /** Ask the section to open the rename dialog for this row. */
    rename: [passkey: Passkey];
    /** Ask the section to confirm removing this row. */
    remove: [passkey: Passkey];
}>();

const { t, locale } = useI18n();

/** When it was added, as a date in the reader's locale; null when the server sent none. */
const added = computed<string | null>(() => formatDate(props.passkey.createdAt, locale.value));

/** When it last signed the reader in, or the word for never. */
const lastUsed = computed<string>(
    () => formatDate(props.passkey.lastUsedAt, locale.value) ?? t("dashboard.passkeys.neverUsed")
);
</script>

<template>
    <li class="passkeys__row">
        <icon name="passkey" class="passkeys__glyph" />
        <span class="passkeys__identity">
            <span class="passkeys__name">{{ passkey.name }}</span>
            <span class="passkeys__facts">
                <span v-if="added">{{ t("dashboard.passkeys.addedOn", { date: added }) }}</span>
                <span>{{ t("dashboard.passkeys.lastUsed", { date: lastUsed }) }}</span>
            </span>
        </span>

        <!-- Icon only, with the passkey's name in the accessible name: a column of identical
             "remove" labels tells a screen-reader user which row they are on only by counting. -->
        <span class="passkeys__controls">
            <button
                type="button"
                class="passkeys__control"
                :disabled="disabled"
                v-tooltip="t('dashboard.passkeys.rename')"
                :aria-label="t('dashboard.passkeys.renameLabel', { name: passkey.name })"
                @click="emit('rename', passkey)"
            >
                <icon name="settings" :size="1" />
            </button>
            <button
                type="button"
                class="passkeys__control"
                :disabled="disabled"
                v-tooltip="t('dashboard.passkeys.remove')"
                :aria-label="t('dashboard.passkeys.removeLabel', { name: passkey.name })"
                @click="emit('remove', passkey)"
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

/* ONE PASSKEY. Glyph, identity, controls — the identity takes the slack, so the controls line up
   down the list however long a name runs. It wraps rather than shrinking. */
.passkeys__row {
    display: flex;
    align-items: center;
    flex-wrap: wrap;

    box-sizing: border-box;

    padding: map.get(s.$c-passkeys, "row-padding");
    border: map.get(s.$c-passkeys, "border") solid map.get(c.$c-passkeys, "border");
    gap: map.get(s.$c-passkeys, "row-gap");

    background-color: map.get(c.$c-passkeys, "background");
    border-radius: map.get(s.$c-passkeys, "radius");
}

.passkeys__glyph {
    color: map.get(c.$c-passkeys, "glyph");
}

/* Name over facts. `min-content` rather than 0 as the floor: a name does not wrap, so a 0 floor
   lets the box shrink under its own text and the padding is what visibly goes. */
.passkeys__identity {
    display: flex;
    flex-direction: column;

    min-width: min-content;
    flex: 1 1 auto;
}

.passkeys__name {
    font-weight: bold;
}

.passkeys__facts {
    display: flex;
    flex-wrap: wrap;

    column-gap: map.get(s.$c-passkeys, "row-gap");

    color: map.get(c.$c-passkeys, "surface-muted");

    font-size: map.get(s.$c-passkeys, "font-size");
}

/* Pinned to the trailing edge on whichever line they end up on. */
.passkeys__controls {
    display: flex;
    align-items: center;

    margin-inline-start: auto;
    gap: map.get(s.$c-passkeys, "control-gap");
}

/* A real fill at rest, like the preset row's: a bare glyph is a glyph-sized target, and one of
   these two removes a way into the account. */
.passkeys__control {
    display: inline-flex;
    align-items: center;
    justify-content: center;

    padding: map.get(s.$c-passkeys, "control-padding");
    border: 0;

    background-color: map.get(c.$c-passkeys, "control-background");

    color: map.get(c.$c-passkeys, "control");
    border-radius: map.get(s.$c-passkeys, "control-radius");

    cursor: pointer;

    @media (prefers-reduced-motion: no-preference) {
        transition:
            color ti.$c-passkeys,
            background-color ti.$c-passkeys;
    }

    &:hover:not(:disabled),
    &:focus-visible {
        background-color: map.get(c.$c-passkeys, "control-background-active");
        color: map.get(c.$c-passkeys, "control-active");
    }

    &:disabled {
        cursor: wait;
    }
}
</style>
