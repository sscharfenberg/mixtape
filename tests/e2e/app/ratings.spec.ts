import type { Page, Request } from "@playwright/test";
import { pageHeading } from "../support/actions";
import { specStorageState } from "../support/environment";
import { expect, test } from "../support/test";

/*
 * Star ratings in a real browser: giving stars from a hero, changing them, taking them back.
 *
 * The server side is pinned by tests/Feature/Ratings/RatingsTest.php (one row per listener, the
 * average, the kind checks) and the control's semantics and write timing by StarRating.test.ts and
 * useRating.test.ts. What only a browser can answer:
 *
 *   - THE WRITE ROUND-TRIPS — a JSON PUT and DELETE through Inertia's HTTP client, carrying the
 *     CSRF token and landing the server's summary in the tiles without a navigation.
 *   - A KEYBOARD SWEEP IS ONE WRITE. The debounce is a timer racing real key events; happy-dom's
 *     fake clock cannot say how the two interleave in Chromium.
 *   - BACK SHOWS THE STARS JUST GIVEN. A page comes back out of its history entry with the props
 *     it first arrived with; only a real history stack can say the remembered answer wins.
 *   - A STAR IN A TABLE ROW RATES THE SONG AND OPENS NOTHING. The row's own click opens the
 *     song's page; only real event dispatch through DataTable's row guard can say a press on a
 *     star stays in the cell. And the column's sort is real SQL over the reader's own stars.
 *   - THE ALBUM ROUTE ROUND-TRIPS TOO, and the stars hold through the album table's own visits,
 *     which re-render the page with every prop — a sort pressed while the stars are still
 *     settling included. (Whether a CHANGED summary arriving mid-wait is kept behind the
 *     reader's choice is useRating.test.ts's: a browser run cannot make another listener's
 *     stars land inside that window on demand.)
 *
 * ITS OWN ACCOUNT AND `mode: "serial"`: a reader's own stars are what it asserts, and they are
 * user-scoped rows. It rates rows no other spec reads — Blur's "Parklife" and its "Tracy Jacks" —
 * and takes every star back before it ends, so a repeat starts from nothing.
 */

test.describe.configure({ mode: "serial" });
test.use({ storageState: specStorageState("ratings") });

/** "Tracy Jacks", track 26 of the seeded library (E2ESeeder numbers tracks across albums). */
const SONG = "/music/songs/019e0004-0000-7000-8000-000000000026";

/** "Parklife", the third seeded album. */
const ALBUM = "/music/albums/019e0003-0000-7000-8000-000000000003";

/**
 * The HERO's star buttons, in order — the one control in the facts. Scoped, because the album
 * page's track table carries a control in every row too.
 */
const stars = (page: Page) => page.locator('.fact-pair .star-rating [role="radio"]');

/**
 * One track-table row's star control, found by the song's title. The TABLE's, by class: DataTable
 * draws every cell in its hidden card layout as well, and a hidden control cannot be pressed.
 */
const rowStars = (page: Page, title: string) =>
    page.locator(".dt__table tr").filter({ hasText: title }).locator(".rating-cell .star-rating");

/** The average tile, found by its label. */
const average = (page: Page) => page.locator(".fact-pair").filter({ hasText: "Durchschnitt" });

/** Wait for the next rating write of `method` to come back. */
const written = (page: Page, method: "PUT" | "DELETE") =>
    page.waitForResponse(response => response.url().includes("/ratings/") && response.request().method() === method);

/** Take the reader's stars back from the hero, if any, so a test starts and ends unrated. */
const clearIfRated = async (page: Page): Promise<void> => {
    const clear = page.locator(".fact-pair .star-rating__clear");
    if ((await clear.count()) === 0) return;
    const done = written(page, "DELETE");
    await clear.click();
    await done;
    await expect(clear).toHaveCount(0);
};

