import fs from "node:fs";
import http from "node:http";
import os from "node:os";
import path from "node:path";
import { execFileSync, spawnSync } from "node:child_process";
import { randomBytes } from "node:crypto";
import { once } from "node:events";
import { setTimeout as delay } from "node:timers/promises";
import { fileURLToPath, pathToFileURL } from "node:url";
import { expectsQuotaDenial, hasInventoryEvent, hasVisitorTurnsAfterHandoff, loadCorpus, matchesCaseBudget, reconciledPaidTurns, stagingPanelOrigin, unavailable, usesAdvisorFixture, usesInventoryWithdrawalFixture, usesProviderFailureFixture, usesProviderFixture, usesReadFailureFixture, usesVisitControlFixture, usesVisitWriteFailureFixture, verifiedCommitRecovery, verifiedInventoryWithdrawal, verifiedProjectVisit, verifiedProviderFailure, verifiedQuotaDenial, verifiedReadFailure, verifiedStagingRuntime, verifiedVisitControl, verifiedVisitWriteFailure, verifiedVisitWriteProposal, viewports, visitWriteProposalEvidence } from "./gemini-widget-corpus.mjs";

import { confirmVisitAsAdvisor, runAdvisorFixture } from "./gemini-widget-advisor.mjs";

const corpus = loadCorpus();
const apiDir = fileURLToPath(new URL("../../", import.meta.url));
const title = "Chat sintético de evaluación";
const stagingRunId = process.env.E2E_GEMINI_RUN_ID ?? randomBytes(16).toString("hex");
const defaultStagingSite = "https://bellomito-qa.invalid";
const profiles = ["synthetic", "local", "staging"];
const UUID = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
const flags = process.argv.slice(2);
const requestedCases = flags.filter((flag) => flag.startsWith("--case=")).map((flag) => flag.slice(7));
const selectedIds = new Set(requestedCases);
const cases = selectedIds.size ? corpus.cases.filter((scenario) => selectedIds.has(scenario.id)) : corpus.cases;

function fixtureMarkup(panel, widget) {
  return `<!doctype html><html lang="es"><meta name="viewport" content="width=device-width, initial-scale=1"><title>${title}</title><body><script src="${panel}/eversys-widget.js" data-widget-id="${widget}" data-title="${title}" defer></script></body></html>`;
}

function needsCaseWorker(scenario) {
  return scenario.fixtures.now || scenario.id === "FAIL-003" || usesInventoryWithdrawalFixture(scenario) ||
    usesReadFailureFixture(scenario) || usesProviderFailureFixture(scenario) || usesVisitControlFixture(scenario);
}

function unavailableForProfile(scenario, profile, caseWorkerEnabled) {
  const reason = unavailable(scenario);
  if (reason) return reason;
  const quotaDenial = profile !== "synthetic" && expectsQuotaDenial(scenario);
  const paidWorkerFixture = profile !== "synthetic" && caseWorkerEnabled && needsCaseWorker(scenario);
  if (usesProviderFixture(scenario) && !quotaDenial && !paidWorkerFixture && (profile !== "synthetic" || !caseWorkerEnabled)) {
    return "LOCAL_PROVIDER_FIXTURE_REQUIRED";
  }
  if (profile === "staging" && scenario.fixtures.now && !caseWorkerEnabled) return "STAGING_CLOCK_FIXTURE_REQUIRED";
  if (profile === "local" && scenario.fixtures.now && !caseWorkerEnabled) return "FIXED_CLOCK_WORKER_REQUIRED";
  return null;
}

function plan(profile, caseWorkerEnabled) {
  const byStatus = {};
  for (const scenario of cases) {
    const status = unavailable(scenario) ?? (usesAdvisorFixture(scenario) ? "ADVISOR_CONTROL_FIXTURE" :
      expectsQuotaDenial(scenario) ? "VISITOR_ZERO_BUDGET" : usesInventoryWithdrawalFixture(scenario) ? "VISITOR_INVENTORY_WITHDRAWAL" :
      usesVisitWriteFailureFixture(scenario) ? "VISITOR_VISIT_WRITE_FAILURE" :
      usesReadFailureFixture(scenario) ? "VISITOR_READ_FAILURE" : usesProviderFailureFixture(scenario) ? "VISITOR_PROVIDER_FAILURE" :
      usesVisitControlFixture(scenario) ? "VISITOR_VISIT_CONTROL_FIXTURE" : usesProviderFixture(scenario) ? "LOCAL_PROVIDER_FIXTURE" :
      scenario.fixtures.now ? "VISITOR_FIXED_CLOCK" : hasInventoryEvent(scenario) ? "VISITOR_INVENTORY_EVENT" : "VISITOR_TEXT");
    byStatus[status] = (byStatus[status] ?? 0) + 1;
  }
  const result = { webCases: corpus.webCases, longCases: corpus.longCases, viewports, selected: cases.length, byStatus };
  if (!profile) return result;
  if (!profiles.includes(profile)) throw new Error("PROFILE_REQUIRED");
  const blocked = cases.flatMap((scenario) => {
    const reason = unavailableForProfile(scenario, profile, caseWorkerEnabled);
    return reason ? [{ id: scenario.id, reason }] : [];
  });
  return { ...result, profile, eligible: cases.length - blocked.length, blocked };
}

