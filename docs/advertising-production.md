# Advertising production operations

This is the canonical runbook for the existing-host PHP scheduler and Render generation service. The implementation contract is in [advertising.md](advertising.md). Local Windows supervision is a separate development facility. Production advertising was verified end to end on 18 November 2026. Future scheduled runs require their own observation.

## Release scope comes before packaging

Before preparing a package or asking Gary to upload it, state whether the change needs HTTP API files, private runner files, environment changes, a Render deployment, callback/routing changes, cron changes, or a database/schema migration. Identify the approved commits and compatible client/API/Node versions. An API upload alone does not install or update the private runner, configure credentials, activate a Render environment, or schedule work. Advertising currently requires no database migration. Future schema changes must be called out before upload and follow the existing database-release safeguards.

The parent owns release operations. Commit, push, build/package, client/API upload, Render deployment, production configuration and any migration must stay within the human's authorised scope. Existing authorisation can cover a sequence. Do not invent additional confirmation gates. State separately what was prepared, uploaded, activated and actually live-verified.

From the client repository, the combined preparation command is `npm run build:deploy`. Client-only and API-only modes are `npm run build:deploy:client` and `npm run build:deploy:api`. Every mode replaces the single local destination `C:\xampp\htdocs\WebSitesDesigns\live\theallinfamily` after staging validation. Do not create sibling or timestamped package destinations. Successful client builds advance the canonical bundled client version by exactly +0.05, once per build. API-only builds do not. Never pre-bump manually.

For an authorised combined upload, upload the approved API runtime dependencies before its entry point, then the whole client `assets/` folder to `/public_html/assets/`, and root `index.html` last. Preserve production `.htaccess`, `/api/.env`, existing hashed assets, family data, photos and logs. Do not mirror/delete remote contents or upload local state. The HTTP package excludes `bin/`, real `.env`, tests and local tooling. The private runner therefore needs its own approved installation/update. A user-owned hosting upload and a parent-owned Render/configuration operation are distinct scopes. Document who performs each before handoff.

## Deployed locations and private runner

| Purpose | Exact production location |
| --- | --- |
| HTTP API | `/home/theallinfamilyco/public_html/api` |
| Private runner | `/home/theallinfamilyco/private/allin-advertising-runner` |
| Shared durable state and private assets | `/home/theallinfamilyco/private/allin-advertising-state` |
| Render base URL | `https://the-allin-family-dynamic-adverts.onrender.com` |
| Node callback | `https://www.theallinfamily.co.uk/api/advertising/machine` |
| Host PHP CLI | `/usr/local/bin/ea-php85` |

Keep these 14 PHP files from the same approved API release in the runner, preserving relative paths.

```text
bin/advertising-tick.php
src/bootstrap.php
src/advertising.php
src/advertising/admin.php
src/advertising/assets.php
src/advertising/budget.php
src/advertising/catalogue.php
src/advertising/config.php
src/advertising/machine.php
src/advertising/publication.php
src/advertising/rotation.php
src/advertising/schedule.php
src/advertising/store.php
src/advertising/workflow.php
```

The runner root also has a host-created `.env`. Never copy the local one. Its 13 `src/` files must match the HTTP API counterparts byte for byte. The tick file must match the approved API source. Recheck release identity and file hashes after every relevant API update, without publishing configuration contents or credential hashes. Copying only the tick or all Windows tooling is insufficient.

Runner/state directories are private 0700. Runner `.env`, durable state/lock, assets and diagnostic output require private 0600 files. Confirm effective ownership/access for both HTTP and cron. The two runtimes must use the same canonical state directory, stable lock and assets. Keep state separate from runner source so updating code cannot replace content or usage. Confirm private-state retention/backup policy separately. The existing database/photo backup does not automatically include this store. Advertising-state backup coverage and restore were not verified in this release. Preserve the existing 02:15 backup cron unchanged.

## Environment matrix and activation

| Setting | HTTP PHP | Private cron runner | Render |
| --- | --- | --- | --- |
| `APP_ENV` | `production` | `production` | Not used |
| `ADVERTISING_DIRECTORY` | Exact shared private state path above | Same canonical path | Not used |
| `ADVERTISING_NODE_URL` | Exact Render base URL above | Same URL | Not used |
| `ADVERTISING_SIGNING_SECRET` | Same secret, at least 32 characters | Same secret | Same secret |
| `ADVERTISING_BRIDGE_URL` | Not used | Not used | Exact canonical callback above |
| `OPENAI_API_KEY` | Not needed | Not needed | Valid dedicated advertising-service key |
| `NODE_ENV` | Not used | Not used | `production` |
| `PORT` | Not used | Not used | Render listener setting, currently 8000 |

