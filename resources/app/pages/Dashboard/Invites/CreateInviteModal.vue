<script setup lang="ts">
/******************************************************************************
 * CreateInviteModal
 * Mint a registration invite: say who it is for and how long it should work, then — once the
 * server has made it — the link itself, in a field that copies on click.
 *
 * TWO STATES IN ONE DIALOG, the form and then the link, rather than a form that closes into a
 * second dialog. The link is the whole point of pressing "create", and it is shown ONCE: only the
 * hash of its code is stored (InviteController explains why), so a reader who closes this has
 * lost it for good. Keeping them in the same dialog means the link appears exactly where the
 * reader is already looking, with the sentence saying it will not be shown again beside it.
 *
 * `useHttp`, NOT AN INERTIA VISIT, because the answer is a string to show and not a page — and
 * because a visit would have to carry the link across in a session flash, which is precisely the
 * copy at rest the hashing exists to prevent. `useHttp` still gives the form what `<Form>` would:
 * `processing`, and a 422's messages under `errors` without any parsing here.
 *
 * Copy-on-click and the legend follow ShareModal, the other "here is a capability, mind where
 * you paste it" dialog in the app.
 *****************************************************************************/
import { useHttp } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import FormInput from "Components/Form/FormInput.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import FormRow from "Components/Form/FormRow.vue";
import RadioButtonGroup from "Components/Form/Radio/RadioButtonGroup.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import { useClipboard } from "Composables/useClipboard";
import { useToast } from "Composables/useToast";
import { useWebShare } from "Composables/useWebShare";
import type { MintedInvite } from "Types/invites";
import { formatDateTime } from "Utils/formatting";

const props = defineProps<{
    /** How many days an invite lives when nobody changes it — Invite::LIFETIME_DAYS. */
    lifetimeDays: number;
    /** The longest a browser-minted invite may live — Invite::MAX_DAYS, the rule's own ceiling. */
    maxDays: number;
}>();

const emit = defineEmits<{
    /** The dialog was dismissed — before or after minting. */
    close: [];
    /** An invite now exists, so the list behind the dialog is out of date. */
    minted: [];
}>();

const { t, locale } = useI18n();
const { copied, copy } = useClipboard();

/**
 * The share sheet, beside the copy field (useWebShare). Unlike the share dialog's, using it does
 * NOT close this one: an invite's link is shown exactly once, and a share sheet resolves when a
 * target app is picked — not when the message is actually sent — so a reader who backs out inside
 * the messenger would otherwise have lost the link with no way to see it again.
 */
const webShare = useWebShare();
const { addToast } = useToast();

/** The two fields the mint takes — the same two `app:invite` does. */
const form = useHttp<{ note: string; days: number }, MintedInvite>({ note: "", days: props.lifetimeDays });

/** The minted invite once the server has answered; null while the form is showing. */
const minted = ref<MintedInvite | null>(null);

/** DOM ids, so each label points at its field. */
const NOTE_ID = "invite-note";
const LINK_ID = "invite-link";

/**
 * The lifetimes offered, as radio options: a short list of sensible spans rather than a number
 * field, because nobody needs an invite to live eleven days — and every option is one the server
 * accepts, capped at its own ceiling so the form cannot offer a value the rule refuses.
 */
const dayOptions = computed(() =>
    [1, 3, props.lifetimeDays, 14, props.maxDays]
        .filter((days, index, all) => days <= props.maxDays && all.indexOf(days) === index)
        .sort((a, b) => a - b)
        .map(days => ({
            value: String(days),
            label: t("dashboard.invites.create.days", days),
            checked: form.days === days
        }))
);

/** When the minted link dies, in the reader's own locale and timezone. */
const expires = computed(() => (minted.value ? (formatDateTime(minted.value.validUntil, locale.value) ?? "") : ""));

/**
 * Ask the server for the invite.
 *
 * A 422 resolves with nothing and leaves its messages on `form.errors`, which the rows below
 * read; anything else that is not a success throws, and gets a toast — a 429 its own wording,
 * since "try again" is wrong advice for a bucket that is full.
 */
async function submit(): Promise<void> {
    try {
        const answer = await form.post("/invites");
        if (!answer) return;
        minted.value = answer;
        emit("minted");
    } catch (error) {
        const status = (error as { response?: { status?: number } }).response?.status;
        addToast(t(status === 429 ? "dashboard.invites.create.tooMany" : "dashboard.invites.create.failed"), "error", 4000);
    }
}

/**
 * Put the link on the clipboard and select it in the field, so a refused clipboard still leaves
 * the text highlighted for a manual copy (ShareModal's reasoning).
 */