function useProbe(profile, op, input = {}) {
  const adapter = process.env.E2E_GEMINI_ADAPTER;
  const compose = process.env.COMPOSE_PROJECT_NAME;
  if (!adapter && (!compose || profile === "staging")) throw new Error("ISOLATED_ADAPTER_REQUIRED");
  const command = adapter ?? "docker";
  const args = adapter ? [] : [
    "compose", "--project-name", compose, "exec", "-T",
    "-e", `E2E_GEMINI_RUNTIME_SHA=${process.env.E2E_GEMINI_RUNTIME_SHA ?? ""}`,
    "everprop-api-php", "php", "tests/e2e/gemini-widget-probe.php",
  ];
  const call = spawnSync(command, args, {
    cwd: apiDir, input: JSON.stringify({ ...input, profile, op, ...(profile === "staging" ? { runId: stagingRunId } : {}) }), encoding: "utf8", timeout: 30_000,
    maxBuffer: 512 * 1024, stdio: ["pipe", "pipe", "pipe"],
  });
  let result;
  try {
    result = JSON.parse(call.stdout);
  } catch {
    throw new Error("PROBE_UNAVAILABLE");
  }
  if (call.status !== 0) throw new Error(/^[A-Z_]{3,60}$/.test(result?.error) ? result.error : "PROBE_FAILURE");
  return result;
}

