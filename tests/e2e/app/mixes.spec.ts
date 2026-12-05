import type { Page } from "@playwright/test";
import { specStorageState } from "../support/environment";
import { expect, test } from "../support/test";

/*
 * MIXES — playlists that fill themselves from a saved rule set (docs/mixes.md), as a reader meets
 * them: a form that builds the rules, a page that resolves them, and a link that plays them.
 *
 * Which songs a rule set comes to is the server's and pinned by tests/Feature/Mixes/MixTracksTest.php;
 * who may reach what by MixPagesTest.php; the sentences and the picker's hidden inputs by
 * MixRules.test.ts and MixPicker.test.ts. What only a real run can answer is that the pieces meet:
 *
 *   - THE PICKER REACHES THE SERVER. Its chips are hidden inputs inside Inertia's <Form>, which
 *     serialises the DOM at submit — a rule that shows on screen and never arrives is exactly
 *     the bug no unit test sees.
 *   - AN EDIT CHANGES THE SONGS on the page it lands on, not on the next visit.
 *   - A RANDOM DRAW HOLDS STILL across reloads, and "draw again" is the only thing that moves it.
 *   - A GUEST HEARS WHAT THE OWNER SEES, in the owner's order, through a share link.
 *
 * THE FIXTURE IS FIXED, which is what lets the songs be named: the E2E library's two Britpop
 * records are Parklife (1994) and The Queen Is Dead (1986), ten tracks each.
 *
 * AN ACCOUNT OF ITS OWN (SPEC_USERS → mixes) and `mode: "serial"`: mixes are rows on the
 * reader's playlist listing, and every write here lands a flash on its session.
 */

test.describe.configure({ mode: "serial" });
test.use({ storageState: specStorageState("mixes") });

/** Parklife, in track order — what "Album für Album" plays first. */
const PARKLIFE = [
    "Girls & Boys",
    "Tracy Jacks",
    "End of a Century",
    "Parklife",
    "Bank Holiday",
    "Badhead",
    "The Debt Collector",
    "Far Out",
    "To the End",
    "This Is a Low"
];

/** The Queen Is Dead, in track order. */
const QUEEN = [
    "The Queen Is Dead",
    "Frankly, Mr. Shankly",
    "I Know It’s Over",
    "Never Had No One Ever",
    "Cemetry Gates",
    "Bigmouth Strikes Again",
    "The Boy with the Thorn in His Side",
    "Vicar in a Tutu",
    "There Is a Light That Never Goes Out",
    "Some Girls Are Bigger Than Others"
];

/** A mix's own page, by its uuid. */
const MIX_URL = /\/mixes\/[0-9a-f-]{36}$/u;

/** A name no earlier run can have left behind in a database kept between runs. */
const stamped = (prefix: string): string =>
    `${prefix}-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`;

/** The song names the mix page lists, in its order. */
const rows = async (page: Page): Promise<string[]> =>
    (await page.locator(".playlist-tracks__name").allTextContents()).map(text => text.trim());

/**
 * Make a Britpop mix through the form and land on its page.
 *
 * The genre goes in through the picker's own select, the way a reader adds one, rather than as a
 * posted value — that path is the thing under test. The radio is clicked by its LABEL: RadioButton
 * clips its <input>, and Playwright refuses to click something with no box (export-presets.spec).
 */
const createMix = async (page: Page, name: string, sort: "random" | "album", size: number): Promise<void> => {
    await page.goto("/mixes/create");
    await page.locator("#name").fill(name);

    // The pick is validated live, and Inertia's <Form> builds that request from the DOM — so the
    // request carrying the new id is what proves the picker announced it after its hidden inputs
    // rendered rather than before.
    await page.locator(".mix-picker").first().locator(".form-select__button").click();
    const precognition = page.waitForRequest(
        request => request.headers()["precognition-validate-only"] === "rules.genres,rules.genres.*"
    );
    await page.getByRole("option", { name: "Britpop", exact: true }).click();
    await expect(page.locator(".mix-picker__chip")).toHaveText(["Britpop"]);
    const sent = await precognition;
    expect((sent.postDataJSON() as { rules: { genres: string[] } }).rules.genres).toHaveLength(1);
    expect((await sent.response())?.status()).toBe(204);

    await page.locator(`label[for="sort_${sort}"]`).click();
    await page.locator("#mix-size").fill(String(size));
    await page.getByRole("button", { name: "Mix anlegen" }).click();
    await page.waitForURL(MIX_URL);
};

