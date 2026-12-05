<script setup lang="ts">
/******************************************************************************
 * MixMetadataPage
 * A mix's form — name, blurb, rules, order and size — in both directions:
 * `/mixes/create` posts to `POST /mixes`, `/mixes/{id}/edit` PUTs to
 * `/mixes/{id}`. One page for both, PlaylistMetadataPage's shape and reasoning:
 * `mix` being null is the only thing that says which it is.
 *
 * THREE GROUPS, in the order a person decides them: what the mix is called, which
 * songs belong in it, and how many of those it keeps in what order. Every rule is
 * optional, and the intro says so — a mix with no rules draws from the whole
 * library, which is a real mix ("fifty songs at random"), not a mistake.
 *
 * THE FORM SERIALISES THE DOM (Inertia's <Form>), so every value is a real form
 * control or a hidden input standing in for one: the two pickers post one hidden
 * input per chosen id, the stars and the order are native radio groups. A blank
 * number posts "", which the server reads as "no such rule".
 *
 * REMEMBERED (useRemember), for the reason PlaylistMetadataPage documents at
 * length: the page can be re-created under the reader by a late response, and a
 * form that seeds itself from its props would then submit what the server sent
 * rather than what was typed. Keyed per mix, so two forms never share a draft.
 *
 * Fields validate as they are left, through Precognition (both routes carry
 * HandlePrecognitiveRequests) — most usefully the name, which must be unique among
 * the reader's mixes, and the year range, which must run forwards.
 *****************************************************************************/
import { Form, Head, Link, useRemember } from "@inertiajs/vue3";
import { computed, reactive } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import FormInput from "Components/Form/FormInput.vue";
import FormLegend from "Components/Form/FormLegend.vue";
import FormRow from "Components/Form/FormRow.vue";
import FormTextarea from "Components/Form/FormTextarea.vue";
import RadioButtonGroup from "Components/Form/Radio/RadioButtonGroup.vue";
import Container from "Components/UI/Container.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs";
import type { MixChoice, MixRules, MixSort } from "Types/mixes";
import MixPicker from "./MixPicker.vue";

const props = defineProps<{
    /** The mix being edited, or null when creating one. Its lists hold only ids that still exist. */
    mix: { id: string; name: string; description: string | null; rules: MixRules; sort: MixSort; size: number } | null;
    /** Every genre, by name, for the genre picker. */
    genres: MixChoice[];
    /** Every artist, by name, for the artist picker. */
    artists: MixChoice[];
    /** The orders a mix may keep its songs in, in the order to offer them (App\Enums\MixSort). */
    sorts: MixSort[];
    /** The most songs a mix may hold. */
    maxSize: number;
    /** What a new mix's size starts at. */
    defaultSize: number;
    /** The most genres or artists one rule may name. */
    maxList: number;
}>();

const { t } = useI18n();

/** Which direction the form runs in. Everything that differs reads this and nothing else. */
const isEdit = computed<boolean>(() => props.mix !== null);

/** The page's heading — also the document title and the last breadcrumb. */
const formHeadline = computed<string>(() =>
    isEdit.value ? t("mixes.form.editHeadline") : t("mixes.form.createHeadline")
);

/** The submit button's words, at rest and mid-flight. */
const submitLabel = computed<string>(() => (isEdit.value ? t("mixes.form.editSubmit") : t("mixes.form.createSubmit")));
const submittingLabel = computed<string>(() =>
    isEdit.value ? t("mixes.form.editSubmitting") : t("mixes.form.createSubmitting")
);

/** Where the form goes, and how — a PUT for the edit, so a retried save is harmless. */
const action = computed<string>(() => (isEdit.value ? `/mixes/${props.mix!.id}` : "/mixes"));
const method = computed<"post" | "put">(() => (isEdit.value ? "put" : "post"));

/** Where "cancel" leads: back to the mix being edited, or to the listing a new one starts from. */
const cancelHref = computed<string>(() => (isEdit.value ? `/mixes/${props.mix!.id}` : "/playlists"));

