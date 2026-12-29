# Tech CRM — Project Context

## What this is
Multi-tenant Lead Generation & CRM backend (Laravel), inspired by GoHighLevel.
Core loop: FB Ad → Landing Page/Form → Lead → Pipeline (Opportunity) →
Automated Nurture (SMS/Email) → Booking Calendar → Appointment →
Confirmation → Review Request.

## Stack
- Laravel (latest), MySQL in production (SQLite locally and in tests), Eloquent ORM
- Multi-tenancy: single DB, `location_id` column + global scope on every tenant table
- Twilio for SMS. **Email is not implemented:** no mail provider
  (Mailgun/SES) is installed or configured, there are no Mailables, and
  `MAIL_MAILER=log`. An email campaign step only logs, and the campaign
  editor rejects email steps (see Phase 6 Stage 1).
- Queues for delayed campaign steps, Events/Listeners for the Trigger engine.
  **Queue driver is `database` for now** (`QUEUE_CONNECTION=database` in
  `.env.example`), not Redis. Redis is a possible later move, not the
  current setup. `SendSmsMessage` and `SendCampaignStep` need a queue worker
  running in any real environment.

## Repo
GitHub: mohit-coded/tech-crm (private), main branch

## Conventions
- Follow standard Laravel conventions (PSR-12, Eloquent relationships over raw queries)
- Every tenant-scoped model must use the `BelongsToLocation` trait/global scope
- Migrations: one feature per PR, always include down()
- Write feature tests for controllers, unit tests for services
- Every controller/relation change must be covered by a feature test before being marked complete — Phase 1b caught a missing relation this way
- `PipelineStage` has no `location_id`/`BelongsToLocation` scope of its own (see below) — any code that accepts a `PipelineStage` from outside its own pipeline context must verify tenancy explicitly
- When manually checking tenant ownership on a `BelongsToLocation`-scoped model resolved from a foreign key (not route-model binding), bypass the model's own global scope explicitly (`withoutGlobalScopes()`) to get the true value for comparison — otherwise the scope may return null for cross-tenant records instead of the real value, breaking the check or throwing instead of cleanly 403ing
- `routes/api.php` now exists (created via `php artisan install:api`, after Breeze's auth scaffolding install) and is registered in `bootstrap/app.php`. Breeze owns `web.php` now (dashboard/profile/`auth.php`) and artisan installers regenerate it, so anything custom added there is at risk of being overwritten and needs re-adding, as happened once before — but that's about *file ownership*, not where a route belongs; see the next bullet for the actual routing rule
- **Routing convention — `web.php` vs `api.php`:** any endpoint called via `fetch()`/XHR from our own Blade views (session-authenticated JS running on our own authenticated pages, same-origin) belongs in `routes/web.php`, inside the `auth` middleware group, not in `routes/api.php`. `api.php`'s routes are stateless by design (no session middleware, no CSRF) — that's for token-authenticated external API consumers, which this project doesn't have yet. The Kanban stage-move route (`PATCH /api/opportunities/{opportunity}/stage`) was originally placed in `api.php` and looked fine in feature tests, but a real browser `fetch()` got 401 there because the session cookie is never recognized without the `web` middleware group's session/cookie middleware — it now lives in `web.php` (same URL path, just routed differently; the `/api/...` prefix is cosmetic, not a statement about which routes file it's in). **Gotcha:** this class of bug is invisible to `actingAs()`-based feature tests — `actingAs()` sets the authenticated user directly on the app instance and bypasses the HTTP middleware pipeline entirely, so a route in the wrong middleware group still "passes" in tests while failing for a real browser. There's no automated coverage for this; it has to be caught by reasoning about which middleware group a route needs, or by testing with real HTTP requests (not `actingAs()`)
- Rollback/failure-path tests should force a real failure (e.g. dropping a required column mid-test) rather than mocking, where practical — this is how we proved the registration transaction actually rolls back
- **Public/unauthenticated routes and `BelongsToLocation`:** the trait's global scope is inert on these routes, not blocking — there's no `Auth::user()` for it to key off, so a tenant-scoped query with no explicit filter runs fully unscoped across every tenant's rows, not zero rows. This is a different failure mode from the `withoutGlobalScopes()` convention above (which bypasses-and-rechecks a scope that *would* otherwise apply, to get the true value for a comparison) — on a public route there's nothing to bypass, the scope was never going to help, so any tenant-scoped query here needs an explicit `location_id` filter. See `FunnelPublicController@store`, which resolves the funnel via `withoutGlobalScopes()` (correctly — it needs the true row regardless of tenant) but then filters the `Contact`/`Pipeline`/`Opportunity` queries by `$funnel->location_id` explicitly, because none of that scoping happens automatically with no authenticated user.
- **Factory gotcha:** a factory `definition()` default of `Model::factory()` (a nested factory relation) for a `BelongsToLocation` foreign key defeats the trait's `creating()` auto-fill, because auto-fill only fires when the attribute is genuinely absent — a nested factory always supplies one. `ContactFactory`/`FunnelFactory` deliberately omit `location_id` from their defaults so auto-fill works in tests that rely on it; `OpportunityFactory`/`PipelineFactory` don't, so tests using those must explicitly pass `'location_id' => null` to opt back into auto-fill (see the pattern in `OpportunityTest`).
- **Resolving a child model with no `location_id` of its own** (like `PipelineStage`, `AvailabilityRule`): prefer looking it up through its already-tenant-verified parent's relation — `$parent->children()->find($id)`, e.g. `$calendar->availabilityRules()->find($ruleId)` — over a bare `Model::find($id)`. This achieves the same tenant safety as the `withoutGlobalScopes()`-then-compare check documented above, more simply, whenever the parent relation itself is the natural scoping boundary: a foreign/stale child id just won't be found through the wrong parent's relation and is silently excluded, with no separate comparison step needed. Reach for the explicit `withoutGlobalScopes()`-then-compare form instead when there's no such parent relation to scope through (e.g. `OpportunityStageController` needs the `PipelineStage`'s pipeline location compared against the acting user directly, since it isn't resolving through an already-verified parent).
- **`exists`/`unique` validation rules are not Eloquent-aware:** they query the referenced table directly, completely bypassing `BelongsToLocation`'s global scope. This is a distinct risk from the `withoutGlobalScopes()`/parent-relation conventions above — those are both about *query resolution* (fetching a model instance); this is about *validation*, where there's no model instance or query-builder scope involved at all, just a raw existence check against the table. A plain `'exists:calendars,id'` (or `Rule::exists('calendars', 'id')` with no constraint) on a tenant-scoped foreign key like `calendar_id` or `pipeline_id` will happily validate an id belonging to a *different* tenant as legitimate. Any `exists` rule referencing a `BelongsToLocation`-scoped foreign key must constrain it explicitly: `Rule::exists('calendars', 'id')->where(fn ($q) => $q->where('location_id', Auth::user()->current_location_id))`. See `FunnelController::validated()`'s `calendar_id` rule.
- **Session data referencing a tenant-owned record must be re-verified before use, same as a request-body id:** a session value isn't inherently more trustworthy than one submitted in a form — shared devices, session fixation, and (concretely, here) one visitor plausibly having two different funnels' submissions active in the same session all mean it can't be trusted on its own. Never use a session-stored id (e.g. a `Contact` id) directly; re-query it scoped to the current tenant/location and use the result, not the raw id. See `FunnelPublicController::sessionContactFor()`, which re-checks a session-stored `Contact` id against the *current* funnel's `location_id` on every read — proven by a test that plants a session value from location A's funnel under location B's funnel's own session key and confirms it's ignored rather than honored.
- **Template for wrapping any third-party API (established with Twilio, Phase 5a):** define an injectable interface (`SmsSender`), bind the real implementation to it as a lazy container singleton (a closure, not eagerly constructed at boot) in `AppServiceProvider::register()`, and have the rest of the app depend on the interface — never a static facade. "Lazy" matters here: the closure only runs (constructing the real SDK client) when something actually resolves the interface, so as long as tests bind a fake to the same interface *before* anything resolves it, the real client/credentials are never touched and no test can accidentally make a live network call. See `App\Services\SmsSender`/`TwilioSmsSender`/`SmsSendResult` and `Tests\Fakes\FakeSmsSender`. Apply the same shape to the next third-party integration (email, FB Lead Ads, etc.) rather than reaching for a facade or a `new Client(...)` inline.
- **Template for cancelling a running sequence of queued jobs (established with `SendCampaignStep`, Phase 6 Stage 2):** don't try to un-queue or delete a pending delayed job — there's no reliable handle for that once it's been dispatched. Instead, give the record the job acts on a live status flag (e.g. `CampaignEnrollment.status`), and have every job in the sequence re-fetch that record fresh from the DB as the first thing `handle()` does, then no-op immediately if the status is no longer what the job expects. Never trust `$this->someModel` as passed into the constructor for this check — it's a possibly-stale snapshot from whenever the job was dispatched (serialized, or just an in-memory copy if `handle()` is called directly in a test), not the live value. "Cancelling" the sequence then just means flipping that one flag; every already-queued future job harmlessly no-ops on its own when it eventually runs. Apply this same shape to any future multi-step delayed/queued sequence (e.g. a nurture drip, a multi-touch reminder chain) rather than inventing a way to reach into the queue and remove a specific pending job.
- **Stale-relation gotcha (hit building `EnrollContactsOnStageEntry`, Phase 6 Stage 3):** after calling a method that updates a model's own attribute in place — `moveToStage()` updating `pipeline_stage_id` via `$this->update()` is the concrete case — don't trust an already-accessed relation on that *same in-memory instance* anywhere later in the same request/listener/job chain, even indirectly (e.g. the same object reused across two dispatches of the same event). Eloquent caches a `BelongsTo`/etc. relation the first time it's accessed and `update()` doesn't invalidate that cache, so `$model->someRelation` can keep returning the pre-update related row instead of the one the updated foreign key now points to. This bit the listener directly: it read `$opportunity->stage?->name` to get the newly-entered stage's name, but on a `moveToStage()` call that stage relation had already been cached (from `stage_id` before the move) by an earlier access — e.g. the same listener already having run once for that opportunity's *creation* — so it silently read the stage being moved *out of* instead of the one moved *into*. The fix, and the reusable lesson: look the related row up fresh by the id you actually have in hand (here, `PipelineStage::find($event->newStageId)`) rather than walking a relation off a model instance whose attributes changed underneath it — `$model->fresh()->someRelation` also works, but a direct fresh `Model::find($id)` on the id you already have is simpler when you don't need the rest of the model reloaded too. Caught by `CampaignTriggerTest`'s `moveToStage()` case failing against a listener that looked correct in isolation — worth remembering any time an event fired *after* an in-place `update()` needs to read the post-update related state through a relation.
- **Any test that uses a hard-coded date must freeze the clock** with `Carbon::setTestNow(...)` in `setUp()`, and reset it with `Carbon::setTestNow()` in `tearDown()`. A fixed date like `2026-10-05` is "the future" only until the real calendar passes it, and then a test that passed for months starts failing (or, worse, keeps passing for the wrong reason) with no code change at all. This bit twice: `AvailabilitySlotCalculatorTest`'s fixed-date cases started failing one by one as their dates went by (fixed in 54aee31), and `FunnelBookingTest`'s `bookingDate()` (2026-10-05) had quietly gone into the past and was only still passing *because of* the past-date booking bug (see "Booking: past slots excluded on every date" below). Fixing that bug would have broken most of the file had its clock not been frozen. A test that needs a different "now" (e.g. a "today" case) calls `setTestNow()` itself, overriding the `setUp()` value. Tests that create rows directly and never go through anything that compares against "now" (e.g. `AppointmentActiveSlotUniqueIndexTest`) don't need it.
- **Tests that skip middleware can't catch route-placement or cross-site-cookie bugs.** `actingAs()` bypasses the session/auth middleware entirely (see the Kanban routing gotcha above), and Laravel skips CSRF verification while running tests, so a route in the wrong middleware group, or one that depends on a cookie a real browser won't send cross-site (SameSite=lax from an iframe; see the embed widget section below), still passes a normal feature test. These need either a test that runs the real middleware itself (e.g. `FunnelEmbedTest::test_csrf_exemption_covers_only_funnel_submissions`, which instantiates `ValidateCsrfToken` directly), real HTTP requests (curl against a running server, which is how the FrameGuard headers were verified), or a manual browser check. Treat "the feature test passes" as not proving anything about middleware or cookies.

## Frontend Design System

Cross-cutting, not tied to any one phase — this section covers the
app's visual/design-token layer, which every future frontend stage
builds on. Kept separate from the phase-by-phase backend sections
below.

### Semantic color tokens (Frontend Redesign, Stage A)
- **The pattern:** each token is a CSS custom property holding a
  space-separated `R G B` triplet (no `rgb()` wrapper, no commas) —
  e.g. `--color-brand: 29 78 216;` — defined on `:root` in
  `resources/css/app.css`, with a second `:root` block scoped inside
  `@media (prefers-color-scheme: dark)` that overrides the same
  variable names with the dark-mode values. `tailwind.config.js` then
  points each Tailwind color key at `rgb(var(--color-x) /
  <alpha-value>)` — the `<alpha-value>` placeholder is substituted by
  Tailwind at build time with whatever opacity modifier is used
  (`bg-brand/20` → alpha `0.2`, plain `bg-brand` → alpha `1`), which is
  what keeps opacity utilities working on a CSS-variable-backed color;
  a plain `rgb(var(--x))` with no `<alpha-value>` would ignore opacity
  modifiers entirely.
- **Why this shape, not `{ DEFAULT, dark }`:** the original proposal
  for this token system was a `{ DEFAULT: '#...', dark: '#...' }`
  object per color (mirroring how Tailwind's shade scales — `{
  DEFAULT, 50, 100, ... }` — expand into suffixed classes). Tailwind's
  `theme.colors` doesn't support that shape natively — there's no
  built-in mechanism that turns a `dark` key into an automatic `dark:`
  variant the way shade-scale keys expand into shade suffixes. Taken
  literally, that proposal would only work by writing `dark:` at every
  usage site — `bg-brand dark:bg-brand-dark`, on every element, forever
  — which defeats the point of a token system. The CSS-variable
  approach above is Tailwind's own documented pattern for exactly this
  case: because the *variable itself* changes value under
  `prefers-color-scheme: dark`, a class like `bg-surface` or
  `text-primary` is dark-mode-aware on its own. No token here ever
  needs a `dark:` prefix just to swap shades — `dark:` is still used
  normally for anything that isn't just a color swap (e.g. a different
  shadow or a layout change).
- **`darkMode` stays `'media'` in `tailwind.config.js`, set explicitly
  now rather than left as Tailwind's implicit default.** No `.dark`
  class toggle exists anywhere in this app — every `dark:` utility
  across the *entire* app (not just the redesigned pages) already
  assumes OS-preference-driven dark mode. Switching to `'class'` would
  silently break dark mode on every page that isn't part of this
  redesign yet.
- **Token names:** `bg-base`, `bg-surface`, `bg-nav`, `text-primary`,
  `text-secondary`, `brand`, `status-success`, `status-warning`,
  `status-danger`, `status-info`. Each has a light value (on the base
  `:root`) and a dark value (inside the `prefers-color-scheme: dark`
  block) — see `resources/css/app.css` for the actual RGB triplets.
- **Going forward, all NEW Blade markup should use these semantic
  tokens instead of raw Tailwind `gray-*`/`blue-*`/`indigo-*`/etc.
  classes** — `bg-surface` not `bg-white dark:bg-gray-800`,
  `text-secondary` not `text-gray-600 dark:text-gray-400`, `brand` not
  `indigo-600`, and so on. Existing pages built before this stage still
  use the old raw-gray classes and haven't been migrated — that's later
  redesign-stage work, not a retroactive requirement — but anything new
  should be written against the token set from the start.

### Stage A scope (design tokens + root/login/register pages)
- `GET /` now redirects — to `route('dashboard')` if `Auth::check()`,
  otherwise `route('login')` — instead of rendering Laravel's default
  welcome page. `resources/views/welcome.blade.php` was deleted
  entirely, not just unlinked.
- Redesigned `resources/views/auth/login.blade.php`,
  `register.blade.php`, `forgot-password.blade.php`, and
  `reset-password.blade.php`, plus the shared
  `resources/views/layouts/guest.blade.php` they all render through
  (a centered card on `bg-base`, using `bg-surface` for the card
  itself, with a text-based "Tech**CRM**" wordmark — no logo asset
  exists yet). All existing functionality (remember me, forgot-password
  link, validation error display, the Business Name field on register)
  is unchanged — this was a visual pass only.
- **The shared form components these pages compose —
  `x-text-input`, `x-input-label`, `x-input-error`, `x-primary-button`,
  `x-auth-session-status` — were updated to the semantic tokens too,
  not left on raw grays.** This was necessary to actually satisfy "no
  raw gray-* classes" on the auth pages themselves (they're built from
  these components), but it means every *other* page in the app that
  already uses these same components — which is effectively every
  admin CRUD form (Contacts, Funnels, Calendars, Campaigns, etc.) —
  inherited the new token-based look automatically, not just the 4
  auth pages. This was a deliberate, low-risk call: the token values
  were chosen close to the existing grays specifically so this
  side-effect wouldn't be jarring, and `x-primary-button` moving to the
  `brand` token in particular gives the whole app a single consistent
  primary-action color for the first time. Was not done: any
  authenticated-app-only components (`x-nav-link`, `x-dropdown`,
  `x-danger-button`, `x-secondary-button`, `x-application-logo`, the
  main `navigation.blade.php`) — those remain on raw grays/indigo,
  deferred to whichever later redesign stage covers the authenticated
  app shell.
- **Blade `$attributes->merge()` gotcha, worth remembering for any
  future component-consuming redesign work:** passed-in classes land
  *after* a component's own default classes in the rendered HTML
  attribute, but CSS resolves same-specificity conflicts by
  *stylesheet source order*, not HTML attribute order — so passing
  `class="text-sm normal-case"` to a component that already sets
  `text-xs uppercase` internally is **not** reliably guaranteed to
  override it, regardless of which one appears later in the `class="
  "` string. Safe: passing *new* classes for properties the component
  doesn't already set (e.g. `x-primary-button` got `w-full
  justify-center` added at call sites in the auth forms, since the
  component's own classes never set `width` or `justify-content`).
  Unsafe: trying to override a property the component's own default
  classes already set on the same element.
- Covered by `tests/Feature/ExampleTest.php` (rewritten — the previous
  version asserted `GET /` returns 200, which is now genuinely wrong by
  design, not a stale test to work around: replaced with a guest→login
  redirect case and an authenticated→dashboard redirect case). No
  visual/styling assertions exist anywhere (correctly — this was a
  visual change); the full existing test suite (182 tests) was run
  specifically to confirm nothing *functional* broke, and passed
  unmodified otherwise.

## Build order (Phase 1 complete: 1a multi-tenancy foundation + 1b auth wiring/multi-location membership. Phase 2 complete: Opportunities/Pipeline, including the Kanban stage-move API. Phase 3 complete: Funnels/landing pages + lead capture, admin CRUD + public routes. Phase 4 complete: Calendars + Availability Rules (admin) plus the public booking flow (Phase 4b) — see below. Phase 5 complete: Conversations — data model, outbound SMS sending, inbound webhook, and inbox UI (5a/5b/5c) — see below; the one open item is real Twilio verification of outbound sending, still pending a trial-account upgrade. Phase 6 complete for SMS only (the email channel is a stub that only logs, and the editor rejects it): Campaigns end to end — data model + admin CRUD (Stage 1), the execution engine that walks a `CampaignEnrollment` through its steps (Stage 2), and the trigger engine that auto-enrolls a contact when their `Opportunity` enters a matching pipeline stage (Stage 3) — see below. Phase 7 complete: appointment completion and its reputation-adjacent auto-enrollment trigger (Stage 1), plus the per-location Google review link setting and `{{placeholder}}` resolution that let a campaign's own message bodies carry real review-link/contact-name values (Stage 2) — see below. As scoped, this phase builds the machinery a review-request campaign runs on, not a specific seeded "leave us a review" campaign/template itself — that's ordinary campaign content an admin creates through the existing Phase 6 UI using this phase's `appointment_completed` trigger and `{{review_link}}`/`{{contact.first_name}}` placeholders, not further app code. Phase 8 in progress: basic Dashboard built with real data, then Stage 1 (Conversion Rate + date range filtering, `?range=` selector) complete — see below; Stages 2-4 (lead source breakdown, campaign performance, appointment funnel) still open. Phase 9 complete, closing out the roadmap's "FB Lead Ads + Google Business integrations" as originally scoped: OAuth connection infrastructure for Facebook/Google (`ConnectedAccount`, `FacebookOAuthClient`/`GoogleOAuthClient`, Stage 1), the Facebook Lead Ads webhook — verification handshake, signature-verified lead delivery, and Contact/Opportunity creation via the newly-shared `CapturesLeads` service (Stage 2) — and Google Business Profile connection with best-effort review-link auto-fill (Stage 3) — see below. **Overall unverified status, spanning Phases 5 and 9:** every real third-party integration built so far — `TwilioSmsSender` (Phase 5a), `FacebookOAuthClientImpl`/`GoogleOAuthClientImpl` (Phase 9 Stage 1), `FacebookLeadsClientImpl` (Stage 2), and `GoogleBusinessProfileClientImpl` (Stage 3) — is built to its respective provider's documented API shape and tested thoroughly against a fake, but **none of the five has ever actually been exercised against real developer credentials**. That verification pass, across all five, is the natural next step before any of this goes live for a real business — not a per-integration afterthought, a single remaining milestone this whole set of features is blocked on.)
1. Auth + multi-tenant locations + Contacts/CRM base
2. Opportunities/Pipeline (Kanban)
3. Funnels/landing pages + lead capture
4. Scheduling/Calendar
5. Conversations (Twilio SMS)
6. Campaigns + Trigger engine
7. Reputation/review requests
8. Dashboard/reporting
9. FB Lead Ads + Google Business integrations

### Multi-location membership (Phase 1b)
- `location_user` pivot table (user_id, location_id, role) tracks which
  locations a user belongs to and their role there.
- Registration (`RegisteredUserController@store`) now creates a fully
  working tenant per signup, not just a bare `Location`: it takes a
  required "Business Name" field and, in a single DB transaction,
  creates the `User`, creates a `Location` named after it, attaches
  the user to that `Location` via `location_user` with role `owner`,
  sets the user's `current_location_id` to it, then creates a default
  `Pipeline` (`name: "Main Pipeline"`, `is_default: true`, explicit
  `location_id` since `Auth::login()` hasn't run yet so
  `BelongsToLocation`'s auto-fill has nothing to key off) and seeds it
  with the same 5 ordered stages as `DatabaseSeeder` (New Leads, Hot
  Leads, Booking Requested, Booking Confirmed, Service(s) Sold) — so a
  new signup has somewhere to put Opportunities immediately. If any
  step fails the whole thing rolls back — no orphaned `User`,
  `Location`, or partial `Pipeline`. See
  `tests/Feature/Auth/RegistrationTest.php`.
- **Roles are stored but not enforced.** `location_user.role` is written
  (`owner` at registration, the only place a membership is ever created)
  and shown in the location switcher, but nothing checks it: no Policies,
  Gates, or role conditions anywhere. Any member of a location can do
  everything in it. There is also no flow to invite another user to a
  location.
- `users.current_location_id` still represents the user's single
  *currently active* location — that's unchanged and is still what
  `BelongsToLocation`'s global scope keys off of.
- Access control over *which* locations a user is allowed to switch
  into is enforced separately, via the `location_user` pivot
  (`User::locations()` / `Location::users()`), not via
  `current_location_id`. `LocationSwitchController@switch` checks
  pivot membership (403 if none) before updating
  `current_location_id`.
- **UI-complete:** the location switcher isn't just an API anymore —
  `resources/views/layouts/navigation.blade.php` has a dropdown next
  to the user menu (Alpine-driven, via the shared `x-dropdown`
  component) showing `Auth::user()->currentLocation->name` as the
  trigger and listing `Auth::user()->locations` with role, greying
  out the current one and posting the rest to `locations.switch`
  (named route, still `POST /locations/switch/{location}`). Switching
  redirects back to the referring page via `back()`, not always to
  `/dashboard`. Covered by
  `tests/Feature/LocationSwitcherNavigationTest.php`.

### Contacts CRUD (Phase 1)
- `ContactController` (`resources` route, `Route::resource('contacts',
  ContactController::class)->except('show')`, inside the `auth`
  middleware group) is complete: index, create, store, edit, update,
  destroy. `show` is intentionally excluded — nothing links to it and
  it isn't part of this feature, so the route is left out rather than
  registered against a method that doesn't exist.
- Tenant isolation needs no manual `location_id` filtering anywhere in
  the controller: `index` queries `Contact` directly (the
  `BelongsToLocation` global scope handles it), and `edit`/`update`/
  `destroy` rely on implicit route-model binding, which resolves
  through that same global scope — a cross-tenant contact id simply
  fails to bind and 404s before the method body runs. `store` also
  omits `location_id`, relying on `BelongsToLocation`'s `creating()`
  auto-fill from `Auth::user()->current_location_id`, since (unlike
  registration) the user is already authenticated at that point.
- Views live in `resources/views/contacts/` (`index`, `create`,
  `edit`, shared `_form` partial) and reuse the Breeze card styling
  from `dashboard.blade.php` and the `x-input-label`/`x-text-input`/
  `x-input-error`/`x-primary-button` components from the auth views.
  "Contacts" is linked in the main nav next to "Dashboard"
  (desktop and mobile).
- Covered by `tests/Feature/ContactControllerTest.php`: index only
  lists the acting user's own-location contacts, store scopes via the
  trait, and edit/update/destroy all 404 (not silently succeed) on a
  contact from another location.

### Opportunities/Pipeline (Phase 2)
- `pipelines` and `opportunities` are `BelongsToLocation` tenant tables
  as usual. `Pipeline::stages()` is ordered by `position`.
- Stage changes on an `Opportunity` must go through
  `Opportunity::moveToStage(PipelineStage $stage)` — it's the only
  path that fires `OpportunityStageChanged` (old stage id, new stage
  id). Don't update `pipeline_stage_id` via raw attribute assignment
  or mass update elsewhere, or the event won't fire.
- **PipelineStage tenant-check rule:** `pipeline_stages` has no
  `location_id` column and `PipelineStage` does not use
  `BelongsToLocation` — it's only scoped indirectly, via
  `pipeline_id` → `Pipeline` → `location_id`. That means a
  `PipelineStage` fetched directly (e.g. route-model-bound from a
  request) is **not** automatically filtered to the current tenant
  the way `Contact`/`Pipeline`/`Opportunity` are. Any code that takes
  a `PipelineStage` from outside its own pipeline's `stages()`
  relation — controllers especially — must explicitly check
  `$stage->pipeline->location_id` against the acting user's
  `current_location_id` before using it. `Opportunity::moveToStage()`
  does not currently perform this check itself; it trusts the caller,
  so this must be enforced at the controller layer.
- **Kanban stage-move API:** `PATCH /api/opportunities/{opportunity}/stage`
  (`OpportunityStageController@update`, `auth` middleware) is that
  controller layer. It validates `pipeline_stage_id` exists, loads the
  `PipelineStage`, checks the stage's true pipeline `location_id`
  (via `Pipeline::withoutGlobalScopes()` — see the tenant-ownership
  convention above) against the acting user's `current_location_id`,
  aborts 403 on mismatch, then calls `moveToStage()` and returns the
  fresh opportunity with `stage` loaded as JSON. Covered by
  `tests/Feature/OpportunityStageControllerTest.php`. Registered in
  `routes/web.php` (not `api.php`) — see the routing convention above;
  it's called via same-origin `fetch()` from
  `resources/views/opportunities/board.blade.php` with a session
  cookie and the `X-CSRF-TOKEN` header read from the `csrf-token`
  meta tag, so it needs the `web` middleware group's session/CSRF
  handling. The URL path keeps its `/api/...` prefix for historical
  reasons even though it's not in `api.php` — the prefix is just part
  of the path string, not a routing-file indicator.

### Funnels (Phase 3)
- `FunnelController` (`Route::resource('funnels',
  FunnelController::class)->except('show')`, inside the `auth`
  middleware group) is the admin CRUD: index, create, store, edit,
  update, destroy. Same shape and same tenant-isolation reasoning as
  Contacts CRUD — route-model binding runs through `Funnel`'s
  `BelongsToLocation` scope, and `store` relies on the trait's
  `creating()` auto-fill rather than setting `location_id` manually.
  `slug` is validated unique and `alpha_dash`, ignoring the funnel's
  own row on update.
- Public lead capture is genuinely unauthenticated: `GET /f/{slug}`
  (`funnels.public.show`) and `POST /f/{slug}/submit`
  (`funnels.public.submit`), both in `FunnelPublicController`, live
  outside the `auth` middleware group entirely.
- **This is where the public-route scoping convention above actually
  bites.** `FunnelPublicController::publishedFunnel()` resolves the
  funnel via `Funnel::withoutGlobalScopes()->where('slug',
  ...)->where('is_published', true)->firstOrFail()` — bypassing the
  scope because there's no `Auth::user()` for it to key off anyway —
  and 404s equally for an unpublished or a nonexistent slug, so a
  slug's existence is never leaked either way.
- **`store()` no longer contains the Contact/Pipeline/Opportunity
  creation logic directly — as of Phase 9 Stage 2, it delegates to
  `App\Services\CapturesLeads::capture()`.** That logic (the
  location's default pipeline, falling back to its first pipeline;
  placing the new `Opportunity` on that pipeline's first stage; the
  explicit `location_id` on both rows since there's no authenticated
  user for `BelongsToLocation`'s scope/auto-fill to key off) still
  behaves exactly as before for this caller — `store()` just calls
  `app(CapturesLeads::class)->capture($funnel->location_id,
  $validated['name'], $validated['email'], $validated['phone'],
  $funnel->name, $funnel->id)` now instead of inlining it (the trailing
  `$funnel->id` was added later — see Funnel offer codes below). See
  the `CapturesLeads` entry under Phase 9 Stage 2 below for why this
  moved and what the shared service actually does.
- Covered by `tests/Feature/FunnelControllerTest.php` (admin CRUD
  tenant isolation, same shape as `ContactControllerTest`) and
  `tests/Feature/FunnelPublicControllerTest.php` (published vs.
  unpublished vs. nonexistent slugs all resolve correctly; a
  submission creates exactly one `Contact` and `Opportunity` scoped
  to the funnel's own location; submitting funnel A's form never
  creates data in funnel B's location).
- **Funnel-Calendar linking is complete:** `funnels.calendar_id`
  (nullable FK, `nullOnDelete`) plus `Funnel::calendar(): BelongsTo`
  links a funnel to the `Calendar` its leads should book into —
  chosen from a "Booking Calendar" dropdown (populated from
  `Calendar::orderBy('name')->get()`, already tenant-scoped) on the
  create/edit forms, with a "None" option. This is the concrete case
  for the new `exists`-rule convention above: `calendar_id` is
  validated with `Rule::exists('calendars', 'id')->where(...
  'location_id', Auth::user()->current_location_id)`, not a bare
  `exists:calendars,id`, specifically so a cross-tenant calendar id
  can't validate as legitimate. Covered by two more cases in
  `FunnelControllerTest`: assigning a same-location calendar succeeds,
  and assigning another location's calendar id is rejected
  (`assertSessionHasErrors('calendar_id')`) with `calendar_id`
  confirmed still `null` on the funnel afterward.

### Calendars + Availability Rules (Phase 4, foundational)
- Admin-only foundation for scheduling — no public booking page yet,
  just the `Calendar` and `AvailabilityRule` data model and an admin
  CRUD to manage them. `calendars` (`location_id`, `name`,
  `duration_minutes` default 30, nullable `timezone`, `is_active`
  default true) is a normal `BelongsToLocation` tenant table.
  `availability_rules` (`calendar_id` FK cascadeOnDelete,
  `day_of_week` 0-6, `start_time`, `end_time`) has no `location_id` of
  its own — same situation as `PipelineStage`, scoped only indirectly
  via `calendar_id` → `Calendar` → `location_id`. `Calendar hasMany
  AvailabilityRule` (`availabilityRules()`, ordered by day then start
  time); `AvailabilityRule belongsTo Calendar`.
- `CalendarController` (`Route::resource('calendars',
  CalendarController::class)->except('show')`, inside the `auth`
  middleware group) is the admin CRUD: index, create, store, edit,
  update, destroy. Same shape and tenant-isolation reasoning as
  Contacts/Funnels CRUD — route-model binding through `Calendar`'s
  `BelongsToLocation` scope, `store` relies on the trait's
  `creating()` auto-fill.
- **Availability rules are managed inline on the calendar edit page,
  not via separate endpoints** — chosen over AJAX/mini-endpoints as
  the simplest correct option for a foundational, no-JS-required
  feature: one `<form>` on `calendars/edit.blade.php` submits the
  calendar fields together with the rules in a single `PUT
  /calendars/{calendar}` request. Existing rules render as rows keyed
  by rule id (`rules[{id}][day_of_week|start_time|end_time|remove]`)
  with a "Remove" checkbox; a fixed 3 blank `new_rules[i][...]` rows
  below them are silently skipped if left empty. Adding more than 3
  rules in one sitting means saving and reopening the edit page for
  another batch — an accepted limitation at this stage.
  `CalendarController::syncAvailabilityRules()` applies all of it
  (update/remove/create) in one pass after the calendar itself saves.
- **This is the model case for the new "resolve through the parent
  relation" convention above:** existing rule rows are looked up via
  `$calendar->availabilityRules()->find($ruleId)`, not
  `AvailabilityRule::find($ruleId)` — since `$calendar` is already
  route-model-bound and tenant-verified, a rule id belonging to
  another calendar (same tenant or a different one) simply isn't
  found through that relation and is silently skipped, never updated
  or deleted.
- Covered by `tests/Feature/CalendarControllerTest.php`: index/store
  isolation and edit/update/destroy 404s, same shape as
  `FunnelControllerTest`/`ContactControllerTest`, plus rule-specific
  cases — adding a rule, removing a rule, and (the important one)
  submitting another location's rule id through your own calendar's
  update, asserting it's left completely untouched rather than
  modified or deleted.
- **`AvailabilitySlotCalculator` (data layer, no UI/controller yet):**
  `app/Services/AvailabilitySlotCalculator.php`'s
  `getAvailableSlots(Calendar $calendar, Carbon $date): array`
  computes bookable slots for a calendar day — matches
  `AvailabilityRule`s for that day-of-week, generates candidate slots
  at `duration_minutes` intervals (never one that would extend past
  `end_time`), excludes slots overlapping a non-cancelled
  `Appointment` via proper interval overlap (not exact-match), and
  excludes already-past slots when the date is today (**since changed:
  already-started slots are now excluded on every date, not only today
  — see "Booking: past slots excluded on every date" below**). All math runs
  in the resolved timezone (calendar → location → UTC fallback chain
  — the final `?? 'UTC'` is defensive: `locations.timezone` is `NOT
  NULL DEFAULT 'UTC'` and `calendars.location_id` is required, so
  that branch can't actually be reached today, only guarded against).
  This introduced the `appointments` table (`location_id`,
  `calendar_id`, `contact_id`, UTC `starts_at`/`ends_at`, `status`
  enum `requested`/`booked`/`cancelled` — `requested` was added later,
  see Phase 4b below) purely as a data dependency at the time — no
  controller, routes, or views for it yet (that came with Phase 4b).
- **Performance trade-off from the original foundational pass — now
  closed (booking-engine hardening pass):** `bookedIntervals()` used to
  fetch *all* of a calendar's non-cancelled appointments rather than
  filtering by a date range, prioritizing correctness over query scope
  at the time — date-range filtering across a stored-UTC column
  against a local calendar day has timezone-boundary edge cases that
  are easy to get subtly wrong. It's now bounded: the query filters to
  `[localDate - 24h, localDate + 48h]` (i.e. a full day of padding on
  each side of the requested local day), converted to UTC before use
  in the query, same `->setTimezone('UTC')` discipline as everywhere
  else a local Carbon instance needs to hit a UTC-stored column. 24
  hours per side is deliberately generous rather than an exact
  boundary — the widest real-world UTC offset is +14:00 (Kiribati) to
  -12:00 (Baker Island), so a full day's padding on each side covers
  every timezone (and any DST shift within it) with room to spare,
  without computing or special-casing an exact offset per timezone.
  Over-padding costs a handful of extra rows fetched; under-padding
  risks silently excluding a genuinely overlapping appointment, which
  is the one outcome this can't allow — the trade deliberately favors
  width. `bookedIntervals()` now takes the already-computed
  `$localDate` as a third parameter to build this window. Proven by a
  new case in `AvailabilitySlotCalculatorTest`
  (`...excluded_by_a_bounded_query`) that does two things, not just
  one: confirms results are still correct with appointments weeks
  away, *and* inspects the actual logged SQL (`DB::enableQueryLog()`)
  to confirm the appointments query now filters by `starts_at`/
  `ends_at` at all — proving the query is actually bounded, not just
  that results happen to still come out right.
- Covered by `tests/Unit/AvailabilitySlotCalculatorTest.php` — no
  HTTP, no controllers (uses `Tests\TestCase` + `RefreshDatabase` only
  because the service reads real Eloquent relations). Cases: a single
  rule with no appointments; multiple rules on the same day producing
  correctly separated slot groups; an existing appointment excluding
  only the slots it overlaps (plus proving a *cancelled* appointment
  doesn't block); a partial, non-boundary-aligned overlap still
  excluded; the last slot that exactly fits a window included; a slot
  that would extend past `end_time` never generated; today's date
  with past slots excluded and future ones kept; a day with no
  matching rules returning `[]`; a DST spring-forward day still
  bounding slots to the rule's local start/end times; and the
  calendar → location timezone fallback.

### Public Booking Flow (Phase 4b)
- Completes the loop `AvailabilitySlotCalculator` was built for: a
  genuinely public, unauthenticated booking flow layered onto the
  existing funnel public routes, in the same route group and same
  `publishedFunnel()` resolution (`withoutGlobalScopes()`,
  published-only, identical 404 for unpublished/nonexistent slugs) as
  `show`/`store`. Three routes/methods on `FunnelPublicController`:
  `GET /f/{slug}/book` (`book`), `POST /f/{slug}/book/confirm`
  (`confirmBooking`), `GET /f/{slug}/book/confirmed`
  (`bookingConfirmed`). No `calendar_id` on the funnel → `book()`
  renders a "booking is not available for this offer" view instead of
  erroring.
- **Date-picker design — plain GET + `?date=...`, not a JS/fetch JSON
  endpoint:** picking a date re-renders `book()` with the slot list
  from `AvailabilitySlotCalculator`. Chosen over the Kanban-board-style
  fetch() pattern because it needs no new JSON endpoint or Alpine glue
  and is trivially testable with a plain HTTP GET — a full page
  round-trip per date pick is an accepted v1 trade-off here, same
  "simplest correct option" reasoning as the inline availability-rules
  form on the calendar edit page.
- **Carrying the lead's `Contact` through to booking — session-linked,
  re-verified, with a case-insensitive email fallback (updated after an
  initial version of this that only did a fresh email lookup — see the
  bug writeup below):** `store()` stashes the just-created `Contact`'s
  id in the session, scoped by funnel slug —
  `session(["funnel_contact_id.{$funnel->slug}" => $contact->id])` —
  so a visitor with two different funnel submissions active in one
  session doesn't collide. `sessionContactFor()` reads that value and
  re-verifies it against the *current* funnel's `location_id` before
  ever returning it (see the new session-data convention above).
  `book()` uses it to pre-fill the name/email/phone fields (still
  editable) instead of making the visitor retype everything.
  `confirmBooking()` uses the re-verified session `Contact` directly
  when present — sidestepping email matching entirely — and only falls
  back to a fresh lookup, matched case-insensitively
  (`whereRaw('LOWER(email) = ?', [strtolower($email)])`), for a
  visitor with no session link at all (e.g. a shared/bookmarked link
  straight to `/f/{slug}/book`).
- **The critical race-condition guard:** `confirmBooking()` re-runs
  `AvailabilitySlotCalculator` for the submitted date immediately
  before booking (not trusting whatever was shown when the page
  loaded) and only proceeds if the submitted `start_time` is still in
  the fresh list; otherwise it redirects back to `book()` (same date)
  with a `start_time` session error and creates nothing. Slot times
  returned by the calculator are in the calendar's resolved timezone —
  explicitly `->setTimezone('UTC')` before being stored, since
  Eloquent's datetime cast stores whatever timezone the Carbon
  instance already holds rather than converting for you (see the
  `starts_at`/`ends_at` comment on `Appointment`).
- **Concurrency limitation from the original pass — now closed
  (booking-engine hardening pass), via two layers, not one:** the
  re-validation above only ever closed the "page was loaded a while
  ago, slot got taken since" case — a plain read, so two requests
  could still both pass it at the exact same instant and both proceed
  to create an `Appointment` for it. Both pieces of the "future
  hardening" this note used to flag are now actually in place:
  1. **A pessimistic lock**, inside `confirmBooking()`'s
     `DB::transaction()`, right before `Appointment::create()`: locks
     every non-cancelled `Appointment` on this calendar overlapping
     the exact slot being booked (`->lockForUpdate()`), then does the
     real overlap check against *that* locked result — not the
     calculator's earlier, pre-lock one. A concurrent request racing
     this one either blocks until this transaction commits (then
     correctly sees the row just inserted and bails out), or —
     **critically** — finds nothing to lock yet and proceeds anyway,
     if this is a genuinely first booking of that slot with no prior
     row for either transaction to lock. That gap is what layer 2
     closes.
  2. **A DB-level unique index**, added via migration, on
     `(calendar_id, starts_at)` scoped to non-cancelled appointments —
     the backstop for exactly that "nothing exists yet to lock" case.
     Neither database this app runs on (MySQL in production, SQLite
     for local/tests — see `config/database.php`) supports a true
     partial/filtered unique index (Postgres/SQL Server's
     `UNIQUE (...) WHERE status <> 'cancelled'` has no MySQL/SQLite
     equivalent), so it's emulated the portable way both actually
     support: a generated column, `active_slot_marker`, that evaluates
     to `1` for a non-cancelled appointment and `NULL` for a cancelled
     one, included in a composite unique index alongside
     `(calendar_id, starts_at)`. NULL is never considered equal to
     another NULL for unique-index purposes on either database, so any
     number of cancelled appointments can freely share a slot while
     two non-cancelled ones for the same slot collide and the second
     `INSERT` is rejected. **Explicitly not** a plain unique index on
     `(calendar_id, starts_at, status)` — that's not equivalent and
     would be a bug: `status` being part of the key there means only
     two appointments with the *exact same* status value would
     collide, so a `'requested'` and a `'confirmed'` row for the same
     slot could still coexist. The second `Appointment::create()`
     losing this race surfaces as Laravel's own
     `Illuminate\Database\UniqueConstraintViolationException`
     (driver-portable — both `MySqlConnection` and `SQLiteConnection`
     detect their own driver's unique-violation error and Laravel
     throws this specific subclass of `QueryException` for it), caught
     in `confirmBooking()` alongside a new
     `App\Exceptions\AppointmentSlotUnavailableException` (thrown by
     the lockForUpdate() check above) and converted to the same
     user-facing "that time was just booked" redirect either way.
  Covered by `tests/Unit/AppointmentActiveSlotUniqueIndexTest.php`
  (bypasses the booking flow entirely — `Appointment::create()` called
  directly, twice — to prove the constraint itself works,
  independent of the application-level lock: two non-cancelled
  appointments for the same calendar/start time collide; a
  `'requested'` and a `'confirmed'` one for the same slot *also*
  collide, proving the `(calendar_id, starts_at, status)` shortcut
  really would have been wrong; a cancelled appointment never blocks
  reusing its slot; a different calendar or a different start time
  never collides) and a new case in `FunnelBookingTest`
  (`...runs_a_locked_overlap_check_before_creating_the_appointment`)
  that confirms a normal booking still succeeds with the lock in place
  and that the locked query actually runs — and, since SQLite compiles
  `lockForUpdate()` to a silent no-op (it has no row-level locking
  syntax; see `Illuminate\Database\Query\Grammars\SQLiteGrammar::
  compileLock()`), separately compiles the identical query shape
  against a real `MySqlGrammar` to confirm `FOR UPDATE` is actually
  emitted for the production driver, since that can't be observed
  against the local/test one. The already-existing race test (slot
  taken between page load and submission) still passes unmodified,
  now backed by an actual database-enforced guarantee rather than just
  the softer re-validation read.
- Contact/Appointment creation, and the Opportunity stage move, all
  run inside one `DB::transaction()`. `confirmBooking()` looks up the
  lead's existing `Opportunity` (by `location_id` + `contact_id`) and,
  if the pipeline has a stage literally named **"Booking Requested"**
  (confirmed against the actual seeded name in `DatabaseSeeder` and
  `RegisteredUserController`), moves it there via `moveToStage()` —
  the only sanctioned way to change stage, so `OpportunityStageChanged`
  still fires. New appointments are created with `status: 'requested'`
  (added to the enum — see the appointments-table note above).
- The controller never reads a client-supplied `calendar_id` or
  `location_id` anywhere in `confirmBooking()` — it always uses
  `$funnel->calendar_id`/`$funnel->location_id`, so there's no code
  path for a submitted cross-tenant calendar id to do anything at all.
- Covered by `tests/Feature/FunnelBookingTest.php`: the booking page
  rendering real slots from the real `AvailabilitySlotCalculator` (not
  a mock); the no-calendar message; a valid booking creating exactly
  one `Appointment` with the correct `location_id`/`calendar_id`; the
  Opportunity moving to "Booking Requested" without duplicating the
  `Contact`/`Opportunity`; **the double-booking race test** — load the
  page, create a conflicting `Appointment` in between, then submit the
  now-stale selection and assert it's rejected with nothing created;
  a cross-tenant `calendar_id`/`location_id` submitted in the request
  body being silently ignored, with the resulting appointment still
  pointing at the funnel's own tenant; the email-casing regression
  (submit as `Test@Example.com`, book as `test@example.com`, exactly
  one `Contact`, appointment's `contact_id` matches the Opportunity's);
  the same case-insensitive match with no session link at all (proves
  the `whereRaw` fallback directly); the booking page pre-filling
  name/email/phone from the same-session submission; and a session
  value from funnel A's location planted under funnel B's own session
  key being ignored rather than honored (the re-verification test).
- **Thank-you-page link to booking is complete:** the original lead
  capture flow (`funnels/public.blade.php`'s `session('submitted')`
  state) had no way to reach `/f/{slug}/book` at all — fixed by adding
  a "Book Your Appointment" link there, guarded by the exact same
  `$funnel->calendar_id && $funnel->calendar` condition
  `FunnelPublicController@book` itself uses, so a funnel with no
  calendar keeps the plain thank-you message rather than showing a
  pointless/broken link. Covered by two more cases in
  `FunnelPublicControllerTest`, both driving the real `submit` →
  thank-you-page flow rather than injecting session state directly:
  the link appears when the funnel has a calendar, and is absent when
  it doesn't.
- **Bug: case-sensitive email matching silently orphaned bookings from
  their lead.** Manual testing found that submitting a lead as
  "Test1@gmail.com" and then booking as "test1@gmail.com" created a
  *second*, unlinked `Contact` — because `confirmBooking()`'s original
  `Contact` lookup was a plain `where('email', $email)`, and email
  addresses aren't case-sensitive but that comparison was. The
  Opportunity stage-move to "Booking Requested" then silently never
  ran, since it's keyed off the *original* contact's `contact_id`,
  which the appointment was never attached to. Root cause wasn't
  really "the lookup should be case-insensitive" (though it should be,
  and now is — see above) — it was that the booking form made a human
  retype an email at all, which is exactly where casing/typo drift
  comes from. The actual fix is the session-carry-through described
  above; the case-insensitive `whereRaw` is the secondary hardening for
  visitors who never went through the lead form in this session to
  begin with.

### Conversations (Phase 5a — data model + outbound SMS, no public webhook yet; built + code-reviewed, UNVERIFIED against a real send — see below)
- `messages` (`location_id` `BelongsToLocation`, `contact_id` FK,
  `direction` enum `inbound`/`outbound`, `body` text, nullable
  `twilio_sid`, `status` enum `queued`/`sent`/`delivered`/`failed`/
  `received` default `queued`) is a normal tenant table.
  `Message belongsTo Contact`; `Contact::messages(): HasMany`. Also
  added a nullable `locations.twilio_phone_number`. **Outbound sending
  doesn't use it:** the sender always sends from the single global
  `config('services.twilio.phone_number')`. **Inbound does:** the Phase 5b
  webhook (and so STOP/START handling) finds the location by matching the
  `To` number against this column. **Nothing in the app can set it:** no UI
  or code writes it, only `Location::$fillable` lists it, so today it has to
  be set by hand (e.g. tinker) for inbound SMS to reach a location.
- **`SmsSender` is the template for wrapping any third-party API** —
  see the new Conventions entry above for the general shape. Concretely
  here: `App\Services\SmsSender` (interface) / `TwilioSmsSender`
  (real implementation, wraps `Twilio\Rest\Client`) / `SmsSendResult`
  (value object — `successful`, `sid`, `errorMessage`). `send()` never
  throws: `TwilioSmsSender` catches any Twilio exception internally
  and returns a failed `SmsSendResult` instead, so callers have one
  uniform way to branch on outcome.
- `SendSmsMessage implements ShouldQueue` (`app/Jobs/`) takes an
  already-created `Message` (status `queued`, `location_id` already
  set — queued jobs run with no authenticated user, so nothing here
  can rely on `Auth::user()` or `BelongsToLocation`'s auto-fill).
  `handle(SmsSender $sender)` resolves the sender via the container
  (swappable in tests), updates `status`/`twilio_sid` to `sent` on
  success, and on failure — whether a returned failed result or a
  genuinely unexpected exception — logs via `Log::error()` and sets
  `status: 'failed'`, never letting anything throw out of the job.
- `MessageController@store` (`POST /messages`, `auth` middleware, no
  view yet — that's Part C) creates the `Message` and dispatches
  `SendSmsMessage`. Same `exists`-rule avoidance as the established
  convention: `contact_id` is validated as a plain integer, not
  `exists:contacts,id`, and resolved via `Contact::findOrFail()`
  instead — which runs through the live `BelongsToLocation` scope
  here (the user is authenticated, unlike a public route), so a
  cross-tenant `contact_id` 404s before any `Message` is created.
  `location_id` is set explicitly from
  `Auth::user()->current_location_id`.
- **Tests never make a real Twilio API call:** `Tests\Fakes\
  FakeSmsSender` is bound in place of `TwilioSmsSender` for every test
  that touches sending, and because the real binding in
  `AppServiceProvider` is a lazy singleton closure, the real
  `Twilio\Rest\Client` is never constructed unless something actually
  resolves `SmsSender::class` first — which these tests never let
  happen. Covered by `tests/Feature/MessageControllerTest.php`
  (`Queue::fake()` + `assertPushed` for a valid send with the right
  `location_id`/`contact_id`; a cross-tenant `contact_id` 404s,
  creates no `Message`, and never dispatches the job) and
  `tests/Feature/SendSmsMessageTest.php` (calls
  `(new SendSmsMessage($message))->handle($fakeSender)` directly, no
  queue worker — success sets `sent` + `twilio_sid`; failure sets
  `failed` and asserts, via `Log::spy()`, that the error was logged
  rather than thrown).
- **Not committed, must be set manually:** `TWILIO_ACCOUNT_SID`,
  `TWILIO_AUTH_TOKEN`, and `TWILIO_PHONE_NUMBER` are in `.env.example`
  as obviously-fake placeholders only. Outbound sending won't actually
  work in any environment until real Twilio credentials are added to
  that environment's own `.env` by hand.
- **UNVERIFIED against a real Twilio send — blocked on a trial-account
  restriction, not a code issue.** Everything above is built and
  code-reviewed (tests pass, and prove the plumbing — job, status
  transitions, tenant isolation — is wired correctly against a fake
  sender), but a real send through `TwilioSmsSender` has not actually
  succeeded end-to-end. A real attempt failed with: *"Invalid template
  name. Trial accounts can only use predefined SMS templates."* —
  Twilio trial accounts can't send arbitrary/custom message bodies
  (like the appointment-confirmation text this feature sends), only
  pre-approved template messages, until the account is upgraded to
  paid. Revisit and actually verify a real send once the Twilio
  account in use is upgraded — don't assume this phase is
  production-ready against live Twilio before that happens.

### Conversations (Phase 5b — inbound SMS webhook, complete)
- `POST /webhooks/twilio/sms` (`TwilioWebhookController@sms`) is
  public — not in the `auth` group — but protected by the new
  `twilio.signature` middleware (`App\Http\Middleware\
  VerifyTwilioSignature`, aliased in `bootstrap/app.php`) instead,
  which runs before any other logic and aborts 403 on a missing or
  invalid `X-Twilio-Signature`. That middleware validates via
  `Twilio\Security\RequestValidator` against `config('services.
  twilio.token')`, `request()->fullUrl()`, and `request()->post()`.
  The route is also explicitly excluded from CSRF validation in
  `bootstrap/app.php` (`$middleware->validateCsrfTokens(except:
  [...])`) — Twilio's POST carries no Laravel CSRF token, and
  signature verification is what authenticates this route instead.
- **Caveat: `request()->fullUrl()` may not match the public URL
  Twilio actually POSTed to, once this is behind a reverse proxy or
  tunnel.** Signature validation needs the *exact* public URL Twilio
  used — fine for direct requests, but behind ngrok, a load balancer,
  or real hosting, the scheme/host Laravel sees can differ from
  what's publicly reachable, which would make a genuinely valid
  signature fail this check. If that happens, look at Laravel's
  trusted-proxy config (the `TrustProxies` middleware / `X-Forwarded-
  *` headers) before assuming the signature itself is wrong — this is
  flagged in a comment directly on `VerifyTwilioSignature` too.
  Revisit once this actually goes live behind ngrok or real hosting;
  assuming direct requests for now.
- **Resolving a `Location` by the `To` number is deliberately
  cross-tenant** — there's no `location_id` to scope this lookup by
  yet, it's what we're discovering. This is safe specifically because
  `VerifyTwilioSignature` has already run and proven the request came
  from *our* Twilio account about a message sent to *one of our own*
  verified numbers — it's trusting Twilio's signed assertion of which
  of our numbers received it, not an arbitrary claim from an
  unauthenticated client the way an unscoped lookup on a public form
  would be. No match on `twilio_phone_number` → empty 200 TwiML, no
  error (an unrecognized number isn't a transient failure worth
  Twilio retrying). Once a `Location` is found, the `Contact`
  lookup-or-create by the `From` number *is* scoped explicitly by
  `location_id` — same discipline as the Funnels public routes,
  since `BelongsToLocation`'s scope is inert with no authenticated
  user.
- Every inbound message creates a `Message` with `direction:
  'inbound'`, `status: 'received'`, `body` from `Body`, `twilio_sid`
  from `MessageSid`, and the controller always responds with the
  minimal `<?xml version="1.0" encoding="UTF-8"?><Response></
  Response>` TwiML so Twilio doesn't treat it as a failure.
- Covered by `tests/Feature/TwilioWebhookTest.php`, with every test
  signature computed via Twilio's own `RequestValidator` against a
  fake token bound in `config()` — never hardcoded. Cases: a valid
  signature with a matching `To` creates exactly one `Message` and
  `Contact`, scoped correctly; a second inbound message from the same
  number reuses that `Contact` rather than duplicating it; **an
  invalid or missing signature is rejected with 403 and creates
  nothing** (the important one); a valid signature with an
  unrecognized `To` returns 200 and creates nothing, not an error;
  and two locations with different numbers — an inbound message to
  location A's number never creates data under location B, even when
  the `From` number coincidentally matches an existing contact there.

### Conversations (Phase 5c — inbox UI, complete; closes Phase 5)
- `ConversationController@index` (`GET /conversations`) lists
  `Contact`s that have at least one `Message`
  (`Contact::whereHas('messages')`), ordered by their most recent
  message's `created_at` descending via `withMax('messages',
  'created_at')` + `orderByDesc('messages_max_created_at')`, with a
  truncated preview of the last message body. That preview comes from
  the new `Contact::latestMessage(): HasOne` relation (a
  `latestOfMany()` `Message`), eager-loaded alongside — avoids pulling
  every message for a contact just to read the last one. No manual
  `location_id` filtering, same as everywhere else.
- `ConversationController@show(Contact $contact)`
  (`GET /conversations/{contact}`) is route-model-bound and
  tenant-safe via the same live `BelongsToLocation` scope as every
  other admin controller — no extra check needed. Loads all of that
  contact's messages in chronological order (inbound and outbound
  interleaved) for the thread view.
- Thread view (`conversations/show.blade.php`) reuses existing
  Tailwind patterns rather than inventing new styling: the same
  card container as other admin pages, plain flex (`justify-start`/
  `justify-end`) with the app's existing color tokens (indigo-600 for
  outbound, gray-100/700 for inbound) for the bubbles, and the
  existing `x-text-input`/`x-primary-button`/`x-input-error`
  components for the send form at the bottom.
- **The send form posts to the existing `messages.store` route
  (`MessageController@store`) with `contact_id` as a hidden field —
  no new send endpoint was needed.** `MessageController@store`
  already redirected via `redirect()->back()`; this was verified,
  not assumed, to correctly return to the conversation thread page,
  since the form's `action` posts from that exact page and the
  browser's `Referer` header reflects it. The test drives this
  explicitly with `$this->from($threadUrl)->post(...)` and asserts
  the redirect target, rather than trusting `back()` blindly.
- Covered by `tests/Feature/ConversationControllerTest.php`: index
  tenant isolation (also proving a contact with zero messages is
  excluded from the list); index ordering by most-recent-message
  descending; `show()` 404s for a cross-tenant contact; `show()`
  renders inbound/outbound messages in correct chronological order;
  and sending from the thread (`Queue::fake()`, same pattern as
  `MessageControllerTest`) creates the message, redirects back to
  that same thread, and the thread then displays it.

### Campaigns (Phase 6, Stage 1 — data model + admin CRUD only)
- **No execution engine as of this stage** — that's Stage 2, below,
  which is now complete. `campaigns`/`campaign_steps`/
  `campaign_enrollments` exist and can be managed through the admin
  UI, but nothing built in *this* stage enrolls a `Contact`, advances
  an enrollment through its steps, or sends anything automatically —
  `trigger_event` on a `Campaign` is still just a string field, not
  wired to any actual event listener (that's Stage 3, still open).
  Same incremental approach as `AvailabilitySlotCalculator` (Phase 4):
  build and test the data layer in isolation first, wire up execution
  later.
- `campaigns` (`location_id` `BelongsToLocation`, `name`,
  `trigger_event`, `is_active` default true) is a normal tenant
  table. `campaign_steps` (`campaign_id` FK cascadeOnDelete,
  `position`, `channel` enum `sms`/`email`, `body`, `delay_minutes`
  default 0) has no `location_id` of its own — same situation as
  `AvailabilityRule`/`PipelineStage`, scoped only indirectly via
  `campaign_id` → `Campaign` → `location_id`. `campaign_enrollments`
  (`location_id` `BelongsToLocation`, `campaign_id`, `contact_id`,
  nullable `current_step_id` → `campaign_steps` with `nullOnDelete` —
  an enrollment shouldn't vanish just because the step it's on gets
  deleted later, `status` enum `active`/`completed`/`cancelled`
  default `active`) exists as a table + model
  (`CampaignEnrollment belongsTo Campaign/Contact/currentStep`) but
  nothing creates rows in it yet. `Campaign hasMany CampaignStep`
  (`steps()`, ordered by `position`) and `hasMany CampaignEnrollment`
  (`enrollments()`); `CampaignStep belongsTo Campaign`.
- `CampaignController` (`Route::resource('campaigns',
  CampaignController::class)->except('show')`, inside the `auth`
  middleware group) is the admin CRUD: index, create, store, edit,
  update, destroy — same shape and tenant-isolation reasoning as
  Calendars/Contacts/Funnels CRUD.
- **Steps are managed inline on the campaign edit page, reusing
  Calendars' inline-availability-rules pattern exactly** — proven
  there already, so no new pattern was invented: one `<form>` submits
  the campaign fields together with its steps in a single `PUT
  /campaigns/{campaign}` request. Existing rows come in keyed by step
  id (`steps[{id}][channel|body|delay_minutes|remove]`) with a
  "Remove" checkbox; a fixed 3 blank `new_steps[i][...]` rows below
  them are silently skipped if left without a body.
  `CampaignController::syncSteps()` is a near-literal mirror of
  `CalendarController::syncAvailabilityRules()`.
- **Email steps are rejected (added in M0 clean-up).** `campaign_steps.channel`
  is still an `sms`/`email` enum, but email sending isn't implemented, so
  `update()` accepts only `sms` (`Rule::in(['sms'])`) for new and existing
  steps, and the editor no longer offers Email. A legacy email step shows as
  "Email (not supported)" rather than being silently shown, and re-saved, as
  SMS, and it can still be removed (`exclude_if:steps.*.remove,1` skips the
  channel check on removed rows). `update()` validates the steps before it
  saves the campaign fields, so a rejected step saves nothing. Step errors
  are passed through `Arr::flatten()` before `x-input-error`, because
  `$errors->get('steps.*')` is keyed by field and the component would
  otherwise echo an array. (`calendars/edit.blade.php` got the same fix for
  `rules.*`/`new_rules.*` in M1 Stage 0. Any future `x.*` error display
  needs it too.) Covered by
  `CampaignControllerTest`. Re-allow email when email sending exists.
- **Same tenant-check discipline as `AvailabilityRule`:** existing
  step rows are resolved via `$campaign->steps()->find($stepId)`,
  never a bare `CampaignStep::find($id)` — since `$campaign` is
  already route-model-bound and tenant-verified, a step id belonging
  to another campaign (same tenant or a different one) simply isn't
  found through that relation and is silently skipped, never updated
  or deleted.
- **Blade gotcha caught before it shipped:** an early draft of
  `campaigns/edit.blade.php` wrote
  `:value="old(\"steps.{$step->id}.body\", ...)"` — nesting a
  double-quoted, interpolated PHP string literal inside a Blade
  *component*'s `:value="..."` binding (itself double-quoted), which
  breaks Blade's attribute-quote parsing. This is different from
  `calendars/edit.blade.php`'s plain `<input value="{{ old(\"...\")
  }}">`, where `{{ }}` is just an echo with no such constraint —
  components and plain echoed attributes don't have the same quoting
  rules. Fixed by using single-quoted string concatenation instead:
  `old('steps.'.$step->id.'.body', ...)`. Worth remembering before
  reusing this exact inline-rows pattern again with `<x-text-input>`
  instead of a plain `<input>`.
