<script setup lang="ts">
/******************************************************************************
 * PasskeyDeleteModal
 * The confirmation in front of removing a passkey — and, mostly, what removing one does NOT do.
 *
 * IT EXISTS TO SAY WHAT IS SAFE. The fear a reader brings to this button is locking themselves
 * out; they cannot, because the password keeps working, and the dialog says so first. Then the
 * one thing that is not obvious: the passkey is gone from THIS account, but the password manager
 * may still hold it. Where the browser supports the Signal API the section tells it to drop the
 * passkey (usePasskeyManagement); where it does not, the manager keeps offering a passkey that
 * no longer opens anything, and the reader is told where to delete it.
 *
 * IT NAMES THE PASSKEY, because a list of similar rows is where a per-row button hits the
 * neighbour of the one meant.
 *
 * The removal itself is the section's (it may need a password first), so this only asks.
 *****************************************************************************/
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";
import type { Passkey } from "Types/passkeys";

defineProps<{
    /** The passkey about to be removed, for the sentence that names it. */
    passkey: Passkey;
    /** A removal is in flight — the button waits for it. */
    processing: boolean;
}>();

const emit = defineEmits<{
    /** The reader confirmed; the section removes it. */
    confirm: [];
    close: [];
}>();

const { t } = useI18n();
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ t("dashboard.passkeys.deleteModal.header") }}</template>

        <p>{{ t("dashboard.passkeys.deleteModal.intro", { name: passkey.name }) }}</p>
        <p>{{ t("dashboard.passkeys.deleteModal.manager") }}</p>

        <template #footer>
            <Button variant="default" type="button" :disabled="processing" @click="emit('confirm')">
                <icon name="delete" :size="1" />
                <span>{{ t("dashboard.passkeys.deleteModal.confirm") }}</span>
            </Button>
        </template>
    </modal>
</template>
