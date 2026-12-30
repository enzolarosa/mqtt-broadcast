# Dashboard Frontend (React SPA)

## Overview

The dashboard shows whether every MQTT connection is alive, what it received in the last hour, and which messages could not be published. It is a React 19 single page application, served by `resources/views/dashboard.blade.php`, built with Vite and styled with Tailwind CSS. It only talks to the API described in [http-api-reference.md](http-api-reference.md) and polls it, so it needs no WebSocket server.

## Pages

The page is taken from the URL hash, so a page and its filter can be linked and the back button works.

| Hash | Page | Data |
|---|---|---|
| `#connections` (default) | One lane per connection on a shared time axis, the latest messages, the busiest topics, memory and queue | `/connections`, `/messages`, `/topics`, `/stats` |
| `#messages?connection=name` | Stored messages, filtered by connection and topic | `/messages` |
| `#failed?connection=name` | Messages that could not be published, with retry and delete | `/failed-jobs`, `/connections` |

## Rules

- **The heartbeat is the only proof of health.** A connection without a recent heartbeat is in trouble, whatever else is known about it. The states are computed by `ConnectionController`.
- **Outdated data is never shown as current.** After three missed refreshes the headline says since when there is no update, and each lane shows its state with the time at which it was seen.
- **Red means trouble**, or the last step of a deletion. A line keeps the colour of its connection name otherwise.
- **Bulk retries and all deletions ask first**, with the count and the connection. A single retry does not.
- **Counts do not need message logging.** Without it only the contents of the messages are missing.

## Source Layout

All paths are relative to `resources/js/mqtt-dashboard/src`.

| File | Responsibility |
|---|---|
| `components/Dashboard.tsx` | Header, page selection, headline, recovery instruction |
| `components/ConnectionGraph.tsx` | Lanes, time axis, readout of one minute |
| `components/Messages.tsx` | Message list and filters, busiest topics. Updates wait while a message is open |
| `components/Topics.tsx` | Followed and hidden topics, with the message that offers to undo |
| `components/FailedMessages.tsx` | Failed messages, retry, delete |
| `components/ConfirmDialog.tsx`, `Notice.tsx`, `StateLabel.tsx`, `ThemeToggle.tsx` | Shared parts |
| `hooks/usePolling.ts` | Loads now and at every interval, pauses in a hidden tab, keeps the last data when a refresh fails |
| `hooks/useDashboard.ts` | One hook per API resource |
| `hooks/useRoute.ts` | Reads and builds the hash |
| `hooks/useTheme.ts` | Light and dark theme, stored in `localStorage` as `mqtt-dashboard-theme` |
| `lib/health.ts` | State labels, order of the connections, headline |
| `lib/api.ts` | Axios client and error texts |

The design tokens are in `resources/css/mqtt-dashboard.css` and `tailwind.config.js`. The Barlow font is included in the CSS, so the dashboard loads nothing from other servers.

## Configuration

The Blade template passes these values in `window.mqttBroadcast`:

| Property | Source |
|---|---|
| `apiUrl` | `mqtt-broadcast.path` |
| `loggingEnabled` | `mqtt-broadcast.logs.enable` |
| `refreshInterval` | 5000 ms |

## Build

```bash
npm install
npm run dev     # development
npm run build   # writes public/vendor/mqtt-broadcast, which is committed
```

Applications receive a new build with `php artisan vendor:publish --tag=mqtt-broadcast-assets --force`.
