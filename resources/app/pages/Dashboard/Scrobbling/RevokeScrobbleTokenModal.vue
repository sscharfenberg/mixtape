<script setup lang="ts">
/******************************************************************************
 * RevokeScrobbleTokenModal
 * The confirmation in front of disconnecting a device — what saying yes does, and what it leaves.
 *
 * It says both halves because a reader worries about the second: the device stops reporting at
 * once, and the listens it already reported STAY in the history (they were real listens). A
 * reader who wants the phone back sets it up with a new token; the old one cannot be revived.
 *
 * AN INERTIA VISIT, not a fetch — the page should redraw with one row fewer, and the flash rides
 * back with it (RevokeInviteModal).
 *****************************************************************************/
import { router } from "@inertiajs/vue3";
import { ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";

const props = defineProps<{
    /** The token being revoked — the id the DELETE names. */
    id: string;
    /** The device's name, for the sentence that names it. */
    name: string;
}>();

const emit = defineEmits<{ close: [] }>();

const { t } = useI18n();

/** Disables the button for the round trip, so a double press cannot send a second DELETE. */
const processing = ref(false);

/** Revoke it and let the page redraw. Closes on success only (RevokeShareModal's reasoning). */
function revoke(): void {
    processing.value = true;
    router.delete(`/scrobble-tokens/${props.id}`, {
        preserveScroll: true,
        onSuccess: () => emit("close"),
        onFinish: () => (processing.value = false)
    });
}
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ t("dashboard.scrobbling.revoke.header") }}</template>

        <p>{{ t("dashboard.scrobbling.revoke.body", { name }) }}</p>

        <template #footer>
            <Button variant="default" type="button" :disabled="processing" @click="revoke">
                <icon name="delete" :size="1" />
                <span>{{ t("dashboard.scrobbling.revoke.confirm") }}</span>
            </Button>
        </template>
    </modal>
</template>
