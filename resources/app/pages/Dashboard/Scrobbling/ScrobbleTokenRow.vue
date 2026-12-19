<script setup lang="ts">
/******************************************************************************
 * ScrobbleTokenRow
 * One connected device on the scrobbling page: its name, when it last reached the server, what it
 * reported — how much counted and how much was no song here — and the button that disconnects it.
 *
 * THE TWO COUNTS ARE THE POINT OF THE ROW. They answer "is it working?" without the reader opening
 * their history: counted listens say yes; only dropped ones say the phone reaches the server and
 * plays nothing that is in MixTape; neither, with "never used", says the app is not set up yet.
 * A count of zero is drawn, not hidden — "0 counted" beside "40 not in MixTape" is the message.
 *
 * DRAWN LIKE AN INVITE ROW and from the same `$c-shares` tokens: another credential this account
 * handed out, on a page shaped the same way.
 *****************************************************************************/
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import type { ScrobbleTokenRow } from "Types/scrobbling";
import { formatDecimals } from "Utils/formatting";

const props = defineProps<{
    /** The device this row draws. */
    token: ScrobbleTokenRow;
    /** When it last reached the server, already formatted by the page; empty for never. */
    lastUsed: string;
}>();

const emit = defineEmits<{
    /** The reader asked to disconnect this device; the page owns the confirmation. */
    revoke: [token: ScrobbleTokenRow];
}>();

const { t, locale } = useI18n();
</script>

<template>
    <li class="scrobbling__row">
        <span class="scrobbling__name">{{ props.token.name }}</span>

        <span class="scrobbling__pip">
            <icon name="recent" :size="1" />
            {{ lastUsed ? t("dashboard.scrobbling.lastUsed", { date: lastUsed }) : t("dashboard.scrobbling.neverUsed") }}
        </span>

        <span class="scrobbling__pip" v-tooltip="t('dashboard.scrobbling.matchedTip')">
            <icon name="check" :size="1" />
            {{ t("dashboard.scrobbling.matched", { count: formatDecimals(props.token.matched, locale) }, props.token.matched) }}
        </span>

        <span class="scrobbling__pip" v-tooltip="t('dashboard.scrobbling.unmatchedTip')">
            <icon name="close" :size="1" />
            {{
                t(
                    "dashboard.scrobbling.unmatched",
                    { count: formatDecimals(props.token.unmatched, locale) },
                    props.token.unmatched
                )
            }}
        </span>

        <span class="scrobbling__controls">
            <button
                type="button"
                class="scrobbling__revoke"
                v-tooltip="t('dashboard.scrobbling.revoke.open')"
                :aria-label="t('dashboard.scrobbling.revoke.label', { name: props.token.name })"
                @click="emit('revoke', props.token)"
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

/* The share row's box, read from the share row's tokens (InviteRow's reasoning). */
.scrobbling__row {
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

/* The name takes the slack and may wrap — it is the reader's own words. */
.scrobbling__name {
    overflow-wrap: anywhere;
    min-width: min-content;
    flex: 1 1 auto;
}

/* The share row's validity pip, for each fact. `nowrap` on the pip, never on the row. */
.scrobbling__pip {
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

.scrobbling__controls {
    display: inline-flex;
    align-items: center;

    margin-inline-start: auto;
}

/* The share row's revoke button (InviteRow, ShareLinkRow). */
.scrobbling__revoke {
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
