# Fuel Prices — authenticated PHP integration

The human selected direct GOV.UK Fuel Finder integration inside this PHP backend,
superseding the shared LiveNotice API proposal. The React widget calls same-origin
PHP. Searches read a private national snapshot and use either the member's
Weather town coordinates or a postcode resolved through Postcodes.io. They never
authenticate to Fuel Finder or start bulk import.
[Importer operations](fuel-finder-import.md) covers the single scheduled writer,
credentials, provider limits and deployment prerequisites.

## HTTP contract

`POST /fuel-prices` requires the existing family session, exact permitted origin
and CSRF token. Send JSON `{ "postcode": "SW1A 1AA", "fuel": "E10" }`.
Fuel defaults to E10 only when absent; the other accepted value is
`B7_STANDARD`. Postcode is trimmed, limited to twelve bytes, stripped of whitespace,
uppercased and format-checked before any lookup. Unknown body fields and query
parameters are rejected. Do not put a postcode in a URL or usage event.

Success is `{ "checkedAt": "...", "stale": false, "data": [...] }`.
Every row contains `id`, `name`, `postcode`, `distanceMiles`, `pencePerLitre`
and `effectiveAt`. The top-level price fields on a row describe the selected grade.

- With no `radiusMiles`, the response contains up to ten stations within ten
  straight-line miles, sorted by price, then unrounded distance, then stable ID.
  Distances are rounded to one decimal after sorting.
- For Quickscan, include `radiusMiles` as one of the JSON integers `1`, `3`, `5`,
  `10` or `20`. The response contains every station with the selected grade
  within the inclusive straight-line radius. Rows are sorted by unrounded distance,
  then stable ID. Distances are rounded to four decimals after filtering and sorting.
  Each row also contains `prices`, keyed by each available grade (`E10` or
  `B7_STANDARD`), with `pencePerLitre` and `effectiveAt` per grade. Missing grades
  are omitted. Quickscan handles display sorting, summaries and paging locally.

No matching supported price is a successful empty array. Prices are pence per
litre. `effectiveAt` describes that price, while `checkedAt`
describes the completed national import. Results are stale at exactly fifteen
minutes and cannot be served at sixty minutes. Eligibility is rechecked after
the postcode lookup so a slow lookup cannot extend snapshot life.

### Weather town

Send `{ "useWeatherTown": true, "radiusMiles": 5, "fuel": "E10" }` to search from
the authenticated member's Weather town. The same integer radius choices apply.
Town searches require an active, visible, owner-private Fuel Prices installation.
The server reads the member's Week Ahead preference for each request. The usual
Guildford default applies until a member saves preferences. A saved null town
means Weather is off. The request accepts only the three fields shown above.
The server uses stored coordinates directly, without calling a geocoder.

The `E10` and `B7_STANDARD` responses add `town: { id, label }` to the radius
response. For Home, use `fuel: "both"` and read
`{ town: { id, label }, checkedAt, stale, lowest: { E10, B7_STANDARD } }`.
Each lowest price is computed independently across the full radius and is null
if that grade is unavailable. The Home response contains only these summary
fields. Both responses omit town coordinates. All search modes share the same
session backoff, and responses use `Cache-Control: no-store`.

### Errors

Errors preserve Allin's flat `{ "error": "message", "code": "code" }` shape:

| HTTP | Code | Meaning |
| --- | --- | --- |
| 400 | `validation_error` | Invalid postcode, grade or radius, unknown fields, or query parameters |
| 404 | `postcode_not_found` | Geocoder explicitly reports unknown postcode |
| 404 | `fuel_not_installed` | Weather town search without an active, visible, owner-private Fuel Prices installation |
| 422 | `fuel_town_unset` | Weather town disabled for the authenticated member |
| 503 | `fuel_not_configured` | Missing or unsafe private snapshot path |
| 503 | `fuel_warming_up` | No usable snapshot and a refresh status less than five minutes old |
| 503 | `fuel_unavailable` | Missing/invalid/expired snapshot or unusable postcode or Weather town coordinates |
| 429 | `rate_limited` | Ten valid search attempts already used within this session's sixty-second window |

429 and 503 include numeric `retryAfterSeconds` and matching `Retry-After`.
Warm-up uses ten seconds; ordinary unavailable/configuration uses sixty seconds;
rate limiting reports the remaining session window. Invalid request bodies are
rejected before consuming a search attempt. A small burst supports ordinary
postcode/grade changes. The client should stop abandoned searches and use
user-controlled retry. Authentication/CSRF/method/body-type errors retain the
existing app-wide contract. No response reflects the submitted postcode or
upstream failure body in an error message.

