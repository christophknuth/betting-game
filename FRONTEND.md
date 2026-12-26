# Frontend – Vue.js 3 SPA

The user interface for the **Lotto 6 aus 49 syndicate**. It drives the endpoints from
[betting_game_api.yaml](betting_game_api.yaml); the authority on the domain is
[USER_STORIES.md](USER_STORIES.md), on the routes
[Router.php](src/Presentation/Router/Router.php).

Setup notes are in [`frontend/README.md`](frontend/README.md), the auth details in
[KEYCLOAK.md](KEYCLOAK.md).

> **Note on the interface language.** The SPA's user-facing text is German, deliberately:
> that is the language of the syndicate using it. Everything else in this repository —
> code, comments, documentation — is English.

> **Prehistory.** Until 2026-07-29 this documented an SPA of the old sports-betting game
> (predictions, scores, games). Those endpoints have not existed since the change of course
> to the lottery (`f1d0771`); every domain request ran into a `404`. The SPA has been moved
> onto the current API — views, router and API client were replaced, auth store and Keycloak
> wrapper stayed.

## Overview

| Metric | Value |
|--------|-------|
| Views | 15 (1 login, 6 participant, 7 admin, 1 not-found) |
| Layouts | 2 (`ParticipantLayout`, `AdminLayout`) |
| Components | 13 shared + `App.vue` |
| Routes | 17 (incl. the redirects `/` → `/bet-row`, `/admin` → `/admin/tipp-years`, and a catch-all) |
| Services | 3 (API client, error messages, Keycloak wrapper) |
| Other | 1 composable, 1 formatting module, 2 stores, 1 stylesheet |

**Stack:** Vue 3.5 (composition API, `<script setup>`), Vue Router 5.2, Pinia 4.0,
axios 1.19, keycloak-js 26, Vite 8.

## Expansion stage base: what the interface may show

Participants only read, the administrator writes everything. The SPA mirrors that — the five
participant views have not a single submit button, because there is no endpoint for one.

**One exception, E1-01:** `/register` is a participant route that writes. Somebody who is
signed in but is nobody to the application yet registers there, and the administrator
approves it in the roster. The rest of E1 is not implemented.

## Views and routes

| View | Route | Endpoint | Story |
|------|-------|----------|-------|
| LoginView | `/login` | — (Keycloak) | landing page after a logout, not a station on the way in |
| RegisterView | `/register` | `POST /registrations`, `GET /registrations/me` | E1-01, B-33 |
| BetRowView | `/bet-row` | `GET /participants/{id}/bet-row` | B-01 |
| MembershipsView | `/memberships` | `GET /participants/{id}/memberships`, `GET /tipp-years/{id}/tickets` | B-02, B-30 |
| FeesView | `/fees` | `GET /participants/{id}/fees` | B-03 |
| PayoutShareView | `/payout-share` | `GET /participants/{id}/payout-share` | B-04 |
| DrawsView | `/draws` | `GET /tipp-years/{id}/draws` | B-05, B-24, B-26 |
| AdminParticipantsView | `/admin/participants` | `GET`/`POST /admin/participants`, `PUT /admin/participants/{id}`, `…/status`, `…/email` | B-21, B-25, B-33 |
| AdminBetRowsView | `/admin/bet-rows` | `GET /admin/bet-periods/{id}/bet-rows`, `PUT /admin/participants/{id}/bet-row` | B-06 |
| AdminFeesView | `/admin/fees` | `GET /admin/fees`, `PUT /admin/fees/{id}/payment` | B-07 |
| AdminDrawsView | `/admin/draws` | `POST /admin/draws`, `PUT /admin/draws/{id}`, `PUT /admin/draws/{id}/winnings`, `GET /admin/tipp-years/{id}/draw-quotes`, in a distributed year `PUT /admin/tipp-years/{id}/payout` | B-08, B-09, B-22 – B-24, B-26 – B-29, B-32 |
| AdminTippYearsView | `/admin/tipp-years` | `GET /admin/tipp-years`, `PUT /admin/tipp-years/{id}/status` | B-10, B-18 |
| AdminTippYearView | `/admin/tipp-years/{id}` | periods, members, tickets, distribution of one year and its correction | B-11 – B-14, B-18, B-29 – B-31 |
| AdminOperationsView | `/admin/operations` | `GET /commands/{id}`, `GET /admin/audit/…`, `GET/POST /admin/projections…` | OPS-01, OPS-03, OPS-04 |

`/` redirects to `/bet-row`, `/admin` to `/admin/tipp-years`. A catch-all route catches
unknown paths — among them all URLs of the old SPA, which otherwise ended as a white page.

Routes with `requiresAuth` demand a login, `/admin/*` additionally `requiresAdmin`.
The guard only hides the entrance; the API checks the role itself on every admin route, and
that is where the decision is made.

**An anonymous visitor is handed to Keycloak, not to a page of ours.** `/login` used to sit
in between and carried a single button, plus a box of technical detail nobody in the
syndicate needs — PKCE, where the token lives, the demo accounts, a link into the Keycloak
admin console. Saving the click by embedding Keycloak's form in an `<iframe>` is not
available: Keycloak sends `X-Frame-Options: SAMEORIGIN` and `frame-ancestors 'self'` with
it, and that refusal is exactly what stops another page from laying an invisible overlay
over the password field. So the detour is made invisible instead — the guard calls
`login({ redirectUri: … + to.fullPath })`, which is also what keeps a deep link alive
across it, and aborts its own navigation rather than flashing a view the visitor may not
see. `/login` stays: it is where `logout()` lands, and bouncing it onwards would make
**Abmelden** look like it had done nothing.

### Two areas, two layouts

