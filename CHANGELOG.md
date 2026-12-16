# Changelog

All notable changes to `events-for-laravel` are documented in this file. The format
follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.0.1 - 2026-12-16

### Fixed

- A failing notice listener after the commit is reported instead of failing the committed write.
- A late payment for a hold whose ticket type was deleted since is refused (`hold_expired`).
- `events:geocode --missing` keeps `--force` and `--venue` to venues without coordinates.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.
- Documentation: the Composer description says ticket types.

## 1.1.0 - 2026-10-20

### Added

- Migration `0008_store_event_instants_as_datetime` (tag `events-migrations`): on MySQL and MariaDB every instant column of the package's seven tables — the schedule, the RSVP window, sale windows, holds, check-ins, reminders, the status stamps and `created_at` / `updated_at` / `deleted_at` — becomes `DATETIME`. On PostgreSQL and SQLite both column types are the same and it changes nothing. `events:doctor` warns while the events table still stores `TIMESTAMP`.

### Changed

- **Upgrading from 1.0:** republish the migrations and migrate — `php artisan vendor:publish --tag=events-migrations` (only the new `0008` file is added) and `php artisan migrate`. On MySQL it rebuilds the package's tables; run it with the same database connection settings as your app (the stored values convert in that session's time zone, which wrote them, so they come through unchanged). If you published `routes/events.php`, add `RoundlyConsulting\Events\Http\Middleware\UseConfiguredGuard` to its outer group's middleware (see Fixed).
- An attendee's own paid answer asks for its checkout through the manager (`Events::rsvps()->requestPayment()`, with no actor, so no policy check), like the queued request after a promotion: `Events::fake()` now records it, so `assertPaymentRequested()` passes and `assertNoPaymentRequested()` fails after a paid RSVP. The checkout itself is unchanged.
- A manager's `confirm()` without a payment reference now means "paid another way" (cash at the door): the hold's online checkout, its URL and amount are dropped, so a later online payment of that checkout is not found (refund it) and leaving reports `wasPaid: false`. With a reference (`confirm($rsvp, 'terminal-42')`) the seat counts as paid, as before.
- A going or held attendee who adds guests may no longer take free seats a waitlisted party of that ticket type would fit (`EventFullException`, or `TierSoldOutException` on a ticket type): the queue comes first, as it does for newcomers. It shows when automatic promotion is off or after `waitlist.stop_promoting_before`; a manager's `changeGuests()` is unchanged.
- The default reference resources (`events.resources.*`) render a host model's `type` as its `events.organizers` / `events.attendees` alias (`user`), the one request bodies and `alias:key` paths take, instead of the class basename (`User`): a client can send back what it reads. A class in neither map still renders its basename; organizers win when a class has two aliases. Hosts that compared `type` with the basename should compare with the alias (or point `events.resources.*` at their own resource).

### Fixed

