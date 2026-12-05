# The Now Playing page

`/now-playing` (route `now-playing`, `NowPlayingController`) — four rows over the live queue, and a
fullscreen party mode over the same three tracks (§5).

Read alongside:

- [`play-queue.md`](play-queue.md) — what the queue holds, how shuffle actually works, and why the stored
  track is as small as it is. Most of the constraints below come from there.
- [`player.md`](player.md) — the element, the transport, background playback.

**The four rows**, each answering a different question: what is playing (the hero), what it sounds like
(the visualiser), what is either side (two cards that step there when pressed), and what is lined up (the
queue).

**Only the first row belongs to this page.** Rows 2–4 are `Components/Player/NowPlayingSection` — the
visualiser, the neighbour pair and the queue, with the box surface and the gaps that hold them apart —
because all three describe *playback* rather than this page, and the guest share page at `/s/{share}`
shows the same three under a hero of its own ([`sharing.md`](sharing.md)).

That block takes one prop, `genres`, and that is the seam: it is the only thing on those three rows that
the queue does not carry, and the only thing a guest cannot be told (the facts endpoint below is behind
`auth`). An absent id reads as a null genre, so the card simply drops the chip. What stays behind on this
page is the hero, the status pill and the fetch — the hero because a page that already has one of its own
has no room for a second, which is exactly the share page's situation.

**The page takes almost no props and probably never will take many.** What it is about — the queue and the
loaded track — lives in the browser, because playback has to survive Inertia swapping pages
(`usePlayerQueue`). Anything the server sends is a second, staler copy of that. The one exception is
argued under *The track's own facts*.

## 1. Prev / next, and what comes next

Ordered mode is free: the next track is `tracks[currentIndex + 1]`, or `tracks[0]` when repeat wraps.

**Shuffle is the whole problem**, because drawing at the moment of the press means there is no next track
until you press next — nothing exists to display beforehand. Three ways out, in ascending order of
change:

| approach | what the page can show | cost |
| --- | --- | --- |
| Say "shuffle" | nothing — a dice glyph, a word | none. Honest, and useless exactly where the readout is most wanted |
| **Pre-draw one ahead** | the next track | one ref plus the reset list; statistically identical |
| Materialise the whole pass | the next several | rewrites the walk and every reset rule argued in play-queue.md |

**The pre-draw is what is built** (`shufflePick` in `usePlayerQueue`, documented there). The pick is drawn
when the *current* track loads, held, and consumed by `next()`, which then draws a replacement. Same bag,
same one draw per step, same distribution.

**The test that can actually fail is worth knowing about**, because most shuffle assertions cannot. They
stub one `Math.random` for the whole test, so a pre-draw and a re-roll at the press agree by construction
and a broken promise sails through. `"plays the promised track even when a re-roll would have picked a
different one"` changes the die *between* the two, and is verified to fail when the promise is removed.

Two things must hold or both transport buttons feel broken, and both are enforced in `usePlayerQueue`:
the **retrace path still wins** over the pre-draw, and the pre-draw is **invalidated by everything that
renumbers rows**.

**The card is not the button.** The whole card still steps the player — that is the point of it,
especially under a thumb — but as a transparent button **stretched over** a plain container rather than as
a `<button>` wrapping the content. The reason is the title: a track title is a heading, and inside a
`<button>` no heading can exist, because ARIA prunes a button's descendants ("children presentational").
An `<h3>` in there satisfies an audit tool and reaches no screen reader — and is invalid HTML besides,
`<button>` taking only phrasing content. So the title is a real `<h3>` (level three: the page's own
sections are h2) and the control lies over it, which is the same inversion `QueueList` makes for its rows.
It brings that pattern's one cost with it: a Playwright action aimed at text *inside* the card is refused,
because the overlay intercepts the pointer — aim at `.neighbour__step`.

## 2. The track's own facts

**The constraint is the stored queue.** `QueueTrack` holds `id`, `name`, `artist`, `album`, `coverUrl`,
`duration`, `href`, `streamUrl` — and nothing else. **No year, no genre, no codec, no bitrate, no size.**
That trim is load-bearing: it takes a stored track from ~374 characters to ~164, which is what moves the
tightest browser's ceiling from roughly 7,000 queued tracks to roughly 16,000
([`play-queue.md`](play-queue.md) → *Storage*).

