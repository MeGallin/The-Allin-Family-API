#!/usr/bin/env node
"use strict";

// Native parsers only: never require/execute application or test modules.
const { readdirSync } = require("node:fs");
const { resolve, extname, relative } = require("node:path");
const { spawnSync } = require("node:child_process");
const root = resolve(__dirname, "..");
const php =
  process.env.PHP_BINARY ||
  (process.platform === "win32" ? "C:/xampp/php/php.exe" : "php");
const files = [];
function discover(directory) {
  for (const entry of readdirSync(directory, { withFileTypes: true })) {
    if ([".git", ".local", "vendor", "node_modules"].includes(entry.name))
      continue;
    const filename = resolve(directory, entry.name);
    if (entry.isSymbolicLink())
      throw new Error(`Refusing source symlink: ${filename}`);
    if (entry.isDirectory()) discover(filename);
    else if ([".php", ".mjs", ".cjs", ".js"].includes(extname(entry.name)))
      files.push(filename);
  }
}
discover(root);
let failures = 0;
for (const filename of files.sort()) {
  const isPhp = extname(filename) === ".php";
  const result = spawnSync(
    isPhp ? php : process.execPath,
    [isPhp ? "-l" : "--check", filename],
    {
      cwd: root,
      encoding: "utf8",
      windowsHide: true,
      timeout: 30000,
    },
  );
  if (result.status !== 0 || result.error) {
    failures++;
    console.error(
      relative(root, filename),
      result.error?.message || result.stderr || result.stdout,
    );
  }
}
console.log(
  `Native syntax: ${files.length} files checked; ${failures} failures. No application modules executed.`,
);
process.exitCode = failures ? 1 : 0;