test("a reader rates a song, sweeps the stars with the keyboard in one write, and takes them back", async ({
    page
}) => {
    await page.goto(SONG);
    await clearIfRated(page);
    await expect(average(page)).toHaveCount(0);

    // A press: drawn, written, and answered with everybody's average — here, just this reader.
    const first = written(page, "PUT");
    await stars(page).nth(3).click();
    await first;
    await expect(stars(page).nth(3)).toHaveAttribute("aria-checked", "true");
    await expect(average(page)).toContainText("4,0 · 1 Bewertung");

    // A sweep along the row with the arrows: three choices, one write of where it came to rest.
    const puts: Request[] = [];
    page.on("request", request => {
        if (request.method() === "PUT" && request.url().includes("/ratings/")) puts.push(request);
    });
    const sweep = written(page, "PUT");
    await stars(page).nth(3).focus();
    await page.keyboard.press("ArrowLeft");
    await page.keyboard.press("ArrowLeft");
    await page.keyboard.press("ArrowLeft");
    await sweep;
    expect(puts).toHaveLength(1);
    expect(puts[0].postDataJSON()).toEqual({ stars: 1 });
    await expect(stars(page).nth(0)).toBeFocused();

    // It is stored, not merely drawn.
    await page.reload();
    await expect(stars(page).nth(0)).toHaveAttribute("aria-checked", "true");
    await expect(average(page)).toContainText("1,0 · 1 Bewertung");

    // Taking it back removes the reader's stars and, with nobody else's left, the average.
    await clearIfRated(page);
    await expect(average(page)).toHaveCount(0);
    await expect(stars(page).nth(0)).toHaveAttribute("aria-checked", "false");
});

test("stars just given are still there after following a link and coming Back", async ({ page }) => {
    await page.goto(SONG);
    await clearIfRated(page);

    const write = written(page, "PUT");
    await stars(page).nth(2).click();
    await write;

    // Back restores the page from its history entry, whose `rating` prop predates the press.
    const albumLink = page.locator('.fact-pair a[href^="/music/albums/"]').first();
    const albumName = (await albumLink.innerText()).trim();
    await albumLink.click();
    await expect(page).toHaveURL(/\/music\/albums\//);
    // On the album's HEADING, not its URL: Inertia pushes the URL before the album page has
    // swapped in, and a Back pressed in that gap restores the song only for the album's pending
    // swap to land on top of it — the album page under the song's URL, with no stars to find.
    await expect(pageHeading(page)).toHaveText(albumName);
    await page.goBack();
    await expect(page).toHaveURL(new RegExp(`${SONG}$`));

    await expect(stars(page).nth(2)).toHaveAttribute("aria-checked", "true");
    await expect(average(page)).toContainText("3,0 · 1 Bewertung");

    await clearIfRated(page);
});

test("a reader rates an album, and sorting its tracks straight after keeps the stars", async ({ page }) => {
    await page.goto(ALBUM);
    await clearIfRated(page);

    // Press, then sort at once: the visit's answer lands before the stars have settled.
    const write = written(page, "PUT");
    await stars(page).nth(4).click();
    await page.locator(".dt-head__sort-btn").first().click();
    await write;

    await expect(page).toHaveURL(/[?&]sort=/);
    await expect(stars(page).nth(4)).toHaveAttribute("aria-checked", "true");

    await page.reload();
    await expect(stars(page).nth(4)).toHaveAttribute("aria-checked", "true");
    await expect(average(page)).toContainText("5,0 · 1 Bewertung");

    await clearIfRated(page);
});

test("a star in a track row rates that song without leaving the album, and the column sorts by it", async ({
    page
}) => {
    await page.goto(ALBUM);
    const row = rowStars(page, "Tracy Jacks");
    // Start unrated, whatever an earlier failed run left behind.
    if ((await row.locator(".star-rating__clear").count()) > 0) {
        const cleared = written(page, "DELETE");
        await row.locator(".star-rating__clear").click();
        await cleared;
    }

    const write = written(page, "PUT");
    await row.locator('[role="radio"]').nth(3).click();
    const response = await write;

    // The song's stars, through the song route — and the row's own click never fired.
    expect(response.url()).toContain(`/ratings/song/${SONG.split("/").pop()}`);
    await expect(page).toHaveURL(new RegExp(`${ALBUM}$`));
    await expect(row.locator('[role="radio"]').nth(3)).toHaveAttribute("aria-checked", "true");
    // The record's own stars are a different opinion, and untouched.
    await expect(page.locator('.fact-pair .star-rating [aria-checked="true"]')).toHaveCount(0);

    // Stored, and the column orders by it: the one rated track leads a descending sort.
    await page.goto(`${ALBUM}?sort=rating&dir=desc`);
    await expect(page.locator(".dt__table tbody tr").first()).toContainText("Tracy Jacks");
    await expect(rowStars(page, "Tracy Jacks").locator('[role="radio"]').nth(3)).toHaveAttribute(
        "aria-checked",
        "true"
    );

    const cleared = written(page, "DELETE");
    await rowStars(page, "Tracy Jacks").locator(".star-rating__clear").click();
    await cleared;
    await expect(rowStars(page, "Tracy Jacks").locator(".star-rating__clear")).toHaveCount(0);
});