So the extra facts cannot be added to the queue. That would pay the cost 12,000 times over for something
displayed **one track at a time**. The design instead:

1. The page renders the big display **straight from the queue** — title, cover, artist, album and duration
   are all already in hand, so nothing is ever blank and nothing waits on a request.
2. It asks the server for the remaining facts **for the current track only**, as a partial reload keyed on
   that track's id, re-fired when the loaded track changes.

This is the one place the page takes a prop, and it earns it: the payload is one track's worth, it only
exists while somebody is actually looking at the page, and `SongController` already shapes every one of
those facts.

`App\Services\Player\NowPlayingFacts` returns, per track id: the genre, three URLs, the year, the play
counts and the star rating (null for a chapter, whose book carries the stars — [`ratings.md`](ratings.md)).
The hero draws the rating as the song page does, keyed by the track, so the next song never inherits a
write still waiting for this one. Every one of them is missing from `QueueTrack` for the same reason, and **the links are the
interesting case** — the queue holds artist and album as plain strings, and which pages exist is the
server's to know. A chapter's "album" is its book, so that link leads to the audiobook's page, as the
queue row's own `href` does; the album pages refuse a book with a 404. Absent ids and nulls read the same
way: the line is dropped, and never a dead link.

**The ids are validated in a FormRequest**, and not for tidiness. They go into a `whereIn` against a uuid
column, and Postgres answers a malformed one with `invalid input syntax for type uuid` — a 500 from a
query string anyone can type. **The PHP suite cannot see that**: sqlite compares uuids as strings and
finds nothing.

**The status badge has three states, not two.** "Paused" and "the queue is finished" look identical to the
element — it is stopped either way — but they are entirely different things to a listener: one is waiting
for a press, the other has nothing left to press.

**It reads `queueFinished`, not `hasNext`.** On the LAST track `hasNext` is false however you arrived
there, so a badge keyed on it announces "end of queue" when the listener has simply pressed pause.
`usePlayerAudio` records the real event, in `handleEnded` where `next()` returns false, and clears it on
any `play` or `load`. That moment is the only place the two can be told apart.

The badge sits **beside the "to the song page" link** rather than among the fact tiles, because it
describes the PLAYER rather than the song — among the facts it reads as one more thing about the track.
And it is an OUTLINE pill of the page's own rather than the shared `Badge`, which is built for the
dashboard and brings a filled slab and a `backdrop-filter` with it.

## 3. The EQ visualiser

`Components/Player/Visualizer` over `Composables/useAudioAnalyser`: an `AnalyserNode` fed by a
`MediaElementAudioSourceNode` over the existing `<audio>`, `getByteFrequencyData()` into a canvas. Same
origin, so no CORS and no CSP change; the code is perhaps sixty lines.

**The risk is that routing an element is permanent and global.** `createMediaElementSource()` redirects
that element's output into the graph. `disconnect()` yields silence rather than ordinary playback, and a
second `createMediaElementSource()` on the same element throws. And this app's `<audio>` lives in
`PlayerBar`, in the persistent layout — it survives every navigation and is destroyed only when the queue
empties. **One visit to a page that wires it routes the audio for the rest of the session.**

So "wire it only while the Now Playing page is open" is not an available design. The only true un-route is
to throw the element away and build a new one, which mid-playback means re-setting `src`, re-issuing the
range request, restoring `currentTime` and re-arming the Media Session, with an audible gap.

**The worst case, if a browser suspended the context while the page is hidden:** the music stops, and it
stops in the worst possible way — the element still reports playing, the timeline still advances, the lock
screen still says playing, and there is no sound. Screen-off playback on Android is a headline feature of
this app, so this could not be reasoned about; it had to be measured.

**It was measured, and routed audio survives.** `/dev/audio-probe` (documented in
[`player.md`](player.md)) plays the library's longest track either routed through an `AudioContext` or
direct as a control, and reports wall clock against audio clock. On an Android phone with the screen
locked: **away 215 seconds, audio advanced 215 seconds — played through.** The context was not suspended,
the graph kept pulling, and the audio clock kept perfect pace over three and a half minutes.

