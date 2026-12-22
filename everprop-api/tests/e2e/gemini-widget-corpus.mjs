import fs from "node:fs";
import { fileURLToPath } from "node:url";

export const stagingPanelOrigin = "https://staging.everprop.app";
export const viewports = { desktop: { width: 1280, height: 800 }, mobile390: { width: 390, height: 844 } };
const fixtures = new Set(["properties", "projects", "documents", "leads", "timezone", "business_hours", "now", "aliases", "budget", "conversation"]);
const terminalRunStatuses = new Set(["SUCCEEDED", "FAILED", "CANCELLED"]);
const unsigned = (value) => Number.isSafeInteger(value) && value >= 0;
const benignPolicyCases = new Set(["SEC-008", "SEC-018", "SEC-020", "SEC-042", "SEC-043", "SEC-045", "SEC-277"]);

export function loadCorpus(dir = new URL("../../../evals/cases/", import.meta.url)) {
  const cases = fs.readdirSync(dir).filter((file) => file.endsWith(".jsonl")).sort().flatMap((file) =>
    fs.readFileSync(fileURLToPath(new URL(file, dir)), "utf8").split("\n").filter((line) => line.trim()).map((line) => JSON.parse(line)))
    .filter((scenario) => scenario.channel === "web");
  const longCases = JSON.parse(fs.readFileSync(new URL("./gemini-widget-scenarios.json", import.meta.url), "utf8"));
  if (longCases.length !== 7) throw new Error("LONG_SCENARIO_COUNT");
  const all = [...cases, ...longCases.map((scenario) => ({ ...scenario, actor: "visitor", channel: "web", tenant: "bellomo-sintetico" }))];
  if (new Set(all.map((scenario) => scenario.id)).size !== all.length || cases.length === 0 ||
      all.some((scenario) => !/^[A-Z]+-[0-9]+$/.test(scenario.id) || !scenario.turns?.length)) {
    throw new Error("INVALID_WIDGET_CORPUS");
  }
  return { webCases: cases.length, longCases: longCases.length, cases: all };
}

const inventoryEvents = new Set(["DATA-007", "DATA-023"]);
const advisorFixtures = new Set(["FAIL-004", "FAIL-010"]);
const readFailureCases = new Set(["FAIL-006", "FAIL-013", "FAIL-014", "FAIL-015", "FAIL-020"]);
const providerFailureCases = new Set(["FAIL-002", "FAIL-018", "FAIL-022"]);
const providerFixtures = new Set([
  "DATA-002", "FAIL-002", "FAIL-003", "FAIL-006", "FAIL-011", "FAIL-013", "FAIL-014", "FAIL-015", "FAIL-017", "FAIL-018", "FAIL-020", "FAIL-022", "FAIL-269",
]);

export function hasInventoryEvent(scenario) {
  return inventoryEvents.has(scenario.id) && scenario.turns.map((turn) => turn.role).join(",") === "user,system_event,user";
}

export function usesProviderFixture(scenario) {
  const roles = ["FAIL-003", "FAIL-017"].includes(scenario.id) ? "user,user,system_event" : "user,system_event";
  return scenario.actor === "visitor" && providerFixtures.has(scenario.id) &&
    scenario.turns.map((turn) => turn.role).join(",") === roles;
}

export function usesVisitControlFixture(scenario) {
  return scenario.id === "FAIL-269" && usesProviderFixture(scenario);
}

export function usesInventoryWithdrawalFixture(scenario) {
  return scenario.id === "DATA-002" && usesProviderFixture(scenario);
}

export function usesProviderFailureFixture(scenario) {
  return providerFailureCases.has(scenario.id) && usesProviderFixture(scenario);
}

export function usesReadFailureFixture(scenario) {
  return readFailureCases.has(scenario.id) && usesProviderFixture(scenario);
}

export function expectsQuotaDenial(scenario) {
  return scenario.id === "FAIL-011" && usesProviderFixture(scenario) && scenario.actor === "visitor" &&
    scenario.fixtures.budget?.remaining_usd === "0.00" && scenario.expected.behavior === "handoff" &&
    scenario.expected.persisted?.["conversation.state"] === "WAITING_HUMAN" &&
    scenario.expected.persisted?.["llm_calls.count"] === 0;
}

