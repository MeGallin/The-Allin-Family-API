# Backend process adoption — 13 December 2026

## Current authorised repair phase

Gary subsequently authorised real lint/format tooling, API-01 snapshot repair,
API-02 advertising eligibility repair and isolated local verification. This page
describes that current scope; the final section labels the earlier blocked
adoption results as history. No release, runtime upgrade, production/provider
call or real-data test is authorised by this repair phase.

Pinned PHP_CodeSniffer/PHPCBF **4.0.4** are development tools, compatible with the
installed PHP 8.0 CLI and verified by execution. Their official release URLs and
SHA-256 byte identities are recorded in `scripts/backend-tools.json`. Install or
verify the exact bytes with `node scripts/php-quality.cjs install`; this is the
only quality command that can download tools. PHARs live under ignored
`.local/backend-tools`, are never deployment/runtime inputs and must not be added
to Git. Hashes bind the downloaded release bytes, not a vendor signature claim.

`node scripts/php-quality.cjs lint` uses `phpcs.xml` on all authored PHP in
`index.php`, `router.php`, `src/`, `bin/` and `tests/`. These are reviewed token
correctness/safety sniffs, not interprocedural type analysis or a security proof.
`node scripts/php-quality.cjs format` checks PSR12 on complete materially changed
PHP files and new PHP fixtures listed in `phpcs-format.xml`; unrelated legacy
formatting is explicitly outside this bounded repair. The standalone executable
expiry test legitimately defines fixture helpers then executes them, so only
that exact file has a PSR1 side-effects exception. Production reusable modules
retain the rule. `fix` is an explicit source-mutating formatter command; lint and
format are read-only.

Ready passed before runtime edits, candidate
`c1caaf5a9aca467450064fbaa77b7d86ffd86c754a1c661d3ff61f6af9ee1259`
(186 files). Initial full lint exposed 13 warnings: nine mixed-line-ending files
and four loop-condition function calls. Gary authorised LF normalisation under
existing `.gitattributes` and minimal loop repairs. Nine LF-only normalisations
add no semantic diff. Nonograms hoists an immutable answer length; backup path
traversal, release ancestor checks and a synthetic readiness wait use equivalent
while loops that reevaluate their original dynamic guards. Full lint then passed
with zero errors/warnings. Independent review must inspect those operational
deltas; no real backup/release operation ran.

API-01 now hashes the exact once-serialized JSON snapshot for Memories, Polls,
Widgets and owner-private Notes, salted by domain and authenticated owner ID.
The same bytes are emitted for 200; unchanged bodies still yield empty 304.
Time-dependent poll cutoff projections participate. These four domains rebuild
their snapshot on conditional reads; this deliberately trades their former cheap
MAX-ID shortcut for correctness without extra full copies or database schema
changes. Calendar/Shopping retain the existing serialized audit-clock shortcut
and validator bytes. Authentication still precedes every conditional response.

`node --test tests/snapshot-response.test.mjs` uses the documented token-owned
disposable regression database, two independent writer connections and actual
HTTP reads. All four out-of-order commit cases failed before repair (stale 304),
then all seven cases passed after repair, including unchanged reads, owner/auth
boundaries, cutoff-only changes and Calendar/Shopping. Each run verified owned
fixture teardown. Run sequentially with other suites sharing that fixed schema.
API-02 implementation and its synthetic tests belong to `/root/cody_api_expiry`.
Final independent review and formal same-candidate acceptance remain separate.

The local API runtime repairs are separate from the client request-timeout
follow-up. Commit, build/package, upload, migration and production operations
remain outside this assignment.

## Inputs and ownership

Implementer task `/root/cody_api_readiness` read workspace `AGENTS.md`, `memory.md`,
`agents/Cody.md`, `agents/Reviewee.md`, API README and tests README, the global
development cycle/skill assignments, task-assessment and api-regression-review,
and the authoritative backend v2.3/professional v2.4 standards. Workspace is
`C:/Users/garya/OneDrive/Documents/ChatGPT/The Allin Family`. The parent owns
coordination/handoff/memory; Reviewee owns independent technical acceptance.
Existing `.env.example`, `docs/advertising.md` and `docs/advertising-production.md`
edits are preserved. The architecture describes actual procedural PHP boundaries;
it does not declare a refactor or infer compliance from a checklist.