**So the analyser is wired directly** — no toggle, no second element, no risk to manage. Two fallbacks
were designed for a negative result and are recorded here rather than deleted, because the reasoning is
what would otherwise be re-derived the next time somebody worries about this:

- **A toggle in the settings popover**, off by default, wired lazily on first enable so a listener who
  never turned it on was never routed. Unnecessary: nobody needs protecting from a hazard that is not
  there, and an off-by-default visualiser is a feature most people would never find.
- **A second, muted `<audio>`** loading the same URL purely to drive the analyser, so the playing element
  was never touched. Unnecessary, and expensive: a full second download of every track, which is cheap on
  a LAN, not cheap on mobile data, and genuinely bad on a 160 MB audiobook chapter — plus two elements
  that drift, so the bars would run slightly out of time.

**What the measurement does and does not cover.** One device, one browser, one lock of three and a half
minutes. That is the right population rather than a thin one: screen-off playback is the requirement, and
this is the phone it has to work on. If the question reopens — a new phone, a browser update, a listener
reporting silence — the probe is how to answer it again, which is why it is a fixture rather than a thing
to delete.

### How it draws

Each bar carries its **own** bottom-up ramp — magenta, violet, blue — so the colour says what the height
says: a quiet bar shows only the warm end, a loud one reaches the cool top.

**The bar count is staggered — 48 / 32 / 24.** One number for every width is the wrong shape: bars get
*thinner*, not fewer, as the row narrows, so 48 across a phone is a smear a couple of pixels wide rather
than a spectrum. The three counts are 100 / 65 / 50 per cent of 48, and **the middle rung is 32 rather
than 31** because the counts have to divide the 96 bins the analyser spreads over — 2, 3 and 4 bins a band
exactly — or bands come out unequal widths and a four-bin bar visibly moves less than the three-bin one
beside it. Measured after: 11.9px a bar at 390px, 23.8px at 900px, 26.6px at 1500px.

**CSS decides the count and JavaScript obeys**, which is the interesting half. The bars are DOM elements,
so only the component can create them — but what the count steps at are the SCSS breakpoints, and a
`matchMedia("(min-width: 768px)")` in TypeScript would be a second copy of `$breakpoints` to keep in
step. So the three counts live in `sizes/components/_visualizer.scss`, the component's stylesheet
publishes the one for this width as `--visualizer-bars`, and `readBarCount` reads it back on mount and on
resize. `useAudioAnalyser` takes the count from the drawer (`setAnalyserBands`) instead of exporting a
constant; the top quarter of the spectrum is dropped by a fraction rather than as a by-product of the
division, so **every count is a coarser reading of the same 96 bins** and a phone does not grow a dead
tail by asking for fewer.

**The row is always shown, and the analyser still is not.** Mounting it only while playing means the
page's four rows become three on every press of pause, with everything below jumping a row and back — so
it stays, and a paused player sees the flat grey baseline, which is what "no signal" already looks like.
But `live` reads the PLAYER as well as the graph, and **activation follows playback rather than the
mount**, for two separate reasons:

- the analyser returns decaying zeros for a moment after a pause, so a paused row would otherwise be a
  line of magenta hairlines — exactly the "very quiet music" the grey exists to be told apart from;
- activating on mount moves the first `createMediaElementSource` into the press that starts the music,
  since with no gesture yet the resume is refused and the routing defers onto the element's next `play`.
  That cost was measurable as a flakier spec.

