# AGENTS.md

Working guide for AI agents and new developers in this repository.
Tool-neutral — it applies to every agent. Claude Code specifics are in
[CLAUDE.md](CLAUDE.md).

---

## 1. What this project is

A backend API for administering a **lottery syndicate playing Lotto 6 aus 49**.
PHP 8.4, no framework, onion architecture with event sourcing and CQRS.

**The core domain idea** (in full in [USER_STORIES.md](USER_STORIES.md)):

- A **tipp year** (`TippYear`) is a freely defined period, not a calendar year.
- It falls into non-overlapping **bet periods** (`BetPeriod`). Their length is
  configuration, not an assumption in code — one period spanning the whole year is allowed.
- Each participant has **exactly one bet row per period** (`BetRow`), of six numbers.
- Once a month a shared **ticket** (`Ticket`) is submitted: a snapshot of all valid rows.
  It is handed in on one day for a **Laufzeit in weeks** and for Wednesday, Saturday or
  both (`DrawSchedule`) — the period it covers and the number of draws follow from that
  and are never typed in. Its cost is `rows × draws × price` plus a
  **Bearbeitungsentgelt** charged once for the Spielauftrag, at a rate the tipp year's
  price list sets by the ticket's length. It creates one **fee** (`Fee`) per participant.
- **Draws** (`Draw`) produce winnings for the ticket as a whole; they are collected over the
  year and distributed **evenly across all participants** at the end of it. Somebody who
  became inactive shares only in the draws of the tickets they were on, and open fees are
  taken off everybody's share (`PayoutShares`) and settled with it (`Fee::OFFSET`).

**Expansion stage: base, plus E1-01.** Participants only read, the administrator writes
everything — with one exception: **self-registration** (`POST /registrations`) creates a
`pending` participant for whoever is signed in, and the administrator approves it. The rest
of E1 (self-service) and E2 (sports betting) are specified but not implemented.

A participant therefore has three states — `pending`, `active`, `inactive` — and only an
`active` one may join a tipp year. Where a token carries no `participant_id` claim, the
kernel resolves the account through `participant.keycloak_subject`, which is what a
registration wrote there.

### Roles

| Role | Keycloak role | Access |
|---|---|---|
| Participant | `user` | Exclusively their own data, read only |
| Administrator / operator | `admin` | All write operations, the operations view |

---

## 2. Which documents are current

The project was moved from a sports-betting game to the lottery with commit `f1d0771`
("Refocus the project on the Lotto 6aus49 syndicate domain"). The documentation was caught
up on 2026-07-29.

| Document | State |
|---|---|
| [USER_STORIES.md](USER_STORIES.md) | ✅ **Current and authoritative.** The domain reference, including per-story status |
| [betting_game_api.yaml](betting_game_api.yaml) | ✅ **Current** (v2.6.0, "Lottery Syndicate API"). The authoritative API contract |
| [betting_game_er_extended.mermaid](betting_game_er_extended.mermaid) | ✅ Current |
| [database/schema.sql](database/schema.sql) | ✅ Current. The schema of a **fresh** installation |
| [database/migrations/](database/migrations/README.md) | ✅ Current. The same changes as steps, for a database that already has data — `bin/migrate` |
| [README.md](README.md) | ✅ Current. Overview, endpoints, installation |
| [ARCHITECTURE.md](ARCHITECTURE.md) | ✅ Current. Layers, class map, open points |
| [QUICKSTART.md](QUICKSTART.md) | ✅ Current. A tipp year played through, and since B-18/B-21 without reaching into the database |
| [KEYCLOAK.md](KEYCLOAK.md) | ✅ Current |
| [PSR.md](PSR.md) | ✅ Current. Mind the note before reading: implemented ≠ used |
| [DOCKER.md](DOCKER.md) | ✅ Current, domain-neutral |
| [.github/workflows/ci.yml](.github/workflows/ci.yml) | ✅ Current. Four jobs, see section 5 |
| [CHANGELOG.md](CHANGELOG.md) | ✅ Current |
| [FRONTEND.md](FRONTEND.md), [frontend/](frontend/) | ✅ Current. The Vue SPA has been moved onto the lotto endpoints (the view → endpoint table is in FRONTEND.md). Vitest + Playwright |
| [betting_game_api_e2_sports.yaml](betting_game_api_e2_sports.yaml), [database/schema-e2-sports.sql](database/schema-e2-sports.sql) | 📦 Deliberately kept for expansion stage E2, not implemented |