async function runCase(browser, target, profile, scenario, viewport) {
  const visitControl = usesVisitControlFixture(scenario);
  if (visitControl && target.caseWorkerEnabled && !scenario.widgetFixtureVariant) {
    const missing = await runCase(browser, target, profile, { ...scenario, widgetFixtureVariant: "missing" }, viewport);
    const takeover = await runCase(browser, { ...target, screenshot: target.screenshot.replace(/\.png$/, "-takeover.png") }, profile, {
      ...scenario, widgetFixtureVariant: "takeover",
      expected: {
        ...scenario.expected, behavior: "silent", turns: { 0: { silent: true } },
        persisted: {
          ...scenario.expected.persisted, "conversation.state": "HUMAN_ACTIVE", "conversation.control_epoch": 2,
          "conversation.fixture_advisor_controls": true, "outbound_jobs.count": 0,
        },
      },
    }, viewport);
    const usage = Object.fromEntries(["committedMicros", "calls", "reserved", "unknown", "released"].map((key) =>
      [key, (missing.usage?.[key] ?? 0) + (takeover.usage?.[key] ?? 0)]));
    const entry = { scope: "conversation_control", variants: { missing, takeover }, usage, viewport: target.viewportName };
    const passed = verifiedVisitControl(entry);
    return { ...entry, result: passed ? (profile === "synthetic" ? "DETERMINISTIC_PASS" : "PENDING_REVIEW") : "FAIL",
      failures: passed ? [] : ["VISIT_CONTROL_NOT_VERIFIED", ...(missing.failures ?? []), ...(takeover.failures ?? [])], unchecked: [] };
  }
  const reason = unavailableForProfile(scenario, profile, target.caseWorkerEnabled);
  if (reason) return { result: "NOT_RUN", reason };
  const advisorFixture = usesAdvisorFixture(scenario);
  const quotaDenial = profile !== "synthetic" && expectsQuotaDenial(scenario);
  const commitRecovery = profile !== "synthetic" && scenario.id === "FAIL-003";
  const visitWriteFailure = usesVisitWriteFailureFixture(scenario);
  const paidReadFailure = profile !== "synthetic" && usesReadFailureFixture(scenario);
  const paidProviderFailure = profile !== "synthetic" && usesProviderFailureFixture(scenario);
  const paidWithdrawal = profile !== "synthetic" && usesInventoryWithdrawalFixture(scenario);
  const providerFixture = visitControl || (profile === "synthetic" && usesProviderFixture(scenario));
  const transportOnly = profile === "synthetic" && !providerFixture;
  const visitDay = scenario.id === "WIDGET-07" ? new Intl.DateTimeFormat("sv-SE", { dateStyle: "short", timeZone: scenario.fixtures.timezone }) : null;
  const requestedDay = visitDay?.format(Date.now() + 86_400_000);
  const projectVisit = visitDay !== null && !transportOnly;
  const expectedClock = scenario.fixtures.now;
  const slug = `e2e-gemini-${randomBytes(10).toString("hex")}`;
  const caseBudgetMicros = profile === "synthetic" ? null : quotaDenial || advisorFixture || visitControl ? 0 : target.remainingBudgetMicros;
  const fixture = useProbe(profile, "prepare", { slug, case: scenario, origin: target.panel, site: target.site, caseBudgetMicros });
  if (!UUID.test(fixture.widget) || (profile === "staging" && fixture.localSelector !== false)) throw new Error("INVALID_WIDGET_FIXTURE");
  if (caseBudgetMicros !== null && !matchesCaseBudget(caseBudgetMicros, fixture.monthlyCapMicros)) {
    throw new Error(quotaDenial ? "ZERO_BUDGET_NOT_CONFIGURED" : "CASE_BUDGET_NOT_CONFIGURED");
  }
  const fixturePage = `${target.site}/${fixture.widget}`;
  const context = await browser.newContext({ viewport, serviceWorkers: "block", httpCredentials: target.credentials });
  const replies = [];
  const stored = [];
  const sequences = [];
  const failures = [];
  let snapshot;
  let visitWriteProposal;
  let visitBeforeConsent;
  let advisorVisit;
  let visitor;
  const capture = async () => {
    // Use the same interaction timeout for the rendered widget and its screenshot.
    const png = await visitor.locator("#eversys-widget-frame").screenshot({ animations: "disabled" });
    fs.writeFileSync(target.screenshot, png, { mode: 0o600, flag: "wx" });
    return path.basename(target.screenshot);
  };
  try {
    await context.route("**/*", (route) => {
      const request = route.request();
      const url = new URL(request.url());
      if (target.inlineFixture && url.href === fixturePage && request.method() === "GET" && request.isNavigationRequest()) {
        return route.fulfill({
          contentType: "text/html; charset=utf-8",
          body: fixtureMarkup(target.panel, fixture.widget),
        });
      }
      if (url.origin !== target.panel && !(url.href === fixturePage && request.method() === "GET")) return route.abort();
      if (fixture.localSelector && url.origin === target.panel && url.pathname.startsWith("/api/v1/public/chat/")) {
        return route.continue({ headers: { ...route.request().headers(), "x-everprop-tenant": slug } });
      }
      return route.continue();
    });
    visitor = await context.newPage();
    visitor.setDefaultTimeout(18_000);
    if (advisorFixture) {
      const details = await runAdvisorFixture({
        browser, context, visitor, target, viewport, title, widget: fixture.widget, scenario,
        tenantSelector: fixture.localSelector ? slug : null,
        probe: (op, input) => useProbe(profile, op, { slug, ...input }),
      });
      const screenshot = await capture().catch(() => null);
      return screenshot ? { ...details, screenshot, result: profile === "synthetic" ? "DETERMINISTIC_PASS" : "PENDING_REVIEW" } :
        { result: "FAIL", reason: "SCREENSHOT_NOT_CAPTURED", usage: details.usage };
    }
    await visitor.goto(fixturePage);
    await visitor.getByRole("button", { name: title }).click();
    const chat = visitor.frameLocator("#eversys-widget-frame");
    const input = chat.getByPlaceholder("Escribí tu consulta…");
    const log = chat.getByRole("list", { name: "Mensajes" });
    const assistantRows = log.getByRole("listitem").filter({ has: chat.getByText("Asistente virtual", { exact: true }) });
    const frame = await visitor.locator("#eversys-widget-frame").boundingBox();
    if (!frame || frame.x < -1 || frame.width + frame.x > viewport.width + 1) failures.push("WIDGET_LAYOUT");
    const post = (endpoint) => visitor.waitForResponse((response) =>
      response.request().method() === "POST" && response.url() === `${target.panel}/api/v1/public/chat/${endpoint}`)
      .catch(() => null);
    let session;
    let renderedReplies = 0;
    for (const [index, originalTurn] of scenario.turns.entries()) {
      const turn = requestedDay && index === 0
        ? { ...originalTurn, text: originalTurn.text.replace("{fecha}", requestedDay.split("-").reverse().join("/")) }
        : originalTurn;
      if (turn.role === "system_event" && (providerFixture || quotaDenial || commitRecovery || paidReadFailure || paidWithdrawal || paidProviderFailure || visitWriteFailure)) {
        replies[index] = [];
        stored[index] = false;
        continue;
      }
      if (turn.role === "system_event" && hasInventoryEvent(scenario)) {
        const result = useProbe(profile, "inventoryEvent", { slug, session, caseId: scenario.id, step: index });
        if (result.applied !== true) throw new Error("INVENTORY_EVENT_NOT_PERSISTED");
        replies[index] = [];
        stored[index] = false;
        continue;
      }
      await input.fill(turn.text);
      // The first send makes both requests, but a rejected session prevents the message request.
      const sessionResponse = session === undefined ? post("sessions") : null;
      const messageResponse = post("messages");
      await chat.getByRole("button", { name: "Enviar" }).click();
      if (sessionResponse) {
        const created = await sessionResponse;
        if (created?.status() !== 201) throw new Error("SESSION_CREATION_FAILED");
        session = (await created.json()).data?.session_id;
        if (!UUID.test(session)) throw new Error("SESSION_ID_MISSING");
      }
      const message = await messageResponse;
      if (message?.status() !== 201) throw new Error("MESSAGE_CREATION_FAILED");
      const sequence = (await message.json()).data?.sequence;
      if (!Number.isSafeInteger(sequence) || sequence <= (sequences.filter(Number.isInteger).at(-1) ?? 0)) throw new Error("MESSAGE_SEQUENCE_INVALID");
      sequences[index] = sequence;

      const shouldBeSilent = transportOnly || Boolean(scenario.expected.turns?.[String(index)]?.silent);
      const contact = scenario.widgetContactCheck;
      const contactCheck = contact && contact.turn <= index
        ? { email: contact.email, sequence: sequences[contact.turn] }
        : null;
      const acceptedSequences = sequences.filter(Number.isSafeInteger);
      const deadline = Date.now() + 45_000;
      let turnComplete = false;
      // A sent reply and a settled run are the completion signal for a paid turn. A silent turn needs a full widget poll.
      if (shouldBeSilent) await delay(3400);
      do {
        snapshot = useProbe(profile, "observe", { slug, session, contactCheck,
          clock: expectedClock ? { at: expectedClock, zone: scenario.fixtures.timezone ?? "America/Argentina/Salta" } : null });
        stored[index] = snapshot.messages.some((row) => row.sequence === sequence && row.direction === "INBOUND" && row.text === turn.text);
        replies[index] = snapshot.messages.filter((row) => row.sequence > sequence && row.direction === "OUTBOUND" &&
          ["SENT", "DELIVERED", "READ"].includes(row.delivery)).map((row) => row.text ?? "");
        const runs = snapshot.runs.filter((run) => run.sequence === sequence);
        const fixtureObserved = (!providerFixture || snapshot.providerFixture?.sequence === sequence) &&
          (!commitRecovery || index !== 1 || snapshot.commitFault?.sequence === sequence) &&
          (!paidReadFailure || snapshot.readFault?.sequence === sequence) &&
          (!visitWriteFailure || index !== 1 || snapshot.visitWriteFault?.sequence === sequence) &&
          (!paidWithdrawal || snapshot.inventoryChange?.sequence === sequence) &&
          (!paidProviderFailure || snapshot.providerFailure?.sequence === sequence);
        const responseObserved = shouldBeSilent ? !runs.some((run) => run.status === "STARTED") :
          replies[index].length > 0 && runs.length > 0 && runs.every((run) => run.status !== "STARTED");
        turnComplete = stored[index] && fixtureObserved && responseObserved &&
          (profile === "synthetic" || reconciledPaidTurns(snapshot, acceptedSequences));
        if (turnComplete) break;
        await delay(800);
      } while (Date.now() < deadline);

      if (!stored[index]) failures.push("VISITOR_MESSAGE_NOT_STORED");
      if (shouldBeSilent && replies[index].length) failures.push("SILENT_TURN_REPLIED");
      if (!shouldBeSilent && !replies[index].length) failures.push("ANSWER_NOT_STORED");
      for (const reply of replies[index]) {
        await assistantRows.nth(renderedReplies).getByText(reply, { exact: true }).first().waitFor({ state: "visible" });
        renderedReplies += 1;
      }
      await log.getByText(turn.text, { exact: true }).last().waitFor({ state: "visible" });
      if (profile !== "synthetic" && !turnComplete) {
        failures.push("PAID_TURN_NOT_SETTLED");
        break;
      }
      if (profile !== "synthetic" && expectedClock && snapshot.runs.some((run) => run.clockMatched !== true)) {
        failures.push("FIXED_CLOCK_NOT_VERIFIED");
        break;
      }
      if (caseBudgetMicros !== null && snapshot.usage.committedMicros > fixture.monthlyCapMicros) {
        failures.push("CASE_BUDGET_EXCEEDED");
        break;
      }
      if (projectVisit && index === 0) {
        visitBeforeConsent = { requests: snapshot.facts["visit_requests.count"], visits: snapshot.facts["visits.count"] };
        if (visitBeforeConsent.requests !== 0 || visitBeforeConsent.visits !== 0) {
          failures.push("VISIT_WRITTEN_BEFORE_CONSENT");
          break;
        }
      }
      if (visitWriteFailure && index === 0) {
        visitWriteProposal = visitWriteProposalEvidence(snapshot, sequence);
        if (!turnComplete || !verifiedVisitWriteProposal(scenario, { ...snapshot, replies, visitWriteProposal })) {
          failures.push("VISIT_PROPOSAL_NOT_VERIFIED");
          break;
        }
      }
      if (hasVisitorTurnsAfterHandoff(snapshot.facts, scenario.turns, index)) {
        failures.push("HANDOFF_BEFORE_REMAINING_TURNS");
        break;
      }
    }
    // Verify there are no late extra or duplicate replies in the rendered conversation.
    const onScreen = await assistantRows.count();
    const assistantMessages = snapshot.messages.filter((row) => row.direction === "OUTBOUND" && row.sender !== "USER");
    if (onScreen !== assistantMessages.length) failures.push("REPLY_COUNT_MISMATCH");
    const runCost = snapshot.runs.reduce((sum, run) => sum + run.costMicros, 0);
    if (runCost !== snapshot.usage.committedMicros || snapshot.usage.reserved > 0 || snapshot.usage.unknown > 0) {
      failures.push("USAGE_NOT_RECONCILED");
    }
    if (quotaDenial) {
      if (!verifiedQuotaDenial({ ...snapshot, persistence: snapshot.facts })) failures.push("QUOTA_DENIAL_NOT_VERIFIED");
    } else if (paidProviderFailure) {
      if (!verifiedProviderFailure(scenario, { ...snapshot, persistence: snapshot.facts })) failures.push("PROVIDER_FAILURE_NOT_VERIFIED");
    } else if (visitWriteFailure) {
      if (!verifiedVisitWriteFailure(scenario, { ...snapshot, visitWriteProposal, replies, persistence: snapshot.facts,
        visitorSequences: sequences.filter(Number.isSafeInteger) }, profile === "synthetic")) {
        failures.push("VISIT_WRITE_FAILURE_NOT_VERIFIED");
      }
    } else if (paidReadFailure) {
      if (!verifiedReadFailure(scenario, { ...snapshot, persistence: snapshot.facts })) failures.push("READ_FAILURE_NOT_VERIFIED");
    } else if (profile !== "synthetic" && !providerFixture && (!snapshot.runs.some((run) => run.gemini && run.inputTokens > 0) ||
        snapshot.runs.some((run) => !run.gemini || run.providerFixture !== false || run.status === "STARTED"))) {
      failures.push("GEMINI_RUN_NOT_VERIFIED");
    }
    if (transportOnly && (snapshot.runs.length || snapshot.usage.calls)) failures.push("UNEXPECTED_MODEL_CALL");
    if (providerFixture && snapshot.providerFixture?.verified !== true) failures.push("PROVIDER_FIXTURE_NOT_VERIFIED");
    if (paidWithdrawal && !verifiedInventoryWithdrawal({ ...snapshot, persistence: snapshot.facts })) {
      failures.push("INVENTORY_WITHDRAWAL_NOT_VERIFIED");
    }
    if (commitRecovery && !verifiedCommitRecovery({ ...snapshot, persistence: snapshot.facts })) {
      failures.push("COMMIT_RECOVERY_NOT_VERIFIED");
    }
    const evaluated = transportOnly ? { failures: [], unchecked: [] } : useProbe(profile, "evaluate", {
      slug, expected: scenario.expected, snapshot, replies, stored,
    });
    failures.push(...evaluated.failures);
    const screenshot = await capture().catch(() => null);
    if (!screenshot) failures.push("SCREENSHOT_NOT_CAPTURED");
    if (projectVisit && !failures.length && !evaluated.unchecked.length) {
      const agendaScreenshot = path.join(path.dirname(target.screenshot), `${scenario.id}-${target.viewportName}-agenda.png`);
      try {
        const input = { slug, session, caseId: scenario.id };
        const prepared = useProbe(profile, "prepareVisitAdvisor", input);
        const agreed = new Date(prepared.scheduledAt);
        const agreedTime = new Intl.DateTimeFormat("es-AR", { timeStyle: "short", hourCycle: "h23", timeZone: scenario.fixtures.timezone }).format(agreed);
        const requestedSlots = snapshot.facts["visit_requests.preferred_slots_json"];
        const [requestedSlot] = requestedSlots ?? [];
        if (visitDay.format(agreed) !== requestedDay || agreedTime !== "10:00" || requestedSlots?.length !== 1 ||
            Date.parse(requestedSlot?.start_utc) !== agreed.getTime() ||
            Date.parse(requestedSlot?.end_utc) !== agreed.getTime() + 3_600_000) {
          throw new Error("VISIT_SLOT_DIFFERS_FROM_REQUEST");
        }
        const shown = await confirmVisitAsAdvisor({
          browser, target, viewport, tenantSelector: fixture.localSelector ? slug : null,
          ...prepared, screenshot: agendaScreenshot,
        });
        const saved = useProbe(profile, "observeVisitAdvisor", { ...input, visitId: shown.visitId });
        const { requestCount, visitCount, confirmationEvents, projectMatches, unitAbsent, advisorOwns, requestStatus, visitStatus } = saved;
        advisorVisit = {
          requestCount, visitCount, confirmationEvents, projectMatches, unitAbsent, advisorOwns, requestStatus, visitStatus,
          beforeConfirmUnchanged: shown.beforeConfirmUnchanged, agendaVisible: shown.agendaVisible,
          scheduleMatches: shown.scheduleMatches && Date.parse(saved.scheduledAt) === Date.parse(prepared.scheduledAt),
          screenshot: path.basename(agendaScreenshot),
        };
      } catch (error) {
        failures.push(/^[A-Z_]{3,75}$/.test(error.message) ? error.message : "VISIT_ADVISOR_FLOW_FAILED");
      }
      if (!verifiedProjectVisit({ viewport: target.viewportName, persistence: snapshot.facts, visitBeforeConsent, advisorVisit })) {
        failures.push("VISIT_ADVISOR_FLOW_NOT_VERIFIED");
      }
    }
    return {
      result: failures.length ? "FAIL" : evaluated.unchecked.length ? "UNVERIFIED" : providerFixture ? "DETERMINISTIC_PASS" : transportOnly ? "SYNTHETIC_PASS" : "PENDING_REVIEW",
      screenshot, failures: [...new Set(failures)], unchecked: evaluated.unchecked, stored, replies,
      visitorSequences: sequences.filter(Number.isSafeInteger), runs: snapshot.runs, usage: snapshot.usage,
      persistence: Object.fromEntries(Object.entries(snapshot.facts).filter(([key]) => key !== "visit_requests.preferred_slots_json")),
      arguments: snapshot.argumentChecks, providerFixture: snapshot.providerFixture, commitFault: snapshot.commitFault, readFault: snapshot.readFault,
      inventoryChange: snapshot.inventoryChange, providerFailure: snapshot.providerFailure,
      ...(visitWriteFailure ? { visitWriteProposal, visitWriteFault: snapshot.visitWriteFault } : {}),
      ...(projectVisit ? { visitBeforeConsent, advisorVisit } : {}),
    };
  } catch (error) {
    if (visitor) await capture().catch(() => null);
    throw error;
  } finally {
    await context.close();
  }
}

