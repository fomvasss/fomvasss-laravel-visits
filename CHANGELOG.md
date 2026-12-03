# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [Unreleased]

## [0.16.1] - 2026-12-03

### Fixed
- `inheritFrom` (in `track()` and `identify()`) found nothing while the earlier event was still in the queue: an API checkout a second after the cart was created, from a client that sends no visitor id, went to a new anonymous visitor and the customer stayed unlinked. `track()` now remembers the visitor id of its model and event name in the cache for a day, and `inheritFrom` reads it before looking up stored events

## [0.16.0] - 2026-12-03

### Added
- `Visits::identify($user, $eventable, $inheritFrom)` — the same inheritance as `track()`: a request without its own identity (an API checkout of a frontend that sends no `X-Visitor-Id`) links the visitor of the model's earlier event

### Fixed
- `Visits::identify()` did nothing when the visitor's row didn't exist yet — a guest checking out seconds after landing, while the first `RecordVisitJob` was still queued, stayed unlinked from the user it was matched to. The link is now queued (`IdentifyVisitorJob` on the visits connection and queue, retried until the row appears) when the request carries an identity signal

## [0.15.0] - 2026-12-03

### Added
- `visits.internal_hosts` — hosts whose referrer is navigation inside your own site, e.g. a frontend on another origin that calls this backend's API

### Changed
- A referrer from the site's own host — the host of the request, of the page reported by the JS beacon, or listed in `visits.internal_hosts` — is no longer stored. A session opened by a click inside the site after the session timeout recorded the site itself as the referrer (`referrer_host` = your domain), and an order placed in it was attributed to your own domain instead of falling back to the visitor's first touch

## [0.14.1] - 2026-12-02

### Fixed
- `TrackVisit` recorded requests the page makes itself — a `fetch()` for a CSRF token, an AJAX cart widget — as page views, with the page as their referrer and the endpoint as the landing page. On a page served from a full-page cache such a request also raced the JS beacon to create the visitor, and the cookie could end up pointing to a different visitor than the beacon's, so a later order lost the campaign the beacon recorded. Only document loads are tracked now: `Sec-Fetch-Dest` `document`/`iframe`/`frame`, or — without that header, which browsers send only to secure origins — a non-XHR request with `text/html` in `Accept`. A client sending `Accept: */*` (curl by default) is no longer tracked by `TrackVisit` over plain HTTP

## [0.14.0] - 2026-12-02

### Added
- Attribution stored on the converted model: implement `StoresVisitAttribution` with the `HasVisitAttribution` trait on a model (`Order`) and add a JSON column (`attribution` by default). On its first matching conversion (`$visitAttributionEvents`, default any) the package writes a snapshot of where the visitor came from — the session's UTM, `ref`, referrer, landing page, click IDs, device and country on the top level, the visitor's first touch under `first`. A later conversion (e.g. `order.paid` from a webhook) doesn't overwrite it; the copy survives `visits:prune`
- `Visits::attributionFor($model, $event)` — the same snapshot computed from stored events without saving, e.g. to backfill models converted before the column existed

## [0.13.9] - 2026-10-07

### Fixed
- The dashboard still defaulted to tenant `''` on an install with tenants when an aggregation run before the first visitor had written zero rollups for `''`. Tenants with only zero rollups are now ignored for the default and the selector

## [0.13.8] - 2026-10-07

### Fixed
- A login on a visitor's very first request (before its row existed) never fired `VisitorIdentified`: the merge found no row, and the job that linked the user later didn't fire it. `RecordVisitJob` now fires `VisitorIdentified` when it links a visitor that had no user — once, also for users authenticated by token without a `Login` event

## [0.13.7] - 2026-10-07

### Fixed
- `Visits::track(..., inheritFrom: ...)` from a payment webhook, after the visitor's session had timed out, opened a new session with the provider's IP, geo and User-Agent and overwrote the visitor's last-known geo and device with them; a provider User-Agent detected as a bot also marked the event as bot traffic. An inherited event now joins the visitor's most recent session, takes its bot flag and changes nothing on the visitor

