<script setup lang="ts">
/******************************************************************************
 * DashboardPage
 * The authenticated user's landing page — Fortify redirects here after login
 * (config/fortify.php → 'home' => '/dashboard'; route named 'dashboard', behind
 * the `auth` middleware): a StickyNav jump-nav plus one section per settings
 * area (export presets, scrobbling, password, passkeys, profile, two-factor auth, account deletion), preceded
 * by the two signposts that are not settings — the reader's share links, and for an admin their
 * invites. Passkeys sit right after the password because both are ways to sign in; the section
 * is drawn only while the feature is on (`features.passkeys`).
 *****************************************************************************/
import { Head, usePage } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import StickyNav from "Components/UI/StickyNav.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs";
import DashboardExportPresets from "./DashboardExportPresets.vue";
import DashboardInvites from "./DashboardInvites.vue";
import DashboardPassword from "./DashboardPassword.vue";
import DashboardProfile from "./DashboardProfile.vue";
import DashboardScrobbling from "./DashboardScrobbling.vue";
import DashboardShares from "./DashboardShares.vue";
import DeleteAccount from "./Delete/DeleteAccount.vue";
import DashboardPasskeys from "./Passkeys/DashboardPasskeys.vue";
import TwoFactor from "./TwoFactor/TwoFactor.vue";

const { t } = useI18n();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([{ labelKey: "dashboard.page.title", icon: "user-settings" }]);

/**
 * Whether this reader has shared anything — which decides both the section at the top and its
 * jump-link below.
 *
 * A shared prop rather than one of this page's own, because the header's user menu needs the
 * same answer from every page in the app (HandleInertiaRequests explains the shape).
 */
const hasShares = computed<boolean>(() => usePage().props.hasShares === true);

/** Whether the passkey feature is on — its section and jump-link come and go together. */
const showPasskeys = computed<boolean>(() => usePage().props.features.passkeys === true);

/**
 * How far the sections after the passkey section move down the run: one when it is drawn,
 * none when it is not. The feature is the INSTANCE's setting, never something a reader flips,
 * so whichever set is drawn simply alternates on its own — what this prevents is the password
 * and profile sections landing on the same side on an instance with passkeys off.
 */
const afterPasskeys = computed<number>(() => (showPasskeys.value ? 1 : 0));

// Only the prop THIS file reads is declared; the 2FA ones are read by TwoFactor itself, through
// `useTwoFactorAuth()` over `usePage()`, so the page does not relay props it never uses.
const props = defineProps<{
    /** Whether this account owns any invites, live or lapsed — DashboardController. */
    hasInvites: boolean;
}>();

/**
 * Whether to draw the invites section and its jump-link: for an account that may mint, and for
 * one that may not any longer but still owns invites it has to be able to withdraw.
 *
 * `canInvite` is the shared user's CAPABILITY rather than its role, so the role-to-capability
 * rule lives in UserRole alone. It only decides what is DRAWN: the page at the other end and the
 * mint route refuse anybody else whatever the client shows.
 */
const showInvites = computed<boolean>(() => usePage().props.auth.user?.canInvite === true || props.hasInvites);

/**
 * Which side the FIXED run of settings sections starts on.
 *
 * The sections alternate sides down the page, and the two signposts above the run are both
 * conditional. Shares keeps `left` and invites keeps `right` whether drawn or not, so the run
 * starts on whichever side follows the last signpost drawn for this account: `left` after the
 * invites block, `right` after the shares block otherwise. The run then never moves when a reader
 * shares for the first time — the one change that happens while they use the app; whether the
 * invites block is drawn follows the role, which only changes at the shell.
 */
const runStart = computed<"left" | "right">(() => (showInvites.value ? "left" : "right"));

/**
 * The side for the n-th section of the fixed run (0-based), alternating from {@link runStart}.
 */
const sideAt = (index: number): "left" | "right" =>
    (index % 2 === 0) === (runStart.value === "left") ? "left" : "right";

/**
 * StickyNav jump-links, one per section below (labels localised).
 *
 * The shares link is conditional for the same reason the section is, and dropping it from the
 * ARRAY rather than hiding it in the nav is what keeps the two honest: a jump-link to an
 * anchor that is not on the page scrolls nowhere and reads as a broken control.
 */
const navItems = computed(() => [
    ...(hasShares.value ? [{ id: "sharesSection", label: t("dashboard.page.nav.shares") }] : []),
    ...(showInvites.value ? [{ id: "invitesSection", label: t("dashboard.page.nav.invites") }] : []),
    { id: "presetsSection", label: t("dashboard.page.nav.presets") },
    { id: "scrobblingSection", label: t("dashboard.page.nav.scrobbling") },
    { id: "passwordSection", label: t("dashboard.page.nav.password") },
    ...(showPasskeys.value ? [{ id: "passkeysSection", label: t("dashboard.page.nav.passkeys") }] : []),
    { id: "profileSection", label: t("dashboard.page.nav.profile") },
    { id: "twoFactorSection", label: t("dashboard.page.nav.twoFactor") },
    { id: "deleteSection", label: t("dashboard.page.nav.delete") }
]);
</script>

<template>
    <Head :title="t('dashboard.page.title')" />
    <headline glow align="left">
        <icon name="user-settings" :size="3" />
        {{ t("dashboard.page.title") }}
    </headline>

    <sticky-nav :items="navItems" />

    <!-- Only for a reader who has shared something. It is not a setting — it is a thing they
         made that somebody else is holding — so it sits above the ones that are, and is absent
         entirely for the accounts that have never pressed "share".

         IT STAYS FIRST AND STAYS `left`, which is what keeps the alternation below still: the
         fixed run's sides are decided by the role (see `runStart`), never by whether this block
         is drawn. A section that came and went from the MIDDLE of the run would flip every tab
         beneath it as it appeared. -->
    <dashboard-shares v-if="hasShares" align="left" />

    <!-- For an account that may invite, or still owns invites — the second signpost, always
         `right`. Not a setting either: it leads to the people this account has asked in. -->
    <dashboard-invites v-if="showInvites" align="right" />

    <!-- FIRST OF THE SETTINGS, and for most readers the first section on the page — the shares
         block above is absent unless they have sent a link. It leads because it is the only one
         here a reader visits to get something DONE (an export that will play in the car) rather
         than to administer the account; password, profile and 2FA are things you set once and
         come back to rarely, and deleting is last for the obvious reason. -->
    <dashboard-export-presets :align="sideAt(0)" />
    <!-- Second, beside the presets: the other section a reader comes to for something DONE — a
         phone that counts what it plays — rather than to administer the account. -->
    <dashboard-scrobbling :align="sideAt(1)" />
    <dashboard-password :align="sideAt(2)" />
    <!-- Beside the password because both are ways in. -->
    <dashboard-passkeys v-if="showPasskeys" :align="sideAt(3)" />
    <dashboard-profile :align="sideAt(3 + afterPasskeys)" />
    <two-factor :align="sideAt(4 + afterPasskeys)" />
    <delete-account :align="sideAt(5 + afterPasskeys)" />
</template>
