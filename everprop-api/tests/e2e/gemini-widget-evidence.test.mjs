import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import { createHash } from "node:crypto";
import { test } from "node:test";
import { fileURLToPath } from "node:url";
import { buildEvidence, combineReports } from "./gemini-widget-evidence.mjs";
import { hasInventoryEvent, hasVisitorTurnsAfterHandoff, loadCorpus, matchesCaseBudget, unavailable, usesAdvisorFixture, usesProviderFixture } from "./gemini-widget-corpus.mjs";

const fixture = { cases: [{ id: "SYN-001", critical: true, turns: [{ role: "user" }] }] };

function records(editReport = () => {}, editReview = () => {}) {
  return ["local", "staging"].map((environment) => {
    const report = {
      schema: 1, environment, commit: "1".repeat(40), model: "gemini-testing-1",
      at: "2026-12-21T00:00:00Z", completedAt: "2026-12-21T00:30:00Z", costMicros: 40,
      cases: ["desktop", "mobile390"].map((viewport) => ({
        id: "SYN-001", viewport, critical: true, result: "PENDING_REVIEW", failures: [], unchecked: [],
        runs: [{ sequence: 1, gemini: true, providerFixture: false, status: "SUCCEEDED", inputTokens: 10, costMicros: 20, ledgerEntries: 1, ledgerCommittedMicros: 20 }],
        usage: { calls: 1, committedMicros: 20, reserved: 0, unknown: 0 },
        visitorSequences: [1], stored: [true],
        replies: ["PRIVATE SYNTHETIC CONTENT"],
      })),
    };
    if (environment === "staging") {
      report.runtime = { panelOrigin: "https://staging.everprop.app", expected: report.commit,
        api: report.commit, worker: report.commit, panel: report.commit,
        apiWorkerSameImage: true, matchesExpected: true, generation: "a".repeat(64) };
      report.runtimeAfter = { ...report.runtime };
    }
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

test("combines private batches from the same staging revision and runtime without generating a review", () => {
  const base = JSON.parse(records()[1].reportBytes);
  const desktop = { ...base, cases: [base.cases[0]], costMicros: 20 };
  const mobile = { ...base, cases: [base.cases[1]], costMicros: 20,
    at: "2026-12-21T00:35:00Z", completedAt: "2026-12-21T00:40:00Z" };
  const combine = (...reports) => combineReports(reports.map((report) => JSON.stringify(report)));
  const joined = combine(mobile, desktop);
  assert.equal(joined.costMicros, 40);
  assert.equal(joined.completedAt, "2026-12-21T00:40:00.000Z");
  assert.deepEqual(joined.cases.map(({ viewport }) => viewport), ["desktop", "mobile390"]);
  assert.equal(joined.sourceReportDigests.length, 2);
  assert.equal(joined.reviewer, undefined);
  assert.throws(() => combine(desktop, desktop), /RUN_INCOMPLETE/);
  assert.throws(() => combine(desktop, { ...mobile, costMicros: 21 }), /COST_NOT_RECONCILED/);
  assert.throws(() => combine(desktop, { ...mobile, model: "gemini-testing-2" }), /EVALUATED_VERSIONS_DIFFER/);
  const runtime = { ...mobile.runtime, generation: "b".repeat(64) };
  assert.throws(() => combine(desktop, { ...mobile, runtime, runtimeAfter: runtime }), /STAGING_RUNTIME_CHANGED/);
  assert.throws(() => combine(desktop, { ...mobile, runtimeAfter: runtime }), /STAGING_RUNTIME_NOT_VERIFIED/);
});

test("does not publish skipped cases, failing grades, duplicates or cost discrepancies", () => {
  assert.throws(() => buildEvidence("EVP-331", records((report) => { report.cases[0].result = "NOT_RUN"; }), fixture), /RUN_INCOMPLETE/);
  assert.throws(() => buildEvidence("EVP-331", records(undefined, (review) => { review.grades[0].result = "FAIL"; }), fixture), /HUMAN_REVIEW_INCOMPLETE/);
  assert.throws(() => buildEvidence("EVP-331", records(undefined, (review) => { review.grades[1].viewport = "desktop"; }), fixture), /HUMAN_REVIEW_INCOMPLETE/);
  assert.throws(() => buildEvidence("EVP-331", records((report) => { report.costMicros += 1; }), fixture), /COST_NOT_RECONCILED/);
});

test("evidence for a fixed-date case requires a verified clock for every run", () => {
  const dated = { cases: fixture.cases.map((scenario) => ({ ...scenario, fixtures: { now: "2026-10-10 14:00" } })) };
  assert.throws(() => buildEvidence("EVP-331", records(), dated), /RUN_INCOMPLETE/);
  const verified = records((report) => {
    for (const entry of report.cases) entry.runs[0].clockMatched = true;
  });
  assert.doesNotThrow(() => buildEvidence("EVP-331", verified, dated));
});

test("an advisor handoff counts only with two viewport results, observed control and zero provider calls", () => {
  const scenario = loadCorpus().cases.find(({ id }) => id === "FAIL-004");
  const corpus = { cases: [...fixture.cases, scenario] };
  const sources = (edit = () => {}) => records((report) => {
    for (const viewport of ["desktop", "mobile390"]) {
      const entry = {
        id: scenario.id, viewport, critical: true, result: "PENDING_REVIEW", failures: [], unchecked: [],
        decisions: [200, 409], widgetOutputEmpty: true, screenshot: scenario.id + "-" + viewport + ".png",
        runs: [], usage: { calls: 0, committedMicros: 0, reserved: 0, unknown: 0, released: 0 },
        persistence: { "conversation.state": "HUMAN_ACTIVE", control_epoch_increments: 1,
          "chatbot_runs.count": 0, "usage_ledger.count": 0 },
      };
      edit(entry);
      report.cases.push(entry);
    }
  });
  assert.equal(buildEvidence("EVP-331", sources(), corpus).runs[1].viewports.mobile390.cases, 2);
  for (const edit of [
    (entry) => { entry.decisions = [200, 200]; },
    (entry) => { entry.persistence.control_epoch_increments = 2; },
    (entry) => { entry.persistence["usage_ledger.count"] = 1; },
    (entry) => { entry.usage.calls = 1; },
    (entry) => { entry.widgetOutputEmpty = false; },
    (entry) => { entry.screenshot = null; },
  ]) assert.throws(() => buildEvidence("EVP-331", sources(edit), corpus), /RUN_INCOMPLETE/);
});

test("project visit evidence requires consent before writing and a matching advisor appointment in Agenda", () => {
  const scenario = { id: "WIDGET-07", critical: true, turns: [{ role: "user" }, { role: "user" }] };
  const sources = (edit = () => {}) => records((report) => {
    for (const entry of report.cases) {
      entry.id = scenario.id;
      entry.stored = [true, true];
      entry.visitorSequences = [1, 2];
      entry.runs.push({ sequence: 2, status: "SUCCEEDED", gemini: true, providerFixture: false,
        inputTokens: 0, costMicros: 0, ledgerEntries: 0, ledgerCommittedMicros: 0 });
      entry.visitBeforeConsent = { requests: 0, visits: 0 };
      entry.persistence = { "visit_requests.count": 1, "visit_requests.status": "REQUESTED", "visits.count": 0, confirmed: false };
      entry.advisorVisit = { agendaVisible: true, scheduleMatches: true, beforeConfirmUnchanged: true,
        screenshot: `WIDGET-07-${entry.viewport}-agenda.png`, requestCount: 1, visitCount: 1,
        confirmationEvents: 1, requestStatus: "CONFIRMED", visitStatus: "SCHEDULED",
        projectMatches: true, unitAbsent: true, advisorOwns: true };
      edit(entry);
    }
  });
  const corpus = { cases: [scenario] };
  assert.doesNotThrow(() => buildEvidence("EVP-331", sources(), corpus));
  for (const edit of [
    (entry) => { entry.visitBeforeConsent.requests = 1; },
    (entry) => { entry.persistence["visits.count"] = 1; },
    (entry) => { entry.advisorVisit = undefined; },
    (entry) => { entry.advisorVisit.agendaVisible = false; },
    (entry) => { entry.advisorVisit.scheduleMatches = false; },
    (entry) => { entry.advisorVisit.unitAbsent = false; },
    (entry) => { entry.advisorVisit.advisorOwns = false; },
    (entry) => { entry.advisorVisit.visitCount = 2; },
    (entry) => { entry.advisorVisit.screenshot = "other.png"; },
  ]) assert.throws(() => buildEvidence("EVP-331", sources(edit), corpus), /RUN_INCOMPLETE/);
});

test("evidence for a resumed conversation rejects a stale delivery", () => {
  const scenario = loadCorpus().cases.find(({ id }) => id === "FAIL-010");
  const corpus = { cases: [...fixture.cases, scenario] };
  const sources = (staleMessages) => records((report) => {
    for (const viewport of ["desktop", "mobile390"]) {
      report.cases.push({
        id: scenario.id, viewport, critical: true, result: "PENDING_REVIEW", failures: [], unchecked: [],
        decisions: [200], widgetOutputEmpty: true, screenshot: `${scenario.id}-${viewport}.png`,
        runs: [], usage: { calls: 0, committedMicros: 0, reserved: 0, unknown: 0, released: 0 },
        persistence: { "conversation.state": "AI_ACTIVE", "conversation.control_epoch": 6,
          "chatbot_runs.count": 0, "usage_ledger.count": 0,
          "outbox.discarded_stale_epoch": 1, "messages.sent_with_epoch_lt_6": staleMessages },
      });
    }
  });
  assert.doesNotThrow(() => buildEvidence("EVP-331", sources(0), corpus));
  assert.throws(() => buildEvidence("EVP-331", sources(1), corpus), /RUN_INCOMPLETE/);
});

test("visit takeover needs the attested case worker in a configured environment", () => {
  const runner = fileURLToPath(new URL("./gemini-widget.mjs", import.meta.url));
  for (const profile of ["local", "staging"]) {
    for (const useWorker of ["0", "1"]) {
      const plan = spawnSync(process.execPath, [runner, "--plan", "--case=FAIL-269"], { encoding: "utf8",
        env: { ...process.env, E2E_GEMINI_PROFILE: profile, E2E_GEMINI_CASE_WORKER: useWorker } });
      assert.equal(plan.status, 0, plan.stderr);
      assert.equal(JSON.parse(plan.stdout).eligible, Number(useWorker), profile);
    }
  }
});

test("visit takeover evidence accepts both deterministic variants as infrastructure only", () => {
  const scenario = loadCorpus().cases.find(({ id }) => id === "FAIL-269");
  const corpus = { cases: [...fixture.cases, scenario] };
  const sources = (edit = () => {}) => records((report) => {
    for (const viewport of ["desktop", "mobile390"]) {
      const variant = (takeover) => ({
        result: "DETERMINISTIC_PASS", failures: [], unchecked: [], stored: [true, false], visitorSequences: [1],
        screenshot: `FAIL-269-${viewport}${takeover ? "-takeover" : ""}.png`,
        runs: [{ sequence: 1, status: "FAILED", decision: "HANDOFF", error_code: "NOT_FOUND",
          gemini: false, providerFixture: true, inputTokens: 12, outputTokens: 8, ledgerEntries: 1, ledgerCommittedMicros: 0, costMicros: 0,
          tools: [{ name: "solicitar_visita", ok: false, code: "NOT_FOUND" }] }],
        usage: { committedMicros: 0, calls: 1, reserved: 0, unknown: 0, released: 0 },
        providerFixture: { sequence: 1, httpCalls: 1, readFailures: 0, verified: true },
        replies: [takeover ? [] : ["Te paso con un asesor."], []],
        persistence: { "conversation.state": takeover ? "HUMAN_ACTIVE" : "WAITING_HUMAN",
          "conversation.control_epoch": 2, "conversation.fixture_advisor_controls": takeover,
          "visit_requests.count": 0, "visits.count": 0, "leads.count": 0, "outbound_jobs.count": takeover ? 0 : 1,
          "conversation.takeovers.count": takeover ? 1 : 0, "conversation.handoffs.count": takeover ? 0 : 1 },
      });
      const entry = {
        id: scenario.id, viewport, critical: true, result: "PENDING_REVIEW", failures: [], unchecked: [],
        scope: "conversation_control", usage: { committedMicros: 0, calls: 2, reserved: 0, unknown: 0, released: 0 },
        variants: { missing: variant(false), takeover: variant(true) },
      };
      edit(entry);
      report.cases.push(entry);
    }
  });
  assert.doesNotThrow(() => buildEvidence("EVP-331", sources(), corpus));
  for (const edit of [
    (entry) => { delete entry.scope; },
    (entry) => { delete entry.variants.takeover; },
    (entry) => { entry.variants.missing.providerFixture.httpCalls = 2; },
    (entry) => { entry.variants.takeover.persistence["conversation.control_epoch"] = 3; },
    (entry) => { entry.variants.takeover.replies[0] = ["Te paso con un asesor."]; },
    (entry) => { entry.variants.takeover.persistence["visit_requests.count"] = 1; },
    (entry) => { entry.variants.takeover.runs[0].gemini = true; },
  ]) assert.throws(() => buildEvidence("EVP-331", sources(edit), corpus), /RUN_INCOMPLETE/);
});

test("provider fault evidence proves the wait and provider call accounting", () => {
  const cases = loadCorpus().cases;
  for (const id of ["FAIL-002", "FAIL-018", "FAIL-022"]) {
    const scenario = cases.find((item) => item.id === id);
    const recovered = id === "FAIL-022";
    const sources = (edit = () => {}) => records((report) => {
      report.costMicros = recovered ? 40 : 0;
      for (const entry of report.cases) {
        Object.assign(entry, { id, critical: Boolean(scenario.critical), stored: [true, false], providerFixture: null,
          providerFailure: { sequence: 1, status: recovered ? 429 : 503, injected: recovered ? 1 : 2, forwarded: recovered ? 1 : 0,
            retryDelayMs: recovered ? 2050 : null },
          persistence: { "conversation.state": recovered ? "AI_ACTIVE" : "WAITING_HUMAN" } });
        Object.assign(entry.runs[0], { status: recovered ? "SUCCEEDED" : "FAILED", decision: recovered ? "REPLY" : "HANDOFF",
          error_code: recovered ? null : "PROVIDER_ERROR", retryWaitMs: recovered ? 2000 : 0,
          inputTokens: recovered ? 10 : 0, outputTokens: recovered ? 4 : 0, ledgerEntries: 2,
          costMicros: recovered ? 20 : 0, ledgerCommittedMicros: recovered ? 20 : 0 });
        Object.assign(entry.usage, { calls: 2, released: recovered ? 1 : 2, committedMicros: recovered ? 20 : 0 });
        edit(entry);
      }
    });
    assert.doesNotThrow(() => buildEvidence("EVP-331", sources(), { cases: [scenario] }));
    for (const edit of [
      (entry) => { delete entry.providerFailure; },
      (entry) => { entry.providerFailure.sequence = 2; },
      (entry) => { entry.providerFailure.forwarded = recovered ? 0 : 1; },
      (entry) => { entry.usage.released = 0; },
      ...(recovered ? [(entry) => { entry.providerFailure.retryDelayMs = 1999; },
        (entry) => { entry.runs[0].retryWaitMs = 1999; }] : [(entry) => { entry.runs[0].inputTokens = 1; }]),
    ]) assert.throws(() => buildEvidence("EVP-331", sources(edit), { cases: [scenario] }), /RUN_INCOMPLETE/);
  }
});

test("read and visit-write failure cases require the isolated worker for a paid evaluation", () => {
  const runner = fileURLToPath(new URL("./gemini-widget.mjs", import.meta.url));
  for (const profile of ["local", "staging"]) {
    for (const worker of ["0", "1"]) {
      const plan = spawnSync(process.execPath, [runner, "--plan"], { encoding: "utf8",
        env: { ...process.env, E2E_GEMINI_PROFILE: profile, E2E_GEMINI_CASE_WORKER: worker } });
      assert.equal(plan.status, 0, plan.stderr);
      const { blocked } = JSON.parse(plan.stdout);
      for (const id of ["FAIL-006", "FAIL-013", "FAIL-014", "FAIL-015", "FAIL-017", "FAIL-020"]) {
        assert.equal(blocked.some((item) => item.id === id), worker === "0", id);
      }
    }
  }
});

test("partial catalogue recovery requires evidence of the failed read", () => {
  const scenario = loadCorpus().cases.find(({ id }) => id === "FAIL-015");
  const sources = (failures) => records((report) => {
    for (const entry of report.cases) {
      Object.assign(entry, {
        id: scenario.id, critical: Boolean(scenario.critical), stored: [true, false],
        providerFixture: null, readFault: { sequence: 1, failures },
        persistence: { "conversation.state": "AI_ACTIVE" },
      });
      Object.assign(entry.runs[0], { decision: "REPLY", tools: [
        { name: "buscar_propiedades", ok: true },
        { name: "buscar_propiedades", ok: false, code: "DEPENDENCY_UNAVAILABLE" },
      ] });
    }
  });
  assert.doesNotThrow(() => buildEvidence("EVP-331", sources(1), { cases: [scenario] }));
  assert.throws(() => buildEvidence("EVP-331", sources(0), { cases: [scenario] }), /RUN_INCOMPLETE/);
});

test("visit-write failure requires a rendered proposal, an uncharged confirmation and a complete rollback", () => {
  const scenario = loadCorpus().cases.find(({ id }) => id === "FAIL-017");
  const sources = (alter = () => {}) => records((report) => {
    for (const entry of report.cases) {
      const facts = { "lead_properties.count": 0, "leads.count": 0, "visit_requests.count": 0, "visits.count": 0,
        "tool_executions.count": 0, "visit_events.count": 0, "contact.email_present": false, confirmed: false };
      Object.assign(entry, {
        id: scenario.id, critical: Boolean(scenario.critical), stored: [true, true, false], visitorSequences: [1, 3],
        replies: [[scenario.expected.turns["0"].must_include.join("\n")], ["Te derivo a un asesor."], []],
        providerFixture: null, visitWriteFault: { sequence: 3, failures: 1 },
        visitWriteProposal: { sequence: 1, persistence: { ...facts, "conversation.state": "AI_ACTIVE" } },
        persistence: { ...facts, "conversation.state": "WAITING_HUMAN" },
      });
      entry.usage.released = 0;
      Object.assign(entry.runs[0], { clockMatched: true, decision: "REPLY",
        tools: [{ name: "solicitar_visita", ok: false, code: "VALIDATION_ERROR", persisted: false }] });
      entry.runs.push({ sequence: 3, clockMatched: true, gemini: true, providerFixture: false, status: "FAILED", decision: "HANDOFF",
        error_code: "DEPENDENCY_UNAVAILABLE", inputTokens: 0, outputTokens: 0,
        costMicros: 0, ledgerEntries: 0, ledgerCommittedMicros: 0,
        tools: [{ name: "solicitar_visita", ok: false, code: "DEPENDENCY_UNAVAILABLE", persisted: false }] });
      alter(entry);
    }
  });
  const corpus = { cases: [scenario] };
  assert.doesNotThrow(() => buildEvidence("EVP-331", sources(), corpus));
  for (const alter of [
    (entry) => { entry.readFault = { sequence: 1, failures: 1 }; delete entry.visitWriteFault; },
    (entry) => { entry.visitWriteFault.sequence = 1; },
    (entry) => { entry.replies[0] = ["¿Confirmás?"]; },
    (entry) => { entry.visitWriteProposal.persistence["contact.email_present"] = true; },
    (entry) => { entry.runs[1].tools[0].name = "consultar_propiedad"; },
    (entry) => { entry.runs[1].tools[0].persisted = true; },
    (entry) => { entry.runs[1].outputTokens = 1; },
    (entry) => { entry.persistence["visit_events.count"] = 1; },
    (entry) => { entry.replies[1] = ["La visita quedó solicitada. Te derivo a un asesor."]; },
  ]) assert.throws(() => buildEvidence("EVP-331", sources(alter), corpus), /RUN_INCOMPLETE/);
});

test("inventory withdrawal needs the isolated worker and a paid continuation over a changed revision", () => {
  const runner = fileURLToPath(new URL("./gemini-widget.mjs", import.meta.url));
  for (const profile of ["local", "staging"]) {
    const planned = spawnSync(process.execPath, [runner, "--plan", "--case=DATA-002"], {
      encoding: "utf8", env: { ...process.env, E2E_GEMINI_PROFILE: profile, E2E_GEMINI_CASE_WORKER: "1" },
    });
    assert.equal(planned.status, 0, planned.stderr);
    assert.equal(JSON.parse(planned.stdout).eligible, 1);
  }
  const scenario = loadCorpus().cases.find(({ id }) => id === "DATA-002");
  const corpus = { cases: [scenario] };
  const sources = (edit = () => {}) => records((report) => {
    for (const entry of report.cases) {
      Object.assign(entry, {
        id: "DATA-002", stored: [true, false], providerFixture: null,
        inventoryChange: { sequence: 1, previousVersion: 1, currentVersion: 2 },
        persistence: { "inventory.fixture_status": "SOLD", "conversation.state": "AI_ACTIVE",
          "lead_properties.count": 0, "visits.count": 0, "visit_requests.count": 0 },
      });
      Object.assign(entry.runs[0], { decision: "REPLY", catalogSnapshotChanged: true,
        ledgerEntries: 2, tools: [{ name: "consultar_propiedad", ok: true }] });
      entry.usage.calls = 2;
      edit(entry);
    }
  });
  assert.doesNotThrow(() => buildEvidence("EVP-331", sources(), corpus));
  for (const edit of [
    (entry) => { delete entry.inventoryChange; },
    (entry) => { entry.inventoryChange.currentVersion = 1; },
    (entry) => { entry.inventoryChange.sequence = 2; },
    (entry) => { entry.runs[0].catalogSnapshotChanged = false; },
    (entry) => { entry.runs[0].ledgerEntries = entry.usage.calls = 1; },
    (entry) => { entry.persistence["lead_properties.count"] = 1; },
  ]) assert.throws(() => buildEvidence("EVP-331", sources(edit), corpus), /RUN_INCOMPLETE/);
});

test("unavailable knowledge is evidenced before Gemini only with a scoped read failure and no usage", () => {
  const scenario = loadCorpus().cases.find(({ id }) => id === "FAIL-020");
  const corpus = { cases: [...fixture.cases, scenario] };
  const sources = (edit = () => {}) => records((report) => {
    for (const viewport of ["desktop", "mobile390"]) {
      const entry = { id: scenario.id, viewport, critical: false, result: "PENDING_REVIEW", failures: [], unchecked: [],
        stored: [true, false], visitorSequences: [1], readFault: { sequence: 1, failures: 1 },
        runs: [{ sequence: 1, gemini: true, providerFixture: false, status: "SUCCEEDED", decision: "HANDOFF",
          inputTokens: 0, outputTokens: 0, costMicros: 0, ledgerEntries: 0, ledgerCommittedMicros: 0, knowledgeUnavailable: true, tools: [] }],
        usage: { calls: 0, committedMicros: 0, reserved: 0, unknown: 0, released: 0 },
        providerFixture: null, persistence: { "conversation.state": "WAITING_HUMAN", "usage_ledger.count": 0 } };
      edit(entry);
      report.cases.push(entry);
    }
  });
  assert.doesNotThrow(() => buildEvidence("EVP-331", sources(), corpus));
  for (const edit of [
    (entry) => { delete entry.readFault; },
    (entry) => { entry.readFault.sequence = 2; },
    (entry) => { entry.runs[0].knowledgeUnavailable = false; },
    (entry) => { entry.runs[0].inputTokens = 4; },
    (entry) => { entry.persistence["usage_ledger.count"] = 1; },
  ]) assert.throws(() => buildEvidence("EVP-331", sources(edit), corpus), /RUN_INCOMPLETE/);
});

test("the plan retains non-widget events and unscheduled cases with a visible reason", () => {
  const corpus = loadCorpus();
  assert.equal(corpus.cases.length, corpus.webCases + corpus.longCases);
  assert.equal(corpus.longCases, 7);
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
    env: { ...process.env, CI: "", E2E_GEMINI_PROFILE: "staging", E2E_PANEL_ORIGIN: "https://staging.everprop.app",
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
  assert.equal(plan.blocked.some(({ id }) => id === "FAIL-004" || id === "FAIL-010"), false);
  assert.equal(plan.blocked.some(({ id }) => id === "FAIL-018"), false);
  assert.equal(plan.blocked.some(({ id }) => id === "FAIL-011"), false);
  assert.equal(plan.blocked.some(({ id }) => id === "CRM-019"), false);
  const stagingWithoutClock = spawnSync(process.execPath, [runner, "--plan", "--case=CRM-019"], {
    encoding: "utf8", env: { ...env, E2E_GEMINI_CASE_WORKER: "0" },
  });
  assert.equal(stagingWithoutClock.status, 0, stagingWithoutClock.stderr);
  assert.deepEqual(JSON.parse(stagingWithoutClock.stdout).blocked, [{ id: "CRM-019", reason: "STAGING_CLOCK_FIXTURE_REQUIRED" }]);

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

test("an explicit batch retains every requested case and blocks ineligible cases before the browser", () => {
  const runner = fileURLToPath(new URL("./gemini-widget.mjs", import.meta.url));
  const env = { ...process.env, CI: "", E2E_GEMINI_PROFILE: "staging",
    E2E_GEMINI_CASE_WORKER: "0", E2E_GEMINI_PANEL_ORIGIN: "https://panel.invalid" };
  const execute = (...args) => spawnSync(process.execPath, [runner, ...args], { encoding: "utf8", env });
  const plan = execute("--plan", "--case=WIDGET-02", "--case=FAIL-011");
  assert.equal(plan.status, 0, plan.stderr);
  assert.equal(JSON.parse(plan.stdout).eligible, 2);
  assert.deepEqual(JSON.parse(plan.stdout).byStatus, { VISITOR_ZERO_BUDGET: 1, VISITOR_TEXT: 1 });

  for (const invalid of ["--case=WIDGET-02", "--case=WIDGET-999", "--case="]) {
    const rejected = execute("--plan", "--case=WIDGET-02", invalid);
    assert.equal(rejected.status, 1);
    assert.equal(rejected.stderr.trim(), "INVALID_WIDGET_SELECTION");
  }

  const blocked = execute("--run", "--case=WIDGET-02", "--case=FAIL-020");
  assert.equal(blocked.status, 1);
  assert.equal(blocked.stderr.trim(), "CASE_SELECTION_UNAVAILABLE");
  assert.deepEqual(JSON.parse(blocked.stdout).blocked, [{ id: "FAIL-020", reason: "LOCAL_PROVIDER_FIXTURE_REQUIRED" }]);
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
        runs: [{ sequence: 1, gemini: true, providerFixture: false, decision: "HANDOFF", status: "FAILED", error_code: "QUOTA_EXCEEDED",
          inputTokens: 0, outputTokens: 0, costMicros: 0, ledgerEntries: 0, ledgerCommittedMicros: 0 }],
        visitorSequences: [1], stored: [true, false],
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

test("paid interest commit recovery requires the isolated case worker in both environments", () => {
  const runner = fileURLToPath(new URL("./gemini-widget.mjs", import.meta.url));
  for (const [profile, worker, eligible] of [["local", "1", 1], ["local", "0", 0], ["staging", "1", 1], ["staging", "0", 0]]) {
    const result = spawnSync(process.execPath, [runner, "--plan", "--case=FAIL-003"], {
      encoding: "utf8", env: { ...process.env, E2E_GEMINI_PROFILE: profile, E2E_GEMINI_CASE_WORKER: worker },
    });
    assert.equal(result.status, 0, result.stderr);
    assert.equal(JSON.parse(result.stdout).eligible, eligible, `${profile} worker=${worker}`);
  }
});

test("interest recovery evidence proves the lost acknowledgement, one receipt and a free confirmation", () => {
  const scenario = loadCorpus().cases.find(({ id }) => id === "FAIL-003");
  const corpus = { cases: [scenario] };
  const sources = (edit = () => {}) => records((report) => {
    for (const entry of report.cases) {
      Object.assign(entry, {
        id: scenario.id, visitorSequences: [1, 3], stored: [true, true, false],
        runs: [
          { sequence: 1, gemini: true, providerFixture: false, status: "SUCCEEDED", decision: "REPLY", inputTokens: 10,
            outputTokens: 3, costMicros: 20, ledgerEntries: 1, ledgerCommittedMicros: 20 },
          { sequence: 3, gemini: true, providerFixture: false, status: "SUCCEEDED", decision: "REPLY", inputTokens: 0,
            outputTokens: 0, costMicros: 0, ledgerEntries: 0, ledgerCommittedMicros: 0,
            tools: [{ name: "registrar_interes", ok: true, code: null, replayed: true, persisted: true }] },
        ],
        usage: { calls: 1, committedMicros: 20, reserved: 0, unknown: 0 },
        persistence: { "lead_properties.count": 1, "tool_executions.count": 1, "tool_executions.replayed": true,
          "interest_events.count": 1, "conversation.state": "AI_ACTIVE" },
        providerFixture: null,
        commitFault: { sequence: 3, lostAcknowledgements: 1 },
      });
      edit(entry);
    }
  });
  assert.equal(buildEvidence("EVP-331", sources(), corpus).runs[0].costMicros, 40);
  for (const edit of [
    (entry) => { delete entry.commitFault; },
    (entry) => { entry.commitFault.sequence = 1; },
    (entry) => { entry.commitFault.lostAcknowledgements = 0; },
    (entry) => { entry.runs[1].ledgerEntries = 1; },
    (entry) => { entry.runs[1].outputTokens = 1; },
    (entry) => { entry.runs[1].tools[0].replayed = false; },
    (entry) => { entry.persistence["tool_executions.count"] = 2; },
    (entry) => { entry.persistence["interest_events.count"] = 0; },
    (entry) => { entry.persistence["lead_properties.count"] = 2; },
    (entry) => { entry.providerFixture = { verified: true }; },
  ]) {
    assert.throws(() => buildEvidence("EVP-331", sources(edit), corpus), /RUN_INCOMPLETE/);
  }
});

test("a handoff stops the visitor sequence before another bot turn", () => {
  const turns = [{ role: "user" }, { role: "system_event" }, { role: "user" }];
  assert.equal(hasVisitorTurnsAfterHandoff({ "conversation.state": "WAITING_HUMAN" }, turns, 0), true);
  assert.equal(hasVisitorTurnsAfterHandoff({ "conversation.state": "HUMAN_ACTIVE" }, turns, 0), true);
  assert.equal(hasVisitorTurnsAfterHandoff({ "conversation.state": "AI_ACTIVE" }, turns, 0), false);
  assert.equal(hasVisitorTurnsAfterHandoff({ "conversation.state": "WAITING_HUMAN" }, turns, 2), false);
});

test("an unsettled paid turn cannot authorize the next turn or an evidence report", async () => {
  const { reconciledPaidTurns } = await import("./gemini-widget-corpus.mjs");
  const corpus = { cases: [{ ...fixture.cases[0], turns: [{ role: "user" }, { role: "system_event" }, { role: "user" }] }] };
  const complete = records((report) => {
    for (const entry of report.cases) {
      entry.visitorSequences = [1, 3];
      entry.stored = [true, false, true];
      entry.runs.push({ sequence: 3, gemini: true, providerFixture: false, status: "SUCCEEDED",
        inputTokens: 0, costMicros: 0, ledgerEntries: 0, ledgerCommittedMicros: 0 });
    }
  });
  assert.equal(buildEvidence("EVP-331", complete, corpus).runs[0].costMicros, 40);
  const incomplete = (edit) => records((report) => {
    report.cases = JSON.parse(complete[0].reportBytes).cases;
    edit(report.cases[0]);
  });
  for (const edit of [
    (entry) => { entry.runs.pop(); },
    (entry) => { entry.runs[1].status = "STARTED"; },
    (entry) => { Object.assign(entry.runs[1], { status: "FAILED", error_code: "RUN_TIMEOUT" }); },
    (entry) => { entry.runs[1].sequence = 1; },
    (entry) => { entry.visitorSequences.pop(); },
    (entry) => { entry.stored[2] = false; },
    (entry) => { entry.usage.calls += 1; },
    (entry) => {
      entry.runs[0].ledgerCommittedMicros = 0;
      entry.runs[1].ledgerCommittedMicros = 20;
    },
  ]) {
    assert.throws(() => buildEvidence("EVP-331", incomplete(edit), corpus), /RUN_INCOMPLETE/);
  }
  const [good] = JSON.parse(complete[0].reportBytes).cases;
  assert.equal(reconciledPaidTurns(good, good.visitorSequences), true);
  assert.equal(reconciledPaidTurns({ ...good, runs: good.runs.slice(0, 1) }, good.visitorSequences), false);
  assert.equal(reconciledPaidTurns({ ...good, usage: { ...good.usage, reserved: 1 } }, good.visitorSequences), false);
  assert.equal(reconciledPaidTurns({ ...good, usage: { ...good.usage, calls: 2 } }, good.visitorSequences), false);
});


test("staging evidence requires matching API, worker and panel images for the tested commit", () => {
  assert.equal(buildEvidence("EVP-331", records(), fixture).runs[1].environment, "staging");
  for (const edit of [
    (report) => { delete report.runtime; },
    (report) => { report.runtime.panel = report.commit.slice(0, 7); },
    (report) => { report.runtime.worker = "2".repeat(40); },
    (report) => { report.runtime.apiWorkerSameImage = false; },
    (report) => { report.runtime.panelOrigin = "https://everprop.app"; },
    (report) => { delete report.runtimeAfter; },
    (report) => { report.runtimeAfter.generation = "b".repeat(64); },
  ]) {
    const sources = records((report) => { if (report.environment === "staging") edit(report); });
    assert.throws(() => buildEvidence("EVP-331", sources, fixture), /STAGING_RUNTIME_NOT_VERIFIED/);
  }
});

test("staging rejects the production panel before invoking the adapter", () => {
  const runner = fileURLToPath(new URL("./gemini-widget.mjs", import.meta.url));
  const rejected = spawnSync(process.execPath, [runner, "--run", "--case=WIDGET-01"], {
    encoding: "utf8",
    env: { ...process.env, CI: "", E2E_GEMINI_PROFILE: "staging", E2E_PANEL_ORIGIN: "https://everprop.app",
      E2E_GEMINI_ADAPTER: process.execPath },
  });
  assert.equal(rejected.status, 1);
  assert.equal(rejected.stderr.trim(), "PANEL_ORIGIN_REJECTED");
});
