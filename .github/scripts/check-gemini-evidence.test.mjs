import assert from "node:assert/strict";
import { execFileSync, spawnSync } from "node:child_process";
import { createHash } from "node:crypto";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import { buildEvidence } from "../../everprop-api/tests/e2e/gemini-widget-evidence.mjs";
import { checkEvidence } from "./check-gemini-evidence.mjs";

const runtime = "everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php";
const evidencePath = "docs/tickets/evidence/EVP-331/gemini-run.json";
const branch = "ticket/EVP-331-gemini-evidence";

function repo(t) {
  const cwd = fs.mkdtempSync(path.join(os.tmpdir(), "evp-gemini-git-"));
  t.after(() => fs.rmSync(cwd, { recursive: true, force: true }));
  const git = (...args) => execFileSync("git", args, { cwd, encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] }).trim();
  function write(file, contents) {
    fs.mkdirSync(path.dirname(path.join(cwd, file)), { recursive: true });
    fs.writeFileSync(path.join(cwd, file), contents);
  }
  function commit(message) {
    git("add", "-A");
    git("commit", "-m", message);
    return git("rev-parse", "HEAD");
  }
  git("init", "-b", "develop");
  git("config", "user.email", "test@example.invalid");
  git("config", "user.name", "Local Git Test");
  git("config", "commit.gpgsign", "false");
  write(runtime, "baseline");
  const scenario = (id) => ({ id, channel: "web", turns: [{ role: "user" }] });
  const webCases = Array.from({ length: 227 }, (_, index) => scenario(`Demo-${index}`));
  const longCases = Array.from({ length: 6 }, (_, index) => scenario(`WIDGET-${index + 1}`));
  write("evals/cases/demo.jsonl", [...webCases.map((entry) => JSON.stringify(entry)), '{"channel":"whatsapp","id":"Demo-2"}'].join("\n") + "\n");
  write("everprop-api/tests/e2e/gemini-widget-scenarios.json", JSON.stringify(longCases));
  const base = commit("initial tree");
  git("switch", "-c", branch);
  const check = (opts = {}) => checkEvidence({ cwd, base, head: git("rev-parse", "HEAD"), branch, ...opts });
  function evidence(sha, edit = (report) => report) {
    const corpus = { cases: [...webCases, ...longCases] };
    const at = new Date().toISOString();
    const cases = ["desktop", "mobile390"].flatMap((viewport) => corpus.cases.map(({ id }) => ({
      id, viewport, critical: false, result: "PENDING_REVIEW", failures: [], unchecked: [], stored: [true], visitorSequences: [1],
      runs: [{ sequence: 1, status: "SUCCEEDED", gemini: true, providerFixture: false, inputTokens: 1,
        costMicros: 1, ledgerEntries: 1, ledgerCommittedMicros: 1 }],
      usage: { calls: 1, committedMicros: 1, reserved: 0, unknown: 0 },
    })));
    const sources = ["local", "staging"].map((environment) => {
      const report = { schema: 1, environment, commit: sha, model: "gemini-test-model",
        at, completedAt: at, costMicros: cases.length, cases };
      if (environment === "staging") {
        report.runtime = { panelOrigin: "https://staging.everprop.app", expected: sha, api: sha, worker: sha, panel: sha,
          apiWorkerSameImage: true, matchesExpected: true, generation: "a".repeat(64) };
        report.runtimeAfter = { ...report.runtime };
      }
      const reportBytes = JSON.stringify(report);
      const reviewBytes = JSON.stringify({ schema: 1, at, reviewer: "Synthetic QA fixture",
        reportDigest: createHash("sha256").update(reportBytes).digest("hex"),
        grades: cases.map(({ id, viewport }) => ({ id, viewport, result: "PASS", reason: "Synthetic test record" })) });
      return { reportBytes, reviewBytes };
    });
    write(evidencePath, JSON.stringify(edit(buildEvidence("EVP-331", sources, corpus))));
    return commit("synthetic evidence unit test fixture");
  }
  return { cwd, git, write, base, commit, check, evidence };
}

test("omits evidence for unrelated changes and requires it for runtime changes", (t) => {
  const r = repo(t);
  r.write("readme.md", "documentation");
  r.commit("docs only");
  assert.match(r.check(), /Sin cambios/);
  r.write(runtime, "new prompt");
  r.commit("prompt");
  assert.throws(r.check, /Falta gemini-run/);
});

test("accepts generated local and attested staging evidence with a metadata-only follow-up", (t) => {
  const r = repo(t);
  r.write(runtime, "new prompt");
  const tested = r.commit("prompt");
  r.evidence(tested);
  assert.match(r.check(), /completa y vigente/);
});

