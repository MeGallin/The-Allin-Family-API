# Fuel Finder importer

The existing PHP API reads a complete private national snapshot; browser searches
never start a bulk import. `bin/fuel-finder-refresh.php` is the nominated CLI writer.
It authenticates directly with GOV.UK Fuel Finder, walks forecourts and prices
sequentially, joins by `node_id` and publishes only a fully validated snapshot.
There is no new Node service, database migration or runtime dependency.

## Private configuration and running

Configure the API's private `.env` or the CLI process environment. Process values
override the file. Credentials are loaded only by the CLI importer; the web
configuration receives the snapshot path alone.

```dotenv
FUEL_FINDER_CLIENT_ID=""
FUEL_FINDER_CLIENT_SECRET=""
FUEL_FINDER_SNAPSHOT_FILE="C:/Users/garya/AppData/Local/TheAllinFamily/FuelFinder/snapshot.json"
```

Use the already issued OAuth client ID/secret, not portal login credentials.
Quote values, especially punctuation such as `;` and `#`; values are trimmed.
Do not publish credentials, tokens, raw provider responses or environment files.
Do not point at another project's secret file. Before enabling an importer with
the same credentials, stop the original importer or agree a provider-approved
separate credential/cutover arrangement. The file lock coordinates writers sharing
this snapshot path, not a different application or host.

From the API root, an explicitly authorised real local refresh is:

```powershell
& C:/xampp/php/php.exe bin/fuel-finder-refresh.php
```

Output contains only a safe state, and on success the completed timestamp and
station count. `ready` publishes; `fresh`, `busy` and `backoff` make no upstream
requests. Missing credentials return `not_configured`. `failed` preserves the old
snapshot. `failed`/`not_configured` exit 1; configuration/path failures emit a generic
error and exit 1. Do not clear good snapshots or bypass backoff to force retries.

The filename must be an absolute private path outside all web roots. Its parent
may be created by the CLI with private permissions; web reads create nothing.
Production needs a persistent writable private directory, HTTPS/cURL access,
private environment configuration and one nominated minutely CLI scheduler.
This implementation does not install a cron entry or local scheduled task. A cron
runner must include `bootstrap.php`, `fuel-snapshot.php` and
`fuel-finder-import.php` from the same reviewed API revision, along with its CLI
entrypoint and private configuration. Normal public API uploads may omit private
CLI runners/configuration, so arrange those separately before a release. No
production migration or CORS change is required for the same-origin API.

## Refresh and persistence contract

- Refresh when the complete snapshot is at least 900 seconds old. A failed
  refresh writes a sanitized sibling `.status.json` marker and backs off for 60
  seconds. Reader policy labels data stale at 900 seconds and stops serving it
  at 3600 seconds. Prices retain their individual effective timestamps.
- Acquire the stable sibling `.lock` exclusively and without waiting before any
  authentication request. Hold it throughout import/publication; release it on
  success, error and early return. A crashed process releases the OS lock.
- Fixed HTTPS endpoints only: token POST `/api/v1/oauth/generate_access_token`,
  then GET `/api/v1/pfs?batch-number=N`, then GET
  `/api/v1/pfs/fuel-prices?batch-number=N`. No redirects or parallel requests.
  Each response is capped at 4,000,000 bytes, each request at 15 seconds and the
  full feed import at five minutes. Each feed has at most 40 batch requests and
  at most 500 records per batch. Only a 404 after usable rows terminates a feed;
  a short page does not. Empty, malformed or wholly unusable pages fail.
- Missing/duplicate forecourt IDs fail the import. Closed stations and stations
  without usable text/coordinates are excluded. IDs are capped at 200 bytes,
  station names at 200 bytes, postcodes at 12 bytes; coordinate values must be
  finite numeric values. Price rows without usable IDs/arrays can be skipped;
  repeated rows merge by ID. Only E10 and B7_STANDARD prices from 50 to 500
  pence/litre are accepted. Reject invalid/future effective timestamps, rank by
  actual instant including offsets/subseconds, and retain the first price on a
  tie. Canonical UTC timestamps preserve up to six fractional digits.
- Shared schema version 1 contains only `schema`, `checkedAt` and `stations`.
  Stations contain ID/name/postcode/coordinates and one or both supported prices
  with effective timestamps. Validation rejects unknown fields and duplicate IDs.
  The snapshot is capped at 8,000,000 bytes and 20,000 stations. No credentials,
  bearer tokens or search postcodes are stored.
- Write an exclusive private temporary file beside the destination, flush it,
  fsync where available, then rename atomically. A failed fetch, join, validation
  or publication leaves the preceding snapshot intact. Successful snapshot
  publication remains authoritative if the optional ready-status write fails.
  Readers need no writer lock and see either complete generation.

An interrupted import leaves a bounded `refreshing` marker; the reader only calls
it warming up while that marker is recent. The next nominated CLI invocation may
retry after the OS lock is released. A normal failure becomes `failed`; it does
not replace saved prices or silently launch an immediate retry. The importer
removes its own temporary output on ordinary error paths; hard process/OS failure
may leave an unreferenced random `.tmp` file. Inspect ownership before cleanup.

## Offline verification

```powershell
& C:/xampp/php/php.exe tests/fuel-import-unit.php
node scripts/php-quality.cjs lint src/fuel-finder-import.php bin/fuel-finder-refresh.php tests/fuel-import-unit.php
node scripts/php-quality.cjs format src/fuel-finder-import.php bin/fuel-finder-refresh.php tests/fuel-import-unit.php
```

The importer suite uses injected transport/clock, synthetic credentials and unique
private temporary directories. It makes zero provider calls. It covers separate
pagination, ID joins, duplicate/invalid rows, closure, grades/units, timestamp
precision/ties, failure preservation/backoff, writer exclusion, request/import/
snapshot bounds, safe auth projections and quoted INI grammar. Ordinary test
cleanup removes exact owned files/directories. It does not open the real `.env`,
operate on saved family data, install a schedule or prove production hosting.

Real provider verification, permitted reuse/attribution, hosting connectivity,
credential ownership/cutover, scheduled refresh and the next scheduled run need
separate authorised observed evidence before release. Attribute the displayed
data to GOV.UK Fuel Finder and preserve saved/stale and straight-line-distance
labels in the consuming interface.