`DEMO.md` described a `demo/` directory that disappeared with the change of course, and was
deleted.

**Rule:** where things contradict, the code wins, then `USER_STORIES.md` and the OpenAPI
spec. Whoever touches a document also corrects what is out of date instead of perpetuating
it — and updates the numbers (files, tests, routes) instead of copying them over.

---

## 3. Architecture

### Layers (dependencies always point inwards)

```
Presentation   controllers, router, kernel, HTTP helpers
     ↓
Application    commands + handlers, queries + handlers, projection manager
     ↓
Domain         models (aggregates), value objects, events, repository interfaces
     ↑
Infrastructure implements the domain interfaces (PDO, event store, auth, cache)
```

`src/Domain/` has **no** outward dependency — no PDO, no HTTP, no PSR. The one library in
there is `ramsey/uuid`, which `DomainEvent` uses for event ids. Anyone writing a
`use BettingGame\Infrastructure\…` in there has broken the architecture.

### Request flow

```
public/index.php          globals → request object, build the container
  └─ Kernel::handle()     src/Presentation/Http/Kernel.php  ← the whole sequence is here
       ├─ Router          FastRoute, routing table in src/Presentation/Router/Router.php
       ├─ AuthMiddleware  except where 'public' => true. JWT verified against the realm's JWKS
       ├─ Authorization   where 'role' => 'admin'
       ├─ command_log     where 'command' => true (idempotency key, OPS-01/OPS-02)
       ├─ Controller      Input::* validates, command/query DTO, handler
       └─ ErrorMapper     domain exception → HTTP status
```

The `Kernel` is testable without a web server; `index.php` is only the bridge to the PHP
globals. New cross-cutting logic belongs in the kernel, not in `index.php` and not in
controllers.

### Route flags (`src/Presentation/Router/Router.php`)

| Flag | Effect |
|---|---|
| `'public' => true` | No authentication. **Only** `/health` |
| `'role' => 'admin'` | The kernel enforces the admin role before the controller |
| `'command' => true` | Runs under the command log and the idempotency key |
| (nothing) | Authenticated; the ownership check is the controller's job, through `Authorization::requireSelf()` — or, where the path names no participant, a check of its own. A tipp year's results are for those who played it: `TippYearRepository::hasPlayed()`, asked by the draws and by the payout share |

A route is **authenticated by default**. A forgotten flag does not accidentally make it
public. Constrain path parameters with `{id:\d+}` so that a mistyped URL gives a 404 instead
of a 400 from the depths of the handler.

### Event sourcing / CQRS — how it actually runs here

- **Write path:** the handler loads the aggregate → domain logic → the aggregate records
  events (the `RecordsEvents` trait) → the repository writes events **and** projection in
  **one** transaction (`EventSourcedRepository::transactionally()`) under optimistic locking.
  A handler that writes more than one thing wraps them in `Transaction::run()`; the
  repositories join it, and there is one commit per command.
- **Read path:** the query handler reads the projection tables directly. No events, no joins
  across the event store.
- **Two paths to the same tables:** repositories write projections *synchronously*
  (a load right afterwards has to see them). The projectors in
  `src/Infrastructure/Projection/` are the *second* path — they replay the event log
  (`POST /admin/projections/{name}/rebuild`).
  **Both paths have to produce the same rows.**
  [ProjectionRebuildTest](tests/Integration/Application/ProjectionRebuildTest.php) plays a
  whole tipp year through, rebuilds from the event store and compares all read-model
  tables row by row. Whoever changes a projection changes both sides.
