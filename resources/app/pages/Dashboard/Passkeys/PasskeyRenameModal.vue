<script setup lang="ts">
/******************************************************************************
 * PasskeyRenameModal
 * Rename one of the reader's passkeys — the way to tell two "Passkey" rows apart, or to call a
 * hardware key by its colour.
 *
 * AN INERTIA <Form>, because renaming is an ordinary save: the server answers with the page and
 * a flash, and a refused name comes back as the field's error. No password confirmation — a
 * name changes nothing about who can sign in (routes/web.auth.php).
 *
 * The submit button sits in the modal's footer, outside the <Form>, so it names the form by id,
 * and the form's own `start` / `finish` events drive its disabled state.
 *****************************************************************************/
import { Form } from "@inertiajs/vue3";
import { onMounted, ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import FormInput from "Components/Form/FormInput.vue";
import FormRow from "Components/Form/FormRow.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import type { Passkey } from "Types/passkeys";

const props = defineProps<{
    /** The passkey being renamed — its id is the URL, its name the field's starting value. */
    passkey: Passkey;
}>();

const emit = defineEmits<{ close: [] }>();

const { t } = useI18n();

const name = ref(props.passkey.name);
/** Disables the button for the round trip, so a double press cannot send a second PATCH. */
const saving = ref(false);
const inputRef = ref<InstanceType<typeof FormInput> | null>(null);
onMounted(() => inputRef.value?.$el?.focus());
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ t("dashboard.passkeys.renameModal.header") }}</template>

        <Form
            id="passkey-rename-form"
            :action="`/user/passkeys/${passkey.id}`"
            method="patch"
            class="form"
            :options="{ preserveScroll: true }"
            @start="saving = true"
            @finish="saving = false"
            @success="emit('close')"
            #default="{ errors }"
        >
            <form-row
                for-id="passkey-name"
                :label="t('dashboard.passkeys.renameModal.label')"
                :error="errors.name ?? ''"
                :invalid="!!errors.name"
                :required="true"
                addon-icon="passkey"
            >
                <form-input
                    id="passkey-name"
                    ref="inputRef"
                    v-model="name"
                    type="text"
                    name="name"
                    maxlength="60"
                    autocomplete="off"
                />
            </form-row>
        </Form>

        <template #footer>
            <Button variant="default" type="submit" form="passkey-rename-form" :disabled="saving || !name.trim()">
                <icon name="save" :size="1" />
                <span>{{ t("dashboard.passkeys.renameModal.submit") }}</span>
            </Button>
        </template>
    </modal>
</template>