Preserve all unrelated production API/session/database configuration, including canonical `APP_ORIGIN`. PHP process environment overrides `.env`, including under cron. Verify effective values privately and report only comparison booleans. The runner needs neither an OpenAI key nor a database connection. Signing credentials authenticate PHP↔Node machine traffic. The provider key authenticates Node→OpenAI. They are different credentials and must never be interchangeable, returned to browser APIs, placed in client bundles, cron arguments, reports or screenshots. Administration displays status booleans rather than keys.

Render uses Node 24, Frankfurt Free plan, automatic deployment off, build `npm ci && npm run build`, start `npm start`, health `/health`. Save only stores edited environment settings. Treat saving, restarting and deploying as different operations. In the 18 November release, Save only followed by Restart did not activate the new environment in the serving instance. An explicit deployment of the approved exact commit did. After environment changes, deploy the approved SHA explicitly and verify the completed deployment and signed runtime status. Do not deploy whatever happens to be latest without checking scope. A public health response alone does not prove environment activation.

## Preflight before enabling spend

1. Keep the production service disabled or paused. A tick against an enabled empty/overdue store can buy generation immediately, even with a daily schedule.
2. Verify supported host PHP, HTTPS streams/OpenSSL, `allow_url_fopen`, JSON/hash/date, `mbstring`, image-header validation functions, flock and atomic rename. GD is not a runtime requirement. Check canonical paths, permissions, all 14 approved runner files and 13 HTTP matches. On 18 November PHP CLI was 8.5.12, memory 256M and CLI `max_execution_time=0`. Confirm again after hosting changes.
3. Check public Render `GET /health` returns 200. This can wake a sleeping Free service without a provider call.
4. In authenticated Gary Administration use Check engine credentials. Browser `GET /api/admin/advertising/status` makes signed server-to-server `POST /v1/status` with an eight-second wait. Require `engineAvailable` and `providerConfigured`. This confirms signed connection/configuration, not provider entitlement or callback success. Separately compare effective runner/HTTP configuration privately. Web status cannot validate the runner's settings.
5. Validate a replacement provider key privately with non-generation `GET https://api.openai.com/v1/models`. A 401 `invalid_api_key` is a concrete invalid-credential result. Report only HTTP status and safe error category, never key values, hashes, raw response bodies or authorisation headers. A 200/model listing still does not guarantee billing or inference entitlement. Do not substitute a paid Responses/image request for this check.
6. Verify browser `Origin`/OPTIONS requests to Render `/v1/generate` are rejected (observed 403 with no permissive allow-origin header). Browsers remain on same-origin Allin `/api`. PHP↔Render uses HMAC independently of Origin. Never relax CORS to repair a signing/provider failure.
7. Run one normal tick while disabled/paused and check `started:false`, error output, and unchanged current/configuration/usage. It is not a dry-run command and may perform bounded housekeeping. Remove temporary diagnostics after checking. Do not leave extra scheduler rows behind.

## Installed scheduler and bounded output

The installed cPanel row has schedule `* * * * *` and this command.

```sh
umask 077; /usr/local/bin/ea-php85 -d max_execution_time=360 /home/theallinfamilyco/private/allin-advertising-runner/bin/advertising-tick.php > /home/theallinfamilyco/private/allin-advertising-runner/tick-last.json 2> /home/theallinfamilyco/private/allin-advertising-runner/tick-last.error
```

The redirects overwrite private output, retaining only the latest tick instead of appending an unbounded log. Preserve `umask 077` and private permissions. Keep the existing backup row `15 2 * * *` and its command unchanged. No paid Render cron or Windows supervisor runs production.

Stable leases serialize overlapping ticks. Ensure HTTP/FastCGI/proxy/cron limits cover the selected complete workflow. Sol45 seconds, review off and image120 seconds require a 243-second PHP wait and 263-second lease. Maximum supported settings require 312/332 seconds respectively. Node response inactivity is 360 seconds and browser Prepare is 375 seconds. A PHP CLI limit alone does not establish every upstream limit. Render Free cold starts can consume deadlines and lead to a conservative pause. Minute cron means publication at the first successful tick at or after the configured time, not guaranteed execution at exactly 12:00:00.

## Configuration and normal request sequence

New stores default disabled, manual approval on and every spend/call/token/image cap zero. Paid enablement is an explicit authorised configuration operation. Use Save configuration draft then Apply saved settings, with nonzero finite daily/monthly caps and current price estimates. The deployed price estimates were checked 17 November 2026 with 30-day validity. Expired/future estimates block paid work. Recheck current supported pricing before updating dates/rates, rather than merely extending validity. Available cap headroom must cover the complete cycle, including retained unknown reservations. Do not upload local state or reset usage. Automatic publication requires manual approval off. Pause retains valid Current while stopping new work. Disable clears Current/Candidate. A freshly enabled empty store prepares immediately. A following tick can publish its approved candidate, then the daily schedule governs subsequent cycles.

