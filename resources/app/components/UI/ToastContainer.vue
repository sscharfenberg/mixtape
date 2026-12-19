<script setup lang="ts">
/******************************************************************************
 * ToastContainer
 * Teleports a fixed toast stack to <body> and renders useToast()'s active
 * list. Also bridges Inertia session flash messages into the toast queue:
 * HandleInertiaRequests shares { message, type, duration, nonce }, and we watch
 * the per-response `nonce` (not the flash object, whose reference can repeat
 * after Inertia's prop merge) so the watcher fires for every flash — including
 * two identical messages in a row. Login / logout flash a fast 3000ms toast
 * this way (duration comes from the flash payload).
 *
 * A toast may carry a LINK (`action`) — the passkey offer after a password sign-in
 * is one. Its countdown therefore PAUSES while the pointer is over the toast or
 * focus is inside it, so the link cannot be taken away mid-reach; following the
 * link dismisses the toast, since its offer has then been taken up.
 *
 * Styles live in @/styles/components/_toast.scss (the content is teleported to
 * <body>, so it is styled globally rather than scoped here).
 *****************************************************************************/
import { Link, usePage } from "@inertiajs/vue3";
import { watch } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import { useToast } from "Composables/useToast";
import type { ToastType } from "Composables/useToast";

const { t } = useI18n();
const { activeToasts, addToast, removeToast, pauseToast, resumeToast } = useToast();
const page = usePage();

// { immediate: true } also catches a flash that arrives on the initial page load.
watch(
    () => page.props.flash?.nonce,
    nonce => {
        if (nonce === null || nonce === undefined) return;
        const flash = page.props.flash;
        if (!flash?.message) return;
        addToast(
            flash.message,
            (flash.type as ToastType) ?? "info",
            flash.duration ?? undefined,
            flash.action ?? undefined
        );
    },
    { immediate: true }
);

/**
 * Restart a toast's clock when the reader leaves it — unless they are still on it the other way.
 *
 * Pointer and focus each hold a toast open, and leaving by one must not restart the clock while
 * the other still holds it: a keyboard reader whose mouse happens to drift off, or a pointer
 * resting on the toast while focus moves between its link and its close button (a `focusout`
 * whose `relatedTarget` is still inside).
 */
function onLeave(event: MouseEvent | FocusEvent, id: string): void {
    const item = event.currentTarget as HTMLElement | null;
    if (item) {
        const next = event instanceof FocusEvent ? (event.relatedTarget as Node | null) : null;
        if (event.type === "focusout" && (item.contains(next) || item.matches(":hover"))) return;
        if (event.type === "mouseleave" && item.contains(document.activeElement)) return;
    }
    resumeToast(id);
}

/** Map a toast severity level to its sprite icon name. */
function iconName(type: ToastType): string {
    switch (type) {
        case "success":
            return "check";
        case "warning":
            return "warning";
        case "error":
            return "error";
        case "info":
        default:
            return "info";
    }
}
</script>

<template>
    <Teleport to="body">
        <div
            class="toast-container"
            role="region"
            :aria-label="t('common.notifications')"
            aria-live="polite"
            aria-atomic="false"
        >
            <TransitionGroup name="toast">
                <div
                    v-for="toast in activeToasts"
                    :key="toast.id"
                    class="toast-container__item"
                    :class="`toast-container__item--${toast.type}`"
                    :style="toast.duration > 0 ? { '--toast-duration': `${toast.duration}ms` } : {}"
                    role="alert"
                    @mouseenter="pauseToast(toast.id)"
                    @mouseleave="onLeave($event, toast.id)"
                    @focusin="pauseToast(toast.id)"
                    @focusout="onLeave($event, toast.id)"
                >
                    <icon :name="iconName(toast.type)" />
                    <span class="toast-container__message">
                        {{ toast.message }}
                        <!-- An Inertia visit, NOT prefetched: the passkey offer leads to the
                             dashboard, a page of forms (CLAUDE.md → the prefetch rule). -->
                        <Link
                            v-if="toast.action"
                            class="toast-container__action"
                            :href="toast.action.href"
                            @click="removeToast(toast.id)"
                        >
                            {{ toast.action.label }}
                        </Link>
                    </span>
                    <button
                        class="toast-container__close"
                        :aria-label="t('common.close')"
                        @click="removeToast(toast.id)"
                    >
                        <icon name="close" :size="1" />
                    </button>
                    <div v-if="toast.duration > 0" class="toast-container__progress" />
                </div>
            </TransitionGroup>
        </div>
    </Teleport>
</template>
