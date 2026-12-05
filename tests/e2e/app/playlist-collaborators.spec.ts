import type { Page } from "@playwright/test";
import { specStorageState } from "../support/environment";
import { expect, test } from "../support/test";

/*
 * EDITING A PLAYLIST TOGETHER — the journey across two accounts (docs/playlists.md → "Editing
 * together").
 *
 * Who may do what is the server's and pinned by tests/Feature/Playlists/PlaylistCollaboratorsTest.php;
 * the badges, the shared section and the people list are drawn as Vitest asserts
 * (PlaylistsPage.test.ts, PlaylistMetadataPage.test.ts). What only a real run can answer is that
 * the pieces meet:
 *
 *   - THE ADD FORM ROUND-TRIPS on the edit page beside the metadata form, without submitting it.
 *   - THE OTHER ACCOUNT SEES IT, in its own session: under "shared with you", marked with whose
 *     it is, opening onto a page that says so and offers no delete.
 *   - LEAVING LANDS ON THE LISTING, and the playlist is gone from it — and from the owner's list
 *     of people.
 *
 * TWO ACCOUNTS OF ITS OWN (SPEC_USERS → collabOwner / collabMember) and `mode: "serial"`: both
 * listings are asserted, and the writes land flashes on sessions nobody else writes.
 */

test.describe.configure({ mode: "serial" });
test.use({ storageState: specStorageState("collabOwner") });

/** One listing entry, found by the playlist's name. */
const entry = (page: Page, name: string) => page.locator("li.playlist").filter({ hasText: name });

test("an owner lets another account edit a playlist, which that account sees as shared and can leave", async ({
    page,
    browser
}) => {
    // Stamped per test: a database kept between runs must never already hold this name.
    const name = `Gemeinsam-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`;

    // THE OWNER makes a playlist and names the member on its edit page.
    await page.goto("/playlists/create");
    await page.locator("#name").fill(name);
    await page.locator('.form button[type="submit"]').first().click();
    await page.waitForURL("**/playlists");
    await expect(entry(page, name).locator(".playlist__ownership")).toHaveText("Gehört dir");

    const href = (await entry(page, name).locator("a.playlist__link").getAttribute("href")) ?? "";
    await page.goto(`${href}/edit`);
    // An unsaved edit in the metadata form above must survive adding somebody below it: the add
    // is a visit of its own that redirects back, and it must not rebuild the page underneath.
    await page.locator("#description").fill("Noch nicht gespeichert.");
    await page.locator("#collaborator-name").fill("spec-collab-member");
    await page.locator('.playlist-collaborators button[type="submit"]').click();

    const people = page.locator(".playlist-collaborators__person");
    await expect(people).toHaveCount(2);
    await expect(people.nth(1)).toContainText("spec-collab-member");
    await expect(page.locator("#collaborator-name")).toHaveValue("");
    // The metadata form beside it was not submitted: still on the edit page, name untouched.
    await expect(page).toHaveURL(new RegExp(`${href}/edit$`, "u"));
    await expect(page.locator("#name")).toHaveValue(name);
    await expect(page.locator("#description")).toHaveValue("Noch nicht gespeichert.");

    // THE MEMBER, in a session of its own, finds it under "shared with you".
    const memberContext = await browser.newContext({ storageState: specStorageState("collabMember") });
    const member = await memberContext.newPage();
    await member.goto("/playlists");

    const shared = member.locator("section.playlists__shared");
    await expect(shared.getByRole("heading", { name: "Mit dir geteilt" })).toBeVisible();
    await expect(entry(member, name).locator(".playlist__ownership")).toHaveText("Geteilt von spec-collab-owner");
    await expect(entry(member, name).locator(".playlist__handle")).toHaveCount(0);

    // Its page says whose it is and offers everything but delete.
    await entry(member, name).locator("a.playlist__link").click();
    await member.waitForURL(`**${href}`);
    await expect(member.locator(".hero-section")).toContainText("Geteilt von spec-collab-owner");
    await expect(member.locator(".hero-section").getByRole("button", { name: "Löschen" })).toHaveCount(0);
    await expect(member.locator(".hero-section").getByRole("button", { name: "Playlist-Datei exportieren" })).toBeVisible();

    // Leaving lands on the listing, where the playlist no longer is.
    await member.goto(`${href}/edit`);
    await member.locator(".playlist-collaborators").getByRole("button", { name: "Verlassen" }).click();
    await member.waitForURL("**/playlists");
    await expect(entry(member, name)).toHaveCount(0);

    await memberContext.close();

    // And the owner's list of people is back to the owner alone.
    await page.reload();
    await expect(people).toHaveCount(1);
    await expect(page.locator(".playlist-collaborators__none")).toBeVisible();
});
