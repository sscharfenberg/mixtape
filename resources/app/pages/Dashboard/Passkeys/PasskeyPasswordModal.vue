<script setup lang="ts">
/******************************************************************************
 * PasskeyPasswordModal
 * "Confirm it is you" — shown only when the server has asked for it, in front of adding or
 * removing a passkey.
 *
 * ONLY WHEN ASKED: both actions sit behind `password.confirm`, which stays satisfied for
 * `auth.password_timeout` after any confirmation, so the section first simply tries and opens this on a 423
 * (usePasskeyManagement). Once confirmed, the section re-runs the action from this dialog's own
 * button press — so for "add", the browser's passkey dialog follows a click the reader just made.
 *
 * WHY THE PASSWORD AT ALL: a passkey is a permanent way into the account, and a session left
 * open on a shared computer must not be enough to plant one.
 *
 * IT SAYS HOW LONG: "for the next 3 hours", from the server's own setting, rather than a "for a
 * while" that leaves the reader guessing when they will be asked again.
 *****************************************************************************/
import { computed, onMounted, ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import FormInput from "Components/Form/FormInput.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import FormRow from "Components/Form/FormRow.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import { formatHoursOrMinutes } from "Utils/formatting";

const props = defineProps<{
    /** The server's refusal of the last attempt, shown under the field; '' for none. */
    error: string;
    /** A confirmation — or the action it unlocked — is in flight. */
    processing: boolean;
    /** How long a confirmation lasts, in seconds — the server's `auth.password_timeout`. */
    confirmedFor: number;
}>();

const emit = defineEmits<{
    /** The reader entered their password; the section checks it. */
    confirm: [password: string];
    close: [];
}>();

const { t, locale } = useI18n();

/** The intro, naming how long the confirmation lasts in the reader's language ("3 Stunden"). */
const intro = computed(() =>
    t("dashboard.passkeys.passwordModal.intro", { duration: formatHoursOrMinutes(props.confirmedFor, locale.value, "long") })
);

const password = ref("");
const showPassword = ref(false);
const passwordRef = ref<InstanceType<typeof FormInput> | null>(null);
onMounted(() => passwordRef.value?.$el?.focus());
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ t("dashboard.passkeys.passwordModal.header") }}</template>

        <form id="passkey-password-form" class="form" novalidate @submit.prevent="emit('confirm', password)">
            <form-legend :items="[{ slot: 'intro', icon: 'security' }]">
                <template #intro>{{ intro }}</template>
            </form-legend>

            <form-row
                for-id="passkey-password"
                :label="t('dashboard.passkeys.passwordModal.label')"
                :required="true"
                addon-icon="key"
                :error="error"
                :invalid="!!error"
            >
                <form-input
                    id="passkey-password"
                    ref="passwordRef"
                    v-model="password"
                    :type="showPassword ? 'text' : 'password'"
                    name="password"
                    autocomplete="current-password"
                />
                <template #button>
                    <button
                        type="button"
                        tabindex="-1"
                        :aria-label="showPassword ? t('common.hidePassword') : t('common.showPassword')"
                        @mousedown.prevent
                        @click="showPassword = !showPassword"
                    >
                        <icon :name="showPassword ? 'visibility-off' : 'visibility-on'" />
                        <span>{{ showPassword ? t("common.hide") : t("common.show") }}</span>
                    </button>
                </template>
            </form-row>
        </form>

        <template #footer>
            <Button
                variant="default"
                type="submit"
                form="passkey-password-form"
                :disabled="processing || !password"
            >
                <icon name="check" :size="1" />
                <span>{{ t("dashboard.passkeys.passwordModal.submit") }}</span>
            </Button>
        </template>
    </modal>
</template>