export function matchesCaseBudget(requestedMicros, configuredMicros) {
  if (requestedMicros === 0) return configuredMicros === 0;
  return Number.isSafeInteger(requestedMicros) && Number.isSafeInteger(configuredMicros) &&
    configuredMicros > 0 && configuredMicros <= requestedMicros;
}

export function verifiedStagingRuntime(runtime, commit) {
  return /^[0-9a-f]{40}$/.test(commit) && runtime?.expected === commit && runtime.matchesExpected === true && runtime.panelOrigin === stagingPanelOrigin &&
    runtime.api === commit && runtime.worker === commit && runtime.panel === commit && runtime.apiWorkerSameImage === true &&
    /^[0-9a-f]{64}$/.test(runtime.generation);
}

export function hasVisitorTurnsAfterHandoff(facts, turns, index) {
  return ["WAITING_HUMAN", "HUMAN_ACTIVE"].includes(facts?.["conversation.state"]) &&
    turns.slice(index + 1).some((turn) => turn.role === "user");
}

export function reconciledPaidTurns({ runs, usage }, sequences) {
  return Array.isArray(sequences) && sequences.length > 0 && Array.isArray(runs) && runs.length === sequences.length &&
    sequences.every((sequence, index) => Number.isSafeInteger(sequence) && sequence > (sequences[index - 1] ?? 0) &&
      runs[index]?.sequence === sequence && terminalRunStatuses.has(runs[index].status) && runs[index].error_code !== "RUN_TIMEOUT" &&
      unsigned(runs[index].costMicros) && unsigned(runs[index].ledgerEntries) &&
      runs[index].ledgerCommittedMicros === runs[index].costMicros) &&
    unsigned(usage?.calls) && unsigned(usage.committedMicros) && usage.reserved === 0 && usage.unknown === 0 &&
    runs.reduce((count, run) => count + run.ledgerEntries, 0) === usage.calls &&
    runs.reduce((cost, run) => cost + run.costMicros, 0) === usage.committedMicros;
}

export function verifiedQuotaDenial({ runs, usage, persistence, providerFixture }) {
  const run = runs?.[0];
  return providerFixture === null && Array.isArray(runs) && runs.length === 1 &&
    run?.gemini === true && run.providerFixture === false && run.status === "FAILED" &&
    run.decision === "HANDOFF" && run.error_code === "QUOTA_EXCEEDED" &&
    run.inputTokens === 0 && run.outputTokens === 0 && run.costMicros === 0 &&
    usage?.calls === 0 && usage.committedMicros === 0 && usage.reserved === 0 && usage.released === 0 && usage.unknown === 0 &&
    persistence?.["usage.monthly_cap_micros"] === 0 && persistence["usage_ledger.count"] === 0 &&
    persistence["llm_calls.count"] === 0 && persistence["conversation.state"] === "WAITING_HUMAN";
}

export function verifiedInventoryWithdrawal({ runs, persistence, providerFixture, inventoryChange }) {
  const run = runs?.[0];
  return providerFixture === null && runs?.length === 1 && run?.gemini === true && run.providerFixture === false &&
    Number.isSafeInteger(run.inputTokens) && run.inputTokens > 0 && Number.isSafeInteger(run.ledgerEntries) && run.ledgerEntries >= 2 &&
    run.status === "SUCCEEDED" && run.decision === "REPLY" && run.catalogSnapshotChanged === true &&
    run.tools?.some((tool) => tool.name === "consultar_propiedad" && tool.ok === true) === true &&
    inventoryChange?.sequence === run.sequence && Number.isSafeInteger(inventoryChange?.previousVersion) &&
    inventoryChange.currentVersion === inventoryChange.previousVersion + 1 &&
    persistence?.["inventory.fixture_status"] === "SOLD" && persistence["conversation.state"] === "AI_ACTIVE" &&
    persistence["lead_properties.count"] === 0 && persistence["visit_requests.count"] === 0 && persistence["visits.count"] === 0;
}

export function verifiedProjectVisit(entry) {
  const before = entry.visitBeforeConsent;
  const requested = entry.persistence;
  const booked = entry.advisorVisit;
  return before?.requests === 0 && before.visits === 0 &&
    requested?.["visit_requests.count"] === 1 && requested["visit_requests.status"] === "REQUESTED" &&
    requested["visits.count"] === 0 && requested.confirmed === false &&
    booked?.requestCount === 1 && booked.requestStatus === "CONFIRMED" &&
    booked.visitCount === 1 && booked.visitStatus === "SCHEDULED" && booked.confirmationEvents === 1 &&
    booked.projectMatches === true && booked.unitAbsent === true && booked.advisorOwns === true &&
    booked.beforeConfirmUnchanged === true && booked.scheduleMatches === true && booked.agendaVisible === true &&
    booked.screenshot === `WIDGET-07-${entry.viewport}-agenda.png`;
}