const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([
    { labelKey: "header.siteMenu.playlists", href: "/playlists", icon: "playlist" },
    ...(props.mix ? [{ label: props.mix.name, href: `/mixes/${props.mix.id}`, icon: "mix" }] : []),
    { label: formHeadline.value, icon: isEdit.value ? "settings" : "mix" }
]);

/** A stored number as the text a number field holds, or "" for a rule that is not set. */
const asText = (value: number | undefined): string => (value === undefined ? "" : String(value));

/** Every field the form holds, as text where an <input> holds text. */
type MixFields = {
    name: string;
    description: string;
    genres: string[];
    artists: string[];
    yearFrom: string;
    yearTo: string;
    minStars: string;
    minPlays: string;
    notPlayedDays: string;
    addedDays: string;
    sort: MixSort;
    size: string;
};

/*
 * Every field, seeded once from the prop and remembered from then on — see the banner. Numbers
 * are held as text, because that is what an <input> holds and what "not set" (empty) looks like.
 *
 * Handed over as a `reactive`, which useRemember keeps reactive (a plain object would come back
 * as a ref) — so the script reads `fields.sort` as the template does. The cast names what the
 * union return type cannot: it is the reactive branch.
 */
const fields = useRemember(
    reactive<MixFields>({
        name: props.mix?.name ?? "",
        description: props.mix?.description ?? "",
        genres: [...(props.mix?.rules.genres ?? [])],
        artists: [...(props.mix?.rules.artists ?? [])],
        yearFrom: asText(props.mix?.rules.yearFrom),
        yearTo: asText(props.mix?.rules.yearTo),
        minStars: asText(props.mix?.rules.minStars),
        minPlays: asText(props.mix?.rules.minPlays),
        notPlayedDays: asText(props.mix?.rules.notPlayedDays),
        addedDays: asText(props.mix?.rules.addedDays),
        sort: props.mix?.sort ?? props.sorts[0] ?? "random",
        size: String(props.mix?.size ?? props.defaultSize)
    }),
    `mix-form-${props.mix?.id ?? "create"}`
) as MixFields;

/** The order radios, each checked when it is the remembered choice. */
const sortOptions = computed(() =>
    props.sorts.map(sort => ({ value: sort, label: t(`mixes.sort.${sort}`), checked: fields.sort === sort }))
);

/** The stars radios: "any" (no rule) and one to five. */
const starOptions = computed(() => [
    { value: "", label: t("mixes.form.minStarsAny"), checked: fields.minStars === "" },
    ...[1, 2, 3, 4, 5].map(n => ({
        value: String(n),
        label: t("mixes.form.minStarsOption", { n }, n),
        checked: fields.minStars === String(n),
        icon: "star"
    }))
]);

/** The value a radio change carries, for the two radio groups' handlers. */
const radioValue = (event: Event): string => (event.target as HTMLInputElement).value;

/**
 * The first error on a list rule or any of its entries — "rules.genres" for the list itself,
 * "rules.genres.3" for one id in it — so the picker's row shows whichever the server found.
 */
const listError = (errors: Record<string, string>, rule: "genres" | "artists"): string =>
    Object.entries(errors).find(([key]) => key === `rules.${rule}` || key.startsWith(`rules.${rule}.`))?.[1] ?? "";
</script>

