import assert from "node:assert/strict";
import { chromium } from "playwright";

const panel = "https://staging.everprop.app";
const api = "https://api-staging.everprop.app";
const ingressIp = process.env.QA_INGRESS_IP;
const viewports = [{ width: 1280, height: 800 }, { width: 390, height: 844 }];

async function verifyResponse(response, url, status) {
  assert.ok(response, `No hubo respuesta para ${url}`);
  assert.equal(response.url(), url);
  assert.equal(response.status(), status, `${url} devolvió un estado inesperado`);
  assert.equal((await response.serverAddr())?.ipAddress, ingressIp, "La respuesta debe venir de la red privada");
}

assert.match(ingressIp ?? "", /^\d{1,3}(\.\d{1,3}){3}$/);
const browser = await chromium.launch();
try {
  for (const viewport of viewports) {
    const context = await browser.newContext({ viewport, serviceWorkers: "block" });
    try {
      await context.route("**/*", (route) => {
        const { origin } = new URL(route.request().url());
        return origin === panel || origin === api ? route.continue() : route.abort();
      });
      const page = await context.newPage();
      page.setDefaultTimeout(12000);
      await verifyResponse(await page.goto(`${panel}/login`), `${panel}/login`, 200);
      await page.getByRole("heading", { name: "Panel de gestión Bellomo" }).waitFor();
      const submit = page.getByRole("button", { name: "Ingresar", exact: true });
      await submit.waitFor();
      const bounds = await submit.boundingBox();
      assert.ok(bounds && bounds.x >= 0 && bounds.x + bounds.width <= viewport.width, "Botón de acceso recortado");

      const csrfUrl = `${panel}/sanctum/csrf-cookie`;
      const csrfResponse = page.waitForResponse((response) => response.url() === csrfUrl);
      await page.evaluate((url) => fetch(url, { credentials: "same-origin" }).then((response) => response.status), csrfUrl);
      await verifyResponse(await csrfResponse, csrfUrl, 204);
      assert.ok((await context.cookies(panel)).some((cookie) => cookie.name === "XSRF-TOKEN"));

      const ready = await page.goto(`${api}/readyz`);
      await verifyResponse(ready, `${api}/readyz`, 200);
      assert.equal((await ready.json()).status, "ready");
      const readyFromNode = await context.request.get(`${api}/readyz`, { maxRedirects: 0, timeout: 12000 });
      assert.equal(readyFromNode.status(), 200);
      assert.equal((await readyFromNode.json()).status, "ready");
      console.log(`staging-qa-browser viewport=${viewport.width} panel=200 csrf=204 api=200 tls=verified node_tls=verified`);
    } finally {
      await context.close();
    }
  }
} finally {
  await browser.close();
}
