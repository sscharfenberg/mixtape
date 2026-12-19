<script setup lang="ts">
/******************************************************************************
 * ScrobblingGuidePage
 * How to make an Android phone report its listens to MixTape, step by step, at
 * /dashboard/scrobbling/guide (route `dashboard.scrobbling.guide`, rendered by
 * Dashboard\ScrobblingGuideController) — Poweramp as the player, Pano Scrobbler as the app that
 * reads it and sends to the ListenBrainz endpoint (docs/scrobbling.md).
 *
 * WRITTEN FOR SOMEBODY WHO HAS NEVER HEARD THE WORD "SCROBBLE": every step names the button to
 * press in the words the phone shows, and has the screenshot of that screen beside it. The
 * screenshots exist once per language, because a German phone says "Bestätigen" where an
 * English one says "Verify" and the text quotes whichever the reader's phone shows.
 *
 * THE SCREENSHOTS SHOW AN EXAMPLE ADDRESS, never this instance's: they are files in the build,
 * the same for every instance. So the page states the REAL address — the `endpoint` prop — once,
 * at the top, in a pip a reader can compare against what they typed.
 *
 * ONLY SONGS IN MIXTAPE COUNT is the second thing on the page, in a warning box, because it is
 * the one fact that makes a working setup look broken: a streaming app's songs are reported,
 * dropped, and never appear in the history.
 *****************************************************************************/
import { Head } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import FormLegend from "Components/Form/FormLegend.vue";
import Container from "Components/UI/Container.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import LabelledLink from "Components/UI/LabelledLink.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs";

defineProps<{
    /** This instance's scrobble address — ScrobbleToken::endpoint(). */
    endpoint: string;
}>();

const { t, locale } = useI18n();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([
    // Not prefetched: /dashboard is a page of forms (CLAUDE.md → the prefetch rule).
    { labelKey: "dashboard.page.title", icon: "user-settings", href: "/dashboard", prefetch: false },
    // Nor the devices page, whose mint dialog is a form.
    { labelKey: "dashboard.scrobbling.title", icon: "smartphone", href: "/dashboard/scrobbling", prefetch: false },
    { labelKey: "dashboard.scrobbling.guide.title", icon: "question" }
]);

/** Where each app can be had — the store listing, and the maker's own download for a phone without the store. */
const LINKS = {
    powerampStore: "https://play.google.com/store/apps/details?id=com.maxmpz.audioplayer",
    powerampSite: "https://powerampapp.com/",
    panoStore: "https://play.google.com/store/apps/details?id=com.arn.scrobble",
    panoGithub: "https://github.com/kawaiiDango/pano-scrobbler/releases/latest"
} as const;

/**
 * One screenshot: its file name, its drawn size in CSS pixels (half the file's, for a 2× display),
 * and the i18n key of the text that describes it to a reader who cannot see it.
 */
type Shot = { name: string; width: number; height: number; alt: string };

/**
 * Every screenshot on the page, keyed by what it shows. The sizes are the files' own, halved:
 * stating them lets the browser reserve the space before the lazy image arrives, so the text
 * under a figure does not jump as a reader scrolls into it.
 */
const SHOTS = {
    connect: { name: "connect", width: 270, height: 514, alt: "dashboard.scrobbling.guide.connectAlt" },
    loginMenu: { name: "login-menu", width: 270, height: 420, alt: "dashboard.scrobbling.guide.loginMenuAlt" },
    loginForm: { name: "login-form", width: 270, height: 205, alt: "dashboard.scrobbling.guide.loginFormAlt" },
    loginDone: { name: "login-done", width: 270, height: 430, alt: "dashboard.scrobbling.guide.loginDoneAlt" },
    accessList: { name: "access-list", width: 270, height: 465, alt: "dashboard.scrobbling.guide.accessListAlt" },
    accessDialog: { name: "access-dialog", width: 270, height: 425, alt: "dashboard.scrobbling.guide.accessDialogAlt" },
    apps: { name: "apps", width: 270, height: 600, alt: "dashboard.scrobbling.guide.appsAlt" },
    play: { name: "play", width: 270, height: 250, alt: "dashboard.scrobbling.guide.playAlt" },
    // MixTape's own row, drawn at the size it has on the page rather than a phone's width
    deviceRow: { name: "device-row", width: 382, height: 79, alt: "dashboard.scrobbling.guide.deviceRowAlt" }
} as const satisfies Record<string, Shot>;

/**
 * The troubleshooting entries, question then answer, in the order a reader meets the problems:
 * nothing arrives at all, the token is refused, songs arrive but are dropped, it stops later.
 * Each is one item of a FormLegend (`slot` names it there), the question set bold in front of its
 * answer. Spelled out as whole keys so the translation check can verify each one.
 */
