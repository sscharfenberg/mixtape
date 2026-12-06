import { beforeEach, describe, expect, it, vi } from "vitest";
import { resetInertia, router } from "Testing/inertia";
import { mountApp } from "Testing/mount";
import ExportPresetPage from "./ExportPresetPage.vue";

vi.mock("@inertiajs/vue3", () => import("Testing/inertia"));

/*
 * The preset form's REMEMBERED state, which is the one thing about it the server cannot see.
 *
 * The fields are kept in the history entry (`useRemember`), and an entry keeps the shape the
 * form had when it was written. One written by a form with fewer fields comes back without
 * the others, and `<Form>` serialises the DOM — so a field restored as `undefined` would render
 * empty and post '' over the stored value. What the reader typed must win, and a field the
 * entry never held must take its seeded value. The rules the save is checked against, and the
 * props the page arrives with, are pinned by tests/Feature/Dashboard/ExportPresets/.
 */

/** The preset as the edit route sends it. */
const preset = {
    id: "preset-phone",
    name: "Phone",
    format: "extended" as const,
    encoding: "UTF-8" as const,
    pathPrefix: "/storage/emulated/0/Music",
    audiobookPathPrefix: "/storage/emulated/0/Audiobooks"
};

/** Mount the page over the preset, or in create mode with `null`. */
const page = (subject: typeof preset | null = preset) =>
    mountApp(ExportPresetPage, {
        props: {
            preset: subject,
            fallbackPrefix: "/Volumes/media/music",
            fallbackAudiobookPrefix: "/Volumes/media/audiobooks"
        }
    });

/** An input's current value, found by its id. */
const value = (wrapper: ReturnType<typeof page>, id: string): string =>
    (wrapper.find(`#${id}`).element as HTMLInputElement).value;

describe("ExportPresetPage", () => {
    beforeEach(() => {
        resetInertia();
    });

    it("seeds every field from the preset when nothing is remembered", () => {
        const wrapper = page();

        expect(value(wrapper, "name")).toBe("Phone");
        expect(value(wrapper, "path_prefix")).toBe("/storage/emulated/0/Music");
        expect(value(wrapper, "audiobook_path_prefix")).toBe("/storage/emulated/0/Audiobooks");
    });

    it("keeps what was typed, and seeds a field the remembered entry never held", () => {
        router.remember(
            { name: "Phone (typed)", format: "extended", encoding: "UTF-8", pathPrefix: "/sdcard/Music" },
            "export-preset-preset-phone"
        );
        const wrapper = page();

        expect(value(wrapper, "name")).toBe("Phone (typed)");
        expect(value(wrapper, "path_prefix")).toBe("/sdcard/Music");
        expect(value(wrapper, "audiobook_path_prefix")).toBe("/storage/emulated/0/Audiobooks");
    });

    it("seeds the missing field from the configured default on the create form", () => {
        router.remember({ name: "Car", format: "simple", encoding: "UTF-8", pathPrefix: "" }, "export-preset-create");
        const wrapper = page(null);

        expect(value(wrapper, "name")).toBe("Car");
        // An empty prefix the reader chose is a value, not a gap, and is kept.
        expect(value(wrapper, "path_prefix")).toBe("");
        expect(value(wrapper, "audiobook_path_prefix")).toBe("/Volumes/media/audiobooks");
    });
});
