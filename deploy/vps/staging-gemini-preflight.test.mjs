import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const script = fileURLToPath(new URL("./staging-gemini-preflight.sh", import.meta.url));
const expected = "1".repeat(40);
const image = "a".repeat(64);

function preflight(t, overrides = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-staging-status-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const calls = path.join(dir, "calls.log");
  fs.writeFileSync(path.join(dir, "docker"), `#!/usr/bin/env node
const fs = require("node:fs");
const [host, socket, op, ...args] = process.argv.slice(2);
if (host !== "--host" || socket !== "unix:///var/run/docker.sock") process.exit(2);
fs.appendFileSync(process.env.TEST_CALLS, op + "\\n");
if (op === "exec") {
  if (!args.some((arg) => /^(b{64}|c{64})$/.test(arg))) process.exit(3);
  console.log('{"staging_identity":true}');
  process.exit(0);
}
if (op !== "inspect") process.exit(4);
const name = args.at(-1);
const fixture = JSON.parse(process.env.TEST_CONTAINERS);
const imageFor = (service) => fixture[service]?.image ?? (service === "panel" ? "d".repeat(64) : fixture.image);
if (args[1] === "image") {
  const service = ["api", "worker", "panel"].find((service) => name === "sha256:" + imageFor(service));
  if (!service) process.exit(6);
  const row = fixture[service] ?? {};
  console.log(row.imageRevision ?? row.revision ?? fixture.expected);
  process.exit(0);
}
const service = name.replace("everprop-staging-", "");
if (!["api","worker","panel"].includes(service)) process.exit(5);
const row = fixture[service] ?? {};
const id = ({api:"b",worker:"c",panel:"d"})[service].repeat(64);
const calls = fs.readFileSync(process.env.TEST_CALLS,"utf8").split("\\n").filter(call => call === "inspect");
const started = row.restarts && calls.length > 3 ? "2026-12-21T17:30:00Z" : "2026-12-21T17:00:00Z";
console.log([id,"/"+name,row.running ?? "true",row.project ?? "everprop-staging",
  "/opt/everprop-staging",service,row.revision ?? fixture.expected,"sha256:"+imageFor(service),started].join("|"));
`, { mode: 0o700 });
  const result = spawnSync("bash", [script, expected], {
    encoding: "utf8",
    env: { ...process.env, PATH: dir + path.delimiter + process.env.PATH, DEPLOY_ENV: "staging",
      TEST_CALLS: calls, TEST_CONTAINERS: JSON.stringify({ expected, image, ...overrides }) },
  });
  const runtime = result.stdout.split("\n").find((line) => line.startsWith("staging-runtime "));
  return { result, runtime: runtime ? JSON.parse(runtime.slice("staging-runtime ".length)) : null,
    calls: fs.existsSync(calls) ? fs.readFileSync(calls, "utf8") : "" };
}

test("staging reports the three running revisions and requires the full expected SHA", (t) => {
  const checked = preflight(t);
  assert.equal(checked.result.status, 0, checked.result.stderr);
  const { generation, ...runtime } = checked.runtime;
  assert.match(generation, /^[a-f0-9]{64}$/);
  assert.deepEqual(runtime, { panelOrigin: "https://staging.everprop.app", expected, api: expected, worker: expected, panel: expected,
    apiWorkerSameImage: true, matchesExpected: true });
  assert.equal(checked.calls.match(/^exec$/gm).length, 2);

  for (const panel of [{ revision: "2".repeat(40) }, { revision: expected.slice(0, 7) }]) {
    const different = preflight(t, { panel });
    assert.equal(different.result.status, 0, different.result.stderr);
    assert.equal(different.runtime.panel, panel.revision);
    assert.equal(different.runtime.matchesExpected, false);
  }

  const differentWorker = preflight(t, { worker: { image: "e".repeat(64) } });
  assert.equal(differentWorker.runtime.apiWorkerSameImage, false);
  assert.equal(differentWorker.runtime.matchesExpected, false);
});

test("staging refuses a container outside the approved compose project", (t) => {
  const checked = preflight(t, { panel: { project: "everprop" } });
  assert.equal(checked.result.status, 1);
  assert.match(checked.result.stdout + checked.result.stderr, /identidad del contenedor panel/);
  assert.equal(checked.runtime, null);
  assert.doesNotMatch(checked.calls, /^exec$/m);
});

test("staging rejects a container revision that differs from its immutable image label", (t) => {
  const checked = preflight(t, { panel: { imageRevision: "2".repeat(40) } });
  assert.equal(checked.result.status, 1);
  assert.match(checked.result.stderr, /revisión de la imagen panel/);
  assert.equal(checked.runtime, null);
  assert.doesNotMatch(checked.calls, /^exec$/m);
});

test("staging rejects a container restart midway through the diagnostic", (t) => {
  const checked = preflight(t, { worker: { restarts: true } });
  assert.equal(checked.result.status, 1);
  assert.match(checked.result.stdout + checked.result.stderr, /worker cambió durante la consulta/);
  assert.equal(checked.runtime, null);
});
