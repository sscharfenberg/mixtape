import type { Page } from "@playwright/test";
import { expect, test } from "../support/test";

/*
 * THE ONE SPEC THAT RUNS IN WEBKIT, because the failures it guards against happen nowhere else.
 *
 * Three things about the tooltip each froze Safari's whole page — no clicks, no timers, nothing in
 * the console — where Chromium laid the same CSS out without a murmur: a `position-try-fallbacks`
 * list on the tip, a transition still running as the open tip moved to its next trigger, and a
 * tail anchored to the tip itself, which hangs the next VIEW TRANSITION once any tip has been shown. So
 * the tip has none of them (TooltipLayer.vue), and this spec is what notices one coming back. The
 * stat tiles on the Music page are the triggers, as in the reports: wheel-scrolling the page slides
 * one under a resting mouse, and the widget footers hold a tipped refresh button beside the link
 * that leaves the page.
 *
 * "Still answering" is asked with a script round trip raced against a timer: a hung page answers
 * neither that nor any locator, and an assertion that simply waited would only time out without
 * saying why.
 */
// Motion pinned ON: the app only asks for a view transition under `no-preference` (main.ts), and
// the third test is about one.
test.use({ browserName: "webkit", viewport: { width: 1440, height: 900 }, reducedMotion: "no-preference" });

/** Whether the page's main thread still runs a script within a few seconds. */
const answers = (page: Page): Promise<boolean> =>
    Promise.race([
        page.evaluate(() => true).catch(() => false),
        new Promise<boolean>(resolve => setTimeout(() => resolve(false), 4000))
    ]);

test.describe("tooltips in WebKit", () => {
    test("move from one trigger to the next, and leave the page answering", async ({ page }) => {
        // The hang needs the OPEN tip to take a new anchor: the first hover alone was fine.
        await page.goto("/music");
        const cells = page.locator(".widget-stats__cell");
        const tip = page.locator("#app-tooltip");

        await cells.nth(0).hover();
        await expect(tip).toBeVisible();
        const first = (await tip.textContent()) ?? "";
        await cells.nth(1).hover();
        // Each tile explains itself differently, so new text is the tip having moved. On a hung
        // page this times out instead, which is the failure this spec exists for.
        await expect(tip).not.toHaveText(first);
        expect(await answers(page)).toBe(true);

        // Above its new trigger, the default side, with room to spare at this size.
        const [tipBox, cellBox] = await Promise.all([tip.boundingBox(), cells.nth(1).boundingBox()]);
        expect(tipBox!.y + tipBox!.height).toBeLessThanOrEqual(cellBox!.y);
    });

    test("survive a wheel-scroll that slides triggers under a resting mouse", async ({ page }) => {
        await page.goto("/music");
        await expect(page.locator(".widget-stats__cell").first()).toBeVisible();
        await page.mouse.move(700, 450);

        for (const step of [20, 20, 60, 200]) {
            await page.mouse.wheel(0, step);
            // Out-wait the hover-intent delay, so whichever tile came to rest under the mouse has
            // opened its tip before the next step moves another one under it. A timer, not an
            // event: which step lands on a tile depends on the layout.
            await page.waitForTimeout(700);
            expect(await answers(page), `after scrolling another ${step}px`).toBe(true);
        }
    });

    test("leave the page after a tip has been shown, and land on the next one still answering", async ({ page }) => {
        // The navigation's view transition is what hung, and it did with the tip open or already
        // closed again: the refresh button's tip is open here as the pointer moves on to the link.
        await page.goto("/music");
        const footer = page.locator(".widget__footer").filter({ has: page.locator('a[href="/music/songs"]') });
        await footer.locator(".widget__refresh").hover();
        await expect(page.locator("#app-tooltip")).toBeVisible();

        await footer.locator('a[href="/music/songs"]').click();
        // A timer, not an event: a hung page fires none, and the URL can change before it hangs.
        await page.waitForTimeout(1500);
        expect(await answers(page)).toBe(true);
        await expect(page).toHaveURL(/\/music\/songs$/u);
    });
});
