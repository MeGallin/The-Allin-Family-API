#!/usr/bin/env node
'use strict';
const path = require('node:path');
const fs = require('node:fs');
const { createGate } = require('./engineering-standards-core.cjs');

const BASELINE = Object.freeze(
  [
    ['B01', 'Cohesive transport, modules and dependency direction', 'review'],
    ['B02', 'Runtime validation and untrusted input boundaries', 'review'],
    ['B03', 'Authentication and record-scoped authorisation', 'review'],
    ['B04', 'Business rules and application service ownership', 'review'],
    [
      'B05',
      'Persistence, queries, migrations and transaction integrity',
      'review',
    ],
    ['B06', 'Async errors, cancellation, retries and idempotency', 'review'],
    [
      'B07',
      'Configuration, secrets, safe logging and operational limits',
      'review',
    ],
    [
      'B08',
      'Lifecycle, dependency safety, static checks and reproducibility',
      'both',
    ],
    ['B09', 'API contracts and stable transport semantics', 'review'],
    [
      'B10',
      'Meaningful negative, integration and concurrency checks',
      'review',
    ],
    ['B11', 'Readable code, formatting and important contracts', 'both'],
    [
      'B12',
      'Current guidance, project authority and inventory provenance',
      'review',
    ],
  ].map(([id, title, verification]) => ({ id, title, verification }))
);

// Deliberately conservative: shared code and tools may affect backend behaviour.
const SOURCE =
  /\.(?:[cm]?js|[cm]?ts|jsx|tsx|py|pyi|php\d?|phtml|rb|rake|java|kt|kts|cs|fs|fsx|go|rs|ex|exs|erl|hrl|clj|cljc|cljs|scala|sc|swift|c|cc|cpp|h|hpp|pl|pm|lua|sh|bash|ps1|bat|cmd|sql|prisma|graphql|gql|proto)$/i;
const CONFIG =
  /^(?:package(?:-lock)?\.json|npm-shrinkwrap\.json|pnpm-lock\.yaml|yarn\.lock|bun\.lockb?|composer\.(?:json|lock)|pyproject\.toml|uv\.lock|Pipfile(?:\.lock)?|poetry\.lock|requirements[^/]*\.txt|setup\.(?:cfg|py)|tox\.ini|pytest\.ini|conftest\.py|go\.(?:mod|sum)|Cargo\.(?:toml|lock)|Gemfile(?:\.lock)?|Rakefile|pom\.xml|build\.gradle(?:\.kts)?|gradle(?:-wrapper)?\.properties|.*\.(?:csproj|fsproj|vbproj|sln|props|targets)|global\.json|NuGet\.Config|packages\.lock\.json|mix\.(?:exs|lock)|rebar\.(?:config|lock)|(?:js|ts)config(?:\.[^.]+)*\.json|.*\.config\.[^/]+|\.(?:eslintrc|prettierrc|babelrc|stylelintrc|postcssrc|oxlintrc)(?:\.[^/]+)?|\.(?:eslintignore|prettierignore|babelignore|editorconfig|npmrc|swcrc|flake8)|(?:biome|deno)\.jsonc?|Dockerfile(?:\.[^/]+)?|(?:docker-compose|compose)(?:\.[^.]+)*\.ya?ml|Makefile|Procfile|\.env\.(?:example|sample|template)|appsettings(?:\.[^.]+)*\.json|phpunit\.xml(?:\.dist)?|phpstan\.neon(?:\.dist)?|phpcs\.xml|\.php-cs-fixer\.php|\.?ruff\.toml|mypy\.ini|(?:openapi|swagger|schema)(?:[.-][^/]+)?\.(?:json|ya?ml)|.*\.schema\.json)$/i;
const INPUT_KINDS = Object.freeze([
  'transport',
  'validation',
  'identity',
  'authorization',
  'business',
  'persistence',
  'migrations',
  'queries',
  'api-contract',
  'runtime-config',
  'shared',
]);
const ESSENTIAL = [
  'transport',
  'validation',
  'business',
  'api-contract',
  'runtime-config',
];