## [0.13.6] - 2026-10-07

### Fixed
- `visits.enabled = false` left the dashboard and `/visits/whoami` registered and `Visits::whoami()` working, though the switch is documented as turning the whole package off. They are now off too; `POST /visits/collect` stays and answers `{"visitor_id": null}`

## [0.13.5] - 2026-10-07

### Fixed
- Overview and Campaigns without `?tenant=` showed tenant `''`. When every visitor had one non-empty tenant, the selector was hidden and both pages showed zeros. They now default to `''` only if it has rollups, otherwise to the first tenant that has

## [0.13.4] - 2026-10-07

### Fixed
- The package schedule (`schedule.enabled`) ran its commands on every server that runs `schedule:run`, and a slow `visits:aggregate` could overlap the next run. Every command now uses `withoutOverlapping()` and `onOneServer()`; the latter needs a cache store with atomic locks shared by all servers

## [0.13.3] - 2026-10-07

### Fixed
- `visits:aggregate` for a day whose raw rows `visits:prune` had deleted replaced that day's rollups with zeros. Days older than `retention_days` are now skipped with a warning; `--force` recomputes them

## [0.13.2] - 2026-10-07

### Fixed
- A signed-in user sending another visitor's id (`X-Visitor-Id`, `visitor_id`) moved that visitor row to their own account on any tracked request. A tracked request now only links a visitor that has no user yet; `Login` and `Visits::identify()` still relink, as before

## [0.13.1] - 2026-10-07

### Fixed
- UTM/`ref` values, `search_term`, the event `path` and the `name` passed to `Visits::track()` longer than 255 characters failed the job on a database in strict mode, and the visit was lost. They are now cut to the column length, like the referrer

## [0.13.0] - 2026-10-07

### Changed
- `visits.js`: `autoTrackPageView` is off by default. With the `TrackVisit` middleware active every page load was counted twice. Set `window.VisitsConfig = { autoTrackPageView: true }` where the beacon is the only page-view tracking. Re-publish the script (`vendor:publish --tag=visits-assets --force`)

### Fixed
- Sessions opened by the JS beacon lost attribution: UTM, `ref` and click IDs were read from the collect request's query and the referrer was the page itself. They now come from the query of the reported `url` and from `document.referrer`, sent as the new `referrer` field of `POST /visits/collect`. A query appended to the endpoint still counts; `url` wins on conflicts

## [0.12.2] - 2026-09-21

### Fixed
- `browser_language` no longer stores `*` (the "any language" wildcard some HTTP clients and webviews send in `Accept-Language`) — the first real language from the header is used instead, or `null` if there is none. Tags that don't fit the column are skipped the same way.

## [0.12.1] - 2026-08-22

### Fixed
- A visitor's first two requests arriving together (a page and its XHR, two tabs, a prefetch) no longer lose one of them: both jobs found no visitor row and both inserted, and the unique token index turned the loser into a failed job. Resolving the visitor is a single atomic statement now, so the loser gets the winner's row back and its page view is still recorded.

## [0.12.0] - 2026-08-09