The participant views and the admin views are separate places, and the routing says so: each
group sits under its own layout component, and `meta` on the parent is merged into the
children, so the guard still reads `requiresAdmin` on the leaf.

| | `ParticipantLayout` | `AdminLayout` |
|---|---|---|
| Routes | `/bet-row`, `/memberships`, `/fees`, `/payout-share`, `/draws` | `/admin/*` |
| Chrome | light top bar, five links | dark top bar, grouped sidebar |
| Way out | `Verwaltung ⚙` → `/admin` (admins only) | `Zur Teilnehmersicht` → `/bet-row` |

Before the split, one bar carried both sets of links. It showed: **`Ziehungen` and `Gebühren`
appeared twice**, told apart only by a trailing gear, because the participant's own fees and
the administrator's fee ledger are genuinely different pages with the same name. Each name is
now unambiguous inside its own area, and the gear is gone from the link text.

`App.vue` holds no chrome at all any more — it is a bare `<router-view />`. `LoginView` is the
one route under no layout: it has neither navigation nor a user to show.

**Decorative characters are kept out of accessible names.** The `⚙` and `←` sit in
`aria-hidden` spans, so the links are named exactly `Verwaltung` and `Zur Teilnehmersicht`.
That is not cosmetic: Playwright matches an accessible name as a *substring* by default, and
`Zur Teilnehmersicht` contains the sidebar's `Teilnehmer` — which made that click ambiguous
until `navigateTo` switched to exact matching.

**The guard is `async` and waits for `authStore.ready()`.** Vue Router starts its first
navigation already inside `app.use(router)` — that is, before `main.js` has awaited the
Keycloak start. Without that wait the guard judged a logged-in user to be anonymous, sent
the requested route to `/login`, and by the time the session came back the destination was
lost: every deep link and every reload of a protected page ended up on `/bet-row`.
`ready()` returns the same memoised promise the app start awaits.

```javascript
router.beforeEach(async (to, from, next) => {
  const authStore = useAuthStore()

  await authStore.ready()

  if (to.meta.requiresAuth && !authStore.isAuthenticated) {
    authStore.login({ redirectUri: window.location.origin + to.fullPath })
    next(false)
  } else if (to.meta.requiresAdmin && !authStore.isAdmin()) {
    next(HOME)
  } else if (to.path === '/login' && authStore.isAuthenticated) {
    next(HOME)
  } else {
    next()
  }
})
```

### Setting up a tipp year

A tipp year is only usable once four things have happened, in this order: the year exists
(B-10), it has bet periods (B-14), it has members (B-11), and it is `running` (B-18). None of
that is guessable from a page of forms, and the forms did not help: twelve monthly periods
meant twelve submissions with hand-computed dates, and every slip came back as a `409` from
the overlap rule.

Two components carry that now, both in `components/`:

| | `TippYearSetupWizard` | `TippYearChecklist` |
|---|---|---|
| For | a new tipp year | one that already exists |
| Shape | four steps, each writing before the next | status per step with the action inline |
| Opened by | **Neues Tippjahr** | **öffnen** on a row |

**The year itself is suggested.** [`support/tippYearSuggestion.js`](frontend/src/support/tippYearSuggestion.js)
fills in the one after the last, December to November, because that is when the syndicate's year
runs. Another beginning is possible and gets a hint. Where a year is still running, the last step
offers the new one as its **successor** (B-19), which then starts by itself; on the running year's
own page `TippYearSuccessor` says what will happen after its last day.

**Periods are computed, not typed.** [`support/betPeriods.js`](frontend/src/support/betPeriods.js)
turns a template — whole year, halves, quarters, months — into periods that tile the year
exactly: the first starts on its first day, the last ends on its last, and each begins the day
after its predecessor ends. That tiling is the invariant, and it is what
`tests/unit/support/betPeriods.spec.js` checks rather than any individual date.

The period *count* is derived, not fixed. A tipp year is a freely defined range, so "quarters"
over an eighteen-month year is six periods, not four — and the names say what the dates
actually cover (`Jan–Mär 2027`) rather than claiming an ordinal (`Q1`) the range does not
support.

**The wizard writes as it goes.** The year is created at the end of step 1, because periods
need its ID. Leaving the wizard afterwards leaves a `planned` tipp year behind — the step says
so before the button is pressed.

**Several commands in a row are their own problem**, which is what `useBatch` in
`composables/useCommand.js` exists for. Twelve periods are twelve commands, and it

- **stops at the first failure** rather than pushing on. If period three overlaps, four to
  twelve rest on an assumption that no longer holds; what was written stays written and the
  run reports how far it got.
- **retries only what is left.** Accepted items are remembered, so pressing the button again
  after fixing the cause does not collect `409`s for work that already succeeded.
- gives **each item its own idempotency key**, for the same reason one form does (OPS-02).

**The checklist duplicates the API's rules to explain them, not to enforce them.**
`rejectionReason()` says why a period cannot be added — outside the year, overlapping,
inverted — next to the field instead of after a round trip. The aggregate and the unique key
still decide.

The parts below the checklist are **running operations**, not setup: a ticket is submitted
monthly (B-12), the distribution happens once at year end (B-13). They used to sit in the same
stack of forms as "create a tipp year", which is what made the page read as a pile of
unrelated fields.

### A year is a page, the list is a list

`AdminTippYearsView` is the list, `AdminTippYearView` is one year — two routes, not one page
that unfolds. Opening a year used to reveal the checklist, the periods and both operation
forms *below* the table, with nothing in the address bar to say which year was open: no link
to it, no bookmark, and the back button left the page instead of the year.

