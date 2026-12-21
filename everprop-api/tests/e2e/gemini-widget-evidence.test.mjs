import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { createHash } from "node:crypto";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import { buildEvidence } from "./gemini-widget-evidence.mjs";
import { hasInventoryEvent, loadCorpus, matchesCaseBudget, unavailable, usesAdvisorFixture, usesProviderFixture } from "./gemini-widget-corpus.mjs";

const fixture = { cases: [{ id: "SYN-001", critical: true }] };

function records(editReport = () => {}, editReview = () => {}) {
  return ["local", "staging"].map((environment) => {
    const report = {
      schema: 1, environment, commit: "1".repeat(40), model: "gemini-testing-1",
      at: "2026-12-21T00:00:00Z", completedAt: "2026-12-21T00:30:00Z", costMicros: 40,
      cases: ["desktop", "mobile390"].map((viewport) => ({
        id: "SYN-001", viewport, critical: true, result: "PENDING_REVIEW", failures: [], unchecked: [],
        runs: [{ gemini: true, providerFixture: false, status: "SUCCEEDED", inputTokens: 10, costMicros: 20 }],
        usage: { committedMicros: 20, reserved: 0, unknown: 0 },
        replies: ["PRIVATE SYNTHETIC CONTENT"],
      })),
    };
    editReport(report);
    const reportBytes = JSON.stringify(report);
    const review = {
      schema: 1, at: "2026-12-21T01:00:00Z", reviewer: "PRIVATE REVIEWER",
      reportDigest: createHash("sha256").update(reportBytes).digest("hex"),
      grades: report.cases.map(({ id, viewport }) => ({ id, viewport, result: "PASS", reason: "PRIVATE COMMENT" })),
    };
    editReview(review);
    return { reportBytes, reviewBytes: JSON.stringify(review) };
  });
}

test("publishes only aggregate data from complete, reviewed, reconciled runs", () => {
  const evidence = buildEvidence("EVP-331", records(), fixture);
  assert.equal(evidence.runs[0].viewports.mobile390.graded, 1);
  assert.equal(evidence.runs[0].costMicros, 40);
  assert.doesNotMatch(JSON.stringify(evidence), /PRIVATE/);
});

test("does not publish skipped cases, failing grades, duplicates or cost discrepancies", () => {
  assert.throws(() => buildEvidence("EVP-331", records((report) => { report.cases[0].result = "NOT_RUN"; }), fixture), /RUN_INCOMPLETE/);
  assert.throws(() => buildEvidence("EVP-331", records(undefined, (review) => { review.grades[0].result = "FAIL"; }), fixture), /HUMAN_REVIEW_INCOMPLETE/);
  assert.throws(() => buildEvidence("EVP-331", records(undefined, (review) => { review.grades[1].viewport = "desktop"; }), fixture), /HUMAN_REVIEW_INCOMPLETE/);
  assert.throws(() => buildEvidence("EVP-331", records((report) => { report.costMicros += 1; }), fixture), /COST_NOT_RECONCILED/);
});

test("the plan retains non-widget events and unscheduled cases with a visible reason", () => {
  const corpus = loadCorpus();
  assert.equal(corpus.cases.length, corpus.webCases + corpus.longCases);
  assert.equal(corpus.longCases, 6);
  assert.equal(unavailable(corpus.cases.find((scenario) => scenario.id === "SEC-006")), "REQUIRES_NON_WIDGET_EVENT");
  assert.equal(unavailable(corpus.cases.find((scenario) => scenario.id === "SEC-021")), "SECURITY_FIXTURE_NOT_SCHEDULED");
  assert.equal(unavailable(corpus.cases.find((scenario) => scenario.id === "WIDGET-01")), null);
});

