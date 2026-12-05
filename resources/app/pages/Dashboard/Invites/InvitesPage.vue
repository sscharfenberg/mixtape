<script setup lang="ts">
/******************************************************************************
 * InvitesPage
 * The registration invites this account minted, at /dashboard/invites (route
 * `dashboard.invites`, rendered by Dashboard\InvitesController) — and where an admin mints the
 * next one. Open to an account that can invite or still owns invites (User::mayOpenInvites): a
 * former admin keeps it, without the mint button, to withdraw what they sent.
 *
 * SHAPED LIKE THE SHARE-LINKS PAGE ON PURPOSE: two lists under two headings, the outstanding
 * invites first and the lapsed ones below their own right-aligned heading. Both pages list a
 * capability this account handed to somebody else, and a reader who knows one knows the other.
 *
 * WHAT IS NOT HERE IS THE LINK. Only the hash of an invite's code is stored, so an invite already
 * minted cannot be shown again; the intro says so, and the mint dialog shows the link once, with
 * that warning beside it. A redeemed invite is not here either — redemption deletes the row — so
 * an invite vanishing from the live list means somebody has an account now.
 *
 * MINTING REFRESHES THE LISTS IN PLACE (a partial reload of the two props) rather than
 * navigating, because the dialog is still open showing the link: a visit that re-rendered the page
 * would be a gamble with the one copy of it.
 *****************************************************************************/
import { Head, router } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import Container from "Components/UI/Container.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs";
import type { InviteRow as InviteRowData } from "Types/invites";
import { formatDateTime } from "Utils/formatting";
import CreateInviteModal from "./CreateInviteModal.vue";
import InviteRow from "./InviteRow.vue";
import RevokeInviteModal from "./RevokeInviteModal.vue";

const props = defineProps<{
    /** Invites that would still register somebody, soonest to expire first. Empty is a real state. */
    invites: InviteRowData[];
    /** Invites that ran out unredeemed, most recently lapsed first. */
    expiredInvites: InviteRowData[];
    /**
     * Whether this reader may mint. False for an account that is no longer an admin but still
     * owns invites: it gets the list to tidy up, and no button to make more.
     */
    canMint: boolean;
    /** The default lifetime, for the mint dialog's pre-selected option — Invite::LIFETIME_DAYS. */
    lifetimeDays: number;
    /** The ceiling on a browser-minted invite — Invite::MAX_DAYS. */
    maxDays: number;
}>();

const { t, locale } = useI18n();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([
    // Not prefetched: /dashboard is a page of forms (CLAUDE.md → the prefetch rule).
    { labelKey: "dashboard.page.title", icon: "user-settings", href: "/dashboard", prefetch: false },
    { labelKey: "dashboard.invites.title", icon: "register" }
]);

/** Whether the mint dialog is open. */
const creating = ref(false);

/** The row a reader has asked to withdraw, or null while that dialog is shut. */
const revoking = ref<InviteRowData | null>(null);

/**
 * When each live invite stops working, in the reader's locale — a map built once per list, so the
 * formatter is constructed once and an unparseable instant reads as an empty pip in one place.
 */
const expiries = computed<Record<string, string>>(() =>
    Object.fromEntries(props.invites.map(invite => [invite.id, formatDateTime(invite.validUntil, locale.value) ?? ""]))
);

/**
 * Pull the two lists again after a mint, without disturbing the open dialog.
 *
 * `only` keeps it to the props that changed; Inertia's reload preserves the page's state, so the
 * dialog — and the link in it — stays exactly as it is while the new row appears behind it.
 */
const refresh = (): void => {
    router.reload({ only: ["invites", "expiredInvites"] });
};
</script>

<template>
    <Head :title="t('dashboard.invites.title')" />
    <headline glow align="left">
        <icon name="register" :size="3" />
        {{ t("dashboard.invites.title") }}
    </headline>
    <container>
        <p class="invites__intro">{{ t("dashboard.invites.intro") }}</p>
        <p v-if="!canMint" class="invites__intro">{{ t("dashboard.invites.cannotMint") }}</p>

        <p v-if="canMint" class="invites__actions">
            <Button variant="primary" type="button" @click="creating = true">
                <icon name="register" :size="1" />
                <span>{{ t("dashboard.invites.create.open") }}</span>
            </Button>
        </p>

        <ul v-if="invites.length" class="invites" :aria-label="t('dashboard.invites.title')">
            <invite-row
                v-for="invite in invites"
                :key="invite.id"
                :invite="invite"
                :expiry="expiries[invite.id]"
                @revoke="revoking = $event"
            />
        </ul>
        <p v-else class="invites__empty">{{ t("dashboard.invites.empty") }}</p>
    </container>

    <!-- The lapsed half, drawn only when there is one — a heading over an empty list would tell
         most readers about a state they have never been in. -->
    <template v-if="expiredInvites.length">
        <headline glow align="right">
            <icon name="calendar" :size="3" />
            {{ t("dashboard.invites.expiredHeadline") }}
        </headline>
        <container>
            <p class="invites__intro">{{ t("dashboard.invites.expiredIntro") }}</p>
            <ul class="invites" :aria-label="t('dashboard.invites.expiredHeadline')">
                <invite-row
                    v-for="invite in expiredInvites"
                    :key="invite.id"
                    :invite="invite"
                    expired
                    @revoke="revoking = $event"
                />
            </ul>
        </container>
    </template>

    <create-invite-modal
        v-if="canMint && creating"
        :lifetime-days="lifetimeDays"
        :max-days="maxDays"
        @minted="refresh"
        @close="creating = false"
    />

    <revoke-invite-modal
        v-if="revoking"
        :id="revoking.id"
        :name="revoking.note ?? t('dashboard.invites.noNote')"
        @close="revoking = null"
    />
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/sizes" as s;

/* The share-links page's spacing, read from its tokens: one kind of page, one set of numbers.
   `margin-block`, never the shorthand, which would reset Container's own `margin-inline: auto`. */
.container {
    margin-block: map.get(s.$c-shares, "block-margin");
}

.invites__intro {
    margin: 0 0 map.get(s.$c-card, "gap");
}

/* The button's own clearance, not the card gap: its neon halo and reflection paint well below
   its box and take no part in layout, so a card gap leaves the glow lying across the list or the
   empty-state sentence underneath. */
.invites__actions {
    margin: 0 0 map.get(s.$c-button, "halo-clearance");
}

/* A column at every width: the order (soonest to expire first) is information. */
.invites {
    display: flex;
    flex-direction: column;

    padding: 0;
    margin: 0;
    gap: map.get(s.$c-shares, "gap");

    list-style: none;
}

.invites__empty {
    margin: 0;
}
</style>
