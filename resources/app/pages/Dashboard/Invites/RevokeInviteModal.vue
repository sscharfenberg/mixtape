<script setup lang="ts">
/******************************************************************************
 * RevokeInviteModal
 * The confirmation in front of withdrawing an invite — what saying yes does to the person it was
 * sent to.
 *
 * IT EXISTS FOR THE SAME REASON THE SHARE ONE DOES: the consequence lands on somebody else. The
 * link may be sitting unread in a relative's inbox, and after this it bounces them to the login
 * page. So the dialog names who the invite was for and says what happens to them.
 *
 * AN INERTIA VISIT, not a fetch — the page should redraw with one row fewer, and the flash rides
 * back with it (RevokeShareModal's reasoning).
 *****************************************************************************/
import { router } from "@inertiajs/vue3";
import { ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import Modal from "Components/Modal/Modal.vue";
import Icon from "Components/UI/Icon.vue";

const props = defineProps<{
    /** The invite being withdrawn — the id the DELETE names. */
    id: string;
    /** Who it was for, for the sentence that names it: the note, or the "no note" wording. */
    name: string;
}>();

const emit = defineEmits<{ close: [] }>();

const { t } = useI18n();

/** Disables the button for the round trip, so a double press cannot send a second DELETE. */
const processing = ref(false);

/**
 * Withdraw it and let the page redraw. Closes on success only — RevokeShareModal says why a
 * dialog that closed first, or closed on an error, leaves the reader looking at the wrong thing.
 */
function revoke(): void {
    processing.value = true;
    router.delete(`/invites/${props.id}`, {
        preserveScroll: true,
        onSuccess: () => emit("close"),
        onFinish: () => (processing.value = false)
    });
}
</script>

<template>
    <modal @close="emit('close')">
        <template #header>{{ t("dashboard.invites.revoke.header") }}</template>

        <p>{{ t("dashboard.invites.revoke.body", { name }) }}</p>

        <template #footer>
            <Button variant="default" type="button" :disabled="processing" @click="revoke">
                <icon name="delete" :size="1" />
                <span>{{ t("dashboard.invites.revoke.confirm") }}</span>
            </Button>
        </template>
    </modal>
</template>
