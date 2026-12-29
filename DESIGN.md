---
name: MQTT Broadcast
description: A dispatcher's train graph for MQTT connections, where an outage is a line that ends.
colors:
  ground: "#f4f7f5"
  raised: "#e6ede9"
  ink: "#1b4332"
  muted: "#47604f"
  rule: "#c9d6cf"
  control: "#6f8a7c"
  bar: "#1b4332"
  on-bar: "#ffffff"
  accent: "#d4a373"
  trouble: "#b80d25"
  line-0: "#1b4332"
  line-1: "#2464a8"
  line-2: "#6a4a9e"
  line-3: "#85560a"
  ground-dark: "#0d1713"
  raised-dark: "#182821"
  ink-dark: "#e1ebe6"
  muted-dark: "#9db3a8"
  rule-dark: "#25382f"
  control-dark: "#6c8579"
  trouble-dark: "#ff8f8c"
  line-0-dark: "#7fcba6"
  line-1-dark: "#86b6ea"
  line-2-dark: "#bda6ee"
  line-3-dark: "#ddb15e"
typography:
  headline:
    fontFamily: "Barlow, system-ui, sans-serif"
    fontSize: "1.75rem"
    fontWeight: 700
    lineHeight: 1.25
  title:
    fontFamily: "Barlow, system-ui, sans-serif"
    fontSize: "1.25rem"
    fontWeight: 700
    lineHeight: 1.4
  name:
    fontFamily: "Barlow, system-ui, sans-serif"
    fontSize: "1.125rem"
    fontWeight: 700
    lineHeight: 1.25
  body:
    fontFamily: "Barlow, system-ui, sans-serif"
    fontSize: "1rem"
    fontWeight: 400
    lineHeight: 1.45
    fontFeature: "tnum"
  fact:
    fontFamily: "Barlow, system-ui, sans-serif"
    fontSize: "0.9375rem"
    fontWeight: 400
    lineHeight: 1.45
  label:
    fontFamily: "Barlow, system-ui, sans-serif"
    fontSize: "0.875rem"
    fontWeight: 400
    lineHeight: 1.43
  code:
    fontFamily: "ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace"
    fontSize: "0.875rem"
    fontWeight: 400
    lineHeight: 1.43
rounded:
  base: "4px"
  full: "9999px"
spacing:
  control-gap: "12px"
  gutter-narrow: "16px"
  column-gap: "24px"
  page-top: "28px"
  gutter: "32px"
  section: "48px"
components:
  button:
    backgroundColor: "transparent"
    textColor: "{colors.ink}"
    rounded: "{rounded.base}"
    padding: "0 12px"
    height: "36px"
  button-hover:
    backgroundColor: "{colors.raised}"
  button-touch:
    padding: "0 16px"
    height: "44px"
  button-primary:
    backgroundColor: "{colors.ink}"
    textColor: "{colors.ground}"
    rounded: "{rounded.base}"
    padding: "0 12px"
    height: "36px"
  button-danger:
    backgroundColor: "transparent"
    textColor: "{colors.trouble}"
    rounded: "{rounded.base}"
    padding: "0 12px"
    height: "36px"
  field:
    backgroundColor: "{colors.ground}"
    textColor: "{colors.ink}"
    rounded: "{rounded.base}"
    padding: "0 12px"
    height: "36px"
  payload:
    backgroundColor: "{colors.raised}"
    typography: "{typography.code}"
    rounded: "{rounded.base}"
    padding: "12px"
  dialog:
    backgroundColor: "{colors.ground}"
    textColor: "{colors.ink}"
    rounded: "{rounded.base}"
    padding: "24px"
    width: "min(32rem, 100vw - 2rem)"
---

# Design System: MQTT Broadcast

## Overview

**Creative North Star: "The Dispatcher's Train Graph"**

The page is a railway operating diagram: every connection is a line on one shared time axis. Pale green-white paper, deep railway green ink, fine vertical minute rules. Reading across a lane gives the history of a connection; reading down a time gives the state of all of them.

It is a tool for operating, so it states facts in plain sentences and keeps controls quiet. Structure comes from hairlines and alignment. Light and dark themes are equal; the page follows the system until the user chooses.

**Key Characteristics:**
- One time axis shared by every connection
- Colour names a connection; red names trouble
- Hairline rows on one ground, no cards and no shadows
- Barlow with aligned figures, monospace only for code and payloads
- Sentences for state, with an icon and words beside every colour

## Colors

Green-tinted neutrals carry the page; four line colours and one red carry meaning. Tokens ending in `-dark` replace their counterpart in the dark theme.

### Primary
- **Railway Green** (`ink`, `bar`): Text, the primary button, the graph readout and the header. The header stays the same green in both themes with white text; ink turns pale in dark.
- **Sand** (`accent`): The current page in the header, and the primary button in the dark theme. Only on dark surfaces: on the light ground it has a contrast of 2:1.

### Secondary
- **Line colours** (`line-0` green, `line-1` blue, `line-2` violet, `line-3` ochre): The name, line, heartbeat and end dot of a connection. Assigned by the alphabetical position of the name, repeating after four, so sorting lanes by trouble does not recolour them.

### Tertiary
- **Signal Red** (`trouble`): Missing or late heartbeats, failed messages and their reasons, errors, and the confirming button of a deletion.

### Neutral
- **Graph Paper** (`ground`): The page, fields, dialog and the backing of labels placed over the graph.
- **Pressed Paper** (`raised`): Hover fill, payload blocks and loading placeholders.
- **Faded Ink** (`muted`): Hosts, axis times, field labels, payload previews, secondary facts.
- **Minute Rule** (`rule`): Graph rules and row dividers. Decorative only, never the edge of a control.
- **Control Edge** (`control`): Borders of buttons, fields, dialog and success notices; at least 3:1 on the ground.

