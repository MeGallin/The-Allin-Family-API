#!/usr/bin/env node
"use strict";
const fs = require("node:fs");
const path = require("node:path");
const crypto = require("node:crypto");
const { spawnSync } = require("node:child_process");
const root = path.resolve(__dirname, "..");
const manifest = require("./backend-tools.json");
const mode = process.argv[2];
if (!["install", "lint", "format", "fix"].includes(mode))
  throw new Error("Use install, lint, format or fix.");
const directory = path.join(root, ".local/backend-tools");
async function main() {
  if (mode === "install") fs.mkdirSync(directory, { recursive: true });
  for (const tool of manifest.tools) {
    const filename = path.join(directory, tool.filename);
    if (mode === "install" && !fs.existsSync(filename)) {
      const response = await fetch(tool.url, {
        signal: AbortSignal.timeout(60000),
      });
      if (!response.ok)
        throw new Error(`Tool download failed: ${response.status}`);
      const data = Buffer.from(await response.arrayBuffer());
      if (
        crypto.createHash("sha256").update(data).digest("hex") !== tool.sha256
      )
        throw new Error("Tool download checksum mismatch.");
      fs.writeFileSync(filename, data, { flag: "wx" });
    }
    if (!fs.existsSync(filename))
      throw new Error(
        "Pinned tools absent: run node scripts/php-quality.cjs install.",
      );
    if (
      crypto
        .createHash("sha256")
        .update(fs.readFileSync(filename))
        .digest("hex") !== tool.sha256
    )
      throw new Error("Pinned tool checksum mismatch.");
  }
  if (mode === "install")
    return console.log("Pinned PHP_CodeSniffer/PHPCBF verified.");
  const php =
    process.env.PHP_BINARY ||
    (process.platform === "win32" ? "C:/xampp/php/php.exe" : "php");
  const tool = manifest.tools.find(
    (item) => item.id === (mode === "fix" ? "phpcbf" : "phpcs"),
  );
  const config = mode === "lint" ? "phpcs.xml" : "phpcs-format.xml";
  const result = spawnSync(
    php,
    [
      path.join(directory, tool.filename),
      `--standard=${config}`,
      "-s",
      ...process.argv.slice(3),
    ],
    {
      cwd: root,
      stdio: "inherit",
      windowsHide: true,
      timeout: 120000,
    },
  );
  if (result.error) throw result.error;
  process.exitCode = result.status ?? 1;
}
main().catch((error) => {
  console.error(error.message);
  process.exitCode = 1;
});
