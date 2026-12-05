<script setup lang="ts">
/******************************************************************************
 * PlayerSettings
 * The transport's playback settings: a gear in the player bar, and a popover holding
 * the two questions that are about the QUEUE as a whole rather than the track playing
 * — what order it plays in, and what happens when it runs out.
 *
 * IN THE BAR, not in the queue panel's menu, which is the obvious place for repeat. Two
 * reasons, and the second is the load-bearing one. The panel is hidden behind a toggle
 * on a phone and absent entirely once the queue is emptied, so its menu is the wrong
 * home for a setting you want while listening; and repeat sitting in a menu next to
 * "clear the queue" put a harmless toggle one row from a destructive verb.
 *
 * BUBBLES rather than two checkboxes, because each of these is a CHOICE BETWEEN TWO
 * NAMED MODES, not a feature you switch on. "Shuffle off" is "in order" — a mode with
 * its own name and its own glyph — and a lone checkbox says only that something is
 * absent. It also makes the current mode readable without knowing what an unlit icon
 * means, which a checkbox in a popover never quite manages.
 *
 * It reads usePlayerQueue directly rather than taking props or emitting: the composable
 * is a module singleton, so going through PlayerBar would be prop-drilling between two
 * components that can both simply ask. The same call PlayerVolume and PlayQueueMenu make.
 *
 * The popover is deliberately NOT closed on a change: setting the play order is
 * something you do while looking at the queue, and both rows are things people flip
 * twice in a row before settling.
 *
 * IT IS ALSO WHERE THE SLEEP TIMER IS ARMED, and where a running one is shown. A
 * fourth row of the same shape, rather than the modal that arming a timer suggests:
 * every other setting here takes effect on the click that chooses it, so a row that
 * instead opened a dialog with its own submit would be a different interaction wearing
 * an identical row — and a dialog opened from inside a `[popover]` puts two top-layer
 * surfaces on screen, where Escape and light-dismiss then argue about which one they
 * close. Choosing a duration IS the confirmation.
 *
 * AND WHETHER TRACKS ARE LEVELLED — ReplayGain's switch, between the speed and the sleep
 * timer because, like the speed, it is about how the track playing sounds. Two named modes
 * rather than an on/off, for the reason the first two rows are: "as mastered" is a way of
 * listening with its own name, not the absence of a feature.
 *
 * The trigger wears a MARK while a timer runs, which is the only ambient sign the app
 * gives one. Deliberately not a countdown: this is a bedtime feature, and a clock
 * ticking in the corner of the screen is a thing a listener lies there and watches. The
 * numbers live where somebody has gone looking for them — this popover — until the fade
 * begins, which is the point the bar puts a pill over the page (see PlayerBar).
 *****************************************************************************/
import { computed } from "vue";
import { useI18n } from "vue-i18n";
import Icon from "Components/UI/Icon.vue";
import OptionBubbles from "Components/UI/OptionBubbles.vue";
import type { BubbleOption } from "Components/UI/OptionBubbles.vue";
import PopOver from "Components/UI/PopOver.vue";
import { usePlayerQueue } from "Composables/usePlayerQueue";
import { usePlayerReplayGain } from "Composables/usePlayerReplayGain";
import { PLAYER_SPEEDS, usePlayerSpeed } from "Composables/usePlayerSpeed";
import { SLEEP_CHAPTER, SLEEP_FADE_MINUTES, SLEEP_MINUTES, SLEEP_OFF, useSleepTimer } from "Composables/useSleepTimer";
import { formatClock } from "Utils/formatting";

const { t } = useI18n();
const { current, repeat, shuffle, toggleRepeat, toggleShuffle } = usePlayerQueue();
const { speed, setSpeed, isSkimming, effectiveRate } = usePlayerSpeed();
const { arm, isArmed, remaining, selection } = useSleepTimer();
const { enabled: levelled, setEnabled: setLevelled } = usePlayerReplayGain();

/**
 * The widest clock the countdown can show, used as the hidden row's placeholder.
 *
 * The readout below reserves its box at all times (see `player-settings__live`), so the
 * width it reserves has to be the widest it will ever need — parked at "0:00" instead,
 * the panel would grow by three characters the moment a 60-minute timer was armed.
 * `formatClock` moves to `h:mm:ss` AT the hour, so this form is on screen for about one
 * second of that timer's life and is still what has to be made room for.
 */
const WIDEST_COUNTDOWN = "1:00:00";

