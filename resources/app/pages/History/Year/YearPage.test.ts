import { beforeEach, describe, expect, it, vi } from "vitest";
import { resetInertia, setPage } from "Testing/inertia";
import { mountApp } from "Testing/mount";
import type { ListeningYear, RankedEntry } from "Types/listeningYear";
import YearPage from "./YearPage.vue";

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/*
 * The year in listening, at /history/year/{year?}.
 *
 * WHAT IS TESTED HERE IS WHAT PHP CANNOT SEE. Every figure, its year boundary, its scoping to one
 * reader and its ranking are the server's, pinned by tests/Feature/History/ListeningYearTest.php
 * with `assertInertia`. What belongs to the page:
 *
 *   - THE SPLIT TILES ONLY WHEN THE YEAR HAD BOTH KINDS — "of which music" beside a total that was
 *     all music only repeats the total.
 *   - AN EMPTY TOP LIST IS NOT DRAWN, and an audiobook's pips say TIME and CHAPTERS rather than
 *     the music lists' "12×", which beside a book reads as twelve times through it.
 *   - THE SWITCHER ONLY WHEN THERE IS ANOTHER YEAR, with the one on screen marked by more than
 *     its colour.
 *   - A SILENT YEAR IS ONE SENTENCE, not a wall of zeros.
 *   - THE STREAK AND THE BUSIEST DAY IN THE READER'S LOCALE.
 */

/** One ranked entry; tests override only what they are about. */
const entry = (overrides: Partial<RankedEntry> = {}): RankedEntry => ({
    id: "entry-1",
    name: "Karma Police",
    href: "/music/songs/entry-1",
    plays: 12,
    ...overrides
});

/** A year of listening with a little of everything, music only. */
const BASE: ListeningYear = {
    totals: { plays: 40, seconds: 9000, musicSeconds: 9000, audiobookSeconds: 0, songs: 12, artists: 3, days: 5 },
    months: Array.from({ length: 12 }, (_, index) => ({ month: index + 1, plays: 0, seconds: 0 })),
    busiestDay: { date: "2025-03-10", plays: 9, seconds: 5400 },
    streak: { days: 3, from: "2025-03-01", to: "2025-03-03" },
    topSongs: [entry({ artist: "Radiohead" })],
    topArtists: [entry({ id: "artist-1", name: "Radiohead", href: "/music/artists/artist-1" })],
    topAlbums: [entry({ id: "album-1", name: "OK Computer", href: "/music/albums/album-1", artist: "Radiohead" })],
    topGenres: [entry({ id: "genre-1", name: "Alternative", href: "/music/genres/genre-1" })],
    topAudiobooks: []
};

/** BASE with `overrides` laid over it — `totals` field by field, so a test names only the figures it is about. */
const listening = (
    overrides: Partial<Omit<ListeningYear, "totals">> & { totals?: Partial<ListeningYear["totals"]> } = {}
): ListeningYear => ({ ...BASE, ...overrides, totals: { ...BASE.totals, ...overrides.totals } });

/** Mount the page for 2025, overriding only what a test is about. */
const page = (props: Partial<InstanceType<typeof YearPage>["$props"]> = {}) =>
    mountApp(YearPage, { props: { year: 2025, years: [2025], listening: listening(), ...props } });

/** The labels of the stat tiles drawn, in order. */
const tileLabels = (wrapper: ReturnType<typeof page>): string[] =>
    wrapper.findAll(".widget-stats__label").map(label => label.text());

/** The value drawn on the tile labelled `label`. */
const tileValue = (wrapper: ReturnType<typeof page>, label: string): string => {
    const cell = wrapper.findAll(".widget-stats__cell").find(c => c.find(".widget-stats__label").text() === label);
    if (!cell) throw new Error(`no tile labelled ${label}`);
    return cell.find(".widget-stats__value").text();
};

describe("YearPage", () => {
    beforeEach(() => {
        resetInertia();
        setPage({ props: { auth: { user: { id: "user-1", name: "Ash", email: "a@b.c" } } } });
    });

    it("splits the listening time into music and audiobooks only when the year had both", () => {
        expect(tileLabels(page())).not.toContain("Davon Musik");

        const both = page({
            listening: listening({
                totals: { musicSeconds: 5400, audiobookSeconds: 3600 }
            })
        });

        expect(tileLabels(both)).toEqual(expect.arrayContaining(["Hörzeit", "Davon Musik", "Davon Hörbücher"]));
        // Written out the way the Music page's "Hörzeit" tile writes it, every unit down to seconds.
        expect(tileValue(both, "Davon Hörbücher")).toBe("1 Stunde, 0 Minuten, 0 Sekunden");
    });

    it("writes the streak and the busiest day in the reader's locale", () => {
        const wrapper = page();

        expect(tileValue(wrapper, "Längste Serie")).toBe("3 Tage");
        expect(tileValue(wrapper, "Meistgehörter Tag")).toBe("10. März");
    });

    it("drops an empty top list, and gives a book its time and chapters rather than a count of plays", () => {
        const withoutBooks = page();
        expect(withoutBooks.text()).not.toContain("Deine Top-Hörbücher");
        expect(withoutBooks.text()).toContain("Deine Top-Songs");

        const books = page({
            listening: listening({
                topSongs: [],
                topAudiobooks: [
                    entry({ id: "book-1", name: "Berge des Wahnsinns", href: "/audiobooks/book-1", plays: 7, seconds: 4 * 3600 })
                ]
            })
        });

        expect(books.text()).not.toContain("Deine Top-Songs");
        const book = books.findAll(".widget-list__item").find(item => item.text().includes("Berge des Wahnsinns"));
        expect(book?.findAll(".widget-list__pip-value").map(pip => pip.text())).toEqual(["4 Std.", "7"]);
    });

    it("offers the other years only when there are any, marking the one on screen", () => {
        expect(page().find("nav.year__switcher").exists()).toBe(false);

        const wrapper = page({ years: [2026, 2025, 2023] });
        const links = wrapper.findAll("nav.year__switcher a");

        expect(links.map(link => link.text())).toEqual(["2026", "2025", "2023"]);
        expect(links.map(link => link.attributes("href"))).toEqual([
            "/history/year/2026",
            "/history/year/2025",
            "/history/year/2023"
        ]);
        expect(links[1].attributes("aria-current")).toBe("page");
        expect(links[0].attributes("aria-current")).toBeUndefined();
    });

    it("says a silent year in one sentence rather than a wall of zeros", () => {
        const wrapper = page({
            year: 2019,
            years: [2025],
            listening: listening({
                totals: { plays: 0, seconds: 0, musicSeconds: 0, audiobookSeconds: 0, songs: 0, artists: 0, days: 0 },
                busiestDay: null,
                streak: null,
                topSongs: [],
                topArtists: [],
                topAlbums: [],
                topGenres: []
            })
        });

        expect(wrapper.find(".year__empty").text()).toBe("2019 hast du nichts gehört.");
        expect(wrapper.find(".widget-stats__grid").exists()).toBe(false);
        // A year with none is still a way back to the years that had some.
        expect(wrapper.find('nav.year__switcher a[href="/history/year/2025"]').exists()).toBe(true);
    });
});