const TROUBLE = [
    { slot: "never", q: "dashboard.scrobbling.guide.troubleNeverQ", a: "dashboard.scrobbling.guide.troubleNeverA" },
    { slot: "token", q: "dashboard.scrobbling.guide.troubleTokenQ", a: "dashboard.scrobbling.guide.troubleTokenA" },
    { slot: "unmatched", q: "dashboard.scrobbling.guide.troubleUnmatchedQ", a: "dashboard.scrobbling.guide.troubleUnmatchedA" },
    { slot: "silent", q: "dashboard.scrobbling.guide.troubleSilentQ", a: "dashboard.scrobbling.guide.troubleSilentA" }
] as const;

/** Which language's screenshots to show — German for a German page, English for anything else. */
const shotLanguage = computed<"de" | "en">(() => (locale.value === "de" ? "de" : "en"));

/**
 * The URL of one screenshot in the reader's language. Built with `new URL(…, import.meta.url)` so
 * Vite fingerprints the files into the build — the flags in LanguageSwitch are loaded the same way.
 */
const shotSrc = (shot: Shot): string =>
    new URL(`../../../../assets/scrobbling/${shotLanguage.value}/${shot.name}.webp`, import.meta.url).href;
</script>

<template>
    <Head :title="t('dashboard.scrobbling.guide.title')" />
    <headline glow align="left">
        <icon name="question" :size="3" />
        {{ t("dashboard.scrobbling.guide.title") }}
    </headline>
    <container>
        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.intro") }}</p>
        <!-- Two things a reader must know before the first step: what counts, and that the two apps
             the pictures show are an example rather than a requirement. -->
        <form-legend
            :items="[
                { slot: 'only', icon: 'info', modifier: 'warning' },
                { slot: 'examples', icon: 'info' }
            ]"
            class="guide__legend"
        >
            <template #only>
                <strong>{{ t("dashboard.scrobbling.guide.onlyHeadline") }}.</strong>
                {{ t("dashboard.scrobbling.guide.only") }}
            </template>
            <template #examples>
                <strong>{{ t("dashboard.scrobbling.guide.examplesHeadline") }}.</strong>
                {{ t("dashboard.scrobbling.guide.examples") }}
            </template>
        </form-legend>
        <p class="guide__paragraph">
            {{ t("dashboard.scrobbling.guide.screenshots") }}
            <code class="guide__address">{{ endpoint }}</code>
        </p>
    </container>

    <headline glow align="right">
        <icon name="smartphone" :size="3" />
        {{ t("dashboard.scrobbling.guide.needHeadline") }}
    </headline>
    <container>
        <ul class="guide__needs">
            <li>{{ t("dashboard.scrobbling.guide.needPhone") }}</li>
            <li>
                {{ t("dashboard.scrobbling.guide.needPoweramp") }}
                <span class="guide__links">
                    <labelled-link :href="LINKS.powerampStore">{{ t("dashboard.scrobbling.guide.playStore") }}</labelled-link>
                    <labelled-link :href="LINKS.powerampSite">{{ t("dashboard.scrobbling.guide.website") }}</labelled-link>
                </span>
            </li>
            <li>
                {{ t("dashboard.scrobbling.guide.needPano") }}
                <span class="guide__links">
                    <labelled-link :href="LINKS.panoStore">{{ t("dashboard.scrobbling.guide.playStore") }}</labelled-link>
                    <labelled-link :href="LINKS.panoGithub" icon="github">{{ t("dashboard.scrobbling.guide.github") }}</labelled-link>
                </span>
            </li>
        </ul>
    </container>

    <container>
        <ol class="guide__steps">
            <li class="guide__step">
                <headline :size="3">
                    <span class="guide__number">{{ t("dashboard.scrobbling.guide.step", { n: 1 }) }}</span>
                    {{ t("dashboard.scrobbling.guide.connectHeadline") }}
                </headline>
                <div class="guide__body">
                    <div class="guide__text">
                        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.connectText") }}</p>
                        <form-legend :items="[{ slot: 'once', icon: 'warning' }]" class="guide__legend">
                            <template #once>{{ t("dashboard.scrobbling.guide.connectOnce") }}</template>
                        </form-legend>
                        <p class="guide__paragraph">
                            <labelled-link href="/dashboard/scrobbling" icon="smartphone">
                                {{ t("dashboard.scrobbling.guide.connectLink") }}
                            </labelled-link>
                        </p>
                    </div>
                    <div class="guide__figures">
                        <figure class="guide__figure">
                            <img
                                :src="shotSrc(SHOTS.connect)"
                                :width="SHOTS.connect.width"
                                :height="SHOTS.connect.height"
                                :alt="t(SHOTS.connect.alt)"
                                loading="lazy"
                            />
                        </figure>
                    </div>
                </div>
            </li>

            <li class="guide__step">
                <headline :size="3">
                    <span class="guide__number">{{ t("dashboard.scrobbling.guide.step", { n: 2 }) }}</span>
                    {{ t("dashboard.scrobbling.guide.playerHeadline") }}
                </headline>
                <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.playerText") }}</p>
                <p class="guide__paragraph guide__links">
                    <labelled-link :href="LINKS.powerampStore">{{ t("dashboard.scrobbling.guide.playStore") }}</labelled-link>
                    <labelled-link :href="LINKS.powerampSite">{{ t("dashboard.scrobbling.guide.website") }}</labelled-link>
                </p>
            </li>

            <li class="guide__step">
                <headline :size="3">
                    <span class="guide__number">{{ t("dashboard.scrobbling.guide.step", { n: 3 }) }}</span>
                    {{ t("dashboard.scrobbling.guide.panoHeadline") }}
                </headline>
                <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.panoText") }}</p>
                <p class="guide__paragraph guide__links">
                    <labelled-link :href="LINKS.panoStore">{{ t("dashboard.scrobbling.guide.playStore") }}</labelled-link>
                    <labelled-link :href="LINKS.panoGithub" icon="github">{{ t("dashboard.scrobbling.guide.github") }}</labelled-link>
                </p>
            </li>

            <li class="guide__step">
                <headline :size="3">
                    <span class="guide__number">{{ t("dashboard.scrobbling.guide.step", { n: 4 }) }}</span>
                    {{ t("dashboard.scrobbling.guide.loginHeadline") }}
                </headline>
                <div class="guide__body">
                    <div class="guide__text">
                        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.loginMenu") }}</p>
                        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.loginForm") }}</p>
                        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.loginDone") }}</p>
                    </div>
                    <div class="guide__figures">
                        <figure v-for="shot in [SHOTS.loginMenu, SHOTS.loginForm, SHOTS.loginDone]" :key="shot.name" class="guide__figure">
                            <img
                                :src="shotSrc(shot)"
                                :width="shot.width"
                                :height="shot.height"
                                :alt="t(shot.alt)"
                                loading="lazy"
                            />
                        </figure>
                    </div>
                </div>
            </li>

            <li class="guide__step">
                <headline :size="3">
                    <span class="guide__number">{{ t("dashboard.scrobbling.guide.step", { n: 5 }) }}</span>
                    {{ t("dashboard.scrobbling.guide.accessHeadline") }}
                </headline>
                <div class="guide__body">
                    <div class="guide__text">
                        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.accessText") }}</p>
                        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.accessWhy") }}</p>
                    </div>
                    <div class="guide__figures">
                        <figure class="guide__figure">
                            <img
                                :src="shotSrc(SHOTS.accessList)"
                                :width="SHOTS.accessList.width"
                                :height="SHOTS.accessList.height"
                                :alt="t(SHOTS.accessList.alt)"
                                loading="lazy"
                            />
                        </figure>
                        <figure class="guide__figure">
                            <img
                                :src="shotSrc(SHOTS.accessDialog)"
                                :width="SHOTS.accessDialog.width"
                                :height="SHOTS.accessDialog.height"
                                :alt="t(SHOTS.accessDialog.alt)"
                                loading="lazy"
                            />
                        </figure>
                    </div>
                </div>
            </li>

            <li class="guide__step">
                <headline :size="3">
                    <span class="guide__number">{{ t("dashboard.scrobbling.guide.step", { n: 6 }) }}</span>
                    {{ t("dashboard.scrobbling.guide.appsHeadline") }}
                </headline>
                <div class="guide__body">
                    <div class="guide__text">
                        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.appsText") }}</p>
                        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.notifyText") }}</p>
                    </div>
                    <div class="guide__figures">
                        <figure class="guide__figure">
                            <img
                                :src="shotSrc(SHOTS.apps)"
                                :width="SHOTS.apps.width"
                                :height="SHOTS.apps.height"
                                :alt="t(SHOTS.apps.alt)"
                                loading="lazy"
                            />
                        </figure>
                    </div>
                </div>
            </li>

            <li class="guide__step">
                <headline :size="3">
                    <span class="guide__number">{{ t("dashboard.scrobbling.guide.step", { n: 7 }) }}</span>
                    {{ t("dashboard.scrobbling.guide.playHeadline") }}
                </headline>
                <div class="guide__body">
                    <div class="guide__text">
                        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.playText") }}</p>
                        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.playCheck") }}</p>
                    </div>
                    <div class="guide__figures">
                        <figure class="guide__figure">
                            <img
                                :src="shotSrc(SHOTS.play)"
                                :width="SHOTS.play.width"
                                :height="SHOTS.play.height"
                                :alt="t(SHOTS.play.alt)"
                                loading="lazy"
                            />
                        </figure>
                        <figure class="guide__figure guide__figure--wide">
                            <img
                                :src="shotSrc(SHOTS.deviceRow)"
                                :width="SHOTS.deviceRow.width"
                                :height="SHOTS.deviceRow.height"
                                :alt="t(SHOTS.deviceRow.alt)"
                                loading="lazy"
                            />
                        </figure>
                    </div>
                </div>
            </li>
        </ol>
    </container>

    <headline glow align="left">
        <icon name="support" :size="3" />
        {{ t("dashboard.scrobbling.guide.troubleHeadline") }}
    </headline>
    <container>
        <form-legend :items="TROUBLE.map(entry => ({ slot: entry.slot, icon: 'question' }))">
            <template v-for="entry in TROUBLE" :key="entry.slot" #[entry.slot]>
                <strong class="guide__question">{{ t(entry.q) }}</strong>
                {{ t(entry.a) }}
            </template>
        </form-legend>
    </container>

    <headline glow align="right">
        <icon name="smartphone" :size="3" />
        {{ t("dashboard.scrobbling.guide.otherHeadline") }}
    </headline>
    <container>
        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.otherText") }}</p>
        <headline :size="3">{{ t("dashboard.scrobbling.guide.disconnectHeadline") }}</headline>
        <p class="guide__paragraph">{{ t("dashboard.scrobbling.guide.disconnectText") }}</p>
    </container>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;
