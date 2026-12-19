import type * as SimpleWebAuthn from "@simplewebauthn/browser";
import { flushPromises } from "@vue/test-utils";
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { setupI18n } from "@/i18n";
import de from "@/lang/de.json";
import { resetToastsForTests } from "Composables/useToast";
import { resetInertia, setPage } from "Testing/inertia";
import { mountApp, translate } from "Testing/mount";
import type { Passkey } from "Types/passkeys";
import DashboardPasskeys from "./DashboardPasskeys.vue";

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/*
 * The section's own behaviour, as opposed to its requests (usePasskeyManagement.test.ts):
 *
 * - the challenge is fetched on MOUNT, so "add" reaches the browser's dialog with nothing
 *   awaited (Safari's gesture rule — usePasskeyManagement);
 * - the password prompt is a DETOUR — it opens only when the server answered 423, and
 *   confirming runs the very action that was refused, without a second press of "add";
 * - a browser that cannot make a passkey gets a sentence instead of a button that cannot work,
 *   but still its list, because a passkey made elsewhere can be renamed or removed from here;
 * - removing asks first, and the question names the passkey and says the password still works.
 *
 * The real modal, its focus and the browser's own passkey dialog belong to Playwright.
 */

const webauthn = vi.hoisted(() => ({
    browserSupportsWebAuthn: vi.fn(() => true),
    startRegistration: vi.fn(),
    sendSignal: vi.fn(() => Promise.resolve())
}));

vi.mock("@simplewebauthn/browser", async importOriginal => ({
    ...(await importOriginal<typeof SimpleWebAuthn>()),
    browserSupportsWebAuthn: webauthn.browserSupportsWebAuthn,
    startRegistration: webauthn.startRegistration,
    sendSignal: webauthn.sendSignal
}));

/** A passkey row as the dashboard receives it. */
const laptop: Passkey = {
    id: "p1",
    name: "Apple Passwords",
    credentialId: "cred-1",
    createdAt: "2026-12-19T10:00:00+00:00",
    lastUsedAt: null
};

/** Responses served in order, per `METHOD url`. */
let answers: Record<string, (() => Response)[]>;

const fetchMock = vi.fn(async (url: string, init: RequestInit) => {
    const queue = answers[`${init.method ?? "GET"} ${url}`];
    const answer = queue?.shift();
    if (!answer) throw new Error(`unexpected request ${init.method} ${url}`);
    return answer();
});

/** The requests made so far, as `METHOD url`. */
const requests = (): string[] => fetchMock.mock.calls.map(([url, init]) => `${init.method ?? "GET"} ${url}`);

/** Mount the section with the given passkeys. */
const section = (passkeys: Passkey[] = []) => {
    setPage({
        props: {
            csrfToken: "token",
            twoFactorEnabled: false,
            passkeys,
            passkeyAccount: { rpId: "mixtape.test", userId: "dXNlcg", name: "Ada", displayName: "Ada" },
            passwordConfirmSeconds: 10800
        }
    });

    return mountApp(DashboardPasskeys, { attachTo: document.body });
};

/** The add button, found by its label. */
const addButton = (wrapper: ReturnType<typeof section>) =>
    wrapper.findAll("button").find(button => button.text().includes(translate("dashboard.passkeys.add")));

