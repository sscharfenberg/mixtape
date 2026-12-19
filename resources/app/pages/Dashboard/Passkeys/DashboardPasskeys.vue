<script setup lang="ts">
/******************************************************************************
 * DashboardPasskeys
 * The dashboard's passkey section: what a passkey is, the reader's own, and the button that
 * makes one (docs/passkeys.md → the dashboard).
 *
 * IT SAYS THE REASSURING THING FIRST. Every sentence a reader meets here is written against the
 * one confusion passkeys cause — "do I lose my password?" — so the intro says the password keeps
 * working before it says anything else, and the remove dialog says it again. For a reader with
 * two-factor on, a second line says a passkey sign-in asks for no code, which is otherwise the
 * thing they would wonder about the first time it happens.
 *
 * ADDING IS ONE PRESS: no name to type first (the server names it after the password manager
 * that holds it), no password unless the server asks for one, then the browser's own dialog —
 * reached with nothing awaited, because the challenge is fetched on mount (`prepare`).
 * The toast that follows says what it was called and how it is used next time.
 *
 * THE PASSWORD PROMPT IS A DETOUR, NOT A STEP: an add or remove that comes back
 * `needs-password` is parked in `pending`, the prompt opens, and confirming re-runs exactly that
 * action from the prompt's button press.
 *
 * A BROWSER THAT CANNOT DO WEBAUTHN gets the list (a passkey made elsewhere can still be renamed
 * or removed from here) and a sentence instead of the button — never a button that cannot work.
 *
 * ON ANDROID, a line names Chrome's "autofill using another service" setting. Without it Chrome
 * never asks a password manager other than Google's, even one Android lists as the preferred
 * service: the reader's synced passkey is missing at sign-in, and adding one offers only another
 * device or a security key. Nothing on the page could tell them why, and the app cannot see the
 * setting, so it is said to every Android reader rather than to none.
 *****************************************************************************/
