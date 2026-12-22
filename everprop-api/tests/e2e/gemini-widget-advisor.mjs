import fs from "node:fs";
import { setTimeout as delay } from "node:timers/promises";

const visitTimeZone = "America/Argentina/Buenos_Aires";
const uuid = /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/;

// Authenticated first-party actions in the disposable synthetic tenant.
async function signIn(browser, target, viewport, tenantSelector, person) {
  const context = await browser.newContext({
    baseURL: target.panel, viewport, httpCredentials: target.credentials,
    serviceWorkers: "block", timezoneId: visitTimeZone,
    extraHTTPHeaders: { Accept: "application/json", Origin: target.panel, Referer: target.panel + "/",
      ...(tenantSelector ? { "X-Everprop-Tenant": tenantSelector } : {}) },
  });
  try {
    const csrf = await context.request.get("/sanctum/csrf-cookie", { maxRedirects: 0 });
    const xsrf = () => context.cookies(target.panel).then((cookies) =>
      decodeURIComponent(cookies.find((cookie) => cookie.name === "XSRF-TOKEN")?.value ?? ""));
    async function post(path, data) {
      return context.request.post(path, { data, headers: { "X-XSRF-TOKEN": await xsrf() }, maxRedirects: 0 });
    }
    if (!csrf.ok()) throw new Error("ADVISOR_FIXTURE_LOGIN_FAILED");
    let login = await post("/api/v1/auth/login", person);
    if (login.status() === 429) {
      const seconds = Number(login.headers()["retry-after"]);
      if (!Number.isInteger(seconds) || seconds < 1 || seconds > 60) throw new Error("ADVISOR_FIXTURE_LOGIN_RATE_LIMITED");
      await delay(seconds * 1000 + 250);
      login = await post("/api/v1/auth/login", person);
    }
    if (!login.ok()) throw new Error("ADVISOR_FIXTURE_LOGIN_FAILED");
    return { context, post, close: () => context.close() };
  } catch (error) {
    await context.close();
    throw error;
  }
}

