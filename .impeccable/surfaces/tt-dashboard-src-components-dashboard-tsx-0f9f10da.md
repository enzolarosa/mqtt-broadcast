---
version: 1
slug: "tt-dashboard-src-components-dashboard-tsx-0f9f10da"
primary_target: "resources/js/mqtt-dashboard/src/components/Dashboard.tsx"
related_targets: ["resources/css/mqtt-dashboard.css","resources/views/dashboard.blade.php"]
---

# Dashboard

Mode: Operate. Audience: an alerted developer, a developer building locally, an operations team watching all day. Task: see whether messages flow on every connection and, if not, where they stopped; then retry or delete the messages that failed.

Constraints: one connection or many; message logging may be off; heartbeat is the only proof of life; no external assets. Bulk retry and every deletion ask first, naming the count and the connection.

## Direction contract

THESIS: All connections share one time axis, like a railway operating diagram, so an outage is a line that ends. It refuses the row of number cards.

OWN-WORLD: Dispatcher's graph paper: pale green-white ground, deep railway green header and ink, fine vertical minute rules, thin coloured lines that end in a round dot. Red is only for trouble. Barlow, with aligned figures. No cards, no shadows.

STORY: The headline names the connection in trouble and since when. The graph shows where its line ends. The facts beside it give heartbeat, last message, rate and failures, and lead to the messages and the failed list.

FIRST VIEWPORT: Green bar with name, Connections, Messages, Failed. Below it the headline sentence at 28px. Then the graph, about 70% wide, one lane per connection, troubled ones first, with the facts for each lane aligned at its right. Latest messages follow under the graph. Primary action: the failed count of a lane.

FORM: Train graph, first on the ordered list, taken by the user as the pick card over the rolled candidate four. seed:c3998dab4c12ff17

FINISH: unreviewed and undocumented is unfinished; this build ends with the finish review, the verdict, DESIGN.md, and every shipping raster carrying its provenance
