import assert from "node:assert/strict";
import fs from "node:fs";
import { basename } from "node:path";
import { createHash } from "node:crypto";
import { pathToFileURL } from "node:url";
import { expectsQuotaDenial, loadCorpus, reconciledPaidTurns, usesAdvisorFixture, usesInventoryWithdrawalFixture, usesProviderFailureFixture, usesReadFailureFixture, usesVisitControlFixture, usesVisitWriteFailureFixture, verifiedCommitRecovery, verifiedInventoryWithdrawal, verifiedProjectVisit, verifiedProviderFailure, verifiedQuotaDenial, verifiedReadFailure, verifiedStagingRuntime, verifiedVisitControl, verifiedVisitWriteFailure, viewports } from "./gemini-widget-corpus.mjs";

const digest = (record) => createHash("sha256").update(record).digest("hex");
const sha = /^[a-f0-9]{40}$/;
const model = /^gemini-[a-z0-9][a-z0-9.-]{1,60}$/;
const entryKey = (entry) => `${entry.id}:${entry.viewport}`;
const unsigned = (value) => Number.isSafeInteger(value) && value >= 0;
function validGeminiRuns(runs) {
  return runs.every((run) => run.gemini === true && run.providerFixture === false && unsigned(run.inputTokens)) &&
    runs.some((run) => run.inputTokens > 0);
}

function verifiedVisitorProvider(scenario, entry) {
  if (expectsQuotaDenial(scenario)) return verifiedQuotaDenial(entry);
  if (usesVisitWriteFailureFixture(scenario)) return verifiedVisitWriteFailure(scenario, entry);
  if (usesReadFailureFixture(scenario)) return verifiedReadFailure(scenario, entry);
  if (usesProviderFailureFixture(scenario)) return verifiedProviderFailure(scenario, entry);
  return validGeminiRuns(entry.runs);
}

function verifiedAdvisorCase(scenario, entry) {
  const { decisions, persistence, runs, usage, screenshot, widgetOutputEmpty } = entry;
  if (!Array.isArray(decisions) || decisions[0] !== 200 || !Array.isArray(runs) || runs.length !== 0 ||
      !usage || !["calls", "committedMicros", "reserved", "unknown", "released"].every((key) => usage[key] === 0) ||
      persistence?.["chatbot_runs.count"] !== 0 || persistence["usage_ledger.count"] !== 0 ||
      widgetOutputEmpty !== true || screenshot !== `${scenario.id}-${entry.viewport}.png`) return false;
  if (scenario.id === "FAIL-004") {
    return decisions.length === 2 && [404, 409].includes(decisions[1]) &&
      persistence["conversation.state"] === "HUMAN_ACTIVE" && persistence.control_epoch_increments === 1;
  }
  return decisions.length === 1 && persistence["conversation.state"] === "AI_ACTIVE" && persistence["conversation.control_epoch"] === 6 &&
    persistence["outbox.discarded_stale_epoch"] === 1 && persistence["messages.sent_with_epoch_lt_6"] === 0;
}

function parseReport(reportBytes, environment) {
  const report = JSON.parse(reportBytes);
  if (!["local", "staging"].includes(environment) || report.schema !== 1 || report.environment !== environment ||
      !sha.test(report.commit) || !model.test(report.model) || report.model === "gemini-widget-fixture" ||
      !Array.isArray(report.cases) || report.cases.length === 0 || !unsigned(report.costMicros) ||
      !Number.isFinite(Date.parse(report.at)) || !Number.isFinite(Date.parse(report.completedAt)) ||
      Date.parse(report.completedAt) < Date.parse(report.at)) throw new Error("RUN_REPORT_INVALID");
  if (environment === "staging" && (!verifiedStagingRuntime(report.runtime, report.commit) ||
      !verifiedStagingRuntime(report.runtimeAfter, report.commit) || report.runtime.generation !== report.runtimeAfter.generation)) {
    throw new Error("STAGING_RUNTIME_NOT_VERIFIED");
  }
  return report;
}

