<script setup lang="ts">
/******************************************************************************
 * ScrobblingPage
 * The devices that report listens to this account, at /dashboard/scrobbling (route
 * `dashboard.scrobbling`, rendered by Dashboard\ScrobblingController) — where a reader connects a
 * phone, sees whether it is working, and disconnects one (docs/scrobbling.md).
 *
 * WHAT IT MUST MAKE CLEAR, before anything else, is that ONLY SONGS IN MIXTAPE COUNT. A scrobbler
 * reports everything the phone plays; a streaming app's songs are dropped here, and a reader who
 * did not know that would read an unchanged history as a broken setup. So it is the page's second
 * sentence, and each device carries the count of what it sent that was dropped.
 *
 * SHAPED LIKE THE INVITES PAGE: a button that opens a mint dialog, then the list, each row with a
 * revoke button behind a confirmation. Both list a credential this account handed out, and both
 * show it only once.
 *
 * THE ADDRESS IS ON THE PAGE, not only in the dialog: it is the same for every device, and a reader
 * setting up a second phone should not have to mint a token to be told it again.
 *****************************************************************************/
import { Head, Link, router } from "@inertiajs/vue3";
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import Button from "Components/Form/Button.vue";
import FormInput from "Components/Form/FormInput.vue";
import FormRow from "Components/Form/FormRow.vue";
import Container from "Components/UI/Container.vue";
import Headline from "Components/UI/Headline.vue";
import Icon from "Components/UI/Icon.vue";
import { useBreadcrumbs } from "Composables/useBreadcrumbs";
import { useClipboard } from "Composables/useClipboard";
import type { ScrobbleTokenRow as ScrobbleTokenRowData } from "Types/scrobbling";
import { formatDateTime } from "Utils/formatting";
import CreateScrobbleTokenModal from "./CreateScrobbleTokenModal.vue";
import RevokeScrobbleTokenModal from "./RevokeScrobbleTokenModal.vue";
import ScrobbleTokenRow from "./ScrobbleTokenRow.vue";

const props = defineProps<{
    /** The reader's connected devices, oldest first. Empty is a real state. */
    tokens: ScrobbleTokenRowData[];
    /** The address to enter in the scrobbler app — ScrobbleToken::endpoint(). */
    endpoint: string;
    /** How many devices one account may connect — ScrobbleToken::MAX_PER_USER. */
    maxTokens: number;
}>();

const { t, locale } = useI18n();
const { copied, copy } = useClipboard();
const { setBreadcrumbs } = useBreadcrumbs();
setBreadcrumbs([
    // Not prefetched: /dashboard is a page of forms (CLAUDE.md → the prefetch rule).
    { labelKey: "dashboard.page.title", icon: "user-settings", href: "/dashboard", prefetch: false },
    { labelKey: "dashboard.scrobbling.title", icon: "smartphone" }
]);

/** DOM id of the address field, so its label points at it. */
const ENDPOINT_ID = "scrobble-endpoint";

/** Whether the connect dialog is open. */
const creating = ref(false);

/** The device a reader has asked to disconnect, or null while that dialog is shut. */
const revoking = ref<ScrobbleTokenRowData | null>(null);

/** Whether another device may be connected — the button is drawn only while one may. */
const canCreate = computed<boolean>(() => props.tokens.length < props.maxTokens);

/**
 * When each device last reached the server, in the reader's locale — a map built once per list, so
 * the formatter is constructed once. A device that never has is absent, and its row says so in words.
 */
const lastUsed = computed<Record<string, string>>(() =>
    Object.fromEntries(
        props.tokens
            .filter(token => token.lastUsedAt !== null)
            .map(token => [token.id, formatDateTime(token.lastUsedAt, locale.value) ?? ""])
    )
);

/**
 * Put the address on the clipboard and select it, so a refused clipboard still leaves the text
 * highlighted for a manual copy (ShareModal's reasoning).
 */
async function copyEndpoint(event: Event): Promise<void> {
    (event.target as HTMLInputElement).select();
    await copy(props.endpoint);
}

/**
 * Pull the list again after a mint, without disturbing the open dialog — which still shows the
 * only copy of the token (the invites page's reasoning).
 */
const refresh = (): void => {
    router.reload({ only: ["tokens"] });
};
</script>

