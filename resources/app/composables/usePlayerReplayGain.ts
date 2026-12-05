/******************************************************************************
 * usePlayerReplayGain
 * Levels each track's loudness by the ReplayGain its file carries — and remembers whether the
 * listener wants that at all (docs/player.md → "ReplayGain").
 *
 * THE FILE SAYS HOW LOUD IT IS; THE PLAYER DECIDES WHAT TO DO ABOUT IT. The tags (written by
 * `app:replaygain`, read by the scanner, carried on each queue entry) are gains in dB to the
 * ReplayGain 2.0 reference of −18 LUFS, plus each scope's peak. This module turns those into one
 * linear factor for the track playing:
 *
 *   - THE REFERENCE IS −14 LUFS, so every tag is shifted up by {@link REFERENCE_SHIFT_DB}. At −18 a
 *     modern master is turned down by ten decibels and the whole library sounds quiet beside
 *     every other player; at −14 the same master is turned down by six, and an old quiet one is
 *     turned UP to meet it — both directions, which is what makes levelling worth having.
 *   - A BOOST IS CAPPED BY THE PEAK, so `factor × peak` never passes full scale: turning a track up
 *     must never be what makes it clip. A track with no peak on record is never boosted at all.
 *   - ALBUM OR TRACK IS DECIDED BY HOW IT IS PLAYING, not by a setting. An album heard in order
 *     takes the album gain, which keeps the quiet intro quieter than the single after it, as the
 *     record was mastered; anything else takes each track's own. See {@link replayGainScope}.
 *
 * THE SCOPE IS HELD FOR THE LENGTH OF A TRACK. It is decided when a track starts and kept until
 * the next one does, so queueing the rest of an album under the song playing — which turns its
 * neighbours from strangers into album-mates — changes nothing until the next track, rather than
 * jumping the level mid-song. "A track starts" is the moment usePlayerAudio loads one: a new
 * queue ENTRY as current, compared by identity rather than id, so pressing play on the song that
 * is already playing (a new one-entry queue, the song restarted) decides afresh. The on/off switch
 * is the exception, and applies at once: it is the listener asking to hear the difference.
 *
 * TWO HALVES, TWO OWNERS. A factor below 1 is `element.volume`'s (usePlayerVolume's
 * `setOutputLevelling`), which needs nothing else; above 1 it can only be a Web Audio gain
 * (useAudioAnalyser's `setOutputBoost`), because `element.volume` stops at 1. This module owns
 * neither the element nor the graph, only the number they are both told.
 *
 * Only an UNMEASURED track is left alone: no tags, no change, at any setting. A library half
 * measured plays its measured half levelled and the rest as it always has.
 *****************************************************************************/
import type { Ref } from "vue";
import { readonly, ref, watch } from "vue";
import { setOutputBoost } from "Composables/useAudioAnalyser";
import type { QueueTrack, ReplayGain } from "Composables/usePlayerQueue";
import { usePlayerQueue } from "Composables/usePlayerQueue";
import { setOutputLevelling } from "Composables/usePlayerVolume";

/**
 * Where the switch is remembered. Not user-scoped, like the volume and speed keys: how the
 * listener wants to hear their speakers is a fact about this machine rather than the account.
 * Versioned in the key so a shape change can never be read as the old one.
 */
const STORAGE_KEY = "mixtape.replaygain.v1";

/**
 * How far above the tags' −18 LUFS reference the player aims: −14 LUFS, the level the streaming
 * services settled on, so the library sits beside them rather than ten decibels under them.
 */
export const REFERENCE_SHIFT_DB = 4;

/**
 * The most any track is ever turned up, ×4 (≈ +12 dB), whatever its tags claim.
 *
 * The peak cap already keeps a boost from clipping; this is the guard against a tag that is
 * simply wrong (a peak of 0.001 written by a broken tool would otherwise permit ×1000), where the
 * cost of believing it is the loudest thing the speakers have ever played.
 */
export const MAX_BOOST = 4;

/** Which gain a track is levelled by — or null when it is played as it is. */
export type ReplayGainScope = "album" | "track" | null;

/** Return type of {@link usePlayerReplayGain}. */
export type UsePlayerReplayGainReturn = {
    /** Whether levelling is on. Persisted; on by default. */
    enabled: Readonly<Ref<boolean>>;
    /** Turn levelling on or off — at once, mid-track included. */
    setEnabled: (value: boolean) => void;
    /** The scope the playing track is levelled by, held for the track's length. */
    scope: Readonly<Ref<ReplayGainScope>>;
    /** The linear factor applied to the playing track — 1 when nothing is changed. */
    factor: Readonly<Ref<number>>;
};

const enabled = ref<boolean>(true);
const scope = ref<ReplayGainScope>(null);
const factor = ref<number>(1);

/** Whether the stored switch has been read yet — once per page. */
let hydrated = false;

/**
 * The queue entry the held scope was decided for — the entry itself, not its id, for the reason
 * the module note gives — so a re-run for the same entry keeps it.
 */
let heldFor: QueueTrack | null = null;

/**
 * Read the stored switch, once. Anything that is not a boolean leaves the default, which is on:
 * a corrupt entry should not silently turn levelling off.
 */
function hydrate(): void {
    if (hydrated) return;
    hydrated = true;

    try {
        const stored = window.localStorage.getItem(STORAGE_KEY);
        if (!stored) return;

        const payload = JSON.parse(stored) as { enabled?: unknown };
        if (typeof payload.enabled === "boolean") enabled.value = payload.enabled;
    } catch {
        // Storage blocked or the entry corrupt — the default applies for this page.
    }
}

