import { describe, expect, it } from "vitest";
import { mountApp } from "Testing/mount";
import type { TestLocale } from "Testing/mount";
import type { MixRules as MixRuleSet } from "Types/mixes";
import MixRules from "./MixRules.vue";

/*
 * A mix's rules in words, on its own page.
 *
 * WHAT IS WORTH TESTING HERE is the sentence-building, which PHP never sees: the server sends the
 * rules raw and the names behind their ids (pinned in tests/Feature/Mixes/MixPagesTest.php), and
 * everything a reader actually reads is composed here — the either-of list in the reader's
 * language, the plural, the one line a closed year range collapses to, and the lines that vanish
 * because an id no longer names anything.
 *
 * The wording is asserted as LITERALS rather than through `translate()`, because the wording is
 * the point: a catalog entry that said "Genres: Metal and Doom" would be a wrong sentence about
 * what the rule does, and a lookup-driven assertion would pass it.
 */

/** Genre and artist names the server would send beside the rules. */
const names = {
    genres: { g1: "Metal", g2: "Doom", g3: "Sludge" },
    artists: { a1: "Sleep" }
};

/** Mount the summary over a rule set and read each line's sentence, in order. */
const linesOf = (rules: MixRuleSet, locale: TestLocale = "en"): string[] =>
    mountApp(MixRules, { props: { rules, names }, locale })
        .findAll(".mix-rules__line")
        .map(line => line.text());

describe("MixRules", () => {
    it("names a list rule's genres as an either-of, in the reader's language", () => {
        // A song has ONE genre, so the rule is a disjunction — "Metal and Doom" would describe a
        // rule that can match nothing.
        expect(linesOf({ genres: ["g1", "g2", "g3"] })).toEqual(["Genres: Metal, Doom, or Sludge"]);
        expect(linesOf({ genres: ["g1", "g2", "g3"] }, "de")).toEqual(["Genres: Metal, Doom oder Sludge"]);
    });

    it("uses the singular for a single name", () => {
        expect(linesOf({ genres: ["g1"], artists: ["a1"] })).toEqual(["Genre: Metal", "Artist: Sleep"]);
    });

    it("reads a year range set at both ends as one line", () => {
        expect(linesOf({ yearFrom: 1990, yearTo: 1999 })).toEqual(["From records of 1990 to 1999"]);
        expect(linesOf({ yearFrom: 1990 })).toEqual(["From records of 1990 or later"]);
        expect(linesOf({ yearTo: 1999 })).toEqual(["From records of 1999 or earlier"]);
    });

    it("counts the numeric rules in words that agree with the number", () => {
        expect(linesOf({ minStars: 1, minPlays: 1, notPlayedDays: 1, addedDays: 1 })).toEqual([
            "You gave it at least one star",
            "You played it at least once",
            "You haven't played it for a day",
            "Added in the last day"
        ]);
        expect(linesOf({ minStars: 4, minPlays: 3, notPlayedDays: 90, addedDays: 30 })).toEqual([
            "You gave it at least 4 stars",
            "You played it at least 3 times",
            "You haven't played it in 90 days",
            "Added in the last 30 days"
        ]);
    });

    it("keeps the form's order whatever order the rules arrive in", () => {
        // The stored JSON has no meaningful key order; the page reads top to bottom like the form.
        const lines = linesOf({ addedDays: 7, minStars: 3, yearFrom: 2000, artists: ["a1"], genres: ["g1"] });

        expect(lines).toEqual([
            "Genre: Metal",
            "Artist: Sleep",
            "From records of 2000 or later",
            "You gave it at least 3 stars",
            "Added in the last 7 days"
        ]);
    });

    it("leaves out an id that no longer names anything, and the whole line once none do", () => {
        /*
         * A rescan can remove a genre a mix still stores. It matches nothing, so naming it would
         * describe a rule that is not doing anything — and its raw uuid is not a name at all.
         */
        expect(linesOf({ genres: ["g1", "gone"] })).toEqual(["Genre: Metal"]);
        expect(linesOf({ genres: ["gone"], minPlays: 2 })).toEqual(["You played it at least 2 times"]);
    });

    it("says the mix draws from the whole library when no rule is set", () => {
        const wrapper = mountApp(MixRules, { props: { rules: {}, names }, locale: "en" });

        expect(wrapper.find(".mix-rules__list").exists()).toBe(false);
        expect(wrapper.text()).toContain("No rules — the whole music library.");
    });
});