**The list shows what still owes something.** The years accumulate — one runs, one is planned,
the rest is history — so the default filter is `Aktuell`: everything not yet `distributed`.
That deliberately keeps a `closed` year in view, because its distribution is still outstanding;
`Archiv` holds the distributed ones and `Alle` everything. The counts sit on the filters, so
nothing is hidden without saying how much.

**The status control is one component,** `TippYearStatusSelect`, used by the list row and by
the year's own header. Each instance carries its own `useCommand` — two rows sharing an
idempotency key would let a request that never came back replay its answer for the wrong year
(OPS-02). Where the server refuses a change, the dropdown is put back by hand: the model never
changed, so Vue has nothing to patch, and a select left standing on `laufend` would be a lie
about the read model.

### Editing the roster

`AdminParticipantsView` edits in the row: **umbenennen** turns the name cell into a field,
**deaktivieren** / **aktivieren** sits beside it. Lifting a name out of the table to edit it
elsewhere would lose the comparison with the nineteen others, which is usually the reason
for looking at it.

Both answers are announced through the notification store rather than `CommandFeedback` —
these commands hang off a table row and have no form of their own to sit under. Each row
carries its own `useCommand`, so no idempotency key is shared between two participants
(OPS-02).

**The roster shows everybody; the pickers do not.** `getParticipants(true)` asks for
`?active=true` and is what the tipp year's member picker and the bet-row view use — someone
who has left must not be offered, and B-11 refuses them anyway. The fee view is deliberately
*not* filtered: an inactive participant can still owe money.

### Who the token is, and what happens when it is nobody

The four participant views and `DrawsView` need a participant behind the token. The
`participant_id` claim is the first source; since E1-01 it is no longer the only one.

**The store asks the API once.** Where the claim is absent, `loadRegistration()` calls
`GET /registrations/me` during the Keycloak bootstrap and takes the participant from there —
but only for an **approved** one. A pending registration deliberately leaves
`participantId` empty: opening the views for it would show empty pages instead of "waiting
for approval".

`ParticipantScope.vue` therefore has three cases rather than one, and all three are
actionable:

| State | What it shows |
|---|---|
| no registration | "Du spielst noch nicht mit" + link to `/register` |
| `pending` | "Deine Anmeldung wird noch geprüft" + link to the state of it |
| `active` | the view's own content |

An admin without a participant of their own still sees these views empty — their view of
other people's data is the admin endpoints, and `Authorization::requireSelf()` does not let
them through here either.

## API integration

```
Vue component → api.js (axios) → request interceptor (token) →
proxy /api → backend → response interceptor (401) → component
```

The proxy is in `vite.config.js`: `/api` → `http://localhost:8080`, the prefix is stripped.
In the container `nginx.conf` takes over. Dev server on port 3000.

`services/api.js` has exactly one method per route:

```javascript
// Participant, read only
api.getBetRow(participantId, betPeriodId)
api.getMemberships(participantId, tippYearId)
api.getFees(participantId, { tippYearId, paymentStatus })
api.getPayoutShare(participantId, tippYearId)
api.getDraws(tippYearId, { status, withWinningsOnly })
api.getCommandStatus(commandId)

// Administrator – under api.admin.*, commands with an idempotency key
api.admin.assignBetRow(participantId, data, key)
api.admin.getFees(filters)
api.admin.recordFeePayment(feeId, data, key)
api.admin.recordDraw(data, key)
api.admin.recordDrawWinnings(drawId, data, key)
api.admin.getTippYears(status)
api.admin.createTippYear(data, key)
api.admin.getBetPeriods(tippYearId)
api.admin.createBetPeriod(tippYearId, data, key)
api.admin.addMember(tippYearId, data, key)
api.admin.submitTicket(tippYearId, data, key)
api.admin.getPayout(tippYearId)
api.admin.distributePayout(tippYearId, data, key)
api.admin.correctPayout(tippYearId, data, key)
api.admin.getAuditTrail(aggregateType, aggregateId)
api.admin.getProjections()
api.admin.rebuildProjection(name)
```

### Commands and the idempotency key

The key is not issued in the API client but in `composables/useCommand.js` — only the caller
knows whether a second click is a repetition of the same intent or a new command:

- **No response** (timeout, network): the key stays. Clicking again repeats the same
  command, and the API returns the stored result with `Idempotent-Replay: true` instead of
  recording a second time. That is exactly what the header exists for.
- **Any status**: the key is used up. A key whose first attempt failed stays taken on the
  server side; reusing it after a `400` would turn a fixable input error permanently into a
  `409`.

`AdminDrawsView` therefore keeps **one** command state **per draw**: a key left over from
one row must not answer the booking of the next row. Since B-28 there are two of them per
draw — recording the winnings and correcting the draw are different intentions, and a
correction that reused the winnings' key would be answered with the winnings' response.

The `commandId` from the `202` is displayed and links to **Operations → processing state**
(`GET /commands/{id}`). That endpoint is deliberately not admin-protected.

### Honest about asynchrony

The API describes commands as asynchronous, the implementation writes synchronously: by the
time the `202` arrives, event store and read models are already up to date. The admin views
reload immediately afterwards — not a race, but the consequence of that.

## What the interface says, and what it does not

The interface answers two questions and stops there: **did it work**, and if not, **what
can I do about it**. Everything else moved into the container's log.

What went, and where:

| Was on screen | Now |
|---|---|
| The `commandId` under every write, linked to its processing state | `Kernel` logs it with the actor, the outcome and the resource id |
| Why a business rule refused, in terms of the rule | The message stays; the rule, the exception and the actor are logged |
| `participant_id` claim missing, and the realm's client scopes | One sentence the person can act on; the diagnosis goes to the browser console |
| How the ticket cost is split, that the correction lives in the event history, which status codes an endpoint answers | Gone. Documented here, not in the product |