- **Honest about asynchrony:** the API describes commands as asynchronous (`202`), the
  implementation writes synchronously. By the time the `202` arrives the command is already
  `completed`, and `projectionsUpToDate` is always `true`.
- **IDs:** `nextId()` is `MAX(id) + 1`. Under concurrency the unique key on the target table
  decides, not a check in code — the loser gets a `409` and retries.

### Error mapping (`src/Presentation/Http/ErrorMapper.php`)

Handlers throw domain exceptions and know nothing about HTTP. The single point of
translation:

| Exception | Status |
|---|---|
| `UnauthorizedAccessException` | 403 |
| `EntityNotFoundException` | 404 |
| `InvalidArgumentException`, `InvalidInputException` | 400 |
| `ConcurrencyException` | 409 |
| `BusinessRuleViolationException` (incl. `DuplicateEntryException`) | 409 |
| everything else | 500 (message only in debug mode) |

A rejected unique key is a business rule saying no — not a database error.
`EventSourcedRepository` therefore translates SQLSTATE 23000 into `DuplicateEntryException`.

---

## 4. Directory structure

```
src/                              one class per file
├── Domain/                       THE CORE — no outward dependencies
│   ├── Model/                    aggregates: TippYear, BetPeriod, BetRow, Ticket,
│   │                             Draw, Fee, Participant + the RecordsEvents trait
│   ├── ValueObject/              LottoNumbers, Superzahl, DateRange, EvenSplit, DrawSchedule,
│   │                             WinningClass, TippYearStatus, ParticipantStatus, DisplayName, …
│   ├── Event/                    DomainEvent + the concrete events
│   ├── Repository/               repository interfaces + RecordedEvent
│   ├── Service/                  WinningsDistribution (used by the handler AND the projector)
│   └── Exception/                the exception hierarchy under DomainException
├── Application/
│   ├── Command/                  commands + handlers, CommandResult, Transaction
│   ├── Query/                    queries + handlers, QueryResult
│   ├── Clock/                   Timetable: when the `clock` service has to look again
│   ├── Notification/             B-34: which mails are due, what they say, when they go out
│   ├── Import/                   what B-32 fetches, when, and the interface it comes through
│   └── Projection/               ProjectionManager, Projector, ProjectionStatus
├── Infrastructure/
│   ├── Auth/                     TokenVerifier, JwkSet, KeycloakKeys, AuthMiddleware
│   ├── Cache/                    FileCache, RedisCache (PSR-16)
│   ├── Config/                   Config (typed access to the config array)
│   ├── DI/                       Container (PHP-DI), PsrContainer (PSR-11)
│   ├── EventStore/               PdoEventStore
│   ├── Persistence/              Db + repositories, EventSourcedRepository as the base
│   ├── Projection/               the projectors, one per read model
│   ├── Lottery/                  LottoHessen, the source of B-32
│   ├── Mail/                     SmtpMailer (Symfony Mailer)
│   └── Logging/                  LoggerFactory (Monolog, PSR-3)
├── Presentation/
│   ├── Controller/               the controllers
│   ├── Http/                     Kernel, Request, JsonResponse, Input, Authorization,
│   │                             ErrorMapper
│   ├── Router/                   Router (FastRoute)
│   └── Console/                  ClockRun, TurnOfYearRun (B-20), DrawImportRun (B-32) — what no request brings
└── Support/                      Row (typed access to DB rows), SchemaOutOfDateException

bin/migrate                       applies database/migrations/ (part of a version switch)
bin/run-due                       what the `clock` service runs: both of these, when they are due
bin/turn-of-year                  B-20: ends an expired year, starts its successor
bin/import-draws                  B-32: fetches numbers and quotes, once per draw (off by default)
tests/Unit/                       without a database
tests/Integration/                needs MariaDB, otherwise skips itself
config/config.php                 all values from environment variables
database/schema.sql               all tables: read model, event sourcing, ops
database/migrations/              the same schema, as steps for a database that has data
docker/                           Dockerfile.php (FPM), Dockerfile.test (CLI+pcov), Caddyfile
keycloak/realm-export.json        realm, demo users, roles, the participant_id claim
```