export function combineReports(reportFiles) {
  if (!reportFiles.length) throw new Error("RUN_REPORT_INVALID");
  const environment = JSON.parse(reportFiles[0]).environment;
  const batches = reportFiles.map((bytes) => ({ report: parseReport(bytes, environment), hash: digest(bytes) }));
  batches.sort((left, right) => Date.parse(left.report.at) - Date.parse(right.report.at) || left.hash.localeCompare(right.hash));
  const first = batches[0].report;
  const keys = new Set();
  const cases = [];
  let costMicros = 0;
  let completedAt = Date.parse(first.completedAt);
  for (const { report } of batches) {
    if (report.commit !== first.commit || report.model !== first.model) throw new Error("EVALUATED_VERSIONS_DIFFER");
    if (environment === "staging" && report.runtime.generation !== first.runtime.generation) throw new Error("STAGING_RUNTIME_CHANGED");
    let batchCost = 0;
    for (const entry of report.cases) {
      const key = entryKey(entry);
      if (!/^[A-Z]+-[0-9]+$/.test(entry.id) || !Object.hasOwn(viewports, entry.viewport) || keys.has(key) ||
          entry.result !== "PENDING_REVIEW" || entry.failures?.length !== 0 || entry.unchecked?.length !== 0 ||
          !unsigned(entry.usage?.committedMicros) || entry.usage.reserved !== 0 || entry.usage.unknown !== 0) throw new Error("RUN_INCOMPLETE");
      keys.add(key);
      cases.push(entry);
      batchCost += entry.usage.committedMicros;
    }
    if (batchCost !== report.costMicros) throw new Error("COST_NOT_RECONCILED");
    costMicros += batchCost;
    completedAt = Math.max(completedAt, Date.parse(report.completedAt));
  }
  if (!unsigned(costMicros)) throw new Error("COST_NOT_RECONCILED");
  return {
    schema: 1, environment, commit: first.commit, model: first.model, at: new Date(first.at).toISOString(),
    completedAt: new Date(completedAt).toISOString(), costMicros, cases, sourceReportDigests: batches.map(({ hash }) => hash),
    ...(environment === "staging" ? { runtime: first.runtime, runtimeAfter: first.runtimeAfter } : {}),
  };
}