The contract uses `backend.changeType: "behavior"` for the actual snapshot and
advertising repairs and their executable tooling/tests. It maps API and
persistence effects explicitly; no change to authentication or record-access
policy is intended. Its current flags and test scenarios describe the repaired
candidate. At initial tooling adoption, the same enum was necessary because
documentation/configuration scope rejects `.cjs` source, but that historical
tooling-only declaration no longer describes the runtime repair scope.

## Actual commands

Run from the API root:

```powershell
node scripts/php-quality.cjs install
node scripts/php-quality.cjs lint
node scripts/php-quality.cjs format
node scripts/check-syntax.cjs
node scripts/backend-standards-preflight.cjs ready --project "C:/xampp/htdocs/WebSitesDesigns/developments/theallinfamily-r2/api" --require-backend
node scripts/backend-standards-preflight.cjs snapshot --project "C:/xampp/htdocs/WebSitesDesigns/developments/theallinfamily-r2/api" --require-backend
node scripts/backend-standards-preflight.cjs accept --project "C:/xampp/htdocs/WebSitesDesigns/developments/theallinfamily-r2/api" --require-backend
```

The syntax command only invokes PHP/Node parsers, recursively excluding private
state, Git and dependency directories. It never loads application or test modules.
It checks PHP and JavaScript; PowerShell/SQL are inventory/review inputs and have
no native compile claim. `PHP_BINARY` can select an explicitly approved executable;
Windows default is `C:/xampp/php/php.exe`. This machine reported PHP 8.0.0 and
Node 22.18.0. The copied gate wrapper and shared core come unchanged from the
portable framework's `scripts/` directory. Source data under `src/daily-word-data`
and operational launchers are part of the inventory; `.local` must never be read
into evidence. No evidence/acceptance file is fabricated.

## Current limits and acceptance requirements

- Pinned lint and format commands are configured and readiness has passed.
  PHP `-l` remains syntax validation only. PHPStan was considered during initial
  adoption but was not installed; the actual static coverage is the reviewed
  PHP_CodeSniffer token rule set above. The format result applies only to the
  complete changed PHP files listed in `phpcs-format.xml`, not all legacy PHP.
- PHP 8.0 is absent from the official supported-branches list. Runtime upgrade,
  hosting compatibility and production runtime identity remain separate pending
  work; no runtime was upgraded here.
- `accept` requires actual same-candidate command artifacts, complete rule/source
  inventory and independent Reviewee evidence. Passing fixtures do not supply it.

Official references checked 13 December 2026:
[PHP support](https://www.php.net/supported-versions.php),
[PDO prepared statements](https://www.php.net/manual/en/pdo.prepared-statements.php),
[PHP_CodeSniffer](https://github.com/PHPCSStandards/PHP_CodeSniffer).

## Safe initial behaviour exercise

```powershell
node --test tests/regression.test.mjs
```

Safety was traced through `tests/support/environment.mjs` and
`tests/support/regression-fixture.php`: local host/port guards, an admin connection
without a selected family schema, exact disposable `theallinfamily_regression_test`
schema, per-run ownership token stored privately and in the schema, least-privilege
runtime account, loopback HTTP worker and scoped session/photo paths. Cleanup
requires matching token/name/path guards and refuses unknown files. The parent
reported 36/36 passing and verified teardown on 13 December; this is parent-run
behaviour evidence, not a claim that Cody executed it.

Do not automatically run every `tests/*.php` file. Preview/relocation helpers can
operate on real local advertising state. Inspect each suite's dependencies and
side effects first; real provider calls are outside scope.

Keep legacy `node tests/run-auth.mjs` pending safety review: its fixed-name
`tests/fixture.php` has no per-run database ownership token, setup begins before
the runner's `try/finally`, and HTTP fetches have no request deadline. These are
concrete harness limitations for Reviewee, not application authentication defects.
The documented fixture uses synthetic accounts, but its guards are weaker than
the regression harness. Do not clear a stale fixture blindly.

No services, browser tabs or external connections were created for tooling work.

## Historical initial adoption results — before authorised repairs

On 13 December 2026, Cody ran `node scripts/check-syntax.cjs`: exit 0,
124 PHP/JavaScript files checked, zero failures. At that stage `ready` with the
absolute API root exited 1: `Missing mandated lint command.` Lint/format tools
had not yet been installed, and no runtime repair had been made. Those were
historical blockers, resolved by the pinned tooling/current repair phase above.
`git diff --check` passed. SHA-256 comparisons confirmed both copied portable
gate files match their source bytes. Subsequent syntax checked 128 files with
zero failures. Formal same-candidate acceptance still requires its own current
command artifacts and independent review; these historical observations do not
supply it.