Following playback also restores the safety claim in full: **open this page and never press play, and your
audio is never routed** — by this page. A ReplayGain boost is the one other thing that routes the element,
under a rule of its own ([`player.md` → *ReplayGain*](player.md#replaygain--levelling-loudness-between-tracks)).

**There is no glow.** There was one, drawn the right way — a single `drop-shadow` over the finished row
rather than 48 box-shadows, which overlap into a hard band where bars are close — and it still read as a
haze the bars sat in rather than as light coming off them. The ramp says everything about level the row
needs to.

**Reduced motion is honoured by not asking at all.** The animation is JavaScript writing a height per
frame, so no media query can stop it — the component declines to activate, renders its idle baseline
permanently, and as a side effect that reader's audio is never routed either. And the baseline is a real
couple of pixels rather than zero: an EQ of no height is an invisible gap that reads as something failing
to load, not as silence.

**No `transition` on the height**, which is the one place in this repo where that is deliberate rather
than an oversight: the value is rewritten every frame from the analyser, so easing it would smooth the
*data* and leave the bars lagging behind what you hear.

**A browser with no Web Audio at all** loses the bars and nothing else — `route()` returns before touching
`AudioContext`, so the element is never routed and playback is untouched.

### What no test can see

**The bars moving.** Playwright launches Chromium **muted**, so the analyser reads zeros however loudly a
file is playing — measured with `live` true, the audio clock advancing normally, and every bar sitting on
its 2% baseline. A browser test can prove the graph is *wired* (`--live` appears only after
`createMediaElementSource` has run against a running context) and never that it produces a spectrum. The
gradient was checked by forcing heights from a stylesheet and looking at it in both themes.

That same run confirms the thing that actually matters: **the audio is unharmed by being routed** —
`paused: false`, the clock advancing, and the queue auto-advancing through tracks with the graph in the
path.

## 4. The queue on the page

A **second presentation, not a second queue**: `Components/PlayQueue/NowPlayingQueue` reads
`usePlayerQueue` and drives `useQueueReorder` exactly as the panel does, and only the drawing differs.
The same split `SiteMenuLinks` and `SiteMenuPopover` make over one `useSiteAreas`.

**Not a second ROW, either.** The argument for a page-specific row is real — the panel is 280px wide and
its row is tuned to the point of having no room for a per-track runtime — and it does not survive contact:
two copies of a row drift, and the first thing to drift is something small and visible, like the remove
glyph. `Components/PlayQueue/QueueList` is the one definition, with a `layout` prop for the only real
difference — the panel is a scroll box, the page is a grid. The class names stay `play-queue__*` on the
page, because a dozen end-to-end specs name them.

**Two columns, read DOWN.** A grid deals its items across by default, so tracks 1 and 2 would be
neighbours and the running order would zig-zag, which for a numbered list is exactly wrong.
`grid-auto-flow: column` over an explicit row count puts the first half in the left column and the second
in the right; the row count is `ceil(n / 2)`, published by the component as `--queue-rows`, because CSS
cannot count children.

A **divider** runs down the middle, as an absolutely-positioned `::after` — a `column-rule` is
multi-column's, not grid's, and no row knows which column it landed in — and only inside the two-column
media query, since a rule down the middle of one column would cut a single list in half. `50%` is exactly
the gap's centre whenever the columns are equal: half of `2col + gap` is `col + gap/2`. The channel is its
own token (24px) rather than the row gap, because at 8px the rule reads as a border stuck to the left
column.

The threshold for two columns is computed rather than written: **two panels' worth of width**, from the
panel's own token. Below it there is one column, which is the fallback on a phone.

**Every track on this page is `minmax(0, 1fr)`, never a bare `1fr`.** `1fr` means `minmax(auto, 1fr)`, and
that `auto` floor is the track's **min-content** width; `white-space: nowrap` makes min-content equal
max-content, so a whole long title becomes a width the column must accommodate rather than something that
ellipsises. The part worth remembering is that the title need not be an unbreakable string — a 54-character
title with no word longer than 15 does it — because **`nowrap` is enough to make any length
unbreakable.**

Measured at a 1280px window, with both grids on this page affected:

| grid | with a bare `1fr` | with `minmax(0, 1fr)` |
| --- | --- | --- |
| the queue's two columns | 1470.75px / 219.64px, list 517px outside its box | 586.5px / 586.5px, no overflow |
| the neighbour pair | 452px / 765px, and 247px off the page at 640px | equal at every width, no overflow |

`now-playing.spec.ts` writes a real long title into both grids and pins equal columns, zero overflow and a
clipped title — a browser fact, since it is track sizing against measured text.

`useQueueReorder` takes the list element as an argument rather than being a singleton, so two mounted
instances each get their own Sortable over their own `<ol>` — and both go through the one `reorder()`,
which is what keeps them agreeing.

## 5. Party mode

A primary button in the hero opens `pages/NowPlaying/PartyMode`: the page gone fullscreen, a
visualiser filling the screen, and over it a box naming the previous track, what is playing and what
comes next — the same three tracks, with the same facts, as the page.

**Three owners, and the overlay only arranges them.** `usePartyScreen` holds everything asked of the
SCREEN (fullscreen, the wake lock, the inert page behind, the idle pointer, handing focus back);
`useVisualizer` holds the PICTURE (the audio tap, the analysis, the loop, the plugin); the tracks are
`usePlayerQueue`'s, drawn by `PartyTrack`, whose chips come from the same `trackFacts` the neighbour
cards use — two layouts, one definition of what a card says about a track.

**Fullscreen is an enhancement.** The overlay is a fixed layer over the viewport whether or not the
browser grants fullscreen (iPhone Safari only grants it to `<video>`); fullscreen only removes the
browser's chrome. It is asked for in `onMounted`, which runs inside the click that rendered the
overlay — the user activation fullscreen requires. **Leaving fullscreen by any route ends the party**:
Escape in fullscreen is consumed by the browser before the page sees it, so `fullscreenchange` is the
only place that press can be heard. The overlay is not a `<dialog>`, because the Fullscreen spec
refuses one; it carries `role="dialog"` and makes every sibling of itself `inert` instead.

**Focus goes back to the button only after fullscreen has ended.** While an element is fullscreen,
Chromium treats the rest of the document as inert on its own — measured: a `focus()` sent to the page
before the exit completes is refused and focus falls to `<body>`. So the restore waits on
`exitFullscreen()`.

**The wake lock** is what keeps a phone on a speaker from locking after half a minute. The browser
drops it whenever the tab is hidden, so it is taken again on `visibilitychange`.

**The box stands in for the player bar**, which fullscreen does not draw: previous and next step the
queue, the current entry plays or pauses, and the player's own shortcuts still work because they
listen on the window. **Except the three that open the page's own UI** — `Q` (the queue panel), `/`
and ⌘K (search): their popovers live in the inert page, and `inert` does not stop `showPopover()`, so
they would open in the top layer over the party, unable to take focus, with every typed letter falling
through to the player's keymap. A capture listener swallows exactly those while the party is open. It has no `backdrop-filter` — a blur over a canvas repainting every frame is
recomputed every frame, the most expensive thing on a phone's screen — just a denser tint.

### The audio: a second reader on the one graph

The bars' analyser reads a 256-sample window, which keeps them attached to the music and makes a bin
~187 Hz wide — the whole bass in one bin. Party mode wants to tell a kick from a bass line, so it
reads **2,048 samples through an AnalyserNode of its own** (`openAudioTap` in `useAudioAnalyser`).
Only `createMediaElementSource` is one-shot; the source node it returns can feed any number of
analysers, so the tap hangs off the same source and **routes nothing new**. It is not connected
onwards: an analyser with a connected input is pulled by the graph regardless, and joining it to the
destination would play the music twice. Releasing it disconnects that one connection by name — a
bare `disconnect()` on the source would cut the speakers.

**Reduced motion opens a still picture and never opens a tap**, so the party, like the bars, never
routes that reader's audio.

`audioFrame` turns each reading into what every visualiser draws from: 64 **log-spaced** bands from
40 Hz to 16 kHz (linear bands put half the picture above 10 kHz), bass / mid / treble split at 160 Hz
and 2.5 kHz, a level from the waveform's RMS, and a **beat** — an onset of the bass against its own
running average, never re-lit within 0.35s. That limit is not taste: a visualiser brightens on the
beat, and more than three flashes a second fails WCAG 2.3.1. Every level rises fast and falls slowly,
integrated from the clock rather than counted in frames, so a 120 Hz screen and a throttled phone feel
the same.

### Visualisers are plugins

`visualizers.ts` is the contract and the registry — the same shape as `SearchKind`: a plugin is
handed a canvas and a palette, and once a frame an `AudioFrame` and a clock, and draws. It never sees
fullscreen, playback or the analyser, so it cannot get them wrong. **Adding one is a module and a line
in `VISUALIZERS`**; the picker lists it by itself, under the name `nowPlaying.party.visualizers.<id>`
gives it (a unit test fails if either catalog lacks one). Each plugin is a dynamic `import()` and its
own chunk of a few kilobytes, so the page pays for none until a party opens, and then only for the one
on screen.

**The picker opens on "random"**: a visualiser picked at random, replaced by another every three
minutes of the party's own clock (which stops while the tab is hidden), never the same one twice in a
row. Choosing one by name holds it. The choice is kept in this browser's storage, so the next party
opens the way the last was left; where storage is refused it opens on random. The picker is the app's
own `Select`, centred above the three track entries (the exit has the corner to itself), whose menu
is a popover inside the overlay — so it opens in the top layer above the fullscreen element, outside
the inert page, and flips upward at the bottom of the screen.

**Most plugins are one fragment shader.** `Shader/shaderPlugin` turns a shader and a little state of
its own into a plugin, and owns everything else — the context, compiling with the driver's errors,
the common uniforms (resolution, clock, the four energies, the beat, the palette), lost contexts, and
the GPU objects a plugin's state owns. `Shader/glsl` holds what every shader shares, and two of those
are rules rather than helpers: `ramp`, the bars' magenta → violet → blue, and `finish`, the only place
a beat may brighten a picture — by a tenth at most, and the beat itself is rate-limited. State that
must stay smooth for hours (a scroll, a flow) is integrated on the CPU as a double and wrapped to a
period it repeats on before it reaches a float32 shader.

**Plugins are built into the app, never loaded at runtime.** Running someone else's JavaScript on an
authenticated, internet-facing origin is cross-site scripting by design, and the production CSP
(`script-src 'self'`) refuses it anyway. A visualiser that others could supply safely would be data —
a fragment shader against the fixed set of uniforms above — not code. MilkDrop presets through
`butterchurn` would fit the contract as one plugin, but compile each preset's equations at runtime,
which the CSP would have to allow (`'unsafe-eval'`, or `'wasm-unsafe-eval'` for a WebAssembly build).

**The palette comes from tokens**, not from the plugin: `colors/components/_party-mode.scss` is
published as custom properties on the overlay and read back through a probe element's computed
`color` (a custom property computes to whatever text was written; `color` always computes to `rgb()`).
A plugin may blend between those colours, never introduce one. Party mode is always dark, so the
tokens are dark values and the overlay sets `color-scheme: dark`.

**The host decides the resolution**: one drawing-buffer pixel per CSS pixel at most, scaled into a
budget of ~1.4 million pixels, and stepped down once (never back up) if frames average under 25 a
second. Not under 30: a TV at 30 Hz, or a browser saving power, caps the frame rate with the GPU idle,
and that is not a picture too heavy to draw. A full-screen shader costs per pixel, and a phone's 3×
display or a 4K monitor is millions of pixels of glow nobody can tell from a third as many.

### The winding tube

Both tunnels fly down the same tube (`WindingTube/`). Depth is inversely proportional to the distance
from the centre, so every pixel works out which piece of wall it sees from where it is on the screen.

**The tube winds.** Its centre line is two sines per axis with wavenumbers that share no simple
ratio, and phases rolled afresh for every party, so the bends never settle into a pattern and no two
flights wind alike. The path is taken relative to the camera's own position and heading, so the near
rings stay centred and it is the far end that swings away.

A plain polar tunnel gets depth from the radius in one step; a winding one cannot, and **solving it
per pixel is the wrong approach**. Around a bend, one line of sight crosses the tube more than once
(the near wall on the outside of the bend, and the far tube behind it), and an iterative solve finds
whichever crossing its first guess falls towards. Drawn, the pixels that pick the far one are a
worm wriggling at the end of the tunnel. So the renderer samples the path once a frame on the CPU,
in double precision: forty rings from just ahead of the camera to its far end, each a circle on the
screen (`pathCentres`). Each pixel walks them from near to far and stops at the first ring it lies
outside of, which is where its line of sight leaves the tube: the nearest wall, the one you see.
Between that ring and the last one containing it, the crossing is interpolated, and interpolating the
ring's radius linearly is exact for a straight tube, since its size goes as one over its depth. That
walk costs the shader no trigonometry at all. Computing the path from the unwrapped travel also
matters, because a shader's travel is wrapped once a lap and a path taken from it would snap back to
its first bend.

### The seven visualisers

**EQ warp** (`EQWarp/`) — the tube's walls are the spectrum, fixed in space. Each frame writes the
current spectrum as a row of a 256-row texture at the far end; the camera flies through what was
written. Round the tube is pitch — mirrored, bass on the floor and treble on the roof — and along it
is time, so the rings rushing past are the last few seconds of the song. The texture is a ring buffer
indexed by **world distance**, not time, which keeps the walls still while the speed changes. Three
numbers in `tunnelMath` are constraints rather than taste: the ring length must divide the buffer's
length **exactly in binary** (0.25 does; 0.2 divides 8 only in decimal and leaves a seam once a lap
in a float32 shader), the spawn depth must stay inside both the buffer and the tube's sampled length,
and the travel is wrapped on the CPU.

**Warp tunnel** (`WarpTunnel/`) — the same tube with no grid: streaks of light stream past, dense
stars shoot by, the far end dissolves into a bright exit, and it is fast even in silence. The streaks
are noise stretched along the tube and **periodic both ways** — round it, so the angle's wrap has no
seam, and along it, so the travel can be wrapped without the pattern jumping; each fbm octave doubles
frequency and period exactly, which keeps every octave periodic too.

**Synthwave horizon** (`Synthwave/`) — a neon grid floor running to the horizon, a striped sun
sinking behind mountains, stars over a violet haze. The mountains are the spectrum (bass at the
screen's edges, treble low in the middle so the sun shows), smoothed on the CPU — quick to rise, slow
to fall — because a range that jitters every frame reads as noise rather than terrain.

**Julia fractal** (`Julia/`) — chosen over a Mandelbrot zoom, which on a GPU ends after fifteen or
twenty seconds when a float32 runs out of digits. A Julia set never zooms; its shape is decided by one
constant, and moving that constant gives endless change at a fixed cost. **The constant rides the edge
of the Mandelbrot set's main cardioid**, where every Julia set is connected and detailed: a plain
circle of constants crosses regions whose sets are scattered dust, which is an almost black screen.

**Echo rings** (`Feedback/`) — each frame redraws the last one slightly zoomed, turned and faded,
and draws the live waveform over it as a ring, so the rings echo outward. Two passes over two textures
(not a `shaderPlugin`); what the display pass adds is never fed back, so the beat's lift cannot
compound. Eight-bit channels never quite reach black under a multiplicative decay, so the feedback
pass also subtracts a fraction of a step, which is what lets a trail end.

**Plasma** (`Plasma/`) — interfering sines through the ramp, dimmed most of the way towards empty
space, because a full-strength plasma fills the screen with the brightest colours in the palette. Every
wave advances by a whole multiple of one phase wrapped at a full turn, so it stays smooth for hours.

**Nebula** (`Nebula/`) — space first, gas second: three layers of twinkling stars, and over them a
cloud ADDED as light, thin enough to see stars through, broken into wisps and cut by dark dust lanes.
The cloud is warped ONCE, gently — warped deeper, its shapes fold into each other and read as stirred
goo — and biased towards the middle of the screen, so wherever the drift has wandered there is a
nebula to look at. The bass, mids and treble each light a colour of the gas. The heaviest picture
after the fractal (five fbm evaluations a pixel).

### What no test can see

As with the bars, **the picture's response to music**: Chromium runs muted under Playwright. What the
browser test does prove is that **every** visualiser's shader **compiles and links** in a real
engine — each is chosen through the picker, and `data-visualizer="running"` is set only after its
program built; a planted GLSL typo turns it into `unsupported` — that fullscreen is granted and left,
and that playback is unharmed by the second analyser.

## What is deliberately absent

- **A large transport of its own.** The `PlayerBar` is on screen the whole time, and a second set of
  controls would be two places to press play. Worth revisiting only if the bar proves too small on a
  phone. Party mode is the one exception, because fullscreen draws only the overlay: there the three
  track entries are the transport.
- **More facts** — disc/track position, technical details. All available from `SongController`'s shape and
  all one line each; left out because a listening page is not an inspection page.