export async function confirmVisitAsAdvisor({ browser, target, viewport, tenantSelector, person, requestId, project, scheduledAt, screenshot }) {
  const instant = Date.parse(scheduledAt);
  if (!uuid.test(requestId) || !Number.isFinite(instant) || typeof project !== "string" || !project.trim() ||
      typeof screenshot !== "string" || !screenshot || fs.existsSync(screenshot)) {
    throw new Error("ADVISOR_VISIT_INPUT_INVALID");
  }
  const panel = new URL(target.panel).origin;
  const { context, close } = await signIn(browser, target, viewport, tenantSelector, person);
  let failure = "ADVISOR_VISIT_BOARD_FAILED";
  try {
    await context.route("**/*", route =>
      new URL(route.request().url()).origin === panel ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(18_000);
    const readRows = async path => {
      const response = await context.request.get(path, { maxRedirects: 0 });
      if (response.status() !== 200) throw new Error(failure);
      const { data } = await response.json();
      if (!Array.isArray(data)) throw new Error(failure);
      return data;
    };
    const verifyPending = async () => {
      const rows = await readRows("/api/v1/admin/visit-requests?status=REQUESTED");
      const [request] = rows;
      const visits = await readRows("/api/v1/admin/visits");
      if (rows.length !== 1 || request?.id !== requestId || request.status !== "REQUESTED" ||
          request.project?.name !== project || request.property !== null || request.visit_id !== null ||
          Date.parse(request.slots?.[0]?.start_utc) !== instant || visits.length !== 0) {
        throw new Error(failure);
      }
    };
    await page.goto("/admin/solicitudes-visita");
    await page.getByRole("heading", { name: "Solicitudes de visita", exact: true }).waitFor();
    await verifyPending();
    const card = page.getByRole("list", { name: "Solicitudes por confirmar" }).getByRole("listitem")
      .filter({ has: page.getByText(project, { exact: true }) });
    const confirm = card.getByRole("button", { name: "Confirmar", exact: true });
    const dialog = page.getByRole("dialog", { name: "¿Confirmamos la visita?" });
    failure = "ADVISOR_VISIT_CANCEL_NOT_VERIFIED";
    await confirm.click();
    await dialog.getByText(project, { exact: true }).waitFor();
    await dialog.getByRole("button", { name: "Todavía no", exact: true }).click();
    await dialog.waitFor({ state: "hidden" });
    await verifyPending();

    failure = "ADVISOR_VISIT_CONFIRMATION_FAILED";
    await confirm.click();
    const endpoint = `${panel}/api/v1/admin/visit-requests/${requestId}/confirm`;
    const [response] = await Promise.all([
      page.waitForResponse(reply => reply.url() === endpoint && reply.request().method() === "POST"),
      dialog.getByRole("button", { name: "Confirmar y agendar", exact: true }).click(),
    ]);
    if (response.status() !== 200 || Date.parse(response.request().postDataJSON()?.scheduled_at) !== instant) {
      throw new Error(failure);
    }
    const { data: confirmed } = await response.json();
    if (confirmed?.id !== requestId || confirmed.status !== "CONFIRMED" || !uuid.test(confirmed.visit_id)) {
      throw new Error(failure);
    }

    failure = "ADVISOR_VISIT_AGENDA_NOT_VERIFIED";
    await page.goto("/admin/agenda");
    const agenda = page.getByRole("heading", { name: "Mi Agenda", exact: true });
    await agenda.waitFor();
    await page.reload();
    await agenda.waitFor();
    const visits = await readRows("/api/v1/admin/visits");
    const [visit] = visits;
    if (visits.length !== 1 || visit?.id !== confirmed.visit_id || visit.status !== "scheduled" ||
        visit.propertyTitle !== project || visit.propertyId !== null || Date.parse(visit.scheduledAt) !== instant) {
      throw new Error(failure);
    }
    // The monthly grid includes tomorrow even when the fixture crosses the end of a week or month.
    const dateOptions = { timeZone: visitTimeZone };
    const weekday = new Intl.DateTimeFormat("es-AR", { ...dateOptions, weekday: "long" }).format(instant);
    const date = new Intl.DateTimeFormat("es-AR", { ...dateOptions, day: "2-digit", month: "2-digit" }).format(instant);
    const time = new Intl.DateTimeFormat("es-AR", { ...dateOptions, hour: "2-digit", minute: "2-digit", hourCycle: "h23" }).format(instant);
    await page.getByRole("button", { name: "Mes", exact: true }).click();
    await page.getByRole("region", { name: "Calendario" }).getByRole("button", { name: `${weekday} ${date}, 1 actividad`, exact: false }).click();
    const detail = page.getByRole("article").filter({ has: page.getByText(project, { exact: true }) });
    await detail.getByText(time, { exact: true }).waitFor();
    await detail.getByText("Programada", { exact: true }).waitFor();
    failure = "ADVISOR_VISIT_SCREENSHOT_FAILED";
    const png = await detail.screenshot({ animations: "disabled" });
    fs.writeFileSync(screenshot, png, { flag: "wx", mode: 0o600 });
    return { visitId: confirmed.visit_id, agendaVisible: true, scheduleMatches: true, beforeConfirmUnchanged: true };
  } catch {
    throw new Error(failure);
  } finally {
    await close();
  }
}

export async function runAdvisorFixture({ browser, context, visitor, target, viewport, title, tenantSelector, widget, scenario, probe }) {
  // These fixtures begin with an existing, unanswered-by-provider widget session. Creating the
  // session through the public route avoids inventing a visitor turn that resume would answer.
  const response = await context.request.post(`${target.panel}/api/v1/public/chat/sessions`, {
    data: { widget_id: widget },
    headers: { Accept: "application/json", Origin: target.panel, ...(tenantSelector ? { "X-Everprop-Tenant": tenantSelector } : {}) },
    maxRedirects: 0,
  });
  if (response.status() !== 201) throw new Error("ADVISOR_FIXTURE_SESSION_FAILED");
  const { data: seed } = await response.json();
  const expiresAt = Date.parse(seed?.expires_at);
  if (!seed?.session_id || !seed?.token || !Number.isFinite(expiresAt)) throw new Error("ADVISOR_FIXTURE_SESSION_INVALID");
  await context.addInitScript(({ panel, widgetId, token, expires }) => {
    if (location.origin === panel && location.pathname.startsWith("/widget/")) {
      localStorage.setItem(`eversys-chat:${widgetId}`, JSON.stringify({ token, expiresAt: expires }));
    }
  }, { panel: target.panel, widgetId: widget, token: seed.token, expires: expiresAt });

  const prepared = probe("prepareAdvisor", { session: seed.session_id, caseId: scenario.id });
  if (prepared?.people?.length !== (scenario.id === "FAIL-004" ? 2 : 1)) throw new Error("ADVISOR_FIXTURE_ACCOUNTS_INVALID");
  await visitor.goto(`${target.site}/${widget}`);
  const poll = () => visitor.waitForResponse((read) =>
    read.url().startsWith(target.panel + "/api/v1/public/chat/messages?") && read.request().method() === "GET" && read.ok());
  await Promise.all([poll(), visitor.getByRole("button", { name: title }).click()]);
  const frame = visitor.frameLocator("#eversys-widget-frame");
  await frame.getByPlaceholder("Escribí tu consulta…").waitFor({ state: "visible" });
  const rectangle = await visitor.locator("#eversys-widget-frame").boundingBox();
  if (!rectangle || rectangle.x < -1 || rectangle.x + rectangle.width > viewport.width + 1) throw new Error("WIDGET_LAYOUT");

  const people = [];
  try {
    for (const person of prepared.people) people.push(await signIn(browser, target, viewport, tenantSelector, person));
    const resource = `/api/v1/admin/conversations/${prepared.conversation}`;
    const takeover = await Promise.all(people.map((person) => person.post(resource + "/takeover", {})));
    const decisions = takeover.map((reply) => reply.status()).sort();
    if (decisions[0] !== 200 || (people.length === 2 && ![404, 409].includes(decisions[1]))) {
      throw new Error("ADVISOR_TAKEOVER_NOT_EXCLUSIVE");
    }
    const winner = takeover.find((reply) => reply.status() === 200);
    const won = (await winner.json()).data;
    if (won?.state !== "HUMAN_ACTIVE" || !won.confirmed || won.epoch !== prepared.initialEpoch + 1) {
      throw new Error("ADVISOR_TAKEOVER_NOT_VERIFIED");
    }
    if (scenario.id === "FAIL-010") {
      const resumed = await people[0].post(resource + "/resume", { reason: "Evaluación sintética de retorno al asistente." });
      const data = (await resumed.json()).data;
      if (!resumed.ok() || data?.epoch !== 6 || data.state !== "AI_ACTIVE") throw new Error("ADVISOR_RESUME_NOT_VERIFIED");
    }
    const observed = probe("observeAdvisor", { session: seed.session_id, caseId: scenario.id });
    if (!observed.passed) throw new Error("ADVISOR_PERSISTENCE_NOT_VERIFIED");
    const after = await poll();
    const messages = (await after.json()).data;
    if (!Array.isArray(messages) || messages.some((message) => message.from === "assistant") ||
        await frame.getByText("Asistente virtual", { exact: true }).count()) throw new Error("STALE_WIDGET_OUTPUT_VISIBLE");
    return { failures: [], unchecked: [], decisions, persistence: observed.facts, widgetOutputEmpty: true,
      runs: [], usage: { calls: 0, committedMicros: 0, released: 0, reserved: 0, unknown: 0 } };
  } finally {
    await Promise.allSettled(people.map((person) => person.close()));
  }
}