- On MySQL and MariaDB (after migrating `0008`), an event can start after 2038-01-19 — a `startsAt('2040-…')` was an SQL error and an HTTP 500 — and no write fails any more when its UTC value falls into the connection time zone's spring-forward gap (with a DST zone such as `Europe/Bratislava` as the MySQL session time zone, every save in that hour of the year failed).
- `PATCH /events/{event}/attendees/{rsvp}` checks `manageAttendees` before anything else: an empty body no longer returns the managers' view of the RSVP to any signed-in user (it is a 403, and a manager gets a 422 naming the missing `tier` / `guests`).
- A checkout requested for a hold that was refreshed during the collector call (a new party size or ticket type, so a new amount) is discarded and reported with `RsvpPaymentRequestDiscarded` instead of being attached to the new hold — paying the old, smaller checkout no longer confirms the larger party.
- Hosts that use immutable dates (`Date::use(CarbonImmutable::class)`) can save the package's models again: their UTC timestamps no longer throw a `TypeError`.
- Leaving going (a manager's `attendees()->remove()`, any other status change) clears the RSVP's check-in record, and `attendees()->checkedIn()` lists going RSVPs only: a removed attendee no longer shows as checked in, and when put back on the list their new code checks in for the first time (`AttendeeCheckedIn`) and they may decline again.
- Read routes recognise a user of the guards `events.routes.auth_middleware` names (`auth:sanctum` tokens, say): such a caller no longer reads as a guest (private events they were invited to, their own RSVP, `filter[mine]`, the online link). Guests are still allowed. If you published `routes/events.php`, add `RoundlyConsulting\Events\Http\Middleware\UseConfiguredGuard` to its outer group.
- A ticket type price with an explicit `currency` and more decimals than that currency has (`15.999` EUR, `15.5` JPY) is a 422 `invalid_tier` on every endpoint that takes one, instead of an HTTP 500.
- A ticket type with an all-digit key (`2027`, or one derived from such a name) is addressable over the API: `/tiers/{tier}` takes the key when one of the event's ticket types has it, and only then reads a number as an id — `PATCH …/tiers/1` no longer changes another ticket type when one is keyed `1`.
- `reschedule()` without a new end, and `update()` with a new start only, keep the event's exact length: a 28-day event moved into a 30-day month no longer grows to 30 days, and an event of the longest allowed length (`events.schedule.max_duration`) can be moved.
- `events.schedule.max_duration` is measured in the event's own timezone (or in elapsed time, whichever allows more): a 31-day all-day or timed event across the autumn DST switch is no longer refused as too long.
- Rescheduling a draft clears its doors time, as rescheduling an announced event does: the old one no longer lingers a month before the new start (in JSON-LD `doorTime`) or blocks a later length change.
- `reschedule()` locks the event before choosing between a draft edit and an announced reschedule: a stale draft model, or a publish committed by another request meanwhile, no longer turns a real reschedule into a quiet edit (no `EventRescheduled`, no notices, no `previous_starts_at`).
- Rescheduling an announced event to a date that is already over is refused (`InvalidEventScheduleException`, 422 `invalid_schedule`) instead of telling attendees about a past date, releasing every hold and completing at once. A draft may still get any date, and a new date that has started but not ended is fine.
- Force-deleting an attendee (and `events:repair --orphans`) announces each released RSVP like any other way out: `RsvpChanged`, plus `RsvpCancelled` with `wasPaid` for a seat that was paid for — the refund trigger was missing. The RSVP row is gone by the time listeners run; the event carries the model with its payment reference.
- `Events::fake()` records the parts of a builder chain (`Events::make()->coHostedBy()->tier()->poster()->category()->labels()->create()`) as `AddCoHost`, `CreateTier`, `SetPoster`, `Categorize` and `AttachLabels`, as its docs promise: `assertNoTierCreated()` and the like no longer pass after a builder created one.
- The fake's co-host and undo assertions check what really happened: `assertCoHostAdded()` / `assertCoHostRemoved()` / `assertCheckInUndone()` no longer pass for a call that changed nothing (adding the organizer or an existing co-host, removing someone who is no co-host, undoing a check-in that never happened), and their `assertNo…()` pairs no longer fail for one. `UndoCheckInAction` returns the RSVP with `wasChanged('checked_in_at')` set when it undid a check-in.
- `assertNothingCheckedIn()` ignores repeat scans, as `assertCheckedIn()` already did: a second scan of someone checked in before the fake no longer fails both.
- `RecordedEventOperation::event()` (and `concerns()`) find the event of an unscoped check-in by code (`Events::checkIn($code, by:)`) from its result.
- Sending an invitation again after it was accepted mails the new link (it was minted but the notice was dropped at delivery). An invitation notice whose link died before delivery — sent again, or answered meanwhile — is no longer mailed.
- JSON-LD of a rescheduled all-day event gives the announced first day as `previousStartDate` instead of repeating the new `startDate`.
- Two status changes of one event inside one surrounding transaction (a silent reschedule, then a cancellation or a postponement) keep their own details: the reschedule stays silent with the right `previousStartsAt`, and the cancellation reports the holds it released.
- A manual `waitlist()->promote()` from the event's start on skips places of a paid ticket type (they keep their place): it no longer creates a hold that has already lapsed and mails a pay link whose payment is refused. Free places still move up.
- `events:install` can be run again after `migrate` (to publish slug history's migrations, say): it recognises the package's own tables by their columns and refuses only a host table of the same name.

## 1.0.0 - 2026-10-20

Initial public release.

### Added

- Publish-only migrations for venues, events, ticket types, RSVPs, co-hosts, invitations and reminder deliveries, with configurable table names (`events.tables.*`) and key types (`events.primary_key_type`, `events.key_type`).
- The `Event`, `Venue`, `AdmissionTier` and `Rsvp` models (swappable through `events.models.*`) with factories.
- UTC storage for every instant, an IANA timezone per event, and wall-clock input read in the event's timezone (DST gaps refused, overlaps take the earlier time). A timezone change keeps a timed event's instants and an all-day event's days; `allDayThrough` alone moves an all-day event's last day.
- A swappable status workflow on lifecycle-for-laravel (`events.lifecycle`): draft, scheduled, postponed, rescheduled, cancelled and completed, completing automatically at `ends_at`.
- Per-locale event slugs and time scopes: `upcoming()`, `ongoing()`, `past()`, `between()`, `startingBetween()` and `onLocalDate()`.
- Reusable venues (`Events::venues()`, with `by($actor)` checking the venue policy on every write): a translatable name, one address, coordinates, an IANA timezone, an optional owner (whose users manage it; shared venues are managed by admins and holders of `events.authorization.abilities.shared_venues`), opt-in geocoding through geolocation-for-laravel (never storing the pipeline's default location) and a `near()` scope with the exact great-circle distance. A new name, address or coordinates raise the calendar `SEQUENCE` of the venue's announced events.
- The `Events` facade (with dependency injection and raw actions as equal styles): `Events::make()` builds and publishes an event in one fluent chain; `Events::for($event)` publishes, postpones, reschedules (keeping the announced date), cancels, completes, moves online, edits and deletes it; `Events::browse()`, `visibleTo()` and `findBySlug()` find what a viewer may see.
- Public, unlisted (link-only, by uuid) and private (invite-only) events, one visibility rule for the policy and the query scopes, and managers through the organizer, co-hosts and an admin ability.
- A poster in a media-library bucket with queued webp variants and a URL that never throws.
- Ticket types per event (`Events::for($event)->tiers()`) with keys that are never suffixed, prices in Money, capacity, sale windows and party-size limits.
- RSVPs (`Events::for($event)->rsvp($user)->going()`, `$user->rsvp($event)` through `AttendsEvents`): going, interested or not going, with guests within each ticket type's party limits, event and ticket type capacity, and a waitlist that promotes first fit in order — race-free under concurrent requests on PostgreSQL and MySQL, with no queue-jumping and an automatic cutoff before the start. Every release promotes in the same transaction (a lapsed hold a webhook releases included), and seats freed while postponed move up on the reschedule. The ticket type an RSVP holds stays usable by its holder after its sale ends; checked-in guests keep their seats.
- Paid ticket types hold seats while a payment is pending: a host `CollectsAdmissionPayment` collector opens the checkout, your webhook confirms with `Events::rsvps()->confirmPayment()`, late and declined payments are refused for refund (from the start on, always — holds end at an earlier new start too), a going party on a paid ticket type changes by hand only, a seat that becomes going without a payment drops the old checkout (its webhook is not found), `RsvpPaymentRequestDiscarded` reports a checkout made for a hold that changed meanwhile so you can void it, `$rsvp->paymentIdempotencyKey()` lets your provider dedupe repeated requests for one hold, and `Events::sweep()` releases lapsed holds.
- Managers' list tools (`attendees()`: add, remove, change ticket type or guests, confirm, release) and waitlist tools (`waitlist()`: list, promote, position), and `counts()`.
- Check-in at the door: unguessable 160-bit codes (encrypted, hash-indexed), a QR code that is never cached (`$rsvp->checkInQr()`), scoped and unscoped scans that are idempotent and refuse other events' codes, a check-in window, manual check-in and undo, and code rotation.
- Co-hosts (`hosts()`), organizer transfer (organizer-scoped labels move along), `Concerns\OrganizesEvents` and invite-only events: `invitations()->send()` mints a bearer token stored as a hash only and expiring at the event's current start, `Events::invitations()->accept()` / `decline()` answer from the link (an account invitee signed in as themselves; `Events::invitations()->asSystem()` for trusted code) under the same lock a revocation takes, and invitations sent on a draft go out when it is published.
- Categories and labels through tags-for-laravel: one curated, global category tree (`Events::categories()`, `->category()` / `->categorize()`, `inCategory()` with sub-categories) and free-form labels kept out of tags' JSON API (`->labels()`, `labelled()`), optionally per organizer.
- Near me: `near($point, km: 25)`, `withDistance()` and `orderByDistance()` (events without a venue last), the same great-circle distance in SQL and PHP on MySQL and PostgreSQL.
- Calendars and search engines: `.ics` files per event and for lists (`Events::for($event)->ics()`, `Events::ics()`), a public feed and a personal one (`Events::feeds()`, `$user->eventFeed()`), schema.org JSON-LD (`Events::jsonLd()`, `@eventJsonLd($event)`; an ended sale is `SoldOut` with `validThrough`) and URL templates (`events.urls.*`, or your own `Contracts\EventUrls`). Join links reach only managers and going attendees.
- An opt-in JSON API (`EVENTS_ROUTES=on`): events, status verbs, poster, ticket types, your own RSVP and its QR, the guest list, door scans, the waitlist, co-hosts, invitations, calendar files and venues — with `filter[…]` and `sort` on the event list (time, near-me, category, labels, organizer, venue, mode, free, available, search, status, your own), role-aware resources (hidden counts stay hidden in ticket types and the popularity sort; guest list filters are managers'), public filters that are no existence oracle, `PATCH` that changes only the fields sent (address parts included), per-route rate limits and `{message, code}` errors. Related people render through swappable `events.resources.*` resources, never as class names.
- Notices in English and Slovak (invitation, seat confirmed, waitlist promotion, reminder, change, postponed, rescheduled, cancelled, moved online): queued (invitations encrypted), sent after the commit, re-checked at delivery, swappable or off per type, and silent with `Events::for($event)->silently()`.
- Reminders at ISO-8601 offsets between `PT5M` and `P31D`, at most five, per event or in config (`P1D` keeps the local wall clock across DST; all-day events count back from a civil hour on their first day), sent exactly once by `events:sweep`.
- Commands: `events:install`, `events:doctor` (also checking reminder offsets, hold durations and organizer types outside `events.organizers`), `events:sweep`, `events:repair` (counters, orphaned RSVPs) and `events:geocode`, plus an `about` section.
- A recording, still-performing `Events::fake()` with an assertion pair for every operation (plus `assertPerformed()` / `assertNotPerformed()`; nothing recorded for a rolled-back transaction), and Pest expectations (`toBeGoingTo`, `toBeWaitlistedFor`, `toBeCheckedInTo`).
- English and Slovak translations.
