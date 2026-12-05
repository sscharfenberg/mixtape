import type { Page } from "@playwright/test";
import { specStorageState } from "../support/environment";
import { expect, test } from "../support/test";

/*
 * Invites, from the dashboard to a link a stranger can register with — and back out again.
 *
 * The server side is pinned by tests/Feature/Invites/InvitesTest.php (who may mint, whose list is
 * whose, what is stored, who may withdraw) and the dashboard's section by DashboardPage.test.ts.
 * What only a browser can answer:
 *
 *   - THE MINT REALLY ROUND-TRIPS. It is the app's first `useHttp` request: a JSON POST through
 *     Inertia's own HTTP client, which has to carry the CSRF token the way a visit does and land
 *     its answer in the dialog without a navigation. happy-dom has no server to refuse it.
 *   - THE DIALOG OPENS ON THE NOTE FIELD, by `autofocus` under `showModal()` — browser behaviour.
 *   - THE LINK WORKS FOR SOMEBODY ELSE. The whole point of the dialog is a URL handed to a person
 *     with no session; opening it in a context with no cookies is the honest test of that.
 *   - WITHDRAWING KILLS THE LINK, seen from that same stranger's side.
 *
 * ITS OWN ACCOUNT AND `mode: "serial"`: the account is the suite's one admin, and its withdraw
 * lands a flash on a session nobody else writes (docs/testing.md → user-scoped state).
 */

test.describe.configure({ mode: "serial" });
test.use({ storageState: specStorageState("invites") });

/** The row for one invite, found by the note it carries. */
const row = (page: Page, note: string) => page.locator(".invites__row").filter({ hasText: note });

test("an admin mints an invite from the dashboard, a stranger can use its link, and withdrawing it kills the link", async ({
    page,
    browser
}) => {
    // Stamped per TEST rather than per module: a database kept between runs (or a repeat that
    // failed before withdrawing) must never hold a row with this note already.
    const note = `Oma-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`;

    await page.goto("/dashboard");
    await page.locator('.form a[href="/dashboard/invites"]').click();
    await expect(page).toHaveURL(/\/dashboard\/invites$/);

    await page.locator(".invites__actions button").click();
    // The dialog opens with the caret in the note field — `showModal()` honouring `autofocus`,
    // which only a real browser does — so a reader can type the name straight away.
    await expect(page.locator("#invite-note")).toBeFocused();
    await page.keyboard.type(note);
    await page.locator('button[form="invite-form"]').click();

    // The dialog swaps to the link — the only time it is ever shown.
    const link = page.locator("#invite-link");
    await expect(link).toHaveValue(/\/register\?code=[A-Za-z0-9]{40}$/);
    const url = await link.inputValue();

    // The list behind the dialog has already caught up (a partial reload, not a navigation).
    await page.locator(".modal-dialog__footer button").click();
    await expect(row(page, note)).toBeVisible();

    // A stranger — no cookies at all — opens the link and meets the registration form.
    const stranger = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    const strangerPage = await stranger.newPage();
    await strangerPage.goto(url);
    await expect(strangerPage).toHaveURL(/\/register\?code=/);
    await expect(strangerPage.locator("#name")).toBeVisible();

    // Withdraw it, through the confirmation.
    await row(page, note).locator(".invites__revoke").click();
    await page.locator(".modal-dialog__footer button").click();
    await expect(row(page, note)).toHaveCount(0);

    // The same link now bounces the stranger to the login page.
    await strangerPage.goto(url);
    await expect(strangerPage).toHaveURL(/\/login/);
    await stranger.close();
});
