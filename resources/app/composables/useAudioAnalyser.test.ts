import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import {
    bindAnalyserElement,
    openAudioTap,
    resetAudioAnalyserForTests,
    setOutputBoost,
    useAudioAnalyser
} from "Composables/useAudioAnalyser";

/*
 * The analyser owns the one IRREVERSIBLE call in the app: `createMediaElementSource` may be
 * made once per element, and a second one throws rather than being ignored — after which the
 * element's audio has already been re-routed, so there is no recovering by retrying.
 *
 * That makes the concurrency the thing worth pinning here. Everything else about this module is
 * either a browser fact happy-dom cannot supply (real frequency data) or already covered by
 * Visualizer's own spec, which deliberately runs with NO AudioContext to prove the graceful
 * path. This file supplies a fake one, so the branch behind that guard can be reached at all.
 */

/** A node in the fake graph, recording what it was connected to and disconnected from. */
type FakeNode = {
    connected: unknown[];
    disconnected: unknown[];
    connect: (to: unknown) => void;
    disconnect: (from?: unknown) => void;
};

/** An analyser in the fake graph: a node with settings, filling arrays with marker bytes. */
type FakeAnalyser = FakeNode & {
    fftSize: number;
    smoothingTimeConstant: number;
    minDecibels: number;
    maxDecibels: number;
    frequencyBinCount: number;
    getByteFrequencyData: (array: Uint8Array) => void;
    getByteTimeDomainData: (array: Uint8Array) => void;
};

/** A gain stage in the fake graph: a node with the one AudioParam the module sets. */
type FakeGain = FakeNode & { gain: { value: number } };

/** What the fake context has built since the last reset — counted, and kept for inspection. */
type Created = { sources: number; sourceNodes: FakeNode[]; analysers: FakeAnalyser[]; gains: FakeGain[] };

/** A fresh node that records its own connections. */
const fakeNode = (): FakeNode => {
    const node: FakeNode = {
        connected: [],
        disconnected: [],
        connect: to => {
            node.connected.push(to);
        },
        disconnect: from => {
            node.disconnected.push(from);
        }
    };

    return node;
};

/** The `AudioContext` a browser would supply, resuming on a tick rather than instantly. */
class FakeAudioContext {
    public state: "suspended" | "running" = "suspended";

    public readonly destination = {};

    public readonly sampleRate = 48_000;

    public constructor(public readonly created: Created) {}

    /**
     * Resume on a later microtask, which is what makes the race reproducible: the real thing
     * is async too, and it is the window between entering `route()` and this resolving that
     * two callers can both be inside.
     */
    public async resume(): Promise<void> {
        await Promise.resolve();
        this.state = "running";
    }

    /** Counted, because being called twice for one element is the defect under test. */
    public createMediaElementSource(): FakeNode {
        this.created.sources += 1;
        const source = fakeNode();
        this.created.sourceNodes.push(source);

        return source;
    }

    /** An analyser that fills a frequency read with 7s and a waveform read with 9s. */
    public createAnalyser(): FakeAnalyser {
        const analyser: FakeAnalyser = {
            ...fakeNode(),
            fftSize: 0,
            smoothingTimeConstant: 0.8,
            minDecibels: -100,
            maxDecibels: -30,
            frequencyBinCount: 32,
            getByteFrequencyData: array => array.fill(7),
            getByteTimeDomainData: array => array.fill(9)
        };
        // The spread copied the closures of a DIFFERENT node; give this one its own records.
        analyser.connect = to => {
            analyser.connected.push(to);
        };
        analyser.disconnect = from => {
            analyser.disconnected.push(from);
        };
        this.created.analysers.push(analyser);

        return analyser;
    }

    /** A unity gain stage, kept for inspection. */
    public createGain(): FakeGain {
        const gain: FakeGain = { ...fakeNode(), gain: { value: 1 } };
        gain.connect = to => {
            gain.connected.push(to);
        };
        gain.disconnect = from => {
            gain.disconnected.push(from);
        };
        this.created.gains.push(gain);

        return gain;
    }

    public async close(): Promise<void> {
        // Nothing to release.
    }
}

/** What the fake context has built since the last reset. */
let created: Created;

