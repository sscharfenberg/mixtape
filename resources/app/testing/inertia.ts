/******************************************************************************
 * A stand-in for @inertiajs/vue3, for unit tests.
 *
 * Why a whole fake module rather than a provider: Inertia's `usePage()` reads a
 * MODULE-LEVEL page ref owned by the router (see @inertiajs/vue3 dist — `usePage`
 * closes over `page`, it does not `inject`). Nothing is passed through the
 * component tree, so there is no plugin or provide/inject seam a test could use to
 * hand a component its props. Mocking the module is the only honest way in.
 *
 * Use it from a test file with:
 *
 * ```ts
 * vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));
 * ```
 *
 * The exports below mirror everything the app actually imports from the real
 * package — Link, Head, usePage, router, Form, useRemember, useHttp and setLayoutProps
 * (verified by grepping resources/app). Anything else a component reaches for will fail loudly as an
 * undefined import rather than silently rendering nothing, which is the intent:
 * a new Inertia dependency should force a decision here.
 *****************************************************************************/
import { defineComponent, h, reactive, ref, watch } from "vue";
import type { PropType, Ref } from "vue";

/** One recorded router call, so a test can assert what a click actually asked for. */
export type RouterCall = {
    /** Router method invoked, e.g. "visit" or "reload". */
    method: string;
    /** First argument — the URL for visit/get/post, or the options object for reload. */
    url?: string;
    /**
     * The BODY, for the verbs that carry one. Recorded because some calls are only
     * meaningful together with what they sent: "add to playlist" posts either a subject or a
     * list of track ids to the same URL, so the URL alone does not say what happened.
     */
    data?: unknown;
    /** The options bag, when one was passed. */
    options?: Record<string, unknown>;
};

/** Inertia event name the app subscribes to via `router.on(...)`. */
export type RouterEvent = "start" | "finish" | "navigate" | "success" | "error";

/** The page object `usePage()` resolves to. Reactive, so watchers in components fire on change. */
const page = reactive<{ props: Record<string, unknown>; url: string; component: string }>({
    props: {},
    url: "/",
    component: ""
});

/** Every router call made since the last reset, oldest first. */
export const routerCalls: RouterCall[] = [];

/**
 * The layout-prop store, standing in for the one inside @inertiajs/vue3. Merges
 * on write and is emptied by {@link resetInertia}, which is where the real
 * package's reset happens too (inside `swapComponent`, i.e. between pages).
 * Reactive so a component holding it re-renders, and readable so a test can
 * assert what a page published — useBreadcrumbs writes the trail through here.
 */
const layoutProps = reactive<Record<string, unknown>>({});

/** Live `router.on` subscribers, keyed by event — driven by {@link emitRouterEvent}. */
const listeners = new Map<RouterEvent, Set<(payload?: unknown) => void>>();

/**
 * Point `usePage()` at a page object. Call it in `beforeEach` before mounting
 * anything that reads page props (csrfToken, auth, flash, locale...).
 *
 * Merges into the existing props rather than replacing the object identity, so a
 * component already holding the reactive page sees the update.
 */
export const setPage = (next: { props?: Record<string, unknown>; url?: string; component?: string }): void => {
    if (next.props) Object.assign(page.props, next.props);
    if (next.url !== undefined) page.url = next.url;
    if (next.component !== undefined) page.component = next.component;
};

/**
 * Clear page props, recorded calls and subscribers. Because this module is a
 * singleton shared by every test in a file, skipping this leaks one test's state
 * into the next — call it from `beforeEach`.
 */
export const resetInertia = (): void => {
    for (const key of Object.keys(page.props)) delete page.props[key];
    for (const key of Object.keys(layoutProps)) delete layoutProps[key];
    page.url = "/";
    page.component = "";
    routerCalls.length = 0;
    httpCalls.length = 0;
    listeners.clear();
    remembered.clear();
};

/** One request a `useHttp` form sent, held open until a test settles it. */
export type HttpCall = {
    /** The verb, lower-case — "put", "delete", … */
    method: string;
    /** Where it was sent. */
    url: string;
    /** The form's data at the moment it was sent — what the real one would have serialised. */
    data: Record<string, unknown>;
    /**
     * Answer it, as a 2xx with this JSON would. Pass `undefined` to play a 422: the real `useHttp`
     * fills the form's errors and RESOLVES with nothing rather than throwing.
     */
    resolve: (answer: unknown) => void;
    /** Fail it — pass `{ response: { status } }` to play an HttpResponseError. */
    reject: (error: unknown) => void;
};

