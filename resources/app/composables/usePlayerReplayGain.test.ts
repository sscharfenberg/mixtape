import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";
import type { QueueTrack, ReplayGain } from "Composables/usePlayerQueue";
import { resetPlayerQueueForTests, usePlayerQueue } from "Composables/usePlayerQueue";
import {
    MAX_BOOST,
    replayGainFactor,
    replayGainScope,
    resetPlayerReplayGainForTests,
    usePlayerReplayGain,
    watchReplayGain
} from "Composables/usePlayerReplayGain";
import { bindVolumeElement, resetPlayerVolumeForTests } from "Composables/usePlayerVolume";
import { resetInertia, setPage } from "Testing/inertia";

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/** The graph's boost, recorded — routing a real element is useAudioAnalyser's spec. */
const boost = vi.hoisted(() => vi.fn());
vi.mock("Composables/useAudioAnalyser", () => ({ setOutputBoost: boost }));

/*
 * REPLAYGAIN'S DECISIONS — which gain a track is levelled by, and by how much. All of it is
 * arithmetic over the queue, which is why it is a unit test; whether the element really ends up
 * at that volume in a browser is player.spec's.
 *
 * The numbers to keep in mind: tags are dB to −18 LUFS, the player aims at −14, so a tag of −4 dB
 * is exactly unity, and every factor below is 10^((tag + 4) / 20) before the peak's cap.
 */

/** A queue track from a given album, measured or not. */
const track = (id: string, album: string | null, replayGain?: ReplayGain): QueueTrack => ({
    id,
    name: `Track ${id}`,
    artist: "Blur",
    album,
    coverUrl: null,
    duration: 200,
    href: `/music/songs/${id}`,
    streamUrl: `/music/songs/${id}/stream`,
    ...(replayGain ? { replayGain } : {})
});

/** A measurement with the given gains, and peaks low enough never to cap. */
const measured = (trackGain: number | null, albumGain: number | null): ReplayGain => ({
    track: trackGain,
    trackPeak: trackGain === null ? null : 0.1,
    album: albumGain,
    albumPeak: albumGain === null ? null : 0.1
});

describe("replayGainScope", () => {
    const parklife = (id: string, gain: number) => track(id, "Parklife", measured(gain, -6));

    it("levels an album heard in order by the album gain, first and last track included", () => {
        const tracks = [parklife("a", -8), parklife("b", -5), parklife("c", -7)];

        expect([0, 1, 2].map(index => replayGainScope(tracks, index, false))).toStrictEqual(["album", "album", "album"]);
    });

    it("levels each track by its own gain once the queue is shuffled", () => {
        const tracks = [parklife("a", -8), parklife("b", -5)];

        expect(replayGainScope(tracks, 0, true)).toBe("track");
    });

    it("levels a song by its own gain when its neighbours come from elsewhere", () => {
        const tracks = [track("x", "Blue Lines", measured(-3, -4)), parklife("a", -8), track("y", null, measured(-9, null))];

        expect(replayGainScope(tracks, 1, false)).toBe("track");
    });

    it("tells two records that share a title apart by their album gain", () => {
        // Two different "Greatest Hits" side by side are not one album heard in order.
        const tracks = [track("a", "Greatest Hits", measured(-8, -6)), track("b", "Greatest Hits", measured(-5, -9))];

        expect(replayGainScope(tracks, 0, false)).toBe("track");
    });

    it("plays an unmeasured track as it is, wherever it sits", () => {
        const tracks = [parklife("a", -8), track("b", "Parklife"), parklife("c", -7)];

        expect(replayGainScope(tracks, 1, false)).toBeNull();
    });

    it("uses a lone track's album measurement as its own", () => {
        expect(replayGainScope([track("a", "Parklife", measured(null, -6))], 0, false)).toBe("track");
    });
});