test("a mix is built from rules, lists the songs they come to, and follows an edit", async ({ page }) => {
    const name = stamped("Britpop");

    await createMix(page, name, "album", 5);

    await expect(page.getByRole("heading", { level: 2, name })).toBeVisible();
    await expect(page.locator(".mix-rules__line")).toHaveText(["Genre: Britpop"]);
    // Album by album, newest record first, and cut at five — so Parklife's opening side.
    expect(await rows(page)).toStrictEqual(PARKLIFE.slice(0, 5));
    // Read-only rows: the rules decide the order, so there is nothing to drag or remove.
    await expect(page.locator(".playlist-tracks__handle")).toHaveCount(0);
    await expect(page.locator(".playlist-tracks__remove")).toHaveCount(0);

    // The edit form opens with the genre still chosen — and a year rule narrows it to the
    // older record, on the page the save lands on.
    await page.locator(".hero-section").getByRole("link", { name: "Regeln bearbeiten" }).click();
    await page.waitForURL("**/edit");
    await expect(page.locator(".mix-picker__chip")).toHaveText(["Britpop"]);
    await page.locator("#mix-year-to").fill("1990");
    await page.getByRole("button", { name: "Änderungen speichern" }).click();
    await page.waitForURL(MIX_URL);

    await expect(page.locator(".mix-rules__line")).toHaveText(["Genre: Britpop", "Von Alben aus 1990 oder früher"]);
    expect(await rows(page)).toStrictEqual(QUEEN.slice(0, 5));

    // On the listing, in the mixes section, saying which songs it keeps.
    await page.goto("/playlists");
    const entry = page.locator("section.playlists__mixes li.playlist").filter({ hasText: name });
    await expect(entry.locator(".playlist__ownership")).toHaveText("Mix · Album für Album");
});

test("a random draw holds still until it is drawn again, a guest hears it in order, and deleting ends the link", async ({
    page,
    context
}) => {
    const name = stamped("Zufall");
    const britpop = new Set([...PARKLIFE, ...QUEEN]);

    await createMix(page, name, "random", 5);
    const mixPath = new URL(page.url()).pathname;

    const first = await rows(page);
    expect(first).toHaveLength(5);
    expect(first.every(song => britpop.has(song))).toBe(true);

    // A reload is not a redraw: the seed is stored, so the same five come back in the same order.
    await page.reload();
    expect(await rows(page)).toStrictEqual(first);

    // "Draw again" posts a new seed and the page is redrawn from it. Waited on by the page's own
    // GET at the end of the redirect, because the button's label flips back too fast to watch.
    const redrawn = page.waitForResponse(
        response => new URL(response.url()).pathname === mixPath && response.request().method() === "GET"
    );
    await page.getByRole("button", { name: "Neu mischen" }).click();
    await redrawn;
    await expect(page.locator(".playlist-tracks__name")).toHaveCount(5);
    const second = await rows(page);
    expect(second.every(song => britpop.has(song))).toBe(true);
    await page.reload();
    expect(await rows(page)).toStrictEqual(second);

    // THE GUEST: a context with no session opens the link and hears the same songs in the same
    // order — the share page's queue IS what the link plays.
    await page.locator(".share-button").click();
    const link = page.locator(".share-modal__link");
    await expect(link).toBeVisible();
    const id = (await link.inputValue()).split("/s/")[1]!;
    await page.keyboard.press("Escape");

    const guest = await context.browser()!.newContext({ storageState: undefined });
    const guestPage = await guest.newPage();
    await guestPage.goto(`/s/${id}`);
    await expect(guestPage.getByRole("heading", { level: 2, name })).toBeVisible();
    await expect(guestPage.locator(".np-queue .play-queue__row")).toHaveCount(5);
    const heard = (await guestPage.locator(".np-queue .play-queue__name").allTextContents()).map(text => text.trim());
    expect(heard).toStrictEqual(second);

    // DELETING lands on the listing without it, and the link sent out stops at once.
    await page.locator(".hero-section").getByRole("button", { name: "Löschen" }).click();
    await page.getByRole("button", { name: "Endgültig löschen" }).click();
    await page.waitForURL("**/playlists");
    await expect(page.locator("li.playlist").filter({ hasText: name })).toHaveCount(0);

    const gone = await guestPage.goto(`/s/${id}`);
    expect(gone?.status()).toBe(404);

    await guest.close();
});