/**
 * The play-order options. `off` first, so the pill's resting position is the plain
 * behaviour and moving it right reads as "turn something on".
 *
 * Computed rather than a constant because the labels are translated: a `const` built at
 * module scope would keep the locale that happened to be active when this file was first
 * imported, and would not re-render when the switcher changes it.
 */
const modeOptions = computed<BubbleOption[]>(() => [
    { value: "off", icon: "shuffle_off", label: t("player.settings.inOrder") },
    { value: "on", icon: "shuffle", label: t("player.settings.shuffle") }
]);

/** The repeat options, same shape and the same ordering rule. */
const repeatOptions = computed<BubbleOption[]>(() => [
    { value: "off", icon: "repeat_off", label: t("player.settings.repeatOff") },
    { value: "on", icon: "repeat", label: t("player.settings.repeatOn") }
]);

/**
 * The speed options, built from the composable's own list so the control and what it will
 * accept cannot disagree.
 *
 * TEXT rather than glyphs, unlike the two rows above — the sprite has no picture that means
 * "three times as fast", and any invention would be less legible than the two characters it
 * replaced. The `×` is the multiplication sign, not a letter x: this is a multiplier, and it
 * sits beside real numbers.
 *
 * `label` is spelled out for assistive tech ("dreifache Geschwindigkeit"), because "3×"
 * announced character by character is not a name.
 */
const speedOptions = computed<BubbleOption[]>(() =>
    PLAYER_SPEEDS.map(value => ({
        value: String(value),
        text: `${value}×`,
        label: t("player.settings.speedOption", { rate: value })
    }))
);

/**
 * Bridge the queue's booleans to the bubbles' string values.
 *
 * The composable exposes TOGGLES rather than setters — the flags are its own state and
 * flipping is the only operation a listener has — so a write here flips only when the
 * value actually differs. Without that guard, re-selecting the option already chosen
 * (a click on the lit half, which a radiogroup allows) would turn it off while leaving
 * the pill where it was.
 */
const modeValue = computed<string>({
    get: () => (shuffle.value ? "on" : "off"),
    set: value => {
        if ((value === "on") !== shuffle.value) toggleShuffle();
    }
});

/** The same bridge for repeat. */
const repeatValue = computed<string>({
    get: () => (repeat.value ? "on" : "off"),
    set: value => {
        if ((value === "on") !== repeat.value) toggleRepeat();
    }
});

/**
 * Speed as the bubbles' string value.
 *
 * No guard against re-selecting the current option here, unlike the two above: this
 * composable exposes a SETTER rather than a toggle, so writing the value already in force
 * is genuinely a no-op instead of flipping it off.
 */
const speedValue = computed<string>({
    get: () => String(speed.value),
    set: value => setSpeed(Number(value))
});

/**
 * The loudness options: as mastered, or levelled by ReplayGain.
 *
 * GLYPHS — uneven bars and even ones — because the words are too long for a bubble (every option
 * is one nth of the row, so the longest sets them all) and the tooltip is where the sentence
 * belongs anyway. Each says something different once chosen (`selectedHint`): offering "bring
 * tracks to one loudness" on the mode already doing it reads as a click that did not register,
 * and the chosen mode is where a reader learns what it does to an album and an unmeasured file.
 */
const loudnessOptions = computed<BubbleOption[]>(() => [
    {
        value: "original",
        icon: "loudness_original",
        label: t("player.settings.loudnessOriginal"),
        hint: t("player.settings.loudnessOriginalHint"),
        selectedHint: t("player.settings.loudnessOriginalSelected")
    },
    {
        value: "levelled",
        icon: "loudness_levelled",
        label: t("player.settings.loudnessLevelled"),
        hint: t("player.settings.loudnessLevelledHint"),
        selectedHint: t("player.settings.loudnessLevelledSelected")
    }
]);

/** The ReplayGain switch as the bubbles' value. A setter, so re-choosing a mode is a no-op. */
const loudnessValue = computed<string>({
    get: () => (levelled.value ? "levelled" : "original"),
    set: value => setLevelled(value === "levelled")
});

/**
 * The sleep-timer options: off, the offered durations, and — on an audiobook — the end
 * of the chapter.
 *
 * TEXT for the durations, for the reason the speed row gives: a picture of "thirty
 * minutes" would be less legible than the two characters it replaced. The chapter option
 * is a GLYPH instead, and the area's own book at that: among four numbers, a number is
 * what a reader takes any text for, and "Kap." is neither a number nor a word.
 *
 * The chapter option also stays while it is ARMED, even once the queue has moved on to
 * something that is not a chapter. Removing it under a running timer would leave the pill
 * with no option to sit on, so it would fall back to "off" — a control claiming the timer
 * had been cancelled while it counted down behind it.
 */