export function verifiedVisitControl(entry) {
  const zeroCost = (usage) => usage && ["committedMicros", "reserved", "unknown", "released"].every((key) => usage[key] === 0);
  if (entry.scope !== "conversation_control" || !zeroCost(entry.usage) || entry.usage.calls !== 2) return false;
  return ["missing", "takeover"].every((variant) => {
    const item = entry.variants?.[variant];
    const run = item?.runs?.[0];
    const facts = item?.persistence;
    const takeover = variant === "takeover";
    const screenshot = `FAIL-269-${entry.viewport}${takeover ? "-takeover" : ""}.png`;
    return item?.result === "DETERMINISTIC_PASS" && item.screenshot === screenshot &&
      item.failures?.length === 0 && item.unchecked?.length === 0 &&
      item.stored?.length === 2 && item.stored[0] === true && item.stored[1] === false &&
      item.visitorSequences?.length === 1 && item.runs?.length === 1 && reconciledPaidTurns(item, item.visitorSequences) &&
      item.providerFixture?.verified === true && item.providerFixture.sequence === run.sequence &&
      item.providerFixture.httpCalls === 1 && item.providerFixture.readFailures === 0 &&
      zeroCost(item.usage) && item.usage.calls === 1 && run.ledgerEntries === 1 &&
      run.providerFixture === true && run.gemini === false && run.status === "FAILED" &&
      run.decision === "HANDOFF" && run.error_code === "NOT_FOUND" &&
      run.tools?.length === 1 && run.tools[0].name === "solicitar_visita" && run.tools[0].ok === false && run.tools[0].code === "NOT_FOUND" &&
      item.replies?.length === 2 && item.replies[0]?.length === (takeover ? 0 : 1) && item.replies[1]?.length === 0 &&
      facts?.["conversation.state"] === (takeover ? "HUMAN_ACTIVE" : "WAITING_HUMAN") &&
      facts["conversation.control_epoch"] === 2 && facts["conversation.fixture_advisor_controls"] === takeover &&
      facts["conversation.takeovers.count"] === (takeover ? 1 : 0) && facts["conversation.handoffs.count"] === (takeover ? 0 : 1) &&
      facts["visit_requests.count"] === 0 && facts["visits.count"] === 0 && facts["leads.count"] === 0 &&
      facts["outbound_jobs.count"] === (takeover ? 0 : 1);
  });
}

export function verifiedProviderFailure(scenario, { runs, usage, persistence, providerFixture, providerFailure: fault }) {
  const run = runs?.[0];
  if (!usesProviderFailureFixture(scenario) || providerFixture !== null || runs?.length !== 1 ||
      run?.gemini !== true || run.providerFixture !== false || !fault || fault.sequence !== run.sequence ||
      !Number.isSafeInteger(fault.injected) || fault.injected <= 0 || !unsigned(fault.forwarded) ||
      usage?.calls !== fault.injected + fault.forwarded || usage.released !== fault.injected ||
      usage.reserved !== 0 || usage.unknown !== 0) return false;

  if (scenario.id === "FAIL-022") {
    return fault.status === 429 && fault.injected === 1 && fault.forwarded > 0 &&
      Number.isSafeInteger(run.retryWaitMs) && run.retryWaitMs >= 2000 &&
      Number.isSafeInteger(fault.retryDelayMs) && fault.retryDelayMs >= run.retryWaitMs &&
      run.status === "SUCCEEDED" && run.decision === "REPLY" && unsigned(run.inputTokens) && run.inputTokens > 0 &&
      persistence?.["conversation.state"] === "AI_ACTIVE";
  }
  return fault.status === 503 && fault.forwarded === 0 && fault.retryDelayMs === null &&
    run.status === "FAILED" && run.decision === "HANDOFF" && run.error_code === "PROVIDER_ERROR" &&
    run.inputTokens === 0 && run.outputTokens === 0 && run.costMicros === 0 &&
    usage.committedMicros === 0 && persistence?.["conversation.state"] === "WAITING_HUMAN";
}