async function copyLink(event: Event): Promise<void> {
    (event.target as HTMLInputElement).select();
    if (minted.value) await copy(minted.value.url);
}
</script>

<template>
    <!-- Locked while the mint is in flight: its answer is the only copy of the link, and a dialog
         closed before it lands would create an invite nobody ever sees the link to. -->
    <modal :locked="form.processing" @close="emit('close')">
        <template #header>{{ t("dashboard.invites.create.header") }}</template>

        <!-- THE FORM. A real <form>, so Enter in the note field submits; the button in the footer
             names it with `form=` because the footer sits outside this element. -->
        <form v-if="!minted" id="invite-form" class="form" novalidate @submit.prevent="submit">
            <form-row
                :for-id="NOTE_ID"
                :label="t('dashboard.invites.create.noteLabel')"
                :error="form.errors.note ?? ''"
                :invalid="!!form.errors.note"
                addon-icon="account"
            >
                <!-- maxlength matches the rule's `max:255`; the rule stays, a client limit is a
                     convenience and never the check. `autofocus` is what puts the caret here
                     when the dialog opens: `showModal()` focuses an autofocus descendant itself,
                     where it would otherwise pick the header's close button, the first control. -->
                <form-input
                    :id="NOTE_ID"
                    v-model="form.note"
                    type="text"
                    name="note"
                    autocomplete="off"
                    maxlength="255"
                    autofocus
                />
                <template #text>{{ t("dashboard.invites.create.noteHint") }}</template>
            </form-row>

            <form-row :label="t('dashboard.invites.create.daysLabel')" :error="form.errors.days ?? ''">
                <radio-button-group
                    name="days"
                    layout="row"
                    :radio-buttons="dayOptions"
                    @change="form.days = Number(($event.target as HTMLInputElement).value)"
                />
            </form-row>
        </form>

        <!-- THE LINK, once it exists. What the reader must know before closing comes first: that
             it is shown only now, how long it works, and that it makes ONE account. -->
        <template v-else>
            <form-legend
                :items="[
                    { slot: 'once', icon: 'warning' },
                    { slot: 'expires', icon: 'calendar' },
                    { slot: 'single', icon: 'register' }
                ]"
            >
                <template #once>{{ t("dashboard.invites.create.once") }}</template>
                <template #expires>{{ t("dashboard.invites.create.expires", { date: expires }) }}</template>
                <template #single>{{ t("dashboard.invites.create.single") }}</template>
            </form-legend>

            <!-- A div, not a form: there is nothing left to submit (ShareModal's reasoning). -->
            <div class="form invite-modal__result">
                <form-row :for-id="LINK_ID" :label="t('dashboard.invites.create.linkLabel')" addon-icon="copy" :validated="copied">
                    <form-input
                        :id="LINK_ID"
                        :model-value="minted.url"
                        type="text"
                        name="invite-link"
                        readonly
                        autocomplete="off"
                        spellcheck="false"
                        class="invite-modal__link"
                        @click="copyLink"
                        @focus="copyLink"
                    />
                    <template #text>
                        <icon v-if="copied" name="check" :size="1" />
                        {{ copied ? t("dashboard.invites.create.copied") : t("dashboard.invites.create.copyHint") }}
                    </template>
                </form-row>
            </div>
        </template>

        <template #footer>
            <Button v-if="!minted" variant="primary" type="submit" form="invite-form" :disabled="form.processing">
                <icon name="register" :size="1" />
                <span>{{ t("dashboard.invites.create.submit") }}</span>
            </Button>
            <template v-else>
                <Button v-if="webShare.supported" variant="primary" type="button" @click="webShare.share(minted.url)">
                    <icon name="share" :size="1" />
                    <span>{{ t("music.share.via") }}</span>
                </Button>
                <Button variant="default" type="button" @click="emit('close')">
                    <icon name="check" :size="1" />
                    <span>{{ t("dashboard.invites.create.done") }}</span>
                </Button>
            </template>
        </template>
    </modal>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/typography" as t;

/* The standing `.form` margin minus its bottom half, as in ShareModal: nothing follows the field
   inside the dialog, so the bottom half would only pad what ModalBody already pads. */
.form {
    margin-bottom: 0;
}

/* Monospaced like the share link — a reader checks a URL character by character before sending
   it — and a pointer, because the field acts on a click rather than taking a caret. */
.invite-modal__link {
    font-family: map.get(t.$c-share-modal, "link");

    cursor: pointer;
}
</style>
