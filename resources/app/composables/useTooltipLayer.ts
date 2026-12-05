import type { Ref } from "vue";
import { nextTick, ref } from "vue";

/** Which side of the trigger the tip sits on — maps 1:1 to a CSS `position-area`. */
export type TooltipPlacement = "top" | "bottom" | "left" | "right";

/** A trigger's fully-resolved tooltip settings, handed over when it asks for the tip. */
export type TooltipRequest = {
    /** The hint text, already translated. An empty string makes the trigger inert. */
    text: string;
    /** Side of the trigger the tip sits on. */
    placement: TooltipPlacement;
    /** ms of hover-intent before a hovered tip appears; focus and taps are immediate. */
    delay: number;
    /** The trigger's CSS `anchor-name` (a dashed-ident), which the tip anchors to. */
    anchor: string;
};

/** Everything the layer component and the `v-tooltip` directive share. */
export type UseTooltipLayerReturn = {
    /** Template ref for the single popover element holding the tip text. */
    tipRef: Ref<HTMLElement | null>;
    /** Text of the currently requested tip. */
    text: Ref<string>;
    /** `anchor-name` of the trigger that owns the tip, for the layer's `position-anchor`. */
    anchorName: Ref<string>;
    /** Side the tip sits on, for the layer's `position-area` — after the fit, so it is the side drawn. */
    placement: Ref<TooltipPlacement>;
    /**
     * Where the tail points: a CSS length from the tip's start edge (left for a tip above or below,
     * top for one beside) to the trigger's centre. "" until a shown tip has been measured.
     */
    tail: Ref<string>;
    /** Reactive open state, for a caller that wants to mirror it. */
    visible: Ref<boolean>;
    /** Hand the tip to `trigger`; `immediate` skips the hover-intent delay (used on focus). */
    showFor: (trigger: HTMLElement, request: TooltipRequest, immediate?: boolean) => void;
    /** Release the tip from `trigger` — hides it, or just drops its queued reveal. */
    hideFor: (trigger: HTMLElement) => void;
    /** The tap/click path: pin the tip on `trigger`, or unpin it if it's already pinned there. */
    toggleFor: (trigger: HTMLElement, request: TooltipRequest) => void;
    /** Refresh an already-open tip whose trigger's text/placement changed underneath it. */
    updateFor: (trigger: HTMLElement, request: TooltipRequest) => void;
};

/**
 * DOM id of the single tip element. Fixed rather than generated because exactly
 * one layer exists per document; the directive points the active trigger's
 * `aria-describedby` at it while the tip is open.
 */
export const TOOLTIP_ID = "app-tooltip";

// Module-level state — one tip node for the whole app, shared by the v-tooltip
// directive and the Tooltip wrapper component. (MixTape has no Pinia; a module
// singleton is the shared store, same as useToast.) One tip at a time is not a
// limitation but the intent: two hints on screen at once is never right.
const tipRef = ref<HTMLElement | null>(null);
const text = ref("");
const anchorName = ref("");
const placement = ref<TooltipPlacement>("top");
const tail = ref("");
const visible = ref(false);

// The trigger currently owning the open tip, and the one whose reveal is still
// queued behind its hover-intent delay. Tracked separately so a leave/blur or an
// unmount only ever tears down *its own* tip — a stale mouseleave arriving after
// the pointer has reached the next trigger must not kill the newer tip.
let activeTrigger: HTMLElement | null = null;
let pendingTrigger: HTMLElement | null = null;
let timer: ReturnType<typeof setTimeout> | undefined;

// Whether the open tip was *pinned* by a tap/click rather than shown by hover.
// This is what makes tooltips work on a touch screen: there is no hover to end, so
// leaving can't be the dismissal signal — the browser emulates a pointerleave at
// touch-end, milliseconds after the tap that opened the tip. A pinned tip instead
// survives until the same trigger is tapped again or the next pointerdown lands
// outside it (see setPinned / onOutsidePointerDown).
let pinned = false;

// Monotonic counter behind nextAnchorName(); never resets, so a name can't be
// reused by a later trigger while an earlier one is still anchored.
let anchorCounter = 0;

/**
 * Mint a CSS `anchor-name` unique to one trigger. Called once per element by the
 * directive (not per show), because the name is written into the element's inline
 * style and must stay stable for as long as it lives.
 */
export const nextAnchorName = (): string => `--tt-${++anchorCounter}`;

/** The side across the trigger from each placement — where a tip that does not fit goes instead. */
const OPPOSITE: Record<TooltipPlacement, TooltipPlacement> = { top: "bottom", bottom: "top", left: "right", right: "left" };

