import { beforeEach, describe, expect, it, vi } from "vitest";
import { resetInertia } from "Testing/inertia";
import { mountApp } from "Testing/mount";
import type { ScrobbleTokenRow as ScrobbleTokenRowData } from "Types/scrobbling";
import ScrobbleTokenRow from "./ScrobbleTokenRow.vue";

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/*
 * One connected device. The row is how a reader tells a working setup from a broken one, so what
 * is pinned is what it SAYS: "never reported" for a phone that never reached the server, the two
 * counts in words that agree with their number (one / many) in the reader's locale, and a revoke
 * button that names the device for a screen reader and hands the row to the page's dialog.
 */

/** A device row as the page receives it. */
const token = (overrides: Partial<ScrobbleTokenRowData> = {}): ScrobbleTokenRowData => ({
    id: "token-1",
    name: "Pixel 8",
    matched: 0,
    unmatched: 0,
    createdAt: "2026-12-01T10:00:00+00:00",
    lastUsedAt: null,
    ...overrides
});

/** Mount one row inside a list, as the page does. */
const row = (data: ScrobbleTokenRowData, lastUsed = "") => mountApp(ScrobbleTokenRow, { props: { token: data, lastUsed } });

describe("ScrobbleTokenRow", () => {
    beforeEach(() => {
        resetInertia();
    });

    it("says a device that never reached the server never reported", () => {
        expect(row(token()).text()).toContain("noch nie gemeldet");
    });

    it("says when a device last reported", () => {
        expect(row(token({ lastUsedAt: "2026-12-19T10:00:00+00:00" }), "19.12.2026, 11:00").text()).toContain(
            "zuletzt 19.12.2026, 11:00"
        );
    });

    it("counts what was kept and what was dropped, in the reader's locale", () => {
        const text = row(token({ matched: 1234, unmatched: 1 })).text();

        expect(text).toContain("1.234 gezählt");
        expect(text).toContain("1 nicht gezählt");
    });

    it("hands the device to the page's dialog, named for a screen reader", async () => {
        const wrapper = row(token());
        const button = wrapper.find("button.scrobbling__revoke");

        expect(button.attributes("aria-label")).toBe("Pixel 8 trennen");
        await button.trigger("click");
        expect(wrapper.emitted("revoke")?.[0]).toStrictEqual([token()]);
    });
});