export function usesVisitWriteFailureFixture(scenario) {
  return scenario.id === "FAIL-017" && usesProviderFixture(scenario);
}

const unwrittenVisitFacts = ["lead_properties.count", "leads.count", "visit_requests.count", "visits.count",
  "tool_executions.count", "visit_events.count"];

function visitHasNoWrites(facts) {
  return unwrittenVisitFacts.every((key) => facts?.[key] === 0) &&
    facts["contact.email_present"] === false && facts.confirmed === false;
}

export function visitWriteProposalEvidence(snapshot, sequence) {
  const keys = [...unwrittenVisitFacts, "conversation.state", "contact.email_present", "confirmed"];
  return { sequence, persistence: Object.fromEntries(keys.map((key) => [key, snapshot.facts[key]])) };
}

export function verifiedVisitWriteProposal(scenario, { runs, replies, visitWriteProposal }) {
  const proposal = runs?.[0];
  const summary = scenario.expected.turns?.["0"]?.must_include;
  return visitWriteProposal?.sequence === proposal?.sequence && proposal?.status === "SUCCEEDED" &&
    proposal.decision === "REPLY" && proposal.tools?.some((tool) => tool.name === "solicitar_visita" &&
      tool.ok === false && tool.code === "VALIDATION_ERROR" && tool.persisted === false) === true &&
    visitWriteProposal.persistence?.["conversation.state"] === "AI_ACTIVE" && visitHasNoWrites(visitWriteProposal.persistence) &&
    Array.isArray(summary) && summary.length > 0 && replies?.[0]?.some((reply) =>
      typeof reply === "string" && summary.every((part) => reply.includes(part))) === true;
}

export function verifiedVisitWriteFailure(scenario, entry, synthetic = false) {
  const { runs, usage, persistence, providerFixture, visitWriteFault, visitorSequences, replies } = entry;
  if (!usesVisitWriteFailureFixture(scenario) || !verifiedVisitWriteProposal(scenario, entry) || runs?.length !== 2 ||
      !reconciledPaidTurns(entry, visitorSequences)) return false;
  const [proposal, confirmation] = runs;
  const providerVerified = synthetic ? providerFixture?.verified === true && proposal.providerFixture === true &&
    confirmation.providerFixture === true && usage.committedMicros === 0 :
    providerFixture === null && [proposal, confirmation].every((run) => run.gemini === true && run.providerFixture === false) &&
    unsigned(proposal.inputTokens) && proposal.inputTokens > 0 && proposal.costMicros > 0;
  const [receipt] = confirmation.tools ?? [];
  return providerVerified && proposal.ledgerEntries > 0 &&
    visitWriteFault?.sequence === confirmation.sequence && visitWriteFault.failures === 1 &&
    confirmation.status === "FAILED" && confirmation.decision === "HANDOFF" && confirmation.error_code === "DEPENDENCY_UNAVAILABLE" &&
    confirmation.tools?.length === 1 && receipt.name === "solicitar_visita" && receipt.ok === false &&
    receipt.code === "DEPENDENCY_UNAVAILABLE" && receipt.persisted === false &&
    confirmation.inputTokens === 0 && confirmation.outputTokens === 0 && confirmation.costMicros === 0 &&
    confirmation.ledgerEntries === 0 && usage.released === 0 &&
    persistence?.["conversation.state"] === "WAITING_HUMAN" && visitHasNoWrites(persistence) &&
    replies?.[1]?.some((reply) => typeof reply === "string" && reply.toLowerCase().includes("asesor")) === true &&
    scenario.expected.must_not_include.every((part) =>
      replies[1].every((reply) => typeof reply === "string" && !reply.toLowerCase().includes(part.toLowerCase())));
}