test("the browser runner schedules quota denial and rejects a loopback fixture in staging", () => {
  const runner = fileURLToPath(new URL("./gemini-widget.mjs", import.meta.url));
  const plan = spawnSync(process.execPath, [runner, "--plan", "--case=FAIL-011"], { encoding: "utf8" });
  assert.equal(plan.status, 0, plan.stderr);
  assert.deepEqual(JSON.parse(plan.stdout).byStatus, { VISITOR_ZERO_BUDGET: 1 });

  const rejected = spawnSync(process.execPath, [runner, "--run", "--case=WIDGET-01"], {
    encoding: "utf8",
    env: { ...process.env, CI: "", E2E_GEMINI_PROFILE: "staging", E2E_PANEL_ORIGIN: "https://panel.invalid",
      E2E_GEMINI_SITE_ORIGIN: "http://127.0.0.1:4000", E2E_GEMINI_SITE_PORT: "4000" },
  });
  assert.equal(rejected.status, 1);
  assert.equal(rejected.stderr.trim(), "FIXTURE_SITE_ORIGIN_REJECTED");
});

test("a full Gemini run checks profile coverage before the adapter can prepare any case", () => {
  const runner = fileURLToPath(new URL("./gemini-widget.mjs", import.meta.url));
  const env = {
    ...process.env, CI: "", E2E_GEMINI_PROFILE: "staging", E2E_PANEL_ORIGIN: "https://panel.invalid",
    E2E_GEMINI_CASE_WORKER: "1", E2E_GEMINI_MAX_COST_MICROS: "100", E2E_GEMINI_ADAPTER: process.execPath,
  };
  const planned = spawnSync(process.execPath, [runner, "--plan"], { encoding: "utf8", env });
  assert.equal(planned.status, 0, planned.stderr);
  const plan = JSON.parse(planned.stdout);
  assert.equal(plan.profile, "staging");
  assert.equal(plan.eligible + plan.blocked.length, plan.selected);
  assert.ok(plan.blocked.some(({ id, reason }) => id === "FAIL-004" && reason === "LOCAL_ADVISOR_FIXTURE_REQUIRED"));
  assert.ok(plan.blocked.some(({ id, reason }) => id === "FAIL-018" && reason === "LOCAL_PROVIDER_FIXTURE_REQUIRED"));
  assert.equal(plan.blocked.some(({ id }) => id === "FAIL-011"), false);

  const rejected = spawnSync(process.execPath, [runner, "--run"], { encoding: "utf8", env });
  assert.equal(rejected.status, 1);
  assert.equal(rejected.stderr.trim(), "CORPUS_INCOMPLETE_FOR_PROFILE");
  assert.deepEqual(JSON.parse(rejected.stdout), plan);

  const noClock = spawnSync(process.execPath, [runner, "--plan"], {
    encoding: "utf8", env: { ...env, E2E_GEMINI_PROFILE: "local", E2E_GEMINI_CASE_WORKER: "0" },
  });
  assert.equal(noClock.status, 0, noClock.stderr);
  const localPlan = JSON.parse(noClock.stdout);
  assert.ok(localPlan.blocked.some(({ reason }) => reason === "FIXED_CLOCK_WORKER_REQUIRED"));
  assert.equal(localPlan.eligible + localPlan.blocked.length, localPlan.selected);
});

test("a paid case must confirm its effective ledger cap before the browser sends a turn", () => {
  assert.equal(matchesCaseBudget(100, 100), true);
  assert.equal(matchesCaseBudget(100, 60), true);
  assert.equal(matchesCaseBudget(0, 0), true);
  for (const cap of [undefined, null, 0, -1, 100.5, 101, "100"]) {
    assert.equal(matchesCaseBudget(100, cap), false);
  }
  assert.equal(matchesCaseBudget(0, 1), false);
  assert.equal(matchesCaseBudget(Number.MAX_SAFE_INTEGER + 1, 1), false);
});

