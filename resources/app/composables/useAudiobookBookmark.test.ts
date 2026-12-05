import { beforeEach, describe, expect, it, vi } from "vitest";
import { effectScope, nextTick } from "vue";
import { setupI18n } from "@/i18n";
import de from "@/lang/de.json";
import type { AudiobookBookmark } from "Composables/useAudiobookBookmark";
import { resetAudiobookBookmarksForTests, useAudiobookBookmark } from "Composables/useAudiobookBookmark";
import { resetPlayerAudioForTests, usePlayerAudio } from "Composables/usePlayerAudio";
import type { QueueTrack } from "Composables/usePlayerQueue";
import { abandonQueue, beginEphemeralQueue, resetPlayerQueueForTests, usePlayerQueue } from "Composables/usePlayerQueue";
import { resetInertia, setPage } from "Testing/inertia";

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/*
 * Per-book resume, and the one thing that is easy to get silently wrong about it: WHO WRITES.
 *
 * "Play" queues the whole book while the book's page lists one table page of it, and the book
 * plays on while the reader pages on, opens Now Playing, or browses the music. A writer that lived
 * on the page — recognising "one of ours" by the rows on screen — stopped storing the moment the
 * book played past that page, and nothing failed anywhere: the bookmark simply stayed behind. So
 * the writer is the player's, started beside the position heartbeat, and these drive it through
 * the real player: an element attached as PlayerBar attaches it, chapters queued as a book page
 * queues them, `timeupdate` dispatched by hand. No page is mounted for the writer at all, which is
 * the point.
 *
 * The page's half only reads, and the reading has one trap of its own: Back restores a page with
 * the props it had, while the writer kept storing — see the last block.
 */

/** A chapter of `book`, as QueuePayload shapes one. */
const chapter = (book: string, number: number): QueueTrack => ({
    id: `${book}-c${number}`,
    name: `Kapitel ${number}`,
    artist: null,
    album: book,
    coverUrl: null,
    duration: 600,
    href: `/audiobooks/${book}`,
    streamUrl: `/audiobooks/chapters/${book}-c${number}/stream`,
    isChapter: true,
    audiobookId: book
});

/** A whole book of `count` chapters, in reading order. */
const book = (id: string, count: number): QueueTrack[] => Array.from({ length: count }, (_, index) => chapter(id, index + 1));

/** A song — what shares the one queue with the books. */
const song = (id: string): QueueTrack => ({
    id,
    name: `Song ${id}`,
    artist: "Radiohead",
    album: "OK Computer",
    coverUrl: null,
    duration: 240,
    href: `/music/songs/${id}`,
    streamUrl: `/music/songs/${id}/stream`
});

/** Every fetch, the queue's own sync PUTs included. */
const fetchMock = vi.fn<(url: string, init: RequestInit) => Promise<Response>>(() =>
    Promise.resolve(new Response(null, { status: 204 }))
);

/** The bookmark writes so far, as `[url, body]`, oldest first. */
const bookmarkWrites = (): Array<[string, AudiobookBookmark]> =>
    fetchMock.mock.calls
        .filter(([url]) => url.endsWith("/bookmark"))
        .map(([url, init]) => [url, JSON.parse(init.body as string) as AudiobookBookmark]);

/** A fresh element attached to the player, as PlayerBar does on mount. */
const attachElement = (): HTMLAudioElement => {
    const element = document.createElement("audio");
    document.body.appendChild(element);
    usePlayerAudio().attach(element);

    return element;
};

/** Let the element report a position, as the browser does while playing. */
const playTo = (element: HTMLAudioElement, seconds: number): void => {
    element.currentTime = seconds;
    element.dispatchEvent(new Event("timeupdate"));
};

/** Play a chapter to its end the way a browser does — `pause` first, then `ended`. */
const finishTrack = (element: HTMLAudioElement): void => {
    Object.defineProperty(element, "ended", { configurable: true, value: true });
    element.dispatchEvent(new Event("pause"));
    element.dispatchEvent(new Event("ended"));
    Object.defineProperty(element, "ended", { configurable: true, value: false });
};

/** Sign in as `id`, or sign out with null. */
const signedInAs = (id: string | null): void =>
    setPage({
        props: {
            auth: { user: id === null ? null : { id, name: "Ash", email: "a@b.c" } },
            csrfToken: "test-token",
            // The operator's setting (config/mixtape.php → player.position_heartbeat).
            player: { positionHeartbeat: 30 }
        }
    });

