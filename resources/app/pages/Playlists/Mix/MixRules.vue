<script setup lang="ts">
/******************************************************************************
 * MixRules
 * A mix's rules in words, one line each, on the mix's own page — so a reader
 * looking at fifty songs can see why it is these fifty (docs/mixes.md).
 *
 * SENTENCES, NOT A FORM READ BACK. "You haven't played it in 90 days" says what
 * the rule does to a song; "Not played for: 90" makes the reader translate it.
 * Every line is about one song passing — the mix keeps a song that meets ALL of
 * them, which is what a list of conditions reads as anyway.
 *
 * The two list rules name their genres or artists as an EITHER-OF ("Metal or
 * Doom"), because that is what they do — a song has one genre. A year range that
 * is set at both ends reads as one line rather than two.
 *
 * An id a rescan removed has no name in `names`, and is left out: it matches
 * nothing, so it describes nothing. A list rule left with no names at all drops
 * its line for the same reason.
 *****************************************************************************/
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import type { MixRules } from "Types/mixes";
import { formatEitherOf } from "Utils/formatting";

const props = defineProps<{
    /** The rules exactly as stored — only the ones that are set. */
    rules: MixRules;
    /** The names behind the ids the two list rules store, keyed by id. */
    names: { genres: Record<string, string>; artists: Record<string, string> };
}>();

const { t, locale } = useI18n();

/** One line of the summary: the glyph it leads with and its sentence. */
type RuleLine = { key: string; icon: string; text: string };

/**
 * The names a list rule still resolves to, in the order the rule stores them.
 *
 * @param ids the rule's ids, or undefined when the rule is not set
 * @param known the id → name map the server sent for that kind
 */
const namesOf = (ids: string[] | undefined, known: Record<string, string>): string[] =>
    (ids ?? []).map(id => known[id]).filter((name): name is string => name !== undefined);

/**
 * Every line, in the order the form asks the questions — what kind of music first, then when it
 * was made, then how the owner feels about it and how recently they heard it.
 */
const lines = computed<RuleLine[]>(() => {
    const rules = props.rules;
    const out: RuleLine[] = [];
    const genres = namesOf(rules.genres, props.names.genres);
    const artists = namesOf(rules.artists, props.names.artists);

    if (genres.length) {
        out.push({
            key: "genres",
            icon: "genre",
            text: t("mixes.rules.genres", { names: formatEitherOf(genres, locale.value) }, genres.length)
        });
    }
    if (artists.length) {
        out.push({
            key: "artists",
            icon: "artist",
            text: t("mixes.rules.artists", { names: formatEitherOf(artists, locale.value) }, artists.length)
        });
    }
    if (rules.yearFrom !== undefined && rules.yearTo !== undefined) {
        out.push({
            key: "years",
            icon: "calendar",
            text: t("mixes.rules.years", { from: rules.yearFrom, to: rules.yearTo })
        });
    } else if (rules.yearFrom !== undefined) {
        out.push({ key: "yearFrom", icon: "calendar", text: t("mixes.rules.yearFrom", { year: rules.yearFrom }) });
    } else if (rules.yearTo !== undefined) {
        out.push({ key: "yearTo", icon: "calendar", text: t("mixes.rules.yearTo", { year: rules.yearTo }) });
    }
    if (rules.minStars !== undefined) {
        out.push({
            key: "minStars",
            icon: "star",
            text: t("mixes.rules.minStars", { n: rules.minStars }, rules.minStars)
        });
    }
    if (rules.minPlays !== undefined) {
        out.push({
            key: "minPlays",
            icon: "plays",
            text: t("mixes.rules.minPlays", { n: rules.minPlays }, rules.minPlays)
        });
    }
    if (rules.notPlayedDays !== undefined) {
        out.push({
            key: "notPlayedDays",
            icon: "recent",
            text: t("mixes.rules.notPlayedDays", { n: rules.notPlayedDays }, rules.notPlayedDays)
        });
    }
    if (rules.addedDays !== undefined) {
        out.push({
            key: "addedDays",
            icon: "refresh",
            text: t("mixes.rules.addedDays", { n: rules.addedDays }, rules.addedDays)
        });
    }

    return out;
});
</script>

<template>
    <section class="mix-rules" aria-labelledby="mix-rules">
        <headline :size="3" anchor-id="mix-rules">
            <icon name="mix" />
            {{ t("mixes.rules.headline") }}
        </headline>
        <ul v-if="lines.length" class="mix-rules__list" :aria-label="t('mixes.rules.label')">
            <li v-for="line in lines" :key="line.key" class="mix-rules__line">
                <icon :name="line.icon" :size="1" />
                <span>{{ line.text }}</span>
            </li>
        </ul>
        <p v-else>{{ t("mixes.rules.none") }}</p>
    </section>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/sizes" as s;

/* A plain list of sentences, each led by its glyph — the marker and the UA indent go. */
.mix-rules__list {
    display: flex;
    flex-direction: column;

    padding: 0;
    margin: 0;
    gap: map.get(s.$c-mix-rules, "row-gap");

    list-style: none;
}

.mix-rules__line {
    display: flex;
    align-items: center;

    gap: map.get(s.$c-mix-rules, "icon-gap");
}
</style>