describe("useAudioAnalyser", () => {
    beforeEach(() => {
        created = { sources: 0, sourceNodes: [], analysers: [], gains: [] };
        vi.stubGlobal(
            "AudioContext",
            class extends FakeAudioContext {
                public constructor() {
                    super(created);
                }
            }
        );
        vi.stubGlobal("requestAnimationFrame", () => 1);
        vi.stubGlobal("cancelAnimationFrame", () => undefined);
    });

    afterEach(() => {
        resetAudioAnalyserForTests();
        vi.unstubAllGlobals();
    });

    it("routes one element exactly once, however many callers ask at the same time", async () => {
        /*
         * BOTH CALLERS ARE REAL: Visualizer activates on mount for a page entered mid-track and
         * again the moment playback starts, and on a fresh load nothing has been clicked yet, so
         * the context is suspended and the resume is genuinely awaited in between. Guarding on
         * "which element is routed" alone cannot catch this — that is only recorded AFTER the
         * await, so both callers pass the guard on the way in.
         */
        const element = document.createElement("audio");
        bindAnalyserElement(element);

        const first = useAudioAnalyser();
        const second = useAudioAnalyser();
        first.activate();
        second.activate();

        await vi.waitFor(() => expect(created.sources).toBeGreaterThan(0));

        expect(created.sources).toBe(1);
    });

    it("does not route the same element again once it already is", async () => {
        const element = document.createElement("audio");
        bindAnalyserElement(element);

        const analyser = useAudioAnalyser();
        analyser.activate();
        await vi.waitFor(() => expect(created.sources).toBe(1));

        analyser.deactivate();
        analyser.activate();
        await Promise.resolve();

        expect(created.sources).toBe(1);
    });

    it("routes a NEW element, because a graph cannot be moved between them", async () => {
        const first = document.createElement("audio");
        bindAnalyserElement(first);
        useAudioAnalyser().activate();
        await vi.waitFor(() => expect(created.sources).toBe(1));

        // A fresh <audio> needs a fresh source node; the old analyser goes with the old element.
        bindAnalyserElement(document.createElement("audio"));

        await vi.waitFor(() => expect(created.sources).toBe(2));
    });

    /*
     * Forgetting a graph is not letting go of it: a gain still connected to the speakers keeps the
     * old element's whole chain alive, and audible for as long as that element can play. The
     * source itself must keep its edges, because a party-mode tap releases its own by name.
     */
    it("unplugs the old element's graph from the speakers when a new element arrives", async () => {
        bindAnalyserElement(document.createElement("audio"));
        useAudioAnalyser().activate();
        await vi.waitFor(() => expect(created.sources).toBe(1));

        bindAnalyserElement(document.createElement("audio"));

        expect(created.gains[0]?.disconnected).toStrictEqual([undefined]);
        expect(created.sourceNodes[0]?.disconnected).toStrictEqual([]);
    });

    it("unplugs the graph when the player lets go of the element", async () => {
        bindAnalyserElement(document.createElement("audio"));
        useAudioAnalyser().activate();
        await vi.waitFor(() => expect(created.sources).toBe(1));

        bindAnalyserElement(null);

        expect(created.gains[0]?.disconnected).toStrictEqual([undefined]);
        expect(created.sourceNodes[0]?.disconnected).toStrictEqual([]);
    });

    it("keeps the graph of an element bound again, which is still the one playing", async () => {
        const element = document.createElement("audio");
        bindAnalyserElement(element);
        useAudioAnalyser().activate();
        await vi.waitFor(() => expect(created.sources).toBe(1));

        bindAnalyserElement(element);

        expect(created.gains[0]?.disconnected).toStrictEqual([]);
    });
});

