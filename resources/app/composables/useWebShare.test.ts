import { afterEach, describe, expect, it, vi } from "vitest";
import { useWebShare } from "./useWebShare";

/*
 * The share sheet's feature test and its three outcomes. A browser is the only thing that can
 * show the sheet itself, so what is pinned here is the contract the three callers rely on: no
 * button where there is no sheet, the link and nothing else handed over, and backing out told
 * apart from a failure — the share dialog stays open for the first and closes for neither.
 */
describe("useWebShare", () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it("is unsupported where the browser has no share sheet", () => {
        vi.stubGlobal("navigator", {});

        expect(useWebShare().supported).toBe(false);
    });

    it("is unsupported where the browser refuses a link", () => {
        vi.stubGlobal("navigator", { share: vi.fn(), canShare: () => false });

        expect(useWebShare().supported).toBe(false);
    });

    it("is supported by `share` alone where `canShare` does not exist", () => {
        vi.stubGlobal("navigator", { share: vi.fn() });

        expect(useWebShare().supported).toBe(true);
    });

    it("hands over only the url and reports a share that went through", async () => {
        const share = vi.fn().mockResolvedValue(undefined);
        vi.stubGlobal("navigator", { share, canShare: () => true });

        await expect(useWebShare().share("https://mixtape.test/s/1")).resolves.toBe("shared");
        expect(share).toHaveBeenCalledExactlyOnceWith({ url: "https://mixtape.test/s/1" });
    });

    it("tells backing out of the sheet apart from a failure", async () => {
        vi.stubGlobal("navigator", { share: vi.fn().mockRejectedValue(new DOMException("x", "AbortError")), canShare: () => true });
        await expect(useWebShare().share("https://mixtape.test/s/1")).resolves.toBe("cancelled");

        vi.stubGlobal("navigator", { share: vi.fn().mockRejectedValue(new DOMException("x", "NotAllowedError")), canShare: () => true });
        await expect(useWebShare().share("https://mixtape.test/s/1")).resolves.toBe("failed");
    });

    it("never calls a share sheet it did not find", async () => {
        vi.stubGlobal("navigator", {});

        await expect(useWebShare().share("https://mixtape.test/s/1")).resolves.toBe("failed");
    });
});