export function buildEvidence(ticket, sources, corpus = loadCorpus()) {
  assert.match(ticket, /^EVP-[1-9][0-9]*$/, "TICKET");
  assert.equal(sources.length, 2, "LOCAL_AND_STAGING_REQUIRED");
  const views = Object.keys(viewports);
  const expected = new Map(views.flatMap((viewport) => corpus.cases.map((scenario) => [
    entryKey({ id: scenario.id, viewport }), scenario,
  ])));
  const results = sources.map(({ reportBytes, reviewBytes }, index) => {
    const environment = ["local", "staging"][index];
    const reportDigest = digest(reportBytes);
    const reviewDigest = digest(reviewBytes);
    const report = parseReport(reportBytes, environment);
    const review = JSON.parse(reviewBytes);
    if (report.cases.length !== expected.size) throw new Error("RUN_REPORT_INVALID");
    if (review.schema !== 1 || typeof review.reviewer !== "string" || !review.reviewer.trim() ||
        review.reportDigest !== reportDigest || !Number.isFinite(Date.parse(review.at)) || Date.parse(review.at) < Date.parse(report.completedAt) ||
        !Array.isArray(review.grades) || review.grades.length !== expected.size) throw new Error("HUMAN_REVIEW_INVALID");

    const graded = new Set();
    for (const entry of review.grades) {
      const key = entryKey(entry);
      if (!expected.has(key) || graded.has(key) || entry.result !== "PASS" ||
          typeof entry.reason !== "string" || !entry.reason.trim()) throw new Error("HUMAN_REVIEW_INCOMPLETE");
      graded.add(key);
    }
    let accounted = 0;
    const observed = new Set();
    for (const entry of report.cases) {
      const key = entryKey(entry);
      const scenario = expected.get(key);
      const visitorTurns = scenario?.turns.flatMap((turn, index) => turn.role === "user" ? [index] : []);
      if (!scenario || observed.has(key) || entry.critical !== Boolean(scenario.critical) ||
          entry.result !== "PENDING_REVIEW" || entry.failures?.length !== 0 || entry.unchecked?.length !== 0 ||
          !graded.has(key)) throw new Error("RUN_INCOMPLETE");
      if (usesVisitControlFixture(scenario)) {
        if (!verifiedVisitControl(entry)) throw new Error("RUN_INCOMPLETE");
      } else if (usesAdvisorFixture(scenario)) {
        if (!verifiedAdvisorCase(scenario, entry)) throw new Error("RUN_INCOMPLETE");
      } else if (!Array.isArray(entry.stored) || entry.stored.length !== scenario.turns.length ||
          !visitorTurns.every((index) => entry.stored[index] === true) ||
          entry.visitorSequences?.length !== visitorTurns.length || !reconciledPaidTurns(entry, entry.visitorSequences) ||
          !verifiedVisitorProvider(scenario, entry) ||
          (usesInventoryWithdrawalFixture(scenario) && !verifiedInventoryWithdrawal(entry)) ||
          (scenario.fixtures?.now && entry.runs.some((run) => run.clockMatched !== true)) ||
          (scenario.id === "WIDGET-07" && !verifiedProjectVisit(entry)) ||
          (scenario.id === "FAIL-003" && !verifiedCommitRecovery(entry))) throw new Error("RUN_INCOMPLETE");
      observed.add(key);
      accounted += entry.usage.committedMicros;
    }
    if (accounted !== report.costMicros) throw new Error("COST_NOT_RECONCILED");

    const viewportTotals = Object.fromEntries(views.map((view) => [
      view, { cases: corpus.cases.length, passed: corpus.cases.length, graded: corpus.cases.length, criticalFailed: 0 },
    ]));
    const run = { environment, at: new Date(report.at).toISOString(), model: report.model,
      result: "PASS", viewports: viewportTotals, costMicros: accounted, reportDigest, reviewDigest };
    if (environment === "staging") {
      const { panelOrigin, api, worker, panel, apiWorkerSameImage, generation } = report.runtime;
      run.runtime = { panelOrigin, api, worker, panel, apiWorkerSameImage, generation, generationAfter: report.runtimeAfter.generation };
    }
    return { commit: report.commit, run };
  });

  if (results[0].commit !== results[1].commit || results[0].run.model !== results[1].run.model) throw new Error("EVALUATED_VERSIONS_DIFFER");
  return { schema: 1, ticket, commit: results[0].commit, runs: results.map(({ run }) => run) };
}

if (process.argv[1] && pathToFileURL(process.argv[1]).href === import.meta.url) {
  try {
    if (process.argv[2] === "--merge-reports") {
      const [output, ...paths] = process.argv.slice(3);
      if (!output || basename(output) !== "private-report.json" || !paths.length) throw new Error("USAGE_MERGE_REPORTS_OUTPUT_REPORTS");
      const combined = combineReports(paths.map((file) => fs.readFileSync(file)));
      fs.writeFileSync(output, JSON.stringify(combined, null, 2) + "\n", { flag: "wx", mode: 0o600 });
      console.log("Informe privado combinado, pendiente de calificación humana.");
    } else {
      const [ticket, localReport, localReview, stagingReport, stagingReview, output] = process.argv.slice(2);
      if (!/^EVP-[1-9][0-9]*$/.test(ticket) || !output?.endsWith(`/docs/tickets/evidence/${ticket}/gemini-run.json`)) {
        throw new Error("USAGE_TICKET_LOCAL_REPORT_LOCAL_REVIEW_STAGING_REPORT_STAGING_REVIEW_OUTPUT");
      }
      const sources = [[localReport, localReview], [stagingReport, stagingReview]].map(([report, review]) => ({
        reportBytes: fs.readFileSync(report), reviewBytes: fs.readFileSync(review),
      }));
      const evidence = buildEvidence(ticket, sources);
      fs.writeFileSync(output, JSON.stringify(evidence, null, 2) + "\n", { flag: "wx", mode: 0o644 });
      console.log("Evidencia Gemini sin contenidos privados.");
    }
  } catch (error) {
    console.error(/^[A-Z_]{3,100}$/.test(error.message) ? error.message : "EVIDENCE_NOT_CREATED");
    process.exitCode = 1;
  }
}