test("rejects missing or altered runtime attestations and runtime fields on the local run", (t) => {
  const r = repo(t);
  r.write(runtime, "new prompt");
  const tested = r.commit("prompt");
  for (const { edit, error } of [
    { edit: (local, staging) => { staging.environment = ["staging"]; }, error: /local y una en staging/ },
    { edit: (local, staging) => { delete staging.runtime; }, error: /Metadatos/ },
    { edit: (local, staging) => { local.runtime = staging.runtime; }, error: /Metadatos/ },
    { edit: (local, staging) => { staging.runtime.extra = true; }, error: /atestación/ },
    { edit: (local, staging) => { delete staging.runtime.generationAfter; }, error: /atestación/ },
    { edit: (local, staging) => { staging.runtime.panelOrigin = "https://everprop.app"; }, error: /atestación/ },
    ...["api", "worker", "panel"].map((service) => ({
      edit: (local, staging) => { staging.runtime[service] = r.base; }, error: /atestación/,
    })),
    { edit: (local, staging) => { staging.runtime.apiWorkerSameImage = false; }, error: /atestación/ },
    { edit: (local, staging) => { staging.runtime.generationAfter = "b".repeat(64); }, error: /atestación/ },
    { edit: (local, staging) => { staging.runtime.generation = staging.runtime.generationAfter = ["a".repeat(64)]; }, error: /atestación/ },
    { edit: (local, staging) => { staging.runtime.generation = staging.runtime.generationAfter = "a".repeat(64) + "\n"; }, error: /atestación/ },
  ]) {
    r.evidence(tested, (report) => {
      edit(...report.runs);
      return report;
    });
    assert.throws(r.check, error);
  }
});

test("requires fresh evidence for the widget map and its published project data", (t) => {
  const r = repo(t);
  const map = "everprop-public/src/components/public/WidgetProjectMap.tsx";
  r.write(map, "map component");
  const tested = r.commit("interactive widget map");
  assert.throws(r.check, /Falta gemini-run/);
  r.evidence(tested);
  assert.match(r.check(), /completa y vigente/);
  r.write("everprop-api/app/Domain/Inventory/Services/ProjectLanding.php", "public project data");
  r.commit("change the project data displayed in the map");
  assert.throws(r.check, /desactualizada/);
});

test("rejects missing human review, extra fields and the wrong ticket", (t) => {
  const r = repo(t);
  r.write(runtime, "new prompt");
  const tested = r.commit("prompt");
  r.evidence(tested, (report) => {
    report.runs[1].viewports.desktop.graded = 232;
    return report;
  });
  assert.throws(r.check, /revisión humana/);
  r.evidence(tested, (report) => ({ ...report, privateEvidence: "example" }));
  assert.throws(r.check, /Formato/);
  r.evidence(tested);
  assert.throws(() => r.check({ branch: "ticket/EVP-332-gemini" }), /Falta gemini-run/);
});

test("rejects stale evidence even if later runtime changes were reverted", (t) => {
  const r = repo(t);
  r.write(runtime, "tested prompt");
  const tested = r.commit("prompt");
  r.write(runtime, "later prompt");
  r.commit("change after test");
  r.write(runtime, "tested prompt");
  r.commit("revert change");
  r.evidence(tested);
  assert.throws(r.check, /desactualizada/);
});

test("requires a Git ancestor and checks relevant commits newly on develop", (t) => {
  const r = repo(t);
  r.write(runtime, "tested prompt");
  const tested = r.commit("prompt");
  r.git("switch", "develop");
  r.write("everprop-public/public/eversys-widget.js", "changed widget");
  const base = r.commit("new widget on develop");
  r.git("switch", branch);
  r.evidence(base);
  assert.throws(r.check, /ancestro/);
  r.evidence(tested);
  assert.throws(() => r.check({ base }), /desactualizada/);
});

test("checks relevant side-branch ancestry while permitting an unrelated merge", (t) => {
  const r = repo(t);
  r.write(runtime, "tested prompt");
  const tested = r.commit("prompt");
  r.git("switch", "-c", "docs-only");
  r.write("readme.md", "notes");
  r.commit("unrelated notes");
  r.git("switch", branch);
  r.git("merge", "--no-ff", "--no-edit", "docs-only");
  r.evidence(tested);
  assert.match(r.check(), /completa y vigente/);
  r.git("switch", "-c", "runtime-side");
  r.write(runtime, "transient");
  r.commit("another prompt");
  r.write(runtime, "tested prompt");
  r.commit("revert on side branch");
  r.git("switch", branch);
  r.git("merge", "--no-ff", "--no-edit", "runtime-side");
  assert.throws(r.check, /desactualizada/);
});

test("rejects evidence if the PR drops below the original 227 web cases", (t) => {
  const r = repo(t);
  r.write("evals/cases/demo.jsonl", '{"channel":"web","id":"Demo-0"}\n');
  r.evidence(r.commit("drop the protected corpus"));
  assert.throws(r.check, /227 casos/);
});

test("the workflow command exits nonzero for missing or stale evidence and succeeds when current", (t) => {
  const r = repo(t);
  const script = fileURLToPath(new URL("./check-gemini-evidence.mjs", import.meta.url));
  const run = () => spawnSync(process.execPath, [script], {
    cwd: r.cwd, encoding: "utf8", env: { ...process.env, BASE_SHA: r.base, HEAD_SHA: r.git("rev-parse", "HEAD"), HEAD_BRANCH: branch },
  });
  r.write(runtime, "first revision");
  const first = r.commit("first revision");
  const missing = run();
  assert.equal(missing.status, 1);
  assert.match(missing.stderr, /Falta gemini-run/);
  r.write(runtime, "second revision");
  const second = r.commit("second revision");
  r.evidence(first);
  const stale = run();
  assert.equal(stale.status, 1);
  assert.match(stale.stderr, /desactualizada/);
  r.evidence(second);
  const current = run();
  assert.equal(current.status, 0);
  assert.match(current.stdout, /completa y vigente/);
});