### Named Rules
**The Signal Red Rule.** Red appears only for trouble and for the confirmation step of a deletion. A resting Delete button is neutral.

**The Named Line Rule.** A line colour belongs to a connection name, not to a rank or a state. Trouble is the only thing that overrides it.

**The Words Too Rule.** State is never shown by colour alone: it has a sentence, or an icon and a label.

## Typography

**Body Font:** Barlow (with system-ui, sans-serif), self-hosted in 400, 600 and 700
**Mono Font:** the system monospace stack

**Character:** A plain signage sans in a narrow size range; weight does more than size. Figures are tabular everywhere.

### Hierarchy
- **Headline** (700, 1.75rem, 1.25): The one sentence at the top of a view. Red when it reports trouble.
- **Title** (700, 1.25rem, 1.4): Section and dialog headings; dialogs use 1.25 line height.
- **Name** (700, 1.125rem, 1.25): Connection names and the stop label in the graph. Failed topics use 600.
- **Body** (400, 1rem, 1.45): Sentences and lists; 65ch to 75ch at most. 600 for topics, states, links to failures and buttons.
- **Fact** (400, 0.9375rem, 1.45): The facts beside a lane and the metadata of a failed message.
- **Label** (400, 0.875rem, 1.43): Axis times, legend, hosts, field labels. Sentence case.
- **Code** (400, 0.875rem, 1.43): Commands, configuration keys, payloads, exceptions.

## Layout

One column, at most 90rem wide, with 16px side gutters (32px from 640px) and 28px above the headline. Sections are 48px apart; rows are divided by one hairline.

Every lane and the time axis share one grid: name (9.5rem), plot (the rest), facts (17rem), 24px apart. From 768px to 1023px the facts move under the plot. Below 768px name, plot and facts stack at full width. The axis sticks to the top while lanes scroll. Plots are at least 112px high, or 64px when there are more than six connections.

Axis times show every 15 minutes, and every 5 from 1280px. The one-minute rules appear from 768px. Below 640px the navigation takes its own row in the header.

Long names, topics and hosts wrap anywhere; previews truncate to one line, and the full payload opens in place.

### Named Rules
**The One Axis Rule.** Every lane uses the same column grid, so the same time is at the same horizontal position in all of them.

**The Finger Rule.** Buttons, fields and navigation are at least 44px high below 640px and on any coarse pointer. Buttons and fields drop to 36px only on wider screens with a fine pointer.

## Elevation & Depth

Flat. There are no shadows; hairlines separate rows and the raised tone marks hover and payloads. The confirmation dialog is the only layer above the page, separated by a 50% black backdrop and a control-coloured border.

## Shapes

Controls, notices, payloads and the dialog have slightly eased corners (4px). Rows and lanes have no box. The 12px round dot is reserved for the end of a graph line. Icons are 16px outlined strokes beside a label; the theme button alone uses a 20px icon without text, with an accessible name.

## Components

### Buttons
- **Shape:** 1px control-coloured border, 4px corners, 600 weight, 36px high with 12px sides (44px and 16px below 640px).
- **Default:** Transparent; fills with the raised tone on hover. Disabled uses muted text and a rule-coloured border.
- **Primary:** Ink fill (sand in the dark theme), ground text, 90% opacity on hover. Used for the confirming button of a dialog.
- **Danger:** Red text and border. Used only for the button that confirms a deletion.
- **Focus:** 2px outline, 2px away, contrasting with the surface around the control.
- **Motion:** Colour changes take 150ms; reduced motion removes all transitions.

### Inputs / Fields
Ground fill, control-coloured border, 4px corners, the same heights as buttons. The label sits above in muted label type. Same focus outline as buttons.

### Navigation
Header links in white, 600 weight. The current page is sand with a 2px underline; hover adds a thinner one. The Failed link carries its count as plain text.

### Lists
Rows on the ground with a hairline above each. A message row fills with the raised tone on hover, turns its chevron when open and shows the payload under it.

### Notices
The result of an action: icon and sentence in a bordered box, control-coloured for success, red for failure. Loading errors are a red sentence, the reason and a Try again button.

### Confirmation
Bulk retries and bulk deletions open a dialog whose title and button name the count, with the connections listed; deletions of one message confirm in the row. The safe choice has the focus first.

### Connection lane
The signature. A 2.5px line shows messages per minute on its own scale; a 1px line at the foot shows the time with a heartbeat; a 12px dot closes the line. Rules are 1px every minute and five minutes, 2px every fifteen. A connection in trouble turns red and moves to the top; if it stopped within the hour, "stopped" and the time stand beside the dot. Pointing at a plot draws an ink cursor with the time and count.

**The Ending Line Rule.** An outage is a line that ends. Never draw a line past the data, and never bridge a stop to the present.

## Do's and Don'ts

### Do:
- **Do** name the connection and the time in the headline before showing any detail.
- **Do** keep the last data on screen when updates stop, and label states with the time they were seen.
- **Do** define colours in both themes, with text at 4.5:1 or more and control edges at 3:1 or more.
- **Do** put new per-connection data in the lane grid, aligned to the shared axis.
- **Do** write state and results as full sentences.

### Don't:
- **Don't** use red for emphasis, branding or a resting Delete button.
- **Don't** replace the graph with a row of number cards.
- **Don't** wrap sections in cards or add shadows.
- **Don't** load fonts, icons or styles from another host.
- **Don't** use a line colour for anything other than a connection.