const sleepOptions = computed<BubbleOption[]>(() => {
    const options: BubbleOption[] = [
        {
            value: SLEEP_OFF,
            text: t("player.settings.sleepOffShort"),
            label: t("player.settings.sleepOff"),
            hint: t("player.settings.sleepOffHint")
        },
        ...SLEEP_MINUTES.map(minutes => ({
            value: String(minutes),
            text: String(minutes),
            label: t("player.settings.sleepMinutes", { minutes }),
            // The hints carry what a modal would otherwise have explained — that a duration
            // fades before it stops. This row has no other prose, and a tooltip a reader meets
            // while deciding beats a paragraph they dismissed the first time. The fade's length
            // is interpolated rather than written into the string: it is one constant, and a
            // tooltip promising five minutes while the timer fades for three is a lie nothing
            // would catch.
            hint: t("player.settings.sleepMinutesHint", { minutes, fade: SLEEP_FADE_MINUTES })
        }))
    ];

    if (current.value?.isChapter === true || selection.value === SLEEP_CHAPTER) {
        options.push({
            value: SLEEP_CHAPTER,
            icon: "audiobook",
            label: t("player.settings.sleepChapter"),
            hint: t("player.settings.sleepChapterHint")
        });
    }

    return options;
});

/**
 * The armed option as the bubbles' value.
 *
 * No guard against re-selecting the current option, unlike the two mode rows: `arm()` is a
 * restart rather than a toggle, so choosing thirty again is thirty more minutes — which is
 * the useful reading of that gesture, not a bug to defend against.
 */
const sleepValue = computed<string>({
    get: () => selection.value,
    set: value => arm(value)
});

/** Whether there is a clock to show — false when off, and in chapter mode, which has none. */
const hasCountdown = computed<boolean>(() => remaining.value > 0);

/**
 * What the row's readout says: the time left, or the widest placeholder while it is hidden.
 *
 * Rounded UP, so a timer armed for thirty minutes reads "30:00" rather than "29:59" for the
 * first second of its life — the number a reader is checking against is the one they just
 * chose.
 */
const sleepReadout = computed<string>(() => {
    if (!hasCountdown.value) return WIDEST_COUNTDOWN;

    return formatClock(Math.ceil(remaining.value)) ?? WIDEST_COUNTDOWN;
});
</script>

