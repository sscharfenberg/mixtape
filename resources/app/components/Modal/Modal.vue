<script setup lang="ts">
/******************************************************************************
 * Modal
 * A native <dialog>-backed modal: Teleported to <body>, opened via showModal()
 * on mount, closed on Escape / backdrop click (pressed
 * and released on the backdrop — a drag out of a field is not one) / the header's
 * close button, with a CSS enter/exit animation when motion is
 * allowed. Slots: #header (title), default (body), #footer (optional — the
 * body drops its bottom radius padding when there's no footer).
 *****************************************************************************/
import { onMounted, ref, useId } from "vue";
import ModalBody from "./ModalBody.vue";
import ModalFooter from "./ModalFooter.vue";
import ModalHeader from "./ModalHeader.vue";

const props = withDefaults(
    defineProps<{
        /**
         * Refuse every way of closing — Escape, the backdrop, the header's button — while true.
         *
         * For the moment a dialog is waiting on a write whose answer only it can show: the invite
         * mint returns the one copy of a link, and a dialog closed mid-request would create the
         * invite and drop its link on a component that no longer exists. Cancelling the request
         * instead would not help — the row may already be written by the time the abort lands.
         *
         * Escape needs two guards, because preventing `cancel` is not enough on its own: a
         * browser with close watchers makes a second Escape's `cancel` non-cancelable unless the
         * reader has clicked or typed in between, and closes the dialog regardless. So while
         * locked the dialog is `closedby="none"` (no close request at all where that is
         * supported), and a close the browser forces anyway is undone by re-opening it.
         */
        locked?: boolean;
    }>(),
    { locked: false }
);

const emit = defineEmits<{ close: [] }>();
const modalRef = ref<HTMLDialogElement | null>(null);
const contentRef = ref<HTMLDivElement | null>(null);
const isClosing = ref(false);

/*
 * GENERATED, not the fixed "modal" / "modal-body" these were: an id must be unique in the
 * document, and a page that mounts two modal-holding components (the shares page does) would
 * otherwise put two elements under one id, at which point `aria-labelledby` names whichever
 * the browser resolves first. `useId` is per-instance and stable across SSR.
 */
const dialogId = useId();
const titleId = useId();
const bodyId = useId();

/**
 * Open the native dialog via `showModal()`.
 *
 * Resets the local closing flag first so that any previous close animation
 * state does not leak into the next open cycle.
 */
const openModal = () => {
    const modal = modalRef.value;
    if (!modal) return;
    isClosing.value = false;
    modal.showModal();
};

/**
 * Close the dialog with an optional exit animation.
 *
 * If motion isn't explicitly allowed (reduced, or the preference is
 * unknown/unsupported) or the content node is unavailable, the dialog closes
 * immediately. Otherwise, it applies the `is-closing` state and waits for the
 * content animation to finish before calling `close()`. Either way the parent
 * hears of it from the native `close` event (onDialogClose), not from here.
 */
const closeModal = () => {
    const modal = modalRef.value;
    const content = contentRef.value;
    if (!modal?.open || isClosing.value || props.locked) return;
    if (!window.matchMedia("(prefers-reduced-motion: no-preference)").matches || !content) {
        modal.close();
        return;
    }
    isClosing.value = true;
    const handleAnimationEnd = (event: AnimationEvent) => {
        if (event.target !== content) return;
        if (modal.open) modal.close();
    };
    content.addEventListener("animationend", handleAnimationEnd, { once: true });
};

/**
 * The dialog has closed — through the exit path above, or because the BROWSER closed it on its
 * own (a second Escape during the fade, which a close watcher may refuse to let us cancel).
 *
 * The one place `close` is emitted, so a consumer hears about every way the dialog can go: a
 * native close the component did not start would otherwise leave the parent believing it is still
 * open, with nothing on screen to press. While locked the close is undone instead, by opening the
 * dialog again.
 */
const onDialogClose = () => {
    isClosing.value = false;
    const modal = modalRef.value;
    if (props.locked && modal) {
        modal.showModal();
        return;
    }
    emit("close");
};

/**
 * Intercept native cancel requests (for example Escape key presses) so the
 * modal can run its exit animation before the dialog is actually closed.
 *
 * @param event - Native dialog cancel event.
 */
const onDialogCancel = (event: Event) => {
    event.preventDefault();
    closeModal();
};

/**
 * Whether the press that started the current click landed on the backdrop (the dialog element
 * itself) rather than inside the panel. Set on `pointerdown`, spent by the click that follows.
 */
let pressedOnBackdrop = false;

/**
 * Note where a press began, so {@link onDialogClick} can tell a click ON the backdrop from a
 * drag that merely ENDED there.
 *
 * @param event - Pointer event emitted by the dialog element (or bubbled up from the panel).
 */
