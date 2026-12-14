import { before, after, it } from "node:test";
import assert from "node:assert/strict";
import { createHmac } from "node:crypto";
import { execFile } from "node:child_process";
import { promisify } from "node:util";
import {
  mkdtempSync,
  writeFileSync,
  unlinkSync,
  rmdirSync,
  existsSync,
  readFileSync,
} from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";
import { startEnvironment, key } from "./support/environment.mjs";

let env;
const directory = mkdtempSync(join(tmpdir(), "allin-fuel-http-"));
const snapshot = join(directory, "snapshot.json");
before(async () => {
  env = await startEnvironment({ fuelSnapshotFile: snapshot });
});
after(async () => {
  await env?.stop();
  if (existsSync(snapshot + ".status.json"))
    unlinkSync(snapshot + ".status.json");
  if (existsSync(snapshot)) unlinkSync(snapshot);
  rmdirSync(directory);
});
const draft = () => ({
  kind: "fuel-prices",
  title: "Fuel Prices",
  visibility: "private",
  requestKey: key(),
});
const townSearch = { useWeatherTown: true, radiusMiles: 1, fuel: "both" };
const runPhp = promisify(execFile);

it("search is authenticated, POST-only and CSRF/origin protected", async () => {
  const anonymous = await env
    .client()
    .request("/fuel-prices", { postcode: "SW1A 1AA" });
  assert.equal(anonymous.status, 403); // Global POST CSRF runs before route authentication.
  const visitor = env.client();
  const noAuth = await visitor.request("/auth/session");
  assert.equal(noAuth.status, 200);
  assert.equal(
    (await visitor.request("/fuel-prices", { postcode: "SW1A1AA" })).status,
    401,
  );
  assert.equal((await env.owner.request("/fuel-prices")).status, 405);
  assert.equal(
    (
      await env.owner.request("/fuel-prices", townSearch, {
        "X-CSRF-Token": "",
      })
    ).status,
    403,
  );
  assert.equal(
    (
      await env.owner.request(
        "/fuel-prices",
        { postcode: "SW1A1AA" },
        { Origin: "https://other.invalid" },
      )
    ).status,
    403,
  );
});

it("rejects malformed/extra fields and never accepts a postcode query string", async () => {
  for (const body of [
    {},
    { postcode: 42 },
    { postcode: "wrong" },
    { postcode: "SW1A1AA", fuel: "E5" },
    { postcode: "SW1A1AA", fuel: null },
    { postcode: "SW1A1AA", radiusMiles: null },
    { postcode: "SW1A1AA", radiusMiles: "5" },
    { postcode: "SW1A1AA", radiusMiles: 2 },
    { postcode: "SW1A1AA", radiusMiles: 21 },
    { postcode: "SW1A1AA", radiusMiles: true },
    { postcode: "SW1A1AA", radiusMiles: [] },
    { postcode: "SW1A1AA", ownerId: 2 },
  ]) {
    const result = await env.owner.request("/fuel-prices", body);
    assert.equal(result.status, 400);
    assert.equal(result.data.code, "validation_error");
  }
  assert.equal(
    (
      await env.owner.request("/fuel-prices?postcode=SW1A1AA", {
        postcode: "SW1A1AA",
      })
    ).status,
    400,
  );
});

it("uses flat unavailable/warm-up errors and bounded Retry-After without importing or geocoding", async () => {
  const unavailable = await env.owner.request("/fuel-prices", {
    postcode: "SW1A 1AA",
  });
  assert.equal(unavailable.status, 503);
  assert.equal(unavailable.data.code, "fuel_unavailable");
  assert.equal(unavailable.data.retryAfterSeconds, 60);
  assert.equal(unavailable.headers.get("retry-after"), "60");
  writeFileSync(
    snapshot + ".status.json",
    JSON.stringify({
      schema: 1,
      state: "refreshing",
      updatedAt: new Date().toISOString(),
    }),
  );
  const warming = await env.owner.request("/fuel-prices", {
    postcode: "sw1a 1aa",
    fuel: "B7_STANDARD",
    radiusMiles: 20,
  });
  assert.equal(warming.status, 503);
  assert.equal(warming.data.code, "fuel_warming_up");
  assert.equal(warming.data.retryAfterSeconds, 10);
  assert.equal(warming.headers.get("retry-after"), "10");
  assert.equal(warming.headers.get("cache-control"), "no-store");
  assert.equal(typeof warming.data.error, "string");
  assert.equal(JSON.stringify(warming.data).includes("SW1A"), false);
});

it("allows a small search burst then returns a session-bound backoff", async () => {
  const client = await env.client().login("member");
  const invalid = await client.request("/fuel-prices", {
    postcode: "SW1A1AA",
    radiusMiles: 2,
  });
  assert.equal(invalid.status, 400);
  for (let count = 0; count < 10; count++) {
    assert.equal(
      (
        await client.request("/fuel-prices", {
          postcode: "SW1A1AA",
          fuel: count % 2 ? "E10" : "B7_STANDARD",
          radiusMiles: count % 2 ? 1 : 20,
        })
      ).status,
      503,
    );
  }
  const limited = await client.request("/fuel-prices", { postcode: "SW1A1AA" });
  assert.equal(limited.status, 429);
  assert.equal(limited.data.code, "rate_limited");
  assert.ok(
    limited.data.retryAfterSeconds > 0 && limited.data.retryAfterSeconds <= 60,
  );
  assert.equal(
    limited.headers.get("retry-after"),
    String(limited.data.retryAfterSeconds),
  );
});