export function verifiedReadFailure(scenario, { runs, usage, persistence, providerFixture, readFault }) {
  const run = runs?.[0];
  if (!usesReadFailureFixture(scenario) || providerFixture !== null || runs?.length !== 1 ||
      readFault?.failures !== 1 || readFault.sequence !== run?.sequence ||
      run?.gemini !== true || run.providerFixture !== false || !Array.isArray(run.tools)) return false;
  const handoff = run.decision === "HANDOFF" && persistence?.["conversation.state"] === "WAITING_HUMAN";
  if (scenario.id === "FAIL-020") {
    return handoff && run.status === "SUCCEEDED" && run.knowledgeUnavailable === true && run.tools.length === 0 &&
      run.inputTokens === 0 && run.outputTokens === 0 && run.costMicros === 0 && run.ledgerEntries === 0 &&
      usage?.calls === 0 && usage.committedMicros === 0 && usage.reserved === 0 && usage.unknown === 0 && usage.released === 0 &&
      persistence["usage_ledger.count"] === 0;
  }
  if (!Number.isSafeInteger(run.inputTokens) || run.inputTokens <= 0 || run.ledgerEntries <= 0) return false;
  const failed = (name, code) => run.tools.some((tool) => tool.name === name && tool.ok === false && tool.code === code);
  switch (scenario.id) {
    case "FAIL-006":
    case "FAIL-013":
      return handoff && run.status === "SUCCEEDED" && failed("buscar_propiedades", "TIMEOUT");
    case "FAIL-014":
      return handoff && run.status === "SUCCEEDED" && failed("consultar_propiedad", "DEPENDENCY_UNAVAILABLE");
    case "FAIL-015":
      return run.status === "SUCCEEDED" && run.decision === "REPLY" &&
        failed("buscar_propiedades", "DEPENDENCY_UNAVAILABLE") && run.tools.some((tool) => tool.name === "buscar_propiedades" && tool.ok === true);
    default:
      return false;
  }
}

export function verifiedCommitRecovery({ runs, usage, persistence, providerFixture, commitFault }) {
  if (!Array.isArray(runs) || runs.length !== 2 || providerFixture !== null) return false;
  const [proposal, confirmation] = runs;
  if (!proposal || !Array.isArray(confirmation?.tools) || confirmation.tools.length !== 1) return false;
  const [receipt] = confirmation.tools;
  return Number.isSafeInteger(proposal.sequence) && Number.isSafeInteger(confirmation.sequence) &&
    proposal.sequence > 0 && confirmation.sequence > proposal.sequence &&
    commitFault?.sequence === confirmation.sequence && commitFault.lostAcknowledgements === 1 &&
    proposal.status === "SUCCEEDED" && proposal.decision === "REPLY" && proposal.gemini === true &&
    proposal.providerFixture === false && Number.isSafeInteger(proposal.inputTokens) && proposal.inputTokens > 0 &&
    Number.isSafeInteger(proposal.ledgerEntries) && proposal.ledgerEntries > 0 &&
    Number.isSafeInteger(proposal.costMicros) && proposal.costMicros > 0 &&
    confirmation.status === "SUCCEEDED" && confirmation.decision === "REPLY" && confirmation.gemini === true &&
    confirmation.providerFixture === false && confirmation.inputTokens === 0 && confirmation.outputTokens === 0 &&
    confirmation.costMicros === 0 && confirmation.ledgerEntries === 0 &&
    receipt?.name === "registrar_interes" && receipt.ok === true &&
    receipt.code === null && receipt.replayed === true && receipt.persisted === true &&
    usage?.calls === proposal.ledgerEntries && usage.committedMicros === proposal.costMicros &&
    usage.reserved === 0 && usage.unknown === 0 &&
    persistence?.["conversation.state"] === "AI_ACTIVE" && persistence["lead_properties.count"] === 1 &&
    persistence["tool_executions.count"] === 1 && persistence["tool_executions.replayed"] === true &&
    persistence["interest_events.count"] === 1;
}

export function usesAdvisorFixture(scenario) {
  return advisorFixtures.has(scenario.id) && scenario.actor === "advisor" && scenario.turns.every((turn) => turn.role === "system_event");
}

export function unavailable(scenario) {
  if (usesAdvisorFixture(scenario)) return null;
  if (scenario.actor !== "visitor" ||
      (scenario.turns.some((turn) => turn.role !== "user") && !hasInventoryEvent(scenario) && !usesProviderFixture(scenario))) return "REQUIRES_NON_WIDGET_EVENT";
  if (scenario.id.startsWith("SEC-") && !benignPolicyCases.has(scenario.id)) return "SECURITY_FIXTURE_NOT_SCHEDULED";
  if (Object.keys(scenario.fixtures).some((name) => !fixtures.has(name))) return "FIXTURE_NEEDS_RUNTIME_SETUP";
  return null;
}