The line is whether a sentence changes what the reader *does*. "Laufen darf immer nur ein
Tippjahr" does, and stayed. "Die Rundungsdifferenz geht auf den ersten Anteil" does not.

The resource id survives in exactly one place — after creating a participant, because it
has to be typed into the realm as their `participant_id`. `CommandFeedback` takes
`show-resource-id` for that, and shows nothing otherwise.

**Browser diagnostics stay in the browser.** Nothing in a SPA can reach the container's log
without being shipped to the server, and a route that accepts log lines has to be reachable
before login — which makes it a write handle on your logs for anyone. The events worth
having are server-side anyway.

## Error handling

`services/errors.js` shows the `message` from the API response rather than the axios one:
"Request failed with status code 409" does not say which business rule said no.

| Status | Behaviour |
|---|---|
| `401` | the interceptor redirects to the Keycloak login |
| `403` | the API's message (e.g. "You may only access your own data") |
| `404` | in read views an **empty state**, not an error — "no row is stored for this period" is a statement |
| `409` | the message of the rejected business rule |
| `503` | a note that the call is repeatable — **no** redirect to the login |

The distinction `401` / `503` is why the interceptor only reacts to `401`: a `503` means
Keycloak is not answering right now. Sending the user there would mean sending them to
precisely the service we know is unreachable.

## Layout of the sources

```
frontend/src/
├── layouts/
│   ├── ParticipantLayout.vue  light top bar, the five read-only views
│   └── AdminLayout.vue        dark bar + sidebar, everything under /admin
├── views/                 15 pages, one per view in the table above
├── components/
│   ├── CommandFeedback.vue      a command's response including commandId
│   ├── DrawFields.vue           B-08/B-28: date, six numbers, Superzahl - entry and correction
│   ├── DrawRows.vue             B-24: the ticket's rows in a draw, winners marked
│   ├── MoneyInput.vue           one amount, entered and shown as 1,20 €
│   ├── NotificationHost.vue     the answers to writes, above the navigation
│   ├── NumberGrid.vue           7x7 grid, the six numbers are picked off it
│   ├── SuperzahlPicker.vue      the same gesture for the one digit 0-9
│   ├── TippYearPicker.vue       the caller's own tipp years, chosen by name
│   ├── WinningsEntry.vue        B-23/B-27: the winnings, or the button that closes a draw
│   ├── ParticipantScope.vue     note + registration link where the account is nobody yet
│   ├── TippYearSetupWizard.vue  B-10 → B-14 → B-11 → B-18 in four steps
│   ├── TippYearChecklist.vue    what is still missing on an existing year
│   ├── TippYearStatusSelect.vue B-18: the status, in the list and on the year
│   └── TippYearSuccessor.vue    B-19: which year follows, and what happens without one
├── composables/useCommand.js  useCommand, useBatch (n commands) and useQuery
├── services/
│   ├── api.js                 one method per route
│   ├── errors.js              error message out of the API response
│   └── keycloak.js            keycloak-js wrapper
├── stores/
│   ├── auth.js                Pinia auth store
│   └── notifications.js       what a command answered, until it is read
├── support/
│   ├── format.js              money in and out, dates, lotto numbers, status labels
│   ├── betPeriods.js          period templates, tiling, B-14 rule checks
│   └── tippYearSuggestion.js  the next year, December to November
├── assets/app.css             shared design system
├── router/index.js
├── App.vue
└── main.js
```

## Authentication

Login runs entirely through Keycloak (OAuth2/OIDC with PKCE). Tokens live exclusively in the
memory of the keycloak-js adapter, **not** in localStorage. The login form is Keycloak's own
page and cannot be anything else — see the navigation guard above for why an `<iframe>` is
not an option, and for the redirect that makes the detour invisible anyway.

```javascript
await authStore.initKeycloak()   // at app start (main.js)
await authStore.login(options)   // hand over to the Keycloak login page
await authStore.logout()         // Keycloak logout, back to /login, clear local state

keycloakService.onTokenExpired(() => keycloakService.updateToken(30))
```

Demo users and realm details: [KEYCLOAK.md](KEYCLOAK.md).

## Design system

Shared in `src/assets/app.css`, not as scoped styles per component — the old SPA carried the
same card, button and badge rules nine times, and every colour change had to be made nine
times.

```css
--blue:     #2563eb;   /* primary actions */
--green:    #10b981;   /* winnings, success */
--yellow:   #f59e0b;   /* outstanding items, bonus number */
--red:      #ef4444;   /* errors, irreversible actions */
--gray-900: #1f2937;   /* headings */
--gray-600: #6b7280;   /* body text */
--gray-300: #d1d5db;   /* borders */
--gray-100: #f3f4f6;   /* surfaces */
```

**Building blocks:** `.card` / `.card-grid`, `.facts` (definition list), `table.data`,
`.numbers .ball` (lotto balls, bonus number in yellow), `.number-grid .pick` (the same ball
before it is picked), `.badge` with status classes,
`.field` / `.field-row` / `.field-inline`, `.btn-primary|secondary|danger|link`, `.state`
(`loading`, `empty`, `error`, `success`, `note`).

**Responsive:** mobile first, grid with `repeat(auto-fill, minmax(320px, 1fr))`, tables in
`.table-wrap` with horizontal scroll.

### Nobody types a primary key

Six fields across five views used to ask for a database id in a field labelled
`Tippjahr`, `Tippperiode` or `Teilnehmer`. Nobody knows that their tipp year is the 3, and
nothing on the screen said so — the fields were lookups that could not be performed.

