import type { Page } from "@playwright/test";
import { pageHeading } from "../support/actions";
import { expect, test } from "../support/test";

/*
 * THE YEAR IN LISTENING — the journey, and the chart's layout, which are the parts no other layer
 * can run.
 *
 * Every figure is the server's and pinned by tests/Feature/History/ListeningYearTest.php; which
 * tiles and lists the page draws, and the chart's names and heights, are Vitest's
 * (YearPage.test.ts, MonthChart.test.ts). What is left:
 *
 *   - THE WAY IN AND BACK OUT: from the history page's link to the year, and from the breadcrumb
 *     back to the history.
 *   - A TOP-LIST ROW LEADS TO ITS PAGE.
 *   - THE CHART'S TOOLTIP, on the pointer and on keyboard focus — the tip is a popover in the top
 *     layer, raised by real input, so nothing about it exists for a DOM assertion.
 *   - THE CHART FITS A PHONE, with the one-letter axis: a container query, which only a browser
 *     with layout evaluates.
 *   - A YEAR WITHOUT LISTENING is a page with a way back to one that has some.
 *
 * IT RUNS AS THE CANONICAL ACCOUNT, whose fixture carries a listen from today
 * (E2ESeeder::seedPlays), and it records none of its own. Other specs on that account may add
 * listens, so nothing here asserts a count — only what the listens there are must produce.
 *
 * THE YEAR IS THE SERVER'S — the instance's calendar, `mixtape.timezone` — and the harness pins
 * that to UTC (MIXTAPE_TIMEZONE in support/environment.ts), so the expected year is read in UTC
 * too.
 */

/** The calendar year the server files today's listens under. */
const thisYear = (): number => new Date().getUTCFullYear();

/** The page's glowing headline — the plain kind, as on the history page (no hero section). */
const heading = (page: Page) => page.locator("main h2").first();

test.describe("the year in listening", () => {
    test("is reached from the history, and goes back to it through the breadcrumb", async ({ page }) => {
        await page.goto("/history");
        await page.getByRole("link", { name: "Dein Hörjahr" }).click();

        await page.waitForURL("**/history/year");
        await expect(heading(page)).toHaveText(`Dein Hörjahr ${thisYear()}`);
        // One year of listening on this account, so there is nowhere to switch to.
        await expect(page.locator("nav.year__switcher")).toHaveCount(0);

        await page.locator(".breadcrumb").getByRole("link", { name: /Wiedergabeverlauf/u }).click();
        await page.waitForURL("**/history");
        await expect(heading(page)).toHaveText("Wiedergabeverlauf");
    });

    test("leads from a top song to its page", async ({ page }) => {
        await page.goto("/history/year");

        const songs = page.locator(".widget").filter({ hasText: "Deine Top-Songs" });
        const first = songs.locator(".widget-list__item").first();
        const name = await first.locator(".widget-list__name").innerText();

        await first.click();
        await page.waitForURL("**/music/songs/**");
        await expect(pageHeading(page)).toContainText(name);
    });

    test("explains a month on the pointer and on keyboard focus", async ({ page }) => {
        await page.goto("/history/year");

        const columns = page.locator(".month-chart__month");
        const tip = page.locator(".tooltip-layer");
        await expect(columns).toHaveCount(12);
        // Today's listening makes a peak, and only one column carries its figure.
        await expect(page.locator(".month-chart__peak")).toHaveCount(1);

        const peak = columns.filter({ has: page.locator(".month-chart__peak") });
        await peak.hover();
        await expect(tip).toBeVisible();
        await expect(tip).toHaveText((await peak.getAttribute("aria-label")) ?? "");

        // Keyboard: Tab from January to February shows February's sentence — the tip is raised
        // on `:focus-visible`, which only a real key press produces.
        await page.mouse.move(0, 0);
        await columns.nth(0).focus();
        await page.keyboard.press("Tab");
        await expect(columns.nth(1)).toBeFocused();
        await expect(tip).toHaveText((await columns.nth(1).getAttribute("aria-label")) ?? "");
        await expect(tip).toHaveText(/^Februar: /u);
    });

    test("fits the chart on a phone with one-letter months, and spells them out on a wide screen", async ({
        page
    }) => {
        await page.setViewportSize({ width: 360, height: 800 });
        await page.goto("/history/year");

        const chart = page.locator(".month-chart");
        await expect(page.locator(".month-chart__axis-narrow").first()).toBeVisible();
        await expect(page.locator(".month-chart__axis-short").first()).toBeHidden();
        // Twelve columns inside the card's width, and no sideways scroll on the page.
        expect(await chart.evaluate(el => el.scrollWidth <= el.clientWidth)).toBe(true);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

        await page.setViewportSize({ width: 1440, height: 900 });
        await expect(page.locator(".month-chart__axis-short").first()).toBeVisible();
        // Spelled out rather than one letter; the exact abbreviation is ICU's ("Jan" / "Jan.").
        await expect(page.locator(".month-chart__axis-short").first()).toHaveText(/^Jan/u);
        // Thin columns, however wide the card: a column is a measurement, not a block.
        const bar = page.locator(".month-chart__peak").locator("..");
        expect((await bar.boundingBox())?.width ?? 0).toBeLessThanOrEqual(24);
    });

    test("says so for a year without listening, and leads back to one with some", async ({ page }) => {
        await page.goto("/history/year/2019");

        await expect(heading(page)).toHaveText("Dein Hörjahr 2019");
        await expect(page.locator(".year__empty")).toHaveText("2019 hast du nichts gehört.");
        await expect(page.locator(".month-chart")).toHaveCount(0);

        await page.locator("nav.year__switcher").getByRole("link", { name: String(thisYear()) }).click();
        await page.waitForURL(`**/history/year/${thisYear()}`);
        await expect(heading(page)).toHaveText(`Dein Hörjahr ${thisYear()}`);
        await expect(page.locator(".month-chart")).toBeVisible();
    });
});
