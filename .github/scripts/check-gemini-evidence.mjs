import { execFileSync } from "node:child_process";
import { pathToFileURL } from "node:url";

const watched = [
  "everprop-api/app/Domain/AgentRuntime",
  "everprop-api/app/Domain/Conversations",
  "everprop-api/app/Domain/Inventory/Http/Controllers/ProjectLandingController.php",
  "everprop-api/app/Domain/Inventory/Services/ProjectLanding.php",
  "everprop-api/app/Domain/Usage",
  "everprop-api/config/agent.php",
  "everprop-api/config/conversations.php",
  "everprop-api/config/tenancy.php",
  "everprop-api/routes/api.php",
  "everprop-api/config/services.php",
  "everprop-public/public/eversys-widget.js",
  "everprop-public/public/brand/bellomo/symbol.png",
  "everprop-public/src/app/widget",
  "everprop-public/src/app/admin/probar-asistente",
  "everprop-public/src/components/admin/LandingV11Fields.tsx",
  "everprop-public/src/components/admin/ProjectWebEditor.tsx",
  "everprop-public/src/components/public/ChatRichContent.tsx",
  "everprop-public/src/components/public/ChatRichContent.module.css",
  "everprop-public/src/components/public/WidgetProjectMap.tsx",
  "everprop-public/src/components/public/chat-widget.css",
  "everprop-public/src/lib/assistant-api.ts",
  "everprop-public/src/lib/chat-host.ts",
  "everprop-public/src/lib/project-landing.ts",
  "everprop-public/src/proxy.ts",
  "everprop-public/next.config.ts",
  "everprop-public/src/components/public/ChatWidget.tsx",
  "everprop-public/src/lib/chat-session.ts",
  "evals/cases",
  ":(glob)everprop-api/database/schema/forward/*agent*.sql",
  ":(glob)everprop-api/database/schema/forward/*chatbot*.sql",
  ":(glob)everprop-api/database/schema/forward/*conversation*.sql",
  ":(glob)everprop-api/database/schema/forward/*project_landing*.sql",
  ":(glob)everprop-api/database/schema/forward/*visit_requests*.sql",
  ":(glob)everprop-api/tests/e2e/gemini-widget*",
  "everprop-api/tests/Feature/Evals/EvalCaseSupport.php",
];

const sha = /^[a-f0-9]{40}$/;
const unsigned = (value) => Number.isSafeInteger(value) && value >= 0;
const exactKeys = (value, keys) => value && typeof value === "object" &&
  Object.keys(value).sort().join(",") === keys.sort().join(",");
const utc = (value) => typeof value === "string" && /^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/.test(value) &&
  Number.isFinite(Date.parse(value)) && new Date(value).toISOString() === value;

function readEvidence(git, head, ticket) {
  const path = `docs/tickets/evidence/${ticket}/gemini-run.json`;
  const tree = git("ls-tree", head, "--", path);
  if (!/^100644 blob [a-f0-9]{40}\t/.test(tree)) {
    throw new Error("Falta gemini-run.json regular para el ticket.");
  }
  const object = `${head}:${path}`;
  if (Number(git("cat-file", "-s", object)) > 8192) throw new Error("Gemini-run.json excede 8 KiB.");
  try {
    return JSON.parse(git("show", object));
  } catch {
    throw new Error("Gemini-run.json inválido.");
  }
}

function selectedWebCount(git, head) {
  const ids = new Set();
  const files = git("ls-tree", "-rz", "--name-only", head, "--", "evals/cases").split("\0").filter(Boolean);
  for (const file of files.filter((name) => name.endsWith(".jsonl"))) {
    for (const line of git("show", `${head}:${file}`).split("\n").filter((line) => line.trim() !== "")) {
      const scenario = JSON.parse(line);
      if (scenario.channel !== "web") continue;
      if (typeof scenario.id !== "string" || ids.has(scenario.id)) throw new Error("ID web duplicado o inválido.");
      ids.add(scenario.id);
    }
  }
  if (ids.size < 227) throw new Error("El corpus web debe conservar al menos 227 casos.");
  let longCases;
  try {
    longCases = JSON.parse(git("show", `${head}:everprop-api/tests/e2e/gemini-widget-scenarios.json`));
  } catch {
    throw new Error("El corpus de escenarios largos falta o es inválido.");
  }
  if (!Array.isArray(longCases) || longCases.length < 6 ||
      longCases.some((scenario) => !/^WIDGET-[0-9]+$/.test(scenario?.id) || ids.has(scenario.id)) ||
      new Set(longCases.map((scenario) => scenario.id)).size !== longCases.length) {
    throw new Error("El corpus de escenarios largos es incompleto o tiene IDs inválidos.");
  }
  return ids.size + longCases.length;
}