describe("DashboardPasskeys", () => {
    beforeAll(() => {
        setupI18n({ legacy: false, locale: "de", messages: { de } });
    });

    beforeEach(() => {
        resetInertia();
        resetToastsForTests();
        document.body.innerHTML = "";
        vi.stubGlobal("fetch", fetchMock);
        fetchMock.mockClear();
        webauthn.browserSupportsWebAuthn.mockReturnValue(true);
        webauthn.startRegistration.mockReset().mockResolvedValue({ id: "new", rawId: "new", type: "public-key", response: {} });
        answers = {};
    });

    afterEach(() => {
        document.body.innerHTML = "";
    });

    it("lists the reader's passkeys, saying when each was last used — never, too", () => {
        const wrapper = section([laptop]);

        const row = wrapper.find(".passkeys__row");
        expect(row.text()).toContain("Apple Passwords");
        expect(row.text()).toContain(translate("dashboard.passkeys.lastUsed").replace("{date}", translate("dashboard.passkeys.neverUsed")));
    });

    it("fetches the challenge on mount, so the press goes straight to the browser's dialog", async () => {
        answers = {
            "GET /user/passkeys/options": [() => new Response(JSON.stringify({ options: { challenge: "c1" } }))]
        };
        const wrapper = section();
        await flushPromises();
        expect(requests()).toStrictEqual(["GET /user/passkeys/options"]);

        // Not awaited: the dialog must be asked for inside the click's own dispatch.
        void addButton(wrapper)!.trigger("click");

        expect(webauthn.startRegistration).toHaveBeenCalledWith({ optionsJSON: { challenge: "c1" } });
    });

    it("asks for the password only after the server did, then runs the same add", async () => {
        answers = {
            "GET /user/passkeys/options": [
                () => new Response("{}", { status: 423 }),
                () => new Response(JSON.stringify({ options: { challenge: "c1" } })),
                () => new Response(JSON.stringify({ options: { challenge: "c2" } }))
            ],
            "POST /confirm-password": [() => new Response(null, { status: 201 })],
            "POST /user/passkeys": [() => new Response(JSON.stringify({ id: "p-new", name: "Passkey" }), { status: 201 })]
        };
        const wrapper = section();
        await flushPromises();
        expect(document.querySelector("#passkey-password")).toBeNull();

        await addButton(wrapper)!.trigger("click");
        await flushPromises();

        // The detour: the prompt is up — straight from the mount's 423, with no request of its
        // own — and nothing has asked the browser for a passkey yet.
        const field = document.querySelector("#passkey-password") as HTMLInputElement;
        expect(field).not.toBeNull();
        expect(requests()).toStrictEqual(["GET /user/passkeys/options"]);
        expect(webauthn.startRegistration).not.toHaveBeenCalled();
        // …and it says for how long it will not ask again — the server's setting, in words.
        expect(document.body.textContent).toContain(
            translate("dashboard.passkeys.passwordModal.intro").replace("{duration}", "3 Stunden")
        );

        field.value = "passwort";
        field.dispatchEvent(new Event("input"));
        (document.querySelector("#passkey-password-form") as HTMLFormElement).dispatchEvent(
            new Event("submit", { cancelable: true })
        );
        await flushPromises();

        expect(requests()).toStrictEqual([
            "GET /user/passkeys/options",
            "POST /confirm-password",
            "GET /user/passkeys/options",
            "POST /user/passkeys",
            // The next press's challenge, ready before it.
            "GET /user/passkeys/options"
        ]);
        expect(webauthn.startRegistration).toHaveBeenCalledExactlyOnceWith({ optionsJSON: { challenge: "c1" } });
        expect(document.querySelector("#passkey-password")).toBeNull();
    });

    it("keeps the prompt open with the server's message when the password is wrong", async () => {
        answers = {
            "GET /user/passkeys/options": [() => new Response("{}", { status: 423 })],
            "POST /confirm-password": [
                () => new Response(JSON.stringify({ errors: { password: ["Falsches Passwort."] } }), { status: 422 })
            ]
        };
        const wrapper = section();
        await flushPromises();
        await addButton(wrapper)!.trigger("click");
        await flushPromises();

        const field = document.querySelector("#passkey-password") as HTMLInputElement;
        field.value = "falsch";
        field.dispatchEvent(new Event("input"));
        (document.querySelector("#passkey-password-form") as HTMLFormElement).dispatchEvent(
            new Event("submit", { cancelable: true })
        );
        await flushPromises();

        expect(document.querySelector("#passkey-password")).not.toBeNull();
        expect(document.body.textContent).toContain("Falsches Passwort.");
        expect(webauthn.startRegistration).not.toHaveBeenCalled();
    });

    it("asks before removing, naming the passkey and saying the password still works", async () => {
        answers = {
            "GET /user/passkeys/options": [() => new Response(JSON.stringify({ options: { challenge: "c1" } }))]
        };
        const wrapper = section([laptop]);
        await flushPromises();

        await wrapper.find(`[aria-label="${translate("dashboard.passkeys.removeLabel").replace("{name}", "Apple Passwords")}"]`).trigger("click");

        expect(document.body.textContent).toContain(
            translate("dashboard.passkeys.deleteModal.intro").replace("{name}", "Apple Passwords")
        );
        // Only the mount's challenge — asking sends nothing.
        expect(requests()).toStrictEqual(["GET /user/passkeys/options"]);
    });

    it("offers a sentence instead of the button where the browser cannot make a passkey", async () => {
        webauthn.browserSupportsWebAuthn.mockReturnValue(false);
        const wrapper = section([laptop]);
        await flushPromises();

        expect(addButton(wrapper)).toBeUndefined();
        // …and fetches no challenge it could never use.
        expect(fetchMock).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain(translate("dashboard.passkeys.unsupported"));
        // …and the list, because a passkey made elsewhere can still be renamed or removed here.
        expect(wrapper.find(".passkeys__row").exists()).toBe(true);
    });

    describe("the Chrome note for Android", () => {
        /** A phone's Chrome, and a desktop's, as `navigator.userAgent` reports them. */
        const ANDROID = "Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36";
        const MAC = "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36";

        /** Pretend the page runs in the given browser. */
        const runningIn = (userAgent: string) => vi.spyOn(navigator, "userAgent", "get").mockReturnValue(userAgent);

        afterEach(() => {
            vi.restoreAllMocks();
        });

        it("names Chrome's setting on Android, where it decides whether the password manager is asked", async () => {
            runningIn(ANDROID);
            answers["GET /user/passkeys/options"] = [() => Response.json({ challenge: "c" })];
            const wrapper = section();
            await flushPromises();

            expect(wrapper.text()).toContain(translate("dashboard.passkeys.android"));
        });

        it("says nothing about it on a desktop", async () => {
            runningIn(MAC);
            answers["GET /user/passkeys/options"] = [() => Response.json({ challenge: "c" })];
            const wrapper = section();
            await flushPromises();

            expect(wrapper.text()).not.toContain(translate("dashboard.passkeys.android"));
        });

        it("says nothing about it where the browser cannot make a passkey at all", async () => {
            runningIn(ANDROID);
            webauthn.browserSupportsWebAuthn.mockReturnValue(false);
            const wrapper = section();
            await flushPromises();

            expect(wrapper.text()).not.toContain(translate("dashboard.passkeys.android"));
            expect(wrapper.text()).toContain(translate("dashboard.passkeys.unsupported"));
        });
    });
});