const onDialogPointerdown = (event: PointerEvent) => {
    pressedOnBackdrop = event.target === event.currentTarget;
};

/**
 * Close the modal when the reader clicks the backdrop — pressed AND released there.
 *
 * The click's own target is not enough. A browser dispatches `click` on the nearest common
 * ancestor of where the press started and where it ended, so selecting text in a field and
 * releasing past the panel's edge clicks the DIALOG, and closing on that throws away what was
 * typed: an invite's note, the password confirming an account deletion, a 2FA code. So the press
 * has to have started on the backdrop too.
 *
 * @param event - Mouse click event emitted by the dialog element.
 */
const onDialogClick = (event: MouseEvent) => {
    const onBackdrop = pressedOnBackdrop && event.target === event.currentTarget;
    pressedOnBackdrop = false;
    if (onBackdrop) closeModal();
};

/**
 * Open the dialog immediately after mount so rendering this component
 * behaves like "show this modal now" for consumers.
 */
onMounted(() => {
    openModal();
});
</script>

<template>
    <!--
        Teleport to <body> so the modal's DOM lives outside whatever parent
        rendered <Modal>. Without this, mounting the modal inside a clickable
        ancestor means a click on the close button could still be treated as a
        click "inside" that ancestor.
    -->
    <Teleport to="body">
<!--
            `aria-labelledby` points at the header's own <h3>. `showModal()` gives the element
            role="dialog", and a dialog with no accessible name is announced as just "dialog" —
            the title is on screen either way, so nothing but a screen reader notices it missing.
        -->
        <dialog
            :id="dialogId"
            ref="modalRef"
            class="modal-dialog"
            :class="{ 'is-closing': isClosing }"
            :closedby="locked ? 'none' : 'closerequest'"
            :aria-labelledby="titleId"
            @cancel="onDialogCancel"
            @close="onDialogClose"
            @pointerdown="onDialogPointerdown"
            @click="onDialogClick"
        >
            <div ref="contentRef" class="modal-dialog__content">
                <modal-header :title-id="titleId" @close="closeModal"><slot name="header" /></modal-header>
                <modal-body :id="bodyId" :has-footer="!!$slots.footer"><slot /></modal-body>
                <modal-footer v-if="$slots.footer"><slot name="footer" /></modal-footer>
            </div>
        </dialog>
    </Teleport>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;
@use "Abstracts/timings" as ti;

.modal-dialog {
    position: fixed;

    overflow-y: hidden;
    width: 100dvw;
    height: 100dvh;
    max-height: 100dvh;
    padding: 0;
    border: 0;
    margin: 0 auto;

    background: transparent;
    outline: 0;

    &::backdrop {
        background: map.get(c.$c-modal, "backdrop");
        backdrop-filter: blur(10px);
    }

    &__content {
        display: flex;
        flex-direction: column;

        // Bounded by viewport (minus the vertical margin below) but free to
        // shrink for small content — the body flex-grows to fill whatever
        // space is available inside this cap.
        overflow: hidden;
        width: 100%;
        max-width: map.get(s.$c-modal, "max-width");
        max-height: calc(100dvh - 2rem);
        border: map.get(s.$c-modal, "border") solid map.get(c.$c-modal, "border");
        margin: 1rem auto;

        background-color: map.get(c.$c-modal, "background");
        color: map.get(c.$c-modal, "surface");
        border-radius: map.get(s.$c-modal, "radius");
    }

    @media (prefers-reduced-motion: no-preference) {
        &[open]::backdrop {
            animation: modal-backdrop-in ti.$c-modal ease-out forwards;
        }

        &[open] .modal-dialog__content {
            animation: modal-content-in ti.$c-modal ease-out forwards;
        }

        &.is-closing::backdrop {
            animation: modal-backdrop-out ti.$c-modal ease-in forwards;
        }

        &.is-closing .modal-dialog__content {
            animation: modal-content-out ti.$c-modal ease-in forwards;
        }
    }
}

@media (prefers-reduced-motion: no-preference) {
    @keyframes modal-content-in {
        from {
            opacity: 0;

            transform: translateY(-10rem);
        }

        to {
            opacity: 1;

            transform: translateY(0);
        }
    }

    @keyframes modal-content-out {
        from {
            opacity: 1;

            transform: translateY(0);
        }

        to {
            opacity: 0;

            transform: translateY(-10rem);
        }
    }

    @keyframes modal-backdrop-in {
        from {
            opacity: 0;
        }

        to {
            opacity: 1;
        }
    }

    @keyframes modal-backdrop-out {
        from {
            opacity: 1;
        }

        to {
            opacity: 0;
        }
    }
}
</style>