describe("the bookmark writer", () => {
    beforeEach(() => {
        resetInertia();
        setupI18n({ legacy: false, locale: "de", messages: { de } });
        signedInAs("user-1");
        resetPlayerAudioForTests();
        resetPlayerQueueForTests();
        resetAudiobookBookmarksForTests();
        window.localStorage.clear();
        fetchMock.mockClear();
        vi.stubGlobal("fetch", fetchMock);
    });

    it("keeps writing once the book plays past the table page it was resumed from", async () => {
        /*
         * THE REPORTED CASE. Resumed at chapter 279, the page opens on its 12th table page (rows
         * 276–300) — and the old writer recognised a chapter by those rows, so from chapter 301 on
         * nothing was stored. The queue holds the whole book; the writer must follow all of it.
         */
        usePlayerQueue().playNow(book("book-1", 330), 278);
        const element = attachElement();
        usePlayerAudio().play();

        for (let number = 279; number <= 302; number += 1) {
            playTo(element, 120);
            await nextTick();
            finishTrack(element);
            await nextTick();
        }
        playTo(element, 45);
        await nextTick();

        const [url, body] = bookmarkWrites()[bookmarkWrites().length - 1];
        expect(url).toBe("/audiobooks/book-1/bookmark");
        expect(body).toStrictEqual({ trackId: "book-1-c303", positionMs: 45_000 });
    });

    it("stores a new chapter at once, and the same chapter only once per heartbeat of playback", async () => {
        usePlayerQueue().playNow(book("book-1", 3));
        const element = attachElement();
        usePlayerAudio().play();

        playTo(element, 5);
        await nextTick();
        expect(bookmarkWrites()).toHaveLength(1);
        expect(bookmarkWrites()[0][1]).toStrictEqual({ trackId: "book-1-c1", positionMs: 5_000 });

        playTo(element, 20);
        await nextTick();
        expect(bookmarkWrites()).toHaveLength(1);

        playTo(element, 36);
        await nextTick();
        expect(bookmarkWrites()).toHaveLength(2);
        expect(bookmarkWrites()[1][1]).toStrictEqual({ trackId: "book-1-c1", positionMs: 36_000 });

        // The next chapter does not wait out the heartbeat: it is the fact most worth keeping.
        finishTrack(element);
        await nextTick();
        expect(bookmarkWrites()[2][1]).toStrictEqual({ trackId: "book-1-c2", positionMs: 0 });
    });

    it("writes each chapter to its OWN book", async () => {
        usePlayerQueue().playNow([chapter("book-1", 7), chapter("book-2", 3)]);
        const element = attachElement();
        usePlayerAudio().play();

        playTo(element, 10);
        await nextTick();
        finishTrack(element);
        await nextTick();

        expect(bookmarkWrites().map(([url, body]) => [url, body.trackId])).toStrictEqual([
            ["/audiobooks/book-1/bookmark", "book-1-c7"],
            ["/audiobooks/book-2/bookmark", "book-2-c3"]
        ]);
    });

    it("writes nothing for a song", async () => {
        usePlayerQueue().playNow([song("s1")]);
        const element = attachElement();
        usePlayerAudio().play();

        playTo(element, 45);
        await nextTick();

        expect(bookmarkWrites()).toStrictEqual([]);
    });

    it("does not let a song in between reset the heartbeat", async () => {
        // The chapter is stored at 10s; a song then plays to 200s. Back on the chapter (rewound to
        // 0 by the reload), the heartbeat must still be measured from the CHAPTER's last write —
        // 10s ago — and stay quiet. Measured from the song's 200s it would read as a whole
        // heartbeat of progress and store again.
        usePlayerQueue().playNow([chapter("book-1", 1), song("s1")]);
        const element = attachElement();
        usePlayerAudio().play();

        playTo(element, 10);
        await nextTick();
        usePlayerQueue().jumpTo(1);
        await nextTick();
        playTo(element, 200);
        await nextTick();
        usePlayerQueue().jumpTo(0);
        await nextTick();
        playTo(element, 25);
        await nextTick();

        expect(bookmarkWrites().map(([, body]) => body.positionMs)).toStrictEqual([10_000]);
    });

    it("writes nothing in the share space, even for a signed-in reader", async () => {
        // The owner opening their own link: the queue is ephemeral there, and so is the bookmark —
        // a link's tracks are not the reader's listening.
        beginEphemeralQueue();
        usePlayerQueue().playNow(book("book-1", 2));
        const element = attachElement();
        usePlayerAudio().play();

        playTo(element, 45);
        await nextTick();

        expect(bookmarkWrites()).toStrictEqual([]);
    });

    it("writes nothing for a guest", async () => {
        signedInAs(null);
        usePlayerQueue().playNow(book("book-1", 2));
        const element = attachElement();
        usePlayerAudio().play();

        playTo(element, 45);
        await nextTick();

        expect(bookmarkWrites()).toStrictEqual([]);
    });

    it("writes nothing once the reader has signed out", async () => {
        usePlayerQueue().playNow(book("book-1", 2));
        const element = attachElement();
        usePlayerAudio().play();
        playTo(element, 5);
        await nextTick();
        const before = bookmarkWrites().length;

        // The session ends; a reading that arrives before the layout has abandoned the queue must
        // not be written for the reader on their way out…
        signedInAs(null);
        playTo(element, 50);
        await nextTick();
        // …and nothing after the abandon either.
        abandonQueue();
        playTo(element, 90);
        await nextTick();

        expect(bookmarkWrites()).toHaveLength(before);
    });
});

