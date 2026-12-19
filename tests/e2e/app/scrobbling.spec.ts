import type { Page } from "@playwright/test";
import { BASE_URL, specStorageState } from "../support/environment";
import { expect, test } from "../support/test";

/*
 * Counting a phone's listens, from the dashboard to the history and back out again.
 *
 * The protocol is pinned by tests/Feature/Scrobbling (what is stored, what is refused, in which
 * shape), the rows by ScrobbleTokenRow.test.ts. What only a browser can answer:
 *
 *   - THE MINT REALLY ROUND-TRIPS through `useHttp` and lands the token in the dialog, and the
 *     token it shows is one the endpoint ACCEPTS — the dialog's whole job.
 *   - THE LISTENS A PHONE SENDS SHOW UP where a reader looks: the device's counts, the history,
 *     and the Music page's continue card.
 *   - THE GUIDE'S SCREENSHOTS ARE IN THE BUILD — every one of them loads, in the reader's language.
 *   - DISCONNECTING STOPS THE PHONE, seen from the phone's side.
 *
 * ITS OWN ACCOUNT AND `mode: "serial"`: the device rows, the history and the continue card are all
 * this reader's own (docs/testing.md → user-scoped state).
 */

test.describe.configure({ mode: "serial" });
test.use({ storageState: specStorageState("scrobbling") });

/** The row for one device, found by its name. */
const row = (page: Page, name: string) => page.locator(".scrobbling__devices > li").filter({ hasText: name });

test("a reader connects a phone, its listens arrive, and disconnecting stops it", async ({ page, request }) => {
    const name = `Pixel-${Date.now().toString(36)}`;

    await page.goto("/dashboard");
    await page.locator('a[href="/dashboard/scrobbling"]').first().click();
    await expect(page).toHaveURL(/\/dashboard\/scrobbling$/u);
    await expect(page.locator("#scrobble-endpoint")).toHaveValue(`${BASE_URL}/api/listenbrainz`);

    await page.getByRole("button", { name: "Gerät verbinden" }).click();
    await expect(page.locator("input[name=name]")).toBeFocused();
    await page.keyboard.type(name);
    await page.locator('button[form="scrobble-token-form"]').click();

    const tokenField = page.locator("input[name=scrobble-token]");
    await expect(tokenField).toHaveValue(/^mtsc_[A-Za-z0-9]{40}$/u);
    const token = await tokenField.inputValue();
    const endpoint = await page.locator(".modal-dialog input[name=scrobble-endpoint]").inputValue();

    // The phone's side: what Pano Scrobbler sends, one song from the library and one from elsewhere.
    const headers = { Authorization: `Token ${token}` };
    const valid = await request.get(`${endpoint}/1/validate-token`, { headers });
    expect(await valid.json()).toMatchObject({ valid: true, user_name: "spec-scrobbling" });

    const listenedAt = Math.floor(Date.now() / 1000) - 60;
    const sent = await request.post(`${endpoint}/1/submit-listens`, {
        headers,
        data: {
            listen_type: "import",
            payload: [
                {
                    listened_at: listenedAt,
                    track_metadata: { artist_name: "Radiohead", track_name: "Paranoid Android", release_name: "OK Computer" }
                },
                { listened_at: listenedAt - 300, track_metadata: { artist_name: "Nobody Here", track_name: "A Song Elsewhere" } }
            ]
        }
    });
    expect(await sent.json()).toStrictEqual({ status: "ok" });

    // The dialog closes onto a list that already holds the device; a reload shows its counts.
    await page.locator(".modal-dialog__footer button").click();
    await expect(row(page, name)).toBeVisible();
    await page.reload();
    await expect(row(page, name)).toContainText("1 gezählt");
    await expect(row(page, name)).toContainText("1 nicht gezählt");
    await expect(row(page, name)).toContainText("zuletzt");

    // The kept listen is in the history and on the Music page's continue card; the other is nowhere.
    await page.goto("/history");
    await page.locator(".accordion__trigger").first().click();
    await expect(page.locator(".history-row")).toHaveCount(1);
    await expect(page.locator(".history-row")).toContainText("Paranoid Android");
    await page.goto("/music");
    await expect(page.locator(".widget").filter({ hasText: "Weiterhören" })).toContainText("OK Computer");

    // Disconnect, through the confirmation — and the phone is refused from then on.
    await page.goto("/dashboard/scrobbling");
    await row(page, name).locator(".scrobbling__revoke").click();
    await page.locator(".modal-dialog__footer button").last().click();
    await expect(row(page, name)).toHaveCount(0);
    const refused = await request.post(`${endpoint}/1/submit-listens`, { headers, data: { listen_type: "playing_now", payload: [] } });
    expect(refused.status()).toBe(401);
});

test("the guide's screenshots are all in the build", async ({ page }) => {
    await page.goto("/dashboard/scrobbling");
    await page.locator('a[href="/dashboard/scrobbling/guide"]').first().click();
    await expect(page).toHaveURL(/\/dashboard\/scrobbling\/guide$/u);

    const images = page.locator("main figure img");
    await expect(images).toHaveCount(9);
    await expect(images.first()).toHaveAttribute("alt", /Gerät verbinden/u);
    for (const image of await images.all()) {
        await image.scrollIntoViewIfNeeded();
        await expect(image).toHaveJSProperty("complete", true);
        expect(await image.evaluate((element: HTMLImageElement) => element.naturalWidth)).toBeGreaterThan(0);
        // described in the page's language, for a reader who cannot see it
        expect(await image.getAttribute("alt")).toMatch(/\S/u);
    }
});
