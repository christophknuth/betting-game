# Changelog

A chronicle of the larger rebuilds, newest first. The current state is in
[README.md](README.md) and [ARCHITECTURE.md](ARCHITECTURE.md) – this document only records
what was changed when, and why.

---

## The production stack brings no Keycloak (2026-12-27)

`docker-compose.prod.yml` came with a Keycloak and fetched the signing keys from that one alone, so a
server of one's own could not be used. Both services are gone. `PUBLIC_KEYCLOAK_URL` names the
server, and `KEYCLOAK_URL` another way to it where the container needs one.

Whoever did run the bundled one: its data is still in the volume
`betting-game-prod_keycloak_db_data`, and nothing here deletes it. The development stack keeps its
Keycloak.

---

## Keycloak confirms addresses, and self-registration works (2026-12-27)

The realm verifies the address of a new account by mail, in German, and a registration then brings it
along (B-33). An existing realm has to be changed by hand or imported again:
[KEYCLOAK.md](KEYCLOAK.md#a-realm-that-sends-mails).

Trying it out with a real account brought up two faults. The client lacked the scope `basic`, so no
token carried `sub`, and nobody could register as a participant (E1-01). And Keycloak in
`docker-compose.prod.yml` refused to start, because of `--optimized`.

---

## The application sends mails (2026-12-26)

**B-34.** The administrators hear of a registration, a participant of its approval and of each new
fee. A handler only leaves a note, in its own transaction. The mail goes out once the request has
been answered, and what fails is tried again with the next mail or by the clock, five times in all.

It is switched off until `MAIL_ENABLED=true`; [DOCKER.md](DOCKER.md#mails) lists the settings. The
development stack has it on and catches every mail in the new `mailpit` service. New dependency:
`symfony/mailer`. Migration `0012` adds `notification`.

---

## Participants have an e-mail address (2026-12-26)

**B-33, `PUT /admin/participants/{id}/email`.** The first half of notifications by mail: somewhere to
send them. A registration brings the account's address along if Keycloak has verified it, and an
administrator enters, changes and removes addresses in the roster. Nothing is sent yet.

The address stands in no event and no log, because it has to be gone once somebody asks for that.
Migration `0011` adds `participant_contact`.

---

## One clock instead of two loops (2026-12-26)

`scheduler` asked every hour whether a tipp year was over, `importer` every minute whether it was
half past eight: some 10,000 runs a week for the eleven that can matter. One container, `clock`, does
both now. `bin/run-due` does what is due, and `Timetable` says how long to sleep until the next
appointment. The rules of B-20 and B-32 are the same, and both scripts can still be run by hand.

Two things are different. The year ends at midnight in Germany and no longer at midnight UTC, an hour
or two later. And a successor whose bet periods were missing starts the night after they were added
instead of within the hour; an administrator can start it at once (B-18).

**On a running stack** the two old containers have to go: `docker-compose up -d --remove-orphans`.

---

## Draws are fetched from Lotto Hessen (2026-12-24)

**B-32, `bin/import-draws`.** An `importer` container asks Lotto Hessen for the numbers at 20:30 on
the day of a draw and for the quotes at noon the day after, once each. The numbers are recorded as
if the administrator had entered them, signed `system:draw-import`. The quotes are only stored:
they appear filled in at the draw, and count once an administrator has confirmed them.

It is switched off until `LOTTERY_IMPORT=true`, because it is not settled whether the interface may
be used. Migration `0010` adds `draw_import` and `draw_quote`.

---

## Files nothing used any more (2026-12-23)

Twelve files are gone. The value objects `Email` and `ParticipantId` were used by nothing but
their own tests. `file-structure.txt` listed the classes of the sports-betting game, and
`docker/architecture.mermaid` showed a stack without Keycloak and the frontend. The Apache and
Nginx examples, `public/.htaccess` among them, belonged to servers this project does not run on.

The fallback configurations for Caddy and PHP-FPM went together with `fix-caddy.sh`,
`fix-php-fpm.sh` and their make targets. On certain errors in the log the scripts replaced the
real configuration with the minimal one. What to check by hand is still in
[DOCKER.md](DOCKER.md).

The artefacts of expansion stage E2 stay.

---

## A ticket can be read and corrected (2026-12-23)

A ticket was final the moment it was handed in. A Superzahl left out could not be added, and
nobody but the administrator could have noticed: the rows appeared to the participants with the
first draw, when it was too late.

**B-30, `GET /tipp-years/{id}/tickets`.** Members see every ticket of their year with all rows, the
Losnummer and the Superzahl from the day it is handed in.

**B-31, `PUT /admin/tickets/{id}`.** Everything on a ticket can be corrected until the year is
distributed. The hits are worked out again. Another Laufzeit changes the fees: who has paid owes
the difference, and what was paid too much is credited with the distribution. Winnings already
booked stay, and the answer names the draws to look at again. Migration `0009` adds
`fee.paid_amount` and `payout_share.credited_fees`; fees already paid get their amount there.

**B-06** shows who has a row for a period before one is entered,
`GET /admin/bet-periods/{id}/bet-rows`. It used to take a `409` to find out.

---

## A payout share is for those who played the year (2026-12-22)

`GET /participants/{id}/payout-share` checked whose share was asked for and not which year. An
account that had merely registered could read what the syndicate had won in any of its years, and
how many play. It is `403` now for a year one never played, existing or not, as it already was for
the draws; both ask `TippYearRepository::hasPlayed()`. Without a year in the request, somebody who
does not play the current one is told so with a `404`, which the page shows as an answer rather
than as a failure.

---

## "There are none yet" only where there are none (2026-12-22)

The wizard for a new tipp year reported a list of participants that had failed to load as "there
are no participants yet", and did so while it was still loading as well. It says what happened
now and offers to load the list again, without losing the year that has just been created.

---

## The turn of the year makes itself (2026-12-22)

B-19 and B-20, the last two stories of the base version. An administrator settles which planned
year follows the running one; once that one's last day is over, `bin/turn-of-year` closes it and
starts the successor. A `scheduler` container runs it every hour (migration `0008`).

It closes and starts, nothing else: the distribution stays a decision somebody makes. A successor
without bet periods waits until it has some, a year without a successor is closed and followed by
nothing. Both halves are one transaction, and of several runs at once the database lets one
through. The history names `system:turn-of-year` where an administrator's name would be.

The form for a new year now suggests the next one from December to November, the syndicate's year,
and gives a hint where another beginning is chosen.

**The production image could not run it at first**: APCu is off on the command line, and PHP-DI's
definition cache refuses to work without it. `apc.enable_cli` is on there now.

### Two faults found on the way

**The login code stayed in the address bar.** Keycloak's answer was cleared from the fragment and
written back by the router, which had read the address before. After every login — and one E2E
test failed now and then, because it only passed in the moment between the two.

**Two requests at once could spoil an answer.** Both found the same expired cache file and
deleted it; the second got a PHP warning, which in development ended up in front of its JSON, and
a list came up empty. A file could also be read half written. `FileCache` moves it into place now.

---

## A distribution ends every open payment (2026-12-22)

A fee taken off a share stayed `open`. The list went on asking for it, and whoever paid would
have needed a correction to get the money back. Taken off is as good as paid: every open fee of
the year becomes `offset` in the transaction that books the shares, also where the share was too
small to cover it (migration `0007`). It takes no payment after that.

That closed the way in which a forgotten booking used to be put right — book the payment, then
correct the distribution. The correction (B-29) takes it along instead: the fee and the day, which
cannot lie after the distribution.

---

## What a request says is taken at its word, or refused (2026-12-22)

The smaller findings of the review. In each of them the API accepted something and did not do it.

**An idempotency key belongs to one request of one account.** It was honoured for whatever came
with it: a registration sent with a key that had submitted a ticket was answered `202` with the
ticket, and nobody was registered. The log keeps a hash of account, method, path and body, and
answers `409` to a key that comes with anything else (migration `0006`).

**Every event names the command behind it and who issued it.** `causation_id` had a column, a
constructor parameter and a place in the audit trail, and was never filled. The Kernel announces
the command in a `CommandContext`, the event store reads it there.

**`joinedAt` is recorded** instead of replaced by the current time, and refused after the end of
the tipp year.

**The Superzahl cannot contradict the Losnummer** whose last digit it is. Left out, it is filled
in. Only for a Losnummer proper, seven digits — the field takes any reference.

**A date has to be one.** Trying `joinedAt` out turned this up: an unreadable date was a `500`,
and 30 February was accepted and stored as 2 March, for tipp years, periods, tickets and draws
alike. `Input::date()` answers `400` to both.

The API description was missing `PUT /admin/draws/{drawId}` (B-28).

---

## A distribution waits for the last draw, and takes off what is owed (2026-12-22)

**Not before every draw is in.** A year could be distributed with draws still open, or in the
middle of it. It takes the last Wednesday or Saturday of the year now, and recorded winnings for
every draw its tickets played in. The query walks the calendar instead of the draws that were
entered: the one nobody entered is the one worth finding.

**Open fees come off the share**, for active and inactive members alike and never below zero.
That replaces the rule from the entry below, under which somebody inactive lost their part in a
draw whose fee was open. Taking off the fee as well would have made them pay for the same ticket
twice, so what counts now is having been on it. `payout_share` keeps what was won and what was
owed next to what is paid out (migration `0005`); events from before carry only the amount, and
then all of it was paid out.

**It is said beforehand.** `GET /admin/tipp-years/{id}/payout` shows the administrator who has
not paid everything and gets less for it, before the button is pressed, and what the year is
waiting for. The participant reads the same in B-04.

The `note` of a distribution was accepted and dropped. It is recorded.

---

## A distribution can be corrected, and only corrected (2026-12-22)

**B-29, `PUT /admin/tipp-years/{id}/payout`.** A mistake in the yearly distribution is put
right with a reason: with the winnings of the draws that were wrong, or with none, where only
what the shares rest on has changed. The shares are computed again from scratch. The event
carries total and shares before and after, so the history answers "what was changed, and why"
in one place.

Three ways around it are closed. Set back to `closed`, a year could be distributed a second
time, and the second one replaced the first. Winnings of a distributed year could be changed on
their own — 100.00 became 900.00, and the participant went on seeing a share of 50.00
underneath. And where that had happened, B-04 showed today's sum of the draws above a share cut
from another one; it shows what was distributed now. All three ask for the **payout** rather
than for the status, because the status can be set back.

**Somebody who left shares only in the draws they paid for.** Until now an inactive member got
the same as everybody else. `PayoutShares` splits each ticket's winnings among those entitled
to it: whoever still plays, and of the others those whose fee for that ticket is paid or
waived. Where everybody still plays the result is the even split it always was, to the cent.
The interim figure in B-04 follows the same rule.

**A log with two distributions of one year broke the rebuild.** The projector wrote the payout
with a plain `INSERT`. It is an upsert now, as on the write path — a correction needs that, and
so does every database in which the second distribution already happened.

The E2E specs for the bet row failed on every second run against the same stack: they asked
which year *this* run had seeded, while the rows of the first one still applied.

---

## A ticket plays the draw days it was handed in for (2026-12-22)

The draw days decided what a ticket cost, and after that nothing asked for them again. Which
ticket a draw belonged to was a question of the period alone, so a slip for Wednesdays was
evaluated on Saturdays and had their winnings booked to it. With one slip per draw day it was
worse: the one handed in last took the other one's draws.

`TicketRepository::playsOn()` is the condition now, next to `COVERING_TICKET_ORDER` and for
the same three readers — the write path, the query behind B-05 and the projector. Tickets from
before the Laufzeit was recorded carry no draw days and go on playing their whole period.

**A draw has to fall on a Wednesday or a Saturday**, when it is recorded and when it is
corrected. One already stored under another day still loads, so that it can be put right.

**Recorded winnings are shown with the ticket they were booked to.** The list worked the
ticket out afresh even then, and a slip entered afterwards ended up under the amount another
one had won.

What is already in a database: winnings stay booked where they were until they are recorded
again. Draws without winnings keep the hits of the wrong ticket until the projection is
rebuilt — `POST /admin/projections/draw_read_model/rebuild` works them out by the new rule.

The E2E seed recorded its draw on 7 January of whichever year was free. That is a Wednesday in
2026 and a Thursday in 2027, so it takes the first Wednesday now.

---

## A ticket stays inside its year, and carries only who still plays (2026-12-22)

Two rules the stories had left open, decided by the syndicate.

**A ticket has to lie entirely inside its tipp year.** Only its first day was ever checked,
and that indirectly, through the bet period covering it. Four weeks handed in on 21 December
ran into January: billed in full, while a draw of 2 January was refused by the old year and
found no covering ticket in the new one. `Ticket::submit()` takes the year's range now, the
way `BetPeriod::create()` always has, and the form says so before the ticket is sent. No draw
is lost by it — the last week of a year that ends on the 31st starts on the 25th.

**An inactive participant is on no new ticket.** `findRowsForTicket()` asked for an active
membership, and deactivating somebody (B-25) deliberately leaves that alone — so a person
marked as no longer playing went on being printed on every ticket and billed for it. It asks
for the participant's own status as well. Tickets already handed in are snapshots and stay as
they are, and the yearly distribution still counts members.

Tickets booked before this that run past their year are not touched: the rule applies when a
ticket is handed in, not when one is read or replayed.

---

## One commit per command, and draws for members only (2026-12-21)

A review of the backend against the user stories, with every suspicion tried out against a
real database, found two faults that 559 green tests had not.

**Any account could read the syndicate's draws.** `GET /tipp-years/{id}/draws` checked that
somebody was signed in and nothing else, with a comment saying there was nothing personal in
the answer. That was true when it was written. B-24 then put every row into it with the name
of whoever plays it, and E1-01 opened the realm to self-registration — so anybody who created
an account could read all of it. It asks for a membership in that year now, and answers `403`
before it looks the year up. An ended membership still counts, a pending registration does
not, and the administrator passes because their own draws view reads the same endpoint.

**A ticket could be handed in with half its fees.** Every repository committed its own
aggregate, so submitting a ticket was one transaction for the ticket and one more per fee. A
failure in between left a ticket of 19.20 with 9.60 billed; handing it in again was refused
with `409`, its period being taken, and nothing could add the missing fee. Recording a draw,
correcting one and booking its winnings were built the same way, with the evaluation of the
rows as the part that could go missing.

`Transaction::run()` now encloses everything such a command writes. It is an interface of the
application layer, implemented by `PdoTransaction`, and the repositories needed no change:
they only ever commit a transaction they opened themselves. It sits in the handlers rather
than in the `Kernel`, because which writes belong together is a property of the use case and
has to hold for a caller that does not arrive over HTTP — B-20 will be one.

`AtomicCommandTest` breaks each of the four commands at its last write and compares every
table with the state before; `DrawAccessTest` asks as everybody who should and should not get
an answer. Both were run against the code with the fix taken out, and fail there.

---

## Four things a full verification run found (2026-08-27)

Every suite was run to establish the current figures: PHPUnit against a real MariaDB with
`--fail-on-skipped`, PHPStan level 10, PSR-12, ESLint, Vitest. The checks themselves came
back clean — **559 tests, 2146 assertions, PHPStan and phpcs with nothing to say.** What the
run turned up was four things beside the pass or fail, and **three of them were warnings that
had been printing all along**. None was a red test, which is exactly why they had survived.

**The test count was wrong in four places.** `AGENTS.md`, `README.md` and `USER_STORIES.md`
(twice) all said 456 test methods — the figure from a count in early August. It is 529 now,
and PHPUnit reports **559 tests**, because a data provider counts each of its data sets
separately. Both numbers are right and they are not interchangeable, so the documentation now
carries both and says which is which; a reader who finds two numbers and no explanation
assumes one of them is stale. `CLAUDE.md` said 173 integration tests skip themselves in the
`php` container, which was true when the guard was built; it is 258, and rather than leave
another number to rot, the file now names the command that reads it off — pointing the suite
at a database the guard refuses and letting it report how many it turned away.

**Vue Router 5 no longer wants `next()`.** The navigation guard called it, so every guarded
navigation printed `VUE_ROUTER_R0025`, and the Vitest output carried a screenful of them. The
decision is returned now — `return false`, `return HOME`, `return true`. That also removes
the one failure the callback form allows and the return form does not: a branch that forgets
to call `next` hangs the navigation, while a branch that returns nothing means "carry on".
The guard's tests did not change, and that is the point — they drive the real router and
assert where it ends up, not how the guard was told.

**A test mounted a component without the router it uses.** `ParticipantLayout` calls
`useRouter()` for its logout, and the spec stubbed `<router-link>` but provided no router, so
Vue warned `injection "Symbol(router)" not found` on every mount and `router` was `undefined`.
The tests passed regardless, because not one of them clicked the button that would have
thrown. The router is supplied now, and the logout is asserted: it has to name `/login`,
because every other route hands an anonymous visitor back to Keycloak (B-15) and staying put
would make **Abmelden** look like it had done nothing. 175 frontend tests now, up from 174 —
the extra one is the behaviour that was silently unreachable.

**One data provider was still a doc-comment.** `TippYearTest` declared `@dataProvider`, which
PHPUnit 11 deprecates; the other two provider sites already used `#[DataProvider]`. That was
the single `PHPUnit Deprecations: 1` on every run. It is an attribute now, and the run is
quiet.

The common thread is worth keeping: a warning that appears on every run stops being read, and
then it is indistinguishable from no warning at all. That is the same failure OPS-04 was
about, one layer down — see *OPS-04 reported a backlog that was not there*.

Verified: PHPStan level 10 clean, phpcs clean, PHPUnit 559 tests / 2146 assertions with
`--fail-on-skipped` against a real database and no deprecations, ESLint clean, Vitest 175/175
with no warnings left in the output. Playwright was **not** run — it needs the full stack
including the Keycloak import, and nothing here touches a path it covers that the other suites
do not.

---

## The container migrates itself (2026-08-03)

Applying migrations was a step someone had to remember. Forgetting it is what produced
"Unknown column 't.duration_weeks'" on a participant's screen in the first place, and the
mechanism built afterwards did nothing about the remembering.

**Not as a Composer hook**, which was the obvious idea. `composer install` runs here while
the *image is being built* ([docker/Dockerfile.php](docker/Dockerfile.php), and the `vendor`
stage of the production [Dockerfile](Dockerfile)) — there is no database to reach at that
point, and a `post-install-cmd` that exits non-zero breaks the build. Keeping it out of the
build with `--no-scripts` would leave it firing only on a developer's machine, which is the
one place nobody needs it. It would also turn `composer install` into a command that writes
to a database, which nobody expects of it.

The entrypoint is the right moment: **once per container start, before the server forks.**
The four PHP-FPM workers that must never each start their own `ALTER` do not exist yet. Two
*containers* starting together still could, so `Migrator::migrate()` now takes a named lock
on the database — the second waits for the first and then finds nothing pending. Waiting
rather than refusing, because a second container is a normal deployment and not a fault.

A failure takes the container down. An application whose schema is older than its code
answers `500` on exactly the pages the new release was about, and it does so at a moment
nobody is watching; refusing to start says the same thing while somebody still is.
`MIGRATE_ON_START=0` hands the job back to a deployment script.

Two things the production image was missing for this: `bin/` and `database/migrations/`
were never copied in. It would have started against whatever schema the database happened
to have — which is the fault this whole mechanism exists for.

`bin/migrate --wait=SECONDS` is new and only the entrypoint uses it: development has no
health condition on the database, so the container starts while MariaDB is still reading
`schema.sql`. By hand an unreachable database is an answer, not something to sit through.

And the small half of the same question: `composer migrate` and `composer migrate-status`
now exist beside `composer test` — an alias, not a hook, so nothing runs by surprise.

---

## A corrected winning was a second draw (2026-08-03, B-09)

Recording the winnings of a draw again is meant to correct them — and against the same
Spielauftrag it did. But the covering ticket is worked out afresh on every recording, and
where two of them overlap, a slip handed in between the two entries takes the Wednesday
over. The correction then landed on a key nothing occupied: `ticket_draw_result` was unique
on **(ticket_id, draw_id)**, so it inserted rather than replaced.

The draw then had two results. The read path joins them onto the draw, so it appeared
**twice** in the list, and the year's total summed both amounts — 19,80 € that had been
corrected away plus the 14,50 € that replaced it, money nobody ever won.

A draw is played by exactly one ticket, so it has exactly one result. The unique key is on
`draw_id` alone now, and both write paths upsert against it — including `ticket_id`, which
is the whole point: the correction is allowed to name another slip than the entry before it.
The projector was writing a plain `INSERT`, which made the same two rows again on a rebuild
and would have died on the key outright once both events named the same ticket.

The rows have to follow. Recording the winnings again re-evaluates against the ticket that
plays now, and the rows of the one it left were staying behind as results of a draw they
never took part in — `bestMatchOf` and the class summary read the matches by draw, without
asking whose they are. Both paths drop them first, the way B-28 already does for a corrected
draw.

`0004_one_result_per_draw.sql` keeps the newest result per draw, drops the orphaned row
evaluations and moves the key. What it cannot repair is a draw whose winnings are not
recorded yet — there is no result to compare its rows against; rebuilding the
`draw_read_model` projection is what puts those right.

---

## No page between the visitor and the login (2026-08-03, B-15)

The login screen told the syndicate about PKCE, about where the token is kept, listed three
demo accounts with their passwords and linked into the Keycloak admin console. None of that
is a member's business, and the passwords were an invitation.

Underneath it sat a second question: why a page at all? It carried one button and nothing
else to decide. **Embedding Keycloak's form to save the click is not available** — Keycloak
sends `X-Frame-Options: SAMEORIGIN` and `frame-ancestors 'self'` with the login page, so
the browser refuses the frame, and that refusal is what stops another page from laying an
invisible overlay over the password field. Widening it would also hand the session cookie
to third-party cookie blocking, which is how SSO dies quietly.

So the detour is made invisible rather than shortened: an anonymous visitor is handed to
Keycloak by the navigation guard itself, with the requested route as the redirect URI — the
same mechanism that keeps a deep link alive across the login. The guard **aborts** its
navigation instead of routing somewhere; the browser is leaving the document, and entering
the route first would flash a view the visitor is not allowed to see.

`/login` stays, as the place a logout lands, and `logout()` now names it explicitly. Without
that it returned to the page one was standing on — which every other route answers by
sending the browser back to Keycloak, making **Abmelden** look like it had done nothing.
What is left on the page is a heading, a sentence and one button.

---

## A draw can be corrected (2026-08-03, B-28)

Six numbers, typed by hand, and no way back. A transposed digit stayed in the books
forever: the draw could not be changed and could not be removed, and the rows evaluated
against it carried the wrong hits from then on.

`PUT /admin/draws/{drawId}` corrects it — **as long as nothing is booked against it**. Once
the winnings are recorded the draw is not a set of numbers any more but the basis of the
year's total, and changing the numbers underneath that would rewrite what everybody has
already seen; `evaluated` therefore refuses, and the way back is to record the winnings
again. That is a decision with a figure attached rather than a typo.

All three fields are required. A correction states what is right, not what changed —
otherwise an absent Superzahl would mean both "unchanged" and "there is none", and no
reader could tell which. **The date is correctable too**, and that is the point of
including it: the date decides which ticket played, so a draw entered under the wrong day
belongs to the wrong slip entirely. It has to stay inside the tipp year, and `uk_draw_date`
refuses a day that already carries one.

Afterwards the rows are evaluated again, through the very same step B-08 uses — extracted
as `EvaluateDrawRows`, because two implementations of "which rows, against which Superzahl"
drift into two different sets of winning classes. The old matches are **deleted** first
rather than overwritten: a corrected date can move the draw onto another ticket, and the
rows of the one it left would otherwise stay behind as results of a draw they never played.

`DrawCorrected` carries the previous date, numbers and Superzahl as well. A correction is
the one event whose interest lies in the difference — "the 41 should have been a 14" is the
fact, and an event carrying only the new numbers would leave the audit trail to reconstruct
it from the event before.

In the interface every draw that is not evaluated has **Ändern** beside its badge, opening
the same three fields it was entered with (`DrawFields`, now shared by both forms).

---

## A draw that won nothing can be closed (2026-08-03, B-27)

Where no row of the ticket reached a winning class, the entry form stayed on screen with
the class-by-class option greyed out and an empty amount field waiting — which reads as
something somebody forgot to fill in, while the only figure such a draw can possibly have
is zero. The draw itself then stayed `gezogen` forever, because reaching `ausgewertet`
meant typing that zero into a field that looked like a mistake.

The fields are gone in that case. What is left is the one decision there is: **Ohne Gewinn
abschließen**, a button where the form used to be. It sends the same command as any other
statement, with a total of `0,00 €` — "nothing won" is a figure read off a statement like
any other, and a status change with no amount behind it would be a decision without its
reason. Once the draw is evaluated the button gives way to a sentence saying so.

A draw that no ticket covers gets neither: the winnings belong to the slip, not to the
draw, so there is nothing to close until one exists.

---

## Which slip took part in a draw (2026-08-03, B-26)

A draw showed six numbers, a Superzahl and the rows of a ticket — but not **which** ticket,
and not the Superzahl that ticket carries. Both matter, and for different reasons.

The Superzahl on the slip is the last digit of its Losnummer, it applies to every row, and
it is what decides the classes "+ Superzahl". Beside the drawn Superzahl on the same card,
that is one word for two different things; the views now say which is which, and where a
ticket has none, that no row of it can reach one of those classes.

The Losnummer is the answer to a question the reader could not otherwise ask: periods
overlap, the API picks the ticket handed in last, and naming that ticket by the number
printed on it is what lets somebody check the evaluation against the slip in their hand.

---

## One answer to which ticket played (2026-08-03)

Ticket periods overlap more easily than they used to. `uk_year_period` only keeps two
tickets from *starting* on the same day, and since the Laufzeit is chosen in weeks, a
four-week Spielauftrag and a shorter one handed in after it cover the same Wednesday. Three
pieces of code then have to agree on which of them played that Wednesday — and they did not:

| | Rule |
|---|---|
| `TicketRepository::findCovering()` (write path) | **no `ORDER BY` at all** |
| `DrawRepository::findWithWinnings()` (B-05/B-24) | newest period |
| `DrawProjector` (rebuild) | newest period |

So the draw was evaluated against whichever ticket the storage engine returned first, while
the interface listed the rows of the *newest* one underneath it. Those rows had no
evaluation and never got one: every row "noch nicht ausgewertet", for good, on a draw that
said `ausgewertet` in its badge.

The rule is now written down once, as `TicketRepository::COVERING_TICKET_ORDER`, and all
three use it: **the ticket handed in last wins**, tie-broken by id. It is the more recent
decision and it carries the rows as they stand.
[CoveringTicketTest](tests/Integration/Application/CoveringTicketTest.php) holds the three
to the same answer — two overlapping tickets, one draw, and the rows listed under it are the
rows that were evaluated, before and after a rebuild.

Existing draws are repaired by rebuilding the draw projection
(`POST /admin/projections/draw_read_model/rebuild`), which recomputes every match from the
event log.

---

## A version switch changes the database (2026-08-03)

Two features shipped that day added columns, and the stack serving them kept the schema from
before: `schema.sql` is mounted into `docker-entrypoint-initdb.d` and is read **only into an
empty data directory**. "Meine Teilnahmen" answered
`SQLSTATE[42S22]: Column not found: 1054 Unknown column 't.duration_weeks' in 'SELECT'`, the
participant list `Column status is missing or null` — both in the browser, both in English,
both saying nothing anybody could act on. Every previous schema change had been a block of
`ALTER TABLE` in a CHANGELOG entry that somebody had to find and paste.

**`database/migrations/` is the way now.** Numbered files, applied in order, written down in
`schema_migration`:

```bash
docker-compose exec php php bin/migrate --status   # what is pending, exit 1 if any
docker-compose exec php php bin/migrate            # apply it, part of a version switch
```

`0001` to `0003` are the changes that had accumulated: the Bearbeitungsentgelt, the Laufzeit
in weeks, and the participant's account and status.

Three decisions worth keeping:

- **Nothing migrates on its own.** Four PHP-FPM workers would start four `ALTER`s on the same
  table. It is a step of a deployment, like `composer install`.
- **A migration must survive being run twice** (`ADD COLUMN IF NOT EXISTS`). MariaDB commits
  DDL as it goes, so a migration that fails halfway cannot be rolled back — running it again
  is what takes the place of a transaction. Where a statement reads a column a fresh database
  never had, it is assembled with `PREPARE` (`0003` carries `is_active` over into `status`).
- **A fresh database runs them too**, finds everything in place and only writes its line. So
  "has this database been migrated?" has one answer, however the database came about, and
  `schema.sql` stays the schema of the current version rather than a second source of truth.

**And the error in between says so.** `SchemaOutOfDateException` is what `Row` throws when a
`SELECT *` comes back without a column, and what `Db` turns the driver's `42S22`/`42S02`
into. It is the one 500 whose message reaches the caller — *"Die Datenbank ist nicht auf dem
Stand der Anwendung: Die Spalte duration_weeks fehlt. Bitte die ausstehenden Migrationen
einspielen."* — because the cure is somebody running a command, not a bug report. It names a
column, never a query.

Everything else unexpected is now `Internal Server Error` and nothing else, in the caller's
language. The exception's own words used to be the response's `message` in debug builds,
which is exactly how a driver error in English came to be read by a participant looking at
their own tickets; they are a `detail` field beside it now, and only in debug. What the
caller is no longer told is written down instead: a request that ends in a 500 is logged with
the reason, the route and who sent it. Queries had been logging nothing at all — only
commands did — so without that there would have been nothing left to read.

`Row` also stopped saying "missing or null" for two different faults. A column that is absent
is the database being behind the code; one that is there and `NULL` is our own bug, and needs
`nullableX()`.

---

## Somebody can sign themselves up (2026-08-03, E1-01)

Getting a new member into the application took two people and a detour through Keycloak: the
administrator created a participant (B-21), then opened the realm and typed the new id into
the user's `participant_id` attribute. Miss that second step and the person was logged in and
invisible — every one of their own views answered with a note asking them to talk to an
administrator.

`POST /registrations` is the way in now. It takes a display name and nothing else: **the
account comes from the token's `sub`**, never from the body, because a caller who could name
somebody else's account would be occupying it before they got there. What it creates is a
**pending** participant — a request, not a membership.

**The claim is no longer the only identity.** Where a token carries no `participant_id`, the
kernel looks the account up in `participant.keycloak_subject`, which is what the registration
wrote there. That single lookup is what makes this self-service rather than a form the
administrator has to copy; the claim keeps its place as the first source, costs no query, and
the seeded users still carry it.

**A participant has three states now, not a boolean.** `pending` is a registration nobody has
decided on, `active` plays, `inactive` is a refused registration or somebody who left. A
boolean could not tell the first from the last, and a roster that cannot either would hide
the request or offer a stranger for a tipp year. `ParticipantStatus` is the value object,
`participant.status` the column, and B-11 refuses anything that is not `active`.

The administrator decides through B-25's status route — no second endpoint. Saying yes to a
**pending** participant records `ParticipantApproved` rather than `ParticipantStatusChanged`:
one command, two facts, and an audit trail that can tell an approval from a reactivation.
Saying no makes them `inactive`.

`GET /registrations/me` answers `registered: false` instead of `404`. Asking is legitimate
for anyone signed in, and it is what lets the interface offer the form rather than an empty
page.

```sql
ALTER TABLE participant
  ADD COLUMN keycloak_subject VARCHAR(64) NULL AFTER display_name,
  ADD COLUMN status ENUM('pending','active','inactive') NOT NULL DEFAULT 'active',
  ADD UNIQUE KEY uk_keycloak_subject (keycloak_subject),
  DROP COLUMN is_active;
```

In the frontend `/register` is a participant route that writes — the first one. The store
asks the API once where the claim is missing and takes the participant from the answer, but
only an approved one: opening the views for a pending registration would show empty pages
instead of "waiting for approval". `ParticipantScope` has three cases now and all of them
are actionable. In the roster an open registration is a decision rather than a toggle:
**annehmen** and **ablehnen** side by side.

---

## A participant can be corrected, and can leave (2026-08-03, B-25)

The roster was write-once. A participant could be created and listed, and that was the end
of it: a typo in a name was permanent and showed up on every fee, every row and every payout
share, and somebody leaving the syndicate stayed in the picker forever.

Two commands close that, both admin-only and both writing an event:

- `PUT /admin/participants/{id}` corrects the display name. Nothing copies the name — fees,
  rows, memberships and payout shares all join the participant — so one write fixes it
  everywhere it is read. `ParticipantRenamed` carries the **previous** name as well: a
  rename changes who a reader thinks a booking belonged to, and the history has to be able
  to say what it was at the time.
- `PUT /admin/participants/{id}/status` records that somebody plays no more, or has come
  back. `isActive` is required rather than defaulted — a body without it would deactivate
  a participant by default, which is not a request anybody made.

**There is deliberately no delete.** A participant is referenced by memberships, bet rows,
fees and payout shares of years that have been played and paid; removing the row would
either take those with it or leave them pointing nowhere. Somebody leaving is not a
correction of the past.

**Inactive had to mean something, or it would be a badge that changes colour.** It now does
two things: B-11 refuses an inactive participant with a `409`, and
`GET /admin/participants?active=true` leaves them out — which is what the pickers of the
tipp year and the bet-row view ask for. The roster itself still shows everybody, because
otherwise nobody could be brought back.

Both rules that reject a no-op follow the house line: renaming to the same name and setting
the status that is already set are `409`, because an event describing no change does not
belong in the history (B-06 says it for a bet row, B-18 for a tipp year).

`Input::requiredBool()` is new and exists for one reason: `bool()` takes a default, which is
right for a flag like `confirm` and wrong for a value that *is* the instruction.

In the frontend the roster edits in place — **umbenennen** turns the name cell into a field,
**deaktivieren**/**aktivieren** sits next to it, and an inactive row is greyed back. Each row
carries its own command state, so no idempotency key is shared between two participants
(OPS-02).

---

## A tipp year is a page, not a panel under the list (2026-08-03)

The administration of a tipp year was one screen doing two jobs. It listed every year the
syndicate had ever played — of which one runs, one is planned and the rest is history — and
clicking a row unfolded that year's checklist, its periods and both operation forms *below*
the table. Nothing in the address bar said which year was open, so there was no link to it,
no bookmark, and the back button left the page rather than the year.

`AdminTippYearView` at `/admin/tipp-years/{id}` is now a route of its own, and **öffnen** is
a link rather than a button. The list keeps the overview and the status; the year's page
keeps the checklist, the periods, the ticket and the distribution — with a way back at the
top. The wizard hands over to the finished year's page instead of selecting a row.

**The list filters on what still owes something.** `Aktuell` is everything not yet
`distributed` — including a `closed` year, because its distribution is outstanding and
hiding it would hide work. `Archiv` holds the distributed ones, `Alle` everything, and the
counts sit on the filters so nothing disappears without saying how much.

The status dropdown moved into `TippYearStatusSelect`, used by the list row and by the
year's header. Each instance carries its own command state: two of them sharing an
idempotency key would let a request that never came back replay its answer for the wrong
year (OPS-02). Its own test now pins the case that is easy to get wrong — where the server
refuses the change, the dropdown is put back by hand, because the model never changed and
Vue has nothing to patch.

---

## The winnings are worked out, not typed out (2026-08-03)

Recording a ticket's winnings class by class asked for the amount **the class** paid the
ticket — which meant reading the Quote off the statement, counting how many of the
syndicate's rows were in that class and multiplying, by hand, before typing the result. The
system already knew the second factor: the rows are evaluated the moment a draw is recorded
(B-22), so which class each row is in is settled long before the money is.

Now the entry is the amount **one row** of a class was paid, exactly as the statement
prints it, and the ticket's total is derived:

    total = Σ over the classes: amount for one row × rows of the ticket in that class

Which rows are in which class comes from the ticket's own row snapshots through
`WinningsDistribution::rowsPerClass()` — so a class nobody reached contributes nothing
however large its amount, and no figure can be booked that the rows do not support. The
multiplication runs in whole cents: three rows at 0.07 are 0.21, not 0.21000000000000002.

`totalAmount` **and** `winningClasses` together is now refused. It used to mean "the total
is what came in, the classes attribute part of it"; with the total derived, a second figure
beside it is either the same number twice or a contradiction, and nothing can tell which
from the outside. One figure for the whole Spielauftrag stays available on its own — spread
over the rows that won, as before.

The statement's shape is checked before anything is loaded, but what it *comes to* needs the
rows, so the two halves are now two types: `WinningStatement` is what was entered, `settle()`
applies it to the rows, and `DrawWinnings` is the money. No object is ever half-settled.

**Nothing had to be rewritten in the event log.** `draw.winnings_recorded` gained
`amount_per_row` and `row_count` next to the `amount` a class contributed, and the
attribution still divides that amount among the rows of the class — which for `rows × the
amount per row` hands each of them exactly what the statement said, and keeps the older
events, whose classes carry a lump sum, attributable by the same path.

In the frontend the form no longer offers nine fields, eight of which could do nothing: it
lists the classes the ticket actually reached, says how many rows are in each, and shows
the line and the ticket total while the Quoten are being typed.

---

## A ticket is handed in for weeks, not for a period (2026-08-03)

Submitting a ticket asked for a start date, an end date **and** a number of draws. That is
not what happens at the counter: a Spielauftrag is handed in on one day, for a Laufzeit in
weeks, and for Wednesday, Saturday or both. Everything else follows — and asking for it
meant the two could disagree. Nothing stopped a ticket that ran a month from being billed
for forty draws.

`DrawSchedule` (a value object, `Domain/ValueObject`) now derives both numbers. The period
is `period_start + duration_weeks × 7 − 1` days, both ends included, and the draw count is
`duration_weeks` times one or two. **The multiplication is exact rather than an estimate:**
6 aus 49 is drawn on Wednesday and on Saturday, holidays included, and a period of whole
weeks holds each weekday exactly once per week — so the day the ticket is handed in cannot
change what it pays for. `DrawScheduleTest` checks the shortcut against a walk over the
calendar, and the vitest suite checks the copy of the rule the form shows.

`SubmitTicketCommand` therefore takes `periodStart`, `durationWeeks` and `drawDays`;
`periodEnd` and `drawCount` cannot be sent any more. The Laufzeit is capped at 52 weeks —
not a rule of the domain, but a mistyped 520 would bill every member for ten years in one
go, and the fees are written the moment the ticket is.

The fee structure is untouched: `rows × draws × price` plus the Bearbeitungsentgelt once
per Spielauftrag, whose rate the tipp year's price list still picks by the length of the
order. A Laufzeit of one week is seven days, which is exactly what the cheaper rate is for.

**The event log stays readable.** `ticket.submitted` gained `duration_weeks` and
`draw_days` and kept `period_end` and `draw_count` — an event says what happened, and
recomputing the period of an old ticket from a rule that has since changed is not that.
Both new fields are nullable everywhere they are read, so a rebuild still projects every
ticket written before the Laufzeit existed instead of failing on all of them.

```sql
ALTER TABLE ticket
  ADD COLUMN duration_weeks TINYINT UNSIGNED NULL AFTER period_end,
  ADD COLUMN draw_days ENUM('wednesday','saturday','both') NULL AFTER duration_weeks;
```

In the frontend the form asks for *Abgabe am*, *Laufzeit (Wochen)* and *Ziehungstage*, and
says what it will become — "läuft bis 28.01.2026 und nimmt an 8 Ziehungen teil" — before
the ticket is sent rather than after. The participant view shows the Laufzeit next to the
draw count, and a dash where an older ticket has none.

---

## Errors in the language they are read in (2026-08-02)

Assigning a bet row to somebody who already has one for the period answered in English —
`This participant already has a row for this bet period. Supply replaceReason to correct it
within the running period.` Every rule in this codebase says its piece in English, which is
right for the log and wrong for the browser.

`Translator` puts the message into the caller's language **at the very edge of the request**
and nowhere else: the exception, the command log and the container log keep the English
wording, so a log line never depends on which browser sent the request. Wrapping the whole
dispatch rather than the ErrorMapper alone also catches what never reaches it — a rejected
token, an unknown route, a method that is not allowed.

**The catalogue is keyed by the English message**, because that is the identifier this
codebase has. Giving ninety-nine throw sites a message key would be a refactor of the domain
to solve a problem at the edge; `%s` and `%d` in the catalogue entries match what `sprintf`
put there, so `Tipp year %d does not exist` recognises the message and the number survives
into the German. What is not in the catalogue comes back in English — the documented
fallback, not a gap. `Accept-Language` is read as the weighted list it is, the region is
ignored, and a browser sends it by itself.

**The values are deliberately not translated.** They are names, dates, numbers and, in a few
places, a status as the API spells it. Telling a term of this domain from somebody's name is
a guess, and getting it wrong renames a person.

Along the way: a **unique key rejecting a write returned the driver's own message**. Most
rules check before they write, but not all — a duplicate draw date is left to `uk_draw_date`,
and what came back was `SQLSTATE[23000] … Duplicate entry '2026-01-07' for key
'uk_draw_date'`. Unreadable, untranslatable, and it hands out the schema. `ConstraintMessages`
now answers with the rule in words for each of the sixteen keys, and with a plain "this entry
already exists" for a key nobody has written a sentence for yet.

Verified: PHPStan level 10 clean, phpcs clean, PHPUnit 456 with `--fail-on-skipped` (26 new).

---

## A write does not lose the reader's place (2026-08-02)

Changing a tipp year's status from the dropdown in its row said nothing and then reloaded the
list. The reload replaced the table with the loading box — which takes the page's height with
it and leaves the browser nowhere to keep the scroll position, so twenty rows down every
change ended at the top of the page, with no word about what had happened.

**The loading box appears only when there is nothing to show.** A refresh dims the table and
leaves it standing, so nothing moves at all. That is the fix for the jump; the two below are
for finding the row again when it was off-screen anyway. The fee ledger had the identical
defect and got the same treatment.

**The row is scrolled back into view** — `scrollIntoView({ block: "nearest" })`, smooth unless
the reader asked for reduced motion — and **marked for two and a half seconds**, a green fade
that takes itself away. The notification at the top says what happened; the mark says where,
and has no business staying once it has been seen. Under `prefers-reduced-motion` the mark
stays and the animation does not.

The answer names both halves: `Tippjahr 2027 ist jetzt laufend.` rather than `Angenommen.`
With a dropdown per row, *which* year was written to is the part that is easy to get wrong,
and this is the only place that confirms it.

Verified: ESLint clean, Vitest 149/149, `npm run build`. The scroll and the fade were not
seen in a browser — no stack was up for it.

---

## Three smaller things (2026-08-02)

**The Superzahl is picked, not typed.** It sat beside the 7x7 grid as a number field with
`min` and `max`, which made one slip of the ticket two different kinds of entry. It is ten
balls in the grid's own shape now — yellow, because that is the colour the Superzahl already
has wherever a drawn ticket is displayed — and exactly one at a time, with a second click on
the chosen digit letting go of it. Note that 0 is a Superzahl like any other: `null` means
"none chosen", which is why the model is nullable rather than falsy-checked.

**An unknown URL says so.** The catch-all route redirected to `/bet-row` without a word,
which moved people to a page they had not asked for and hid that the address was wrong — and
every URL of the old sports-betting SPA lands there. The URL stays what was typed, the page
explains what happened, and the way on is a link rather than an automatic jump.

**Every `th` carries `scope="col"`**, so a screen reader knows which header belongs to the
cell it is reading.

Verified: ESLint clean, Vitest 149/149 (five new for the Superzahl picker), `npm run build`.

---

## One tab stop for forty-nine numbers (2026-08-02)

The number grid was forty-nine focusable buttons, so a keyboard reached the submit button
below it after forty-nine presses of Tab. That was a deliberate simplification when the grid
was built; this takes it back.

It carries a roving tabindex now — one number in the tab order, the arrow keys moving it,
`Home` and `End` to the ends. The edges stop rather than wrap: seven to the right of 49 is
off the board, and landing back on 1 would read as the grid having been reset.

The locked numbers had to give up `disabled` for `aria-disabled`. A disabled button cannot be
focused, and a keyboard walking a full grid has to pass over the locked ones to reach the
picked numbers beyond them — which is also the only way back out of a full grid. What the
browser used to prevent, `toggle` refuses itself.

Verified: ESLint clean, Vitest 144/144 (four new for the keyboard).

---

## No internal ids in the participant views (2026-08-02)

`#7` for a ticket, `#12` for a fee, `Tippjahr #3` printed under the year's own name — numbers
a participant can neither act on nor look up, in the five views that are meant to be readable
without explanation. In the fee table they took the first two columns, ahead of the period
that actually says which month the row is about.

They are gone. The admin views keep theirs: an administrator does use them, in a query or in a
question to somebody else. The E2E spec that found its fee row by `#id` now narrows to the
seeded year and asserts on the single row that leaves — which is a stronger claim than it was
making before.

---

## The participant area on a phone (2026-08-02)

`AdminLayout` came with a media query that turns the sidebar into a scrolling strip. The
participant bar had none — so on a narrow screen it wrapped into three stacked rows, and the
user menu's left border, meant to separate it from the links beside it, ran across the full
width as a stray line. That is the half of the application people actually open on a phone.

The five links are a scrolling strip now, the border is gone, and the display name steps
aside: it is on every screen anyway, and of the two names in that row it is the one that
repeats.

---

## Keyboard, headings and the tab title (2026-08-02)

Three things that only show up when the interface is not being used with a mouse.

**One focus ring for everything.** `app.css` styled `:focus` for text fields and nothing
else, so buttons, links, the navigation and the 49 number balls were left with whatever the
browser draws on a `border: none` button — which differs per engine and is easy to miss. A
single `:focus-visible` rule covers them all, and `:focus-visible` rather than `:focus` means
a mouse click leaves no ring behind.

**The page's own title is its `h1`.** The brand in the participant bar was one, which left
every view's title as an `h2` and gave five different pages the same top-level heading; the
admin area had no `h1` at all and started at `h2`. The brand is a paragraph now, and each of
the eleven views owns the `h1` it always deserved.

**The tab says which page it is.** It read "Tippgemeinschaft – Lotto 6 aus 49" everywhere,
which with several tabs open told nobody which one was the fee ledger. `router.afterEach`
sets it from `meta.title` — after the navigation, so a route the guard redirects away from
cannot leave its title on the page one actually lands on.

Verified: ESLint clean, Vitest 140/140.

---

## The answer to a write appears at the top (2026-08-02)

A command's answer was rendered where the form was, which put it next to the button that
sent it — halfway down a long page, below the fold as often as not, and a green
`Angenommen.` left standing beside a form somebody had moved on from ten minutes ago.

`NotificationHost` sits in both layouts, fixed above the sticky bar (`z-index` 1000 against
the bar's 100) and `pointer-events: none`, so the navigation underneath stays clickable
between messages. A success takes itself away after five seconds; **an error stays until it
is dismissed** — one that vanishes before it has been read is why people stop trusting a
banner, and this one carries the rule that said no. Four at a time, oldest first out.

`CommandFeedback` renders nothing any more. It watches one command and pushes the answer
into the store, and it stays in the form because *which* command is reported is a per-form
decision: `useCommand` must not announce for every caller, since the status dropdown in the
tipp year table reports by hand. It is a component rather than a composable because the
draws view creates one command per draw as the list arrives — a watcher set up there would
sit outside any component scope and never be cleaned up.

**Only commands go up there.** A failing query describes what is missing from the page and
stays where that content would have been; a banner that floats away is the wrong place for
"this list could not be loaded".

Verified: ESLint clean, Vitest 140/140 with ten new tests for the store and the reporter.

---

## An answer is not a breakdown (2026-08-02)

Two views rendered every failed request in the dashed "nothing here" box. For their main case
that is exactly right — no bet row for the running period, no payout share for a year that has
not been distributed — and it was commented as deliberate. It also meant a `500`, or an API
that could not be reached at all, read as an empty tipp year.

`useQuery` keeps the status of the failed response now, and `isEmpty()` answers whether it was
a `404`. A request that never got a status is a fault too, not an empty answer — that is the
case the status alone would have got wrong, and it has its own test.

Verified: ESLint clean, Vitest 130/130 (three new for the composable).

---

## One word for loading, one idiom for it (2026-08-02)

The same action was called **Anzeigen** in three views, **Filtern** in two and
**Aktualisieren** in two more. Worse than the vocabulary: half of them loaded when the
selection changed and the other half waited for the button, so which one applied was a coin
toss on every page.

A dropdown or a checkbox loads by itself now — every filter in this interface is one of the
two, so nothing fires per keystroke, and a button beside a dropdown only ever asked for a
second click on a decision already made. A typed value keeps its button: the audit trail is
looked up by an id somebody enters, and a request per keystroke would be wrong there.

`Aktualisieren` survives as the one button beside a filter and means what it says — the same
query again, after somebody else has written something. It no longer shares a name with
filtering.

Verified: ESLint clean, Vitest 127/127. Playwright not run; the two specs that pressed
`Filtern` were adjusted, and the draws spec now waits for the year's option to appear
instead of for a button.

---

## Nobody types a primary key any more (2026-08-02)

Six fields across five views asked for a database id. `Tippjahr` was a number input, and the
number wanted was the tipp year's primary key — which a participant has no way of knowing and
which nothing on the screen offered. The same for `Teilnehmer` in the fee ledger and
`Tippperiode` in the bet row view. They were lookups that could not be performed.

`TippYearPicker` answers it for the participant views from the caller's own memberships:
the honest list, because one cannot ask about a year one did not play, and the only one
available — no participant-facing endpoint lists tipp years. `DrawsView` had already built
this inline; it now uses the shared component and is shorter for it. The admin fee ledger
chooses from `GET /admin/tipp-years` and `GET /admin/participants`, which the neighbouring
admin views were already loading.

**`BetRowView` lost its period field rather than gaining a list.** Nothing lists a
participant's bet periods, so that field could only be filled by guessing; the view now shows
what B-01 actually asks for, the row of the period running today. Looking at an earlier
period needs a participant-facing list of periods first, and that is a story rather than a
layout decision — noted, not invented.

The E2E suite follows the consequence rather than papering over it. The seed takes the first
free calendar year, so the running period usually belongs to a year that is not this one:
"sees the six numbers" and "says that no period is running" are now two tests, and exactly
one of them applies on any given run.

Verified: ESLint clean, Vitest 127/127, `npm run build`. Playwright not run — it needs the
whole stack up.

---

## Money is German on the way in too (2026-08-02)

Every amount in the interface is *shown* as `1,20 €` and always was — `formatAmount` runs
through `Intl` with `de-DE` and is used everywhere without exception. Every amount was *asked
for* as `1.20`: five fields, all plain `<input type="number">`, all with dot-written defaults
like `1.20` and `0.60`.

That is not only inconsistent, it drops input. The value of a `number` input is defined to
use a dot whatever the locale, so a browser that takes the definition literally answers a
typed `1,20` with an empty string — the field simply clears, says nothing, and the form goes
off with no price on it.

**`MoneyInput` is the one way in now.** A text field with `inputmode="decimal"`, so phones
still offer the numeric keypad; the `€` beside the entry rather than inside it, where it
would be read back in on the next keystroke; and on blur the entry rounded to cents and
rewritten as `1,20`. The rounded figure is the one emitted, so what the field shows and what
the API is sent cannot drift apart.

`parseAmount` decides what counts: comma **and** dot are taken as the decimal separator,
because the comma is what the label implies and the dot is what years of forms have trained
into people's fingers. Where both appear the last one wins and the other is dropped as
grouping — that is what pasting a formatted `1.234,56 €` back into a field looks like. A lone
dot is therefore always a decimal point; `formatDecimal` leaves grouping out entirely, so
nothing has to be guessed on the way back.

Writing the tests found a real fault in the first version: `onBlur` read the amount off the
model, which is only as current as the parent's last echo of it, so a field whose parent had
not echoed reverted to the old figure on blur. It reads the text it is showing instead — the
field is what was typed.

Verified: ESLint clean, Vitest 127/127 (twenty-two new for the field and the parser), and
`npm run build`.

---

## A draw shows the rows it was played against (2026-08-02)

**B-24.** A draw showed six balls, a total and — after B-09 — a table of winning classes.
What it never showed was the thing the numbers are actually compared against: the rows the
syndicate had on the ticket. Whether anyone came close was not answerable from the screen.

Every row of the covering ticket is now listed with the draw, with the name of whoever plays
it, the numbers as they were printed on the ticket, the hits and the winning class. Losing
rows included — "no class" is a result, and a list of only the winners would look like a
ticket that never carried the others.

**The marking is doubled**, and both halves earn their place. A row that reached a class is
highlighted as a whole and says which one; inside every row the numbers that were *not* drawn
step back into grey, so the hits keep the syndicate's colour and a near miss can be read
rather than counted.

**The ticket had to stop hanging off the winnings.** `draw.ticket` came from
`ticket_draw_result`, which does not exist until B-09 has been recorded — so before that the
draw claimed no ticket had taken part, although one had. It is joined by its period now, the
same rule `findCovering` and the projector use. The consequence is deliberate and worth
knowing when reading the API: `totalAmount` is `null` while no winnings are recorded, where
it used to be `0.00`. Zero is a statement about a draw somebody has looked at.

That also made `GetDrawsHandler`'s ticket repository redundant — `rowCount` comes from the
same join now — so the handler is down to two dependencies.

**Both draw views show it**, the participant's and the administrator's, through one
`DrawRows` component. Which means every participant sees every row of the ticket, with names:
a deliberate widening, noted as such in B-24's acceptance criteria. The rows of one ticket
are the syndicate's shared business — it is handed in as one slip and everyone pays a share
of it — but that is a decision, not a technicality, and it is written down where it can be
revisited.

Verified: PHPStan level 10 clean, phpcs clean, PHPUnit 430 with `--fail-on-skipped`, ESLint
clean, Vitest 105/105 including seven new for the row list.

---

## The winnings are entered the way the statement reads them (2026-08-02)

**B-23.** The lottery statement comes in two shapes. Sometimes it is one figure for the
Spielauftrag, sometimes it lists what each winning class paid. The API only ever took the
first: `totalAmount` was required, and whoever held the detailed statement had to add nine
numbers up by hand before they could enter anything — which is precisely the arithmetic the
system should be doing.

`totalAmount` is now optional in the presence of `winningClasses`, and the new `DrawWinnings`
value object decides between them. Without a total the classes are added up into one, **in
whole cents**: three times 0.10 is not 0.30 in binary floating point, and the year's total is
the sum of these.

**Sending both keeps its older meaning**, which the existing tests were right to defend. A
breakdown may account for only part of the total — 500 won, of which 300 is attributable to
class 5 — and the remaining 200 counts towards the year without any row being able to claim
it. That predates this change, and the first version of the rule here broke it by insisting
the two figures match. What is rejected is narrower and harder to argue with: a breakdown
adding up to *more* than the ticket won, a class listed twice, and neither figure at all.

**In the interface, the choice is a pair of radio buttons.** `WinningsEntry` offers either
one amount or one field per winning class with the sum computed underneath, and sends exactly
one of the two shapes — never both, because the two could then contradict each other on the
way out. `AdminDrawsView` passes the payload through unchanged rather than deciding again
locally what the API already decides.

Verified: PHPStan level 10 clean, phpcs clean, PHPUnit 428 with `--fail-on-skipped` (eleven
new), ESLint clean, Vitest 98/98 including six new for the entry form.

---

## The rows are evaluated with the draw, not with the money (2026-08-02)

**B-22.** The hits per row were worked out when the winnings were recorded, which is days
later — the statement arrives when it arrives. Until then the system held the drawn numbers
and the row snapshots and said nothing about how they compare, although that is a pure
function of the two.

Recording a draw now evaluates every row of the ticket covering its date and stores hits,
Superzahl and winning class in `ticket_row_match`. Every row, not only the winning ones: "no
class" is a result too, and the read model would otherwise be unable to tell a losing row
from one nobody looked at.

**The amounts stay at `0.00`, and the draw stays `drawn`.** What the ticket won is not known
yet, and a guessed figure in an amount column is indistinguishable from a booked one.
`evaluated` says the money is in, which is what B-13 sums the year from — moving that
forward would have made the status mean two things.

B-09 recomputes the same matches with the money in hand rather than updating them in place.
The hits are a function of the numbers and cannot have changed; recomputing is also what
catches up a draw that was recorded before its ticket was handed in. A draw no ticket covers
is recorded all the same — there is simply nothing to evaluate it against yet.

**The projector had to learn the same trick**, or a rebuilt read model would show no hits
for every draw whose winnings are still outstanding. `ProjectionManager` already guarantees
what that needs: the ticket projection runs before the draw projection, so the rows are
there when the draw is replayed. `ProjectionRebuildTest` compares every read model table
column by column and covers the new case through the draw it deliberately leaves unpaid.

While in there, `TicketRepository::rowIdsOf()` became `snapshotRowsOf()` and returns the
rows themselves in `ticket_row_id` order. Three callers assembled that list, one of them by
joining bet row ids back to snapshot ids by hand — and the order is not cosmetic, because
`WinningsDistribution` puts the remainder cent on the first winning row.

Verified: PHPStan level 10 clean, phpcs clean, PHPUnit 413 with `--fail-on-skipped` (four
new, one pre-existing deprecation).

---

## The six numbers are picked, not typed (2026-08-02)

**A Lottoschein is a grid, so the form is one too.** Both places that took the six numbers —
B-06 assigning a row, B-08 recording a draw — had a text field that accepted `3 12 19 27 33
45`, or a seventh number, or a 50, or the same number twice. `NumberGrid` puts the 49
numbers on a 7×7 grid instead: a click picks one, a second click releases it, and once six
are picked the rest lock. The picked ones stay clickable, because that is the only way back
out of a full grid.

The selection is held ascending whatever order the clicks came in — the order the domain
keeps it in, so no view has to sort on the way out.

**What the grid enforces, nobody has to check any more.** `parseNumbers` read six numbers
out of a text field and rejected everything that was not six distinct numbers from 1 to 49;
that guard is gone along with the field it guarded, and both views dropped their error state
with it. What is left is the one rule a grid cannot meet by construction — "not yet six" —
and that one the submit button carries, next to a counter that says how many are still
missing. The domain still checks all of it in `LottoNumbers`; it always was the authority,
and the client was only ever saving it a round trip.

B-06's acceptance criterion moved test file with its guard: from
`support/format.spec.js` to `components/NumberGrid.spec.js`, where it is now checked against
the thing that meets it.

Verified: ESLint clean, `npm run build`, Vitest 92/92 including the seven new grid tests. Not
looked at in a running stack — no container was up, and the change is confined to the SPA.

---

## The interface says less, the log says more (2026-08-01)

**The interface explained itself to people who had not asked.** Every write printed its
`commandId` with a link to the processing state. Forms carried paragraphs about the event
history, which status code an endpoint answers, that the rounding difference goes onto the
first share. A participant whose token lacked a `participant_id` claim was told exactly
that, plus a note about the realm's client scopes.

All of it true; none of it anything the reader could act on. It now answers two questions —
did it work, and if not what can I do — and the rest goes to the container's log.

**Which first had to be able to reach the container's log at all.** `LoggerFactory` wrote
into `var/log/*.log` with a rotating handler, so `docker-compose logs` showed nothing and
rotation duplicated what the runtime already does. Everything goes to stdout now, warnings
and worse to stderr, JSON in production and a readable line in development.

The `Kernel` logs every command, which is where the `commandId` went:

```json
{"message":"Command accepted","context":{"command":"AdminParticipantController::create",
 "commandId":"3b355714-…","actor":"admin","status":202,"resourceId":49},"level_name":"INFO"}

{"message":"Command rejected","context":{"actor":"admin","status":400,
 "reason":"Display name must be at least 2 characters"},"level_name":"WARNING"}
```

A rejection is a **warning**, not an error — a business rule saying no is that rule doing
its job. An idempotent replay is logged too, or a retry storm would be invisible.

The line for what stays on screen is whether a sentence changes what the reader *does*.
"Laufen darf immer nur ein Tippjahr" does, and stayed. The resource id survives in exactly
one place: after creating a participant, because it has to be typed into the realm as their
`participant_id`.

**Browser diagnostics deliberately stay in the browser.** Nothing in a SPA reaches the
container's log without being shipped to the server, and an endpoint that accepts log lines
has to work before login — which makes it a write handle on the log for anyone who finds
it. The events worth having are server-side anyway. What the participant panel used to
display now goes to the console instead.

Verified by building the production image and driving two commands through it, one accepted
and one rejected, then reading them back out of `podman logs`. Plus PHPStan level 10,
phpcs, PHPUnit 409 including the new `CommandLoggingTest`, ESLint, Vitest 94 and Playwright
12/12.

---

## One image for production, and production mode made to work (2026-08-01)

**Caddy now serves the SPA too**, which was the actual question: same origin, `/api/*` to
the PHP front controller with the prefix stripped, everything else the built SPA with
`index.html` as the fallback. The nginx container is gone, and with it CORS — the
development Caddyfile still answers `Access-Control-Allow-Origin "*"`, which has no
business in front of an authenticated API.

The runtime is **FrankenPHP**: Caddy with PHP embedded, so one process serves static files
and runs PHP. No php-fpm, no second web server, no supervisor holding two of them together.
`Dockerfile` builds SPA, vendor and runtime in three stages;
`docker-compose.prod.yml` runs it beside its database and Keycloak.

**One image has to serve more than one environment**, so the SPA's configuration moved out
of the bundle. Vite bakes `VITE_*` in at build time; the entrypoint now writes
`config.js` from the container's environment at every start, and the SPA reads that before
falling back to what was built in. `VITE_API_URL` disappeared entirely — at one origin it
calls `/api`.

**Along the way it turned out `APP_ENV=production` had never worked.** Production switches
on PHP-DI's compiled container, and compilation cannot handle a closure that captures the
outer scope — six factories were written as `function () use ($settings)`. They now resolve
`Config` from the container instead. The last one took longest to find because it was an
arrow function: `fn () => new ErrorMapper($settings->bool('debug'))` captures implicitly and
is invisible to a search for `use (`. Nothing in development notices, because compilation is
off there.

Three more things the smoke test found, each of which looks like something else:

- **APCu was missing.** Production also enables PHP-DI's definition cache, which requires
  it; without the extension the bootstrap fails before any route is reached.
- **`--classmap-authoritative` was built without the sources.** The vendor stage only had
  `composer.json`, so the classmap was empty — and authoritative means no fallback to
  PSR-4. Every `BettingGame\…` class was simply "not found". The autoloader is now dumped
  after `src/` is copied in.
- **`REQUEST_URI` needed overriding twice over.** `handle_path` strips `/api` from the path
  Caddy routes on but hands PHP the URI the client asked for, so the router 404s. And
  `php_server`'s `try_files` rewrites to `/index.php` *before* a plain `env REQUEST_URI
  {uri}` is evaluated, so the router then receives `/index.php` — same symptom, different
  cause. Capturing the URI in an explicit `route` block orders the two correctly.

Verified by building the image and driving it against the real database and Keycloak:
health, an unauthenticated `401`, an authenticated `200`, a query string, a `202` write
through the API, the SPA at `/`, a deep link, `config.js` served `no-cache` and hashed
assets `immutable`. Plus PHPUnit 405, Vitest 93, ESLint clean and Playwright 12/12 on the
development stack.

---

## A ticket costs more than its rows (2026-08-01)

**The Bearbeitungsentgelt was missing from the model entirely.** LOTTO charges a fee for
every Spielauftrag on top of the rows, and the rate depends on how long the order runs —
0.60 € for a single week, 1.00 € for a multi-week one in Schleswig-Holstein's list. The
model knew only `rows × draws × price`, so every ticket was billed short.

The rates are agreed for the season, so they live on the tipp year as a two-part price list
(`ProcessingFees`), and the rule that picks between them lives with them: a Spielauftrag
covering at most seven days inclusive is single-week. The ticket records which rate it was
charged, so a later change to the list does not rewrite what a submitted ticket cost — the
same reason the rows are copied onto it as a snapshot.

**Adding the fee exposed a cent bug that had been dormant.** `feePerParticipant()` divided
with `round($total / $rowCount)`, which was exact only because the total was a multiple of
the row count. Charged once per ticket, the fee breaks that: 3 rows × 9 draws × 1.20 plus
1.00 is 33.40, and a third of that is 11.1333… Rounding each share separately bills 33.39
and loses a cent — on every ticket, forever. The split now goes through `EvenSplit`, in
whole cents with the remainder on the first share, the same convention B-09 and B-13 use.
`feePerParticipant()` became `feeShares()`, because there is no longer one answer.

Measured on the running stack rather than argued:

| Spielauftrag | Rate | Total | Shares |
|---|---|---|---|
| 01.01.–31.01., 9 draws | 1.00 multi-week | 33.40 = 3×9×1.20 + 1.00 | 11.14 + 11.13 + 11.13 |
| 05.02.–11.02., 2 draws | 0.60 single-week | 7.80 = 3×2×1.20 + 0.60 | 2.60 × 3 |

**Two events grew a field, which is a schema change to an immutable log.** Everything
written before this carries no such key, so the projectors and the event-store deserialiser
read the new fields as nullable and fall back to zero. An integration test strips the fields
back out of stored payloads and rebuilds from them, because a rebuild is exactly when a
strict reader would have been discovered.

> **Existing databases need the columns.** `schema.sql` only runs on an empty data
> directory, so a stack that is already up keeps the old table definition and every write
> fails. Add them without losing data:
>
> ```sql
> ALTER TABLE tipp_year
>   ADD COLUMN processing_fee_single_week DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER ticket_cost_per_row,
>   ADD COLUMN processing_fee_multi_week  DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER processing_fee_single_week;
> ALTER TABLE ticket
>   ADD COLUMN processing_fee DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER draw_count;
> ```

Both fees default to zero, so a syndicate that is not charged one can ignore them; the
frontend hides the explanation entirely in that case.

Verified: PHPStan level 10 clean, phpcs clean, PHPUnit 405 with `--fail-on-skipped`, ESLint
clean, Vitest 87/87, Playwright 12/12 against the real stack, plus the two tickets above
submitted through the live API.

---

## OPS-04 reported a backlog that was not there (2026-08-01)

**`GET /admin/projections` said every projection was behind, and the gap grew with every
command.** The data was never the problem: the repositories write their read model in the
same transaction as the events, which is why a tipp year is queryable the moment its `202`
comes back. Measured on the running stack — command sent, row immediately in the read model,
`headPosition` 396 → 397, `lastProcessedPosition` unmoved at 203.

`projection_state` was written **only** by `rebuildOne()`. The normal write path never touched
it, so the endpoint computed `lag` and `upToDate` from a counter that only ever moved when an
operator rebuilt something by hand.

That was a deliberate simplification, not an oversight — `OperationsApiTest` asserted it, with
a comment explaining it. The trouble is what it costs in operation: a monitor that always
cries wolf teaches whoever reads it to ignore it, and a projection that genuinely stops being
written looks exactly the same as one that is fine.

Now each repository records the position it reached, in the same transaction as the events and
the projection rows — all three land together or not at all. The name comes from the matching
projector's `NAME` constant, so the two cannot address different rows.

Two things that look like bugs and are not:

- **A projection advances only when its own repository writes.** It can therefore sit below
  the head with a lag of `0` — `lag` counts only the events it consumes. Advancing them all on
  any write would have been the tempting shortcut, and it would mask exactly the failure this
  endpoint exists to show.
- **An ordinary write does not clear a `failed` status.** A projection left half-built by a
  botched rebuild stays flagged; that new writes keep landing does not undo it.

Verified: PHPStan level 10 clean, phpcs clean, PHPUnit 391 tests with `--fail-on-skipped`
against a real database, and measured again on the running stack — the projection jumped to
the head on the next command and stayed at `lag: 0` afterwards.

---

## Setting up a tipp year is guided now (2026-08-01)

**The order was invisible and the forms did not help.** A tipp year is only usable once four
things have happened in sequence — the year exists (B-10), it has periods (B-14), it has
members (B-11), and it is `running` (B-18) — but the page showed five forms stacked on top of
each other with nothing to say which came first. Twelve monthly periods meant twelve
submissions with hand-computed dates, and every slip came back as a `409` from the overlap
rule.

- **`TippYearSetupWizard`** walks a new year through the four steps, writing as it goes.
- **`TippYearChecklist`** shows an existing year what it is still missing, with the matching
  action inline — otherwise adding a member mid-year would have had nowhere to happen.
- Ticket (B-12) and distribution (B-13) moved into a **Laufender Betrieb** section. They are
  monthly and yearly operations, not setup, and standing in the same stack was what made the
  page read as a pile of unrelated fields.

**Periods are computed rather than typed.** `support/betPeriods.js` turns a template — whole
year, halves, quarters, months — into periods that tile the year exactly: first day to last,
each beginning the day after its predecessor ends. That tiling is the invariant the tests
check, not any individual date.

The period *count* is derived, not fixed. A tipp year is a freely defined range, so
"quarters" over an eighteen-month year is six periods; and the names describe what the dates
cover (`Jan–Mär 2027`) instead of claiming an ordinal (`Q1`) the range does not support.

**Twelve periods are twelve commands**, which needed its own composable. `useBatch` stops at
the first failure instead of pushing on — if period three overlaps, four to twelve rest on an
assumption that no longer holds — keeps what was already written, reports how far it got, and
on a retry sends only what is left rather than collecting `409`s for work that succeeded.
Each item carries its own idempotency key (OPS-02).

The checklist repeats the API's three period rules to *explain* them, next to the field
rather than after a round trip. The aggregate and the unique key still decide.

Verified: ESLint clean, Vitest 80/80 (19 of them on the tiling alone, including leap years
and ranges that are not calendar years), Vite build clean, Playwright 12/12 against the real
stack — run three times in a row, since the new spec creates a tipp year of its own and
repeatability was the thing most likely to break.

---

## The admin area became its own place (2026-08-01)

**One navigation bar served both roles, and it showed.** `Ziehungen` and `Gebühren` appeared
twice in the same bar — once as the participant's own data, once as the administrator's
ledger — told apart only by a trailing `⚙`. Eleven links stood in one row, split by a
single `|`.

The two are now separate areas, each under its own layout component:

| | `ParticipantLayout` | `AdminLayout` |
|---|---|---|
| Routes | `/bet-row`, `/memberships`, `/fees`, `/payout-share`, `/draws` | `/admin/*` |
| Chrome | light top bar, five links | dark top bar, sidebar grouped into Tippjahr / Spielbetrieb / System |
| Way out | `Verwaltung` → `/admin`, shown to admins only | `Zur Teilnehmersicht` → `/bet-row` |

Each name is unambiguous inside its own area, so the gear suffixes are gone. `App.vue` holds
no chrome any more — it is a bare `<router-view />`.

**No path changed.** The routes were nested under the layouts rather than renamed, so every
bookmark, every link in the docs and every existing test still points where it did. Vue
Router merges a parent's `meta` into its children, so the guard reads `requiresAdmin` on the
leaf exactly as before — the six guard tests passed untouched, which is what confirmed it.

**Decorative characters were moved out of accessible names.** The `⚙` and `←` sit in
`aria-hidden` spans. That was not cosmetics: Playwright matches an accessible name as a
substring by default, and `Zur Teilnehmersicht` contains the sidebar's `Teilnehmer`, so the
click was ambiguous until `navigateTo` also switched to exact matching.

New tests: `layouts/ParticipantLayout.spec.js` pins B-17 at the door (the link is offered to
an admin, withheld from a participant, and no `/admin/*` link ever leaks into the participant
navigation), and `auth.spec.js` now crosses into the admin layout and checks it actually
arrived in the other area rather than merely at another URL.

Verified: ESLint clean, Vitest 61/61, Vite build clean, Playwright 10/10 against the real
stack — run twice in a row, because this suite has broken on a second run before.

---

## The repository is English throughout (2026-07-31)

**The repository mixed two languages.** Code and commit messages were English, the project
documentation German, and in between sat German comments in `docker-compose.yml`, the CI
workflow, the shell scripts, the SQL schema and the OpenAPI descriptions. The rule in
`AGENTS.md` said so explicitly — which made the mixture deliberate, but no easier for anyone
reading the repository without German.

Everything that lands in the repository is now written in English: documentation, comments,
docblocks, the API contract and commit messages.

**One exception, and it is deliberate:** the frontend's user-facing text stays German —
labels, messages, status words and the `de-DE` date and currency formatting. That is the
language of the syndicate using the application; translating it would change the product,
not the repository. The same goes for sample data mirroring what an administrator would
actually type (`"Tippjahr 2026"`) and for the German product name *Lotto 6 aus 49*. A test
asserting on a visible label therefore contains German — that is the assertion, not prose.

The OpenAPI tag names changed with this (`Teilnehmer` → `Participant`, `Admin - Tippjahr` →
`Admin - Tipp Year`, …), which renames the groups in generated API documentation.

---

## Toolchain brought up to date (2026-07-31)

**The entire toolbox was around two years old**, in places without security patches:
Node 18 (end-of-life since April 2025), ESLint 8 (v9 runs out in August 2026), Vite 5
(three majors behind), Keycloak 23 — of all things the component that protects every route.

Updated in stages, each one verified separately, so that a failure stays attributable:

| | from | to |
|---|---|---|
| Node | 18 | 24 (active LTS) |
| PHP | 8.3 | 8.4 |
| Vite / Vitest | 5 / 1 | 8 / 4 |
| Vue / Router / Pinia | 3.4 / 4 / 2 | 3.5 / 5 / 4 |
| ESLint | 8 | 10 (flat config) |
| Keycloak (+ keycloak-js) | 23 | 26.7 |
| MariaDB / Caddy / PostgreSQL | 11.3 / 2.7 / 16 | 11.4 LTS / 2.11 / 18 |

**Four things genuinely broke along the way** — the reason to run the suites rather than
just bump tags:

- PHP 8.4 deprecates implicitly nullable parameters (`FileCache::__construct`).
- ESLint 9+ no longer reads `.eslintrc.cjs`; the configuration was rewritten.
- Keycloak 26 has replaced `KEYCLOAK_ADMIN` and `KC_PROXY`.
- PostgreSQL 18 wants the mount on `/var/lib/postgresql` instead of on `data/` — otherwise
  the container does not start at all.

The dependencies had to be resolved from scratch for ESLint 10. The new lockfile reports
**0 vulnerabilities**, against 17 before (1 critical, 14 high among them).

---

## Creating participants (B-21, 2026-07-31)

**The base version could not create a participant.** [QUICKSTART.md](QUICKSTART.md)
instructed readers to `INSERT` the rows by hand, and warned in the same breath: such rows
appear in no event and vanish on the next projection rebuild. So the only documented way
into the application was one the application itself undoes again.

- `POST /admin/participants` and `GET /admin/participants` with
  `CreateParticipantHandler` / `GetParticipantsHandler`.
- An integration test creates a participant, rebuilds the projection and checks that they
  are still there — exactly the property the manual work lacked.

**No more `user_id`.** The `user` table dates from before Keycloak and is no longer written
by any projector; identity comes from the token. `Participant` therefore models the column
as the nullable thing it had been in the schema all along ("guest participants have no
account") — until then the aggregate demanded a value nobody could supply any more. Linking
an account remains E1-01.

**A side effect: the participant-ID input fields are gone.** `AdminBetRowsView` and adding
someone to a tipp year asked for a bare number, because nothing could list participants.
Both now offer names.

---

## Deep links did not survive a reload (2026-07-31)

Vue Router starts its first navigation inside `app.use(router)` — that is, before `main.js`
had awaited the Keycloak start. The guard therefore judged a logged-in user to be anonymous,
sent the requested route to `/login`, and by the time the session came back the destination
was lost: every bookmark to a subpage and every reload of a protected page ended up on
`/bet-row`.

The guard now waits for `authStore.ready()`. Noticed while setting up the E2E tests, which
for that reason initially clicked through the navigation instead of using `page.goto`.

---

## Automated frontend tests (2026-07-31)

The frontend had none. Now: **Vitest** for composables, services, the auth store, the router
guard and `ParticipantScope`, each anchored to a user story rather than to the implementation
(OPS-02 the idempotency key, B-01 404-as-empty-state, B-04 `null` ≠ 0, B-06 the number
check, B-17 the role barrier). **Playwright** drives the pass against the real stack — a real
Keycloak login, a real API, real read models.

For that, `docker-compose.test.yml` wires up the until-then unused `docker/Dockerfile.test`
against its own MariaDB, isolated from the dev stack.

---

## The tipp year's lifecycle over HTTP (B-18, 2026-07-29)

**`TippYear::start()` and `close()` were enforced in the aggregate, but had neither a
command nor a route** — they were only ever called from tests. A tipp year created through
the API therefore stayed on `planned` and accepted no ticket; every walkthrough failed at
B-12, without any handler being broken.

- `PUT /admin/tipp-years/{id}/status` with `ChangeTippYearStatusCommand` and its handler.
- In the frontend the status column of the tipp-year list has gone from a badge to a
  dropdown.

**Every transition is allowed, backwards ones included.** `TippYear::changeStatus()` had an
allowlist per target; that is gone. A year closed too early, one started by accident, a
distribution recorded too soon — such corrections come up, and a forward-only graph does not
prevent them, it displaces them into a manual `UPDATE` that leaves no trace in the event
history. The only thing still rejected is a change to the status that is already set: an
event that describes no change does not belong in a history.

**At most one tipp year runs at a time.** Otherwise it would no longer be unambiguous which
year a draw belongs to, and it would count towards two distributions. The rule spans
aggregates and therefore does not live in the model:

- `ChangeTippYearStatusHandler` checks it and names the blocking year.
- The decision is made by the unique key `uk_single_running_year` on `tipp_year`. It sits on
  a generated column that is `NULL` outside `running` — equal `NULL`s do not collide in a
  unique key, equal ones do. So the key carries the rule without constraining the other
  states.

The check in the handler is explicitly **not** the safeguard: two simultaneous requests both
read "nothing is running" and would both get through. It exists for the error message, the
key for the truth.

Measured against the running stack: an `UPDATE` straight on the database, bypassing the
handler, fails with `Duplicate entry '1' for key 'uk_single_running_year'`. A projection
rebuild replays the status changes without violating the rule, and reproduces the state
exactly.

Two stories for the turn of the year are specified in [USER_STORIES.md](USER_STORIES.md) but
**not** implemented: B-19 (assign a successor) and B-20 (end an expired year automatically
and start the successor), together with the open design questions on them.

---

## The database still held the sports-betting schema (2026-07-29)

**Every authenticated query ended in a `500`.** Once the realm and `iss` were in order, the
next error of the same family came to light: `betting_game` held `prediction`,
`betting_game`, `game_participation`, `participant_score` and `result` — and not a single
lotto table. A query against `bet_period` threw a `PDOException`, which is not in the domain
hierarchy and therefore came out as a `500`.

`database/schema.sql` is mounted under `/docker-entrypoint-initdb.d/`, and that directory is
executed **only with an empty data directory**. The volume `db_data` predated the change of
course — so since `e957cf7` the stack had been running on the old domain's schema, without
that being noticed anywhere.

Loaded without deleting the volume: `schema.sql` starts with `DROP TABLE IF EXISTS` for
every table. The order of those `DROP`s is, however, laid out for the *new* foreign-key
graph and fails on foreign constraints — with `SET FOREIGN_KEY_CHECKS=0` for the session it
runs through.

Verified:

| Call | Result |
|---|---|
| `GET /health` | `200`, `"domain":"lotto-syndicate"` |
| `GET /participants/2/bet-row` (own data) | `404` "No tipp year covers 2026-07-29" |
| `GET /participants/1/bet-row` (someone else's data) | `403` "You may only access your own data" (B-16) |
| `GET /admin/tipp-years` without the admin role | `403` "Admin access required" (B-17) |
| `GET /admin/tipp-years` with the admin role | `200`, `{"tippYears":[]}` |
| `GET /admin/projections` | `200`, all 7 projections `upToDate` |

`AGENTS.md` section 9 records the pitfall — it applies to `db_data` and `keycloak_db_data`
alike: **both volumes survive every change to the file they were once filled from.**

Ten orphaned tables of the old domain were left behind (`prediction`, `user`, `game_type`
…). They do no harm, because no code touches them, and are still to be removed.

---

## Redirect loop after the login (2026-07-29)

**After logging in "Invalid or expired token" flashed up, then it went to the Keycloak login
and straight back again — endlessly.** Two errors that concealed each other.

**The `iss` claim did not match.** Keycloak issues the token for a browser and writes into
it the URL that browser fetched it from: `http://localhost:8090/realms/betting-game`.
`TokenVerifier` compares `iss` verbatim (`hash_equals`) and, without `KEYCLOAK_ISSUER`,
expected the value from `KEYCLOAK_URL` — that is, the *internal* hostname
`http://keycloak:8080/realms/betting-game`. The `php` service in `docker-compose.yml` set
**no** `KEYCLOAK_*` variables at all, even though `config/config.php` points out precisely
this difference in a comment. Every intact token was therefore invalid. Both addresses are
now set, each for its own job: `KEYCLOAK_URL` for reaching the JWKS, `KEYCLOAK_ISSUER` for
the identity in the token.

**The client turned that into a loop.** The response interceptor sent the user to the login
on *every* `401`. But Keycloak has a valid session, hands back the same token, and the next
request starts over — the actual error was visible for a fraction of a second. Logging in now
only happens when there is no session at all; a `401` with an existing session is a
configuration error and stays on screen. The case "the session really has expired" is now
handled by the request interceptor, at the point where it can recognise it: when
`updateToken` fails.

Because the API deliberately does not say *why* it rejects a token, `errors.js` names the
most likely cause on a `401` — on the client, where that gives nothing away.

---

## The realm export made authorisation ineffective (2026-07-29)

**No token from this realm ever carried `participant_id`, `realm_access.roles` or
`preferred_username`.** Noticed through the message "this token carries no `participant_id`
claim" in the interface — the cause lay deeper and affected the backend just as much.

The export defined a top-level `clientScopes` block with the one scope `participant_id`.
Keycloak reads such a block as *the complete list* of the realm's client scopes and then does
not create the built-in ones (`profile`, `email`, `roles`, `web-origins`, `acr`) at all. The
frontend client's `defaultClientScopes` therefore referred to five scopes that did not
exist — and Keycloak discards such references silently. The client ended up with **zero**
assigned scopes.

Measured against the running realm, not the export:

```
GET /admin/realms/betting-game/client-scopes
  → offline_access, participant_id          (instead of additionally profile, email, roles, …)
GET /admin/realms/.../clients/{id}/default-client-scopes
  → []
```

**The effect was not cosmetic.** Without `realm_access.roles`,
`Authorization::requireAdmin()` returns `403` for everyone; without `participant_id` the same
holds for B-01 through B-04. The entire permission check was ineffective — not too lax, but
completely shut: no route with an identity or role reference was usable. No error appeared
anywhere, because from each individual component's point of view everything was correct.

- The `clientScopes` block was removed, so that Keycloak creates its built-in scopes.
- The `participant_id` mapper now hangs **directly off the client** (`protocolMappers`). A
  mapper on the client cannot point into the void; a scope reference can.
- `KEYCLOAK.md` describes the trap, the command to check it on the running realm, and the
  re-import.

**The change only takes effect after a re-import.** `--import-realm` only imports when the
realm does not exist yet, and it lives in the volume `betting-game_keycloak_db_data`.
Commands in [KEYCLOAK.md](KEYCLOAK.md).

---

## ESLint for the frontend (2026-07-29)

**The lint script was in `package.json` without a configuration existing** — it always
failed and was therefore never used.

- [`frontend/.eslintrc.cjs`](frontend/.eslintrc.cjs) with `eslint:recommended` +
  `plugin:vue/vue3-recommended`, the strictest of the three Vue presets. One single
  exception: `vue/multi-word-component-names` permits `App`.
- `.cjs`, because `package.json` declares `"type": "module"`.
- `npm run lint` now only checks, `npm run lint:fix` fixes. Previously the lint script
  carried a `--fix` — a check command that modifies files is no use in a pipeline.

**The result of the first check: 515 violations, 0 of them errors.** All came from four
formatting rules (`max-attributes-per-line`, `singleline-html-element-content-newline`,
`html-self-closing`, `multiline-html-element-content-newline`) and were automatically
fixable. That nothing came out of `eslint:recommended` and the Vue error rules means: no
unused variables, no unknown identifiers, no missing `:key`.

The formatting rules were deliberately **not** switched off, even though they make the
templates longer. They replace the formatter this project does not have.

**One place was broken afterwards and was fixed by hand:** in `DrawsView` the label
"5 Richtige + Superzahl" sat as two markup fragments whose spacing depended on where the line
broke. The formatter may break elsewhere — the string is now assembled in JavaScript instead
of out of markup.

---

## The frontend moved onto the lotto domain (2026-07-29)

**The SPA called endpoints that had not existed since the change of course.** Predictions,
scores and games — every domain request ran into a `404`, only login and logout worked. That
had been the case since `e957cf7` and was documented in [FRONTEND.md](FRONTEND.md) as a
leftover instead of being fixed.

- **Replaced:** `services/api.js` (one method per route in
  [Router.php](src/Presentation/Router/Router.php)), `router/index.js`, `App.vue` and all
  nine views. The eight prediction/score/game views were deleted.
- **New:** one view each for B-01 through B-14 as well as OPS-01/03/04 — five read-only
  participant views, five admin views. The view → endpoint mapping is in
  [FRONTEND.md](FRONTEND.md).
- **Kept:** `stores/auth.js` and `services/keycloak.js`. The login was the only thing that
  still worked beforehand, and it is domain-neutral.

**The idempotency key is now used rather than merely existing.** `useCommand` keeps the key
exactly when *no* response came back — then and only then is it unclear whether the server
wrote, and a retry with the same key gets the stored result instead of a second booking. As
soon as any status comes back the key is used up: a failed key stays taken on the server
side, and reusing it after a `400` would turn a fixable input error permanently into a `409`.

**Two things the interface makes visible instead of hiding:**

- A token without a `participant_id` claim gets a note in the participant views, not an
  empty page. `Authorization::requireSelf()` does not let an administrator through there
  either — that is deliberate, not a bug.
- A `404` in a read view is an empty state, not an error: "no row is stored for this period"
  is an answer.

A `503` deliberately does **not** lead to the login: Keycloak is unreachable then, and
sending the user there would mean sending them to the service we currently know is not
answering. Only a `401` throws them to the login.

Checked through `docker-compose build frontend` (Vite build, 119 modules, clean). The SPA
still has **no automated tests**, and `npm run lint` is not runnable without an ESLint
configuration — both are listed in [FRONTEND.md](FRONTEND.md) under "Open points".

---

## A working guide for agents (2026-07-29, `4746fd3`)

[AGENTS.md](AGENTS.md) as the tool-neutral project guide, [CLAUDE.md](CLAUDE.md) for what
comes on top in this working environment. Contains the status table of which documents were
caught up after the change of course and which were not.

---

## The token signature is verified (2026-07-29, `00a7a95`)

**Before this the application read the claims and believed them.** Anyone could issue
themselves a `participant_id` and the role `admin`; B-15 through B-17 were decoration.

- `TokenVerifier` checks `alg` against an allowlist, the signature against the public key
  from the realm's JWKS, `exp`/`nbf`/`iat` with leeway, `iss` verbatim and optionally `aud`
- `JwkSet` builds RSA keys as PEM, `KeycloakKeys` fetches and caches the key set (PSR-16)
  and handles rotation, `StaticKeys` serves deployments without network access
- The allowlist **can only contain asymmetric algorithms** – an `HS256` in the configuration
  shows up at startup rather than on the request that would have been forged with it
- An unreachable Keycloak answers **503, not 401**

The key always comes from the key set, never from the token. An unknown `kid` triggers
exactly one throttled refetch. Details in [KEYCLOAK.md](KEYCLOAK.md).

---

## The operations layer (2026-07-28, `f571757`)

OPS-01 through OPS-04: command log, idempotency, audit trail, projections.

- `command_log` with a unique key on the `Idempotency-Key`. The key is claimed **before**
  the command runs – checking first and executing afterwards would leave a window in which
  two parallel retries both get through
- `GET /commands/{commandId}`, `GET /admin/audit/{type}/{id}`, `GET /admin/projections`,
  `POST /admin/projections/{name}/rebuild`
- Seven projectors, one per read model, plus `ProjectionManager`
- `ProjectionRebuildTest` plays a whole tipp year through, rebuilds from the event store and
  compares all 13 read-model tables row by row

A rebuild is deliberately **not** a command: it changes no domain state and does not belong
in the command history.

---

## The base version over HTTP (2026-07-28, `68f9bc3`)

The `Kernel` takes over what used to sit in `public/index.php`: routing, authentication, the
role check, error mapping. `index.php` is now only the bridge to the PHP globals – which
makes the whole chain testable without a web server.

- `ErrorMapper` as the only place that knows HTTP codes; handlers throw domain exceptions
- `Authorization::requireSelf()` compares the identity **from the token** with the path, and
  does so before the query – otherwise a `404` would already reveal that nothing exists for
  someone else's participant
- `Input` and `Support\Row` check `mixed` from the request and the database in one place
  each, instead of casting it everywhere

---

## Commands and queries for B-01 through B-14 (2026-07-28, `68f1bc5`)

Nine command handlers and ten query handlers, plus the nine controllers. Handlers know
nothing about HTTP; commands answer with `202`, queries with `200`.

`WinningsDistribution` lives in the domain service because two callers need the same
calculation: the command handler when recording the winnings, and the `DrawProjector` on a
rebuild. `EvenSplit` divides money in whole cents and puts the remainder onto the first share
– dividing in floating point and rounding per share destroys money.

---

## Repositories for the lotto aggregates (2026-07-28, `0f32700`)

Seven repositories on the shared base `EventSourcedRepository`.

- Appending and writing the projection in **one** transaction. Otherwise a row rejected by
  the unique key would leave an event in the store that describes no row
- New aggregates with a plain `INSERT`, loaded ones with an `UPDATE` – no
  `ON DUPLICATE KEY UPDATE`, which would silently overwrite a second bet row for the same
  period instead of raising the `409`
- SQLSTATE 23000 becomes `DuplicateEntryException`: a rejected unique key is a business rule
  saying no, not a database error

---

## A configurable bet period (2026-07-28, `236f1fe`)

The fixed "one row per tipp year" becomes the **bet period** (`BetPeriod`): a freely chosen,
non-overlapping window within the tipp year. The unique key moves from
`(participant_id, tipp_year_id)` to `(participant_id, bet_period_id)`.

The period length is thereby a configuration, not an assumption in code. The edge case "one
period = the whole tipp year" reproduces exactly the previous behaviour.

---

## Schema and domain onto the lotto model (2026-07-28, `5fe5c07`)

Seven aggregates (`TippYear`, `BetPeriod`, `BetRow`, `Ticket`, `Draw`, `Fee`,
`Participant`), 14 events, new value objects (`LottoNumbers`, `Superzahl`, `DateRange`,
`EvenSplit`, `WinningClass`, `TippYearStatus`).

New tables: `tipp_year`, `membership`, `bet_period`, `bet_row`, `ticket`, `ticket_row`,
`draw`, `ticket_draw_result`, `ticket_row_match`, `payout`, `payout_share`. The sport tables
are ready as [database/schema-e2-sports.sql](database/schema-e2-sports.sql) for E2.

---

## The change of course to the lottery syndicate (2026-07-27, `e957cf7`)

**The domain had been misunderstood.** The project is not a general sports-betting game but
the administration of a Lotto 6 aus 49 syndicate. The commit moves the model, the stories and
the API specification over, and tiers everything into a base version plus two expansion
stages (E1 self-service, E2 sports betting).

| Previously | Becomes |
|---|---|
| `BettingGame` | `TippYear` |
| `GameParticipation` | `Membership` |
| `Prediction` | `BetRow` – no `event_id`, a `bet_period_id` instead; six numbers rather than free JSON |
| `Event` | `Draw` – no betting deadline, because betting does not happen per draw |
| `Result` | merges into `Draw` |
| `ParticipantScore` | `TicketRowMatch` + `PayoutShare` |

New and without a counterpart in the old model: `Ticket`, `TicketRow`, `TicketDrawResult`,
`TicketRowMatch`, `Payout`, `PayoutShare`.

**Went along with it:** the `demo/` directory (a runnable read-only demo for predictions and
results) was removed; the accompanying `DEMO.md` then described a directory that no longer
existed for nearly two weeks, and was deleted with the documentation update of 2026-07-29.
The old OpenAPI specification is ready as
[betting_game_api_e2_sports.yaml](betting_game_api_e2_sports.yaml) for E2.

**Did not go along with it:** [frontend/](frontend/) kept serving predictions, scores and
games, and no longer matched any endpoint. Caught up on 2026-07-29, see the entry above.

---

## Keycloak integration

**New:** OAuth2/OIDC authentication through Keycloak 23.

- Two new containers: `keycloak` (port 8090) and `keycloak-db` (PostgreSQL 16)
- The realm `betting-game` is imported automatically at startup from
  `keycloak/realm-export.json` – 3 demo users, 2 clients, the roles `user`/`admin`, the
  custom claim `participant_id`
- Backend: `Infrastructure/Auth/KeycloakService.php` and `AuthMiddleware.php`, registered in
  the DI container
- Frontend: `services/keycloak.js`, a reworked auth store, the Keycloak login,
  `public/silent-check-sso.html`, a new `.env`
- The configuration in `config/config.php` and `.env.example` was extended

**Open at the time:** `AuthMiddleware` was not yet called by `public/index.php`; a token
simulation ran there. Done with `68f9bc3` (kernel) and `00a7a95` (signature verification).

---

## PSR standards

**New:** PSR-3 (logging), PSR-11 (container), PSR-16 (cache) – in addition to the already
present PSR-4 and PSR-12.

- `Infrastructure/Logging/LoggerFactory.php` – four Monolog loggers (app, event store,
  error, CQRS)
- `Infrastructure/DI/PsrContainer.php` – a PSR-11 adapter around PHP-DI
- `Infrastructure/Cache/FileCache.php` and `RedisCache.php` – PSR-16 with TTL support
- 4 new dependencies: `psr/log`, `psr/container`, `psr/simple-cache`, `monolog/monolog`
- A new test: `tests/Unit/Infrastructure/FileCacheTest.php`

**Open:** the application logic still uses neither. The only users in production are
`KeycloakKeys` (the cache for the JWKS, since `00a7a95`) and `AuthMiddleware` (the logger).
Details in [PSR.md](PSR.md).

---

## The Vue.js frontend

**New:** a single-page application for the API.

- 6 views (login, predictions list/new/edit, scores, games), later extended by 3 admin views
- A Pinia auth store, an axios API client with interceptors, Vue Router with guards
- Its own container in the stack: a production build via Vite, served by nginx on port 3000

Details in [FRONTEND.md](FRONTEND.md).

---

## One class per file

**Rebuild:** 12 collection files with several classes each were split into 48 individual
files. No functional changes, no breaking changes – namespaces and API stayed identical.

| Before | After |
|--------|-------|
| `ValueObjects.php` | 6 files in `Domain/ValueObject/` |
| `Exceptions.php` | 8 files in `Domain/Exception/` |
| `PredictionEvents.php` | 3 files + `DomainEvent.php` |
| `RepositoryInterfaces.php` | 4 files in `Domain/Repository/` |
| `Commands.php` | 5 files in `Application/Command/` |
| `CommandHandlers.php` | 2 handler files |
| `Queries.php` | 6 files in `Application/Query/` |
| `QueryHandlers.php` | 4 files (handlers + read-model interfaces) |
| `Repositories.php` | 3 files in `Infrastructure/Persistence/` |
| `ReadModelRepositories.php` | 2 files |
| `Controllers.php` | 2 controller files |
| `HttpHelpers.php` | `Request.php`, `JsonResponse.php` |

**The benefit:** an exact PSR-4 mapping, more precise diffs, faster IDE navigation, fewer
merge conflicts.

**Imports** changed from `use …\ValueObject\ValueObjects;` (access through
`ValueObjects\ParticipantId`) to individual imports per class.

Since then the codebase has grown to **153 files** under `src/`. Two exceptions to the rule
still stand: `PsrContainer.php` and `FileCache.php` each additionally contain their exception
classes.

---

## Docker stack v2.0 – modernisation

**Replaced:** Apache with mod_php → Caddy 2.7 + PHP-FPM 8.3 (Alpine).
**Updated:** MariaDB 10.11 → 11.3.

New files:

```
docker/
├── Dockerfile.php          # custom PHP-FPM image
├── Caddyfile               # Caddy configuration
├── php-fpm.conf            # pool settings
├── php.ini                 # runtime settings
├── nginx.conf.example      # the nginx alternative
└── apache.conf             # the Apache example (legacy)
.dockerignore
```

Changes to `docker-compose.yml`: web server and PHP in separate services, a network of its
own, persistent volumes for Caddy, optimised MariaDB parameters.
New make targets: `logs-php`, `logs-caddy`, `logs-db`, `build`, `fresh`, shell access.

**Why Caddy:** automatic HTTPS, HTTP/2 and HTTP/3, simpler configuration, built-in
compression (gzip, zstd), zero-downtime reloads.
**Why PHP-FPM:** a considerably smaller image, better process management, independent
scaling, a preconfigured OPcache.

Rough figures from the switch (not measured): image ~400 MB → ~50 MB, RAM ~150 MB → ~80 MB,
latency ~8 ms → ~5 ms.

**No breaking changes** – the API stayed unchanged, and so did the URLs
(API `:8080`, PHPMyAdmin `:8081`).

**Security:** `expose_php` disabled, an Alpine base, security headers in the Caddyfile,
network isolation, PHP-FPM workers run as `www-data` (the master process runs as root, as is
usual with PHP-FPM).

---

## Docker stack – configuration errors fixed

Two misnamed directives prevented startup:

| File | Error | Cause |
|------|-------|-------|
| `docker/Caddyfile` | `unrecognized subdirective split_path` | in Caddy 2 the directive is called `split`, not `split_path` – and is not needed at all for the standard front controller |
| `docker/php-fpm.conf` | `unknown entry 'process_priority'` | the correct form is `process.priority` (with a dot) |

Additionally removed: `request_slowlog_timeout`, `slowlog`, `listen.backlog`, `access.log`,
`access.format` – all valid directives, but ones that assume a writable log directory, which
the Alpine image lacks.

As a fallback, `docker/Caddyfile.minimal`, `docker/Caddyfile.alternative`,
`docker/php-fpm.conf.minimal` came into being, along with the scripts `fix-caddy.sh` and
`fix-php-fpm.sh` (make targets `fix-caddy`, `fix-php-fpm`, `fix-all`).

Diagnosis and fallbacks: [DOCKER.md](DOCKER.md), section "Troubleshooting".

---

## Planned

**Gaps in the base version**

- [ ] A route and command for the tipp year's lifecycle (`start`, `close`) — today only
      reachable from tests, see [ARCHITECTURE.md](ARCHITECTURE.md), section 9
- [ ] An endpoint for creating a participant (self-registration is E1-01)

**Technical**

- [ ] `LoggerInterface` into the command handlers
- [ ] Cache the read models (PSR-16 exists), including invalidation
- [ ] A Redis service in `docker-compose.yml`
- [ ] Health checks in `docker-compose.yml`, a multi-stage Docker build
- [ ] Event publishing: `event_publisher` is written but drained by nobody
- [ ] Prometheus metrics, tracing, rate limiting

**Domain**

- [ ] Expansion stage E1 (self-service), expansion stage E2 (sports betting)
- [ ] Connect the frontend to the current API, or remove it
