# Smoke Testing

The `smoke` suite is every PHPUnit test under `tests/Smoke/`, run over HTTP against the served runtime copy. It has two parts.

## Page Allowlist

`PublicPagesSmokeTest` requests each `smoke_pages` entry (`id`, `query`) of the case through `index.php`. A page fails on:

- a non-`200` status
- a PHP fatal error, parse error, warning, notice, or deprecation in the response
- a PHP issue newly written to the PHP error log (`/var/log/php/error.log`)

A failure is reported with the page id, query, status, a response snippet, and an Apache log excerpt.

## Page-Level Tests

The remaining classes pin logic that lives in page files rather than `lib/`, so the in-process suites cannot reach it. Current themes:

- output escaping of reflected parameters and stored names, anonymous and logged in
- cross-event checks, where an id from another event must be refused
- rights checks before a page acts
- `AccountEnrollmentSecurityTest`: all-event statistics require a superadmin; enrollment checks the target event's open, read-only, and private flags; disabled registration rejects token-bearing POSTs while issued confirmation links remain usable; the SLKL case checks license-ID escaping and protects it from non-superadmin edits
- `ScoringPairsPageTest` checks the shared-game column on team and club cards, club scope, and the populated overall and by-type scoring-pair and Marathon tables.
- page content includes gameplay replay, standings, team cards, series status and roster statistics filtered by event visibility
- `ScoreTapFlowTest` checks that manual halftime stays in the session until the scorer confirms the restart. `ScoresheetPageTest` covers Callahan entry and stale opening ratios.
- `SpiritkeeperPageTest` checks where the return link appears before and after a successful submission.
- `ExportSchedulePluginTest` checks the schedule download form, JSON attachment, seeded teams, reservations, game results and unknown-event response.
- plugins and admin pages run as the fixture superadmin: `SimulateEventPluginTest` generates and deletes a small event (its token, range and delete-guard rules), `SelectTeamsPageTest` pins the team editor's unknown-division warning and list markup
- `ExportSchedulePluginTest` verifies the optional schedule-export plugin when the tested SUT contains `plugins/export_schedule.php`. Older or parallel SUT branches without that plugin skip these cases.
- login-gated editors such as `ScoresheetPageTest` and `ScoresheetHistoryPageTest`, which log in as the fixture superadmin and restore any rows they change

Rules for these tests:

- Assert only locale-independent output (ids, CSS classes, links, injected markers), because `config-overrides` renders in `fi_FI`.
- Flush the persistent cache before each request that should see a DB write.

To test a change that lands while the page is still validating a request, stall the request at a known query: hold `LOCK TABLES <table> WRITE` on a second connection, send the POST over a raw socket, poll `information_schema.PROCESSLIST` until the page's query is `Waiting%`, write the competing change, then `UNLOCK TABLES` and read the response. `ScoresheetPageTest::testChangeLandingDuringValidationIsAConflict` is the reference.

Failures are classified `smoke_http_runtime_failure`. Use `crawl` for broad discovery rather than growing the allowlist into a crawler.