---

## 5. Commands

**PHP does not have to be installed locally.** The normal case is Docker.
The `composer` and `make` targets below assume a local PHP and only work inside the
container or on a machine with PHP 8.4.

### Through Docker (the normal case here)

```bash
docker-compose up -d                              # the complete stack
docker-compose exec php composer install
docker-compose exec php vendor/bin/phpstan analyse
docker-compose exec php vendor/bin/phpcs --standard=PSR12 src tests public config
```

> **Do not test in the `php` container.** Its `DB_DATABASE` is `betting_game`, the
> development database — and the integration suite truncates **every** table before every
> test. `IntegrationTestCase` therefore refuses any database whose name does not end in
> `_test`, and skips itself with a note instead of deleting the dev data. Tests belong in
> the environment below.

For tests there is `docker-compose.test.yml`: a PHP 8.4 CLI image
(`docker/Dockerfile.test`, with `pdo_mysql` + `pcov`) against its own MariaDB, isolated from
the dev stack (`betting_game_test` on port 3307). `composer install` runs afresh on every
container start (see the comment in the Dockerfile) — which keeps the autoloader correct
even when `src/` has changed since the last run.

```bash
docker-compose -f docker-compose.test.yml up -d test-db
docker-compose -f docker-compose.test.yml run --rm test                                  # phpunit --testdox
docker-compose -f docker-compose.test.yml run --rm --no-deps test \
  vendor/bin/phpunit --no-coverage --testsuite Unit                                      # seconds, no database
docker-compose -f docker-compose.test.yml run --rm test vendor/bin/phpstan analyse
docker-compose -f docker-compose.test.yml down -v
```

Equivalently through `make test-db-start` / `test-docker` / `phpstan-docker` /
`test-db-stop`.

The unit suite takes seconds, the integration suite several minutes. Use the first while
working and run both before calling a change done.

### Continuous integration

[`.github/workflows/ci.yml`](.github/workflows/ci.yml) runs on `main`, `Refocus-project`
and every pull request — in four separate jobs, so that fast feedback does not wait on the
slowest one:

| Job | Scope | Needs |
|---|---|---|
| `static` | PHPStan level 10, PSR-12 | nothing |
| `php-tests` | PHPUnit including integration | MariaDB as a service (`betting_game_test`) |
| `frontend-unit` | ESLint, Vitest | Node 24 |
| `e2e` | Playwright | the **full** stack including the Keycloak realm import |

**`--fail-on-skipped` is the most important switch in there.** Without a reachable database
the integration tests skip themselves and still report green — in CI that would be a lie
about persistence. The job provides a database, so any skip is a failure.

### Makefile / Composer (with a local PHP)

| Command | Effect |
|---|---|
| `make test` | All tests; the integration tests skip themselves without a DB |
| `make test-unit` | Only `tests/Unit` |
| `make test-integration` | Only `tests/Integration` (needs `make test-db-start`) |
| `make test-db-start` / `test-db-stop` | MariaDB 11.4 on port 3307 with `betting_game_test` + schema |
| `make coverage` | HTML report into `coverage/` |
| `make phpstan` | Static analysis, **level 10**, target `src` |
| `make cs-check` / `cs-fix` | Check / fix PSR-12 |
| `make all-tests` (= `quality`) | PHPStan + CS + tests |
| `make start` / `stop` / `logs` | The Docker stack |

### Services in the stack

| Service | URL | Access |
|---|---|---|
| API (Caddy) | http://localhost:8080 | |
| Frontend (Vue SPA) | http://localhost:3000 | |
| PHPMyAdmin | http://localhost:8081 | root / secret |
| Mailpit | http://localhost:8025 | shows every mail the stack sends |
| Keycloak | http://localhost:8090 | admin / admin |
| MariaDB | localhost:3306 | root / secret, DB `betting_game` |

---

## 6. Conventions

### Code