import { usePage } from "@inertiajs/vue3";
import { browserSupportsWebAuthn } from "@simplewebauthn/browser";
import { computed, onMounted, ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import FormRow from "Components/Form/FormRow.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import type { Passkey, PasskeyPageProps } from "Types/passkeys";
import PasskeyDeleteModal from "./PasskeyDeleteModal.vue";
import PasskeyPasswordModal from "./PasskeyPasswordModal.vue";
import PasskeyRenameModal from "./PasskeyRenameModal.vue";
import PasskeyRow from "./PasskeyRow.vue";
import type { PasskeyActionResult } from "./usePasskeyManagement";
import { usePasskeyManagement } from "./usePasskeyManagement";

withDefaults(
    defineProps<{
        /** Which edge the headline's glowing-border tab hugs — the dashboard alternates them. */
        align?: "left" | "right";
    }>(),
    { align: "left" }
);

const { t } = useI18n();
const page = usePage<Partial<PasskeyPageProps> & { twoFactorEnabled?: boolean }>();
const { processing, passwordError, prepare, add, remove, confirmPassword, signalUserDetails } = usePasskeyManagement();

/** The reader's passkeys, oldest first — the server's order. */
const passkeys = computed<Passkey[]>(() => page.props.passkeys ?? []);

/**
 * How long a password confirmation lasts, for the prompt to say so. Sent beside the passkeys
 * whenever this section exists (DashboardController::passkeyProps); the fallback is Laravel's own
 * default for `auth.password_timeout`, only so the type has no gap.
 */
const confirmedFor = computed<number>(() => page.props.passwordConfirmSeconds ?? 10800);

/** Whether this browser can make a passkey at all; false until mounted (no WebAuthn on the server). */
const supported = ref(false);
/** Whether the page runs on Android, where Chrome's own setting decides which manager it asks. */
const android = ref(false);

/** The passkey whose rename dialog is open. */
const renaming = ref<Passkey | null>(null);
/** The passkey whose remove dialog is open. */
const removing = ref<Passkey | null>(null);
/** The action waiting for a password confirmation; the prompt is open while this is set. */
const pending = ref<(() => Promise<PasskeyActionResult>) | null>(null);
/** The password itself is being checked. */
const confirming = ref(false);

/**
 * Legend lines: the intro always; the two-factor note only for a reader who has 2FA on; the
 * Chrome setting on an Android browser that can make a passkey (where the setting matters);
 * and a sentence in place of the button for a browser that cannot.
 */
const legendItems = computed(() => {
    const items = [{ slot: "intro", icon: "info" }];
    if (page.props.twoFactorEnabled === true) items.push({ slot: "twoFactor", icon: "security" });
    if (supported.value && android.value) items.push({ slot: "android", icon: "smartphone" });
    if (!supported.value) items.push({ slot: "unsupported", icon: "warning" });
    return items;
});

/**
 * Run an add or a remove; park it behind the password prompt when the server asks for one.
 */
const run = async (action: () => Promise<PasskeyActionResult>): Promise<void> => {
    if ((await action()) === "needs-password") pending.value = action;
};

/** The "add a passkey" button. */
const onAdd = (): Promise<void> => run(add);

/**
 * The remove dialog's confirmation: close it and remove — through the prompt if need be.
 *
 * The dialog closes first, so a password prompt does not open on top of it; the row itself
 * leaves the list when the section's props are reloaded.
 */
const onRemove = (): void => {
    const passkey = removing.value;
    removing.value = null;
    if (passkey) void run(() => remove(passkey));
};

/**
 * The prompt's confirmation: check the password, and on success run the parked action again.
 *
 * The prompt stays open with the server's message under the field when the password is wrong.
 */
const onPasswordConfirmed = async (password: string): Promise<void> => {
    if (confirming.value) return;
    confirming.value = true;
    try {
        if (!(await confirmPassword(password))) return;
        const action = pending.value;
        pending.value = null;
        if (action) await run(action);
    } finally {
        confirming.value = false;
    }
};

/** Close the prompt without confirming — the parked action is dropped, nothing was changed. */
const onPasswordClosed = (): void => {
    pending.value = null;
    passwordError.value = "";
};

onMounted(() => {
    supported.value = browserSupportsWebAuthn();
    android.value = /Android/i.test(navigator.userAgent);
    if (!supported.value) return;
    // Keep the password manager's copy of the account name in step (Signal API). Safe from a
    // restored page — see usePasskeyManagement.
    signalUserDetails();
    // Have the challenge ready before the press, so the button reaches the dialog at once.
    void prepare();
});
</script>

<template>
    <headline :size="3" anchor-id="passkeysSection" glow :align="align">
        <icon name="passkey" />
        {{ t("dashboard.passkeys.headline") }}
    </headline>

    <!-- A `div.form` rather than a <form>: nothing in the section submits as a whole — the add
         button runs a ceremony and the rows open dialogs — but the class gives it the same
         column, inset and rhythm as the settings sections around it. -->
    <div class="form">
        <form-legend :items="legendItems">
            <template #intro>{{ t("dashboard.passkeys.intro") }}</template>
            <template #twoFactor>{{ t("dashboard.passkeys.twoFactor") }}</template>
            <template #android>{{ t("dashboard.passkeys.android") }}</template>
            <template #unsupported>{{ t("dashboard.passkeys.unsupported") }}</template>
        </form-legend>

        <!-- A LIST, so a screen reader announces how many before the rows. -->
        <ul v-if="passkeys.length" class="passkeys" :aria-label="t('dashboard.passkeys.listLabel')">
            <passkey-row
                v-for="passkey in passkeys"
                :key="passkey.id"
                :passkey="passkey"
                :disabled="processing"
                @rename="renaming = $event"
                @remove="removing = $event"
            />
        </ul>

        <form-row v-if="supported">
            <Button variant="default" type="button" :disabled="processing" @click="onAdd">
                <icon name="passkey" :size="1" />
                <span>{{ processing ? t("dashboard.passkeys.adding") : t("dashboard.passkeys.add") }}</span>
            </Button>
        </form-row>
    </div>

    <passkey-rename-modal v-if="renaming" :passkey="renaming" @close="renaming = null" />
    <passkey-delete-modal
        v-if="removing"
        :passkey="removing"
        :processing="processing"
        @confirm="onRemove"
        @close="removing = null"
    />
    <passkey-password-modal
        v-if="pending"
        :error="passwordError"
        :processing="confirming || processing"
        :confirmed-for="confirmedFor"
        @confirm="onPasswordConfirmed"
        @close="onPasswordClosed"
    />
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/sizes" as s;

/* The rows, stacked, with the section's own column above and below them. */
.passkeys {
    display: flex;
    flex-direction: column;

    padding: 0;
    margin: 0;
    gap: map.get(s.$c-passkeys, "gap");

    list-style: none;
}
</style>