### Added
- `storage/*` added to the default `exclude_paths` — the `storage.local` route (`Storage::url()` fallback when the public disk isn't symlinked/proxied directly by the webserver) is present in effectively every Laravel app and isn't a real page view.

### Fixed
- `RecordVisitJob` now truncates the referrer URL/host to the `first_referrer_url`/`first_referrer_host` (`Visitor`) and `referrer_url`/`referrer_host` (`Session`) column lengths before saving. A long enough `Referer` header (easily produced by an embedded widget that packs its full config into its own URL) previously threw `SQLSTATE[22001]: Data too long`, dropping the whole visit.

## [0.11.0] - 2026-07-28

### Changed
- Visitor identifier format switched from a 40-char random string to a UUID; `visitor_id.format_regex` now enforces the standard UUID format. Anticipates visitor IDs arriving from external systems (which commonly already use UUIDs) — changed now, while still pre-1.0, before any production data accumulates.

### Added
- `token_resolver` config key — override `TokenResolver` with your own subclass (same override pattern as `models`); the override is picked up consistently everywhere the package resolves a visitor token

## [0.10.0] - 2026-07-27

### Added
- `HasVisits::firstVisitorProfile()`/`latestVisitorProfile()` — relations resolving to the earliest/most-recently-active `Visitor` linked to a host model, alongside the existing `latestVisitEvent()`
- `HasVisits::firstVisitEvent(?string $name = null)` — the earliest-event counterpart to `latestVisitEvent()`
- `Visitor::firstSession()`/`latestSession()` — relations resolving to a visitor's earliest/most recent `Session`, replacing the common `sessions()->oldest()->first()`/`->latest()->first()` host-app pattern

## [0.9.2] - 2026-07-26

### Fixed
- Automatic tracking (`auto_track=true`) could silently never activate on Laravel 11/12's `bootstrap/app.php`-based middleware configuration, with no error to signal it — fixed by registering later in the boot lifecycle, after all providers have run

## [0.9.1] - 2026-07-26

### Changed
- `visits:seed-demo` is now registered on any non-production environment (previously only on `local`/`testing`, so it was missing on staging/demo servers)

## [0.9.0] - 2026-07-26

### Fixed
- Visitor/Event records were written using the raw model class name but read back using any `Relation::morphMap()` alias a host app registers — silently zero matches on `HasVisits` relations despite correctly-linked rows. Hosts without a morphMap are unaffected.

## [0.8.0] - 2026-07-26

### Added
- `visits.page_views` (default `'every'`) — set to `'first_only'` so only a visitor's very first hit writes an `Event` row (later page views still refresh the `Visitor`/`Session`). Generalizes the "track only brand-new visitors" pattern hosts kept hand-rolling into a config toggle.
- Session detail page (`/visits/sessions/{id}`)'s events table is now sortable (Time/Type/Name) — defaults to chronological ascending (oldest first), unlike other sortable tables on the dashboard which default to newest-first, since this one reads as a single session's own timeline

## [0.7.0] - 2026-07-26

### Fixed
- Auth models with a UUID/ULID primary key crashed on every authenticated request (`invalid input syntax for type bigint`), silently dropping the visit — `visit_visitors.user_id`/`visit_sessions.user_id` are now plain `string` columns

### Changed
- Added an index on `(visitor_id, ended_at, last_activity_at)` for `visit_sessions` — speeds up the "find this visitor's currently-open session" lookup, which runs on every tracked event/action and every login
- Added an index on `(type, created_at)` for `visit_events` — speeds up the dashboard's Top Pages panel
- Follow-up "add column" migrations (`search_term`, `route_name`, `path`) merged back into their respective `create_visit_*_table` migrations — one migration file per table instead of a create plus a trail of alters

## [0.6.0] - 2026-07-26

### Added
- Visitor token resolution now falls back to the authenticated request's own known `Visitor` before generating a brand-new one, applied automatically across all entry points. Fixes identity fragmentation for Bearer-token APIs (Sanctum, `supports_credentials: false`) where the visits cookie never round-trips cross-origin — every tracked action for an already-known, logged-in user previously spawned a disconnected anonymous visitor instead of reconnecting to theirs.
- `Visits::identify($user)` — links the current request's visitor to `$user`, the same merge performed on Laravel's own `Login` event, but for identity established without an actual login (e.g. a guest checkout matched/created by email or phone). Deliberately not implemented as a fake `Login` dispatch, so it won't mislead other `Login` listeners a host app adds later.

## [0.5.0] - 2026-07-26

### Added
- `Visits::track()`/`VisitsManager::track()` gained an `?string $inheritFrom` parameter — when the current request carries no identity signal of its own (typically a payment-gateway webhook), the visitor is inherited from `$eventable`'s own prior event with that name instead of misattributing to a brand-new visitor
- `TokenResolver::resolve()` gained an optional `?callable $fallback` parameter (the building block `inheritFrom` above is built on)
- README/README.uk: worked examples for reading package data back through `HasVisits`, and a JS-beacon variant of the "order paid" funnel step

### Fixed
- README/README.uk's `latestVisitEvent()` example was missing `->first()` — the method returns a relation, not the `Event` model directly

## [0.4.0] - 2026-07-26

### Added
- `visits.visitor_id.format_regex` — the accepted client-supplied identifier format is now configurable (previously hardcoded), so identifiers like UUIDs from another system can be accepted without normalizing them first
- `visits.auto_track` (default `true`) — set to `false` to stop automatic tracking on every `web` route and instead attach the `track-visits` middleware alias to only the routes you want tracked
- `Event.path` — the `url` column's path component only, without the query string
- Expanded documentation: full-page HTTP caching considerations, handing off an identifier from another system, a geo/device field reference, architecture/internals for contributors, and a "When to Use This (vs GA4, Plausible, Matomo)" comparison

### Changed
- **Breaking:** the client-facing visitor identifier is renamed from "token" to "id" throughout — `X-Visitor-Token` header → `X-Visitor-Id`, `visitor_token` input/JSON key → `visitor_id`, `visits_token` cookie → `visits_visitor_id`. Update any client code that reads/sends the old names.
- Overview's "Top Pages" panel now groups by path instead of the raw URL — a page with filter/sort query params previously fragmented into one row per parameter combination. Events recorded before this change are excluded from the panel (not backfilled).

## [0.3.0] - 2026-07-26

### Added
- Overview dashboard: "Top pages" panel and an "online now" indicator (open sessions active within the last few minutes, configurable)
- `Visitor.search_term`/`Session.search_term` — organic search keyword extracted from a known search engine's referrer URL
- `visits.exclude_ips` — literal IPs and/or CIDR ranges (IPv4/IPv6) never tracked regardless of entry point
- `Event.route_name` — the matched Laravel route name for page views, alongside the existing raw `url` column

## [0.2.0] - 2026-07-26

### Added
- Full README + `docs/client-integration.md` — installation, integration guides, security considerations
- `VisitorCreated`, `SessionStarted`, `VisitorIdentified` events
- Session-locations map on the Overview dashboard (marker clustering, fullscreen toggle)
- Live activity page (`/visits/live`) — recent events as fading pulse markers on a map, plus a scrolling event log
- Campaigns dashboard page (`/visits/campaigns`) — all UTM/`ref` dimensions in one place
- `visits.collect.middleware`/`visits.collect.allowed_origins` — customize middleware and add an `Origin`/`Referer` allowlist for the public collect endpoint independently of the rest of the app
- `visits.schedule.enabled` (default `true`) — auto-registers scheduled cleanup/aggregation commands
- `visits.rate_limit.whoami` — dedicated throttle for the public `/visits/whoami` endpoint
- `window.VisitsQueue` — GTM `dataLayer`-style buffer in `visits.js`, safe to push to before the script has loaded
- `visits.dashboard.default_range_days`, `map_tile_url`, `map_marker_limit` config keys
- `user_display_resolver` config key — customize how a visitor's linked user is displayed on the dashboard
- Demo data seeder now generates geographically coherent locations (previously country/city/coordinates were picked independently)

### Changed
- **Breaking:** `Event.action` renamed to `Event.name` throughout
- **Breaking:** `visit_events.eventable_id` changed from `unsignedBigInteger` to `string`, so eventable models with non-bigint primary keys (UUID/ULID) are supported
- `TrackVisit` no longer tracks the package's own dashboard/whoami routes

### Fixed
- `HasVisits::latestVisitEvent()` — "latest" is now computed among matching-name rows, not always the globally-latest event

## [0.1.0] - 2026-07-25

Initial release: async-first visitor/session/pageview tracking, cookie + client-token identity, geo/device/bot detection, UTM attribution, custom conversion events, rollup analytics, and a built-in dashboard (Overview, Sessions, Visitors, per-record detail).