- `declare(strict_types=1);` in **every** file under `src/` and `tests/`.
- **One class per file**, filename = class name, PSR-4 mapping 1:1 onto the namespace
  structure.
- `final` by default. Inheritance only with a reason (`EventSourcedRepository` is one of the
  few `abstract` bases).
- Value objects are **immutable** and validate in the constructor.
- Constructor property promotion, `match`, enum-like VOs — use the PHP 8.4 idioms.
- Do not read `$_ENV` directly: `config/config.php` goes through `getenv()`, because `$_ENV`
  is not populated in the official PHP images. Likewise no output before the response — a
  PHP warning sends the headers and turns every status code into 200.
- The namespace root stays `BettingGame\` (historically, despite the lotto domain).

### PHPStan level 10

`phpstan.neon` is set to level 10 with `treatPhpDocTypesAsCertain: false`. The code is
clean — **keep it that way**. In practice that means: `array<string, mixed>` from external
sources is checked explicitly (`is_int`, `is_string`, `assert(… instanceof …)`), never
blindly cast. That is what `Support\Row` (DB rows) and `Http\Input` (request bodies) are
for. No `@phpstan-ignore` without need.

### Comment style

The comments in this repo explain **why**, not what. Examples from the existing code:

> "The key is claimed *before* the command runs. Checking first and executing afterwards
> would leave a window in which two parallel retries both get through — exactly the double
> booking the key exists to prevent."

> "A route is authenticated unless it says otherwise. The other way round, a forgotten flag
> would silently make it public."

Write new comments in that form. Class docblocks name the story ID (`B-12`, `OPS-02`) the
class belongs to. No comments that restate the signature.

### Language

- **Everything that lands in the repository is written in English** — code, comments,
  docblocks, documentation and commit messages.
- **The one exception is user-facing text**: the frontend's, and that of the mails
  (`ComposeMail`). Labels, messages, status words
  and the `de-DE` date and currency formatting stay German, because that is the language of
  the syndicate using the application. The same goes for sample data that mirrors what an
  administrator would actually type (`"Tippjahr 2026"` in tests and examples) and for the
  German product name *Lotto 6 aus 49*. A test asserting on a visible label therefore
  contains German — that is the assertion, not prose.
- **Error messages are written in English and translated on the way out.** A rule throws its
  sentence in English, and that English is what the exception, the command log and the
  container log keep. `Presentation\Http\Translator` puts it into the caller's language at
  the very edge of the request, from the catalogue in `GermanMessages`; anything not in the
  catalogue goes out in English. So a **new error message needs a German entry** —
  `TranslatorTest` checks the mechanism, but nothing can check that a sentence somebody just
  wrote was added to the catalogue.
- Commit messages follow [Conventional Commits](https://www.conventionalcommits.org/)
  (`type(scope): subject`): `feat: verify the token signature`,
  `fix(auth): wire the base version up over HTTP`. The subject is imperative and fits on one
  line; a body below it says why, where the subject does not. The usual types here: `feat`,
  `fix`, `docs`, `refactor`, `test`, `chore`.

---

## 7. Tests

| Suite | Scope | Prerequisite |
|---|---|---|
| `tests/Unit` | Domain logic, value objects, auth/JWT, HTTP helpers | none |
| `tests/Integration` | Repositories, command flows, HTTP chain, projection rebuild | MariaDB |

- Integration tests **skip themselves** when no database is reachable
  (`IntegrationTestCase::setUpBeforeClass()`). The suite therefore stays green without a DB —
  *so "all tests green" without a running DB does not mean persistence was checked.*
- Repositories are **not** tested against a mocked PDO. They are almost entirely SQL (unique
  keys, joins, upserts); a mock would only confirm that we wrote the strings we wrote.
- `HttpTestCase` / `ApplicationTestCase` drive the full chain kernel → controller →
  handler → repository against the real database.
- `tests/Support/SigningKey.php` creates tokens for the auth tests — no real Keycloak needed.

### Fixing a bug: the test comes first

In this order, for the backend and the frontend alike:

1. **Write the test that reproduces the fault**, before touching the code that causes it.
2. **Run it and see it fail** — because of the fault, not because of a typo or a class that
   does not exist yet. A test nobody has seen red proves nothing about the bug.
3. **Write the fix.**
4. **Run the test again and see it pass**, then the whole suite.

Say in the report what the first run failed with. If a fault cannot be reproduced in a test,
say that instead of skipping the step.

---

## 8. Adding a new feature

### A new command (write operation)

1. **The domain first.** Enforce the rule in the aggregate under `src/Domain/Model/`, and
   record an event there through `recordEvent()`. A new event goes into `src/Domain/Event/`.
2. **Command + handler** in `src/Application/Command/`. The handler loads through repository
   interfaces, calls domain methods, and returns `CommandResult::accepted()`. It throws
   domain exceptions, never HTTP.
3. **Persistence:** the repository (extending `EventSourcedRepository`) writes events and
   projection inside `transactionally()`. Add an interface in `src/Domain/Repository/` where
   needed. **More than one write in the handler** — two aggregates, or an aggregate and the
   row matches — belongs inside `Transaction::run()`, otherwise each of them commits alone.
4. **Bring the projector along** in `src/Infrastructure/Projection/`, so that a rebuild
   produces the same rows. Register a new projector in the list in `Container.php`
   (`ProjectionManager`).
5. **Route** in `Router.php` with `'command' => true` and, where applicable,
   `'role' => 'admin'`.
6. **Controller method**: read the body through `Input::*`, return
   `JsonResponse::accepted(...)`. Identities (who recorded it, whose data) come **from the
   token**, never from the path or the body.
7. **DI:** register the handler and controller in `src/Infrastructure/DI/Container.php`
   (usually `\DI\autowire()`).
8. **Schema:** extend `database/schema.sql` and `betting_game_er_extended.mermaid` — and
   write the same change as a step in `database/migrations/` (see its
   [README](database/migrations/README.md)). `schema.sql` only ever reaches an empty data
   directory; without the migration the change never arrives in a database that is already
   running.
9. **Tests:** a unit test for the domain rule, an integration test for the flow, and the
   rebuild test has to cover the new table too.
10. **Docs:** extend `betting_game_api.yaml`, set the status in `USER_STORIES.md`.

### A new query (read operation)

Query DTO + handler in `src/Application/Query/`, a repository method on the projection
tables, a route without the `command` flag, a controller method with
`Authorization::requireSelf()` for participant data, the DI binding, tests, OpenAPI.

---

## 9. Pitfalls

### Who may see what

- **Do not forget `Authorization::requireSelf()`.** Identity comes from the token, never
  from `{participantId}` in the path — otherwise the rule checks itself (B-16).
  Deliberately strict enough that an admin does not get through here either: the admin has
  their own endpoints, otherwise the participant routes would be a second, quieter admin API.
- **"Signed in" is not "belongs to the syndicate".** The realm lets anybody create an
  account, so a route without a `participantId` in its path still has to say who may read it.
  `GET /tipp-years/{id}/draws` did not, and handed every member's name and numbers to any
  account. It asks for a membership in that year now; an admin passes.
- **Do not introduce a JWT shared secret.** Tokens are RS256 from Keycloak, verified against
  the JWKS endpoint. An application that additionally accepts HS256 can be attacked with the
  very key it publishes itself.
- **An unreachable Keycloak → 503, not 401.** A key problem is not an invalid token.

### Tipp years and participants

- **A new tipp year is `planned` and accepts no ticket.** It first has to go to `running`
  through `PUT /admin/tipp-years/{id}/status` (B-18). If you are wondering why a walkthrough
  fails at B-12: that is the reason, not a bug in the handler.
- **For a tipp year every status transition is allowed, backwards ones included.** That is
  deliberate: a year closed too early has to be reopenable, and that correction belongs in
  the event history rather than in a manual `UPDATE`. The one rule that remains spans
  aggregates and therefore does not live in the model: **at most one year is `running`.**
  `ChangeTippYearStatusHandler` checks it for the error message, but the decision is made by
  the unique key on `tipp_year.running_marker` — a generated column that is `NULL` outside
  `running`, because equal `NULL`s do not collide in a unique key.
- **There are two ways to become a `Participant`, and they differ.** `POST /admin/participants`
  (B-21) creates one that is `active` at once and linked to no account. `POST /registrations`
  (E1-01) creates a `pending` one linked to the account that asked, for the administrator to
  approve.

### Tickets and draws

- **Which ticket plays in a draw is one rule with three readers** — the write path, the
  query behind B-05 and the `DrawProjector`. It lives in `TicketRepository`: `playsOn()`
  says which tickets take part (period *and* draw day), `COVERING_TICKET_ORDER` which of
  several wins. Never write the condition out again.
- **...and `Ticket::plays()` says it a third time**, for a ticket whose correction is not saved
  yet (B-31). `TicketCorrectionTest` compares the two day by day; change one, change both.
- **Imported quotes are not winnings** (B-32). `draw_quote` only fills the form in; money counts
  once an administrator has booked it through B-09. The table stands in no event and belongs to no
  projector, so nothing may be computed from it.

### Fees and the distribution

- **Money is split with `EvenSplit`, never with `round($total / $n)`.** Since the
  Bearbeitungsentgelt is charged once per ticket rather than per row, a ticket's total is
  generally not a multiple of the row count — 33.40 across three is 11.1333… Rounding each
  share separately under-bills by a cent on every ticket. `EvenSplit` divides in whole cents
  and puts the remainder on the first share; B-09, B-12 and B-13 all use it.
- **`payment_status` alone does not say what a fee still asks for.** A corrected ticket can make
  it dearer or cheaper after it was paid. `FeeBalance` works out open and credited, `Fee` keeps
  `paid_amount` — do not sum `amount` over the open fees.
- **"Distributed" is a payout, not a status.** B-18 can set the status back or set it
  without anything having been distributed. Whoever needs to know whether money was shared
  out asks `findPayout()`. From then on the year's winnings change only through
  `CorrectPayoutHandler` (B-29), together with the shares — and so does a fee that had been
  paid but not booked.
- **`offset` is settled, and still outstanding for the shares.** `payoutMembers()` counts it
  like an open fee, because it came off the share for exactly that. Counting only `open` would
  have every correction pay the fee out again.

### Events, projections and rebuilds

- **Adding a field to an event is a schema change to an immutable log.** Events already
  written carry no such key, so the projector and `PdoEventStore`'s deserialiser have to read
  it with `Row::nullableFloat(...) ?? 0.0`. Demanding it breaks the next rebuild, and a
  rebuild is the worst moment to find out. Never insert a parameter *before* the
  `$eventId`/`$occurredAt` tail either — the deserialiser passes those positionally, and
  PHPStan is what catches it.
- **A new repository has to name its projection.** `EventSourcedRepository` is abstract on
  `projectionName()`, and the write path records that position as it commits. Return the
  matching projector's `NAME` constant rather than a string, so the two cannot drift.
- **`ticket_row_match` appears in no event.** The projector recomputes the rows through the
  domain service `WinningsDistribution` — the same one the handler uses. That is exactly why
  it was extracted; do not duplicate the logic.
- **A rebuild reaches downwards.** Read models hang together through `ON DELETE CASCADE`
  (emptying `participant` empties `membership`, `bet_row`, `fee`). A rebuild rebuilds the
  dependent projections along with it.
- **Rows written by hand cannot survive a rebuild.**
  [`seed-demo-participants.sql`](database/seed-demo-participants.sql) inserts participants 1
  and 2 directly, because their IDs have to match the realm's `participant_id` claims. Those
  rows stand in no event, so rebuilding `participant_read_model` drops them — and then
  `membership` events referring to them fail on the foreign key, which takes the whole
  rebuild down with them. On a database seeded that way, rebuild from
  `tipp_year_read_model` instead and leave the participants alone.
- **An e-mail address belongs into no event, log or command answer** (B-33). All three are kept,
  and an address has to be erasable. It lives in `participant_contact` alone, which has no foreign
  key to `participant` because a rebuild would then delete the addresses.
- **A handler sends no mail, it leaves a note in the `NotificationQueue`** (B-34), inside its
  transaction. A mail sent from there announces what a rollback may undo a moment later, and lets
  the caller wait for a mail server.
- **A rebuild is not a command.** `POST /admin/projections/{name}/rebuild` is deliberately
  *not* marked `'command' => true` — it changes no domain state and does not belong in the
  command history.

### Input, wiring and output

- **Dates come in through `Input::date()`**, never through `Input::string()`. The handlers hand
  the text to `DateTimeImmutable`, which throws on nonsense — a `500` for a typo — and turns 30
  February into 2 March without a word.
- **Required, not defaulted, where the container has to fill it in.** PHP-DI passes over an
  optional constructor parameter. `PdoEventStore` would then have asked a `CommandContext` of its
  own while the Kernel filled another, and every test with hand-made wiring would have been green.
- **A container definition may not capture the outer scope.** `APP_ENV=production` makes
  PHP-DI compile the container, and it cannot compile a closure that imports a variable —
  the whole bootstrap dies with *"Cannot compile closures which import variables using the
  `use` keyword"*. **Arrow functions capture implicitly**, so `fn () => new X($settings)`
  fails exactly the same way while surviving any search for `use (`. Resolve what you need
  from the container instead: `static function (PsrContainerInterface $c) { $settings =
  $c->get(Config::class); … }`. Nothing in the development stack notices, because
  compilation is off there.
- **The interface answers two questions; the log carries the rest.** Did it work, and if
  not what can the reader do about it. Command ids, the rule a rejection tripped, HTTP
  status codes and how something is computed belong in the container's output, which is
  where the `Kernel` puts them. The test for a sentence on screen: does it change what the
  reader *does*? Browser-side diagnostics go to the console — nothing in the SPA can reach
  the container log without an endpoint that would have to work before login.

### The running stack

- **The `clock` container works on the development database too.** A running tipp year whose
  end lies in the past is `closed` the next night, and whenever that container starts (B-20).
  Whoever sets one up by hand to try something out has to expect that; `docker-compose stop
  clock` keeps it as it is.
- **Something new that is due at a time belongs into `ClockRun`, and its moment into
  `Timetable`.** The container sleeps until the next appointment it knows of. Work without one
  is done with the next that happens to come, up to a day late.
- **Volumes survive every schema and realm change.** `database/schema.sql` is read only into an
  empty data directory, `keycloak/realm-export.json` only while the realm does not exist yet.
  After `restart`, `up -d` or `down` without `-v`, a change to either has no effect, and the
  stack starts without complaint. For the schema the answer is `bin/migrate`, which the
  container's entrypoint also runs at every start
  ([database/migrations/README.md](database/migrations/README.md)); for the realm it is a
  re-import ([KEYCLOAK.md](KEYCLOAK.md#changes-to-the-export-only-take-effect-after-a-re-import)).
  Never reload `schema.sql` for an upgrade: it **discards all data**. When that is the right
  thing to do is in [DOCKER.md](DOCKER.md#schema-changes).
- **Do not touch:** `vendor/`, `coverage/`, `.phpunit.cache/`, `var/` — generated.

---

## 10. Operations

| Story | Endpoint |
|---|---|
| OPS-01 processing state of a command | `GET /commands/{commandId}` |
| OPS-02 repeatability | The `Idempotency-Key` header on all command routes |
| OPS-03 event history of an aggregate | `GET /admin/audit/{type}/{id}` |
| OPS-04 monitor / rebuild projections | `GET /admin/projections`, `POST /admin/projections/{name}/rebuild` |

A retry with a known `Idempotency-Key` returns the stored response with its original status
code and the header `Idempotent-Replay: true`.
`GET /commands/{commandId}` is not admin-protected: whoever issued the command may look, and
nobody can guess the UUID.