/** Every `useHttp` request since the last reset, oldest first. */
export const httpCalls: HttpCall[] = [];

/**
 * `useHttp()` — a form object holding the data's fields, whose verbs record a request and return
 * a promise that stays OPEN until the test settles it through {@link httpCalls}.
 *
 * Open by default, because the order answers arrive in is usually what a test is about (a slow
 * answer to an old write must not paint over a newer one), and only the test knows that order.
 * A component that merely mounts one, without its test caring, sends nothing and waits on nothing.
 */
export const useHttp = <T extends Record<string, unknown>>(data: T) => {
    const form = reactive({ ...data, processing: false }) as T & { processing: boolean } & Record<string, unknown>;
    /** A verb: record the request with the form's data as it stands, and hand back an open promise. */
    const send =
        (method: string) =>
        (url: string): Promise<unknown> =>
            new Promise((resolve, reject) => {
                const snapshot = Object.fromEntries(Object.keys(data).map(key => [key, form[key]]));
                httpCalls.push({ method, url, data: snapshot, resolve, reject });
            });

    return Object.assign(form, {
        get: send("get"),
        post: send("post"),
        put: send("put"),
        patch: send("patch"),
        delete: send("delete")
    });
};

/**
 * What `useRemember` has stored, so the mock can hand it back the way the real one does.
 *
 * The real thing keeps this on the history entry (`router.remember` → `replaceState`, read back
 * by `router.restore`). A Map is faithful enough for a component test, and it is what lets a page
 * that remembers its form state — PlaylistMetadataPage does, and the comment there says why —
 * mount at all under this mock.
 */
const remembered = new Map<string, unknown>();

/**
 * Stand on a NEW history entry, as a forward visit does: the real store is per entry, so what an
 * earlier entry remembered is not there to restore. The single Map above cannot tell entries
 * apart, so a test that visits forward says so with this.
 */
export const enterNewHistoryEntry = (): void => remembered.clear();

/**
 * `useRemember()` — a ref that survives being re-created, keyed as the real one is.
 *
 * Restores from the store when the key is known, seeds from `initial` otherwise, and writes every
 * change back. So a test may unmount and remount a page and see what was typed, which is the whole
 * behaviour the page is asking for.
 */
export const useRemember = <T>(initial: T, key: string): Ref<T> => {
    const state = ref((remembered.has(key) ? remembered.get(key) : initial) as T) as Ref<T>;

    watch(state, value => remembered.set(key, value), { deep: true });

    return state;
};

/** `setLayoutProps()` — merges into the store, exactly as the real one does. */
export const setLayoutProps = (props: Record<string, unknown>): void => {
    Object.assign(layoutProps, props);
};

/** Read what the page under test published to its layout — the assertion side of setLayoutProps. */
export const getLayoutProps = (): Record<string, unknown> => layoutProps;

/**
 * Fire an Inertia router event at everything currently subscribed, so a test can
 * simulate a navigation without a network. useTabParam re-reads the URL on
 * "navigate"; DataTable raises its overlay on "start".
 */
export const emitRouterEvent = (event: RouterEvent, payload?: unknown): void => {
    listeners.get(event)?.forEach(handler => handler(payload));
};

/**
 * How many handlers are currently subscribed to `event`.
 *
 * `router.on` registers on the global router, which outlives any component, so a subscription
 * a component forgets to drop on unmount is a leak that nothing else in a test can see — the
 * handler keeps running against dead state and the only symptom is a growing count.
 */
export const routerListenerCount = (event: RouterEvent): number => listeners.get(event)?.size ?? 0;

/**
 * Record a router call and hand back a resolved promise, matching the real API's shape.
 *
 * `data` is left OFF the record when the call carried none, rather than stored as undefined:
 * several specs compare a recorded call with `toStrictEqual`, which counts an undefined key as
 * a difference — so an always-present field would fail every one of them for a body that was
 * never sent.
 */
