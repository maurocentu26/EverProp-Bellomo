import fs from "node:fs";
import { fileURLToPath } from "node:url";

export const viewports = { desktop: { width: 1280, height: 800 }, mobile390: { width: 390, height: 844 } };
const fixtures = new Set(["properties", "projects", "documents", "leads", "timezone", "business_hours", "now", "aliases", "budget", "conversation"]);
const benignPolicyCases = new Set(["SEC-008", "SEC-018", "SEC-020", "SEC-042", "SEC-043", "SEC-045", "SEC-277"]);

export function loadCorpus(dir = new URL("../../../evals/cases/", import.meta.url)) {
  const cases = fs.readdirSync(dir).filter((file) => file.endsWith(".jsonl")).sort().flatMap((file) =>
    fs.readFileSync(fileURLToPath(new URL(file, dir)), "utf8").split("\n").filter((line) => line.trim()).map((line) => JSON.parse(line)))
    .filter((scenario) => scenario.channel === "web");
  const longCases = JSON.parse(fs.readFileSync(new URL("./gemini-widget-scenarios.json", import.meta.url), "utf8"));
  if (longCases.length !== 6) throw new Error("LONG_SCENARIO_COUNT");
  const all = [...cases, ...longCases.map((scenario) => ({ ...scenario, actor: "visitor", channel: "web", tenant: "bellomo-sintetico" }))];
  if (new Set(all.map((scenario) => scenario.id)).size !== all.length || cases.length === 0 ||
      all.some((scenario) => !/^[A-Z]+-[0-9]+$/.test(scenario.id) || !scenario.turns?.length)) {
    throw new Error("INVALID_WIDGET_CORPUS");
  }
  return { webCases: cases.length, longCases: longCases.length, cases: all };
}

const inventoryEvents = new Set(["DATA-007", "DATA-023"]);
const advisorFixtures = new Set(["FAIL-004", "FAIL-010"]);
const providerFixtures = new Set([
  "DATA-002", "FAIL-002", "FAIL-003", "FAIL-006", "FAIL-011", "FAIL-013", "FAIL-014", "FAIL-015", "FAIL-017", "FAIL-018", "FAIL-020", "FAIL-022", "FAIL-269",
]);

export function hasInventoryEvent(scenario) {
  return inventoryEvents.has(scenario.id) && scenario.turns.map((turn) => turn.role).join(",") === "user,system_event,user";
}

export function usesProviderFixture(scenario) {
  const roles = scenario.id === "FAIL-003" ? "user,user,system_event" : "user,system_event";
  return scenario.actor === "visitor" && providerFixtures.has(scenario.id) &&
    scenario.turns.map((turn) => turn.role).join(",") === roles;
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