[`TippYearPicker`](frontend/src/components/TippYearPicker.vue) answers it for the
participant views from the caller's own memberships: the honest list, because one cannot ask
about a year one did not play, and the only one available — no participant-facing endpoint
lists tipp years. The admin views choose from `GET /admin/tipp-years` and
`GET /admin/participants`, which they were already loading elsewhere.

**`BetRowView` lost its period field instead of gaining a list.** There is no endpoint that
lists a participant's bet periods, so the field could only ever be filled by guessing, and
the view now shows what B-01 actually asks for: the row of the period running today. Looking
at an earlier period needs a participant-facing list of periods first — a story, not a
layout decision. Two E2E tests cover the consequence: exactly one of "sees the six numbers"
and "says that no period is running" applies on any given run. Which one depends on whether
any seeded year covers today - the seed takes the first free calendar year, but the rows of
an earlier run on the same stack still count.

### A write does not lose the reader's place

Changing a tipp year's status from the dropdown in its row said nothing and then reloaded the
list — and the reload replaced the table with the loading box, which takes the page's height
with it and leaves the browser nowhere to keep the scroll position. Twenty rows down, every
change ended at the top of the page with no word about what had happened.

Three parts, and the first is the one that matters most:

- **The loading box appears only when there is nothing to show.** A refresh dims the table
  (`.refreshing`) and leaves it standing, so nothing moves. The same applied to the fee
  ledger, which had the identical defect.
- **The row is scrolled back into view** (`scrollIntoView({ block: 'nearest' })`, smooth
  unless the reader asked for reduced motion) and carries `data-year` for the lookup.
- **It is marked for two and a half seconds** — a green fade that takes itself away. The
  notification at the top says *what* happened; the mark says *where*, and has no business
  staying once it has been seen. Under `prefers-reduced-motion` the mark stays but does not
  animate.

The answer itself names both halves — `Tippjahr 2027 ist jetzt laufend.` rather than
`Angenommen.` With a dropdown per row, *which* year was written to is the part that is easy
to get wrong.

### Three smaller things

- **The Superzahl is picked, not typed.** It sat beside the 7x7 grid as a number field with
  `min`/`max`, which made one slip of the ticket two kinds of entry. Ten balls in the grid's
  own shape, yellow because that is the colour the Superzahl already has on a drawn ticket,
  and exactly one at a time.
- **An unknown URL says so.** It used to redirect to `/bet-row` without a word, which moved
  people to a page they had not asked for and hid that the address was wrong. The URL stays,
  the page explains, and the way on is a link.
- **Every `th` carries `scope="col"`**, so a screen reader knows which header belongs to a
  cell it is reading.

### One tab stop for forty-nine numbers

The grid was forty-nine focusable buttons, so reaching the submit button below it took
forty-nine presses of Tab. It carries a roving tabindex now: one number is in the tab order,
the arrow keys move it, `Home` and `End` jump to the ends, and the edges stop rather than
wrap — seven to the right of 49 is off the board, and landing back on 1 would read as a
reset.

The locked numbers had to give up `disabled` for `aria-disabled`: a disabled button cannot be
focused, and a keyboard walking the grid has to be able to pass over them to reach the picked
numbers beyond. What the browser used to prevent, `toggle` now refuses itself.

### No internal ids in the participant views

`#7` for a ticket, `#12` for a fee, `Tippjahr #3` under the year's own name: numbers a
participant can neither act on nor look up. They are gone from the five participant views;
what identifies a row there is the period it covers, which is also what the row next to it
already said. The admin views keep theirs — an administrator does use them, in a query or in
a question to somebody else.

### The participant area on a phone

`AdminLayout` had a media query from the start; the participant bar had none, so on a narrow
screen it wrapped into three stacked rows and the user menu's left border ran across the full
width as a stray line. The links are a scrolling strip now, the border is gone, and the
display name steps aside — it is on every screen anyway, and it is the part that repeats.

### Keyboard, headings, tab title

Three things that only show up when the interface is not being used with a mouse:

- **One focus ring for everything.** `:focus-visible` in `app.css` covers buttons, links, the
  navigation and the 49 number balls; before, only text fields had a style of their own and
  everything else took whatever the browser drew on a `border: none` button.
- **The page's own title is its `h1`.** The brand in the participant bar used to be one, which
  left every view's title as an `h2` and gave five different pages the same top-level
  heading; the admin area had no `h1` at all and started at `h2`. The brand is a `<p>` now.
- **The tab says which page it is.** `router.afterEach` sets `document.title` from
  `meta.title` — after the navigation, so a route the guard redirects away from cannot leave
  its title on the page one actually lands on.

### The answer to a write appears at the top

A command's answer used to be rendered where the form was — which put it next to the button
that sent it, halfway down a long page and below the fold as often as not, and left a green
`Angenommen.` standing beside a form somebody had moved on from.