- Covered by `tests/Feature/CampaignControllerTest.php`: index/store
  isolation and edit/update/destroy 404s, same shape as
  `CalendarControllerTest`, plus step-specific cases — adding,
  editing, and removing a step, and (the important ones, mirroring
  `CalendarControllerTest`'s availability-rule test exactly) two
  cases proving a smuggled foreign-location step id through your own
  campaign's update is silently ignored — whether the attempted
  operation was an edit or a removal — leaving the real owner's step
  completely untouched.

### Campaigns (Phase 6, Stage 2 — execution engine, complete)
- **No trigger/auto-enrollment as of this stage** — that's Stage 3,
  below, which is now also complete. This stage only builds the
  machinery to walk an *already-created* `CampaignEnrollment` through
  its campaign's steps — nothing built in *this* stage calls
  `enroll()` on its own. `trigger_event` was still an inert string
  field until Stage 3 wired it to a real event listener.
- `App\Services\EnrollsContacts::enroll(Contact $contact, Campaign
  $campaign): CampaignEnrollment` creates the enrollment (`status:
  'active'`, `location_id` set explicitly from `$campaign->location_id`
  — never via `BelongsToLocation` auto-fill, since this may end up
  called from a queued job or event listener later with no
  authenticated user) and dispatches `SendCampaignStep` for the
  campaign's *first* step, delayed by that first step's own
  `delay_minutes` — a sequence can have an initial delay before its
  very first message, not just between later messages.
  `EnrollsContacts::cancel(CampaignEnrollment $enrollment): void`
  just sets `status: 'cancelled'`; nothing else is needed, given how
  `SendCampaignStep` is written (see the next bullet, and the new
  cancellation-pattern convention above).
- `App\Jobs\SendCampaignStep implements ShouldQueue` (constructor:
  `CampaignEnrollment $enrollment`, `CampaignStep $step`) is the
  reusable cancellation-pattern in practice (see Conventions above):
  `handle()` re-fetches the enrollment fresh via
  `CampaignEnrollment::find($this->enrollment->id)` first thing and
  no-ops immediately if it's not found or `status !== 'active'` —
  this, not un-queuing a pending delayed job, is the entire
  cancellation mechanism. If still active: for `channel: 'sms'`, it
  creates a `Message` (`direction: 'outbound'`, explicit `location_id`
  from the enrollment, `status: 'queued'`) and dispatches the existing
  `SendSmsMessage` job — reusing Phase 5's sending infrastructure
  rather than reimplementing it. **For `channel: 'email'`, it only
  logs (`Log::info`) that email sending isn't implemented yet and
  moves on — a known, deliberate gap (no email infra exists at all
  yet), not a bug, and not a blocker for finishing the SMS path.**
  Either way, it then updates `enrollment.current_step_id` to this
  step, looks up the campaign's next step by `position`, and either
  dispatches a new `SendCampaignStep` for it (delayed by that *next*
  step's own `delay_minutes`) or, if there is no next step, marks the
  enrollment `completed`.
- Covered by `tests/Feature/CampaignExecutionTest.php`, unit-level
  throughout — no real queue worker, `Queue::fake()` +
  `assertPushed`/`assertNotPushed` to check what gets dispatched (and
  its delay), `->handle()` called directly to observe side effects,
  same style as `SendSmsMessageTest`. Cases: enrolling dispatches the
  first step's job with that step's own delay; running a step's job
  creates a `Message` and dispatches `SendSmsMessage` (no real Twilio
  call); running a step's job dispatches the next step's job with the
  *next* step's own `delay_minutes`; running the last step's job marks
  the enrollment `completed` and dispatches nothing further;
  **running a step's job against an enrollment that was cancelled
  since the job was constructed sends nothing and dispatches nothing
  further** — the critical proof that the cancellation mechanism
  actually works, by constructing the job with a pre-cancellation
  enrollment instance and only cancelling afterward, before calling
  `handle()`; `cancel()` sets `status: 'cancelled'`; and `enroll()`
  sets `location_id` explicitly when called with no authenticated
  user at all (proving it doesn't blow up or silently omit it).

### Campaigns (Phase 6, Stage 3 — trigger engine, complete; closes Phase 6 for SMS only)
- Auto-enrollment: a `Contact` is enrolled into a matching `Campaign`
  automatically when their `Opportunity` enters a pipeline stage whose
  name matches that campaign's `trigger_event`. Nothing manual is
  needed at either the creation or move-to-stage call site — see the
  next two bullets for how both paths funnel into the same listener.
- `Opportunity::booted()` (new) dispatches `OpportunityStageChanged($opportunity,
  null, $opportunity->pipeline_stage_id)` from a `created()` hook
  whenever a freshly-created `Opportunity` already has a
  `pipeline_stage_id` — creating an opportunity with an initial stage
  now counts as "entering" that stage, same as a later `moveToStage()`
  call, so any code that creates an `Opportunity` with a stage (now or
  in the future) fires the trigger-relevant event without that call
  site needing to know about triggers at all. `OpportunityStageChanged.
  oldStageId` is now `?int` (was `int`) to carry this `null` "no prior
  stage" case; `moveToStage()`'s own dispatch is unchanged.
- `App\Listeners\EnrollContactsOnStageEntry` (registered via
  `Event::listen(OpportunityStageChanged::class, ...)` in
  `AppServiceProvider::boot()` — **explicit registration, not
  auto-discovery:** this app's `bootstrap/app.php` never calls
  `->withEvents()`, so Laravel's `app/Listeners` auto-discovery isn't
  active here, unlike a stock Laravel 11+ skeleton) handles both
  dispatch paths with one code path: resolves the entered stage's name
  (see the stale-relation gotcha in Conventions above for why this is
  `PipelineStage::find($event->newStageId)->name`, not
  `$opportunity->stage?->name`), builds
  `"opportunity_stage:{stage name}"`, and looks up active `Campaign`s
  in the opportunity's own `location_id` with exactly that
  `trigger_event` — **name-based matching, not stage-id-based,**
  consistent with the existing "Booking Requested"/"Booking Confirmed"
  stage-lookup-by-name pattern elsewhere in the app (see
  `FunnelPublicController`), not a new convention. Location filtering
  is explicit via `Campaign::withoutGlobalScopes()->where('location_id',
  $opportunity->location_id)`, not a reliance on `BelongsToLocation`'s
  scope, since this listener may run with no authenticated user (a
  queued job, a future non-HTTP trigger source) — same reasoning as
  every other "queued job"/"public route" explicit-filter case in this
  app. For each matching campaign, **the idempotency guard**: skips
  (does not enroll again) if the opportunity's contact already has an
  `active` `CampaignEnrollment` for that specific campaign — without
  this, the same lead could be double-enrolled if this event ever
  fires twice for the same transition. Otherwise calls
  `EnrollsContacts::enroll($contact, $campaign)` (Stage 2's service,
  unchanged).
- **Admin form:** `trigger_event` on the campaign create/edit forms
  (`resources/views/campaigns/_form.blade.php`) is now a `<select>` of
  `"opportunity_stage:{name}"` options, not a free-text field — built
  from `CampaignController::stageNames()`, the distinct pipeline stage
  names across the current location's pipelines. That query
  (`PipelineStage::whereHas('pipeline')->distinct()->orderBy('name')->pluck('name')`)
  needs no manual `location_id` filtering: `whereHas('pipeline')`
  applies `Pipeline`'s own `BelongsToLocation` global scope to the
  subquery automatically, the same way a global scope applies anywhere
  else — `PipelineStage` itself still has none of its own (unchanged
  from the Phase 2 note above). If the location has no pipeline
  stages at all yet, the dropdown is replaced with a plain explanatory
  message rather than rendering empty/broken. The campaign's *current*
  `trigger_event` value is always kept selectable even if it no longer
  matches any known stage name (a renamed/deleted stage, or Stage 1
  data predating this dropdown) — added specifically so opening and
  re-saving an existing campaign unchanged can't silently rewrite its
  trigger to a different value just because the dropdown didn't
  recognize it.
- Covered by `tests/Feature/CampaignTriggerTest.php`. The event-firing
  case: creating an `Opportunity` with an initial stage dispatches
  `OpportunityStageChanged` with `oldStageId === null` (via
  `Event::fake([OpportunityStageChanged::class])`, same
  only-fake-this-event pattern as `OpportunityTest`, to keep Eloquent's
  own creating/saving events — and `BelongsToLocation`'s auto-fill —
  working). The integration cases (no event faking, so the real
  listener runs): a matching active campaign auto-enrolls the
  contact on initial creation; **the same scenario but the contact
  already has an active enrollment for that campaign creates no
  second one** (the idempotency guard, the critical test here); moving
  an opportunity via `moveToStage()` (not just fresh creation) also
  correctly triggers a matching campaign — this is the test that
  caught the stale-relation bug above; a campaign in a different
  location with an exactly-matching `trigger_event` string is never
  triggered by an opportunity in another location; and an inactive
  campaign with a matching `trigger_event` enrolls no one. Plus two
  view-smoke tests for the new dropdown: it renders
  `opportunity_stage:{name}` options built from real pipeline stage
  names on both the create and edit pages, and the create page shows
  the empty-state message when the location has no pipeline stages
  yet.

### Appointment completion + reputation trigger (Phase 7, Stage 1)
- Adds a `completed_at` (nullable timestamp) column to `appointments`,
  set by a new `AppointmentController@complete(Appointment $appointment)`
  — same route-model-bound, tenant-safe shape as `confirm()`/`cancel()`
  (a cross-tenant appointment id simply 404s before the method body
  runs, no manual `location_id` check needed). Registered as
  `POST /appointments/{appointment}/complete` in `routes/web.php`,
  alongside `confirm`/`cancel`.
- **Only a `confirmed`, not-yet-completed appointment can be
  completed** — completing one that was never confirmed, was
  cancelled, or is already completed is rejected (a flashed
  `session('error')`, nothing changed) rather than silently allowed or
  silently ignored; the appointments index now renders that flash
  alongside the existing `session('status')` one. `status` itself is
  *not* changed to some new `'completed'` value — it stays
  `'confirmed'`, and `completed_at` being non-null is what represents
  completion. The index's "Mark Completed" button is shown only when
  `status === 'confirmed' && ! completed_at`; once completed, a small
  "Completed" badge renders next to the status badge instead.
- `App\Events\AppointmentCompleted` (plain event, same shape as
  `OpportunityStageChanged`/exactly the established pattern) is
  dispatched from `complete()` on success.
  `App\Listeners\EnrollContactsOnAppointmentCompletion` (registered
  via `Event::listen()` in `AppServiceProvider::boot()`, same
  explicit-registration reasoning as `EnrollContactsOnStageEntry` —
  see that note above) is a near-literal copy of
  `EnrollContactsOnStageEntry`'s shape, simplified: no stage name to
  resolve, just a single fixed `trigger_event` string,
  `'appointment_completed'`. Finds active `Campaign`s in the
  appointment's own `location_id` with exactly that `trigger_event`
  (same explicit `withoutGlobalScopes()->where('location_id', ...)`
  filtering, same reasoning — this listener may run with no
  authenticated user) and enrolls the appointment's contact into each
  via `EnrollsContacts`, skipping any campaign the contact already has
  an `active` enrollment for — the same idempotency guard as the
  stage-entry listener, for the same reason (this event firing twice
  for the same appointment must not double-enroll).
- **Admin form:** the `trigger_event` dropdown
  (`campaigns/_form.blade.php`) now always offers a fixed
  `"appointment_completed"` option — labeled "When an appointment is
  marked completed" — merged in ahead of the per-stage
  `"opportunity_stage:{name}"` options built from the location's
  pipelines. Unlike the per-stage options, this one doesn't depend on
  any pipeline existing, so the old "no pipeline stages yet" empty
  state (Phase 6 Stage 3) no longer means an empty/broken dropdown —
  the dropdown always has at least this one option now. That old
  message is kept, but only as a secondary hint shown below the
  (now never-empty) dropdown when there are no stage-based options,
  rather than replacing the dropdown entirely.
- Covered by two test files. `AppointmentControllerTest` (extended):
  cannot complete another location's appointment (same 404 pattern as
  confirm/cancel); completing a confirmed appointment sets
  `completed_at` and dispatches `AppointmentCompleted`
  (`Event::fake()` + `assertDispatched`); completing a non-confirmed
  appointment is rejected — `completed_at` stays null, status
  unchanged, `session('error')` present, event not dispatched; and
  (an extra case beyond what was strictly asked, cheap to add given
  the guard already existed) completing an already-completed
  appointment is also rejected rather than silently resetting
  `completed_at` to a new timestamp. `AppointmentCompletionTriggerTest`
  (new, mirrors `CampaignTriggerTest`'s shape exactly): a matching
  active campaign auto-enrolls the appointment's contact; the
  idempotency case — an already-actively-enrolled contact is not
  double-enrolled; a campaign in a different location with an
  exactly-matching `trigger_event` is never triggered; and an inactive
  campaign with a matching `trigger_event` enrolls no one.

### Dynamic review link + message placeholders (Phase 7, Stage 2; closes Phase 7)
- Adds a nullable `google_review_url` (string) column to `locations`,
  now in `Location::$fillable`. No admin UI of any kind existed for
  editing `Location`-level settings before this — locations were only
  ever created via registration or tinker — so this is also the first
  such page.
- **`LocationSettingsController`** (`edit`/`update` only, `auth`
  middleware, `GET`/`PUT /settings`) is deliberately *not* a
  route-model-bound resource controller — there's one settings page
  per location, not a list, so both methods act directly on
  `Auth::user()->currentLocation` with no `{location}` route
  parameter at all. **This makes it tenant-safe by construction, not
  by a check:** unlike every other controller in this app (which
  needs an explicit 404-on-cross-tenant-id test because a malicious id
  could be substituted into the URL), there is structurally no id in
  this route to substitute — `update()` can only ever act on whichever
  location `current_location_id` already points to. Proven, not just
  asserted, by `LocationSettingsControllerTest`'s "only ever affects
  the authenticated user's own current location" test: acting as user
  A and submitting the update changes only location A, leaving a
  freshly-created location B (which the test never even routes
  through) completely untouched. Kept deliberately minimal to just the
  `google_review_url` field for this phase, even though `Location` has
  several other fillable fields (`phone`, `timezone`, etc.) with no
  admin UI of their own either — expanding this page to cover those is
  explicitly out of scope here, same incremental-build reasoning as
  `AvailabilitySlotCalculator`/Campaigns Stage 1: build what the
  current phase actually needs, not a speculative full settings page.
  A "Settings" link was added to both the desktop and mobile nav,
  alongside the existing top-level links.
- **`App\Services\ResolvesMessagePlaceholders::resolve(string $body,
  Contact $contact, Location $location): string`** is the
  placeholder-substitution engine campaign message bodies run through.
  Supports exactly two placeholders — `{{review_link}}` (→
  `$location->google_review_url`, or `''` if not set — never leaves
  the literal placeholder behind) and `{{contact.first_name}}` (→
  `$contact->first_name`) — via a plain `strtr()` call with a fixed
  replacement map. **An unrecognized placeholder (e.g. a typo like
  `{{contct.first_name}}`) is deliberately left exactly as written,
  not stripped** — `strtr()` only touches the exact keys given it, so
  anything else in the body passes through untouched. This is a
  conscious choice, not an oversight: silently eating unknown
  `{{...}}` syntax would make a typo invisible in the admin UI and
  only show up (if at all) as a confusingly blank spot in a sent
  message; leaving it as literal text makes the typo obvious and
  debuggable in the message itself.
- **Wired into `SendCampaignStep`:** for an `sms` step, the body
  passed to `Message::create()` is now
  `ResolvesMessagePlaceholders::resolve($this->step->body,
  $enrollment->contact, $enrollment->location)` instead of the raw
  `$this->step->body` — resolved against the *freshly re-fetched*
  `$enrollment`'s own `contact()`/`location()` relations (`location()`
  comes from `BelongsToLocation` itself), not the job's original
  constructor arguments, so this is naturally safe from the
  stale-relation gotcha documented above (the enrollment fetched via
  `CampaignEnrollment::find()` at the top of `handle()` is a brand new
  object with nothing cached on it yet). The `email` branch is
  unaffected — it's still just a logged no-op, see Phase 6 Stage 2.
- **Admin form:** the `trigger_event` `<select>` (Phase 6 Stage 3 /
  Phase 7 Stage 1) doesn't need any changes for placeholders — they're
  just plain text an admin types into a step's `body` field on the
  existing campaign edit page, not a separate UI concept.
- Covered by three things. `Tests\Unit\ResolvesMessagePlaceholdersTest`:
  both placeholders resolve correctly together; an unset
  `google_review_url` resolves to an empty string rather than leaving
  `{{review_link}}` in the output; an unrecognized placeholder is left
  untouched verbatim. A new case in `CampaignExecutionTest`
  (`...resolves_message_placeholders_with_real_contact_and_location_values`):
  a real `EnrollsContacts::enroll()` call followed by a real
  `SendCampaignStep::handle()` call (same "call the job's `handle()`
  directly" pattern every other job-side-effect test in that file
  already uses — `Queue::fake()` is only there to stop the
  `SendSmsMessage` this step dispatches from actually running, since
  that would otherwise attempt a real Twilio call under this app's
  `QUEUE_CONNECTION=sync` test setting) produces a `Message` whose
  body has the real contact first name and review URL substituted in,
  not the raw `{{...}}` template text. `LocationSettingsControllerTest`:
  the edit page renders the current location's saved
  `google_review_url`; a `PUT` updates it on the authenticated user's
  current location; and the tenant-isolation-by-construction test
  described above.

### Dashboard (Phase 8, basic version)
- `GET /dashboard` (`DashboardController@index`) replaced the old
  "You're logged in!" placeholder with real data: total open
  (`status = 'open'`) opportunities count, sum of `monetary_value`
  for open opportunities (pipeline value), open-opportunity counts
  grouped by pipeline stage, and the 5 most recently created
  opportunities (with `contact` and `stage` eager-loaded).
- No manual `location_id` filtering anywhere in the controller — it
  relies entirely on `Opportunity`'s existing `BelongsToLocation`
  global scope, same as every other tenant query.
- View is `resources/views/dashboard.blade.php`: stat cards for count
  and pipeline value, a list for the stage breakdown, a list for
  recent opportunities — reusing the existing Breeze card styling
  (`bg-white dark:bg-gray-800 ... shadow-sm sm:rounded-lg`) from the
  rest of the layout.
- Covered by `tests/Feature/DashboardTest.php`, which is the
  important test here: it seeds two different locations with their
  own opportunities and asserts the dashboard for one user's location
  shows only that location's counts/values/stages/recents — i.e. it
  verifies the scope actually isolates dashboard data across tenants,
  not just that the numbers render.
- Broader reporting (beyond this basic dashboard) continued in Stage 1
  below; Stages 2-4 are still open (see that note).

### Dashboard: Conversion Rate + date range filtering (Phase 8, Stage 1)
- **`?range=` query param** (`7d`/`30d`/`90d`/`all`) controls the
  window most of the dashboard's numbers are computed over. Validated
  against a fixed whitelist (`DashboardController::VALID_RANGES`) —
  anything missing or not one of those four exact strings **silently
  falls back to `30d`** rather than erroring, same "don't blow up on a
  bad value, just use the safe default" posture as the rest of this
  app's defensive validation. `all` is a real "no lower bound" case,
  implemented as a conditional `where` added via `when($rangeStart !==
  null, ...)` rather than some very-old sentinel date — so selecting
  "All" genuinely queries the whole table with no date predicate at
  all, not a predicate that just happens to match everything.
- **Deliberate split: two cards stay current-state snapshots, the rest
  became range-scoped — and this is intentional, not inconsistent.**
  Open-opportunity count and pipeline value are **not** filtered by
  `opportunities.created_at` even though a range selector is now on
  the same page. Reasoning: those two cards answer "what's sitting in
  my pipeline right now, unclosed" — an open opportunity is exactly as
  real and exactly as much a business's live pipeline whether it was
  created yesterday or four months ago, so scoping them to "created
  within the selected range" would make them answer a different,
  worse question ("how much did I create recently") and could
  actively mislead an owner into thinking older-but-still-open deals
  had vanished from the count just because they picked "7d". The new
  Conversion Rate card, the stage breakdown, and the recent-
  opportunities list, by contrast, are inherently about activity
  *within* a window — a conversion rate with no time boundary isn't a
  rate over anything meaningful — so those three are the ones scoped
  by the range selector. This split is documented directly as a code
  comment on `DashboardController::index()` so it reads as a decision,
  not an oversight, the next time this page is touched.
- **Conversion rate** = won-in-range / total-in-range as a percentage,
  rounded to 1 decimal, with an explicit `$totalInRange > 0` guard
  before dividing — 0 (not an error, not `NAN`/`INF`) when there are
  no opportunities in the selected range at all.
- **All three range-scoped queries clone one shared base query
  builder** (`$rangedOpportunities = Opportunity::when($rangeStart !==
  null, fn ($query) => $query->where('opportunities.created_at', '>=',
  $rangeStart))`), the same "build once, clone per use" shape already
  established for the open-opportunities query in the original basic
  dashboard. `totalInRange`/`wonInRange`, the stage breakdown, and the
  recent-opportunities list are each a `clone` of it with their own
  additional filtering/joins/limits layered on — so the actual range
  boundary logic exists in exactly one place.
- **Ambiguous-column bug caught during development, and the reusable
  lesson in how it was fixed:** an early version applied the range
  filter as a bare `where('created_at', '>=', $rangeStart)` on the
  shared base query. That's fine on its own, but the stage-breakdown
  clone additionally `join`s `pipeline_stages` — which has its *own*
  `created_at` column — so by the time that clone actually ran, the
  database saw two `created_at` columns in scope and threw `SQLSTATE
  [HY000]: ... ambiguous column name: created_at` (only on that one
  clone; the count and recent-opportunities clones, which never join
  anything, worked fine, which is what made this easy to miss without
  running the full dashboard). The fix was qualifying it once, at the
  point the filter is built on the *shared* base query —
  `opportunities.created_at` instead of bare `created_at` — rather
  than patching the stage-breakdown clone alone. Because every
  range-scoped query is a clone of that one shared builder, qualifying
  the column a single time there fixed every current and future clone
  at once; fixing it only on the clone that happened to break would
  have left the same latent ambiguity ready to resurface the next time
  a different clone added its own join against a table with a
  same-named column.
- Covered by `tests/Feature/DashboardTest.php`, extended with 5 new
  cases: conversion rate computed correctly against a known
  won/open/lost mix within the range; the zero-opportunities-in-range
  case not dividing by zero; an invalid `?range=` value falling back
  to `30d`; an opportunity created outside the selected range excluded
  from `totalInRange` and the recent-opportunities list; and a
  tenant-isolation case reusing the existing two-location pattern, now
  with overlapping `created_at` dates and a deliberately lopsided
  opportunity volume between the two locations, to prove the new range
  filter doesn't introduce a fresh cross-tenant leak alongside the
  existing scope-isolation guarantee.
- **Phase 8 Stages 2-4 (lead source breakdown, campaign performance,
  appointment funnel) remain open** — this stage only covers
  conversion rate and date-range filtering on top of the existing
  basic dashboard.

### Facebook Lead Ads webhook (Phase 9, Stage 2)
- Builds on Phase 9 Stage 1's OAuth connection infrastructure
  (`ConnectedAccount`, `FacebookOAuthClient`/`GoogleOAuthClient`,
  lazily bound the same way `SmsSender` is) — a `ConnectedAccount`
  with `provider: 'facebook'` and its stored `access_token` is what
  this stage actually uses to fetch a lead's data once notified.
- **`GET /webhooks/facebook/leads`** (`FacebookWebhookController@verify`)
  is the one-time verification handshake Facebook performs when the
  webhook subscription is configured — public, no auth, no signature
  check (there's no payload to sign yet; this is how Facebook confirms
  it's reaching this app at all). Compares the request's verify token
  against `config('services.facebook_ads.webhook_verify_token')` with
  `hash_equals()` and, on a match, echoes back the challenge as plain
  text (not JSON — Facebook expects the raw string). **Gotcha this
  relies on and documents in code:** Facebook's documented query
  params use literal dots (`hub.mode`, `hub.verify_token`,
  `hub.challenge`), but PHP renames dots (and spaces) in top-level
  GET/POST parameter names to underscores while parsing the query
  string — a long-standing PHP quirk (`parse_str()`'s own behavior,
  not Laravel's) — so by the time a `Request` exists they're already
  `hub_mode`/`hub_verify_token`/`hub_challenge`. Reading the literal
  dotted names would silently always return null and this handshake
  would always fail. Proven, not just asserted: the test constructs
  the request URL with literal dots to match what Facebook actually
  sends.
- **`VerifyFacebookSignature`** (aliased `facebook.signature`, applied
  only to the POST route — the GET verification route needs no
  signature, a different check entirely) mirrors `VerifyTwilioSignature`'s
  shape closely: computes an HMAC-SHA256 of the *raw* request body
  (`$request->getContent()` — not the parsed input array, since that's
  what Facebook itself signs and since `TrimStrings`/
  `ConvertEmptyStringsToNull` only touch parsed input, never the raw
  body) using `config('services.facebook_ads.app_secret')`, strips the
  `sha256=` prefix from the `X-Hub-Signature-256` header, and compares
  with `hash_equals()` — aborting 403 before any other logic on a
  missing/invalid signature. Also excluded from Laravel's CSRF
  validation in `bootstrap/app.php`, same reasoning as the Twilio
  webhook route (no Laravel CSRF token on either provider's POST).
- **`services.facebook_ads.app_secret` intentionally reads the same
  env var as `client_secret` (`FACEBOOK_ADS_CLIENT_SECRET`) from Stage
  1, not a second one.** In Facebook's own system there is only one
  "App Secret" credential per app — used both for the OAuth token
  exchange (as `client_secret`) and for signing webhook payloads (what
  `app_secret` verifies here). A separate env var for what's
  conceptually the identical real-world value would just be a second
  place for it to be set, with nothing stopping the two from drifting
  out of sync. Still given its own config key, though, rather than
  reading `client_secret` directly at the signature-verification call
  site — `app_secret` names what that usage actually is, even though
  the underlying value is shared. `webhook_verify_token` is unrelated
  to either — not a Facebook-issued secret at all, but a value this
  app invents and sets in both `config/services.php` and the Facebook
  App dashboard's webhook subscription config.
- **`App\Services\Facebook\FacebookLeadsClient`** (interface) /
  `FacebookLeadsClientImpl` (real implementation) — same
  interface-behind-a-lazy-singleton template as `SmsSender`/
  `FacebookOAuthClient`. `fetchLead(string $leadgenId, string
  $accessToken): FacebookLeadData` calls the documented Graph API
  `GET /{leadgen-id}` endpoint (with the connected Page's own access
  token — Lead Ads data can only be read with a token for the Page the
  form belongs to) and parses its `field_data` array (a list of
  `{name, values: [...]}` pairs) into a `FacebookLeadData` value
  object (`leadgenId`, nullable `name`/`email`/`phone`, `pageId`).
  **Field-name matching is deliberately non-exhaustive, not a bug to
  fix later:** a Lead Ad form's fields are fully customizable in the
  Facebook Ads dashboard, so there's no single guaranteed field name
  for "the name field" etc. Only Facebook's own common/default field
  names are recognized, case-insensitively — `full_name` or `name` for
  the name, `email` for email, `phone_number` or `phone` for phone —
  and a value is left `null` if none of those match, rather than
  guessing at an arbitrary or custom field key. Handling truly
  arbitrary per-form field mapping would need its own configuration UI
  and is explicitly out of scope for this stage.
- **KNOWN DEFECT, to be fixed in M3: the stored Facebook connection is the
  USER's, not a Page's.** `FacebookOAuthClientImpl::exchangeCodeForToken()`
  stores the user id from `GET /me` as `external_account_id` and the
  short-lived *user* access token as `access_token`. This webhook, though,
  looks the account up by Page id (`external_account_id = page_id`) and
  fetches the lead with that token, as described above. In production the
  lookup would never match, and the token would expire within hours. Also
  missing: the `leads_retrieval`/`pages_manage_metadata` scopes, choosing a
  Page, exchanging for a Page token, subscribing the Page to the app
  (`subscribed_apps`), and a long-lived token exchange. Tests pass only
  because the fakes supply a Page id directly. The bullets above describe
  the intended design, not what the code does today.
- **`FacebookLeadsClientImpl` is UNVERIFIED against a real Facebook
  Lead Ad — no developer credentials exist for this project yet**,
  same situation and same reasoning as `FacebookOAuthClientImpl`/
  `GoogleOAuthClientImpl` (Stage 1) and Twilio's own outbound-SMS note
  in Phase 5a. It's built to Facebook's documented API shape but has
  never actually completed a real call. No test constructs or resolves
  it — `Tests\Fakes\FakeFacebookLeadsClient` is bound in its place for
  every test that touches the webhook, so nothing here can
  accidentally reach the real Graph API.
- **`FacebookWebhookController@leads`** parses Facebook's documented
  Lead Ads webhook payload shape — `entry[].changes[]` where
  `changes[].field === 'leadgen'`, with `leadgen_id`/`page_id` inside
  `changes[].value` (a single delivery can legitimately batch multiple
  entries/changes, so this loops over all of them). For each one, looks
  up `ConnectedAccount::where('provider', 'facebook')->where('external_account_id',
  $pageId)->first()` — **explicit filtering, not any scope**, since
  there's no authenticated user on this public webhook route, same
  reasoning as every other public route's tenant lookup in this app.
  No match → returns (empty 200, no error) without processing that
  entry — same "unrecognized number" reasoning as
  `TwilioWebhookController`: not every `page_id` Facebook might send
  belongs to a location using this app, and it's not a transient
  failure worth Facebook retrying. On a match, fetches the lead via
  `FacebookLeadsClient` using the connected account's own stored
  `access_token`, then calls `CapturesLeads::capture()` (see next
  bullet) with `source: 'Facebook Lead Ad'`.
- **`App\Services\CapturesLeads` (new): the Contact+Opportunity
  creation logic extracted out of `FunnelPublicController@store`
  (Phase 3) the moment this webhook needed the exact same logic a
  second time.** Two genuine, already-existing call sites doing
  identical multi-step domain logic (the default-pipeline-fallback-to-
  first lookup, placing the new `Opportunity` on that pipeline's first
  stage) is a real duplication problem worth fixing immediately, not a
  speculative future one — extracting it now means a future change to
  that fallback logic only has to be made, and tested, in one place.
  `capture(int $locationId, ?string $name, ?string $email, ?string
  $phone, string $source, ?int $funnelId = null): Contact` (the
  trailing `$funnelId` was added later — see Funnel offer codes below)
  takes every value as an **explicit
  parameter** — no implicit `Auth::user()`/`BelongsToLocation`
  auto-fill reliance, since neither of this service's current callers
  (a public funnel form, a public Facebook webhook) has an
  authenticated user. Wraps its own `DB::transaction()` internally
  (moved from being the caller's responsibility) so every caller,
  including any future one, gets the same atomicity for free rather
  than needing to remember to wrap it themselves. **The
  `first_name` fallback chain — `$name ?? $email ?? $phone ?? 'Unknown
  Lead'` — exists specifically for this stage:** `contacts.first_name`
  is a `NOT NULL` column, and `FunnelPublicController`'s own form
  validation guarantees `$name` is never null for that caller (so the
  fallback is inert there, preserving Phase 3's exact original
  behavior), but a Facebook Lead Ad form can omit a name field
  entirely — falling back to email, then phone, then a generic label
  keeps the insert from failing just because one field wasn't
  collected, rather than erroring.
- Covered by `tests/Feature/FacebookWebhookTest.php`: GET verification
  with the correct token (echoes the challenge) and the wrong token
  (403); a valid signature with a matching connected page creates a
  `Contact` + `Opportunity` with the correct `location_id`, fetched via
  the fake client using the connected account's own access token; **an
  invalid or missing signature is rejected and creates nothing** (the
  critical one, same rigor as the Twilio equivalent) — the fake Graph
  API client is never even called; a valid signature with an
  unrecognized `page_id` does nothing and returns 200; two locations
  with different connected pages — a lead for location A's page never
  creates data under location B, even with contrived overlapping lead
  data (same name/email used for both); and a lead missing name/phone
  (only email present) still creates a `Contact`, with `first_name`
  falling back to the email rather than erroring on the `NOT NULL`
  column. `FunnelPublicControllerTest`/`FunnelBookingTest` (all 25
  cases) were re-run against the `CapturesLeads` extraction and pass
  unmodified, confirming the funnel path's behavior is byte-for-byte
  unchanged.

### Google Business Profile connection + auto review link (Phase 9, Stage 3; closes Phase 9)
- **`App\Services\Google\GoogleBusinessProfileClient`** (interface) /
  `GoogleBusinessProfileClientImpl` (real implementation) — same
  interface-behind-a-lazy-singleton template as every other third-party
  wrapper in this app. `fetchPrimaryLocation(string $accessToken):
  ?GoogleLocationData` calls Google's My Business Account Management
  API to list the connected account's accounts, then its My Business
  Business Information API to list the first account's locations,
  returning a `GoogleLocationData` (`placeId`, `locationName`) built
  from the first location — or `null` if there are no locations at
  all. **Deliberate v1 simplification, not an oversight, documented
  directly in the class:** always the FIRST account and FIRST location,
  with no multi-account/multi-location picker UI built anywhere in this
  app. Most businesses using this CRM are expected to have exactly one
  Google Business Profile account managing exactly one physical
  location; an agency-style account managing many locations is a real
  case but explicitly out of scope until this app's actual usage needs
  it.
- **`ConnectedAccountController::callback()`'s new Google-only step —
  `autoFillGoogleReviewLinkIfMissing()` — runs strictly AFTER the
  `ConnectedAccount::updateOrCreate()` call has already succeeded, and
  this ordering is deliberate, not incidental.** The OAuth connection
  itself is the primary, must-succeed outcome of this callback; the
  review-link auto-fill is a nice-to-have on top of it. Because the
  `ConnectedAccount` is saved first, nothing that happens afterward —
  including the review-link lookup throwing outright — can ever undo or
  block that save. Reversing the order (looking up the location before
  saving the connection) would make a flaky or failing Business
  Information API call capable of preventing a Google connection from
  ever completing at all, which is exactly the failure mode this
  ordering rules out by construction.
- **Never overwrites a `google_review_url` the business owner already
  set manually via the Settings page (Phase 7).** Guarded by a single
  `blank($location->google_review_url)` check before ever calling
  `GoogleBusinessProfileClient` — if it's already set to anything at
  all, the method returns immediately without even attempting the
  lookup. This is the specific, real bug being guarded against: without
  this check, reconnecting Google (or a token simply refreshing through
  this same callback path again later) would silently clobber a
  deliberately-chosen custom review link, or a link the owner set
  because their actual physical location differs from whatever Google
  Business Profile now returns as "primary" — a surprising, hard-to-
  notice data loss, not a convenience.
- **The `GoogleBusinessProfileClient` call is wrapped in a `try/catch`
  scoped to just that one call — not the `ConnectedAccount` save, which
  has already committed by this point regardless.** On any `Throwable`
  (no locations, an expired/invalid token for this specific API scope,
  a network failure, anything), it's logged via `Log::warning()` (with
  the `location_id` and the exception message) and the method simply
  returns — **never rethrown**. This is what makes the auto-fill
  genuinely best-effort: a business owner successfully connecting
  Google must never see a failure screen, or lose the connection they
  just made, because of a problem in a secondary lookup. They can
  always set `google_review_url` by hand via Settings if this doesn't
  pan out.
- **`GoogleBusinessProfileClientImpl` is UNVERIFIED against real Google
  developer credentials — no credentials exist for this project yet**,
  same situation and same reasoning as every other real `*Impl` class
  in this phase (`FacebookOAuthClientImpl`/`GoogleOAuthClientImpl` in
  Stage 1, `FacebookLeadsClientImpl` in Stage 2) and Twilio's own
  outbound-SMS note in Phase 5a. Built to Google's documented API
  shape, never actually exercised against it. No test constructs or
  resolves it — `Tests\Fakes\FakeGoogleBusinessProfileClient` is bound
  in its place for every test that touches the Google OAuth callback.
- Covered by `tests/Feature/GoogleReviewLinkAutoFillTest.php`:
  connecting Google with a location that has a `placeId`, when
  `google_review_url` is currently unset, sets it to
  `https://search.google.com/local/writereview?placeid={placeId}`;
  **connecting Google when `google_review_url` is already set does NOT
  overwrite it** (the critical one, same rigor as everywhere else this
  session); connecting Google when `fetchPrimaryLocation()` returns
  `null` (no locations) still creates the `ConnectedAccount`
  successfully; connecting Google when `fetchPrimaryLocation()` THROWS
  still creates the `ConnectedAccount` successfully; and connecting
  Facebook never calls `GoogleBusinessProfileClient` at all (asserted
  directly against the fake's recorded call list), proving the
  `$provider === 'google'` gate keeps Facebook's callback path
  completely unaffected by this stage's changes.

### Funnel offer codes (post-Phase 9 addition)
- **Why this exists:** the funnel thank-you page
  (`funnels/public.blade.php`'s `session('submitted')` state) was
  reworded from "We've received your information and will be in touch
  shortly." to **"We will send you the offer code shortly."** — which
  promised something nothing in the app could actually deliver. This
  feature closes that gap. That copy was not asserted by any test
  before; it now is (`FunnelPublicControllerTest::
  test_thank_you_page_promises_the_offer_code`, driving the real
  `submit` → thank-you flow).
- **Schema:** `funnels.offer_code` (nullable string, in `Funnel::
  $fillable`) holds the funnel's code. `contacts.funnel_id` (nullable
  FK → `funnels`, `nullOnDelete`, in `Contact::$fillable`, with a new
  `Contact::funnel(): BelongsTo`) records which funnel a lead came
  through. **It is only ever set for funnel-originated leads** —
  Facebook Lead Ads leads and manually-created contacts have no
  originating funnel and correctly stay `null`. `funnel_id` is purely
  informational, **not a new tenant boundary**: `location_id` is still
  what scopes a `Contact`, and no isolation logic keys off `funnel_id`.
- **`CapturesLeads::capture()` gained an optional trailing `?int
  $funnelId = null`**, written straight onto `Contact::create()`. Only
  `FunnelPublicController@store` passes it (`$funnel->id`);
  `FacebookWebhookController` deliberately doesn't, since a Facebook
  lead has no funnel — the default `null` is the correct value there,
  not a missing argument. Defaulting it (rather than making it
  required) is what let the Facebook caller stay byte-for-byte
  unchanged.
- **Admin form:** an optional "Offer Code" text field on the funnel
  create/edit form (`funnels/_form.blade.php`), validated
  `nullable|string|max:255` in `FunnelController::validated()` — blank
  saves as `null` via `ConvertEmptyStringsToNull`. **Blade gotcha:** the
  field's help text displays the placeholder syntax literally, which
  can't go inside a `{{ __('... {{offer_code}} ...') }}` echo — Blade's
  echo regex is non-greedy and would end the outer echo at the inner
  `}}`, breaking compilation. It's written as `@{{offer_code}}` *outside*
  the `__()` echo instead (`@{{ }}` is Blade's escape for a literal
  `{{ }}`). Worth remembering anywhere else placeholder syntax needs to
  be shown in a view. The help text uses the `text-secondary` token, per
  the design-system rule for new markup.
- **`{{offer_code}}` placeholder** added to
  `ResolvesMessagePlaceholders` (alongside Phase 7 Stage 2's
  `{{review_link}}`/`{{contact.first_name}}`): resolves via
  `$contact->funnel?->offer_code ?? ''`. Empty string for **both** "the
  contact has no `funnel_id`" and "the funnel has no `offer_code` set" —
  same "never leave the literal placeholder behind" rule as
  `{{review_link}}`. Note `Funnel` is `BelongsToLocation`-scoped, so in
  an authenticated context `$contact->funnel` only resolves within the
  acting user's current location; that's never a real mismatch today
  (a contact's funnel is always in its own location, set server-side by
  `CapturesLeads`), and if it ever were, it fails safe to `''`.
- **This does not send anything automatically by itself.** It only
  makes the code *available* to campaign messages. For a lead to
  actually receive their code, an admin still has to create a campaign
  (existing Phase 6 UI) whose trigger fires on lead creation — e.g.
  `opportunity_stage:New Leads`, the first stage new leads land in —
  with `{{offer_code}}` in a step body (e.g. `Hi
  {{contact.first_name}}, your offer code is {{offer_code}}`). Same
  "machinery, not seeded content" stance as Phase 7's review-request
  campaign. Actual delivery is also still subject to the unverified
  Twilio outbound-send status (Phase 5a).
- Covered by: `FunnelPublicControllerTest` (thank-you copy; a funnel
  submission sets the contact's `funnel_id` to that funnel);
  `FacebookWebhookTest` (the existing happy-path case now also asserts
  `funnel_id` is `null`); `Tests\Unit\ResolvesMessagePlaceholdersTest`
  (real code resolves; empty string when the funnel has no code; empty
  string when the contact has no funnel — tested separately);
  `FunnelControllerTest` (setting an offer code, seeing it on the edit
  page, clearing it back to `null`). The full suite (193 tests),
  including every existing tenant-isolation test, passed unmodified.

### Embeddable funnel widget + clickjacking protection (post-Phase 9 addition)
- **What it is:** `GET /f/{slug}/embed` (`FunnelPublicController@embed`,
  named `funnels.public.embed`) renders the same funnel headline/lead
  form as `show()` with no page chrome. `public/embed.js` injects it as
  an iframe on a client's own website, and the funnel edit page shows a
  copy-paste snippet for it. Same `publishedFunnel()` resolution as every
  other public funnel route, so unpublished/nonexistent slugs 404
  identically. The form is the shared `funnels/_lead-form.blade.php`
  partial and posts to the same `store()` endpoint as the full page.
- **Clickjacking protection is now app-wide, and that's a change from
  before, not a restatement of a default.** Laravel's default `web`
  middleware group does **not** include `FrameGuard`, so until this
  feature *every* page in the app (dashboard, login, admin CRUD) could
  be framed by any site. `bootstrap/app.php` now appends
  `\Illuminate\Http\Middleware\FrameGuard::class` to the `web` group
  (`$middleware->web(append: [...])`), which sends `X-Frame-Options:
  SAMEORIGIN` on every `web.php` response. Exactly one route opts out —
  `funnels.public.embed`, via `->withoutMiddleware(FrameGuard::class)`
  in `routes/web.php` — because it's the only page meant to be framed
  cross-origin. Opting a single route out, rather than opting pages in,
  means any new page is protected by default without anyone having to
  remember to add it. Verified with curl against a running server, not
  only feature tests (see the middleware testing convention above).
- **`f/*/submit` is CSRF-exempt** (in `validateCsrfTokens(except: [...])`
  alongside the two webhook routes). Reasoning: the session cookie is
  `SameSite=lax`, and browsers never send a lax cookie on a request made
  from inside a cross-site iframe. An embedded form POST therefore always
  arrives with no session, so it could never match a CSRF token and
  would always 419. Exempting it gives up little: the endpoint is public
  and unauthenticated already (anyone can submit a lead directly), and
  there's no logged-in session for a forged request to ride on. The
  exemption covers only funnel submissions; `FunnelEmbedTest` proves this
  against the real `ValidateCsrfToken` middleware, since CSRF is skipped
  in ordinary feature tests.
- **The embed thank-you state travels as `?submitted=1`, not a session
  flash.** For the same SameSite reason, a `->with('submitted', true)`
  flash written during an embedded submit is never read back inside the
  iframe, so the visitor would just see an empty form again. `store()`
  checks `$request->boolean('embed')` (a hidden field the embed form
  sends) and redirects to `funnels.public.embed` with `submitted=1`
  instead. It's display-only state: anyone can load `?submitted=1` and
  see a thank-you message, which reveals nothing. A non-embedded
  submission still uses the session flash and redirects to the full
  public page, unchanged.
- **Submit hardening (CSRF is off on `f/*/submit`, so these are the
  only abuse friction left):**
  - **Throttle:** `throttle:10,1` on the route, 10 submissions per
    minute, keyed by IP for guests. Behind a load balancer/CDN this
    needs `TrustProxies` configured, or every visitor shares the proxy's
    IP and one bucket.
  - **Honeypot:** `_lead-form.blade.php` has a `website` field moved
    off-screen with inline CSS (not `display:none`, which some bots
    skip), `aria-hidden`, `tabindex="-1"`, `autocomplete="off"`. If it's
    filled, `store()` returns the exact same thank-you redirect a real
    lead gets (via `thankYouRedirect()`, before validation) but creates
    no Contact/Opportunity and writes nothing to the session. Bots aren't
    told they were caught. Only stops naive form-filling bots.
  - **No session write for embeds:** `store()` skips writing
    `funnel_contact_id.{slug}` when `embed=1`. The full-page flow still
    writes it, because booking pre-fill (Phase 4b) relies on it.
- **KNOWN CAVEAT, only partly fixed:** a third-party site can still
  seed a contact id into a visitor's session. `embed` is a
  client-supplied field, so a hostile page just POSTs **without** it and
  the full-page branch writes the session as before. The embed skip is
  hygiene, not a security boundary. (In practice SameSite=lax means a
  cross-site POST arrives without the visitor's existing session cookie,
  so the write lands in a fresh session; that can still replace the
  visitor's session cookie, logging them out if they were signed in.)
  `sessionContactFor()`'s re-verification against the funnel's own
  `location_id` still limits any seeded id to contacts in that funnel's
  location. **Remaining fix:** split the endpoint. Put the embed form on
  its own CSRF-exempt, session-free route (no `StartSession`, and the
  throttle and honeypot kept), and remove `f/*/submit` from the CSRF
  exemption so the full-page form, the only one that needs the session
  write, is CSRF-protected again.
- **Accepted limitations of the embed, for this version:**
  - The embed **can't pre-fill booking.** The session link `store()`
    writes isn't readable cross-site, and the thank-you page's "Book"
    link opens `/f/{slug}/book` in a new tab (`target="_blank"`), where
    the visitor books with fresh fields (the case-insensitive email
    fallback in `confirmBooking()` still links it to the right contact).
  - **Validation errors aren't shown inside the iframe.** They're
    flashed to the session on redirect, which the iframe never reads
    back, so an invalid embedded submission just shows the form again.
    (Browser-side `required`/`type="email"` catch most of it first.)
  - **The booking pages still can't be framed.** They keep `FrameGuard`
    deliberately; only the lead form is embeddable, and booking happens
    in a new top-level tab.
- Covered by `tests/Feature/FunnelEmbedTest.php`: the embed page renders
  for a published funnel and 404s for unpublished/nonexistent slugs; the
  embed route sends no frame-blocking header while the full public
  page, the dashboard, login, and the booking page all still send
  `SAMEORIGIN`; an embedded submission captures the lead and returns to
  the `?submitted=1` thank-you state; a non-embedded submission still
  redirects to the full page; the embed thank-you links to booking in a
  new tab when the funnel has a calendar; the CSRF exemption covers only
  funnel submissions (real middleware); the edit page shows the embed
  snippet with the funnel's slug; the 11th submission in a minute from
  one IP gets 429 (another IP doesn't); both lead forms render the
  honeypot; a filled honeypot gets the normal thank-you redirect (both
  flows) but creates nothing, while an empty one captures the lead; and
  an embed submission leaves no `funnel_contact_id` in the session while
  a full-page one still writes it.

### Mark Won/Lost on the Kanban board (post-Phase 9 addition)
- **`PATCH /api/opportunities/{opportunity}/status`**
  (`OpportunityStatusController@update`) closes a deal. It lives in
  `routes/web.php` inside the `auth` group, next to the stage-move route,
  **not in `api.php`**, for the same reason as that route (see the
  routing convention above): it's called via same-origin `fetch()` from
  `board.blade.php` with the session cookie and the `X-CSRF-TOKEN`
  header, so it needs the `web` group's session/CSRF middleware. The
  `/api/...` prefix is cosmetic here too.
- **Accepts `won` or `lost` only** (`Rule::in(['won', 'lost'])`, so
  `open`, wrong case, or anything else is a 422). Tenant safety is
  route-model binding through `Opportunity`'s `BelongsToLocation` scope:
  another location's opportunity 404s. Unlike `OpportunityStageController`,
  it needs no `PipelineStage` cross-tenant check, because no foreign key
  to another tenant-scoped table comes in from the request.
- **Status and stage are separate concepts, and this endpoint never
  touches `pipeline_stage_id`.** Stage is *where a deal is in the
  process*; status is *whether it's still in play*. A deal can be won at
  "Booking Confirmed" or lost at "New Leads", and recording which stage
  it closed at is useful information that moving it to some "Closed"
  stage would destroy. Keeping it a separate controller also keeps it
  away from `moveToStage()`/`OpportunityStageChanged`, so closing a deal
  can never accidentally fire stage-entry campaign triggers (Phase 6
  Stage 3).
- **The Kanban board loads only `status = 'open'` opportunities**
  (`OpportunityBoardController`), so a closed card drops off the board
  on the next reload. Until then it stays where it is, dimmed, showing a
  Won/Lost badge, and no longer draggable (`js-no-drag`, honored via
  SortableJS's `filter` option, with `preventOnFilter: false` so the
  buttons' own clicks still fire).
- **Won and lost can be flipped to each other, but never back to
  `open`.** The validation allows either closed value regardless of the
  current one, so a mis-click can be corrected by a direct request, but
  `open` isn't an accepted value, so there's no way to reopen a deal
  through this endpoint (and the board only shows buttons on open cards,
  so in practice the UI offers no flip either). This is deliberate, not
  an omission: reopening is a different action with its own questions
  (which stage does it return to? should campaigns re-trigger?) and isn't
  built yet.
- This is the first UI path that feeds Phase 8 Stage 1's conversion rate
  (`wonInRange`). Before it, nothing in the app could set `status` to
  `won`.
- Covered by `tests/Feature/OpportunityStatusControllerTest.php`: marking
  won and marking lost each update status without changing the stage;
  another location's opportunity 404s and is left untouched; invalid
  values (`open`, `WON`, `closed`, empty, missing) are rejected; marking
  one won is counted by the dashboard's `wonInRange`/`conversionRate`;
  and the board renders the Won/Lost buttons and drops a closed card on
  reload.

### Booking: past slots excluded on every date (post-Phase 9 fix)
- **The bug:** `AvailabilitySlotCalculator` used to skip already-started
  slots only when the requested date was *today* (an `$isToday &&
  $slot['start']->lt($now)` check). Any date before today wasn't
  "today", so every slot on it came back as bookable — and because
  `confirmBooking()` relies on re-running the calculator as its only
  availability guard, a POST to `/f/{slug}/book/confirm` with a past
  date and time created a real `Appointment` in the past. The `$isToday`
  condition was the whole hole: it treated "past" as a special case of
  "today" rather than as its own thing.
- **The fix:** `$isToday` is gone. Any slot whose start, compared in
  UTC, is before `Carbon::now('UTC')` is skipped, on every date. So a
  past date yields no slots at all, and today still loses only its
  already-started slots, as before. No separate past-date check was
  added to `confirmBooking()`: it already re-runs the calculator
  immediately before booking, so this one rule covers both the booking
  page and the confirm step, and there's a single place that defines
  "bookable".
- **The date picker's `min` is UX only — the calculator is the real
  guard.** `book()` passes `minDate` (today in the calendar's own
  timezone) to `funnels/book.blade.php`, which sets it as the date
  input's `min` so the picker doesn't offer past days. It's trivially
  bypassed (a hand-built request, or a page left open past midnight), so
  it is never relied on for correctness.
- **`AvailabilitySlotCalculator::resolveTimezone()` is now public**
  (was private) so `book()` can compute `minDate` with the exact same
  calendar → location → UTC fallback chain the calculator itself uses,
  rather than duplicating that chain in the controller where the two
  could drift apart.
- **Known wart:** a rejected past-date confirm shows the existing "Sorry,
  that time was just booked" error, which is inaccurate for that case.
  Left as-is because only a hand-built request or a stale page can reach
  it, and a distinct message would mean a separate past-date branch in
  `confirmBooking()`, which this fix deliberately avoids.
- Covered by: `AvailabilitySlotCalculatorTest::test_requesting_a_past_date_returns_no_slots`
  (clock frozen, Mon–Fri rules, a weekday 30 days back returns `[]`; the
  test asserts the date really is a weekday so it can't pass just
  because no rule matched); `FunnelBookingTest::test_confirming_a_booking_for_a_past_datetime_is_rejected`
  (rejected with session errors, no `Appointment` created);
  `FunnelBookingTest::test_booking_page_date_picker_has_min_of_today_in_the_calendars_timezone`
  (at 23:00 UTC a calendar in `Asia/Kolkata` gets the *next* day as
  `min`, proving it's the calendar's timezone, not UTC). The first two
  were written and confirmed failing before the fix. `FunnelBookingTest`
  also gained a `setUp()` freezing the clock at 2026-09-28 12:00 UTC —
  see the hard-coded-dates testing convention above for why that was
  needed at the same time.

### SMS opt-out (post-Phase 9 addition)
- **What it is:** `contacts.sms_opted_out_at` (nullable timestamp,
  `datetime` cast, `Contact::hasOptedOutOfSms()`). Set when a contact
  texts an opt-out keyword to their location's Twilio number, cleared
  when they text an opt-in keyword. Non-null means we never send them
  SMS.
- **Keywords, handled in `TwilioWebhookController::applyOptOutKeyword()`:**
  - Opt-out: `STOP`, `STOPALL`, `UNSUBSCRIBE`, `CANCEL`, `END`, `QUIT`.
    Sets `sms_opted_out_at = now()` and cancels every active
    `CampaignEnrollment` for that contact via `EnrollsContacts::cancel()`.
  - Opt-in: `START`, `UNSTOP`. Clears `sms_opted_out_at`.
  - The inbound message is always stored as a normal `received` Message
    first, keyword or not.
- **Whole-message-only rule:** a keyword counts only if it is the
  entire message after `trim()` + `strtoupper()`. `"  stop \n"` opts
  out; `"STOP please"`, `"Stop!"` and `"please don't stop texting me"`
  do not. **Known limit:** free-text opt-outs ("stop texting me",
  "take me off your list") are not auto-detected. Handling those needs
  a staff review flow (flag likely opt-outs in the inbox) and a
  compliance check (TCPA/CTIA, and the carrier rules for the sending
  number type) **before real customers are texted**.
- **Why `YES` is not an opt-in,** although Twilio's own Advanced
  Opt-Out treats it as one: a stray "yes" (to anything, from anyone)
  must never re-subscribe someone who texted STOP. Being stricter than
  Twilio is the safe direction. The worst case is a contact having to
  text START. `SmsOptOutTest` asserts that "YES" leaves an opted-out
  contact opted out.
- **The three blocked send paths.** Each checks `hasOptedOutOfSms()`
  and never calls the `SmsSender`:
  - **Manual send** (`MessageController@store`, the Conversations
    inbox): refused before any Message is created, with a validation
    error on `body` that the staff user sees under the message box.
  - **`SendCampaignStep`** (SMS steps only): creates the Message as
    `failed` with `failure_reason = 'contact opted out'`, cancels the
    enrollment, and dispatches neither `SendSmsMessage` nor the next
    step. A STOP already cancels active enrollments, so this mainly
    catches a contact enrolled after opting out.
  - **`SendSmsMessage`**: re-reads the contact when the job runs (not
    the copy from when it was queued), so a STOP that arrives after
    queueing still blocks the send. It marks the Message `failed` with
    the same `failure_reason` and logs at `info` (an expected outcome,
    not an error). A missing contact (shouldn't happen: `contact_id`
    cascades on delete) is logged as `SMS send failed` and marked
    `failed` without throwing, the same result the code had before the
    opt-out check, when the null surfaced inside the send `try/catch`.
- **`messages.failure_reason`** (nullable string, added with this
  feature): why a Message is `failed`, when we know. Only set for
  opt-out refusals (`Message::FAILURE_OPTED_OUT`). Twilio send failures
  still only log their error. The conversation view shows failed
  outbound messages as "Not sent: <reason>".
- **UI:** `<x-sms-opted-out-badge :contact="$contact" />` ("Opted out
  of SMS", with the opt-out date as a tooltip) in the conversation
  header, on the contacts list next to the phone number, and on the
  contact edit page (there is no contact show page).
- **Tenant scoping:** the webhook only ever acts on the contact it
  already resolves with an explicit `where('location_id', ...)` for the
  location that owns the `To` number, and the enrollment query is
  scoped the same way. Another location's contact with the same phone
  number is never touched (tested). Never replace these with an
  unscoped lookup: `BelongsToLocation` is inert on this route (no
  authenticated user).
- **GOTCHA, webhook input trimming:** Laravel's global `TrimStrings`
  and `ConvertEmptyStringsToNull` middleware run *before*
  `VerifyTwilioSignature`, which validates against `$request->post()`.
  So any genuine inbound SMS with leading/trailing whitespace
  (`"STOP "`, a trailing newline) or an empty param had its signature
  checked against rewritten data, got a **403, and was lost**. This
  predates the opt-out work; it surfaced when the `"  stop \n"` test
  failed with a 403. Fix in `bootstrap/app.php`: `webhooks/twilio/*` is
  exempt from both (`trimStrings(except: [...])` /
  `convertEmptyStringsToNull(except: [...])`). Any future
  signature-verified webhook that signs over form params needs the
  same exemption. `TwilioWebhookTest` has a regression test, plus one
  proving other routes still trim.
- Covered by `tests/Feature/SmsOptOutTest.php` (27 cases, many from
  data providers: each opt-out keyword, lowercase/whitespace and mixed
  case, STOP from an unknown number, START/UNSTOP re-opt-in, YES not
  re-opting-in, enrollment cancellation (only active ones, only that
  contact's), cross-tenant same-phone isolation, sentences merely
  containing a keyword, all three send guards including the send-time
  re-check, and the badges); the two `TwilioWebhookTest` trimming tests;
  and `SendSmsMessageTest`'s missing-contact test.

### Current state
- **Test suite: 254 tests (943 assertions), all passing** as of the M0
  clean-up (SMS opt-out committed, email campaign steps rejected). Earlier
  counts mentioned in sections above (182, 193, 214, 250, ...) were the
  totals at the time each was written.
- **Known open items:**
  - **Facebook Lead Ads stores the user token and user id, not a Page's**
    (known defect, to be fixed in M3). See the Phase 9 Stage 2 section.
  - **`locations.twilio_phone_number` drives inbound routing but nothing
    can set it**, and outbound always uses the one global number (see
    Phase 5a).
  - **Roles are stored but not enforced**, and there's no team-invite flow
    (see Phase 1b).
  - **Queue is `database`, not Redis**, and production needs a worker
    (see Stack).
  - **Every real third-party integration is unverified against real
    credentials** — `TwilioSmsSender`, `FacebookOAuthClientImpl`,
    `GoogleOAuthClientImpl`, `FacebookLeadsClientImpl`,
    `GoogleBusinessProfileClientImpl`. All are built to documented API
    shapes and tested against fakes only (see the Build order note).
  - **Twilio is still on a trial account**, which can only send
    pre-approved template messages, so a real custom-body outbound SMS
    has never succeeded (Phase 5a). Needs an account upgrade.
  - **Email is not implemented.** The email campaign channel only logs
    (`Log::info`, Phase 6 Stage 2), and the campaign editor now rejects
    email steps (Phase 6 Stage 1). No mail provider is configured.
  - **Public funnel submit hardening is partly done**: throttle,
    honeypot, and no session write for embeds are in. Still open: a
    separate session-free embed submit route, and putting CSRF back on
    the full-page submit (see the embed widget caveat above).
  - **SMS opt-out only recognises exact keywords** (STOP, START, ...).
    Free-text opt-outs need a review flow, and the whole feature needs
    a compliance check before real customers are texted (see the SMS
    opt-out section above).
  - **Phase 8 Stages 2-4** (lead source breakdown, campaign performance,
    appointment funnel) are still open.
