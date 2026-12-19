<script setup lang="ts">
/******************************************************************************
 * DashboardScrobbling
 * The dashboard's "scrobbling" section — a heading, what the feature does in one sentence, and
 * the link to the page where devices are connected and revoked (docs/scrobbling.md).
 *
 * A SIGNPOST, NOT A LIST, for DashboardExportPresets' reason: the devices are a list of unknown
 * length, and the page they live on also carries a mint dialog and the setup address.
 *
 * DRAWN FOR EVERYONE, like the presets section: the dashboard is exhaustive about settings, and
 * this is the one place a reader who has never heard of scrobbling meets it.
 *
 * The link does NOT warm on hover: the page at the other end opens a form in a dialog, and a
 * prefetch landing after the click would re-create it (CLAUDE.md → never prefetch a link to a form).
 *****************************************************************************/
import { useI18n } from "vue-i18n";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LabelledLink from "Components/UI/LabelledLink.vue";

withDefaults(
    defineProps<{
        /** Which edge the headline's glowing-border tab hugs — the dashboard alternates them. */
        align?: "left" | "right";
    }>(),
    { align: "left" }
);

const { t } = useI18n();
</script>

<template>
    <headline :size="3" anchor-id="scrobblingSection" glow :align="align">
        <icon name="smartphone" />
        {{ t("dashboard.scrobbling.headline") }}
    </headline>

    <!-- A `div.form` for the column and rhythm the settings sections have — see DashboardShares. -->
    <div class="form">
        <p>{{ t("dashboard.scrobbling.summary") }}</p>
        <labelled-link href="/dashboard/scrobbling" icon="smartphone">
            {{ t("dashboard.scrobbling.link") }}
        </labelled-link>
    </div>
</template>
