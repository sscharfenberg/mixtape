<script setup lang="ts">
/******************************************************************************
 * DashboardInvites
 * The dashboard's "invites" section — a heading and one link, to the page that lists the
 * registration invites this account minted and is where an admin mints another.
 *
 * A SIGNPOST, NOT A LIST, for the reason DashboardShares is one: a list of unknown length has no
 * business in the middle of a settings page.
 *
 * DRAWN FOR AN ACCOUNT THAT CAN INVITE, OR STILL OWNS INVITES (DashboardPage decides, off
 * the `auth.user.canInvite` capability and the `hasInvites` prop — never off the role). The
 * second half is a former admin with links still out, who withdraws them on that page. Anybody
 * else has nothing to do there, and the server refuses them anyway (ShowInvitesRequest).
 *
 * The link does NOT warm on hover, unlike the shares one: the page at the other end holds the
 * mint form (in a dialog), and a prefetch that lands after the click re-creates the page and
 * resets whatever was typed into it (CLAUDE.md → never prefetch a link to a form).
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
    <headline :size="3" anchor-id="invitesSection" glow :align="align">
        <icon name="register" />
        {{ t("dashboard.invites.headline") }}
    </headline>

    <!-- A `div.form` for the column and rhythm the settings sections have — see DashboardShares. -->
    <div class="form">
        <p>{{ t("dashboard.invites.summary") }}</p>
        <labelled-link href="/dashboard/invites" icon="register">
            {{ t("dashboard.invites.link") }}
        </labelled-link>
    </div>
</template>
