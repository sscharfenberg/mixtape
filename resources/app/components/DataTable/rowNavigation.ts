/******************************************************************************
 * rowNavigation
 * Shared by DataTableBody (<tr>) and DataTableCards (<article>): decides whether
 * a click on a row is really "open this row's detail page". Colocated with the
 * two components rather than living in a composable, because it is one pure
 * predicate over a MouseEvent and holds no state.
 *
 * A whole row is a big click target that contains other things, so a bare
 * `@click="visit(row.href)"` misfires in three ways — each of them a bug a user
 * notices immediately:
 *
 *   1. controls inside a cell (the selection checkbox, the actions button, a
 *      real <a> on the title — see README → Accessibility) own their own click;
 *      navigating as well would fight them, or double-fire the same visit
 *   2. drag-selecting a song title to copy it ends in a click on the row, which
 *      would throw the listing away just as the text was highlighted
 *   3. ⌘/ctrl/shift-click means "open elsewhere", which `router.visit()` cannot
 *      do — better to leave it to the real link in the title cell than to
 *      hijack it into a same-tab visit that loses the list
 *****************************************************************************/

import { isInteractive } from "Utils/interactive";

/**
 * The attribute a cell slot puts on an area that keeps every click inside it — the gaps between
 * its controls included. A rating cell's five stars are controls the guard already knows, but
 * the padding between them is not, and a press that just misses a star must not throw the
 * listing away. An attribute the guard READS rather than a `@click.stop` in the slot, because
 * stopping the event would also hide it from everything above the row that listens for clicks
 * (a popover's light dismiss among them), when only the row is meant to stand down.
 */
export const OWN_CLICKS_ATTRIBUTE = "data-own-clicks";

/**
 * True when `event` should navigate to the row's detail page. Callers still check
 * that the row actually carries an `href` — this only judges the click itself.
 *
 * "Which elements own their own gesture" lives in Utils/interactive, because the player's
 * keyboard shortcuts need the same list: a second copy would be
 * right the day it was written and wrong the first time a control was added to one of
 * them.
 */
export const isRowNavigation = (event: MouseEvent): boolean => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return false;

    if (isInteractive(event.target)) return false;

    if (event.target instanceof Element && event.target.closest(`[${OWN_CLICKS_ATTRIBUTE}]`) !== null) return false;

    // A drag-select inside the row leaves a non-collapsed selection at click
    // time; a plain click doesn't, because mousedown collapses whatever was
    // selected before the click event is dispatched.
    const selection = window.getSelection();
    if (selection && !selection.isCollapsed) return false;

    return true;
};