describe("replayGainFactor", () => {
    it("shifts the −18 LUFS tags to the −14 LUFS reference", () => {
        expect(replayGainFactor(measured(-4, null), "track")).toBeCloseTo(1);
        expect(replayGainFactor(measured(-10, null), "track")).toBeCloseTo(10 ** (-6 / 20));
        expect(replayGainFactor(measured(2, null), "track")).toBeCloseTo(10 ** (6 / 20));
    });

    it("takes the scope's own gain", () => {
        const gain = measured(-10, -4);

        expect(replayGainFactor(gain, "album")).toBeCloseTo(1);
        expect(replayGainFactor(gain, "track")).toBeCloseTo(10 ** (-6 / 20));
    });

    it("caps a boost so the loudest sample stays at full scale", () => {
        // +6 dB would be ×2; a peak of 0.8 allows only ×1.25.
        expect(replayGainFactor({ track: 2, trackPeak: 0.8, album: null, albumPeak: null }, "track")).toBeCloseTo(1.25);
    });

    it("caps by the ALBUM peak in album mode, so the whole record moves by one factor", () => {
        const gain = { track: 2, trackPeak: 0.5, album: 2, albumPeak: 0.8 };

        expect(replayGainFactor(gain, "album")).toBeCloseTo(1.25);
        expect(replayGainFactor(gain, "track")).toBeCloseTo(10 ** (6 / 20));
    });

    it("turns a track whose peak is already past full scale down, even where its gain is a boost", () => {
        expect(replayGainFactor({ track: -3, trackPeak: 1.02, album: null, albumPeak: null }, "track")).toBeCloseTo(1 / 1.02);
    });

    it("never boosts a track with no peak on record, but still turns it down", () => {
        expect(replayGainFactor({ track: 6, trackPeak: null, album: null, albumPeak: null }, "track")).toBe(1);
        expect(replayGainFactor({ track: -10, trackPeak: null, album: null, albumPeak: null }, "track")).toBeCloseTo(
            10 ** (-6 / 20)
        );
    });

    it("never boosts beyond its ceiling, whatever a broken tag claims", () => {
        expect(replayGainFactor({ track: 40, trackPeak: 0.001, album: null, albumPeak: null }, "track")).toBe(MAX_BOOST);
    });

    it("is 1 for an unmeasured track or no scope", () => {
        expect(replayGainFactor(undefined, "track")).toBe(1);
        expect(replayGainFactor(measured(-10, null), null)).toBe(1);
    });
});