@use "Abstracts/typography" as t;

/* The share-links page's air above and below each block, as the devices page reads it. */
.container {
    margin-block: map.get(s.$c-shares, "block-margin");
}

.guide__paragraph {
    margin: 0 0 map.get(s.$c-scrobbling-guide, "paragraph-gap");
}

.guide__legend {
    margin-bottom: map.get(s.$c-scrobbling-guide, "paragraph-gap");
}

/* The instance's real address — monospaced like a share link, because a reader compares it
   character by character with what they typed into the app. `anywhere`, or a phone's line
   cannot hold it. */
.guide__address {
    overflow-wrap: anywhere;
    padding: map.get(s.$c-scrobbling-guide, "address-padding");

    background-color: map.get(c.$c-scrobbling-guide, "address-background");
    border-radius: map.get(s.$c-scrobbling-guide, "address-radius");

    font-family: map.get(t.$c-share-modal, "link");
}

.guide__needs {
    display: flex;
    flex-direction: column;

    padding-inline-start: 1.2em;
    margin: 0;
    gap: map.get(s.$c-scrobbling-guide, "paragraph-gap");
}

/* The two download links after an app's sentence, on a line of their own. */
.guide__links {
    display: flex;
    flex-wrap: wrap;

    margin-top: 0.25em;
    gap: 0.5em 2ch;
}

