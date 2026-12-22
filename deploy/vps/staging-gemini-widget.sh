#!/usr/bin/env bash
set -euo pipefail
umask 077

die() { printf 'ERROR [staging QA widget]: %s\n' "$*" >&2; exit 1; }
docker_local() { docker --host unix:///var/run/docker.sock "$@"; }

[[ ${DEPLOY_ENV:-} == staging && ( $# == 3 || $# == 4 ) && $1 =~ ^[0-9a-f]{40}$ && -f $3 && ! -L $3 ]] ||
    die 'se requiere staging, una revisión completa, un caso y el código de esa revisión'
revision=$1
case_id=$2
pack=$3
checkout_bytes=${4:-}
kit=$(cd "$(dirname "$0")" && pwd)
source "$kit/staging-gemini-widget-selection.sh"
qa_widget_selection "$case_id" "$revision" || die 'caso o lote no admitido'
budget=100000
run_timeout=360
if [[ $case_id == FAIL-011 || $case_id == FAIL-020 ]]; then budget=1; fi
if [[ $qa_batch == true ]]; then run_timeout=900; fi
state=${E2E_GEMINI_DATA_DIR:-/opt/everprop-staging/gemini-qa-data}
web_network=everprop-staging-e2e-web
runtime_project=everprop-staging-e2e-runtime
ca="$state/ingress/ca.pem"
fixture_ca="$state/ingress/fixture/ca.pem"
[[ $state == /* && -d $state && ! -L $state && -O $state && $(stat -c %a -- "$state") == 700 ]] ||
    die 'se requiere el directorio privado de QA'
exec 9>"$state/setup.lock"
flock -n 9 || die 'hay otra operación de QA'
[[ -f $ca && ! -L $ca && -O $ca ]] || die 'falta la CA privada de QA'
[[ -f $fixture_ca && ! -L $fixture_ca && -O $fixture_ca ]] || die 'falta la CA del sitio privado de pruebas'
[[ $(docker_local network inspect --format '{{.Internal}}|{{index .Labels "com.docker.compose.project"}}' "$web_network") == "true|$runtime_project" ]] ||
    die 'la red web de QA no está aislada'

run_root="$state/widget-runs"
work="$run_root"
run_owner="$run_root"
if [[ -e $state/database-active || -L $state/database-active ]]; then
    [[ -f $state/database-active && ! -L $state/database-active && -O $state/database-active &&
        $(stat -c %a -- "$state/database-active") == 600 ]] || die 'la revisión física de QA no es válida'
    database_revision=$(cat "$state/database-active")
    [[ $database_revision =~ ^[a-f0-9]{40}$ ]] || die 'la revisión física de QA no es válida'
    work="$work/$revision"
    run_owner="$run_root/$database_revision"
    if [[ $database_revision != "$revision" ]]; then
        [[ -f $run_owner/run-id && ! -L $run_owner && -O $run_owner && $(stat -c %a -- "$run_owner") == 700 ]] ||
            die 'falta la identidad de la base reutilizada'
    fi
fi
mkdir -p -m 0700 -- "$work"
[[ ! -L $work && -O $work && $(stat -c %a -- "$work") == 700 ]] || die 'el directorio de corridas debe ser privado'
attempt=$(mktemp -d "$work/attempt.XXXXXXXX")
browser_id=""
checkout_tmp=""
cleanup() {
    if [[ -n $browser_id ]]; then docker_local stop --time 5 "$browser_id" >/dev/null 2>&1 || true; fi
    # Preserve the private screenshot and report, discard the transient runtime files.
    rm -rf -- "$attempt/source" "$attempt/host"
    if [[ -n $checkout_tmp ]]; then rm -rf -- "$checkout_tmp"; fi
}
trap cleanup EXIT

checkout="$attempt/source"
if [[ -n $checkout_bytes ]]; then
    bash "$kit/staging-gemini-release-capacity.sh" --widget-checkout-memory "$checkout_bytes" "$state" ||
        die 'no se pudo volver a acreditar la memoria para el checkout'
    checkout_tmp=$(mktemp -d /dev/shm/everprop-staging-widget.XXXXXXXX)
    checkout="$checkout_tmp/source"
fi

source "$kit/staging-gemini-chromium.sh"
configure_staging_qa_chromium "$kit" "$web_network" "$ca" true
browser_id=$(docker_local run -d "${qa_browser_options[@]}" \
    --mount "type=bind,source=$fixture_ca,target=/qa/fixture-ca.pem,readonly" \
    "$qa_browser_image_id" sh -ec "$qa_browser_entry" chromium \
    node /qa/node_modules/playwright/cli.js run-server --host 0.0.0.0 --port 3000)
[[ $browser_id =~ ^[0-9a-f]{64}$ ]] || die 'no se pudo iniciar Chromium privado'
browser_identity='{{.Id}}|{{.State.Running}}|{{len .HostConfig.PortBindings}}|{{len .NetworkSettings.Networks}}|{{(index .NetworkSettings.Networks "everprop-staging-e2e-web").IPAddress}}|{{.State.Pid}}|{{.State.StartedAt}}|{{.HostConfig.ReadonlyRootfs}}|{{.Image}}|{{range .Mounts}}{{.Destination}} {{end}}'
browser_snapshot() {
    local inspection
    local -a destinations
    inspection=$(docker_local inspect --format "$browser_identity" "$browser_id") || return 1
    [[ $inspection == *'|'* ]] || return 1
    read -r -a destinations <<< "${inspection##*|}"
    # Docker can list the same mounts in a different order on each inspection.
    printf '%s|' "${inspection%|*}"
    printf '%s\n' "${destinations[@]}" | LC_ALL=C sort | paste -sd ' ' -
}
identity=$(browser_snapshot) || die 'no se pudo comprobar la identidad de Chromium'
IFS='|' read -r inspected_id running ports networks ip browser_pid browser_started readonly_root browser_image browser_mounts <<< "$identity"
[[ $inspected_id == "$browser_id" && $running == true && $ports == 0 && $networks == 1 && $ip =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ &&
    $browser_pid =~ ^[1-9][0-9]*$ && $browser_started != "" && $readonly_root == true && $browser_image == "$qa_browser_image_id" ]] ||
    die 'Chromium no corresponde a la red privada'
read -r -a mount_destinations <<< "$browser_mounts"
for mount in "${mount_destinations[@]}"; do
    case "$mount" in
        /tmp|/home/node|/dev/shm|/qa/ca.pem|/qa/fixture-ca.pem) ;;
        *) die 'Chromium tiene un montaje inesperado' ;;
    esac
done

mkdir "$attempt/host"
# Open both from the same pinned read-only root before rechecking container identity.
exec {browser_root_fd}<"/proc/$browser_pid/root" || die 'no se pudo abrir la raíz de Chromium'
browser_root="/proc/$$/fd/$browser_root_fd"
exec {browser_node_fd}<"$browser_root/usr/local/bin/node" || die 'no se pudo abrir Node de la imagen verificada'
exec {browser_client_fd}<"$browser_root/qa/node_modules/playwright-core" || die 'no se pudo abrir el cliente de Chromium'
[[ $(browser_snapshot) == "$identity" ]] || die 'el navegador cambió al abrir Node y Playwright'
ln -s "/proc/$$/fd/$browser_node_fd" "$attempt/host/node"
node="$attempt/host/node"
export PATH="$attempt/host:$PATH"
export E2E_GEMINI_BROWSER_ENDPOINT="ws://$ip:3000/"
export E2E_GEMINI_BROWSER_CLIENT="/proc/$$/fd/$browser_client_fd/index.mjs"
cat > "$attempt/host/browser.mjs" <<'JS'
import { pathToFileURL } from "node:url";

const { chromium: remote } = await import(pathToFileURL(process.env.E2E_GEMINI_BROWSER_CLIENT));
if (typeof remote?.connect !== "function") throw new Error("QA_BROWSER_CLIENT_INVALID");

function routeName(rawUrl) {
  const url = new URL(rawUrl);
  if (url.origin === "https://bellomito-qa.invalid") return "site";
  if (url.origin !== "https://staging.everprop.app") return null;
  if (url.pathname.startsWith("/widget/")) return "widget";
  if (url.pathname === "/eversys-widget.js") return "loader";
  if (url.pathname === "/api/v1/public/chat/sessions") return "sessions";
  if (url.pathname === "/api/v1/public/chat/messages") return "messages";
  return null;
}

export const chromium = {
  async launch() {
    const browser = await remote.connect(process.env.E2E_GEMINI_BROWSER_ENDPOINT, { timeout: 15000 });
    const newContext = browser.newContext.bind(browser);
    browser.newContext = async (options) => {
      const context = await newContext(options);
      const route = context.route.bind(context);
      context.route = (pattern, handler, routeOptions) => route(pattern, (intercepted) => {
        const request = intercepted.request();
        if (routeName(request.url()) === "site" && request.method() === "GET" && request.isNavigationRequest()) {
          return intercepted.continue();
        }
        return handler(intercepted);
      }, routeOptions);
      context.on("response", (response) => {
        const route = routeName(response.url());
        if (route) console.log(`staging-qa-widget http=${response.status()} route=${route} method=${response.request().method()}`);
      });
      context.on("requestfailed", (request) => {
        const route = routeName(request.url());
        const failure = request.failure()?.errorText ?? "";
        if (route) console.log(`staging-qa-widget route=${route} transport=${/^net::ERR_[A-Z_]+$/.test(failure) ? failure : "FAILED"}`);
      });
      context.on("page", (page) => page.on("console", (message) => {
        const content = message.text();
        if (/local network|address space/i.test(content)) console.log("staging-qa-widget browser=LOCAL_NETWORK_POLICY");
        else if (/frame-ancestors/i.test(content)) console.log("staging-qa-widget browser=FRAME_ANCESTORS_POLICY");
      }));
      return context;
    };
    return browser;
  },
};
JS
"$node" --preserve-symlinks "$attempt/host/browser.mjs" || die 'no se pudo importar el cliente verificado de Chromium'
curl --noproxy '*' --silent --show-error --fail --retry 5 --retry-connrefused --retry-delay 1 --max-time 3 \
    --output /dev/null "http://$ip:3000/json"

run_file="$run_owner/run-id"
if [[ ! -e $run_file && ! -L $run_file ]]; then openssl rand -hex 16 > "$run_file"; fi
[[ -f $run_file && ! -L $run_file && -O $run_file && $(stat -c %a -- "$run_file") == 600 ]] || die 'la identidad de la corrida debe ser privada'
E2E_GEMINI_RUN_ID=$(cat "$run_file")
[[ $E2E_GEMINI_RUN_ID =~ ^[0-9a-f]{32}$ ]] || die 'la identidad de la corrida no es válida'
export E2E_GEMINI_RUN_ID E2E_GEMINI_RUNTIME_SHA="$revision"
export E2E_GEMINI_ADAPTER="$kit/staging-gemini-adapter.mjs" E2E_GEMINI_PROFILE=staging
export E2E_PANEL_ORIGIN=https://staging.everprop.app E2E_GEMINI_MAX_COST_MICROS="$budget"
export PLAYWRIGHT_PATH="$attempt/host/browser.mjs" TMPDIR="$attempt"
if [[ $case_id == FAIL-020 || $qa_batch == true ]]; then export E2E_GEMINI_CASE_WORKER=1; fi

generation() {
    printf '%s\n' '{"profile":"staging","op":"preflight"}' | "$node" "$E2E_GEMINI_ADAPTER" |
        "$node" --input-type=module -e '
            import { readFileSync } from "node:fs";
            const status = JSON.parse(readFileSync(0, "utf8"));
            if (status.commit !== process.env.E2E_GEMINI_RUNTIME_SHA || status.runtime?.matchesExpected !== true
              || (process.env.E2E_GEMINI_CASE_WORKER === "1" && status.caseWorker !== true)
              || !/^[0-9a-f]{64}$/.test(status.runtime?.generation ?? "")) {
              console.error(status.error ?? "QA_RUNTIME_NOT_ATTESTED");
              process.exit(1);
            }
            console.log(status.runtime.generation);
        '
}
before=$(generation) || die 'el runtime privado no acreditó la revisión y la base'
quota_proof="$work/quota-$revision"
if [[ $budget -gt 1 ]]; then
    [[ -f $quota_proof && ! -L $quota_proof && -O $quota_proof && $(cat "$quota_proof") == "$before" ]] ||
        die 'se requiere FAIL-011 aprobado en esta misma generación del runtime'
fi

bash "$kit/staging-gemini-widget-source.sh" checkout "$revision" "$pack" "$checkout"

runner="$checkout/everprop-api/tests/e2e/gemini-widget.mjs"
case_args=()
for selected in "${qa_cases[@]}"; do case_args+=("--case=$selected"); done
marker="$work/$qa_marker"
if [[ $qa_batch == true ]]; then
    plan=$("$node" "$runner" --plan "${case_args[@]}") || die 'el runner rechazó la selección del lote'
    "$node" --input-type=module -e '
        const plan = JSON.parse(process.argv[1]);
        if (plan.profile !== "staging" || !plan.selected || plan.eligible !== plan.selected) {
            console.error(JSON.stringify(plan.blocked));
            process.exit(1);
        }
    ' "$plan" || die 'el lote incluye un caso sin fixture verificado'
    printf '%s\n' "${qa_cases[@]}" | LC_ALL=C sort > "$attempt/selected-cases"
fi
if [[ $case_id == FAIL-011 ]]; then
    [[ ! -L $quota_proof && ! -L $marker ]] || die 'la evidencia de cuota debe ser privada'
    : > "$quota_proof"
    printf '%s\n' "$attempt" > "$marker"
else
    for selected in "${qa_cases[@]}"; do
        if qa_case_reserved "$run_root" "$revision" "$selected"; then
            die "$selected ya tiene un intento previo o sin conciliar"
        fi
    done
    (set -o noclobber; printf '%s\n' "$attempt" > "$marker") ||
        die 'este caso ya tiene un intento para la revisión. Revisar su informe y consumo antes de repetir.'
fi
result=0
timeout "$run_timeout" "$node" --preserve-symlinks "$runner" --run "${case_args[@]}" || result=$?
after=$(generation) || die 'no se pudo verificar el runtime al finalizar'
[[ $before == "$after" ]] || die 'el runtime de QA cambió durante la corrida'

"$node" --input-type=module - "$attempt" "$revision" "$qa_batch" "${qa_cases[@]}" <<'JS'
import assert from "node:assert/strict";
import { readFileSync, readdirSync, writeFileSync } from "node:fs";
import { join } from "node:path";

const [attempt, revision, batch, ...caseIds] = process.argv.slice(2);
const directories = readdirSync(attempt).filter((name) => name.startsWith("everprop-widget-eval-"));
assert.equal(directories.length, 1, "Falta el informe privado");
const report = JSON.parse(readFileSync(join(attempt, directories[0], "private-report.json"), "utf8"));
assert.equal(report.commit, revision);
assert.equal(report.environment, "staging");
const expected = caseIds.flatMap((id) => ["desktop", "mobile390"].map((viewport) => `${id}:${viewport}`));
assert.deepEqual(report.cases.map(({ id, viewport }) => `${id}:${viewport}`).sort(), expected.sort());
if (batch === "true") {
  const unstarted = caseIds.filter((id) => report.cases.filter((entry) => entry.id === id).every((entry) =>
    entry.result === "NOT_RUN" && ["BUDGET_REACHED", "UNRECONCILED_RUN"].includes(entry.reason) &&
    entry.usage === undefined && entry.runs === undefined && entry.screenshot === undefined));
  if (unstarted.length) writeFileSync(join(attempt, "unstarted-cases"), unstarted.join("\n") + "\n", { mode: 0o600, flag: "wx" });
}
const failures = [];
for (const entry of report.cases) {
  const caseId = entry.id;
  if (entry.result !== "PENDING_REVIEW") {
    console.log(`staging-qa-widget case=${caseId} viewport=${entry.viewport} result=${entry.result}`);
    for (const reason of [entry.reason, ...(entry.failures ?? [])]) {
      if (/^[A-Z_]{3,75}$/.test(reason ?? "")) console.log(`staging-qa-widget failure=${reason}`);
    }
    failures.push(`${caseId}/${entry.viewport}`);
    continue;
  }
  const usage = entry.usage;
  assert.ok(usage);
  assert.equal(usage.reserved, 0);
  assert.equal(usage.unknown, 0);
  if (caseId === "FAIL-011" || caseId === "FAIL-020") {
    assert.equal(usage.calls, 0);
    assert.equal(usage.committedMicros, 0);
  } else if (batch === "false") {
    assert.ok(usage.calls > 0 && usage.committedMicros > 0);
  }
  console.log(`staging-qa-widget case=${caseId} viewport=${entry.viewport} result=${entry.result} calls=${usage.calls} cost_micro_usd=${usage.committedMicros}`);
}
assert.equal(failures.length, 0, `El lote no aprobó ${failures.join(", ")}`);
assert.equal(report.costMicros, report.cases.reduce((sum, entry) => sum + entry.usage.committedMicros, 0));
assert.ok(report.costMicros <= Number(process.env.E2E_GEMINI_MAX_COST_MICROS));
JS
[[ $result == 0 ]] || die 'el runner devolvió un resultado incompleto'
if [[ $case_id == FAIL-011 ]]; then
    printf '%s\n' "$after" > "$quota_proof"
fi