describe("the book page's bookmark", () => {
    beforeEach(() => {
        resetInertia();
        setupI18n({ legacy: false, locale: "de", messages: { de } });
        signedInAs("user-1");
        resetPlayerAudioForTests();
        resetPlayerQueueForTests();
        resetAudiobookBookmarksForTests();
        window.localStorage.clear();
        fetchMock.mockClear();
        vi.stubGlobal("fetch", fetchMock);
    });

    /** Run the page's composable in a scope of its own, as a mounted page would; stop it to "leave". */
    const openPage = (initial: AudiobookBookmark | null) => {
        const play = vi.fn(() => Promise.resolve(true));
        const playFrom = vi.fn((trackId: string) => Promise.resolve(trackId !== ""));
        const seek = vi.fn();
        const scope = effectScope();
        const page = scope.run(() => useAudiobookBookmark({ audiobookId: "book-1", initial, play, playFrom, seek }))!;

        return { ...page, play, playFrom, seek, leave: () => scope.stop() };
    };

    it("follows the writer while it is open, so the marked row moves as the book plays", async () => {
        const page = openPage({ trackId: "book-1-c1", positionMs: 0 });
        usePlayerQueue().playNow(book("book-1", 2), 1);
        const element = attachElement();
        usePlayerAudio().play();

        playTo(element, 12);
        await nextTick();

        expect(page.bookmark.value).toStrictEqual({ trackId: "book-1-c2", positionMs: 12_000 });
    });

    it("comes BACK showing the place just reached, not the one its history entry holds", async () => {
        /*
         * Back restores the page with the props it had when first visited, while the writer kept
         * storing — so without this, Resume on the way back would throw the reader chapters back.
         */
        const stale = { trackId: "book-1-c1", positionMs: 0 };
        openPage(stale).leave();

        usePlayerQueue().playNow(book("book-1", 9), 7);
        const element = attachElement();
        usePlayerAudio().play();
        playTo(element, 64);
        await nextTick();

        expect(openPage(stale).bookmark.value).toStrictEqual({ trackId: "book-1-c8", positionMs: 64_000 });
    });

    it("lets a place it has never seen win — another device moved the bookmark since", async () => {
        usePlayerQueue().playNow(book("book-1", 9), 2);
        const element = attachElement();
        usePlayerAudio().play();
        playTo(element, 10);
        await nextTick();

        const fromThePhone = { trackId: "book-1-c30", positionMs: 5_000 };

        expect(openPage(fromThePhone).bookmark.value).toStrictEqual(fromThePhone);
    });

    it("resumes at the bookmarked chapter and seeks to its offset", async () => {
        const page = openPage({ trackId: "book-1-c40", positionMs: 90_500 });

        await page.resume();

        expect(page.playFrom).toHaveBeenCalledWith("book-1-c40");
        expect(page.seek).toHaveBeenCalledWith(90.5);
        expect(page.play).not.toHaveBeenCalled();
    });

    it("starts an unstarted book at its first chapter, and so does restart", async () => {
        // The WHOLE book's first chapter (`play`), never the first row of the table page on screen
        // — which on a page opened at the bookmark is somewhere in the middle of the book.
        const unstarted = openPage(null);
        await unstarted.resume();
        expect(unstarted.play).toHaveBeenCalledTimes(1);
        expect(unstarted.playFrom).not.toHaveBeenCalled();

        const started = openPage({ trackId: "book-1-c40", positionMs: 1_000 });
        await started.restart();
        expect(started.play).toHaveBeenCalledTimes(1);
        expect(started.seek).not.toHaveBeenCalled();
    });
});