it("installs one private Fuel Prices widget, keeps retries safe and excludes family/admin views", async () => {
  const body = draft();
  const first = await env.owner.request("/widgets/add", body);
  assert.equal(first.status, 200);
  const widget = first.data.widgets.find((item) => item.kind === "fuel-prices");
  assert.ok(widget);
  assert.equal(widget.visibility, "private");
  for (const field of ["meals", "spins", "publications"])
    assert.deepEqual(widget[field], []);
  for (const again of [body, draft()]) {
    const result = await env.owner.request("/widgets/add", again);
    assert.equal(result.status, 200);
    assert.equal(
      result.data.widgets.filter((item) => item.kind === "fuel-prices").length,
      1,
    );
    assert.equal(
      result.data.widgets.find((item) => item.kind === "fuel-prices").id,
      widget.id,
    );
  }
  for (const client of [env.member, env.admin]) {
    assert.equal(
      (await client.request("/widgets")).data.widgets.some(
        (item) => item.id === widget.id,
      ),
      false,
    );
    assert.equal(
      (
        await client.request("/widgets/remove", {
          id: widget.id,
          version: widget.version,
        })
      ).status,
      404,
    );
  }
  assert.equal(
    (
      await env.owner.request("/widgets/edit", {
        id: widget.id,
        version: widget.version,
        visibility: "family",
      })
    ).status,
    422,
  );
  assert.equal(
    (
      await env.owner.request("/widgets/remove", {
        id: widget.id,
        version: widget.version + 1,
      })
    ).status,
    409,
  );
  const removed = await env.owner.request("/widgets/remove", {
    id: widget.id,
    version: widget.version,
  });
  assert.equal(removed.status, 200);
  assert.equal(
    removed.data.widgets.some((item) => item.id === widget.id),
    false,
  );
  assert.equal(
    (
      await env.owner.request("/widgets/remove", {
        id: widget.id,
        version: widget.version,
      })
    ).status,
    200,
  );
  const replay = await env.owner.request("/widgets/add", body);
  assert.equal(
    replay.data.widgets.some((item) => item.kind === "fuel-prices"),
    false,
  );
  const reinstall = await env.owner.request("/widgets/add", draft());
  assert.equal(reinstall.status, 200);
  assert.notEqual(
    reinstall.data.widgets.find((item) => item.kind === "fuel-prices").id,
    widget.id,
  );
});