/**
 * The side a shown tip belongs on: the requested one, or the opposite when the tip overflows the
 * viewport on the requested side AND would fit on the other. A tip that fits nowhere keeps the side
 * it was asked for, so a short window never sends it bouncing to a side that is just as bad.
 *
 * DECIDED HERE, once per reveal, rather than by `position-try-fallbacks` on the tip: WebKit freezes
 * the whole page on a tip with a fallback list — measured in Playwright's WebKit, hovering a stat
 * tile on the Music page, whether the list is `flip-block`, `flip-inline` or named `@position-try`
 * rules, with nothing in the console. What CSS did that this does not: re-flip an open tip while its
 * trigger scrolls towards an edge. A hovered tip closes as the trigger slides out from under the
 * pointer anyway.
 *
 * The gap is read off the two boxes rather than from the stylesheet, so the tip's margin token stays
 * the one place it is decided. Exported for its tests.
 *
 * @param viewport the layout viewport, scrollbars excluded — the box a `position: fixed` tip lives in
 */
export const fittedPlacement = (
    requested: TooltipPlacement,
    trigger: DOMRect,
    tip: DOMRect,
    viewport: { width: number; height: number }
): TooltipPlacement => {
    switch (requested) {
        case "top": {
            const gap = trigger.top - tip.bottom;
            return tip.top < 0 && trigger.bottom + gap + tip.height <= viewport.height ? OPPOSITE.top : requested;
        }
        case "bottom": {
            const gap = tip.top - trigger.bottom;
            return tip.bottom > viewport.height && trigger.top - gap - tip.height >= 0 ? OPPOSITE.bottom : requested;
        }
        case "left": {
            const gap = trigger.left - tip.right;
            return tip.left < 0 && trigger.right + gap + tip.width <= viewport.width ? OPPOSITE.left : requested;
        }
        case "right": {
            const gap = tip.left - trigger.right;
            return tip.right > viewport.width && trigger.left - gap - tip.width >= 0 ? OPPOSITE.right : requested;
        }
    }
};

/**
 * How far along the tip's edge the trigger's centre lies, in px from the tip's start edge: from its
 * left for a tip above or below the trigger, from its top for one beside it. Unclamped — the layer's
 * CSS keeps the tail on the tip, where the tail's size is known. Exported for its tests.
 *
 * MEASURED, rather than read by the tail from the tip in CSS, because that anchors the tip's own
 * `::after` to the tip (an `anchor-name` on the tip, `anchor()` in the tail) — and once a tip like
 * that has been shown, WebKit hangs on the next view transition, which is every animated page change,
 * whether the tip is still open or not. Measured in Playwright's WebKit with a stat tile's tip shown
 * and then an empty `startViewTransition`: frozen with that pair; fine with the tip's `anchor-name`
 * dropped, so the tail's `anchor()` had nothing to read; fine with an `anchor-name` that nothing
 * reads. One reading at reveal holds while the page scrolls, since the tip rides on its trigger.
 */
export const tailOffset = (side: TooltipPlacement, trigger: DOMRect, tip: DOMRect): number =>
    side === "top" || side === "bottom"
        ? trigger.left + trigger.width / 2 - tip.left
        : trigger.top + trigger.height / 2 - tip.top;

/**
 * Measure the open tip against its trigger, move it to the side it fits on ({@link fittedPlacement}),
 * and aim the tail from where it ended up ({@link tailOffset}).
 *
 * Called with the REQUESTED side already flushed to the DOM, so the box measured is where that side
 * puts the tip. The reading forces a layout, which is the point: the corrected side is written in the
 * same task and reaches the DOM in Vue's next flush, before anything is painted. A flip is measured
 * once more after that flush, because a tip beside its trigger may wrap differently on the other side;
 * `activeTrigger` is checked across the wait, since another trigger may own the tip by then.
 */
const fitPlacement = async (tip: HTMLElement, trigger: HTMLElement, requested: TooltipPlacement): Promise<void> => {
    const root = document.documentElement;
    const fitted = fittedPlacement(requested, trigger.getBoundingClientRect(), tip.getBoundingClientRect(), {
        width: root.clientWidth,
        height: root.clientHeight
    });
    if (fitted !== placement.value) {
        placement.value = fitted;
        await nextTick();
        if (activeTrigger !== trigger) return;
    }
    tail.value = `${tailOffset(fitted, trigger.getBoundingClientRect(), tip.getBoundingClientRect())}px`;
};

/** Drop a queued reveal so a tip can't appear after the pointer has moved on. */
const clearTimer = (): void => {
    if (timer !== undefined) {
        clearTimeout(timer);
        timer = undefined;
    }
};

/**
 * Point the tip at `trigger` and promote it into the top layer.
 *
 * The `nextTick()` matters: text and the anchor/area custom properties are
 * reactive, so they must be flushed to the DOM *before* the popover shows —
 * otherwise the first painted frame still carries the previous trigger's anchor,
 * which reads as the tip jumping when moving between two adjacent triggers (two
 * table headers, say). `showPopover()` is guarded on `:popover-open` because it
 * throws when the popover is already open.
 *
 * Every reveal starts *unpinned* — a hover or a tap on another trigger must not
 * inherit the previous one's pin. `toggleFor` re-pins immediately afterwards, which
 * is safe because everything up to the `await` below runs synchronously.
 */
