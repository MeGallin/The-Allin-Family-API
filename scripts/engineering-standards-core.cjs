'use strict';
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
// Shared structural/evidence engine. Profiles supply domain rules and discovery.
// No project command strings are executed here.
function createGate(profile) {
  const CONTRACT = profile.contract,
    EVIDENCE = profile.evidence,
    BASELINE = profile.baseline;
  const SOURCE = profile.source,
    CONFIG = profile.config,
    IMPLICIT = profile.implicit;
  const FRONTEND_SOURCE = profile.frontendSource;
  const check = (condition, message) => {
    if (!condition) throw new Error(message);
  };
  const text = (value) =>
    typeof value === 'string' &&
    value.trim().length > 0 &&
    !/^(?:TODO|TBD|<[^>]+>)$/i.test(value.trim());
  const hash = (value) =>
    crypto.createHash('sha256').update(value).digest('hex');
  const hashPattern = /^[a-f0-9]{64}$/;
  const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
  function strings(value, label) {
    check(
      Array.isArray(value) && value.length > 0 && value.every(text),
      `${label} needs nonempty concrete text entries.`
    );
  }
  function relative(value) {
    check(
      text(value) &&
        !value.includes('\\') &&
        !value.includes(':') &&
        !value.includes('\0') &&
        !path.posix.isAbsolute(value),
      'Unsafe relative path.'
    );
    check(
      value
        .split('/')
        .every(
          (segment) =>
            segment !== '' && segment !== '.' && segment !== '..'
        ),
      'Unsafe path segment.'
    );
    return value;
  }
  function safe(root, value, { missing = false } = {}) {
    relative(value);
    let absolute = root;
    for (const segment of value.split('/')) {
      absolute = path.join(absolute, segment);
      if (!fs.existsSync(absolute)) {
        check(missing, `Missing path: ${value}`);
        continue;
      }
      check(
        !fs.lstatSync(absolute).isSymbolicLink(),
        `Symbolic link is not accepted: ${value}`
      );
    }
    return absolute;
  }
  function file(root, value) {
    const absolute = safe(root, value);
    check(fs.statSync(absolute).isFile(), `Expected a file: ${value}`);
    return absolute;
  }
  function nonemptyFile(root, value) {
    const absolute = file(root, value);
    check(
      fs.statSync(absolute).size > 0,
      `Empty evidence/configuration: ${value}`
    );
    return absolute;
  }
  function json(root, value) {
    return JSON.parse(fs.readFileSync(nonemptyFile(root, value), 'utf8'));
  }
  function digest(root, value) {
    const bytes = fs.readFileSync(file(root, value));
    return { path: value, sha256: hash(bytes), bytes: bytes.length };
  }
  function equalPaths(actual, expected, label) {
    check(
      Array.isArray(actual) &&
        new Set(actual).size === actual.length &&
        same([...actual].sort(), [...expected].sort()),
      `${label} omits, duplicates or adds files/rules.`
    );
  }
  function time(value, label) {
    const stamp = typeof value === 'string' ? Date.parse(value) : NaN;
    check(
      Number.isFinite(stamp) && /T.*Z$/.test(value),
      `Invalid ${label} timestamp.`
    );
    check(stamp <= Date.now() + 60000, `${label} is in the future.`);
    return stamp;
  }
  function date(value) {
    check(
      typeof value === 'string' &&
        /^\d{4}-\d{2}-\d{2}$/.test(value) &&
        Number.isFinite(Date.parse(value)) &&
        value <= new Date().toISOString().slice(0, 10),
      'Invalid guidance checkedOn date.'
    );
  }
  function walk(root, exclusions) {
    const result = [];
    function visit(directory, prefix = '') {
      for (const name of fs.readdirSync(directory).sort()) {
        const entry = prefix ? `${prefix}/${name}` : name;
        if (IMPLICIT.has(name)) continue;
        if (
          exclusions.some(
            (exclusion) =>
              entry === exclusion.path ||
              entry.startsWith(`${exclusion.path}/`)
          )
        )
          continue;
        const absolute = safe(root, entry),
          stat = fs.lstatSync(absolute);
        if (stat.isDirectory()) visit(absolute, entry);
        else {
          check(stat.isFile(), `Unsupported file type: ${entry}`);
          result.push(entry);
        }
      }
    }
    visit(root);
    return result;
  }
  function setup(
    project,
    contractPath = CONTRACT,
    { accepting = false, requireFrontend = false } = {}
  ) {
    check(path.isAbsolute(project), 'Pass an absolute project root.');
    const root = fs.realpathSync(project),
      contract = json(root, contractPath);
    const isSource = (name) =>
      SOURCE.test(name) ||
      Boolean(profile.additionalSource?.(name, contract));
    check(
      contract.schemaVersion === 1 &&
        contract.policyVersion === profile.version,
      `Unsupported ${profile.side} architecture contract.`
    );
    if (
      profile.allowBackendExemption &&
      contract.scope === 'backend-only'
    ) {
      check(
        !accepting && !requireFrontend,
        'A backend exemption cannot satisfy frontend readiness or acceptance.'
      );
      check(
        text(contract.reason) && contract.reason.trim().length >= 20,
        'Backend exemption needs a concrete bounded reason.'
      );
      strings(contract.files, 'Backend scope');
      for (const name of contract.files) {
        file(root, name);
        check(
          !FRONTEND_SOURCE.test(name) &&
            !/(^|\/)(?:web|ui|frontend|components|styles|public)(\/|$)/i.test(
              name
            ),
          'Backend scope includes obvious frontend work.'
        );
      }
      return { root, contract, exempt: true };
    }
    check(
      contract.scope === profile.side &&
        ['new', 'existing'].includes(contract.projectKind),
      `Declare new or existing ${profile.side} scope.`
    );
    check(
      text(contract.codyTaskId) &&
        contract.stack &&
        text(contract.stack.framework) &&
        text(contract.stack.language),
      'Stack and named Cody task identity are required.'
    );
    check(
      Array.isArray(contract.projectRules) &&
        contract.projectRules.length > 0,
      'Project/user rules must be recorded.'
    );
    for (const rule of contract.projectRules) {
      nonemptyFile(root, rule.source);
      check(
        text(rule.summary),
        'Project rule needs its actual requirement.'
      );
    }
    check(
      Array.isArray(contract.officialGuidance) &&
        contract.officialGuidance.length > 0,
      'Applicable official guidance is required.'
    );
    for (const source of contract.officialGuidance) {
      const url = new URL(source.url);
      check(
        url.protocol === 'https:' && !url.username && !url.password,
        'Use official HTTPS guidance references.'
      );
      date(source.checkedOn);
      check(
        text(source.version) && text(source.appliesTo),
        'Version applicability of official guidance is required.'
      );
    }
    const architecture = contract.architecture;
    check(
      architecture &&
        Array.isArray(architecture.modules) &&
        architecture.modules.length > 0,
      'Concrete frontend module responsibilities are required.'
    );
    const moduleIds = [];
    for (const module of architecture.modules) {
      check(
        text(module.id) && text(module.responsibility),
        'Module identity and responsibility are required.'
      );
      strings(module.paths, 'Module paths');
      check(
        Array.isArray(module.importsFrom) &&
          module.importsFrom.every(text),
        'Declare module dependency direction.'
      );
      for (const name of module.paths)
        safe(root, name, {
          missing: !accepting && contract.projectKind === 'new',
        });
      moduleIds.push(module.id);
    }
    check(
      new Set(moduleIds).size === moduleIds.length,
      'Duplicate architecture modules.'
    );
    for (const module of architecture.modules)
      for (const dependency of module.importsFrom)
        check(
          moduleIds.includes(dependency) && dependency !== module.id,
          'Unknown or self-referential module dependency.'
        );
    strings(architecture.dependencyRules, 'Dependency rules');
    for (const name of profile.architectureKeys)
      check(
        text(architecture[name]),
        `Architecture must define ${name} responsibilities.`
      );
    const rules = contract.rules;
    check(
      Array.isArray(rules) &&
        new Set(rules.map((rule) => rule.id)).size === rules.length,
      'Distinct professional rules are required.'
    );
    for (const baseline of BASELINE) {
      const rule = rules.find((rule) => rule.id === baseline.id);
      check(
        rule &&
          rule.verification === baseline.verification &&
          text(rule.application),
        `Mandatory rule ${baseline.id} is missing, empty or weakened.`
      );
    }
    for (const rule of rules)
      check(
        text(rule.id) &&
          text(rule.application) &&
          ['review', 'command', 'both'].includes(rule.verification),
        'Invalid project rule mapping.'
      );
    check(
      Array.isArray(contract.deviations),
      'Declare reasoned deviations, including an empty list when none apply.'
    );
    for (const deviation of contract.deviations) {
      check(
        rules.some((rule) => rule.id === deviation.ruleId) &&
          text(deviation.reason) &&
          text(deviation.authority?.description),
        'Deviation needs a rule, reason and existing authority.'
      );
      nonemptyFile(root, deviation.authority.source);
      check(
        !profile.nonwaivable.includes(deviation.ruleId),
        'Mandatory lint/hooks/format/build checks cannot be waived.'
      );
    }
    const commands = contract.commands;
    check(
      Array.isArray(commands) &&
        commands.length > 0 &&
        new Set(commands.map((command) => command.id)).size ===
          commands.length,
      'Distinct quality commands are required.'
    );
    for (const category of ['lint', 'format-check', 'build'])
      check(
        commands.some((command) => command.category === category),
        `Missing mandated ${category} command.`
      );
    for (const command of commands) {
      check(
        text(command.id) &&
          text(command.command) &&
          text(command.purpose) &&
          ['lint', 'format-check', 'build', 'test', 'other'].includes(
            command.category
          ),
        'Invalid quality command.'
      );
      strings(command.configuration, 'Check configuration');
      check(
        !Object.hasOwn(command, 'executorTaskId') ||
          text(command.executorTaskId),
        'Declared command executor must be a nonempty task identity.'
      );
      for (const name of command.configuration) nonemptyFile(root, name);
      strings(command.coversRules, 'Command rule coverage');
      for (const id of command.coversRules)
        check(
          rules.some((rule) => rule.id === id),
          'Command covers an unknown rule.'
        );
      check(
        Array.isArray(command.capabilities),
        'Declare command capabilities.'
      );
      const npm = command.command.match(/^npm run ([A-Za-z0-9:_-]+)$/);
      if (npm)
        check(
          json(root, 'package.json').scripts?.[npm[1]],
          `Package script ${npm[1]} does not exist.`
        );
    }
    const packageFile = path.join(root, 'package.json');
    const pkg = fs.existsSync(packageFile)
      ? json(root, 'package.json')
      : {};
    const react =
      /react/i.test(contract.stack.framework) ||
      Boolean(pkg.dependencies?.react || pkg.devDependencies?.react);
    if (profile.reactHooks && react)
      check(
        commands.some(
          (command) =>
            command.category === 'lint' &&
            command.capabilities.includes('react-hooks') &&
            command.coversRules.includes('F04')
        ),
        'React requires configured hooks lint coverage.'
      );
    for (const required of profile.requiredCoverage) {
      check(
        commands.some(
          (command) =>
            command.category === required.category &&
            command.coversRules.includes(required.ruleId)
        ),
        required.message
      );
    }
    for (const rule of rules)
      if (rule.verification !== 'review')
        check(
          commands.some((command) =>
            command.coversRules.includes(rule.id)
          ),
          `Rule ${rule.id} lacks required command coverage.`
        );
    check(
      typeof contract.tests?.applicable === 'boolean' &&
        text(contract.tests.reason) &&
        Array.isArray(contract.tests.commandIds),
      'Meaningful test applicability and its reason are required.'
    );
    if (contract.tests.applicable) {
      strings(contract.tests.commandIds, 'Applicable tests');
      for (const id of contract.tests.commandIds)
        check(
          commands.some(
            (command) =>
              command.id === id &&
              command.category === 'test' &&
              command.coversRules.includes(profile.testRule)
          ),
          'Applicable tests need mapped test commands.'
        );
    } else
      check(
        contract.tests.commandIds.length === 0,
        'Inapplicable tests must not claim test commands.'
      );
    const extraInputs = profile.validateContract
      ? profile.validateContract({
          root,
          contract,
          accepting,
          check,
          text,
          strings,
          safe,
          file,
          nonemptyFile,
        })
      : [];
    const candidate = contract.candidate;
    check(
      candidate && Array.isArray(candidate.excludedDirectories),
      'Candidate discovery configuration is required.'
    );
    strings(candidate.roots, 'Candidate roots');
    strings(candidate.configFiles, 'Candidate configurations');
    for (const exclusion of candidate.excludedDirectories) {
      relative(exclusion.path);
      check(
        ['vendor', 'generated', 'evidence'].includes(exclusion.kind) &&
          text(exclusion.reason),
        'Only explicit reasoned vendor/generated/evidence exclusions are allowed.'
      );
      const absolute = safe(root, exclusion.path, { missing: true });
      if (fs.existsSync(absolute))
        check(
          fs.statSync(absolute).isDirectory(),
          'Exclusions must be directories, not individual source/configuration files.'
        );
    }
    const declared = [
      ...extraInputs,
      ...candidate.roots,
      ...candidate.configFiles,
      ...architecture.modules.flatMap((module) => module.paths),
      ...commands.flatMap((command) => command.configuration),
      ...contract.projectRules.map((rule) => rule.source),
      ...contract.deviations.map(
        (deviation) => deviation.authority.source
      ),
      contractPath,
    ];
    for (const declaredPath of declared) {
      relative(declaredPath);
      check(
        !candidate.excludedDirectories.some(
          (exclusion) =>
            declaredPath === exclusion.path ||
            declaredPath.startsWith(`${exclusion.path}/`)
        ),
        'An exclusion hides declared frontend/configuration/authority inputs.'
      );
    }
    for (const name of candidate.configFiles) nonemptyFile(root, name);
    const all = walk(root, candidate.excludedDirectories);
    const discovered = all.filter(
      (name) => isSource(name) || CONFIG.test(path.posix.basename(name))
    );
    const chosen = new Set([
      contractPath,
      ...candidate.configFiles,
      ...commands.flatMap((command) => command.configuration),
      ...contract.projectRules.map((rule) => rule.source),
      ...contract.deviations.map(
        (deviation) => deviation.authority.source
      ),
    ]);
    for (const name of [
      ...extraInputs,
      ...candidate.roots,
      ...architecture.modules.flatMap((module) => module.paths),
    ]) {
      const absolute = safe(root, name, {
        missing: !accepting && contract.projectKind === 'new',
      });
      if (!fs.existsSync(absolute)) continue;
      if (fs.statSync(absolute).isFile()) chosen.add(name);
      else {
        check(
          fs.statSync(absolute).isDirectory(),
          'Candidate input must be a file or directory.'
        );
        for (const item of all)
          if (item.startsWith(`${name}/`)) chosen.add(item);
      }
    }
    for (const name of discovered)
      check(
        chosen.has(name),
        `Undeclared relevant source/configuration: ${name}`
      );
    const files = [...chosen].sort().map((name) => digest(root, name));
    if (profile.validateInventory)
      profile.validateInventory({ files, contract, contractPath, check });
    check(
      files.some((entry) => isSource(entry.path)) ||
        (!accepting && contract.projectKind === 'new'),
      `${profile.side === 'frontend' ? 'Frontend' : 'Backend'} acceptance requires actual source files.`
    );
    const contractHash = digest(root, contractPath).sha256;
    const snapshot = {
      schemaVersion: 1,
      policyVersion: profile.version,
      contractHash,
      candidateHash: hash(JSON.stringify({ contractHash, files })),
      files,
    };
    return { root, contract, rules, commands, snapshot };
  }
  function artifact(root, reference) {
    check(
      reference && hashPattern.test(reference.sha256),
      'Evidence artifact hash is required.'
    );
    const actual = digest(root, reference.path);
    check(
      actual.bytes > 0 && actual.sha256 === reference.sha256,
      `Empty or altered artifact: ${reference.path}`
    );
    return json(root, reference.path);
  }
  function evidence(root, entries, current) {
    check(
      Array.isArray(entries) && entries.length > 0,
      'Nonempty rule/source evidence is required.'
    );
    let hasSubstantiveEvidence = false;
    for (const entry of entries) {
      check(
        text(entry.note) && hashPattern.test(entry.sha256),
        'Evidence needs a concrete note and hash.'
      );
      const actual = digest(root, entry.path);
      const hasContent = actual.bytes > 0;
      const isDirectoryMarker = path.basename(actual.path) === '.gitkeep';
      check(
        actual.sha256 === entry.sha256 && (hasContent || isDirectoryMarker),
        'Stale or empty rule/source evidence.'
      );
      check(
        current.has(entry.path),
        'Rule/source evidence must identify current candidate files.'
      );
      hasSubstantiveEvidence ||= hasContent;
    }
    // An empty directory marker accounts for a candidate path only.
    check(hasSubstantiveEvidence, 'Substantive evidence is required.');
  }
  function actor(root, record, role, context) {
    check(
      record?.role === role &&
        text(record.taskId) &&
        record.candidateHash === context.snapshot.candidateHash,
      `Missing or stale named ${role} verdict.`
    );
    const completed = time(record.completedAt, `${role} completion`);
    check(
      Array.isArray(record.unknowns) && record.unknowns.length === 0,
      `${role} has unresolved unknowns.`
    );
    check(
      Array.isArray(record.findings),
      `${role} findings must be explicit.`
    );
    const current = new Set(
      context.snapshot.files.map((entry) => entry.path)
    );
    for (const finding of record.findings) {
      check(
        text(finding.id) &&
          finding.status === 'resolved' &&
          text(finding.resolution),
        `${role} has unresolved findings.`
      );
      evidence(root, finding.evidence, current);
    }
    check(
      Array.isArray(record.ruleVerdicts),
      'Professional rule verdicts are required.'
    );
    equalPaths(
      record.ruleVerdicts.map((verdict) => verdict.ruleId),
      context.rules.map((rule) => rule.id),
      `${role} rule coverage`
    );
    for (const verdict of record.ruleVerdicts) {
      check(
        verdict.verdict === 'pass' && text(verdict.summary),
        `${role} rule failed, unknown or not examined.`
      );
      evidence(root, verdict.evidence, current);
    }
    return completed;
  }
  function acceptance(context) {
    const { root, contract, snapshot, commands } = context;
    const report = json(root, EVIDENCE);
    check(report.schemaVersion === 1, 'Unsupported quality evidence.');
    const inventory = artifact(root, report.candidate);
    check(
      inventory.candidateHash === snapshot.candidateHash &&
        inventory.contractHash === snapshot.contractHash &&
        same(inventory.files, snapshot.files),
      'Stale candidate inventory.'
    );
    check(
      Array.isArray(report.checks),
      'Actual quality checks are required.'
    );
    equalPaths(
      report.checks.map((item) => item.commandId),
      commands.map((command) => command.id),
      'Quality command evidence'
    );
    const outputPaths = new Set(),
      outputHashes = new Set();
    let lastCheck = 0;
    for (const result of report.checks) {
      const command = commands.find(
        (command) => command.id === result.commandId
      );
      check(
        result.taskId ===
          (command.executorTaskId ?? contract.codyTaskId) &&
          result.exitCode === 0 &&
          typeof result.exitCode === 'number',
        'Check identity or numeric exit status failed.'
      );
      check(
        result.command === command.command &&
          result.candidateHashBefore === snapshot.candidateHash &&
          result.candidateHashAfter === snapshot.candidateHash,
        'Check command or candidate is stale.'
      );
      const start = time(result.startedAt, 'check start'),
        end = time(result.completedAt, 'check completion');
      check(end >= start, 'Check timestamps are reversed.');
      lastCheck = Math.max(lastCheck, end);
      const captured = artifact(root, result.inventoryArtifact);
      check(
        captured.candidateHash === snapshot.candidateHash &&
          captured.contractHash === snapshot.contractHash &&
          same(captured.files, snapshot.files),
        'Check inventory omits or changes candidate files.'
      );
      const output = artifact(root, result.outputArtifact);
      check(
        !outputPaths.has(result.outputArtifact.path) &&
          !outputHashes.has(result.outputArtifact.sha256),
        'Copied/reused quality output is not a distinct check.'
      );
      outputPaths.add(result.outputArtifact.path);
      outputHashes.add(result.outputArtifact.sha256);
      for (const field of [
        'commandId',
        'command',
        'taskId',
        'exitCode',
        'startedAt',
        'completedAt',
        'candidateHashBefore',
        'candidateHashAfter',
      ])
        check(
          output[field] === result[field],
          `Check output metadata disagrees: ${field}`
        );
      check(
        typeof output.stdout === 'string' &&
          typeof output.stderr === 'string',
        'Actual captured stdout/stderr strings are required, including empty strings for quiet tools.'
      );
    }
    const codyTime = actor(root, report.cody, 'cody', context),
      reviewTime = actor(root, report.reviewy, 'reviewy', context);
    check(
      report.cody.taskId === contract.codyTaskId,
      'Cody task identity changed.'
    );
    check(
      report.cody.taskId.trim().toLowerCase() !==
        report.reviewy.taskId.trim().toLowerCase(),
      'Self-review cannot satisfy independent Reviewy acceptance.'
    );
    check(
      codyTime >= lastCheck && reviewTime >= codyTime,
      'Checks, implementation and independent review are out of order/stale.'
    );
    const normalized = (record) =>
      JSON.stringify(
        [...record.ruleVerdicts].sort((a, b) =>
          a.ruleId.localeCompare(b.ruleId)
        )
      );
    check(
      normalized(report.cody) !== normalized(report.reviewy),
      'Copied Cody verdicts do not establish independent Reviewy analysis.'
    );
    check(
      text(report.reviewy.independentAnalysis),
      'Reviewy must explain the actual independent examination.'
    );
    const current = new Set(snapshot.files.map((entry) => entry.path));
    check(
      Array.isArray(report.reviewy.exclusionsReviewed),
      'Reviewy must explicitly examine exclusion provenance.'
    );
    equalPaths(
      report.reviewy.exclusionsReviewed.map((entry) => entry.path),
      contract.candidate.excludedDirectories.map((entry) => entry.path),
      'Reviewy exclusion coverage'
    );
    for (const entry of report.reviewy.exclusionsReviewed) {
      check(
        text(entry.note),
        'Exclusion classification needs independent reasoning.'
      );
      evidence(root, entry.evidence, current);
    }
    evidence(root, report.reviewy.sourcesReviewed, current);
    equalPaths(
      report.reviewy.sourcesReviewed.map((entry) => entry.path),
      [...current],
      'Reviewy source/configuration coverage'
    );
    const cited = new Set(
      report.reviewy.ruleVerdicts.flatMap((verdict) =>
        verdict.evidence.map((entry) => entry.path)
      )
    );
    for (const name of current)
      check(
        cited.has(name),
        `Reviewy rule evidence omits relevant source/configuration: ${name}`
      );
    return {
      status: 'eligible-for-lead-acceptance',
      candidateHash: snapshot.candidateHash,
      contractHash: snapshot.contractHash,
      codyTaskId: report.cody.taskId,
      reviewyTaskId: report.reviewy.taskId,
      files: snapshot.files.length,
    };
  }
  function run(command, project, options = {}) {
    check(
      ['ready', 'snapshot', 'accept'].includes(command),
      'Use ready, snapshot or accept.'
    );
    const context = setup(project, options.contract || CONTRACT, {
      accepting: command === 'accept',
      requireFrontend: options[profile.requireOption],
    });
    if (context.exempt)
      return {
        status: 'backend-only-ready',
        reason: context.contract.reason,
      };
    if (command === 'snapshot') return context.snapshot;
    if (command === 'ready')
      return {
        status: `ready-for-${profile.side}-implementation`,
        candidateHash: context.snapshot.candidateHash,
        files: context.snapshot.files.length,
      };
    const result = acceptance(context);
    check(
      setup(project, options.contract || CONTRACT, { accepting: true })
        .snapshot.candidateHash === context.snapshot.candidateHash,
      'Candidate changed during acceptance.'
    );
    return result;
  }
  function main(args) {
    const command = args.shift();
    let project;
    const options = {};
    while (args.length) {
      const flag = args.shift();
      if (flag === '--project') project = args.shift();
      else if (flag === '--contract') options.contract = args.shift();
      else if (flag === profile.requireFlag)
        options[profile.requireOption] = true;
      else throw new Error(`Unknown option: ${flag}`);
    }
    check(text(project), 'Pass --project <absolute-root>.');
    return run(command, project, options);
  }
  return { BASELINE, run, main, setup, hash };
}
module.exports = { createGate };