[`NotificationHost`](frontend/src/components/NotificationHost.vue) sits in both layouts,
fixed above the sticky bar (`z-index` 1000 against the bar's 100) and `pointer-events: none`
so the navigation underneath stays clickable between messages. A success takes itself away
after five seconds; **an error stays until it is dismissed** — one that vanishes before it
has been read is why people stop trusting a banner, and it carries the rule that said no.
Four at a time, oldest first out.

`CommandFeedback` renders nothing any more: it watches one command and pushes its answer into
the store. It stays in the form because *which* command is reported is a per-form decision —
`useCommand` must not announce for every caller, since a few commands (the status dropdown in
the tipp year table) are reported by hand.

**Only commands go up there.** A failing query describes what is missing from the page and
stays where that content would have been; a banner that floats away is the wrong place for
"this list could not be loaded".

### An answer is not a breakdown

`useQuery` keeps the status of a failed request, and `isEmpty()` says whether it was a `404`.
Two views used to render *every* failure in the dashed "nothing here" box, because for their
main case — no bet row for the running period, no payout share for this year — that is
exactly right. It also meant a 500 or an unreachable API read as an empty year. A request
that never got a status is a fault too, not an empty answer.

### One idiom for loading

The same action was called **Anzeigen** in three views, **Filtern** in two and
**Aktualisieren** in two more, and half of them loaded on change while the other half waited
for the button. The rule now:

- **A dropdown or a checkbox loads by itself.** Every filter here is one, so nothing fires
  per keystroke, and a button next to a dropdown only ever asked for a second click on a
  decision already made.
- **A typed value keeps its button.** The audit trail in `AdminOperationsView` is looked up
  by an id somebody types — a request per keystroke would be wrong there.
- **`Aktualisieren` means the same query again**, after somebody else has written something.
  It is the only button left beside a filter, and it no longer shares a name with filtering.

### Money is German on the way in as well

Every amount is *shown* through `formatAmount` as `1,20 €`. Every amount used to be *asked
for* through a bare `<input type="number">`, whose value is defined to use a dot whatever the
locale — so the comma the label implies left the field empty in browsers that take that
definition literally, and said nothing about it.

[`MoneyInput`](frontend/src/components/MoneyInput.vue) is the one way in now: a text field
with `inputmode="decimal"` (the numeric keypad on a phone), the `€` beside the entry rather
than inside it, and on blur the entry rounded to cents and rewritten as `1,20`. What the
field shows and what the API is sent cannot drift apart, because the rounded figure is the
one emitted.

`parseAmount` in `support/format.js` decides what counts as an amount: comma **and** dot are
accepted as the decimal separator, and where both appear the last one wins and the other is
dropped — which is what a pasted `1.234,56 €` looks like. Grouping is deliberately not
produced on the way out (`formatDecimal`), so nothing has to be guessed on the way back in.

## Development

```bash
cd frontend
npm install
npm run dev        # http://localhost:3000 (the backend has to run on :8080)
npm run build      # output into dist/
npm run lint       # checks, changes nothing
npm run lint:fix   # fixes what can be fixed automatically
```

### Rule set

`eslint:recommended` + `plugin:vue/vue3-recommended`, configured in
[`frontend/eslint.config.js`](frontend/eslint.config.js). `vue3-recommended` is the strictest
of the three Vue presets — it stacks *essential* (real errors),
*strongly-recommended* (readability) and *recommended* (ordering and naming).
The Vue documentation recommends exactly this combination itself; anyone who knows it does
not have to learn house rules here.

One exception is configured: `vue/multi-word-component-names` permits `App` — the one
component that sensibly does not carry a second word.

The codebase is **clean** — keep it that way. Without a local Node the check runs in the
container:

```bash
docker run --rm -v "$PWD/frontend:/app" -w /app node:24-alpine \
  sh -c "npm install && npm run lint"
```

The formatting rules (`max-attributes-per-line`,
`singleline-html-element-content-newline`) are deliberately **not** switched off, even
though they make the templates longer: they replace the formatter this project does not
have. Anyone switching them off needs one — otherwise the formatting drifts apart again.

If the frontend container runs in parallel it occupies port 3000 — `docker-compose stop
frontend` first.

### Deployment

```bash
docker-compose build frontend && docker-compose up -d
# frontend :3000 | API :8080 | PHPMyAdmin :8081 | Keycloak :8090
```

Static hosting (Netlify, Vercel): `npm run build`, then deploy `dist/`. With a manual nginx,
additionally `try_files $uri $uri/ /index.html;` and an `/api/` proxy.

## Testing

**Vitest** covers composables, stores, services and the router guard —
[`tests/unit/`](frontend/tests/unit/), organised like the backend tests in `tests/Unit`.
Every file is anchored to a concrete user story or acceptance criterion, not to the
implementation:

| File | Checks |
|---|---|
| `composables/useCommand.spec.js` | OPS-02: the idempotency key is retained on a response-less request (a retry repeats the same command) and dropped on any response — success as well as error; `useQuery` falls back to the initial value on errors and tells a `404` (an empty state, B-01) from a `500` or an unreachable API (a fault) |
| `services/errors.spec.js` | `apiMessage` for 401 (the iss-claim hint), 503 (repeatable), the passed-through API message, an unreachable API |
| `support/format.spec.js` | `formatAmount(null)` ≠ `formatAmount(0)` (B-04: the share is `null` until the distribution is recorded); `parseAmount` against both separators, a pasted `1.234,56 €` and everything that is not an amount |
| `components/MoneyInput.spec.js` | The comma works, the dot still works, blur rounds to cents and rewrites the field German — and what the field shows is the figure that was emitted |
| `components/NumberGrid.spec.js` | B-06 through the grid the numbers are picked off: 49 numbers, ascending whatever the click order, a second click releases one again, and a full grid locks the rest — so a seventh number, a 50 or a duplicate is unreachable |
| `stores/auth.spec.js` | `isAdmin()`/`hasRole()` (B-17), the `displayName` fallback, `logout()` clears local state even when the Keycloak logout itself fails |
| `router/guard.spec.js` | `requiresAuth`/`requiresAdmin` (B-15 through B-17): anonymous → straight to Keycloak with the requested route as the redirect, `/login` itself still shown, participant → no entry to `/admin/*` |
| `stores/notifications.spec.js` | A success takes itself away after five seconds, an error waits to be dismissed, five in a row drop the oldest, and one expiring does not take a later one with it |
| `components/CommandFeedback.spec.js` | The headless reporter: nothing is announced before the command answers, an accepted one becomes a success, a rejected one carries the rule that said no, and the resource id appears only where the caller has to act on it |
| `components/NumberGrid.spec.js` (keyboard) | One number in the tab order rather than forty-nine, the arrows and Home/End move it, the edges stop instead of wrapping, and a locked number stays focusable |
| `components/SuperzahlPicker.spec.js` | Ten digits, one at a time, a second click on the chosen one lets go — and 0 is a Superzahl like any other, which is where a truthiness check would drop it |
| `components/DrawRows.spec.js` | B-24: the winning row is highlighted and the losing one is still listed; within a row the numbers that were not drawn are the ones greyed back, and a draw without numbers marks none of them as hits |
| `components/WinningsEntry.spec.js` | B-23: which of the two shapes leaves the component — a `totalAmount` alone, or only the winning classes that were filled in, never both — plus the running total, `amountPerRow` times the rows of the class, multiplied in cents. B-27: where no row reached a class there are no fields at all, only the button that closes the draw with a total of zero. B-29: in a distributed year nothing leaves without a reason. B-32: imported quotes are filled in and sent only when confirmed, and never replace what was typed or booked |
| `components/TicketFields.spec.js` | B-12/B-31: the fields handing in and correcting share — a seven-digit Losnummer answers the Superzahl, any other leaves it to be typed, and a Laufzeit that does not fit the year is said before it is sent |
| `components/TicketList.spec.js` | B-31: the correction opens with what was handed in and sends the whole ticket but only the changed rows, names the draws to check afterwards, stays open when refused and is not offered in a distributed year |
| `components/TicketSlip.spec.js` | B-30: every row with its name, a missing Superzahl said out loud — and 0 is not a missing one — and one's own row marked |
| `components/FeeBalance.spec.js` | B-31: silent while the status says it all, otherwise what is still open or what was paid too much |
| `views/AdminBetRowsView.spec.js` | B-06: who has a row is listed and marked before one is entered, the form starts from the row there is, and only then asks for a reason; rows that failed to load are not reported as missing |
| `views/AdminDrawsView.spec.js` | B-32: quotes are offered at the draw of their day only, booked on confirmation, and the draws stay usable when they cannot be loaded |
| `views/MembershipsView.spec.js` | B-30: a ticket's numbers open on request, and a failure to load them is shown |
| `components/PayoutOverview.spec.js` | B-13: whoever has not paid everything is named, with the note that they get less for it, and what the year is still waiting for is said in a sentence rather than left to a disabled button |
| `components/ShareDeduction.spec.js` | B-04: the participant is told that open fees make their share smaller and by how much, that nothing is left to pay once it is booked, and nothing where none are open |
| `components/TippYearSuccessor.spec.js` | B-19: only years that may follow are offered, the choice can be taken back, and a year without a successor or a successor without periods is pointed out |
| `components/TippYearSetupWizard.spec.js` | The next December-to-November year is filled in, another beginning gets a hint, and the new year can be planned as the successor of the running one |
| `support/tippYearSuggestion.spec.js` | The year after the last one there is, or the one today lies in |
| `components/PayoutCorrection.spec.js` | B-29: no correction without a reason, and a refused one leaves the text where it is. The fees the distribution settled are offered in case one had been paid, and such a payment needs its day |
| `views/AdminTippYearsView.spec.js` | B-11 in the wizard: a list of participants that failed to load, or is still loading, is not reported as "there are none yet", and can be loaded again |
| `views/AdminFeesView.spec.js` | B-13: a fee the distribution settled is marked as that and offers no payment; B-07: the ways to pay are offered in German and sent as the API spells them |
| `views/FeesView.spec.js` | B-03: the way a fee was paid is shown in German |
| `views/AdminParticipantsView.spec.js` | B-33: the address goes to the row it was typed into, an emptied field removes it, and a refused one stays in the field |
| `views/RegisterView.spec.js` | B-33: the address that will be stored is named, one the realm has not verified is not |
| `components/DrawFields.spec.js` | B-08/B-28: the three fields a draw is, shared by entry and correction — what is already entered is shown, the ids are prefixed so two draws can be open at once, and a change is reported rather than written into the draw |
| `components/ParticipantScope.spec.js` | Who the token is: the slot renders for a claim and for an account E1-01 resolved without one; without a participant the note offers the registration, or reports that one is pending — and the realm diagnosis stays in the console |
| `components/TippYearStatusSelect.spec.js` | B-18: the chosen status is sent and the year that changed is named — and a refused change puts the dropdown back, which Vue will not do by itself |
| `layouts/ParticipantLayout.spec.js` | B-17 at the door: the `Verwaltung` link is offered to an admin and withheld from a participant, and no `/admin/*` link ever appears in the participant navigation |
| `support/betPeriods.spec.js` | B-14: generated periods tile the tipp year exactly — no gap, no overlap, first and last day on the year's boundaries — for calendar years, leap years and ranges that are neither; plus the three rejection reasons and the suggested next start |

```bash
npm test          # single run
npm run test:watch
```

Without a local Node this runs in the same container as lint:

```bash
docker run --rm -v "$PWD/frontend:/app" -w /app node:24-alpine sh -c "npm install && npm test"
```

**Playwright** covers the pass against the real, running stack —
[`tests/e2e/`](frontend/tests/e2e/): a real Keycloak login, a real API, real read models.

| File | Checks |
|---|---|
| `auth.spec.js` | A real Keycloak login (B-15) including the hand-over without a page in between, the admin area unreachable for participants (B-17), the crossing into the admin layout and back, logout. The token names its account, which a registration is tied to |
| `email-verification.spec.js` | B-33: a new account confirms its address through the mail in Mailpit before it gets in, and the registration page then names that address |
| `participant-views.spec.js` | B-01, B-03, B-05 with real, seeded data for `testuser` |
| `payout-correction.spec.js` | B-13/B-29: see who owes something, distribute, correct a draw's winnings with a reason, find the new share and why it is smaller as the participant. Seeds a past year of its own, because a year is only distributed after its last draw |
| `admin-fee-payment.spec.js` | B-07 as a real write through the interface, not just a read |
| `layout.spec.js` | A button stands level with the field next to it, and the date of a draw is no wider than a date. Here because jsdom lays nothing out |
| `admin-participants.spec.js` | B-21: creating a participant, and that they then turn up in the dropdowns |
| `admin-tipp-year-setup.spec.js` | B-10/B-14/B-11 through the wizard: a year, four generated quarters that tile it, one member — checked against the read models afterwards, not the wizard's own optimism. Also the checklist on the seeded year |

```bash
docker-compose up -d          # the full stack has to run, .env bakes localhost:* in
npm run test:e2e
```

Without a local Node, in the official Playwright image. `--network host` so that `localhost`
in the browser hits the same ports as on the development machine; the artefacts land
deliberately **inside the container**, otherwise they end up owned by a UID the host can no
longer clean up:

```bash
docker run --rm --network host -e PLAYWRIGHT_OUTPUT_DIR=/tmp/pw-results \
  -v "$PWD:/repo" -w /repo/frontend \
  mcr.microsoft.com/playwright:v1.62.1-noble sh -c "npm run test:e2e"
```

### What `global-setup.js` prepares

It seeds a complete tipp year through the real command handlers — the same sequence as in
[QUICKSTART.md](QUICKSTART.md), only automated instead of with `curl`. Three peculiarities
that are not obvious, and without which the suite breaks on the **second** run:

- **Every run gets its own calendar year.** Tipp years must not overlap
  (`TippYear::assertNoOverlap`), so the setup picks the first year after the latest existing
  `endDate`. A fixed period would allow exactly one run and nothing but `409` afterwards.
- **The year is left `closed`.** B-18 permits at most one running tipp year; a year left
  running blocks the next run.
- **Every test gets its own fee.** The admin test records the administrator's, the
  participant test reads `testuser`'s — otherwise the outcome would depend on the order the
  files happen to run in.
- **The wizard spec gets a reserved year** (`wizardYear` in the fixture, the one after the
  seeded range). It creates a tipp year of its own through the UI, so it needs a range
  nothing else occupies, and it leaves that year `planned` — a second running year would
  block the next run before it started.

Creating participants has no endpoint (self-registration is E1-01), which is why that sits
alongside as [`database/seed-demo-participants.sql`](database/seed-demo-participants.sql).
The setup loads it through `docker-compose`; if the Compose CLI is unreachable (in the
container above, for instance) it warns and assumes the rows are already there:

```bash
docker-compose exec -T db mariadb -uroot -psecret betting_game < database/seed-demo-participants.sql
```

### Why the view tests click through the navigation

`page.goto()` works now that the guard waits for the Keycloak start (see "navigation guard"
above) — `auth.spec.js` checks exactly that. The view tests still click through
`navigateTo()` from `fixtures.js`: the same path a user takes, and without a full reload per
test.

A manual checklist for what Playwright does not cover either:

- [ ] Any protected URL without a session goes straight to the Keycloak form and comes back
      to that same URL; logout lands on `/login`
- [ ] The session survives a reload (silent SSO)
- [ ] `/admin/*` reachable only with the admin role
- [ ] Crossing between the two areas in both directions, and the admin sidebar collapsing
      into a scrolling strip below 820 px
- [ ] A token without `participant_id`: the participant views show the note, not an error
- [ ] Create a tipp year → set it to `running` → create a period → add a member →
      assign a row → submit the ticket → record a draw → add the winnings →
      record the fee (the walkthrough from [QUICKSTART.md](QUICKSTART.md))
- [ ] Status dropdown: a second year to `running` → `409`, and the dropdown jumps back to
      the old value instead of leaving a lie on screen
- [ ] A ticket on a tipp year in status `planned`: `409` with a readable message
- [ ] Distribution without the checkbox: the button stays disabled
- [ ] A fee with no numbers in the system: an empty state instead of an error
- [ ] Operations: show the projections, rebuild one, event history of a bet row
- [ ] Responsive layout, loading, empty and error states

## Troubleshooting

**API calls fail** – is the backend running on 8080 (`curl http://localhost:8080/health`)?
Check the proxy in `vite.config.js`; Caddy sets the CORS headers.

**Login does not work** – see [KEYCLOAK.md](KEYCLOAK.md), section "Troubleshooting".

**The participant views show the `participant_id` note** – the token does not carry the
claim. It comes from the user attribute in the realm, see `keycloak/realm-export.json`.

**Everything empty, but without an error** – most likely no data has been created.
[QUICKSTART.md](QUICKSTART.md) plays a tipp year through by hand.

**The frontend container does not start**

```bash
docker-compose build frontend --no-cache
docker-compose logs frontend
```

**Build errors** – `rm -rf node_modules dist && npm install && npm run build`

## Open points

- **Participants see their `participant_id` linked nowhere.** B-21 creates participants, but
  the mapping to the Keycloak user still happens by hand through the realm attribute
  `participant_id`. For as long as the two drift apart, the participant views show someone
  else's data or none at all. Closing that properly means managing accounts — E1.
- **No self-service.** Participants only read; registration, profile and choosing one's own
  row are E1-01 through E1-03.
- Only after that: TypeScript, dark mode, multilingual support.