it("uses the owner's current Weather town only and returns independent grade minima", async () => {
  const owner = await env.client().login("owner");
  for (const client of [env.member, env.admin]) {
    const denied = await client.request("/fuel-prices", townSearch);
    assert.equal(denied.status, 404);
    assert.equal(denied.data.code, "fuel_not_installed");
  }
  for (const body of [
    { ...townSearch, useWeatherTown: "true" },
    { ...townSearch, postcode: "SW1A1AA" },
    { ...townSearch, townId: 2 },
    { ...townSearch, latitude: 51 },
    { ...townSearch, ownerId: env.users.member.id },
    { ...townSearch, radiusMiles: null },
    { ...townSearch, fuel: null },
    { useWeatherTown: true, fuel: "both" },
    { useWeatherTown: true, radiusMiles: 1 },
    { postcode: "SW1A1AA", radiusMiles: 1, fuel: "both" },
  ]) {
    const invalid = await owner.request("/fuel-prices", body);
    assert.equal(invalid.status, 400);
    assert.equal(invalid.data.code, "validation_error");
  }
  const checkedAt = new Date().toISOString();
  const station = (id, latitude, prices) => ({
    id,
    name: id,
    postcode: "GU1 1AA",
    latitude,
    longitude: -0.57427,
    prices: Object.fromEntries(
      Object.entries(prices).map(([grade, pencePerLitre]) => [
        grade,
        { pencePerLitre, effectiveAt: checkedAt },
      ]),
    ),
  });
  writeFileSync(
    snapshot,
    JSON.stringify({
      schema: 1,
      checkedAt,
      stations: [
        station("synthetic-petrol", 51.23536, { E10: 142.9 }),
        station("synthetic-diesel", 51.24, { B7_STANDARD: 151.5 }),
        station("synthetic-outside", 51.26, { E10: 100, B7_STANDARD: 110 }),
        station("synthetic-saved-town", 51.5, { B7_STANDARD: 135.5 }),
      ],
    }),
  );
  const initial = await owner.request("/fuel-prices", townSearch);
  assert.equal(initial.status, 200);
  assert.deepEqual(initial.data, {
    town: { id: 2647793, label: "Guildford, Surrey, United Kingdom" },
    checkedAt,
    stale: false,
    lowest: { E10: 142.9, B7_STANDARD: 151.5 },
  });
  assert.equal(initial.headers.get("cache-control"), "no-store");
  const widget = await owner.request("/fuel-prices", {
    ...townSearch,
    fuel: "B7_STANDARD",
  });
  assert.equal(widget.status, 200);
  assert.deepEqual(widget.data.town, initial.data.town);
  assert.deepEqual(
    widget.data.data.map((row) => row.id),
    ["synthetic-diesel"],
  );
  assert.deepEqual(widget.data.data[0].prices, {
    B7_STANDARD: { pencePerLitre: 151.5, effectiveAt: checkedAt },
  });
  assert.deepEqual(Object.keys(widget.data).sort(), [
    "checkedAt",
    "data",
    "stale",
    "town",
  ]);

  const config = JSON.parse(readFileSync(env.fixtureFile, "utf8"));
  assert.equal(config.APP_ENV, "test");
  assert.equal(config.DB_NAME, "theallinfamily_regression_test");
  const town = { id: 123, label: "Synthetic saved town" };
  const payload = Buffer.from(
    JSON.stringify({
      town: {
        ...town,
        latitude: 51.5,
        longitude: -0.57427,
        timeZone: "Europe/London",
      },
      user: env.users.owner.id,
      expires: Math.floor(Date.now() / 1000) + 60,
    }),
  ).toString("base64");
  const townToken =
    payload +
    "." +
    createHmac("sha256", config.APP_KEY).update(payload).digest("hex");
  const saved = await owner.request("/profile/week-preferences", {
    version: 0,
    region: "england-and-wales",
    townToken,
  });
  assert.equal(saved.status, 200);
  const changed = await owner.request("/fuel-prices", townSearch);
  assert.equal(changed.status, 200);
  assert.deepEqual(changed.data, {
    town,
    checkedAt,
    stale: false,
    lowest: { E10: null, B7_STANDARD: 135.5 },
  });
  const disabled = await owner.request("/profile/week-preferences", {
    version: saved.data.version,
    region: "england-and-wales",
    townToken: null,
  });
  assert.equal(disabled.status, 200);
  const unavailable = await owner.request("/fuel-prices", townSearch);
  assert.equal(unavailable.status, 422);
  assert.equal(unavailable.data.code, "fuel_town_unset");
  assert.equal(Object.hasOwn(unavailable.data, "town"), false);
  const installed = (await owner.request("/widgets")).data.widgets.find(
    (item) => item.kind === "fuel-prices",
  );
  const removed = await owner.request("/widgets/remove", {
    id: installed.id,
    version: installed.version,
  });
  assert.equal(removed.status, 200);
  const afterRemoval = await owner.request("/fuel-prices", townSearch);
  assert.equal(afterRemoval.status, 404);
  assert.equal(afterRemoval.data.code, "fuel_not_installed");
});

it("serializes two independent owner installations with distinct keys at the 30-widget boundary", async () => {
  const run = (mode, requestKey = "") =>
    runPhp(
      process.env.PHP_BINARY || "C:/xampp/php/php.exe",
      ["tests/support/fuel-install-race.php", env.runId, mode, requestKey],
      { windowsHide: true, timeout: 15000 },
    );
  await run("seed");
  const before = await env.owner.request("/widgets");
  assert.equal(before.status, 200);
  assert.equal(before.data.widgets.length, 29);
  const keys = [key(), key()];
  assert.notEqual(...keys);
  try {
    const finished = await Promise.allSettled([
      run("hold"),
      run("a", keys[0]),
      run("b", keys[1]),
    ]);
    const [held, left, right] = finished.map((result) => {
      if (result.status === "rejected") throw result.reason;
      return JSON.parse(result.value.stdout);
    });
    assert.equal(
      new Set([held.connection, left.connection, right.connection]).size,
      3,
    );
    for (const result of [left, right]) {
      assert.ok(
        result.waitMilliseconds >= 200,
        "Writer must overlap the held owner row",
      );
      assert.equal(result.count, 30);
      assert.equal(result.widgetIds.length, 1);
      assert.deepEqual(result.visibility, ["private"]);
    }
    assert.deepEqual(left.widgetIds, right.widgetIds);
    const after = await env.owner.request("/widgets");
    assert.equal(after.status, 200);
    assert.equal(after.data.widgets.length, 30);
    assert.deepEqual(
      after.data.widgets
        .filter((item) => item.kind === "fuel-prices")
        .map((item) => item.id),
      left.widgetIds,
    );
    const other = await env.member.request("/widgets");
    assert.equal(other.status, 200);
    assert.equal(
      other.data.widgets.some((item) => item.kind === "fuel-prices"),
      false,
    );
  } finally {
    for (const label of ["hold", "a", "b"]) {
      const marker = join(
        dirname(env.fixtureFile),
        "fuel-race-" + env.runId + "-" + label,
      );
      if (existsSync(marker)) unlinkSync(marker);
    }
  }
});
