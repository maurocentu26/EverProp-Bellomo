import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const adapter = fileURLToPath(new URL("./staging-gemini-adapter.mjs", import.meta.url));

function launch(t, { op = "prepare", environment = "staging", differentDb = false, oldSidecar = false, fixedClock = false, commitRecovery = false, workerCase = null, workerDigest = "", isolatedNetwork = true, executor = "d" } = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-staging-adapter-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const calls = path.join(dir, "docker-calls");
  fs.writeFileSync(path.join(dir, "docker"), `#!/usr/bin/env node
const fs = require("node:fs");
const [host,socket,op,...args] = process.argv.slice(2);
if (host !== "--host" || socket !== "unix:///var/run/docker.sock") process.exit(2);
const sha = process.env.E2E_GEMINI_RUNTIME_SHA;
const model = "gemini-staging-synthetic-test";
if (op === "network") {
  if (args[0] !== "inspect" || args.at(-1) !== "everprop-staging-e2e-data") process.exit(6);
  console.log((process.env.ISOLATED_NETWORK === "1" ? "true" : "false") + "|everprop-staging-e2e-data");
  process.exit(0);
}
if (op === "inspect") {
  const name = args.at(-1);
  if (args[1] === "image") {
    if (name !== "sha256:" + "e".repeat(64)) process.exit(5);
    console.log(sha);
    process.exit(0);
  }
  const fixture = name === "everprop-staging-e2e-fixtures";
  const service = fixture ? "fixtures" : name.match(/^everprop-staging-e2e-runtime-(api|worker|panel)-1$/)?.[1];
  const code = {api:"a",worker:"b",panel:"c",fixtures:process.env.EXECUTOR}[service];
  if (!code) process.exit(3);
  const rev = service === "fixtures" && process.env.STALE === "1" ? "9".repeat(40) : sha;
  const project = "everprop-staging-e2e-" + (fixture ? "fixtures" : "runtime");
  const state = "/opt/everprop-staging/gemini-qa-data/" + (fixture ? "fixtures" : "runtime");
  const parts = [code.repeat(64),"/"+name,"true",project,state,service,rev];
  if (fixture) parts.push("true", "0", "1", "everprop-staging-e2e-data");
  else parts.push("sha256:"+"e".repeat(64),"2026-12-21T00:00:00Z","healthy","0");
  fs.appendFileSync(process.env.CALLS,"inspect "+service+"\\n");
  console.log(parts.join("|"));
  process.exit(0);
}
const input = fs.readFileSync(0,"utf8");
if (op !== "exec") process.exit(4);
if (args.includes(process.env.EXECUTOR.repeat(64))) {
  const request = JSON.parse(input);
  fs.appendFileSync(process.env.CALLS,"fixture "+request.op+"\\n");
  console.log(JSON.stringify(request.op === "preflight" ? {
    provider:"gemini",model,commit:sha,fixtureFingerprint:"f".repeat(64),caseWorkerDigest:"7".repeat(64),workerFixtureCases:["FAIL-003","DATA-002","FAIL-020","FAIL-022","FAIL-269"],
  } : {widget:"00000000-0000-4000-8000-000000000001",localSelector:false,monthlyCapMicros:40}));
} else {
  fs.appendFileSync(process.env.CALLS,"runtime inspection\\n");
  console.log(JSON.stringify({staging_identity:true,gemini_active:true,conversation_ai_enabled:true,positive_rates:true,
    positive_ledger_caps:true,meta_sending_disabled:true,web_operator_alerts_disabled:true,local_tenant_override_disabled:true,
    fixture_fingerprint:(process.env.DIFFERENT_DB === "1" ? "0" : "f").repeat(64),fixture_model:model,
    fixture_case_worker:args.includes("b".repeat(64)) ? process.env.WORKER_DIGEST : null}));
}
`, { mode: 0o700 });

  const result = spawnSync(process.execPath, [adapter], {
    input: JSON.stringify({ profile: "staging", op, runId: "1".repeat(32),
      ...(fixedClock ? { case: { fixtures: { now: "2026-10-10 14:00" } } } : {}),
      ...(commitRecovery || workerCase ? { case: { id: workerCase ?? "FAIL-003", fixtures: {} } } : {}) }), encoding: "utf8",
    env: { ...process.env, DEPLOY_ENV: environment, E2E_GEMINI_RUNTIME_SHA: "2".repeat(40),
      PATH: dir + path.delimiter + process.env.PATH, CALLS: calls, DIFFERENT_DB: String(Number(differentDb)),
      STALE: String(Number(oldSidecar)), WORKER_DIGEST: workerDigest, ISOLATED_NETWORK: String(Number(isolatedNetwork)), EXECUTOR: executor },
  });
  const observed = fs.existsSync(calls) ? fs.readFileSync(calls, "utf8") : "";
  return { result, payload: JSON.parse(result.stdout), observed };
}

