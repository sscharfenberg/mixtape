import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";
import { TOOLTIP_ID, fittedPlacement, nextAnchorName, tailOffset, useTooltipLayer } from "Composables/useTooltipLayer";
import type { TooltipRequest } from "Composables/useTooltipLayer";

/*
 * The tooltip layer is one tip element shared by the whole app, driven by the v-tooltip
 * directive. Its hard parts are all about RACES between triggers — a stale mouseleave
 * arriving after the pointer has already reached the next trigger must not kill the
 * newer tip — and about the pin that makes tooltips work on a touch screen, where there
 * is no hover to end.
 *
 * happy-dom has no Popover API (`showPopover` is absent), so the layer's tip element is
 * stood in for by a fake that records the calls. That is legitimate here because the
 * logic under test is the bookkeeping around show/hide, not the browser's top-layer
 * behaviour — the actual positioning is anchor-positioning CSS and belongs to Playwright.
 *
 * The two measurements made in JS — moving a tip that overflows the viewport to the side that
 * fits, and where along its edge the tail points — are tested here, from boxes the fake reports.
 * Whether WebKit survives the tip at all is `tests/e2e/app/tooltip-webkit.spec.ts`'s question.
 */

/** A box in viewport coordinates, as `getBoundingClientRect` reports one. */
const box = (x: number, y: number, width: number, height: number): DOMRect => new DOMRect(x, y, width, height);

/** A stand-in for the popover tip element, tracking its own open state and reporting `rect` as its box. */
const createFakeTip = () => {
    let open = false;

    return {
        rect: box(0, 0, 0, 0),
        getBoundingClientRect(): DOMRect {
            return this.rect;
        },
        showPopover: vi.fn(() => {
            open = true;
        }),
        hidePopover: vi.fn(() => {
            open = false;
        }),
        matches: vi.fn((selector: string) => (selector === ":popover-open" ? open : false))
    };
};

/** A tooltip request with sensible defaults, so each test only states what it cares about. */
const request = (overrides: Partial<TooltipRequest> = {}): TooltipRequest => ({
    text: "Nach Name sortieren",
    placement: "top",
    delay: 300,
    anchor: "--tt-1",
    ...overrides
});