<template>
    <Head :title="t('dashboard.scrobbling.title')" />
    <headline glow align="left">
        <icon name="smartphone" :size="3" />
        {{ t("dashboard.scrobbling.title") }}
    </headline>
    <container>
        <p class="scrobbling__intro">{{ t("dashboard.scrobbling.intro") }}</p>
        <p class="scrobbling__intro scrobbling__only">
            <icon name="info" :size="1" />
            <span>{{ t("dashboard.scrobbling.onlyLibrary") }}</span>
        </p>
        <p class="scrobbling__intro">
            <!-- A button rather than a text link: the guide is where most readers start, so it is
                 drawn as an action. Warmed on hover — the guide holds no form. -->
            <Link href="/dashboard/scrobbling/guide" class="btn btn-default" prefetch>
                <icon name="question" :size="1" />
                <span>{{ t("dashboard.scrobbling.guideLink") }}</span>
            </Link>
        </p>

        <!-- A div, not a form: there is nothing to submit (ShareModal's reasoning). -->
        <div class="form scrobbling__endpoint">
            <form-row :for-id="ENDPOINT_ID" :label="t('dashboard.scrobbling.endpointLabel')" addon-icon="copy" :validated="copied">
                <form-input
                    :id="ENDPOINT_ID"
                    :model-value="endpoint"
                    type="text"
                    name="scrobble-endpoint"
                    readonly
                    autocomplete="off"
                    spellcheck="false"
                    class="scrobbling__address"
                    @click="copyEndpoint"
                    @focus="copyEndpoint"
                />
                <template #text>
                    <icon v-if="copied" name="check" :size="1" />
                    {{ copied ? t("dashboard.scrobbling.copied") : t("dashboard.scrobbling.endpointHint") }}
                </template>
            </form-row>
        </div>
    </container>

    <headline glow align="right">
        <icon name="smartphone" :size="3" />
        {{ t("dashboard.scrobbling.devicesHeadline") }}
    </headline>
    <container>
        <p v-if="canCreate" class="scrobbling__actions">
            <Button variant="primary" type="button" @click="creating = true">
                <icon name="smartphone" :size="1" />
                <span>{{ t("dashboard.scrobbling.create.open") }}</span>
            </Button>
        </p>
        <p v-else class="scrobbling__intro">{{ t("dashboard.scrobbling.atLimit", { max: maxTokens }) }}</p>

        <ul v-if="tokens.length" class="scrobbling__devices" :aria-label="t('dashboard.scrobbling.devicesHeadline')">
            <scrobble-token-row
                v-for="token in tokens"
                :key="token.id"
                :token="token"
                :last-used="lastUsed[token.id] ?? ''"
                @revoke="revoking = $event"
            />
        </ul>
        <p v-else class="scrobbling__empty">{{ t("dashboard.scrobbling.empty") }}</p>
    </container>

    <create-scrobble-token-modal v-if="creating" @minted="refresh" @close="creating = false" />

    <revoke-scrobble-token-modal v-if="revoking" :id="revoking.id" :name="revoking.name" @close="revoking = null" />
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/sizes" as s;
@use "Abstracts/typography" as t;

/* The share-links page's spacing, read from its tokens, as the invites page does: one kind of page,
   one set of numbers. `margin-block`, never the shorthand, which would reset Container's own
   `margin-inline: auto`. */
.container {
    margin-block: map.get(s.$c-shares, "block-margin");
}

.scrobbling__intro {
    margin: 0 0 map.get(s.$c-card, "gap");
}

/* The one sentence a reader must not miss, with an icon to stop the eye on it. `inline` icon spacing
   rather than a flex row, so a wrapped line runs back under the icon like prose. */
.scrobbling__only {
    font-weight: 600;

    .icon {
        margin-inline-end: 0.5ch;

        vertical-align: -0.15em;
    }
}

/* The address field keeps the settings column's measure — the page around it is wider. */
.scrobbling__endpoint {
    margin-bottom: 0;
}

/* Monospaced like a share link: a reader compares it character by character with what they typed. */
.scrobbling__address {
    font-family: map.get(t.$c-share-modal, "link");

    cursor: pointer;
}

/* The button's own clearance — its halo paints below its box (InvitesPage). */
.scrobbling__actions {
    margin: 0 0 map.get(s.$c-button, "halo-clearance");
}

.scrobbling__devices {
    display: flex;
    flex-direction: column;

    padding: 0;
    margin: 0;
    gap: map.get(s.$c-shares, "gap");

    list-style: none;
}

.scrobbling__empty {
    margin: 0;
}
</style>