function validateContract(tools) {
  const { root, contract, accepting, check, text, strings, safe, file } = tools;
  const backend = contract.backend;
  check(
    backend &&
      ['behavior', 'documentation', 'configuration'].includes(
        backend.changeType
      ),
    'Declare the bounded backend change type.'
  );
  strings(backend.changeFiles, 'Backend change files');
  for (const name of backend.changeFiles) {
    const absolute = safe(root, name, {
      missing: !accepting && contract.projectKind === 'new',
    });
    if (
      fs.existsSync(absolute) ||
      contract.projectKind !== 'new' ||
      accepting ||
      backend.changeType !== 'behavior'
    )
      file(root, name);
    if (backend.changeType === 'documentation')
      check(
        /\.(?:md|txt|rst|adoc)$/i.test(name),
        'Documentation scope cannot hide backend code or configuration.'
      );
    if (backend.changeType === 'configuration')
      check(
        CONFIG.test(path.posix.basename(name)) ||
          /\.(?:json|ya?ml|toml|ini|xml|conf)$/i.test(name),
        'Configuration scope cannot hide backend code.'
      );
  }
  for (const key of [
    'api',
    'authentication',
    'authorization',
    'persistence',
    'writes',
  ])
    check(
      typeof backend.behavior?.[key] === 'boolean',
      `Declare backend behavior.${key}.`
    );
  check(
    Array.isArray(backend.inputs) &&
      backend.inputs.length === INPUT_KINDS.length &&
      new Set(backend.inputs.map((input) => input.kind)).size ===
        INPUT_KINDS.length,
    'Account for every backend inventory kind exactly once.'
  );
  const inputs = new Map(backend.inputs.map((input) => [input.kind, input]));
  const paths = [];
  for (const kind of INPUT_KINDS) {
    const input = inputs.get(kind);
    check(
      input &&
        typeof input.applicable === 'boolean' &&
        text(input.reason) &&
        !/^(?:n\/a|none|not applicable)$/i.test(input.reason.trim()) &&
        Array.isArray(input.paths),
      `Backend input ${kind} needs an explicit applicability, reason and paths.`
    );
    if (input.applicable) {
      strings(input.paths, `Backend ${kind} inputs`);
      for (const name of input.paths)
        safe(root, name, {
          missing: !accepting && contract.projectKind === 'new',
        });
      paths.push(...input.paths);
    } else
      check(
        input.paths.length === 0,
        'Inapplicable backend inputs cannot claim paths.'
      );
    if (ESSENTIAL.includes(kind))
      check(input.applicable, `Backend ${kind} cannot be a blanket N/A.`);
  }
  if (backend.behavior.authentication)
    check(
      inputs.get('identity').applicable,
      'Authentication requires identity inputs.'
    );
  if (backend.behavior.authorization)
    check(
      inputs.get('authorization').applicable,
      'Authorisation requires policy inputs.'
    );
  if (backend.behavior.persistence)
    check(
      inputs.get('persistence').applicable,
      'Persistence requires its actual integration inputs.'
    );
  if (backend.changeType !== 'behavior') {
    const critical = [
      'transport',
      'validation',
      'identity',
      'authorization',
      'business',
      'persistence',
      'migrations',
      'queries',
      'api-contract',
    ].flatMap((kind) => inputs.get(kind).paths);
    for (const name of backend.changeFiles)
      check(
        !critical.some(
          (input) => name === input || name.startsWith(`${input}/`)
        ),
        'Critical runtime/schema/query changes require behavior scope and tests.'
      );
  }
  const scenarios = backend.testScenarios;
  check(
    scenarios &&
      Array.isArray(scenarios.negative) &&
      typeof scenarios.concurrency?.applicable === 'boolean' &&
      text(scenarios.concurrency.reason) &&
      !/^(?:n\/a|none|not applicable)$/i.test(
        scenarios.concurrency.reason.trim()
      ) &&
      Array.isArray(scenarios.concurrency.cases),
    'Declare negative and concurrency test applicability.'
  );
  if (backend.changeType === 'behavior') {
    check(
      contract.tests.applicable && scenarios.negative.length > 0,
      'Backend behavior changes require meaningful tests and negative scenarios.'
    );
    const required = ['B02', 'B06', 'B09', 'B10'];
    if (backend.behavior.authentication || backend.behavior.authorization)
      required.push('B03');
    if (backend.behavior.persistence) required.push('B05');
    for (const ruleId of required)
      check(
        contract.commands.some(
          (command) =>
            command.category === 'test' &&
            contract.tests.commandIds.includes(command.id) &&
            command.coversRules.includes(ruleId)
        ),
        `Backend tests must cover ${ruleId}.`
      );
  }
  if (scenarios.concurrency.applicable)
    check(
      scenarios.concurrency.cases.length > 0,
      'Applicable concurrency needs mapped concrete test scenarios.'
    );
  if (!scenarios.concurrency.applicable)
    check(
      scenarios.concurrency.cases.length === 0,
      'Inapplicable concurrency must not claim executed scenarios.'
    );
  for (const scenario of [
    ...scenarios.negative,
    ...scenarios.concurrency.cases,
  ])
    check(
      text(scenario.id) &&
        text(scenario.requirement) &&
        contract.tests.commandIds.includes(scenario.commandId),
      'Scenario needs a concrete expectation and a mapped test command.'
    );
  check(
    Array.isArray(contract.candidate?.additionalExtensions) &&
      contract.candidate.additionalExtensions.every(
        (extension) =>
          typeof extension === 'string' &&
          /^\.[a-z0-9_-]+(?:\.[a-z0-9_-]+)*$/i.test(extension)
      ),
    'Declare custom source/config extensions explicitly, including an empty array when none apply.'
  );
  return [...paths, ...backend.changeFiles];
}