test("the adapter attests the sidecar database before preparing staging data", (t) => {
  const checked = launch(t, { op: "preflight" });
  assert.equal(checked.result.status, 0, checked.result.stderr);
  assert.equal(checked.payload.runtime.matchesExpected, true);
  assert.equal(checked.payload.runtime.panelOrigin, "https://staging.everprop.app");
  assert.equal("fixtureFingerprint" in checked.payload, false);

  const prepared = launch(t);
  assert.equal(prepared.result.status, 0, prepared.result.stderr);
  assert.equal(prepared.payload.localSelector, false);
  assert.match(prepared.observed, /runtime inspection[\s\S]*fixture prepare/);

  const different = launch(t, { differentDb: true });
  assert.equal(different.result.status, 1);
  assert.equal(different.payload.error, "STAGING_FIXTURE_DATABASE_NOT_VERIFIED");
  assert.doesNotMatch(different.observed, /fixture prepare/);

  const exposed = launch(t, { isolatedNetwork: false });
  assert.equal(exposed.payload.error, "STAGING_RUNTIME_DIAGNOSTIC_FAILED");
  assert.doesNotMatch(exposed.observed, /fixture prepare/);
});

test("production and a sidecar from a different revision cannot prepare fixtures", (t) => {
  const prod = launch(t, { environment: "production" });
  assert.equal(prod.result.status, 1);
  assert.equal(prod.payload.error, "STAGING_FIXTURE_ADAPTER_INPUT_REJECTED");
  assert.equal(prod.observed, "");
  const stale = launch(t, { oldSidecar: true });
  assert.equal(stale.result.status, 1);
  assert.equal(stale.payload.error, "STAGING_FIXTURE_EXECUTOR_NOT_VERIFIED");
  assert.doesNotMatch(stale.observed, /fixture prepare/);
});

test("changing the fixture executor changes the generation even when the three application containers stay put", (t) => {
  const current = launch(t, { op: "preflight" });
  const rotated = launch(t, { op: "preflight", executor: "9" });
  assert.equal(current.result.status, 0, current.result.stderr);
  assert.equal(rotated.result.status, 0, rotated.result.stderr);
  assert.notEqual(current.payload.runtime.generation, rotated.payload.runtime.generation);
});

test("a staging clock fixture requires a running worker with the evaluated clock code", (t) => {
  for (const workerDigest of ["", "0".repeat(64)]) {
    const rejected = launch(t, { fixedClock: true, workerDigest });
    assert.equal(rejected.result.status, 1);
    assert.equal(rejected.payload.error, "STAGING_CASE_WORKER_NOT_VERIFIED");
    assert.doesNotMatch(rejected.observed, /fixture prepare/);
  }
  const workerDigest = "7".repeat(64);
  const boot = launch(t, { op: "preflight", workerDigest });
  assert.equal(boot.payload.caseWorker, true);
  assert.equal(launch(t, { workerDigest, fixedClock: true }).result.status, 0);
});

test("staging commit recovery cannot prepare a tenant without the attested case worker", (t) => {
  const rejected = launch(t, { commitRecovery: true });
  assert.equal(rejected.result.status, 1);
  assert.doesNotMatch(rejected.observed, /fixture prepare/);
  const admitted = launch(t, { commitRecovery: true, workerDigest: "7".repeat(64) });
  assert.equal(admitted.result.status, 0);
  assert.match(admitted.observed, /fixture prepare/);
});

test("staging checks the isolated database before preparing advisor accounts or dispatching a stale fixture", (t) => {
  for (const op of ["prepareAdvisor", "observeAdvisor"]) {
    const good = launch(t, { op });
    assert.equal(good.result.status, 0);
    assert.match(good.observed, new RegExp("runtime inspection[\\s\\S]*fixture " + op));
    const wrong = launch(t, { op, differentDb: true });
    assert.equal(wrong.payload.error, "STAGING_FIXTURE_DATABASE_NOT_VERIFIED");
    assert.doesNotMatch(wrong.observed, new RegExp("fixture " + op));
  }
});

test("staging checks the worker before seeding catalogue, provider, and visit failures", (t) => {
  for (const workerCase of ["FAIL-020", "DATA-002", "FAIL-022", "FAIL-269"]) {
    const rejected = launch(t, { workerCase });
    assert.equal(rejected.payload.error, "STAGING_CASE_WORKER_NOT_VERIFIED");
    assert.doesNotMatch(rejected.observed, /fixture prepare/);
    const accepted = launch(t, { workerCase, workerDigest: "7".repeat(64) });
    assert.equal(accepted.result.status, 0);
    assert.match(accepted.observed, /fixture prepare/);
  }
});
