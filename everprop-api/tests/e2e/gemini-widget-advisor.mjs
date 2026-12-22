import { setTimeout as delay } from "node:timers/promises";

// Authenticated first-party actions in the disposable synthetic tenant.
async function signIn(browser, target, viewport, tenantSelector, person) {
  const context = await browser.newContext({
    baseURL: target.panel, viewport, httpCredentials: target.credentials,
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
    return { post, close: () => context.close() };
  } catch (error) {
    await context.close();
    throw error;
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