<template>
    <div class="player-settings">
        <pop-over
            icon="settings"
            reference="playerSettings"
            class-string="popover-button--rounded popover-button--subtle player-settings__trigger"
            :ariaLabel="isArmed ? t('player.bar.settingsSleeping') : t('player.bar.settings')"
            width="auto"
        >
            <ul class="player-settings__panel">
                <li class="player-settings__row">
                    <span class="player-settings__label">{{ t("player.settings.mode") }}</span>
                    <option-bubbles
                        v-model="modeValue"
                        :options="modeOptions"
                        name="playerMode"
                        :label="t('player.settings.mode')"
                        :size="1"
                    />
                </li>
                <li class="player-settings__row">
                    <span class="player-settings__label">{{ t("player.settings.repeat") }}</span>
                    <option-bubbles
                        v-model="repeatValue"
                        :options="repeatOptions"
                        name="playerRepeat"
                        :label="t('player.settings.repeat')"
                        :size="1"
                    />
                </li>
                <!-- Speed sits LAST: the two above are about the queue, which is what this
                     popover was built for, and this one is about the track playing. It is
                     also the only row here whose effect is audible the instant it changes,
                     so it wants to be nearest the bar rather than buried above the rest. -->
                <li class="player-settings__row">
                    <span class="player-settings__label">{{ t("player.settings.speed") }}</span>
                    <!-- What is playing RIGHT NOW, while a held Space doubles the setting.
                         The pill cannot show this and must not try: it marks which option is
                         chosen, and the skim's rate is usually not one of them (3× skims at
                         6×). So the pill keeps telling the truth about the setting and this
                         says what is actually happening.

                         `aria-hidden`, because the bar's badge is already a `role="status"`
                         announcing the same figure — two live regions for one change means
                         hearing it twice.

                         ALWAYS RENDERED, hidden rather than removed: the popover is `width:
                         auto`, so a readout that came and went would resize the whole panel
                         under a reader who is holding a key down. The reserved slot costs a
                         few characters of width at all times, which is the cheaper of the
                         two — and it is constant, since every rate is one digit and the
                         figures are tabular. -->
                    <!-- `__live` is the shared box and voice both readouts wear; the second
                         class says WHICH readout this is. Two rows now carry one of these, so
                         a selector naming only the shared half addresses both of them. -->
                    <span
                        class="player-settings__live player-settings__rate"
                        :class="{ 'player-settings__live--on': isSkimming }"
                        aria-hidden="true"
                        >▸ {{ effectiveRate }}×</span
                    >
                    <option-bubbles
                        v-model="speedValue"
                        :options="speedOptions"
                        name="playerSpeed"
                        :label="t('player.settings.speed')"
                        :size="1"
                    />
                </li>
                <!-- Loudness, beside the speed: both are about how the track playing sounds,
                     and both are heard the moment they change. -->
                <li class="player-settings__row">
                    <span class="player-settings__label">{{ t("player.settings.loudness") }}</span>
                    <option-bubbles
                        v-model="loudnessValue"
                        :options="loudnessOptions"
                        name="playerLoudness"
                        :label="t('player.settings.loudness')"
                        :size="1"
                    />
                </li>
                <!-- The sleep timer, LAST because it is the only row here that ends the
                     listening rather than shaping it — and because it is the one a reader
                     comes to this popover for deliberately, rather than on the way past. -->
                <li class="player-settings__row">
                    <span class="player-settings__label">{{ t("player.settings.sleep") }}</span>
                    <!-- How long is left, in the slot and the voice the speed row's live rate
                         established: the bubbles say what was CHOSEN, this says what is
                         happening. Always rendered and hidden by `visibility` for the reason
                         given there — the popover is `width: auto`, and a readout that came
                         and went would resize the panel under whoever is reading it.
                         `aria-hidden`, because the trigger already renames itself while a
                         timer runs and the bar announces the fade; a third voice for one fact
                         is how a screen reader ends up saying it three times. -->
                    <span
                        class="player-settings__live player-settings__countdown"
                        :class="{ 'player-settings__live--on': hasCountdown }"
                        aria-hidden="true"
                    >
                        <!-- TWO SPANS, and the hidden one is what holds the width. Unlike the
                             speed row's readout — which is always the same three characters —
                             this one is four characters at "4:12" and seven at "1:00:00", so
                             reserving a box is not enough on its own: the panel would resize
                             every time the countdown crossed ten minutes, and again when it
                             was armed. The sizer is always the longest form, and the value is
                             laid over it. -->
                        <span class="player-settings__countdown-sizer">▸ {{ WIDEST_COUNTDOWN }}</span>
                        <span class="player-settings__countdown-value">▸ {{ sleepReadout }}</span>
                    </span>
                    <option-bubbles
                        v-model="sleepValue"
                        :options="sleepOptions"
                        name="playerSleep"
                        :label="t('player.settings.sleep')"
                        :size="1"
                    />
                </li>
            </ul>
        </pop-over>

        <!-- The one ambient sign that a timer is running: a moon on the corner of the gear.
             AFTER the popover in source order so it paints over the trigger, and
             `aria-hidden` because the trigger's own name already carries the state (a mark
             assistive tech announced separately would be an unlabelled image beside a button).
             The MOON IS THE THEME SWITCH'S GLYPH, reused rather than duplicated: the crescent
             only ever renders inside the user menu's labelled light/dark/system group, so the
             two never appear together without a label saying which is which. -->
        <span v-if="isArmed" class="player-settings__mark" aria-hidden="true">
            <icon name="dark" :size="0" />
        </span>
    </div>
</template>

<style scoped lang="scss">
@use "sass:map"; // https://sass-lang.com/documentation/modules/map
@use "Abstracts/colors" as c;
@use "Abstracts/sizes" as s;

.player-settings {
    display: inline-flex;
    position: relative;
    align-items: center;

    /* Sizes the gear DOWN to match prev/next, exactly as PlayerVolume does and for the
       same reason: PopOver takes no icon-size prop and Icon defaults to step 2, which is
       the step the play/pause button uses — so out of the box this trigger rendered as
       large as the primary control. `--icon-size` is Icon's own hook. */
    :deep(.popover-button .icon) {
        --icon-size: #{map.get(s.$c-icon, "small")};
    }

    /* OPENS UPWARD, and this is why the wrapper element exists — the same override
       PlayerVolume documents at length: PopOver's shared style pins the dialog under its
       trigger, which is wrong for a bar fixed to the bottom of the viewport, and the
       `position-try-fallbacks` flip alone lands it a couple of pixels inside the button
       because the margin stays on the edge it was written for. Anchoring the panel's
       bottom edge to the trigger's top makes both the side and the gap deterministic. */
    :deep(.popover-content) {
        inset: auto anchor(right) anchor(top) auto;

        margin-block: 0 map.get(s.$c-player-settings, "gap");
    }
}

