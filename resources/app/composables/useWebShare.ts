/******************************************************************************
 * useWebShare
 * The operating system's own share sheet (the Web Share API, `navigator.share`) — on a phone,
 * the list of messengers and contacts a reader already sends links with. It sits BESIDE the
 * copy-on-click field everywhere a link is handed out, never instead of it: most desktop browsers
 * have no share sheet at all, and copying is the one way that works everywhere.
 *
 * FEATURE-DETECTED ONCE, at setup, and a caller draws its button only when `supported` is true —
 * a button that does nothing on a desktop browser would read as broken.
 *
 * ONLY THE URL IS SENT. A title or text would be pasted into the chat in front of the link, in
 * words the reader did not write, and the link's own preview card (the server-rendered Open Graph
 * tags) already names what it is.
 *****************************************************************************/

/** How a share attempt ended — the caller decides what each means for its own dialog. */
export type WebShareOutcome = "shared" | "cancelled" | "failed";

/** What {@link useWebShare} hands a caller. */
export type UseWebShareReturn = {
    /** Whether this browser has a share sheet that takes a link — draw the button only then. */
    supported: boolean;
    /** Open the share sheet for one link; resolves once the reader has picked a target or backed out. */
    share: (url: string) => Promise<WebShareOutcome>;
};

/**
 * Whether the browser can share a link at all. `canShare` is consulted where it exists, because a
 * browser may define `share` and still refuse a given payload (Chromium on some desktops); where it
 * does not exist, having `share` is the whole answer.
 */
const detect = (): boolean => {
    if (typeof navigator === "undefined" || typeof navigator.share !== "function") return false;
    if (typeof navigator.canShare !== "function") return true;
    try {
        return navigator.canShare({ url: location.href });
    } catch {
        return false;
    }
};

/**
 * The share sheet, behind a feature test.
 *
 * A reader BACKING OUT of the sheet is not an error: the browser rejects with an `AbortError`, and
 * that comes back as `cancelled` so the caller can leave its dialog open for a second try. Anything
 * else — no user gesture, a refused permission — is `failed`, and the copy field is still there.
 */
export const useWebShare = (): UseWebShareReturn => {
    const supported = detect();

    /** Open the sheet for `url`, translating the promise's settlement into an outcome. */
    const share = async (url: string): Promise<WebShareOutcome> => {
        if (!supported) return "failed";
        try {
            await navigator.share({ url });
            return "shared";
        } catch (error) {
            return error instanceof DOMException && error.name === "AbortError" ? "cancelled" : "failed";
        }
    };

    return { supported, share };
};