describe("openAudioTap", () => {
    /*
     * PARTY MODE'S READER. It wants a far longer window than the bars (to tell a kick from a bass
     * line) and the raw waveform, and it must get them WITHOUT a second routing — which would
     * throw — and without touching the bars' analyser or the path to the speakers.
     */
    const options = { fftSize: 2048, smoothing: 0.55, minDecibels: -90, maxDecibels: -25 };

    beforeEach(() => {
        created = { sources: 0, sourceNodes: [], analysers: [], gains: [] };
        vi.stubGlobal(
            "AudioContext",
            class extends FakeAudioContext {
                public constructor() {
                    super(created);
                }
            }
        );
        vi.stubGlobal("requestAnimationFrame", () => 1);
        vi.stubGlobal("cancelAnimationFrame", () => undefined);
    });

    afterEach(() => {
        resetAudioAnalyserForTests();
        vi.unstubAllGlobals();
    });

    /** Read once into fresh arrays of the tap's own sizes. */
    const readOnce = (tap: ReturnType<typeof openAudioTap>) => {
        const frequency = new Uint8Array(tap.bins);
        const waveform = new Uint8Array(options.fftSize);

        return { ok: tap.read(frequency, waveform), frequency, waveform };
    };

    it("routes the element itself when nothing has, and shares that one routing with the bars", async () => {
        bindAnalyserElement(document.createElement("audio"));

        openAudioTap(options);
        useAudioAnalyser().activate();

        await vi.waitFor(() => expect(created.sources).toBe(1));
        await Promise.resolve();
        expect(created.sources).toBe(1);
    });

    it("reads nothing before there is a graph, then fills both arrays from a node of its own", async () => {
        bindAnalyserElement(document.createElement("audio"));
        const tap = openAudioTap(options);

        // The resume is still in flight: no source exists yet, so there is nothing to read.
        expect(readOnce(tap).ok).toBe(false);

        await vi.waitFor(() => expect(readOnce(tap).ok).toBe(true));
        const { frequency, waveform } = readOnce(tap);
        expect(frequency.every(byte => byte === 7)).toBe(true);
        expect(waveform.every(byte => byte === 9)).toBe(true);
        expect(tap.sampleRate()).toBe(48_000);
        expect(tap.bins).toBe(1024);

        // Its OWN analyser, at its own resolution, hung off the one source — and connected
        // nowhere onwards, because joining the destination would play the music twice.
        const [bars, own] = created.analysers;
        expect(own?.fftSize).toBe(2048);
        expect(own?.smoothingTimeConstant).toBe(0.55);
        expect(own?.minDecibels).toBe(-90);
        expect(own?.maxDecibels).toBe(-25);
        expect(created.sourceNodes[0]?.connected).toEqual([bars, own]);
        expect(own?.connected).toEqual([]);
    });

    it("cuts only its own connection on release, leaving the bars and the speakers wired", async () => {
        bindAnalyserElement(document.createElement("audio"));
        const tap = openAudioTap(options);
        await vi.waitFor(() => expect(readOnce(tap).ok).toBe(true));

        tap.release();

        // A bare `disconnect()` on the source would silence the element; it must name the tap.
        const own = created.analysers[1];
        expect(created.sourceNodes[0]?.disconnected).toEqual([own]);
        expect(readOnce(tap).ok).toBe(false);
    });

    it("follows the player onto a new element, building a node on the new source", async () => {
        bindAnalyserElement(document.createElement("audio"));
        const tap = openAudioTap(options);
        await vi.waitFor(() => expect(readOnce(tap).ok).toBe(true));

        // The queue emptied and refilled: PlayerBar mounted a new <audio>. An open tap is a reason
        // to route it at once, as an active bar row is.
        bindAnalyserElement(document.createElement("audio"));
        await vi.waitFor(() => expect(created.sources).toBe(2));
        await vi.waitFor(() => expect(readOnce(tap).ok).toBe(true));

        const newest = created.analysers[created.analysers.length - 1];
        expect(created.sourceNodes[1]?.connected).toContain(newest);
    });
});