describe("watchReplayGain", () => {
    let element: HTMLAudioElement;
    let stop: (() => void) | null = null;

    beforeEach(() => {
        vi.stubGlobal("fetch", vi.fn(async () => new Response(null, { status: 204 })));
        resetInertia();
        setPage({ props: { auth: { user: { id: "user-1", name: "Ash", email: "a@b.c" } }, csrfToken: "t", playerState: null } });
        resetPlayerQueueForTests();
        resetPlayerVolumeForTests();
        resetPlayerReplayGainForTests();
        window.localStorage.clear();
        boost.mockClear();
        element = document.createElement("audio");
        bindVolumeElement(element);
    });

    afterEach(() => {
        stop?.();
        stop = null;
        vi.unstubAllGlobals();
    });

    /** The factor last handed to the element and the graph together. */
    const applied = (): number => element.volume * (boost.mock.lastCall?.[0] ?? 1);

    it("turns a loud track down on the element and leaves the graph at unity", async () => {
        usePlayerQueue().playNow([track("a", null, measured(-10, null))]);
        stop = watchReplayGain();
        await nextTick();

        expect(element.volume).toBeCloseTo(10 ** (-6 / 20));
        expect(boost).toHaveBeenLastCalledWith(1);
    });

    it("turns a quiet track up in the graph and leaves the element at its level", async () => {
        usePlayerQueue().playNow([track("a", null, { track: 2, trackPeak: 0.5, album: null, albumPeak: null })]);
        stop = watchReplayGain();
        await nextTick();

        expect(element.volume).toBe(1);
        expect(boost.mock.lastCall?.[0]).toBeCloseTo(10 ** (6 / 20));
    });

    it("re-levels at every new track", async () => {
        const queue = usePlayerQueue();
        queue.playNow([track("a", null, measured(-10, null)), track("b", null, measured(-4, null))]);
        stop = watchReplayGain();
        await nextTick();

        queue.next();
        await nextTick();

        expect(applied()).toBeCloseTo(1);
    });

    it("holds a track's scope while the queue changes under it, and moves at the next track", async () => {
        // A single from Parklife plays alone, by its own gain. Queueing the rest of the record
        // under it must not jump the level mid-song — only the next track is heard as the album.
        const queue = usePlayerQueue();
        queue.playNow([track("a", "Parklife", measured(-10, -4))]);
        stop = watchReplayGain();
        await nextTick();
        expect(usePlayerReplayGain().scope.value).toBe("track");

        queue.enqueue([track("b", "Parklife", measured(-12, -4))]);
        await nextTick();
        expect(usePlayerReplayGain().scope.value).toBe("track");
        expect(applied()).toBeCloseTo(10 ** (-6 / 20));

        queue.next();
        await nextTick();
        expect(usePlayerReplayGain().scope.value).toBe("album");
        expect(applied()).toBeCloseTo(1);
    });

    it("decides afresh when the queue is replaced, even by the song already playing", async () => {
        // Pressing play on the song page of the track playing builds a one-entry queue and
        // restarts it: a new track as far as the player is concerned, so a new scope.
        const queue = usePlayerQueue();
        const parklife = [track("a", "Parklife", measured(-10, -4)), track("b", "Parklife", measured(-12, -4))];
        queue.playNow(parklife);
        stop = watchReplayGain();
        await nextTick();
        expect(usePlayerReplayGain().scope.value).toBe("album");

        queue.playNow([track("a", "Parklife", measured(-10, -4))]);
        await nextTick();

        expect(usePlayerReplayGain().scope.value).toBe("track");
        expect(applied()).toBeCloseTo(10 ** (-6 / 20));
    });

    it("switches off and on at once, mid-track, and remembers the choice", async () => {
        usePlayerQueue().playNow([track("a", null, measured(-10, null))]);
        stop = watchReplayGain();
        await nextTick();

        usePlayerReplayGain().setEnabled(false);
        await nextTick();
        expect(applied()).toBe(1);
        expect(JSON.parse(window.localStorage.getItem("mixtape.replaygain.v1") ?? "{}")).toStrictEqual({ enabled: false });

        usePlayerReplayGain().setEnabled(true);
        await nextTick();
        expect(element.volume).toBeCloseTo(10 ** (-6 / 20));
    });

    it("starts from a stored 'off', and leaves a corrupt entry at the default of on", () => {
        window.localStorage.setItem("mixtape.replaygain.v1", JSON.stringify({ enabled: false }));
        expect(usePlayerReplayGain().enabled.value).toBe(false);

        resetPlayerReplayGainForTests();
        window.localStorage.setItem("mixtape.replaygain.v1", JSON.stringify({ enabled: "nope" }));
        expect(usePlayerReplayGain().enabled.value).toBe(true);
    });

    it("leaves an unmeasured track, and an emptied queue, exactly as they are", async () => {
        const queue = usePlayerQueue();
        queue.playNow([track("a", null, measured(-10, null)), track("b", null)]);
        stop = watchReplayGain();
        await nextTick();

        queue.next();
        await nextTick();
        expect(applied()).toBe(1);

        queue.jumpTo(0);
        await nextTick();
        queue.clear();
        await nextTick();
        expect(applied()).toBe(1);
        expect(usePlayerReplayGain().scope.value).toBeNull();
    });

    it("stops levelling once its handle is called, and leaves both factors at unity", async () => {
        // The element bound next must not start levelled — and above all must not be routed into
        // the graph for a boost that belonged to the last one.
        const queue = usePlayerQueue();
        queue.playNow([
            track("a", null, { track: 2, trackPeak: 0.5, album: null, albumPeak: null }),
            track("b", null, measured(-10, null))
        ]);
        stop = watchReplayGain();
        await nextTick();
        expect(boost.mock.lastCall?.[0]).toBeGreaterThan(1);

        stop();
        stop = null;
        expect(boost).toHaveBeenLastCalledWith(1);
        expect(element.volume).toBe(1);

        queue.next();
        await nextTick();
        expect(applied()).toBe(1);
        expect(usePlayerReplayGain().scope.value).toBeNull();
    });
});
