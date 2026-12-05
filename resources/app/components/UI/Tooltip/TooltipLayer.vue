<script setup lang="ts">
/******************************************************************************
 * TooltipLayer
 * The app's *single* floating tip. Mounted once in FullLayout — every trigger,
 * whether it uses the `v-tooltip` directive or the Tooltip wrapper, shows this
 * one node against its own CSS anchor (state comes from the useTooltipLayer
 * singleton). One node instead of one-per-trigger is what makes tooltips on a
 * table's every header (or every row) free.
 *
 * It is a native `popover`, so it renders in the top layer and can't be clipped
 * by an `overflow:hidden` / stacking-context ancestor (a widget frame, the
 * sticky thead), and it is placed purely by CSS anchor positioning — no JS
 * positioning library, and the tip tracks its anchor on scroll for free.
 *
 * Teleported to <body>, which also puts it after every possible trigger in tree
 * order — a requirement of anchor positioning, since a positioned element can
 * only anchor to an element that precedes it. Teleporting does NOT cost us the
 * scoped style: the scope attribute is stamped on this component's own markup,
 * so it travels with the node.
 *****************************************************************************/
import { TOOLTIP_ID, useTooltipLayer } from "Composables/useTooltipLayer";

const { tipRef, text, anchorName, placement, tail } = useTooltipLayer();
</script>

<template>
    <Teleport to="body">
        <span
            :id="TOOLTIP_ID"
            ref="tipRef"
            popover="manual"
            role="tooltip"
            class="tooltip-layer"
            :data-placement="placement"
            :style="{ '--tooltip-anchor': anchorName, '--tooltip-area': placement, '--tooltip-tail': tail }"
            >{{ text }}</span
        >
    </Teleport>
</template>

<style scoped lang="scss">
/**
 * Everything visual about a tooltip lives here — the one place to look, and the
 * one place to adapt when this folder is copied into another project (see
 * ./README.md → Styling). Every literal comes from a contextual token group:
 *
 *   c.$c-tooltip  → colors/components/_tooltip.scss   (background, surface)
 *   s.$c-tooltip  → sizes/components/_tooltip.scss    (padding, radius, max-width, gap, arrow)
 *
 * Placement is fed by what the template writes on the element: `--tooltip-anchor`
 * (the `anchor-name` of the trigger that currently owns the tip, set inline on
 * that trigger by the v-tooltip directive), `--tooltip-area` and `data-placement`
 * (the side the tip is drawn on, after useTooltipLayer has fitted it) and
 * `--tooltip-tail` (where along that edge the trigger's centre lies). The tip
 * itself needs no z-index — it is in the top layer, above every stacking context
 * by definition; the only z-index here is the tail's, tucking it behind this
 * element's own background inside the stacking context `isolation` creates below.
 *
 * THREE THINGS ARE MISSING ON PURPOSE, each of which froze Safari's whole page with
 * nothing in the console, and Chromium not at all: a `position-try-fallbacks` list
 * (the flip to the side that fits is useTooltipLayer's `fittedPlacement`), any
 * transition (the tip simply appears), and a tail anchored to the tip itself (it
 * is aimed from a measurement instead — `tailOffset` says what was measured).
 * tests/e2e/app/tooltip-webkit.spec.ts drives tips in WebKit to keep it so.
 */
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.tooltip-layer {
    position: fixed;

    // NO `position-try-fallbacks`, unlike PopOver — WebKit hangs on one (see the note
    // at the top). The flip is useTooltipLayer's `fittedPlacement`.

    // `visible`, over the popover UA sheet's `overflow: auto`: the tail below is
    // absolutely positioned half OUTSIDE this box, and a scroll container clips it
    // away — the bubble then reads as a box pointing at nothing.
    overflow: visible;

    width: max-content;
    max-width: map.get(s.$c-tooltip, "max-width");
    padding: map.get(s.$c-tooltip, "padding");
    border: 0;
    margin: map.get(s.$c-tooltip, "gap");

    background-color: map.get(c.$c-tooltip, "background");
    color: map.get(c.$c-tooltip, "surface");

    border-radius: map.get(s.$c-tooltip, "radius");

    font-size: 0.85rem;
    line-height: 1.3;

    // A hint is never interactive, and this one node roams the whole page — so it
    // must not swallow the hover or click of whatever it happens to cover (a
    // "bottom" tip on a sticky table header sits right over the first row).
    pointer-events: none;

    // NO `anchor-name` here, though the tail could then read the tip's edges with
    // `anchor()`: a tail anchored to its own tip hangs WebKit on the next view
    // transition (see the note at the top), and nothing else needs the name.
    position-anchor: var(--tooltip-anchor);
    position-area: var(--tooltip-area);

    // The tail below paints *beneath this element's text* (z-index: -1 — above the
    // box's own background, below its content), so the half of it that lies inside
    // the box can never cover a letter. That needs a stacking context of our own — a
    // top-layer popover is not guaranteed to provide one, and without it a negative
    // z-index would drop the tail behind the page.
    isolation: isolate;

    /**
     * The speech-bubble tail: one square, rotated 45°, parked with its *centre* on
     * the edge that faces the trigger — the inner half lies under the text in the
     * tip's own colour, the outer half reads as a triangle pointing at the trigger.
     *
     * Positioned inside the tip (`absolute`, the fixed tip being its containing
     * block), on the side `data-placement` names, and slid along that edge to
     * `--tooltip-tail`: the trigger's centre, measured when the tip was shown. The
     * clamp keeps the tail's centre between the tip's two corners when the trigger's
     * centre lies past them — a wide tip shifted in from the window's edge over a
     * small trigger. One measurement holds while the page scrolls, because the tip
     * rides on its trigger; until there is one, the tail sits mid-edge.
     *
     * Guarded on @supports because without anchor positioning the tip renders
     * unanchored (see ./README.md) and a tail would then point at nothing.
     */
    @supports (position-area: top) {
        &::after {
            --tail: #{map.get(s.$c-tooltip, "arrow")};
            --along: clamp(
                calc(var(--tail) / -2),
                calc(var(--tooltip-tail, 50%) - var(--tail) / 2),
                calc(100% - var(--tail) / 2)
            );

            position: absolute;
            z-index: -1;

            width: var(--tail);
            height: var(--tail);

            background-color: map.get(c.$c-tooltip, "background");

            content: "";

            rotate: 45deg;
        }

        &[data-placement="top"]::after {
            top: calc(100% - var(--tail) / 2);
            left: var(--along);
        }

        &[data-placement="bottom"]::after {
            top: calc(var(--tail) / -2);
            left: var(--along);
        }

        &[data-placement="left"]::after {
            top: var(--along);
            left: calc(100% - var(--tail) / 2);
        }

        &[data-placement="right"]::after {
            top: var(--along);
            left: calc(var(--tail) / -2);
        }
    }
}
</style>