function validateRun(run, expectedCases, commit) {
  const staging = run.environment === "staging";
  const fields = ["at", "environment", "model", "result", "viewports", "costMicros", "reviewDigest", "reportDigest"];
  if (staging) fields.push("runtime");
  if (!exactKeys(run, fields) ||
      !utc(run.at) || typeof run.model !== "string" || !/^gemini-[a-z0-9][a-z0-9.-]{1,60}$/.test(run.model) ||
      run.model === "gemini-widget-fixture" || run.result !== "PASS" || !exactKeys(run.viewports, ["desktop", "mobile390"]) ||
      !unsigned(run.costMicros) || typeof run.reviewDigest !== "string" || typeof run.reportDigest !== "string" ||
      !/^[a-f0-9]{64}$/.test(run.reviewDigest) || !/^[a-f0-9]{64}$/.test(run.reportDigest)) {
    throw new Error("Metadatos de ejecución inválidos o incompletos.");
  }
  if (staging) {
    const { runtime } = run;
    if (!exactKeys(runtime, ["panelOrigin", "api", "worker", "panel", "apiWorkerSameImage", "generation", "generationAfter"]) ||
        runtime.panelOrigin !== "https://staging.everprop.app" || runtime.api !== commit || runtime.worker !== commit ||
        runtime.panel !== commit || runtime.apiWorkerSameImage !== true || typeof runtime.generation !== "string" ||
        runtime.generation.length !== 64 || !/^[a-f0-9]{64}$/.test(runtime.generation) || runtime.generationAfter !== runtime.generation) {
      throw new Error("La atestación del runtime de staging es inválida o no corresponde al SHA evaluado.");
    }
  }
  for (const viewport of Object.values(run.viewports)) {
    if (!exactKeys(viewport, ["cases", "passed", "graded", "criticalFailed"]) ||
        viewport.cases !== expectedCases || viewport.passed !== expectedCases ||
        viewport.graded !== expectedCases || viewport.criticalFailed !== 0) {
      throw new Error("La evidencia no acredita todos los casos y la revisión humana de cada viewport.");
    }
  }
}

export function checkEvidence({ cwd = process.cwd(), base, head, branch }) {
  function git(...args) {
    return execFileSync("git", args, { cwd, encoding: "utf8", maxBuffer: 16 * 1024 * 1024, stdio: ["ignore", "pipe", "ignore"] });
  }

  if (!sha.test(base) || !sha.test(head)) throw new Error("La revisión requiere SHA completos de base y PR.");
  if (git("rev-parse", "--is-shallow-repository").trim() !== "false") throw new Error("El chequeo requiere historia Git completa.");

  // Unique commits on either side matter. If develop changed a watched path after the evaluated snapshot,
  // the future merge would combine unseen runtime changes even when the proposed files did not change.
  const fork = git("merge-base", base, head).trim();
  const changed = (from, to) => git("diff", "--name-only", "--no-renames", "-z", from, to, "--", ...watched);
  function newerWatchedCommit(from, to) {
    // Full history preserves relevant side-branch changes and changes reverted later. Diff-merges=first-parent
    // also detects a watched change introduced or resolved directly by a merge.
    return git("log", "--full-history", "--diff-merges=first-parent", "--format=", "--name-only", "--no-renames",
      `${from}..${to}`, "--", ...watched).trim() !== "";
  }

  if (!changed(fork, head) && !newerWatchedCommit(fork, head)) return "Sin cambios que requieran evaluación Gemini.";

  const ticket = /^ticket\/(EVP-[1-9]\d*)-[a-z0-9][a-z0-9-]*$/.exec(branch)?.[1];
  if (!ticket) throw new Error("Los cambios evaluables requieren una rama ticket/EVP-N-….");
  const evidence = readEvidence(git, head, ticket);
  if (!exactKeys(evidence, ["schema", "ticket", "commit", "runs"]) || evidence.schema !== 1 ||
      evidence.ticket !== ticket || typeof evidence.commit !== "string" || !sha.test(evidence.commit) ||
      !Array.isArray(evidence.runs) || evidence.runs.length !== 2) throw new Error("Formato de evidencia inválido.");
  try {
    git("merge-base", "--is-ancestor", evidence.commit, head);
  } catch {
    throw new Error("El SHA evaluado debe ser ancestro del PR.");
  }

  if (changed(evidence.commit, head) || newerWatchedCommit(evidence.commit, head) ||
      newerWatchedCommit(evidence.commit, base)) {
    throw new Error("Evidencia desactualizada. Evaluá el último cambio relevante y sincronizá develop.");
  }

  const expectedCases = selectedWebCount(git, head);
  const environments = evidence.runs.map((run) => run?.environment);
  if (!environments.includes("local") || !environments.includes("staging")) {
    throw new Error("Se requiere una ejecución local y una en staging.");
  }
  for (const run of evidence.runs) validateRun(run, expectedCases, evidence.commit);
  if (new Set(evidence.runs.map((run) => run.reportDigest)).size !== 2 ||
      new Set(evidence.runs.map((run) => run.reviewDigest)).size !== 2) throw new Error("Cada entorno necesita evidencia propia.");
  if (evidence.runs[0].model !== evidence.runs[1].model) throw new Error("Las ejecuciones deben usar el mismo modelo Gemini.");
  const commitAt = Number(git("show", "-s", "--format=%ct", evidence.commit).trim()) * 1000;
  if (evidence.runs.some((run) => Date.parse(run.at) < commitAt || Date.parse(run.at) > Date.now() + 300_000)) {
    throw new Error("La fecha de ejecución debe corresponder al SHA evaluado.");
  }
  return "Evidencia Gemini completa y vigente para este PR.";
}

if (process.argv[1] && pathToFileURL(process.argv[1]).href === import.meta.url) {
  try {
    console.log(checkEvidence({ base: process.env.BASE_SHA, head: process.env.HEAD_SHA, branch: process.env.HEAD_BRANCH }));
  } catch (error) {
    // JSON parsing and git can contain untrusted text. Print only known validation messages.
    console.error(error.constructor === Error && !("status" in error) ? error.message : "No se pudo verificar la evidencia Gemini.");
    process.exitCode = 1;
  }
}