const record = (method: string, url?: string, options?: Record<string, unknown>, data?: unknown): void => {
    routerCalls.push(data === undefined ? { method, url, options } : { method, url, data, options });
};

/** The mock router. `on()` returns its own unsubscribe, as the real one does. */
export const router = {
    visit: (url: string, options?: Record<string, unknown>) => record("visit", url, options),
    get: (url: string, data?: unknown, options?: Record<string, unknown>) => record("get", url, options, data),
    post: (url: string, data?: unknown, options?: Record<string, unknown>) => record("post", url, options, data),
    put: (url: string, data?: unknown, options?: Record<string, unknown>) => record("put", url, options, data),
    patch: (url: string, data?: unknown, options?: Record<string, unknown>) => record("patch", url, options, data),
    delete: (url: string, options?: Record<string, unknown>) => record("delete", url, options),
    reload: (options?: Record<string, unknown>) => record("reload", undefined, options),
    prefetch: (url: string, options?: Record<string, unknown>) => record("prefetch", url, options),
    /** Store `data` under `key` in the history entry — the same store {@link useRemember} reads. */
    remember: (data: unknown, key: string): void => {
        remembered.set(key, data);
    },
    /** What was remembered under `key`, or undefined — as the real one answers for a fresh entry. */
    restore: (key: string): unknown => remembered.get(key),
    on: (event: RouterEvent, handler: (payload?: unknown) => void): (() => void) => {
        if (!listeners.has(event)) listeners.set(event, new Set());
        listeners.get(event)!.add(handler);

        return () => listeners.get(event)?.delete(handler);
    }
};

/** `usePage()` — returns the shared reactive page object, exactly as the real one does. */
export const usePage = () => page;

/**
 * `<Link>` as a plain anchor. Rendering a real <a href> (rather than a bare stub)
 * is deliberate: it keeps `getByRole("link", { name })` working in tests, and it
 * keeps rowNavigation's "a click that landed on a link is not row navigation"
 * rule honest — a stub with no anchor would let that guard pass vacuously.
 */
export const Link = defineComponent({
    // The EXPORT has to be called Link (that is what components import); the internal
    // name is only debug metadata, so it avoids the reserved HTML element name.
    name: "InertiaLink",
    props: {
        href: { type: String, default: "" },
        method: { type: String, default: "get" },
        as: { type: String, default: "a" },
        // Declared purely to absorb it: the real Link consumes `prefetch` as a
        // prop, so leaving it undeclared here would spread it onto the <a> as a
        // stray attribute and make it visible to DOM assertions.
        prefetch: { type: [Boolean, String, Array], default: false }
    },
    setup: (props, { slots, attrs }) => () => h(props.as, { ...attrs, href: props.href }, slots.default?.()),
    inheritAttrs: false
});

/**
 * `<Head>` renders nothing. The real one teleports into document.head; a test that
 * cares about the title should assert the prop passed to the page, not the DOM.
 */
export const Head = defineComponent({
    name: "InertiaHead",
    props: { title: { type: String, default: "" } },
    setup: () => () => null
});

/**
 * `<Form>` renders a real <form> and exposes the slot props the pages destructure
 * (`{ errors, valid, invalid, validating, validate, processing }` — see
 * DashboardProfile). Submitting records a router call so a test can assert the
 * action/method without a network round-trip.
 */
export const Form = defineComponent({
    name: "InertiaForm",
    props: {
        action: { type: String, default: "" },
        method: { type: String, default: "post" },
        // Errors a test wants the form to render, keyed by field name.
        errors: { type: Object as PropType<Record<string, string>>, default: () => ({}) }
    },
    setup(props, { slots, attrs }) {
        const onSubmit = (event: Event): void => {
            event.preventDefault();
            record(props.method, props.action);
        };

        return () =>
            h("form", { ...attrs, onSubmit }, [
                slots.default?.({
                    errors: props.errors,
                    valid: (field: string) => !props.errors[field],
                    invalid: (field: string) => Boolean(props.errors[field]),
                    validating: false,
                    validate: () => {},
                    processing: false
                })
            ]);
    },
    inheritAttrs: false
});

/** Not used by tests, but imported by main.ts — present so the mock module stays a drop-in. */
export const createInertiaApp = (): void => {};