describe("setOutputBoost", () => {
    /*
     * REPLAYGAIN'S BOOST. `element.volume` stops at 1, so turning a quiet master UP needs the
     * graph — the same one the bars use, since an element can be routed once. What is pinned:
     * the gain sits between the analyser and the speakers, a boost alone routes only a VISIBLE
     * page (routing in a background tab was never measured) and only a PLAYING element (a restored
     * queue has had no gesture, and a resume without one may never settle), and nothing routes for
     * a unity gain.
     */
    let visibility: DocumentVisibilityState;

    beforeEach(() => {
        created = { sources: 0, sourceNodes: [], analysers: [], gains: [] };
        visibility = "visible";
        vi.spyOn(document, "visibilityState", "get").mockImplementation(() => visibility);
        vi.stubGlobal(
            "AudioContext",
            class extends FakeAudioContext {
                public constructor() {
                    super(created);
                }
            }
        );
        vi.stubGlobal("requestAnimationFrame", () => 1);
        vi.stubGlobal("cancelAnimationFrame", () => undefined);
    });

    afterEach(() => {
        resetAudioAnalyserForTests();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    /**
     * An <audio> that reads as playing. happy-dom's element is always paused, and dispatching
     * `play` does not change that — so the reading is pinned, and the event sent where a test
     * needs the moment playback starts.
     */
    const playingAudio = (): HTMLAudioElement => {
        const element = document.createElement("audio");
        Object.defineProperty(element, "paused", { configurable: true, get: () => false });

        return element;
    };

    /** Turn the page visible or hidden, the way a browser announces it. */
    const show = (state: DocumentVisibilityState): void => {
        visibility = state;
        document.dispatchEvent(new Event("visibilitychange"));
    };

    it("routes a visible page for a boost, with the gain between the analyser and the speakers", async () => {
        bindAnalyserElement(playingAudio());

        setOutputBoost(1.5);

        await vi.waitFor(() => expect(created.sources).toBe(1));
        const [analyser] = created.analysers;
        const [gain] = created.gains;
        expect(created.sourceNodes[0]?.connected).toEqual([analyser]);
        expect(analyser?.connected).toEqual([gain]);
        expect(gain?.connected).toHaveLength(1);
        expect(gain?.gain.value).toBe(1.5);
    });

    it("never routes for a unity gain or a turn-down — those are element.volume's", async () => {
        bindAnalyserElement(document.createElement("audio"));

        setOutputBoost(1);
        setOutputBoost(0.5);
        setOutputBoost(Number.NaN);
        await Promise.resolve();
        await Promise.resolve();

        expect(created.sources).toBe(0);
    });

    it("waits for the element to play before routing, since a restored queue has had no gesture", async () => {
        const element = document.createElement("audio");
        bindAnalyserElement(element);

        setOutputBoost(1.4);
        await Promise.resolve();
        await Promise.resolve();
        // Not even a context: one asked to resume before any gesture may never answer.
        expect(created.sources).toBe(0);

        element.dispatchEvent(new Event("play"));

        await vi.waitFor(() => expect(created.sources).toBe(1));
    });

    it("drops a wait that belonged to an element the player has let go of", async () => {
        const first = document.createElement("audio");
        bindAnalyserElement(first);
        setOutputBoost(1.4);

        const second = document.createElement("audio");
        bindAnalyserElement(second);
        first.dispatchEvent(new Event("play"));
        await Promise.resolve();
        await Promise.resolve();
        expect(created.sources).toBe(0);

        second.dispatchEvent(new Event("play"));
        await vi.waitFor(() => expect(created.sources).toBe(1));
    });

    it("waits for a hidden page to be seen before routing, and routes then", async () => {
        bindAnalyserElement(playingAudio());
        visibility = "hidden";

        setOutputBoost(1.4);
        await Promise.resolve();
        await Promise.resolve();
        expect(created.sources).toBe(0);

        show("visible");

        await vi.waitFor(() => expect(created.sources).toBe(1));
        expect(created.gains[0]?.gain.value).toBe(1.4);
    });

    it("holds a refused resume's retry to the same rule, should the play come while hidden", async () => {
        // The first resume is refused, as it is before any gesture; the retry is bound to `play`.
        class RefusingContext extends FakeAudioContext {
            public refuse = true;

            /** Stays suspended until a later call is let through. */
            public override async resume(): Promise<void> {
                if (!this.refuse) await super.resume();
            }
        }
        const made: RefusingContext[] = [];
        vi.stubGlobal(
            "AudioContext",
            class extends RefusingContext {
                public constructor() {
                    super(created);
                    made.push(this);
                }
            }
        );
        const element = playingAudio();
        bindAnalyserElement(element);
        setOutputBoost(1.4);
        await vi.waitFor(() => expect(made).toHaveLength(1));
        await Promise.resolve();
        made[0]!.refuse = false;

        // Played from the lock screen: the retry fires while hidden and must not route.
        visibility = "hidden";
        element.dispatchEvent(new Event("play"));
        await Promise.resolve();
        await Promise.resolve();
        expect(created.sources).toBe(0);

        show("visible");
        await vi.waitFor(() => expect(created.sources).toBe(1));
    });

    it("does not route on being seen once the boost it waited for has gone", async () => {
        bindAnalyserElement(playingAudio());
        visibility = "hidden";

        setOutputBoost(1.4);
        setOutputBoost(1);
        show("visible");
        await Promise.resolve();
        await Promise.resolve();

        expect(created.sources).toBe(0);
    });

    it("moves the gain of a graph that exists, back to unity included", async () => {
        bindAnalyserElement(playingAudio());
        setOutputBoost(1.5);
        await vi.waitFor(() => expect(created.sources).toBe(1));

        setOutputBoost(1.2);
        expect(created.gains[0]?.gain.value).toBe(1.2);

        // Routing cannot be undone; a unity gain left in the graph is the same as none.
        setOutputBoost(1);
        expect(created.gains[0]?.gain.value).toBe(1);
        expect(created.sources).toBe(1);
    });

    it("carries the boost onto a new element's graph", async () => {
        bindAnalyserElement(playingAudio());
        setOutputBoost(1.3);
        await vi.waitFor(() => expect(created.sources).toBe(1));

        // The queue emptied and refilled: a new <audio>, a new source, and the boost still wanted.
        bindAnalyserElement(playingAudio());

        await vi.waitFor(() => expect(created.sources).toBe(2));
        expect(created.gains[1]?.gain.value).toBe(1.3);
    });

    it("starts the bars' graph at a boost asked for before it existed", async () => {
        bindAnalyserElement(document.createElement("audio"));
        visibility = "hidden";
        setOutputBoost(1.25);

        // The bars route regardless of visibility — they are only ever on screen — and the graph
        // they build already carries the boost.
        useAudioAnalyser().activate();

        await vi.waitFor(() => expect(created.sources).toBe(1));
        expect(created.gains[0]?.gain.value).toBe(1.25);
    });
});