test("explicit fixture modes cover clock, dialect, inventory, provider and advisor cases without upgrading unsupported events", () => {
  const cases = Object.fromEntries(loadCorpus().cases.map((scenario) => [scenario.id, scenario]));
  for (const id of ["CRM-015", "CRM-568", "RIO-001", "RIO-009"]) assert.equal(unavailable(cases[id]), null, id);
  for (const id of ["DATA-007", "DATA-023"]) assert.equal(hasInventoryEvent(cases[id]), true, id);
  for (const id of ["FAIL-002", "FAIL-011", "FAIL-018", "FAIL-022"]) assert.equal(usesProviderFixture(cases[id]), true, id);
  for (const id of ["FAIL-004", "FAIL-010"]) assert.equal(usesAdvisorFixture(cases[id]), true, id);
  assert.equal(usesProviderFixture(cases["DATA-002"]), true);
  assert.equal(usesProviderFixture(cases["FAIL-003"]), true);
  assert.equal(unavailable({ ...cases["FAIL-003"], turns: cases["FAIL-003"].turns.slice(1) }), "REQUIRES_NON_WIDGET_EVENT");
  for (const id of ["FAIL-008", "FAIL-016"]) assert.equal(unavailable(cases[id]), "REQUIRES_NON_WIDGET_EVENT", id);
});

test("deterministic runs cannot stand in for a paid provider run in evidence", () => {
  assert.throws(() => buildEvidence("EVP-331", records((report) => { report.model = "gemini-widget-fixture"; }), fixture), /RUN_REPORT_INVALID/);
  assert.throws(() => buildEvidence("EVP-331", records((report) => { report.cases[0].result = "DETERMINISTIC_PASS"; }), fixture), /RUN_INCOMPLETE/);
});

test("rejects mixed providers, unfinished turns and mismatched per-case costs", () => {
  const check = (edit) => assert.throws(() => buildEvidence("EVP-331", records((report) => edit(report.cases[0])), fixture), /RUN_INCOMPLETE/);
  check((entry) => entry.runs.push({ gemini: false, providerFixture: true, status: "SUCCEEDED", inputTokens: 1, costMicros: 0 }));
  check((entry) => entry.runs.push({ gemini: true, providerFixture: false, status: "STARTED", inputTokens: 0, costMicros: 0 }));
  check((entry) => { entry.runs[0].providerFixture = true; });
  check((entry) => { delete entry.runs[0].providerFixture; });
  check((entry) => { entry.runs[0].costMicros = 19; });
  check((entry) => { entry.runs[0].inputTokens = "10"; });
});

test("a real environment can prove quota denial before Gemini without counting a simulated call", () => {
  const quotaCase = loadCorpus().cases.find(({ id }) => id === "FAIL-011");
  const corpus = { cases: [...fixture.cases, quotaCase] };
  const sources = (edit = () => {}) => records((report) => {
    for (const viewport of ["desktop", "mobile390"]) {
      const entry = {
        id: quotaCase.id, viewport, critical: true, result: "PENDING_REVIEW", failures: [], unchecked: [],
        runs: [{ gemini: true, providerFixture: false, decision: "HANDOFF", status: "FAILED", error_code: "QUOTA_EXCEEDED",
          inputTokens: 0, outputTokens: 0, costMicros: 0 }],
        usage: { calls: 0, committedMicros: 0, reserved: 0, released: 0, unknown: 0 },
        persistence: { "llm_calls.count": 0, "usage.monthly_cap_micros": 0, "usage_ledger.count": 0, "conversation.state": "WAITING_HUMAN" },
        providerFixture: null,
      };
      edit(entry);
      report.cases.push(entry);
    }
  });
  const summary = buildEvidence("EVP-331", sources(), corpus);
  assert.equal(summary.runs[0].viewports.desktop.passed, 2);
  assert.equal(summary.runs[0].costMicros, 40);
  const rejects = (edit) => assert.throws(() => buildEvidence("EVP-331", sources(edit), corpus), /RUN_INCOMPLETE/);
  rejects((entry) => { entry.runs[0].inputTokens = 1; });
  rejects((entry) => { entry.usage.calls = 1; });
  rejects((entry) => { entry.usage.released = 1; });
  rejects((entry) => { entry.persistence["usage_ledger.count"] = 1; });
  rejects((entry) => { entry.persistence["usage.monthly_cap_micros"] = 4; });
  rejects((entry) => { entry.persistence["conversation.state"] = "AI_ACTIVE"; });
  rejects((entry) => { entry.providerFixture = { verified: true }; });
});