/** Write the switch down. Failure is silent: playing matters more than remembering. */
function persist(): void {
    try {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify({ enabled: enabled.value }));
    } catch {
        // Storage full or blocked — the choice still applies for this page.
    }
}

/**
 * Whether the track at `index` is being heard as part of its album: the album gain, or the
 * track's own.
 *
 * ALBUM when shuffle is off and a queue neighbour — the entry before or after — is from the same
 * album, recognised by the album NAME and the album GAIN together. The name alone would join two
 * different "Greatest Hits"; the gain is written to every track of one folder at once, so two
 * records that merely share a title do not share it. A neighbour rather than the whole album
 * because that is what "heard in order" means at the moment it matters: the transition into and
 * out of this track. TRACK for everything else — a shuffled queue, a single song, a playlist
 * whose neighbours come from elsewhere — and for a track measured only as a track.
 *
 * Exported for its tests; the module calls it once per track start.
 */
export function replayGainScope(tracks: readonly QueueTrack[], index: number, shuffle: boolean): ReplayGainScope {
    const track = tracks[index];
    const gain = track?.replayGain;
    if (gain === undefined) return null;

    const album = gain.album;
    const sameAlbum = (other: QueueTrack | undefined): boolean =>
        other !== undefined &&
        track.album !== null &&
        other.album === track.album &&
        album !== null &&
        other.replayGain?.album === album;

    if (!shuffle && (sameAlbum(tracks[index - 1]) || sameAlbum(tracks[index + 1]))) return "album";

    return gain.track !== null || album !== null ? "track" : null;
}

/**
 * The linear factor for a track's gain in a scope — 1 when there is nothing to apply.
 *
 * The scope's own gain and peak first, the other scope's as a fallback, because a file measured
 * only one way is still measured. Then the reference shift, then the cap: `1 / peak` keeps the
 * loudest sample at or under full scale, and with no peak on record the factor never rises above
 * 1, since a boost nobody can prove safe is not one to make. {@link MAX_BOOST} is the last word.
 *
 * Exported for its tests.
 */
export function replayGainFactor(gain: ReplayGain | undefined, scoped: ReplayGainScope): number {
    if (gain === undefined || scoped === null) return 1;

    const db = scoped === "album" ? (gain.album ?? gain.track) : (gain.track ?? gain.album);
    if (db === null) return 1;

    const peak = scoped === "album" ? (gain.albumPeak ?? gain.trackPeak) : (gain.trackPeak ?? gain.albumPeak);
    const ceiling = peak !== null && peak > 0 ? Math.min(1 / peak, MAX_BOOST) : 1;

    return Math.min(10 ** ((db + REFERENCE_SHIFT_DB) / 20), ceiling);
}

/**
 * Tell the element and the graph the factor: the part below unity is a volume, the part above a
 * boost. Exactly one of the two is ever not 1.
 */
function apply(value: number): void {
    factor.value = value;
    setOutputLevelling(Math.min(value, 1));
    setOutputBoost(Math.max(value, 1));
}

/**
 * Follow the playing track and level it — the watcher usePlayerAudio starts on `attach()` and
 * stops with the rest of its teardown, so it lives and dies with the element.
 *
 * Keyed on the switch and the current queue ENTRY — the same identity usePlayerAudio's own
 * watcher loads on, so a new scope is decided exactly when a new track starts. A measurement the
 * queue refreshes from the server arrives as a new entry, so it is picked up too. Runs at once, for
 * a queue restored before the element existed.
 *
 * Stopping it puts both factors back to unity, so the element bound next starts unlevelled and —
 * above all — is not routed into the Web Audio graph for a boost that belonged to the last one.
 *
 * @returns the stop handle, for the teardown list
 */
export function watchReplayGain(): () => void {
    hydrate();
    const queue = usePlayerQueue();

    const stop = watch(
        [() => enabled.value, () => queue.current.value],
        () => {
            const track = queue.current.value;

            if (track === null) {
                heldFor = null;
                scope.value = null;
                apply(1);

                return;
            }

            // A new track decides its scope; the same one keeps the scope it started with.
            if (heldFor !== track) {
                heldFor = track;
                scope.value = replayGainScope(queue.tracks.value, queue.currentIndex.value, queue.shuffle.value);
            }

            apply(enabled.value ? replayGainFactor(track.replayGain, scope.value) : 1);
        },
        { immediate: true }
    );

    return () => {
        stop();
        heldFor = null;
        scope.value = null;
        apply(1);
    };
}

/**
 * Read and change the switch, and see what is being applied.
 *
 * Returns the module-level refs, read-only, so the settings popover and anything else showing
 * the levelling are looking at one value with no props in between.
 */
export function usePlayerReplayGain(): UsePlayerReplayGainReturn {
    hydrate();

    /** Turn levelling on or off; the watcher re-applies at once, mid-track included. */
    function setEnabled(value: boolean): void {
        enabled.value = value;
        persist();
    }

    return { enabled: readonly(enabled), setEnabled, scope: readonly(scope), factor: readonly(factor) };
}

/**
 * Reset the singleton — tests only. The switch, the held scope and the hydration latch, so a spec
 * that turns levelling off or seeds storage does not leak into the next one (docs/testing.md →
 * module singletons).
 */
export function resetPlayerReplayGainForTests(): void {
    enabled.value = true;
    scope.value = null;
    factor.value = 1;
    hydrated = false;
    heldFor = null;
}