Current production settings after the verified 18 November run. Enabled/unpaused, daily **12:00 Europe/London**, preparation lead 300 seconds (11:55 preparation eligibility), full-day window, idle policy keep and manual approval off. Creative settings use Sol medium/2048 output tokens/45-second timeout/retries zero, optional review off, Flare medium quality/complexity, square 1024 artwork/120-second timeout, all 15 approved features and all three layouts. Currency caps are USD10 daily/monthly. Calls 60 daily/90 monthly. Text tokens 200,000 daily/monthly. Images 25 daily/40 monthly. Preserve these decisions unless a change is authorised. Currency usage is estimated, not a provider invoice. Image reservation is not an absolute provider-charge guarantee.

Normal automatic image-enabled cycle, with review off.

1. Host cron invokes PHP tick. PHP atomically claims a job and reserves generation, releases its state lock, then signs `POST /v1/generate` to Render.
2. Node signs `POST /api/advertising/machine` with action begin. Only a successful durable grant permits its OpenAI `POST /v1/responses`. Node then settles usage through the same signed callback.
3. Node requests the image grant and begins it through the callback, calls OpenAI `POST /v1/images/generations`, settles usage, then uploads the paired JPEG through signed `POST /api/advertising/machine/image`.
4. PHP validates the finished result and stores Candidate. A later due cron tick atomically publishes it without another provider call. Home GET metadata/image requests retrieve the paired publication. They do not generate.

This successful cycle normally uses two provider calls and one image. Optional review and retries need additional independently reserved calls. Never repeat a begun grant or force publication by editing JSON.

## Diagnosis and safe recovery

Read the latest private tick output/error, Gary admin status/usage/audit and safe Render log categories. `started:false` can mean disabled, paused, not due, blocked or a publication-only tick. Inspect authoritative status rather than treating it as failure. `providerConfigured` means presence, not key validity. Node reports safe categories such as `provider_http_error`, `provider_rate_limit`, `provider_transport_or_json`, `provider_usage_invalid`, `advert_validation` and `bridge_or_engine`. Do not log provider bodies/prompts or secrets.

For callback failures inspect host/WAF access status for the machine path. 401 suggests signature/time/configuration mismatch, 409 a fenced grant/job or state mismatch, 403 Origin/WAF, 503 storage/maintenance. These are diagnostic leads, not definitive causes. Confirm canonical www callback/no redirects and identical HTTP/runner/Render signing configuration. The signed path is mounted-relative `/advertising/machine`, while its network URL includes `/api`. Public health and web signed status do not establish this reverse callback path.

Unknown outcomes pause and preserve conservative reservations. Keep paused while resolving the cause, retain counters/current and respect `blockedUntil`, lease expiry and backoff. After correction and activation, reload authoritative status and use normal Resume within authorised scope. Never clear state, refund counters manually, replay grants or bypass fences. Metadata-only grant flags can distinguish boundaries. Begun false means this job could not have called its provider. Begun true means authorised, not proof of a transmitted call. Known settled usage indicates a provider response. Begin/settle do not create individual audit entries. UI working can include a blocked period after the actual lease has cleared.

## Verified production baseline — 18 November 2026

Approved source commits were Node `53a5ec000f27429cb8fa7f3658a6bb7bac28af6b`, API `a566ce81153285e6c95e323bc33f2787d1f72ffe` and client `a0e26292e0d3757e70808607bba15ff8b2ef4281`. The deployed client build displayed 0.40. These identify the historical release, not future deployment targets.

Two initial provider attempts failed with `provider_http_error`. Independent non-generation key checks returned 401 `invalid_api_key`. Their conservative reservations were retained. Within the authorised configuration scope, the existing dedicated advertising-service key previously verified locally was validated with a non-generation 200 result and used on Render. No signing credential rotation was needed. An explicit deployment of the approved Node commit became live at 19:01:41 UK.

Normal cron claimed generation at **19:04:01**, stored Candidate at **19:04:32**, and automatically published at **19:05:01 UK**. No manual Prepare/Approve/Publish was used. Authenticated Home displayed the Polls poster, headline “Let the family choose”, decoded ice-lolly artwork and working Open polls CTA. The CTA opened `/my-space?view=family&tool=polls`. No family content was created or changed. This was desktop verification, not a new mobile/responsive QA claim.

Final configuration revision/draft 3 was enabled/unpaused with no active job and next eligible publication **19 November 2026 at 12:00 Europe/London**. That is verified future configuration. Tomorrow's actual run was not observed. UTC day/month counters showed four calls, 53,371 text tokens, one image, 1,982 image tokens and USD0.336720 estimated usage, including both failed conservative reservations. Do not interpret this as invoiced charges or reset the counters. The successful hosted cycle proves the observed run, not an uptime guarantee for future cold starts or scheduled dates.
