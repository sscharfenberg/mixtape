import { beforeEach, describe, expect, it, vi } from "vitest";
import { resetInertia } from "Testing/inertia";
import { mountApp } from "Testing/mount";
import type { ContinueAlbumEntry, ContinueAudiobookEntry, ContinueListening } from "Types/music";
import ContinueWidget from "./ContinueWidget.vue";

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/*
 * The continue-listening card. What PHP cannot see, and so what is pinned here: which modes the
 * toggle offers (`yearAgo` only while it holds something), the facts each kind of row shows, and
 * that the dates are formatted in the reader's locale from the raw instants the server sent.
 */

/** An album the reader played. */
const album = (overrides: Partial<ContinueAlbumEntry> = {}): ContinueAlbumEntry => ({
    id: "album-1",
    name: "OK Computer",
    artist: "Radiohead",
    playedAt: "2026-12-03T10:00:00+00:00",
    plays: 3,
    href: "/music/albums/album-1",
    ...overrides
});

/** A book in progress. */
const book = (overrides: Partial<ContinueAudiobookEntry> = {}): ContinueAudiobookEntry => ({
    id: "book-1",
    name: "Earthsea",
    chapter: "Chapter Seven",
    listenedAt: "2026-12-02T10:00:00+00:00",
    href: "/audiobooks/book-1",
    ...overrides
});

/** Mount the card over the given lists, with a mode already stored. */
const card = (lists: Partial<ContinueListening>, mode?: string) => {
    if (mode) localStorage.setItem("mixtape:widget-mode:continue", mode);

    return mountApp(ContinueWidget, { props: { recent: [], audiobooks: [], yearAgo: [], ...lists } });
};

/** The toggle's modes, by their radio values. */
const modes = (wrapper: ReturnType<typeof card>): string[] =>
    wrapper.findAll(".widget-mode-toggle input").map(input => (input.element as HTMLInputElement).value);

/** The rendered pip values, in order. */
const pips = (wrapper: ReturnType<typeof card>): string[] => wrapper.findAll(".widget-list__pip").map(node => node.text());

describe("ContinueWidget", () => {
    beforeEach(() => {
        resetInertia();
        localStorage.clear();
    });

    it("offers a year ago today only while it holds something", () => {
        expect(modes(card({ recent: [album()] }))).toStrictEqual(["recent", "audiobooks"]);
        expect(modes(card({ recent: [album()], yearAgo: [album()] }))).toStrictEqual(["recent", "audiobooks", "yearAgo"]);
    });

    it("falls back to the albums when the stored mode is no longer offered", () => {
        const wrapper = card({ recent: [album({ name: "Kid A" })] }, "yearAgo");

        expect(wrapper.find(".widget-list__name").text()).toBe("Kid A");
    });

    it("shows an album's artist and the day of the latest listen, in the reader's locale", () => {
        expect(pips(card({ recent: [album()] }))).toStrictEqual(["Radiohead", "03.12.2026"]);
    });

    it("shows that day's listens rather than the day for a year ago", () => {
        expect(pips(card({ recent: [album()], yearAgo: [album({ plays: 2 })] }, "yearAgo"))).toStrictEqual(["Radiohead", "2×"]);
    });

    it("shows a book's chapter and when it was last listened to, linking to the book", () => {
        const wrapper = card({ audiobooks: [book()] }, "audiobooks");

        expect(pips(wrapper)).toStrictEqual(["Chapter Seven", "02.12.2026"]);
        expect(wrapper.find(".widget-list__item").attributes("href")).toBe("/audiobooks/book-1");
    });

    it("says no book is in progress rather than nothing here", () => {
        expect(card({ recent: [album()] }, "audiobooks").text()).toContain("Du hörst gerade kein Hörbuch.");
    });
});