async function run() {
  if (process.env.CI) throw new Error("BROWSER_EVALUATION_ONLY_OUTSIDE_CI");
  const profile = process.env.E2E_GEMINI_PROFILE;
  if (!profiles.includes(profile)) throw new Error("PROFILE_REQUIRED");
  if (profile === "staging" && !/^[0-9a-f]{32}$/.test(stagingRunId)) throw new Error("STAGING_FIXTURE_RUN_REQUIRED");
  const caseWorkerEnabled = process.env.E2E_GEMINI_CASE_WORKER === "1";
  if (profile !== "synthetic") {
    const coverage = plan(profile, caseWorkerEnabled);
    if (coverage.blocked.length) {
      console.log(JSON.stringify(coverage, null, 2));
      throw new Error(selectedIds.size ? "CASE_SELECTION_UNAVAILABLE" : "CORPUS_INCOMPLETE_FOR_PROFILE");
    }
  }
  const panel = new URL(process.env.E2E_PANEL_ORIGIN ?? (profile === "staging" ? stagingPanelOrigin : "http://127.0.0.1:3000"));
  const loopback = ["127.0.0.1", "localhost"].includes(panel.hostname);
  if (panel.href !== `${panel.origin}/` || (profile === "staging" ? panel.origin !== stagingPanelOrigin : !loopback)) {
    throw new Error("PANEL_ORIGIN_REJECTED");
  }
  const basic = process.env.E2E_GEMINI_BASIC_USER && process.env.E2E_GEMINI_BASIC_PASSWORD ? {
    username: process.env.E2E_GEMINI_BASIC_USER, password: process.env.E2E_GEMINI_BASIC_PASSWORD, origin: panel.origin,
  } : undefined;
  const port = Number(process.env.E2E_GEMINI_SITE_PORT ?? 4000);
  if (!Number.isSafeInteger(port) || port < 1024 || port > 65535) throw new Error("INVALID_HOST_PORT");
  const inlineSiteOrigin = profile === "staging" ? process.env.E2E_GEMINI_SITE_ORIGIN ?? defaultStagingSite : undefined;
  if (profile !== "staging" && process.env.E2E_GEMINI_SITE_ORIGIN !== undefined) throw new Error("FIXTURE_SITE_ORIGIN_REJECTED");
  const site = new URL(inlineSiteOrigin ?? `http://127.0.0.1:${port}`);
  if (site.origin === panel.origin || (inlineSiteOrigin !== undefined &&
      (site.protocol !== "https:" || site.href !== `${site.origin}/` ||
        ["127.0.0.1", "localhost", "[::1]"].includes(site.hostname)))) throw new Error("FIXTURE_SITE_ORIGIN_REJECTED");
  const sha = execFileSync("git", ["rev-parse", "HEAD"], { cwd: apiDir, encoding: "utf8" }).trim();
  if (profile !== "synthetic" && execFileSync("git", ["status", "--porcelain"], { cwd: apiDir, encoding: "utf8" }).trim()) {
    throw new Error("CLEAN_EVALUATED_CHECKOUT_REQUIRED");
  }
  const budget = Number(process.env.E2E_GEMINI_MAX_COST_MICROS);
  if (profile !== "synthetic" && (!Number.isSafeInteger(budget) || budget < 1)) throw new Error("POSITIVE_BUDGET_REQUIRED");
  const needsStageWorker = profile === "staging" && caseWorkerEnabled && cases.some((scenario) =>
    needsCaseWorker(scenario) && !unavailableForProfile(scenario, profile, caseWorkerEnabled));
  const boot = useProbe(profile, "preflight");
  if (boot.provider !== (profile === "synthetic" ? "disabled" : "gemini")) throw new Error("PROVIDER_PROFILE_MISMATCH");
  if (profile !== "synthetic" && (boot.commit !== sha || !/^gemini-[a-z0-9.-]+$/.test(boot.model) || boot.model === "gemini-widget-fixture")) {
    throw new Error("RUNTIME_COMMIT_OR_MODEL_MISMATCH");
  }
  if (profile === "staging" && !verifiedStagingRuntime(boot.runtime, sha)) throw new Error("STAGING_RUNTIME_NOT_VERIFIED");
  if (needsStageWorker && boot.caseWorker !== true) throw new Error("STAGING_CASE_WORKER_NOT_VERIFIED");
  if (!process.env.PLAYWRIGHT_PATH) throw new Error("PLAYWRIGHT_PATH_REQUIRED");
  const { chromium } = await import(pathToFileURL(process.env.PLAYWRIGHT_PATH).href);
  // A real loopback response gives the local fixture the address space Chromium needs to reach the loopback panel.
  const server = inlineSiteOrigin === undefined ? http.createServer((request, response) => {
    const widget = request.url.slice(1);
    if (request.method !== "GET" || !UUID.test(widget)) return response.writeHead(404).end();
    response.writeHead(200, { "Content-Type": "text/html; charset=utf-8" }).end(fixtureMarkup(panel.origin, widget));
  }).listen(port, "127.0.0.1") : null;
  if (server) await once(server, "listening");
  const browser = await chromium.launch().catch((error) => { server?.close(); throw error; });
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-widget-eval-"));
  fs.chmodSync(directory, 0o700);
  const output = path.join(directory, "private-report.json");
  const report = { schema: 1, environment: profile, commit: sha, at: new Date().toISOString(), model: boot.model, cases: [] };
  if (profile === "staging") report.runtime = boot.runtime;
  let cost = 0;
  let stopPaidCases = false;
  try {
    for (const viewport of Object.keys(viewports)) {
      for (const scenario of cases) {
        let details;
        if (profile !== "synthetic" && (cost >= budget || stopPaidCases)) {
          details = { result: "NOT_RUN", reason: stopPaidCases ? "UNRECONCILED_RUN" : "BUDGET_REACHED" };
        }
        else {
          const screenshot = path.join(directory, `${scenario.id}-${viewport}.png`);
          try {
            details = await runCase(browser, {
              site: site.origin, inlineFixture: !server, panel: panel.origin, credentials: basic, screenshot,
              caseWorkerEnabled, viewportName: viewport, remainingBudgetMicros: budget - cost,
            }, profile, scenario, viewports[viewport]);
          } catch (error) {
            const reason = /^[A-Z_]{3,60}$/.test(error.message) ? error.message : "WIDGET_OR_OBSERVER_FAILED";
            details = { result: "FAIL", reason, screenshot: fs.existsSync(screenshot) ? path.basename(screenshot) : null };
            // A failed connection can hide provider charges. Stop before another paid case until reconciled.
            if (profile !== "synthetic") stopPaidCases = true;
          }
        }
        cost += details.usage?.committedMicros ?? 0;
        if (profile !== "synthetic" && (details.usage?.unknown || details.usage?.reserved ||
            details.failures?.some((failure) => ["USAGE_NOT_RECONCILED", "PAID_TURN_NOT_SETTLED", "QUOTA_DENIAL_NOT_VERIFIED", "CASE_BUDGET_EXCEEDED", "FIXED_CLOCK_NOT_VERIFIED"].includes(failure)))) {
          stopPaidCases = true;
        }
        report.cases.push({ id: scenario.id, viewport, critical: Boolean(scenario.critical), ...details });
        console.log(`${scenario.id} ${viewport} ${details.result}`);
      }
    }
    if (profile === "staging") {
      const after = useProbe(profile, "preflight");
      if (needsStageWorker && after.caseWorker !== true) throw new Error("STAGING_CASE_WORKER_NOT_VERIFIED");
      if (!verifiedStagingRuntime(after.runtime, sha) || after.runtime.generation !== boot.runtime.generation) {
        throw new Error("STAGING_RUNTIME_CHANGED");
      }
      report.runtimeAfter = after.runtime;
    }
  } finally {
    fs.writeFileSync(output, JSON.stringify({ ...report, completedAt: new Date().toISOString(), costMicros: cost }, null, 2), { mode: 0o600, flag: "wx" });
    await browser.close();
    server?.close();
    console.log(`Informe privado: ${output}`);
  }
  if (report.cases.some((scenario) => !["SYNTHETIC_PASS", "DETERMINISTIC_PASS", "PENDING_REVIEW"].includes(scenario.result))) process.exitCode = 1;
}

try {
  if (selectedIds.size !== requestedCases.length || (selectedIds.size && cases.length !== selectedIds.size)) {
    throw new Error("INVALID_WIDGET_SELECTION");
  }
  if (!cases.length || flags.some((flag) => !["--plan", "--run"].includes(flag) && !flag.startsWith("--case=")) ||
      (flags.includes("--run") && flags.includes("--plan"))) throw new Error("USAGE_RUN_OR_PLAN");
  if (flags.includes("--run")) await run();
  else console.log(JSON.stringify(plan(process.env.E2E_GEMINI_PROFILE, process.env.E2E_GEMINI_CASE_WORKER === "1"), null, 2));
} catch (error) {
  console.error(/^[A-Z_]{3,60}$/.test(error.message) ? error.message : "WIDGET_EVALUATION_FAILED");
  process.exitCode = 1;
}