const reveal = async (trigger: HTMLElement, request: TooltipRequest): Promise<void> => {
    setPinned(false);
    pendingTrigger = null;
    activeTrigger = trigger;
    text.value = request.text;
    placement.value = request.placement;
    anchorName.value = request.anchor;

    await nextTick();
    if (activeTrigger !== trigger) return; // another trigger won the race mid-tick

    const el = tipRef.value;
    if (el && !el.matches(":popover-open")) el.showPopover();
    // The tip is a visual affordance, so the trigger keeps its own accessible
    // name; describedby is added only while shown so the description isn't
    // announced for a hint that isn't on screen.
    trigger.setAttribute("aria-describedby", TOOLTIP_ID);
    visible.value = true;
    if (el) await fitPlacement(el, trigger, request.placement);
};

/** Queue (or immediately perform) a reveal for `trigger`; empty text is a no-op. */
const showFor = (trigger: HTMLElement, request: TooltipRequest, immediate = false): void => {
    if (!request.text) return;
    clearTimer();
    if (immediate) {
        pendingTrigger = null;
        void reveal(trigger, request);
    } else {
        pendingTrigger = trigger;
        timer = setTimeout(() => void reveal(trigger, request), request.delay);
    }
};

/** Hide the tip / cancel a queued reveal, but only for the trigger that owns it. */
const hideFor = (trigger: HTMLElement): void => {
    if (pendingTrigger === trigger) {
        clearTimer();
        pendingTrigger = null;
    }
    if (activeTrigger !== trigger) return;

    setPinned(false);
    activeTrigger.removeAttribute("aria-describedby");
    activeTrigger = null;
    const el = tipRef.value;
    if (el && el.matches(":popover-open")) el.hidePopover();
    visible.value = false;
};

/**
 * Dismiss a pinned tip when the next pointerdown lands anywhere else — the touch
 * stand-in for "the pointer left". A pointerdown *inside* the trigger is left alone:
 * that's the start of the tap whose `click` toggles the tip off, and this listener
 * runs first, so hiding here would let that click re-open the tip instead. Scroll
 * gestures dismiss for free, since a touch scroll starts with a pointerdown.
 */
const onOutsidePointerDown = (event: PointerEvent): void => {
    const trigger = activeTrigger;
    if (!trigger) return;
    const target = event.target;
    if (target instanceof Node && trigger.contains(target)) return;
    hideFor(trigger);
};

/**
 * Arm/disarm the pin, keeping the document listener paired with the flag so the app
 * only carries a global pointerdown handler while a pinned tip is actually on screen.
 * Capture phase, so a trigger that stops propagation on the way up can't strand one.
 */
const setPinned = (value: boolean): void => {
    if (value === pinned) return;
    pinned = value;
    if (value) document.addEventListener("pointerdown", onOutsidePointerDown, true);
    else document.removeEventListener("pointerdown", onOutsidePointerDown, true);
};

/**
 * The tap/click path: pin the tip on `trigger`, or hide it when this trigger already
 * has it pinned. Pinning a tip that is merely hover-shown (rather than toggling it
 * straight off) is deliberate — on a touch screen the first tap may already have
 * revealed the tip via focus, and that must still read as "the first tap opened it".
 */
const toggleFor = (trigger: HTMLElement, request: TooltipRequest): void => {
    if (activeTrigger === trigger && pinned) {
        hideFor(trigger);
        return;
    }
    showFor(trigger, request, true);
    // reveal() assigns activeTrigger synchronously, so this doubles as the
    // empty-text guard: an inert trigger is never pinned open.
    if (activeTrigger === trigger) setPinned(true);
};

/**
 * Keep an open tip honest when its trigger's binding changes underneath it.
 * DataTable sorts with `preserveState`, so the hovered header button survives the
 * Inertia visit and only its hint flips direction — without this the tip would
 * keep claiming the old direction until the pointer left and came back.
 *
 * New text can change the tip's size, so it is fitted again once the change has reached the DOM.
 */
const updateFor = (trigger: HTMLElement, request: TooltipRequest): void => {
    if (activeTrigger !== trigger) return;
    if (!request.text) {
        hideFor(trigger);
        return;
    }
    text.value = request.text;
    placement.value = request.placement;

    void nextTick(() => {
        const el = tipRef.value;
        if (activeTrigger === trigger && el) void fitPlacement(el, trigger, request.placement);
    });
};

/**
 * Access the app's single tooltip layer. TooltipLayer.vue consumes the state
 * (and owns `tipRef`); the `v-tooltip` directive drives it through
 * showFor/hideFor/toggleFor/updateFor. Both get the same module singleton, so no
 * wiring or provide/inject is needed between them.
 */
export const useTooltipLayer = (): UseTooltipLayerReturn => ({
    tipRef,
    text,
    anchorName,
    placement,
    tail,
    visible,
    showFor,
    hideFor,
    toggleFor,
    updateFor
});