<template>
    <Head :title="formHeadline" />
    <headline glow>
        <icon :name="isEdit ? 'settings' : 'mix'" :size="3" />
        {{ formHeadline }}
    </headline>

    <container>
        <Form
            :action="action"
            :method="method"
            class="form"
            #default="{ errors, valid, invalid, validating, validate, processing }"
        >
            <form-legend
                :items="[
                    { slot: 'intro', icon: 'info' },
                    { slot: 'required', icon: 'info' }
                ]"
            >
                <template #intro>{{ isEdit ? t("mixes.form.editIntro") : t("mixes.form.createIntro") }}</template>
                <template #required>
                    <i18n-t keypath="common.requiredFieldsHint" scope="global">
                        <template #icon><icon name="required" /></template>
                    </i18n-t>
                </template>
            </form-legend>

            <form-row
                for-id="name"
                :label="t('mixes.form.nameLabel')"
                :error="errors.name ?? ''"
                :invalid="invalid('name')"
                :validated="valid('name')"
                :validating="validating"
                addon-icon="mix"
                :required="true"
            >
                <form-input
                    id="name"
                    v-model="fields.name"
                    type="text"
                    name="name"
                    autocomplete="off"
                    maxlength="255"
                    @change="validate('name')"
                />
                <template #text>{{ t("mixes.form.nameHint") }}</template>
            </form-row>

            <form-row
                for-id="description"
                :label="t('mixes.form.descriptionLabel')"
                :error="errors.description ?? ''"
                :invalid="invalid('description')"
                :validated="valid('description')"
                :validating="validating"
                addon-icon="info"
            >
                <form-textarea
                    id="description"
                    v-model="fields.description"
                    name="description"
                    rows="3"
                    maxlength="1000"
                    @change="validate('description')"
                />
                <template #text>{{ t("mixes.form.descriptionHint") }}</template>
            </form-row>

            <!-- WHICH SONGS. Every row optional; a song belongs when it meets all of them. -->
            <headline :size="3" anchor-id="mix-rules-heading">
                <icon name="genre" />
                {{ t("mixes.form.rulesHeadline") }}
            </headline>
            <form-legend :items="[{ slot: 'rules', icon: 'info' }]">
                <template #rules>{{ t("mixes.form.rulesIntro") }}</template>
            </form-legend>

            <form-row
                :label="t('mixes.form.genresLabel')"
                :error="listError(errors, 'genres')"
                :invalid="!!listError(errors, 'genres')"
            >
                <mix-picker
                    v-model="fields.genres"
                    name="rules[genres]"
                    :options="genres"
                    :add-label="t('mixes.form.genresAdd')"
                    icon="genre"
                    :max="maxList"
                    @change="validate({ only: ['rules.genres', 'rules.genres.*'] })"
                />
                <template #text>{{ t("mixes.form.genresHint") }}</template>
            </form-row>

            <form-row
                :label="t('mixes.form.artistsLabel')"
                :error="listError(errors, 'artists')"
                :invalid="!!listError(errors, 'artists')"
            >
                <mix-picker
                    v-model="fields.artists"
                    name="rules[artists]"
                    :options="artists"
                    :add-label="t('mixes.form.artistsAdd')"
                    icon="artist"
                    :max="maxList"
                    @change="validate({ only: ['rules.artists', 'rules.artists.*'] })"
                />
                <template #text>{{ t("mixes.form.artistsHint") }}</template>
            </form-row>

            <form-row
                for-id="mix-year-from"
                :label="t('mixes.form.yearFromLabel')"
                :error="errors['rules.yearFrom'] ?? ''"
                :invalid="invalid('rules.yearFrom')"
                addon-icon="calendar"
            >
                <form-input
                    id="mix-year-from"
                    v-model="fields.yearFrom"
                    type="number"
                    name="rules[yearFrom]"
                    inputmode="numeric"
                    min="1000"
                    max="2999"
                    @change="validate('rules.yearFrom')"
                />
            </form-row>

            <form-row
                for-id="mix-year-to"
                :label="t('mixes.form.yearToLabel')"
                :error="errors['rules.yearTo'] ?? ''"
                :invalid="invalid('rules.yearTo')"
                addon-icon="calendar"
            >
                <form-input
                    id="mix-year-to"
                    v-model="fields.yearTo"
                    type="number"
                    name="rules[yearTo]"
                    inputmode="numeric"
                    min="1000"
                    max="2999"
                    @change="validate('rules.yearTo')"
                />
                <template #text>{{ t("mixes.form.yearsHint") }}</template>
            </form-row>

            <form-row
                :label="t('mixes.form.minStarsLabel')"
                :error="errors['rules.minStars'] ?? ''"
                :invalid="!!errors['rules.minStars']"
            >
                <!-- Stacked like the order below: six options whose labels say "at least n stars"
                     in full are too wide for a row and wrap two-then-one-per-line. -->
                <radio-button-group
                    name="rules[minStars]"
                    :radio-buttons="starOptions"
                    @change="fields.minStars = radioValue($event)"
                />
                <template #text>{{ t("mixes.form.minStarsHint") }}</template>
            </form-row>

            <form-row
                for-id="mix-min-plays"
                :label="t('mixes.form.minPlaysLabel')"
                :error="errors['rules.minPlays'] ?? ''"
                :invalid="invalid('rules.minPlays')"
                addon-icon="plays"
            >
                <form-input
                    id="mix-min-plays"
                    v-model="fields.minPlays"
                    type="number"
                    name="rules[minPlays]"
                    inputmode="numeric"
                    min="1"
                    @change="validate('rules.minPlays')"
                />
                <template #text>{{ t("mixes.form.minPlaysHint") }}</template>
            </form-row>

            <form-row
                for-id="mix-not-played"
                :label="t('mixes.form.notPlayedDaysLabel')"
                :error="errors['rules.notPlayedDays'] ?? ''"
                :invalid="invalid('rules.notPlayedDays')"
                addon-icon="recent"
            >
                <form-input
                    id="mix-not-played"
                    v-model="fields.notPlayedDays"
                    type="number"
                    name="rules[notPlayedDays]"
                    inputmode="numeric"
                    min="1"
                    @change="validate('rules.notPlayedDays')"
                />
                <template #text>{{ t("mixes.form.notPlayedDaysHint") }}</template>
            </form-row>

            <form-row
                for-id="mix-added"
                :label="t('mixes.form.addedDaysLabel')"
                :error="errors['rules.addedDays'] ?? ''"
                :invalid="invalid('rules.addedDays')"
                addon-icon="refresh"
            >
                <form-input
                    id="mix-added"
                    v-model="fields.addedDays"
                    type="number"
                    name="rules[addedDays]"
                    inputmode="numeric"
                    min="1"
                    @change="validate('rules.addedDays')"
                />
                <template #text>{{ t("mixes.form.addedDaysHint") }}</template>
            </form-row>

            <!-- HOW MANY, IN WHAT ORDER — together, because a cap makes the order a selection. -->
            <headline :size="3" anchor-id="mix-order-heading">
                <icon name="sort" />
                {{ t("mixes.form.orderHeadline") }}
            </headline>

            <form-row
                :label="t('mixes.form.sortLabel')"
                :error="errors.sort ?? ''"
                :invalid="!!errors.sort"
                :required="true"
            >
                <radio-button-group
                    name="sort"
                    :radio-buttons="sortOptions"
                    @change="fields.sort = radioValue($event) as MixSort"
                />
                <template #text>{{ t("mixes.form.sortHint") }}</template>
            </form-row>

            <form-row
                for-id="mix-size"
                :label="t('mixes.form.sizeLabel')"
                :error="errors.size ?? ''"
                :invalid="invalid('size')"
                :validated="valid('size')"
                addon-icon="song"
                :required="true"
            >
                <form-input
                    id="mix-size"
                    v-model="fields.size"
                    type="number"
                    name="size"
                    inputmode="numeric"
                    min="1"
                    :max="maxSize"
                    @change="validate('size')"
                />
                <template #text>{{ t("mixes.form.sizeHint", { max: maxSize }) }}</template>
            </form-row>

            <form-row>
                <div class="mix-form__actions">
                    <Button variant="primary" type="submit" :disabled="processing">
                        <icon name="save" :size="1" />
                        <span>{{ processing ? submittingLabel : submitLabel }}</span>
                    </Button>
                    <Link :href="cancelHref" class="btn btn-default">
                        <icon name="close" :size="1" />
                        <span>{{ t("mixes.form.cancel") }}</span>
                    </Link>
                </div>
            </form-row>
        </Form>
    </container>
</template>

<style scoped lang="scss">
/* The submit beside its escape hatch, wrapping on a narrow screen — the playlist form's row. */
.mix-form__actions {
    display: flex;

    align-items: center;
    flex-wrap: wrap;

    gap: 1ex 1ch;
}
</style>
