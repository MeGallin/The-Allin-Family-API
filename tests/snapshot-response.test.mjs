import { before, after, it } from "node:test";
import assert from "node:assert/strict";
import { spawn, execFileSync } from "node:child_process";
import { once } from "node:events";
import { createInterface } from "node:readline";
import { setTimeout as delay } from "node:timers/promises";
import { startEnvironment, key } from "./support/environment.mjs";

const php = process.env.PHP_BINARY || "C:/xampp/php/php.exe";
let environment;
before(async () => {
  environment = await startEnvironment();
});
after(async () => {
  await environment?.stop();
});

for (const [domain, route] of [
  ["memory", "/memories"],
  ["poll", "/polls"],
  ["widget", "/widgets"],
  ["personal_note", "/notes"],
]) {
  it(
    `${domain}: a lower audit ID committed later changes the conditional HTTP snapshot`,
    { timeout: 20000 },
    async () => {
      const args = [
        "tests/support/snapshot-writer.php",
        environment.runId,
        domain,
      ];
      const writer = spawn(php, [...args, "hold"], {
        windowsHide: true,
        stdio: ["pipe", "pipe", "pipe"],
      });
      const closed = once(writer, "close");
      const lines = createInterface({ input: writer.stdout });
      let stderr = "";
      writer.stderr.on("data", (chunk) => {
        stderr += chunk;
      });
      try {
        const first = await Promise.race([
          once(lines, "line").then(([line]) => JSON.parse(line)),
          closed.then(() => {
            throw new Error(`Held writer exited: ${stderr}`);
          }),
          new Promise((_, reject) => {
            const timer = setTimeout(
              () => reject(new Error("Held writer readiness timed out")),
              5000,
            );
            timer.unref();
          }),
        ]);
        assert.equal(first.ready, true);
        const second = JSON.parse(
          execFileSync(php, [...args, "commit"], {
            encoding: "utf8",
            windowsHide: true,
            timeout: 5000,
          }).trim(),
        );
        assert.ok(
          second.audit > first.audit,
          "Higher audit ID commits first on a separate connection",
        );
        const cached = await environment.owner.request(route);
        assert.equal(cached.status, 200);
        assert.ok(
          cached.bytes.includes(Buffer.from(`Snapshot ${domain} commit`)),
        );
        assert.equal(
          cached.bytes.includes(Buffer.from(`Snapshot ${domain} hold`)),
          false,
        );
        const same = await environment.owner.request(route, undefined, {
          "If-None-Match": cached.headers.get("etag"),
        });
        assert.equal(same.status, 304);
        writer.stdin.end("commit\n");
        const [code] = await closed;
        assert.equal(code, 0, stderr);
        const changed = await environment.owner.request(route, undefined, {
          "If-None-Match": cached.headers.get("etag"),
        });
        assert.equal(
          changed.status,
          200,
          "A late lower-ID commit must invalidate the previously cached body",
        );
        assert.equal(changed.headers.get("cache-control"), "no-store");
        assert.match(changed.headers.get("content-type"), /^application\/json/);
        assert.ok(
          changed.bytes.includes(Buffer.from(`Snapshot ${domain} hold`)),
        );
        assert.notEqual(
          changed.headers.get("etag"),
          cached.headers.get("etag"),
        );
        const unchanged = await environment.owner.request(route, undefined, {
          "If-None-Match": changed.headers.get("etag"),
        });
        assert.equal(unchanged.status, 304);
        assert.equal(unchanged.bytes.length, 0);
      } finally {
        lines.close();
        if (writer.exitCode === null) {
          writer.kill();
          await closed;
        }
      }
    },
  );
}

it("private validators stay owner-scoped and authenticated, including empty collections", async () => {
  for (const route of ["/notes", "/widgets"]) {
    const owner = await environment.owner.request(route);
    const member = await environment.member.request(route);
    assert.notEqual(owner.headers.get("etag"), member.headers.get("etag"));
    assert.equal(member.bytes.includes(Buffer.from(" hold")), false);
    const anonymous = await environment
      .client()
      .request(route, undefined, {
        "If-None-Match": owner.headers.get("etag"),
      });
    assert.equal(anonymous.status, 401);
  }
});

it("poll cutoff changes its conditional representation without another audit write", async () => {
  const closesAt = new Date(Date.now() + 1600).toISOString();
  const title = "Snapshot cutoff";
  const created = await environment.owner.request("/polls/add", {
    title,
    detail: "",
    options: ["A", "B"],
    closesAt,
    requestKey: key(),
  });
  assert.equal(created.status, 200);
  const cached = await environment.owner.request("/polls");
  assert.equal(
    cached.data.polls.find((item) => item.title === title).closed,
    false,
  );
  await delay(Math.max(0, Date.parse(closesAt) - Date.now()) + 100);
  const expired = await environment.owner.request("/polls", undefined, {
    "If-None-Match": cached.headers.get("etag"),
  });
  assert.equal(expired.status, 200);
  assert.equal(
    expired.data.polls.find((item) => item.title === title).closed,
    true,
  );
  assert.notEqual(expired.headers.get("etag"), cached.headers.get("etag"));
});

it("Calendar and Shopping retain unchanged conditional reads and authentication", async () => {
  for (const route of ["/calendar", "/shopping"]) {
    const cached = await environment.owner.request(route);
    assert.equal(cached.status, 200);
    const same = await environment.owner.request(route, undefined, {
      "If-None-Match": cached.headers.get("etag"),
    });
    assert.equal(same.status, 304);
    assert.equal(same.bytes.length, 0);
    const anonymous = await environment
      .client()
      .request(route, undefined, {
        "If-None-Match": cached.headers.get("etag"),
      });
    assert.equal(anonymous.status, 401);
  }
});