/* A list, because that is what it is: two settings, each a name and its options. The
   markers go, the layout stays a stack. */
.player-settings__panel {
    display: flex;
    flex-direction: column;

    padding: 0;
    margin: 0;
    gap: map.get(s.$c-player-settings, "gap");

    list-style: none;
}

/* Label left, bubbles right, with the gap doing the work: `space-between` alone would
   let a long German label sit against the control. The row does NOT wrap — the popover
   is `auto` wide, so it grows to whatever the longest label needs instead. */
.player-settings__row {
    display: flex;
    align-items: center;
    justify-content: space-between;

    gap: map.get(s.$c-player-settings, "row-gap");

    white-space: nowrap;

    /* The rule between the two settings — the same weight and the same token any
       `popover-list` in the app draws between its entries, read from the popover's own
       tokens rather than minted here because this is popover chrome rather than something
       this component owns (the mute button in PlayerVolume borrows the bar's colours for
       the same reason). `padding-bottom` matches the panel's gap, so the rule sits centred
       between the rows instead of hugging the first one. */
    &:not(:last-child) {
        padding-bottom: map.get(s.$c-player-settings, "gap");
        border-bottom: map.get(s.$c-popover, "border") solid map.get(c.$c-popover, "border");
    }
}

.player-settings__label {
    color: map.get(c.$c-player-settings, "label");

    font-size: 0.85em;
}

/* The live rate, while a held Space doubles the setting.
   `visibility` rather than `v-if` or `display: none` — all three hide it, only this one
   keeps its box, and keeping the box is the whole point: the popover is `width: auto`, so a
   readout that came and went would resize the panel under a reader who is holding a key.
   Tabular figures make the reserved width constant across 2×, 4× and 6×.
   It sits BEFORE the bubbles rather than after them, which is the one placement that keeps
   all three rows' controls flush to the same right edge — put it last and this row's bubbles
   sit inboard of the two above, and the panel reads as misaligned rather than annotated.
   The `▸` earns its place there: without it "6× 1× 2× 3×" reads as four options rather than
   a readout beside three, which is precisely the confusion the pill exists to avoid.
   It borrows the CHOSEN option's own ink (`c.$c-option-bubbles` "surface-selected") rather
   than minting a colour: this and the pill are the two things in the row saying "in force",
   and they should say it in the same voice. */

/* The sleep-timer mark, on the top-right corner of the gear.
   Pulled OUTSIDE the trigger's box on both axes rather than sitting within it: the button is
   a small filled pill and a glyph laid over its corner would cross the gear's own teeth,
   where two line drawings at this size become one smudge.
   `pointer-events: none` because it is not a control — the trigger it sits on is, and a mark
   that swallowed the click on its own corner would be its own small bug.
   It borrows the CHOSEN option's ink, the same colour the readout above uses and for the same
   reason: this and the lit bubble are the two things saying "in force", in one voice. */
.player-settings__mark {
    display: flex;
    position: absolute;
    inset-block-start: map.get(s.$c-player-settings, "mark-offset");
    inset-inline-end: map.get(s.$c-player-settings, "mark-offset");

    color: map.get(c.$c-option-bubbles, "surface-selected");

    pointer-events: none;

    .icon {
        --icon-size: #{map.get(s.$c-player-settings, "mark")};
    }
}

.player-settings__live {
    visibility: hidden;

    color: map.get(c.$c-option-bubbles, "surface-selected");

    font-size: 0.85em;
    font-weight: 600;
    font-variant-numeric: tabular-nums;

    &--on {
        visibility: visible;
    }
}

/* The sleep row's countdown, which needs one thing the speed row's readout does not: a width
   that does not depend on what it currently says. "4:12" and "1:00:00" are three characters
   apart, so a single span would resize the panel as the timer crossed ten minutes — under a
   reader who is looking at it, which is the whole thing the reserved box exists to prevent.
   So the hidden sizer holds the longest form open and the value is laid over it. The sizer
   stays `visibility: hidden` in both states; when the parent is hidden the value inherits it,
   and when the parent is shown only the value comes back. */
.player-settings__countdown {
    position: relative;
}

.player-settings__countdown-sizer {
    visibility: hidden;
}

/* Right-aligned, so the clock stays flush against the bubbles as it shortens rather than
   drifting away from them. */
.player-settings__countdown-value {
    position: absolute;
    inset: 0;

    text-align: end;
}
</style>
