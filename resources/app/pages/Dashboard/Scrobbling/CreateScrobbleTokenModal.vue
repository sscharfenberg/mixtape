<script setup lang="ts">
/******************************************************************************
 * CreateScrobbleTokenModal
 * Connect a device: name it, then — once the server has minted its token — the two values the
 * scrobbler app asks for, the address and the token, each in a field that copies on click.
 *
 * TWO STATES IN ONE DIALOG, CreateInviteModal's design and for its reason: the token is shown
 * ONCE (only its hash is stored), so it appears exactly where the reader is already looking,
 * with the sentence saying it will not be shown again beside it.
 *
 * `useHttp`, NOT AN INERTIA VISIT: the answer is a string to show rather than a page, and a visit
 * would carry it across in a session flash — the copy at rest the hashing exists to prevent.
 *
 * THE ADDRESS IS REPEATED HERE although the page shows it too, because the app asks for both in
 * one form: a reader copying from this dialog should not have to close it to find the other half.
 *****************************************************************************/
import { useHttp } from "@inertiajs/vue3";
import { ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import FormInput from "Components/Form/FormInput.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import FormRow from "Components/Form/FormRow.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import { useClipboard } from "Composables/useClipboard";
import { useToast } from "Composables/useToast";
import type { MintedScrobbleToken } from "Types/scrobbling";

const emit = defineEmits<{
    /** The dialog was dismissed — before or after minting. */
    close: [];
    /** A token now exists, so the list behind the dialog is out of date. */
    minted: [];
}>();

const { t } = useI18n();
const { addToast } = useToast();
/** One clipboard per field, so copying the token does not tick the address. */
const endpointClipboard = useClipboard();
const tokenClipboard = useClipboard();

/** The one field the mint takes. */
const form = useHttp<{ name: string }, MintedScrobbleToken>({ name: "" });

/** The minted token once the server has answered; null while the form is showing. */
const minted = ref<MintedScrobbleToken | null>(null);

/** DOM ids, so each label points at its field. */
const NAME_ID = "scrobble-token-name";
const ENDPOINT_ID = "scrobble-token-endpoint";
const TOKEN_ID = "scrobble-token-value";

/**
 * Ask the server for the token.
 *
 * A 422 resolves with nothing and leaves its message on `form.errors` — including the "at most ten
 * devices" one, which the name row shows; anything else that fails gets a toast, a 429 its own.
 */
async function submit(): Promise<void> {
    try {
        const answer = await form.post("/scrobble-tokens");
        if (!answer) return;
        minted.value = answer;
        emit("minted");
    } catch (error) {
        const status = (error as { response?: { status?: number } }).response?.status;
        addToast(
            t(status === 429 ? "dashboard.scrobbling.create.tooMany" : "dashboard.scrobbling.create.failed"),
            "error",
            4000
        );
    }
}

/**
 * Copy one of the two values and select it in its field, so a refused clipboard still leaves the
 * text highlighted for a manual copy (ShareModal's reasoning).
 */
async function copyField(event: Event, value: string, clipboard: ReturnType<typeof useClipboard>): Promise<void> {
    (event.target as HTMLInputElement).select();
    await clipboard.copy(value);
}
</script>

<template>
    <!-- Locked while the mint is in flight: its answer is the only copy of the token. -->
    <modal :locked="form.processing" @close="emit('close')">
        <template #header>{{ t("dashboard.scrobbling.create.header") }}</template>

        <form v-if="!minted" id="scrobble-token-form" class="form" novalidate @submit.prevent="submit">
            <form-row
                :for-id="NAME_ID"
                :label="t('dashboard.scrobbling.create.nameLabel')"
                :error="form.errors.name ?? ''"
                :invalid="!!form.errors.name"
                addon-icon="smartphone"
            >
                <!-- maxlength matches the rule's `max:60`; the rule stays the check. `autofocus` puts
                     the caret here when the dialog opens (CreateInviteModal). -->
                <form-input
                    :id="NAME_ID"
                    v-model="form.name"
                    type="text"
                    name="name"
                    autocomplete="off"
                    maxlength="60"
                    required
                    autofocus
                />
                <template #text>{{ t("dashboard.scrobbling.create.nameHint") }}</template>
            </form-row>
        </form>

        <template v-else>
            <form-legend
                :items="[
                    { slot: 'once', icon: 'warning' },
                    { slot: 'where', icon: 'smartphone' },
                    { slot: 'only', icon: 'info' }
                ]"
            >
                <template #once>{{ t("dashboard.scrobbling.create.once") }}</template>
                <template #where>{{ t("dashboard.scrobbling.create.where") }}</template>
                <template #only>{{ t("dashboard.scrobbling.onlyLibrary") }}</template>
            </form-legend>

            <!-- A div, not a form: there is nothing left to submit (ShareModal's reasoning). -->
            <div class="form">
                <form-row
                    :for-id="ENDPOINT_ID"
                    :label="t('dashboard.scrobbling.create.endpointLabel')"
                    addon-icon="copy"
                    :validated="endpointClipboard.copied.value"
                >
                    <form-input
                        :id="ENDPOINT_ID"
                        :model-value="minted.endpoint"
                        type="text"
                        name="scrobble-endpoint"
                        readonly
                        autocomplete="off"
                        spellcheck="false"
                        class="scrobble-token-modal__value"
                        @click="copyField($event, minted.endpoint, endpointClipboard)"
                        @focus="copyField($event, minted.endpoint, endpointClipboard)"
                    />
                    <template #text>
                        <icon v-if="endpointClipboard.copied.value" name="check" :size="1" />
                        {{
                            endpointClipboard.copied.value
                                ? t("dashboard.scrobbling.copied")
                                : t("dashboard.scrobbling.create.copyHint")
                        }}
                    </template>
                </form-row>

                <form-row
                    :for-id="TOKEN_ID"
                    :label="t('dashboard.scrobbling.create.tokenLabel')"
                    addon-icon="copy"
                    :validated="tokenClipboard.copied.value"
                >
                    <form-input
                        :id="TOKEN_ID"
                        :model-value="minted.token"
                        type="text"
                        name="scrobble-token"
                        readonly
                        autocomplete="off"
                        spellcheck="false"
                        class="scrobble-token-modal__value"
                        @click="copyField($event, minted.token, tokenClipboard)"
                        @focus="copyField($event, minted.token, tokenClipboard)"
                    />
                    <template #text>
                        <icon v-if="tokenClipboard.copied.value" name="check" :size="1" />
                        {{
                            tokenClipboard.copied.value
                                ? t("dashboard.scrobbling.copied")
                                : t("dashboard.scrobbling.create.copyHint")
                        }}
                    </template>
                </form-row>

                <!-- A NEW TAB, never an Inertia visit: navigating would close this dialog, and with it
                     the only copy of the token — the guide is wanted exactly while the token is in view.
                     A plain <a>, because LabelledLink keeps new tabs for external addresses. -->
                <p class="scrobble-token-modal__guide">
                    <a href="/dashboard/scrobbling/guide" target="_blank" rel="noopener" class="text-link">
                        <icon name="question" :size="1" />
                        {{ t("dashboard.scrobbling.create.guideLink") }}
                    </a>
                </p>
            </div>
        </template>

        <template #footer>
            <Button v-if="!minted" variant="primary" type="submit" form="scrobble-token-form" :disabled="form.processing">
                <icon name="smartphone" :size="1" />
                <span>{{ t("dashboard.scrobbling.create.submit") }}</span>
            </Button>
            <Button v-else variant="default" type="button" @click="emit('close')">
                <icon name="check" :size="1" />
                <span>{{ t("dashboard.scrobbling.create.done") }}</span>
            </Button>
        </template>
    </modal>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/typography" as t;

/* The standing `.form` margin minus its bottom half, as in ShareModal: nothing follows inside the
   dialog, so the bottom half would only pad what ModalBody already pads. */
.form {
    margin-bottom: 0;
}

/* Monospaced like a share link — the token is checked character by character if it ever has to be
   typed — and a pointer, because the field acts on a click rather than taking a caret. */
.scrobble-token-modal__value {
    font-family: map.get(t.$c-share-modal, "link");

    cursor: pointer;
}

.scrobble-token-modal__guide {
    margin: 0;
}
</style>
