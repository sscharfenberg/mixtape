<script setup lang="ts">
/******************************************************************************
 * TwoFactor
 * The dashboard's two-factor-authentication section.
 * A status badge in the headline's #right slot reflects enabled/disabled, and
 * the body swaps between the enable form (TwoFactorDisabled) and the disable +
 * recovery-codes forms (TwoFactorEnabled). The setup modal lives here rather
 * than inside TwoFactorDisabled so it survives the Disabled → Enabled swap that
 * happens the moment Fortify flips `twoFactorEnabled` to true after enrollment.
 * Reads its control flags from the composable (fed by DashboardController props).
 *
 * IT IS ALSO WHERE A FAILURE NO FIELD OWNS IS SHOWN. A QR code or setup key that did not load,
 * recovery codes that could not be fetched or regenerated, a password confirmation answered with
 * a 419: the composable records each in `errors`, and each is raised here as an error toast — the
 * one surface visible both over the setup modal and beside the recovery codes. Without it the
 * modal spins for ever over a QR code that is never coming, and says nothing.
 *****************************************************************************/
import { watch } from "vue";
import { useI18n } from "vue-i18n";
import Badge from "Components/UI/Badge.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import { useToast } from "Composables/useToast";
import { useTwoFactorAuth } from "Composables/useTwoFactorAuth";
import TwoFactorDisabled from "./TwoFactorDisabled.vue";
import TwoFactorEnabled from "./TwoFactorEnabled.vue";
import TwoFactorModal from "./TwoFactorModal.vue";

withDefaults(
    defineProps<{
        /** Which edge the headline's glowing-border tab hugs. */
        align?: "left" | "right";
    }>(),
    {
        align: "left"
    }
);

const { t } = useI18n();

const { twoFactorEnabled, requiresConfirmation, showSetupModal, clearSetupData, errors } = useTwoFactorAuth();
const { addToast } = useToast();

/** The `errors` array whose entries have been raised so far, and how many of them. */
let raisedFrom: string[] | null = null;
let raised = 0;

/**
 * Raise every entry added to `errors` since the last run as an error toast, once each.
 *
 * Counted against the array itself, because the composable both pushes onto it and replaces it
 * (a reset is `errors.value = []`, sometimes followed by a push in the same tick), so neither the
 * length nor a deep watcher's old value can say what is new. A deep watcher also re-runs without
 * a change, which the count makes harmless.
 */
watch(
    errors,
    list => {
        if (list !== raisedFrom) {
            raisedFrom = list;
            raised = 0;
        }
        for (const message of list.slice(raised)) addToast(message, "error");
        raised = list.length;
    },
    { deep: true }
);

/**
 * Close the setup modal and reset transient setup data. Lives on the parent so
 * the modal survives the TwoFactorDisabled → TwoFactorEnabled swap that happens
 * as soon as Fortify flips `twoFactorEnabled` to true.
 */
const handleModalClose = (): void => {
    showSetupModal.value = false;
    clearSetupData();
};
</script>

<template>
    <headline :size="3" anchor-id="twoFactorSection" glow :align="align">
        <icon name="security" />
        {{ t("dashboard.twoFactor.headline") }}
        <template #right>
            <badge v-if="!twoFactorEnabled" type="warning"
                ><icon name="key" :size="1" />{{ t("dashboard.twoFactor.badge.disabled") }}</badge
            >
            <badge v-else type="success"><icon name="security" />{{ t("dashboard.twoFactor.badge.enabled") }}</badge>
        </template>
    </headline>

    <TwoFactorDisabled v-if="!twoFactorEnabled" />
    <TwoFactorEnabled v-else :align="align" />

    <TwoFactorModal v-if="showSetupModal" :requires-confirmation="requiresConfirmation" @close="handleModalClose" />
</template>

<style scoped lang="scss">
@layer components {
    // The badge is slot content we pass into Headline's #right slot, so it keeps
    // this component's scope id — a plain (non-:deep) selector matches it. It
    // inherits the h3 font-size (25.6px), which makes it enormous; shrink it back
    // to a proportional size.
    .badge {
        font-size: 0.8rem;
    }
}
</style>
