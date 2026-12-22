#!/usr/bin/env node
import { spawnSync } from "node:child_process";
import { createHash } from "node:crypto";
import { readFileSync } from "node:fs";
import { fileURLToPath } from "node:url";

const statusScript = fileURLToPath(new URL("./staging-gemini-preflight.sh", import.meta.url));
const format = '{{.Id}}|{{.Name}}|{{.State.Running}}|{{index .Config.Labels "com.docker.compose.project"}}|{{index .Config.Labels "com.docker.compose.project.working_dir"}}|{{index .Config.Labels "com.docker.compose.service"}}|{{index .Config.Labels "org.opencontainers.image.revision"}}|{{.HostConfig.ReadonlyRootfs}}|{{len .HostConfig.PortBindings}}|{{len .NetworkSettings.Networks}}|{{range $name, $_ := .NetworkSettings.Networks}}{{$name}}{{end}}';
const container = "everprop-staging-e2e-fixtures";
const fixtureDir = (process.env.E2E_GEMINI_DATA_DIR ?? "/opt/everprop-staging/gemini-qa-data") + "/fixtures";
const docker = ["--host", "unix:///var/run/docker.sock"];
const hex = /^[0-9a-f]{64}$/;
const operations = new Set(["preflight", "prepare", "observe", "inventoryEvent", "prepareAdvisor", "observeAdvisor", "prepareVisitAdvisor", "observeVisitAdvisor", "evaluate"]);

function command(program, args, options = {}) {
  return spawnSync(program, args, { encoding: "utf8", timeout: 25_000, maxBuffer: 512 * 1024, ...options });
}

function requireFixtureContainer(sha) {
  const check = command("docker", [...docker, "inspect", "--type", "container", "--format", format, container]);
  const [id, name, running, project, dir, service, revision, readonlyRoot, ports, networks, network] =
    (check.stdout ?? "").trim().split("|");
  if (check.status !== 0 || !hex.test(id) || name !== "/" + container || running !== "true" ||
      project !== container || dir !== fixtureDir || service !== "fixtures" || revision !== sha ||
      readonlyRoot !== "true" || ports !== "0" || networks !== "1" || network !== "everprop-staging-e2e-data") {
    throw new Error("STAGING_FIXTURE_EXECUTOR_NOT_VERIFIED");
  }
  return id;
}

function probe(id, sha, request) {
  const result = command("docker", [...docker, "exec", "-i", "-e", "E2E_GEMINI_RUNTIME_SHA=" + sha,
    "--workdir", "/var/www/html", id, "php", "tests/e2e/gemini-widget-probe.php"], {
    input: JSON.stringify(request),
  });
  let reply;
  try { reply = JSON.parse(result.stdout); } catch { throw new Error("STAGING_FIXTURE_PROBE_UNAVAILABLE"); }
  if (result.status !== 0) {
    throw new Error(/^[A-Z_]{3,75}$/.test(reply?.error) ? reply.error : "STAGING_FIXTURE_PROBE_UNAVAILABLE");
  }
  return reply;
}

function checkedRuntime(sha, fixture, executor) {
  const status = command("bash", [statusScript, sha], {
    env: { ...process.env, E2E_GEMINI_PRIVATE_QA: "1", E2E_GEMINI_VERIFY_FIXTURE_DB: "1" },
  });
  if (status.status !== 0) throw new Error("STAGING_RUNTIME_DIAGNOSTIC_FAILED");
  const lines = status.stdout.split("\n");
  const runtimeLine = lines.find(line => line.startsWith("staging-runtime "));
  if (!runtimeLine) throw new Error("STAGING_RUNTIME_DIAGNOSTIC_FAILED");
  const runtime = JSON.parse(runtimeLine.slice("staging-runtime ".length));
  if (runtime.matchesExpected !== true || runtime.api !== sha || runtime.worker !== sha || runtime.panel !== sha ||
      runtime.panelOrigin !== "https://staging.everprop.app" || !hex.test(runtime.generation)) throw new Error("STAGING_RUNTIME_NOT_VERIFIED");

  if (fixture.commit !== sha || fixture.provider !== "gemini" || !hex.test(fixture.fixtureFingerprint)) {
    throw new Error("STAGING_FIXTURE_DATABASE_NOT_VERIFIED");
  }
  let caseWorker = false;
  for (const service of ["api", "worker"]) {
    const line = lines.find(entry => entry.startsWith(service + " revision=" + sha + " "));
    if (!line) throw new Error("STAGING_RUNTIME_DIAGNOSTIC_FAILED");
    const ready = JSON.parse(line.slice(line.indexOf("{")));
    if (ready.staging_identity !== true || ready.gemini_active !== true || ready.conversation_ai_enabled !== true ||
        ready.positive_rates !== true || ready.positive_ledger_caps !== true || ready.meta_sending_disabled !== true ||
        ready.web_operator_alerts_disabled !== true || ready.local_tenant_override_disabled !== true ||
        ready.fixture_fingerprint !== fixture.fixtureFingerprint || ready.fixture_model !== fixture.model) {
      throw new Error("STAGING_FIXTURE_DATABASE_NOT_VERIFIED");
    }
    if (service === "worker" && hex.test(fixture.caseWorkerDigest) && ready.fixture_case_worker === fixture.caseWorkerDigest) {
      caseWorker = true;
    }
  }
  const generation = createHash("sha256").update([runtime.generation, executor, fixture.fixtureFingerprint].join(":")).digest("hex");
  return { runtime: { ...runtime, generation }, caseWorker };
}

try {
  const request = JSON.parse(readFileSync(0, "utf8"));
  const sha = process.env.E2E_GEMINI_RUNTIME_SHA;
  const operatorRun = process.env.E2E_GEMINI_RUN_ID;
  if (operatorRun && request?.runId === undefined && request?.profile === "staging") {
    request.runId = operatorRun;
  }
  if (process.env.DEPLOY_ENV !== "staging" || !/^[0-9a-f]{40}$/.test(sha ?? "") ||
      request?.profile !== "staging" || !operations.has(request.op) || !/^[0-9a-f]{32}$/.test(request.runId ?? "")) {
    throw new Error("STAGING_FIXTURE_ADAPTER_INPUT_REJECTED");
  }
  const id = requireFixtureContainer(sha);
  let reply;
  if (["preflight", "prepare", "prepareAdvisor", "observeAdvisor", "prepareVisitAdvisor", "observeVisitAdvisor"].includes(request.op)) {
    const observation = probe(id, sha, { profile: "staging", op: "preflight", runId: request.runId });
    const readiness = checkedRuntime(sha, observation, id);
    if (request.op === "preflight") {
      reply = { provider: observation.provider, model: observation.model, commit: sha, ...readiness };
    } else if ((request.case?.fixtures?.now !== undefined || observation.workerFixtureCases?.includes(request.case?.id)) && !readiness.caseWorker) {
      throw new Error("STAGING_CASE_WORKER_NOT_VERIFIED");
    }
  }
  console.log(JSON.stringify(reply ?? probe(id, sha, request)));
} catch (error) {
  console.log(JSON.stringify({ error: /^[A-Z_]{3,75}$/.test(error?.message) ? error.message : "STAGING_FIXTURE_ADAPTER_FAILED" }));
  process.exitCode = 1;
}