const gate = createGate({
  side: 'backend',
  version: '2.3',
  contract: 'docs/backend/architecture.json',
  evidence: 'docs/backend/quality-evidence.json',
  baseline: BASELINE,
  source: SOURCE,
  config: CONFIG,
  implicit: new Set(['.git', 'node_modules']),
  allowBackendExemption: false,
  reactHooks: false,
  requireOption: 'requireBackend',
  requireFlag: '--require-backend',
  architectureKeys: [
    'transport',
    'validation',
    'authentication',
    'authorization',
    'business',
    'persistence',
    'async',
    'configuration',
    'lifecycle',
    'api',
  ],
  nonwaivable: ['B08', 'B11'],
  testRule: 'B10',
  validateContract,
  additionalSource(name, contract) {
    if (/^docs\/(?:frontend|backend)\/quality-evidence\.json$/i.test(name))
      return false;
    return (
      (contract.candidate?.additionalExtensions || []).some((extension) =>
        name.toLowerCase().endsWith(extension.toLowerCase())
      ) ||
      /(?:^|\/)(?:schemas?|validation|queries|migrations?|config|contracts?)\/.*\.(?:json|ya?ml|toml|ini|xml|conf)$/i.test(
        name
      )
    );
  },
  validateInventory({ files, contract, contractPath, check }) {
    const supplemental =
      /\.(?:json|jsonc|ya?ml|toml|ini|xml|conf|neon|cfg|md|txt|rst|adoc|csv|lock|css|scss|html?|svg|png|jpe?g|webp|gif|ico|woff2?|ttf|map)$/i;
    for (const entry of files)
      check(
        entry.path === contractPath ||
          SOURCE.test(entry.path) ||
          CONFIG.test(path.posix.basename(entry.path)) ||
          supplemental.test(entry.path) ||
          contract.candidate.additionalExtensions.some((extension) =>
            entry.path.toLowerCase().endsWith(extension.toLowerCase())
          ),
        `Declare unsupported backend input format explicitly: ${entry.path}`
      );
  },
  requiredCoverage: [
    {
      category: 'lint',
      ruleId: 'B08',
      message: 'Backend static analysis requires lint coverage.',
    },
    {
      category: 'format-check',
      ruleId: 'B11',
      message: 'Backend readability requires format-check coverage.',
    },
    {
      category: 'build',
      ruleId: 'B08',
      message:
        'Backend requires stack-native build, compile, package or syntax/startup validation.',
    },
  ],
});
if (require.main === module) {
  try {
    console.log(JSON.stringify(gate.main(process.argv.slice(2)), null, 2));
  } catch (error) {
    console.error(`Backend standards gate failed: ${error.message}`);
    process.exitCode = 1;
  }
}
module.exports = { ...gate, INPUT_KINDS };