Geocoding uses only `https://api.postcodes.io/postcodes/{normalizedPostcode}`:
TLS verification, HTTPS protocol restriction, no redirects/retries, two-second
connection/four-second total timeout and 64 KiB maximum response. Returned numeric
coordinates are bounded and finite, and the response's postcode must match the
requested canonical postcode. The postcode is necessarily shared with
Postcodes.io; this is not a government feed request. Searches are not recorded in
family activity, widget settings, database history or routine application logs.
The existing usage service stores allowlisted page categories, never bodies or
query strings. Hosting access-log privacy remains an operational verification.
The official [Postcodes.io lookup contract](https://api.postcodes.io/docs/api/lookup-postcode/)
was checked on 14 December 2026; unknown/invalid postcodes return404.

## Personal widget installation

Reuse existing `family_widgets` with unrestricted VARCHAR kind `fuel-prices`,
fixed title `Fuel Prices` and visibility `private`; no migration or search-history
table. `POST /widgets/add` takes exactly these three fields plus UUIDv4
`requestKey`. The shared owner-row transaction lock enforces the existing
thirty-widget active limit and one active Fuel Prices installation per owner.
Same-key replay and another install while active return the same snapshot.
Replaying a removed installation's original key cannot recreate it; reinstall
requires a fresh key. `/widgets` returns the existing shape with empty
`meals`, `spins` and `publications` arrays for this kind.

`POST /widgets/remove` takes its ID/version, enforces owner and optimistic version,
soft-deletes and increments version. An exact repeated removal is acknowledged
without another activity entry; a stale write cannot remove a replacement ID.
The client retains its normal twenty-second delayed-delete Undo before calling
this route. Editing, family visibility, hiding and gameplay actions are rejected
for this widget. Neither administrators nor other members can manage/read this
private installation. Postcode search access requires the family session.
The owner's visible private installation also enables Weather town searches.
Only generic installation/removal metadata enters activity, never postcodes.

## Shared snapshot schema and ownership

`src/fuel-snapshot.php` is the common pure validator/reader/path boundary. Its
schema is `{schema:1,checkedAt:UTC,stations:[{id,name,postcode,latitude,longitude,
prices:{E10?:{pencePerLitre,effectiveAt},B7_STANDARD?:{...}}}]}`. UTC timestamps use
three to six fractional digits; effective microseconds are retained. Root/station/
price unknown fields are rejected, as are duplicates, invalid coordinates/prices,
future times, zero usable stations and more than20,000 stations. Reading is bounded
to8,000,000 bytes. Freshness is distinct from structural validation.

`FUEL_FINDER_SNAPSHOT_FILE` is an absolute private path outside `htdocs`,
`public_html`, `wwwroot` and the API checkout. Stream URLs, UNC and symlink paths
are rejected. The importer may create the private directory; HTTP reads never
create it. Web `loadConfiguration` reads only this path. OAuth client ID/secret
are loaded only by the CLI importer; their quoted blank template fields are not
browser configuration. Public PHP needs only snapshot/status read permission.
Snapshot data contains public stations/prices and no tokens or search postcodes.
Status lives at `<snapshot>.status.json` with only schema/state/updatedAt.

## Local synthetic checks and limits

```powershell
C:/xampp/php/php.exe tests/fuel-prices-unit.php
node --test tests/fuel-prices.test.mjs
node scripts/php-quality.cjs lint
node scripts/php-quality.cjs format
node scripts/check-syntax.cjs
```

Pure search checks inject a geocoder and clock. HTTP checks use marked disposable
DB data and a local synthetic snapshot for Weather town results. They cover
session/CSRF/input/warm-up/backoff/private installation and removal retries,
the default/saved/disabled Weather town, and station results and grade minima
without provider calls. The installation race uses two independent writers with
different request keys and a third connection holding the owner row. Both
writers return the same private Fuel Prices installation and the active total
remains at thirty. Importer tests independently check the file lock and that
failed refreshes preserve the previous complete snapshot bytes. Pure search
checks cover both modes, legacy compatibility, all radii, selected-grade membership,
optional grade prices, full-precision distance cutoffs, empty results, corrupt snapshots,
future/expiry/freshness boundaries and expiry while geocoding. The HTTP fixture
reuses the existing guarded schema and must run sequentially with other suites
using it. Temp snapshot/status files are scoped to the test directory and removed.

PHP_CodeSniffer checks all authored PHP for the configured static rules. PSR12
checks complete new fuel PHP modules/CLI/tests and the previously scoped repair
files. Existing index/widgets/bootstrap integration additions follow their owning
style and remain subject to full lint/native/source review; their unrelated
legacy PSR12 debt is not silently reformatted or claimed clean. The lead expressly
approved this bounded formatting scope. No full-repository format claim is made.

Actual hosted connectivity, credentials/provider permission, attribution/reuse
conditions, durable backup coverage, scheduler installation and takeover from any
original importer require separate authorised operational verification. Synthetic
tests do not establish production availability.