.guide__steps {
    display: flex;
    flex-direction: column;

    padding: 0;
    margin: 0;
    gap: map.get(s.$c-scrobbling-guide, "step-gap");

    list-style: none;
}

/* "Schritt 3" in front of the step's title: the same heading, quieter, so the eye lands on what
   the step is about and the number is there for a reader following along. */
.guide__number {
    margin-inline-end: 0.5ch;

    color: map.get(c.$c-scrobbling-guide, "kicker");

    font-size: map.get(s.$c-scrobbling-guide, "kicker-font-size");
    font-weight: 400;
    text-transform: uppercase;
    letter-spacing: 0.05em;
}

/* The step's text, then its screenshots — beside each other once there is room for both, the text
   taking what the pictures leave. */
.guide__body {
    display: flex;
    flex-wrap: wrap;

    gap: map.get(s.$c-scrobbling-guide, "figure-gap");
}

.guide__text {
    min-width: min-content;
    flex: 1 1 20rem;
}

.guide__figures {
    display: flex;
    align-items: flex-start;
    flex-wrap: wrap;

    gap: map.get(s.$c-scrobbling-guide, "figure-gap");
}

.guide__figure {
    margin: 0;

    img {
        display: block;

        width: 100%;
        max-width: map.get(s.$c-scrobbling-guide, "figure-width");
        height: auto;
        border: map.get(s.$c-scrobbling-guide, "figure-border") solid map.get(c.$c-scrobbling-guide, "figure-border");

        border-radius: map.get(s.$c-scrobbling-guide, "figure-radius");
    }
}

/* A screenshot of MixTape's own row is drawn at the row's real width, not a phone's. */
.guide__figure--wide img {
    max-width: map.get(s.$c-scrobbling-guide, "row-width");
}

/* The problem in front of its answer, on a line of its own. */
.guide__question {
    display: block;
}
</style>