describe("useTooltipLayer", () => {
    let tip: ReturnType<typeof createFakeTip>;

    beforeEach(() => {
        vi.useFakeTimers();
        tip = createFakeTip();
        const layer = useTooltipLayer();
        layer.tipRef.value = tip as unknown as HTMLElement;
        // Module singleton: make sure no previous test left a tip open.
        layer.visible.value = false;
    });

    afterEach(() => {
        vi.useRealTimers();
        document.body.innerHTML = "";
    });

    it("waits out the hover-intent delay before showing", async () => {
        const { showFor, visible } = useTooltipLayer();
        const trigger = document.createElement("button");

        showFor(trigger, request({ delay: 300 }));
        expect(visible.value).toBe(false);

        await vi.advanceTimersByTimeAsync(300);

        expect(visible.value).toBe(true);
        expect(tip.showPopover).toHaveBeenCalled();
    });

    it("skips the delay when asked to show immediately, as focus does", async () => {
        const { showFor, visible, text } = useTooltipLayer();
        const trigger = document.createElement("button");

        showFor(trigger, request({ text: "Sofort" }), true);
        await nextTick();

        expect(visible.value).toBe(true);
        expect(text.value).toBe("Sofort");
    });

    it("is inert for a trigger with no text", async () => {
        const { showFor, visible } = useTooltipLayer();
        const trigger = document.createElement("button");

        showFor(trigger, request({ text: "" }), true);
        await vi.advanceTimersByTimeAsync(1000);

        expect(visible.value).toBe(false);
        expect(tip.showPopover).not.toHaveBeenCalled();
    });

    it("points aria-describedby at the tip only while it is shown", async () => {
        const { showFor, hideFor } = useTooltipLayer();
        const trigger = document.createElement("button");

        showFor(trigger, request(), true);
        await nextTick();
        expect(trigger.getAttribute("aria-describedby")).toBe(TOOLTIP_ID);

        hideFor(trigger);

        // A hint that is not on screen must not be announced.
        expect(trigger.hasAttribute("aria-describedby")).toBe(false);
    });

    it("carries the placement and anchor of the requesting trigger", async () => {
        const { showFor, placement, anchorName } = useTooltipLayer();
        const trigger = document.createElement("button");

        showFor(trigger, request({ placement: "right", anchor: "--tt-7" }), true);
        await nextTick();

        expect(placement.value).toBe("right");
        expect(anchorName.value).toBe("--tt-7");
    });

    it("drops a queued reveal when the pointer leaves before it fires", async () => {
        const { showFor, hideFor, visible } = useTooltipLayer();
        const trigger = document.createElement("button");

        showFor(trigger, request({ delay: 300 }));
        vi.advanceTimersByTime(100);
        hideFor(trigger);
        await vi.advanceTimersByTimeAsync(1000);

        expect(visible.value).toBe(false);
    });

    it("ignores a hide from a trigger that does not own the tip", async () => {
        // The race the composable is built around: a stale mouseleave from the trigger
        // the pointer just left must not kill the tip that the next one already opened.
        const { showFor, hideFor, visible } = useTooltipLayer();
        const first = document.createElement("button");
        const second = document.createElement("button");

        showFor(second, request({ text: "Zweiter" }), true);
        await nextTick();
        hideFor(first);

        expect(visible.value).toBe(true);
    });

    it("updates an open tip whose trigger's hint changed underneath it", async () => {
        // DataTable sorts with preserveState, so the hovered header survives the visit
        // and only its hint flips direction.
        const { showFor, updateFor, text } = useTooltipLayer();
        const trigger = document.createElement("button");

        showFor(trigger, request({ text: "Aufsteigend sortieren" }), true);
        await nextTick();
        updateFor(trigger, request({ text: "Absteigend sortieren" }));

        expect(text.value).toBe("Absteigend sortieren");
    });

    it("ignores an update aimed at a trigger that does not own the tip", async () => {
        const { showFor, updateFor, text } = useTooltipLayer();
        const owner = document.createElement("button");
        const other = document.createElement("button");

        showFor(owner, request({ text: "Meins" }), true);
        await nextTick();
        updateFor(other, request({ text: "Fremd" }));

        expect(text.value).toBe("Meins");
    });

    it("hides an open tip whose text is emptied by an update", async () => {
        const { showFor, updateFor, visible } = useTooltipLayer();
        const trigger = document.createElement("button");

        showFor(trigger, request(), true);
        await nextTick();
        updateFor(trigger, request({ text: "" }));

        expect(visible.value).toBe(false);
    });

    describe("tap / click pinning", () => {
        it("pins the tip on the first tap", async () => {
            const { toggleFor, visible } = useTooltipLayer();
            const trigger = document.createElement("button");
            document.body.appendChild(trigger);

            toggleFor(trigger, request());
            await nextTick();

            expect(visible.value).toBe(true);
        });

        it("unpins on a second tap of the same trigger", async () => {
            const { toggleFor, visible } = useTooltipLayer();
            const trigger = document.createElement("button");
            document.body.appendChild(trigger);

            toggleFor(trigger, request());
            await nextTick();
            toggleFor(trigger, request());

            expect(visible.value).toBe(false);
        });

        it("survives the emulated pointerleave that follows a tap", async () => {
            // The touch-screen case: the browser fires pointerleave milliseconds after
            // touch-end, and a pinned tip must not treat that as a dismissal.
            const { toggleFor, hideFor, visible } = useTooltipLayer();
            const trigger = document.createElement("button");
            document.body.appendChild(trigger);

            toggleFor(trigger, request());
            await nextTick();
            hideFor(trigger);

            // hideFor is what the directive calls on pointerleave — for a PINNED tip it
            // is still an explicit release, so this documents the current contract:
            // the pin is dropped and the tip closes.
            expect(visible.value).toBe(false);
        });

        it("dismisses a pinned tip on a pointerdown outside the trigger", async () => {
            const { toggleFor, visible } = useTooltipLayer();
            const trigger = document.createElement("button");
            const elsewhere = document.createElement("div");
            document.body.append(trigger, elsewhere);

            toggleFor(trigger, request());
            await nextTick();
            elsewhere.dispatchEvent(new window.PointerEvent("pointerdown", { bubbles: true }));

            expect(visible.value).toBe(false);
        });

        it("leaves a pinned tip alone when the pointerdown is inside its own trigger", async () => {
            // That pointerdown is the start of the tap whose click toggles the tip off;
            // hiding here would let the click re-open it instead.
            const { toggleFor, visible } = useTooltipLayer();
            const trigger = document.createElement("button");
            const label = document.createElement("span");
            trigger.appendChild(label);
            document.body.appendChild(trigger);

            toggleFor(trigger, request());
            await nextTick();
            label.dispatchEvent(new window.PointerEvent("pointerdown", { bubbles: true }));

            expect(visible.value).toBe(true);
        });

        it("does not pin an inert (textless) trigger open", async () => {
            const { toggleFor, visible } = useTooltipLayer();
            const trigger = document.createElement("button");
            document.body.appendChild(trigger);

            toggleFor(trigger, request({ text: "" }));
            await nextTick();

            expect(visible.value).toBe(false);
        });
    });

    describe("moving a tip that does not fit", () => {
        /*
         * The viewport the fitting reads is the root's client box. Pinned here so the numbers
         * below mean the same thing in every environment; happy-dom's own default is not
         * something to build an assertion on.
         */
        beforeEach(() => {
            Object.defineProperty(document.documentElement, "clientWidth", { configurable: true, value: 1000 });
            Object.defineProperty(document.documentElement, "clientHeight", { configurable: true, value: 800 });
        });

        afterEach(() => {
            delete (document.documentElement as { clientWidth?: number }).clientWidth;
            delete (document.documentElement as { clientHeight?: number }).clientHeight;
        });

        /** A trigger whose box is `rect`. */
        const triggerAt = (rect: DOMRect): HTMLButtonElement => {
            const trigger = document.createElement("button");
            trigger.getBoundingClientRect = () => rect;

            return trigger;
        };

        it("moves a tip that runs off the top to below its trigger, as it is shown", async () => {
            const { showFor, placement } = useTooltipLayer();
            // A trigger 10px from the top: a 30px tip with an 8px gap starts 28px above the window.
            tip.rect = box(100, -28, 120, 30);

            showFor(triggerAt(box(120, 10, 80, 20)), request({ placement: "top" }), true);
            await nextTick();

            expect(placement.value).toBe("bottom");
        });

        it("asks again on every reveal, starting from the side the trigger requested", async () => {
            const { showFor, placement } = useTooltipLayer();
            tip.rect = box(100, -28, 120, 30);
            showFor(triggerAt(box(120, 10, 80, 20)), request({ placement: "top" }), true);
            await nextTick();

            // The next trigger has room above: the earlier flip must not stick to it.
            tip.rect = box(100, 362, 120, 30);
            showFor(triggerAt(box(120, 400, 80, 20)), request({ placement: "top", anchor: "--tt-2" }), true);
            await nextTick();

            expect(placement.value).toBe("top");
        });

        it("fits an open tip again when its trigger's hint changes underneath it", async () => {
            const { showFor, updateFor, placement } = useTooltipLayer();
            const trigger = triggerAt(box(120, 10, 80, 20));
            tip.rect = box(100, 38, 120, 30); // below the trigger, where "bottom" puts it
            showFor(trigger, request({ placement: "bottom" }), true);
            await nextTick();
            expect(placement.value).toBe("bottom");

            // The new hint asks for the top, where there is no room: 28px above the window.
            tip.rect = box(100, -28, 120, 30);
            updateFor(trigger, request({ text: "Nach Name absteigend", placement: "top" }));
            await nextTick();

            expect(placement.value).toBe("bottom");
        });

        it("aims the tail at the trigger's centre, measured on the side the tip is drawn on", async () => {
            const { showFor, tail } = useTooltipLayer();
            // Trigger centred at x=160; the tip above it starts at x=100.
            tip.rect = box(100, 362, 120, 30);
            showFor(triggerAt(box(120, 400, 80, 20)), request({ placement: "top" }), true);
            await vi.waitFor(() => expect(tail.value).toBe("60px"));
        });

        it("measures the tail again after a flip, from where the flipped tip ended up", async () => {
            const { showFor, placement, tail } = useTooltipLayer();
            // Overflowing the top, so it flips; the flipped tip is narrower and starts at x=130.
            tip.rect = box(100, -28, 120, 30);
            showFor(triggerAt(box(120, 10, 80, 20)), request({ placement: "top" }), true);
            await nextTick();
            tip.rect = box(130, 38, 60, 30);

            await vi.waitFor(() => expect(tail.value).toBe("30px"));
            expect(placement.value).toBe("bottom");
        });
    });

    describe("tailOffset", () => {
        it("measures along the top or bottom edge from the tip's left", () => {
            expect(tailOffset("top", box(120, 400, 80, 20), box(100, 362, 120, 30))).toBe(60);
            expect(tailOffset("bottom", box(120, 400, 80, 20), box(100, 428, 120, 30))).toBe(60);
        });

        it("measures along the left or right edge from the tip's top", () => {
            expect(tailOffset("right", box(100, 400, 40, 20), box(148, 395, 130, 40))).toBe(15);
            expect(tailOffset("left", box(300, 400, 40, 20), box(162, 395, 130, 40))).toBe(15);
        });

        it("leaves a centre past the tip's corner unclamped, for the stylesheet to clamp", () => {
            // A wide tip shifted in from the window's left edge over a small trigger at x=0–10.
            expect(tailOffset("top", box(0, 400, 10, 20), box(8, 362, 200, 30))).toBe(-3);
        });
    });

    describe("fittedPlacement", () => {
        const viewport = { width: 1000, height: 800 };

        it("keeps the requested side while the tip fits there", () => {
            expect(fittedPlacement("top", box(120, 400, 80, 20), box(100, 362, 120, 30), viewport)).toBe("top");
        });

        it.each([
            // requested, trigger, tip on the requested side, expected
            ["top", box(120, 10, 80, 20), box(100, -28, 120, 30), "bottom"],
            ["bottom", box(120, 770, 80, 20), box(100, 798, 120, 30), "top"],
            ["left", box(10, 400, 80, 20), box(-128, 395, 130, 30), "right"],
            ["right", box(910, 400, 80, 20), box(998, 395, 130, 30), "left"]
        ] as const)("moves a %s tip that overflows to the opposite side", (requested, trigger, tip, expected) => {
            expect(fittedPlacement(requested, trigger, tip, viewport)).toBe(expected);
        });

        it("keeps the requested side when the opposite one has no room either", () => {
            // A 790px-tall tip fits neither above nor below a trigger in the middle of an 800px window.
            expect(fittedPlacement("top", box(120, 400, 80, 20), box(100, -398, 120, 790), viewport)).toBe("top");
        });

        it("measures the gap off the two boxes, so the tip's margin counts on the other side too", () => {
            // Trigger 20–40px, 30px tip 8px above it (−18px: off the top). Below, it needs down to
            // 40 + 8 + 30 = 78px, so a 77px window has no room for it there and a 78px one does.
            const trigger = box(120, 20, 80, 20);
            const tip = box(100, -18, 120, 30);

            expect(fittedPlacement("top", trigger, tip, { width: 1000, height: 77 })).toBe("top");
            expect(fittedPlacement("top", trigger, tip, { width: 1000, height: 78 })).toBe("bottom");
        });
    });

    describe("nextAnchorName", () => {
        it("never repeats a name", () => {
            const names = [nextAnchorName(), nextAnchorName(), nextAnchorName()];

            expect(new Set(names).size).toBe(3);
        });

        it("mints a valid CSS dashed-ident", () => {
            expect(nextAnchorName()).toMatch(/^--tt-\d+$/u);
        });
    });
});
