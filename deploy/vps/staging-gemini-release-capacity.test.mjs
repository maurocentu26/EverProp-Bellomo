import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const script = fileURLToPath(new URL("./staging-gemini-release-capacity.sh", import.meta.url));
const reuseSource = fileURLToPath(new URL("./staging-gemini-reuse-source.sh", import.meta.url));
const reuseImages = fileURLToPath(new URL("./staging-gemini-reuse-images.sh", import.meta.url));

function check(t, { reserve = "300", driver = "overlay2", tight = "", noDocker = false, containerd = false, browser = "", browserUnavailable = false, customState = false, checkoutMemory = "", memoryAvailable = "1048576", tmpfs = "tmpfs", tightBytes = "599", tmpfsInodes = "1000", memoryLimit = "max", cgroupPresent = true, tmpfsDevice = "20" } = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-release-capacity-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const staging = path.join(dir, "staging");
  const docker = path.join(dir, "docker-data");
  const containerdPath = path.join(dir, "containerd");
  fs.mkdirSync(path.join(staging, "gemini-qa-data"), { recursive: true });
  fs.mkdirSync(path.join(docker, "volumes"), { recursive: true });
  fs.mkdirSync(path.join(docker, "overlay2"));
  fs.mkdirSync(containerdPath);
  const state = path.join(staging, "custom-qa-data");
  if (customState) fs.mkdirSync(state);
  const calls = path.join(dir, "calls");
  fs.writeFileSync(calls, "");
  fs.writeFileSync(path.join(dir, "docker"), `#!/usr/bin/env bash
set -euo pipefail
if [[ "$1 $2 $3 $4" == '--host unix:///var/run/docker.sock image inspect' ]]; then
  printf 'browser inspect\\n' >> "$QA_TEST_CALLS"
  [[ "$QA_TEST_BROWSER_UNAVAILABLE" == false ]] || exit 1
  [[ "\${*: -1}" == "everprop-staging-e2e-browser:\${QA_TEST_BROWSER:0:16}" ]]
  printf '%s|node\\n' "$QA_TEST_BROWSER"
  exit
fi
[[ "$*" == "--host unix:///var/run/docker.sock info --format {{.DockerRootDir}}|{{.Driver}}" ]]
printf 'docker info\\n' >> "$QA_TEST_CALLS"
[[ "$QA_TEST_NO_DOCKER" == false ]] || exit 1
printf '%s|%s\\n' "$QA_TEST_DOCKER" "$QA_TEST_DRIVER"
`, { mode: 0o700 });
  fs.writeFileSync(path.join(dir, "df"), `#!/usr/bin/env bash
set -euo pipefail
if [[ "$*" == "--output=iavail -- /dev/shm" ]]; then
    printf 'IAvail\\n%s\\n' "$QA_TEST_TMPFS_INODES"
    exit
fi
[[ "$1 $2 $3" == "--output=avail -B1 --" ]]
mount=$(basename "$4")
printf 'df %s\\n' "$mount" >> "$QA_TEST_CALLS"
if [[ "$mount" == shm ]]; then
    printf 'Avail\\n1000\\n'
elif [[ "$mount" == "$QA_TEST_TIGHT" ]]; then
    printf 'Avail\\n%s\\n' "$QA_TEST_TIGHT_BYTES"
else
    printf 'Avail\\n600\\n'
fi
`, { mode: 0o700 });
  fs.writeFileSync(path.join(dir, "stat"), `#!/usr/bin/env bash
case "$*" in
  "-f -c %T -- /dev/shm") printf '%s\\n' "$QA_TEST_TMPFS";;
  "-Lc %d -- /dev/shm") printf '%s\\n' "$QA_TEST_TMPFS_DEVICE";;
  "-c %u -- /dev/shm") printf '0\\n';;
  *) printf '10\\n';;
esac
`, { mode: 0o700 });
  fs.writeFileSync(path.join(dir, "awk"), `#!/usr/bin/env bash
case "$*" in
  *" /proc/meminfo") printf '%s\\n' "$QA_TEST_MEMORY";;
  *" /proc/self/cgroup") printf '/\\n';;
  *) command -p awk "$@";;
esac
`, { mode: 0o700 });
  const cgroup = path.join(dir, "cgroup");
  if (cgroupPresent) {
    fs.mkdirSync(cgroup);
    fs.writeFileSync(path.join(cgroup, "cgroup.procs"), "1\n");
    fs.writeFileSync(path.join(cgroup, "memory.max"), memoryLimit + "\n");
    fs.writeFileSync(path.join(cgroup, "memory.current"), "0\n");
  }
  const helper = path.join(dir, "capacity.sh");
  fs.writeFileSync(helper, fs.readFileSync(script, "utf8").replaceAll("/sys/fs/cgroup", cgroup));
  const result = spawnSync("bash", [helper, "100", "200", reserve, staging, containerd ? containerdPath : "", ...(browser ? [browser] : []), ...(customState ? [state] : []), ...(checkoutMemory ? [checkoutMemory] : [])], {
    env: { ...process.env, PATH: dir + path.delimiter + process.env.PATH, DEPLOY_ENV: "staging",
      QA_TEST_CALLS: calls, QA_TEST_DOCKER: docker, QA_TEST_DRIVER: driver, QA_TEST_TIGHT: tight, QA_TEST_NO_DOCKER: String(noDocker),
      QA_TEST_BROWSER: browser, QA_TEST_BROWSER_UNAVAILABLE: String(browserUnavailable),
      QA_TEST_TMPFS: tmpfs, QA_TEST_MEMORY: memoryAvailable, QA_TEST_TIGHT_BYTES: tightBytes,
      QA_TEST_TMPFS_INODES: tmpfsInodes, QA_TEST_TMPFS_DEVICE: tmpfsDevice },
    encoding: "utf8",
  });
  return { ...result, calls: fs.readFileSync(calls, "utf8") };
}

test("the release requires space for the transfer, both images and the measured reserve", (t) => {
  const result = check(t);
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /disponible=600 requerido=600 bytes/);
  assert.match(result.calls, /^df gemini-qa-data$/m);
  assert.match(result.calls, /^df volumes$/m);

  const tight = check(t, { tight: "volumes" });
  assert.equal(tight.status, 1);
  assert.match(tight.stderr, /volumes.*disponible=599, requerido=600 bytes/);
});

test("the release refuses a missing reserve or an unverifiable storage layout", (t) => {
  const missing = check(t, { reserve: "" });
  assert.equal(missing.status, 1);
  assert.equal(missing.calls, "");

  const noDocker = check(t, { noDocker: true });
  assert.equal(noDocker.status, 1);
  assert.doesNotMatch(noDocker.calls, /^df /m);

  const unknownContainerd = check(t, { driver: "overlayfs" });
  assert.equal(unknownContainerd.status, 1);
  assert.match(unknownContainerd.stderr, /ruta de containerd verificada/);

  const separateContainerd = check(t, { driver: "overlayfs", containerd: true, tight: "containerd" });
  assert.equal(separateContainerd.status, 1);
  assert.match(separateContainerd.stderr, /containerd.*disponible=599/);
});

test("qa-release checks capacity before the first remote write or transfer", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const upload = workflow.slice(workflow.indexOf('if [ "$ACTION" = "qa-release" ] || [ "$ACTION" = "qa-widget" ]; then'));
  const checkAt = upload.indexOf("< deploy/vps/staging-gemini-release-capacity.sh");
  assert.match(upload.slice(0, checkAt), /if \[ "\$ACTION" = "qa-release" \]/);
  assert.match(upload.slice(0, checkAt), /ssh .*"sudo -n setsid --wait env DEPLOY_ENV=staging bash -s -- /);
  assert.ok(checkAt > 0 && checkAt < upload.indexOf("rm -rf"));
  assert.ok(checkAt < upload.indexOf('scp "${SCP_OPTS[@]}"'));
});

test("the fixture outbound recovery checks available storage before staging any files", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const upload = workflow.slice(workflow.indexOf('if [[ "$ACTION" == qa-resume-outbound ]]; then'));
  const check = upload.indexOf("< deploy/vps/staging-gemini-release-capacity.sh");
  assert.ok(check > 0 && check < upload.indexOf('mkdir -m 700'));
  assert.ok(upload.indexOf('staging-gemini-resume-fixture-outbound.sh') < upload.indexOf('if [ "$ACTION" = "qa-widget-report" ]'));
});

test("the staging storage inventory streams a read-only script before transport setup", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const branch = workflow.slice(workflow.indexOf('if [[ "$ACTION" == qa-storage ]]; then'),
    workflow.indexOf('if [[ "$ACTION" == qa-resume-outbound ]]; then', workflow.indexOf('if [[ "$ACTION" == qa-storage ]]; then')));
  assert.match(branch, /sudo -n setsid --wait env DEPLOY_ENV=staging bash -s/);
  assert.match(branch, /< deploy\/vps\/staging-gemini-storage\.sh/);
  assert.match(branch, /\bexit\b/);
  assert.doesNotMatch(branch, /\b(?:scp|mkdir|rm)\b/);
  assert.match(workflow, /Empaquetar kit, código e imágenes precompiladas\n\s*if: env\.ACTION != 'qa-storage'/);
  const inventory = fileURLToPath(new URL("./staging-gemini-storage.sh", import.meta.url));
  const refused = spawnSync("bash", [inventory, ""], { env: { ...process.env, DEPLOY_ENV: "production" }, encoding: "utf8" });
  assert.equal(refused.status, 1);
  assert.match(refused.stderr, /se requiere staging/);
});

test("storage inventory attributes a MySQL volume only when Docker attests its QA mount", (t) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-qa-storage-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  const staging = path.join(directory, "staging");
  const dockerRoot = path.join(directory, "docker-root");
  const volume = "everprop-staging-e2e-data_qa_mysql";
  const revision = "a".repeat(40);
  const modern = volume + "_" + revision;
  for (const item of [volume, modern]) fs.mkdirSync(path.join(dockerRoot, "volumes", item, "_data"), { recursive: true });
  fs.mkdirSync(path.join(staging, "gemini-qa-data", "widget-runs"), { recursive: true });
  const recipe = path.join(staging, "gemini-qa-data", "database-" + revision);
  fs.mkdirSync(recipe);
  for (const name of ["schema.sql", "mysql.env", "staging-gemini-data.compose.yaml", "staging-gemini-data-grant.sql",
    "staging-gemini-data-volume.compose.yaml"]) {
    fs.writeFileSync(path.join(recipe, name), name === "schema.sql" ? "-- disposable QA\n" : "", { mode: 0o600 });
  }
  const inventory = fileURLToPath(new URL("./staging-gemini-storage.sh", import.meta.url));
  const helper = path.join(directory, "storage.sh");
  fs.writeFileSync(helper, fs.readFileSync(inventory, "utf8")
    .replaceAll("/opt/everprop-staging", staging)
    .replaceAll("/tmp/everprop-staging-qa-", path.join(directory, "transport-"))
    .replaceAll("/var/log", path.join(directory, "logs")));
  fs.writeFileSync(path.join(directory, "docker"), `#!/usr/bin/env bash
case "$*" in
  *" info "*) printf '%s\n' "$QA_TEST_DOCKER_ROOT";;
  *" inspect "*"--type image"*)
    case "\${!#}" in
      "sha256:${"1".repeat(64)}") printf '%s\n' "${"b".repeat(40)}";;
      "sha256:${"2".repeat(64)}") printf '%s\n' "${"c".repeat(40)}";;
    esac;;
  *" inspect "*"everprop-staging-api") printf '%s\n' "true|everprop-staging|$QA_TEST_STAGING|api|${"b".repeat(40)}|sha256:${"1".repeat(64)}";;
  *" inspect "*"everprop-staging-worker") printf '%s\n' "true|other-project|$QA_TEST_STAGING|worker|${"b".repeat(40)}|sha256:${"1".repeat(64)}";;
  *" inspect "*"everprop-staging-panel") printf '%s\n' "true|everprop-staging|$QA_TEST_STAGING|panel|${"b".repeat(40)}|sha256:${"2".repeat(64)}";;
  *" inspect "*) printf '%s\n' "$QA_TEST_MOUNT";;
  *" volume ls "*) printf '%s\n' "$QA_TEST_LEGACY" "$QA_TEST_VERSIONED";;
  *" ps "*) if [[ "$*" == *"$QA_TEST_VERSIONED"* ]]; then printf 'running\n'; fi;;
  *) exit 1;;
esac
`, { mode: 0o700 });
  const run = (identity) => spawnSync("bash", [helper, ""], {
    env: { ...process.env, PATH: directory + path.delimiter + process.env.PATH,
      DEPLOY_ENV: "staging", QA_TEST_DOCKER_ROOT: dockerRoot, QA_TEST_MOUNT: identity, QA_TEST_STAGING: staging,
      QA_TEST_LEGACY: volume, QA_TEST_VERSIONED: modern },
    encoding: "utf8",
  });
  const valid = run(`true|everprop-staging-e2e-data|${modern}`);
  assert.equal(valid.status, 0, valid.stderr);
  assert.match(valid.stdout, /active_qa_mysql paths=1 bytes=\d+/);
  assert.match(valid.stdout, /other_qa_mysql paths=1 bytes=\d+/);
  assert.match(valid.stdout, /QA volume: revision=legacy .*references=0 running=0 recipe=incomplete/);
  assert.match(valid.stdout, /QA volume: revision=a{40} .*references=1 running=1 recipe=complete schema=[a-f0-9]{64}/);
  assert.match(valid.stdout, /Shared staging: service=api revision=b{40}/);
  assert.match(valid.stdout, /Shared staging: service=worker revision=unknown/);
  assert.match(valid.stdout, /Shared staging: service=panel revision=unknown/);

  const unverified = run(`true|another-project|${modern}`);
  assert.equal(unverified.status, 0, unverified.stderr);
  assert.match(unverified.stdout, /active_qa_mysql paths=0 bytes=0/);
  assert.match(unverified.stdout, /unattributed_qa_mysql paths=2 bytes=\d+/);
  assert.doesNotMatch(unverified.stdout, /other_qa_mysql|everprop-staging-e2e-data_qa_mysql|mysql.env/);
});

test("widget capacity uses the preloaded Chromium image and refuses missing or unverifiable storage", (t) => {
  const browser = "a".repeat(64);
  const cached = check(t, { browser });
  assert.equal(cached.status, 0, cached.stderr);
  assert.match(cached.calls, /^browser inspect$/m);
  assert.match(cached.stdout, /disponible=600 requerido=600 bytes/);
  const missing = check(t, { browser, browserUnavailable: true });
  assert.equal(missing.status, 1);
  assert.match(missing.stderr, /navegador/);
  assert.doesNotMatch(missing.calls, /^df /m);
  const tight = check(t, { browser, driver: "overlayfs", containerd: true, tight: "containerd" });
  assert.equal(tight.status, 1);
  assert.match(tight.stderr, /containerd.*disponible=599/);
});

test("the activation measures the explicit state path even on a separate mount", (t) => {
  const result = check(t, { browser: "a".repeat(64), customState: true, tight: "custom-qa-data" });
  assert.equal(result.status, 1);
  assert.match(result.stderr, /custom-qa-data.*disponible=599, requerido=600 bytes/);
  assert.match(result.calls, /^df custom-qa-data$/m);
  assert.doesNotMatch(result.calls, /^df gemini-qa-data$/m);
});

test("only a verified separate tmpfs can take the checkout budget when disk is tight", (t) => {
  const staged = { browser: "a".repeat(64), customState: true, checkoutMemory: "60", tight: "volumes" };
  const accepted = check(t, staged);
  assert.equal(accepted.status, 0, accepted.stderr);
  assert.match(accepted.stdout, /disponible=599 requerido=540 bytes/);
  assert.match(accepted.stdout, /^QA widget checkout: tmpfs$/m);

  const ampleDisk = check(t, { ...staged, tight: "" });
  assert.equal(ampleDisk.status, 0, ampleDisk.stderr);
  assert.match(ampleDisk.stdout, /^QA widget checkout: disk$/m);
  assert.doesNotMatch(ampleDisk.calls, /^df shm$/m);

  for (const constrained of [
    { memoryAvailable: "524288" }, { tmpfs: "ext2/ext3" }, { tmpfsInodes: "0" }, { memoryLimit: "536870912" },
    { cgroupPresent: false }, { tmpfsDevice: "10" },
  ]) {
    const rejected = check(t, { ...staged, ...constrained });
    assert.equal(rejected.status, 1);
    assert.match(rejected.stderr, /volumes.*disponible=599, requerido=600 bytes/);
  }
  assert.equal(check(t, { ...staged, memoryLimit: "536871000" }).status, 0);

  const belowMinimum = check(t, { ...staged, tightBytes: "539" });
  assert.equal(belowMinimum.status, 1);
  assert.match(belowMinimum.stderr, /volumes.*disponible=539, requerido=540 bytes/);
});

test("a widget run meters its checkout, transfers and cached browser before any remote write", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const upload = workflow.slice(workflow.indexOf("- name: Subir artefactos"));
  const start = upload.indexOf('if [ "$ACTION" = "qa-release" ] || [ "$ACTION" = "qa-widget" ]; then');
  const checker = upload.indexOf("< deploy/vps/staging-gemini-release-capacity.sh", start);
  assert.ok(checker > 0 && checker < upload.indexOf("rm -rf"));
  const gate = upload.slice(0, checker);
  assert.match(gate, /if \[ "\$ACTION" = "qa-release" \] \|\| \[ "\$ACTION" = "qa-widget" \]/);
  assert.match(gate, /pack_bytes=\$\(stat -c %s \/tmp\/artifacts\/qa-source\.pack/);
  assert.match(gate, /widget_artifact_bytes=\$\(\(widget_kit_bytes \+ pack_bytes\)\)/);
  assert.match(gate, /git ls-tree -rl "\$source_revision"/);
  assert.match(gate, /browser_check="\s*'\$browser_digest'"/);
  assert.match(gate, /widget_checkout_bytes=.*pack_bytes \+ checkout_bytes \+ 8 \* 1024 \* 1024/);
  assert.match(gate, /widget_scratch_bytes=.*widget_checkout_bytes \+ 98 \* 1024 \* 1024/);
  const browserSetup = fs.readFileSync(new URL("./staging-gemini-chromium.sh", import.meta.url), "utf8");
  const widget = fs.readFileSync(new URL("./staging-gemini-widget.sh", import.meta.url), "utf8");
  assert.match(widget, /configure_staging_qa_chromium "\$kit" "\$web_network" "\$ca" true/);
  assert.match(widget, /--widget-checkout-memory "\$checkout_bytes" "\$state"/);
  assert.ok(widget.indexOf("--widget-checkout-memory") < widget.indexOf('configure_staging_qa_chromium "$kit"'));
  assert.match(widget, /TMPDIR="\$attempt"/);
  assert.match(upload, /"QA widget checkout: tmpfs"\) widget_checkout_arg=" \$widget_checkout_bytes"/);
  assert.match(widget, /exec \{browser_root_fd\}<"\/proc\/\$browser_pid\/root"/);
  assert.match(widget, /exec \{browser_node_fd\}<"\$browser_root\/usr\/local\/bin\/node"/);
  assert.match(widget, /exec \{browser_client_fd\}<"\$browser_root\/qa\/node_modules\/playwright-core"/);
  assert.match(widget, /await import\(pathToFileURL\(process\.env\.E2E_GEMINI_BROWSER_CLIENT\)\)/);
  assert.match(widget, /"\$node" --preserve-symlinks "\$runner" --run /);
  assert.doesNotMatch(widget, /docker_local cp /);
  assert.ok(widget.indexOf('"$node" --preserve-symlinks "$attempt/host/browser.mjs"') < widget.indexOf("qa_case_reserved"));
  assert.ok(browserSetup.indexOf('[[ $cached_only != true ]]') < browserSetup.indexOf("docker --host"));
});

test("widget rejects a changed browser or an unexpected mount before exposing the pinned client", (t) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-widget-browser-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  const widget = fs.readFileSync(new URL("./staging-gemini-widget.sh", import.meta.url), "utf8");
  const verification = widget.slice(widget.indexOf("browser_identity="), widget.indexOf('node="$attempt/host/node"'))
    .replace('"/proc/$browser_pid/root"', '"$QA_TEST_BROWSER_ROOT"');
  const root = path.join(directory, "root");
  fs.mkdirSync(path.join(root, "usr/local/bin"), { recursive: true });
  fs.mkdirSync(path.join(root, "qa/node_modules/playwright-core"), { recursive: true });
  fs.writeFileSync(path.join(root, "usr/local/bin/node"), "fixture");
  const browser = "b".repeat(64);
  const image = "sha256:" + "c".repeat(64);
  const identity = `${browser}|true|0|1|127.0.0.1|42|2026-12-22T13:00:00Z|true|${image}|/qa/ca.pem /qa/fixture-ca.pem `;
  const run = (name, initial, after) => {
    const attempt = path.join(directory, name);
    fs.mkdirSync(attempt);
    return spawnSync("bash", ["-c", `
      set -euo pipefail
      die() { printf '%s\\n' "$*" >&2; exit 1; }
      browser_id="$QA_TEST_ID"
      qa_browser_image_id="$QA_TEST_IMAGE"
      attempt="$QA_TEST_ATTEMPT"
      docker_local() {
        if [[ -e "$attempt/observed" ]]; then
          printf '%s\\n' "$QA_TEST_AFTER"
        else
          touch "$attempt/observed"
          printf '%s\\n' "$QA_TEST_INITIAL"
        fi
      }
      ${verification}
    `], {
      encoding: "utf8", env: { ...process.env, QA_TEST_BROWSER_ROOT: root, QA_TEST_ID: browser, QA_TEST_IMAGE: image,
        QA_TEST_ATTEMPT: attempt, QA_TEST_INITIAL: initial, QA_TEST_AFTER: after },
    });
  };
  assert.equal(run("same", identity, identity).status, 0);
  const reordered = identity.replace("/qa/ca.pem /qa/fixture-ca.pem", "/qa/fixture-ca.pem /qa/ca.pem");
  assert.equal(run("reordered", identity, reordered).status, 0);
  const changedMounts = run("missing", identity, identity.replace("/qa/fixture-ca.pem ", ""));
  assert.equal(changedMounts.status, 1);
  assert.match(changedMounts.stderr, /navegador cambió/);
  const replaced = run("restarted", identity, identity.replace("13:00:00", "13:00:01"));
  assert.equal(replaced.status, 1);
  assert.match(replaced.stderr, /navegador cambió/);
  assert.equal(fs.existsSync(path.join(directory, "restarted/host/node")), false);
  const mounted = run("mount", identity + "/qa/node_modules ", identity);
  assert.equal(mounted.status, 1);
  assert.match(mounted.stderr, /montaje inesperado/);
  assert.equal(fs.existsSync(path.join(directory, "mount/host")), false);
});

test("widget materializes only the runner and corpus from the exact revision without a remote", (t) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-widget-source-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  const run = (command, args) => spawnSync(command, args, { cwd: directory, encoding: "utf8" });
  const git = (...args) => {
    const result = run("git", args);
    assert.equal(result.status, 0, result.stderr);
    return result.stdout.trim();
  };
  const initFiles = {
    ".gitattributes": "* text=auto\n",
    "everprop-api/.gitattributes": "*.mjs text\n",
    "everprop-api/tests/e2e/gemini-widget.mjs": "export const revision = 1;\n",
    "evals/cases/catalogue.jsonl": '{"id":"WIDGET-01"}\n',
    "elsewhere/.gitattributes": "*.bin binary\n",
  };
  git("init", "--quiet");
  git("config", "user.name", "QA fixture");
  git("config", "user.email", "qa@example.invalid");
  for (const [name, content] of Object.entries(initFiles)) {
    const filename = path.join(directory, name);
    fs.mkdirSync(path.dirname(filename), { recursive: true });
    fs.writeFileSync(filename, content);
  }
  fs.writeFileSync(path.join(directory, "elsewhere", "large.bin"), new Uint8Array(2 * 1024 * 1024).map((_, i) => (i * 97) % 251));
  git("add", ".");
  git("commit", "--quiet", "-m", "target");
  const revision = git("rev-parse", "HEAD");
  fs.writeFileSync(path.join(directory, "everprop-api", "tests", "e2e", "gemini-widget.mjs"), "export const revision = 2;\n");
  git("commit", "-qam", "newer target");
  const newer = git("rev-parse", "HEAD");
  const helper = fileURLToPath(new URL("./staging-gemini-widget-source.sh", import.meta.url));
  const output = path.join(directory, "source.pack");
  const packed = run("bash", [helper, "pack", revision, output]);
  assert.equal(packed.status, 0, packed.stderr);
  const checkout = path.join(directory, "runner");
  const restored = run("bash", [helper, "checkout", revision, output, checkout]);
  assert.equal(restored.status, 0, restored.stderr);
  assert.equal(restored.stderr, "");
  assert.equal(git("-C", checkout, "rev-parse", "HEAD"), revision);
  assert.equal(git("-C", checkout, "status", "--porcelain"), "");
  for (const name of ["everprop-api/tests/e2e/gemini-widget.mjs", "evals/cases/catalogue.jsonl"]) {
    assert.equal(fs.readFileSync(path.join(checkout, name), "utf8"), initFiles[name]);
  }
  assert.equal(fs.existsSync(path.join(checkout, "elsewhere", "large.bin")), false);
  const unrelatedBlob = git("rev-parse", `${revision}:elsewhere/large.bin`);
  assert.notEqual(run("git", ["-C", checkout, "cat-file", "-e", unrelatedBlob]).status, 0);
  assert.notEqual(run("bash", [helper, "checkout", newer, output, path.join(directory, "wrong")]).status, 0);
});

test("qa-release meters and streams image loads without a second copy on the VPS", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const writtenFiles = workflow.split("\n").find((line) => line.includes("artifact_bytes=$(stat") && line.includes("qa-schema.sql"));
  assert.match(writtenFiles, /kit\.tar .*qa-schema\.sql/);
  assert.doesNotMatch(writtenFiles, /img-|-api-|-panel-/);
  assert.match(workflow, /image_bytes=\$\(python3[^\n]+\n\s+[^\n]+img-api-[^\n]+img-panel-/);
  assert.match(workflow, /if \[ "\$ACTION" = "qa-release" \] \|\| \[ "\$DEPLOY_ENV" = "staging" \]; then\n\s+ssh [^\n]+bash -o pipefail -c 'gunzip -c \| sudo -n docker load'[^\n]+< "\$img_tar"\n\s+else\n\s+scp [^\n]+"\$img_tar"/);
});

test("the shared staging deploy checks the selected images and both code copies before touching the VPS", (t) => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const measureStart = workflow.indexOf("- name: Medir artefactos de staging");
  const measureEnd = workflow.indexOf("- name: Configurar SSH", measureStart);
  const measureStep = workflow.slice(measureStart, measureEnd);
  const measure = measureStep.slice(measureStep.indexOf("set -o pipefail"));
  assert.ok(measureStart >= 0 && measureEnd > measureStart);
  assert.match(measureStep, /env\.ACTION == 'deploy' \|\| env\.ACTION == 'qa-build-plan'/);
  assert.doesNotMatch(measureStep, /\bssh\b|\bscp\b|secrets\./);
  const upload = workflow.slice(workflow.indexOf("- name: Subir artefactos"));
  const condition = 'if [[ "$ACTION" == deploy && "$DEPLOY_ENV" == staging ]]; then';
  const start = upload.indexOf(condition);
  const end = upload.indexOf('if [ "$ACTION" = "qa-release" ] || [ "$ACTION" = "qa-widget" ]; then', start);
  assert.ok(start >= 0 && end > start && end < upload.indexOf("rm -rf"));
  assert.match(upload, /STAGING_ARTIFACT_BYTES:.*steps\.staging-capacity\.outputs\.artifact_bytes/);
  assert.match(upload, /STAGING_IMAGE_BYTES:.*steps\.staging-capacity\.outputs\.image_bytes/);
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-staging-admission-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  fs.writeFileSync(path.join(directory, "kit.tar"), "a".repeat(20));
  fs.writeFileSync(path.join(directory, "code-revision.tar"), "a".repeat(80));
  const image = (service) => path.join(directory, `img-${service}-revision.tar.gz`);
  const revision = "1".repeat(40);
  const output = path.join(directory, "outputs");
  const measurePreamble = `git() { if [[ "$1" == rev-parse ]]; then echo "$GITHUB_SHA"; else printf '100644 blob 0 1 test\\n'; fi; }\n` +
    `python3() { shift; for f; do test -f "$f" || return 1; printf '%s\\n' "$f" >&2; done; echo 200; }\n` +
    `docker() { printf '%s %s sha256:%s\\n' "$QA_TEST_PLATFORM" "$GITHUB_SHA" '${"a".repeat(64)}'; }\n`;
  const measureRun = (target, { action = "deploy", reserve = "300", platform = "linux/amd64" } = {}) => {
    fs.writeFileSync(output, "");
    return spawnSync("bash", ["-eu", "-c", measurePreamble + measure.replaceAll("/tmp/artifacts", directory)], {
      cwd: directory, encoding: "utf8", env: { ...process.env, ACTION: action, TARGET: target, SHA: "revision",
        GITHUB_SHA: revision, GITHUB_OUTPUT: output, IMAGE_PREFIX: "everprop-staging", QA_RELEASE_RESERVE_BYTES: reserve,
        QA_TEST_PLATFORM: platform },
    });
  };
  assert.notEqual(measureRun("api", { reserve: "" }).status, 0);
  assert.notEqual(measureRun("all").status, 0);
  fs.writeFileSync(image("api"), "test");
  const api = measureRun("api");
  assert.equal(api.status, 0, api.stderr);
  assert.equal(api.stderr.trim(), image("api"));
  assert.equal(fs.readFileSync(output, "utf8"), "artifact_bytes=8292\nimage_bytes=200\n");
  fs.writeFileSync(image("panel"), "test");
  assert.equal(measureRun("panel").stderr.trim(), image("panel"));
  const plan = measureRun("all", { action: "qa-build-plan" });
  assert.equal(plan.status, 0, plan.stderr);
  assert.deepEqual(plan.stderr.trim().split("\n"), [image("api"), image("panel")]);
  assert.match(plan.stdout, /required_bytes=8792/);
  assert.notEqual(measureRun("all", { action: "qa-build-plan", platform: "linux/arm64" }).status, 0);

  const script = upload.slice(start, end);
  const preamble = `SSH_OPTS=()\nDEST=host\nssh() { printf '%s\\n' "$*"; return "$SSH_STATUS"; }\n`;
  fs.mkdirSync(path.join(directory, "deploy/vps"), { recursive: true });
  fs.writeFileSync(path.join(directory, "deploy/vps/staging-gemini-release-capacity.sh"), "");
  const run = ({ environment = "staging", reserve = "300", sshStatus = "0", imageBytes = "200" } = {}) => spawnSync("bash", ["-e", "-c", preamble + script + "\nprintf 'ready to transfer\\n'\n"], {
    cwd: directory, encoding: "utf8", env: { ...process.env, ACTION: "deploy", DEPLOY_ENV: environment,
      STAGING_ARTIFACT_BYTES: "8292", STAGING_IMAGE_BYTES: imageBytes,
      QA_RELEASE_RESERVE_BYTES: reserve, QA_RELEASE_CONTAINERD_ROOT: "", SSH_STATUS: sshStatus },
  });
  assert.equal(run({ environment: "production" }).stdout, "ready to transfer\n");
  assert.notEqual(run({ reserve: "" }).status, 0);
  assert.doesNotMatch(run({ imageBytes: "" }).stdout, /ready to transfer/);
  assert.match(run().stdout, /8292 200 300 \/opt\/everprop-staging/);
  const refused = run({ sshStatus: "1" });
  assert.equal(refused.status, 1);
  assert.doesNotMatch(refused.stdout, /ready to transfer/);
});

test("a staging build plan skips external deployment steps", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  for (const name of ["Validar secrets SSH", "Configurar SSH", "Subir artefactos"]) {
    const start = workflow.indexOf(`- name: ${name}`);
    assert.ok(start >= 0, name);
    assert.match(workflow.slice(start, workflow.indexOf("\n          ", start)), /if: env\.ACTION != 'qa-build-plan'/, name);
  }
  assert.match(workflow, /group:.*inputs\.action == 'qa-build-plan'.*'deploy-vps-qa-build-plan' \|\| 'deploy-vps'/);
});

test("a private release derives images only after the capacity check and before preparing QA data", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const upload = workflow.slice(workflow.indexOf("- name: Subir artefactos"));
  assert.ok(upload.indexOf("staging-gemini-release-capacity.sh") < upload.indexOf("staging-gemini-reuse-images.sh"));
  assert.ok(upload.indexOf("staging-gemini-reuse-images.sh") < upload.indexOf("PREPARE=\"bash deploy/vps/staging-gemini-data.sh"));
  assert.match(upload, /image_bytes=\$\(\(64 \* 1024 \* 1024\)\)/);
  assert.match(upload, /qa-derived-images:/);
  assert.match(workflow, /- name: Compilar imagen Panel en GitHub Actions\n[^\n]+env\.QA_RELEASE_BASE == ''/);
});

test("a derived release verifies image ancestry with complete commit history", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const prepare = workflow.slice(workflow.indexOf("if [[ -n \"$QA_RELEASE_BASE\" ]]; then\n            # Check ancestry"));
  const source = prepare.indexOf("staging-gemini-reuse-source.sh");
  assert.ok(source > 0);
  assert.match(prepare.slice(0, source), /git fetch --no-tags --unshallow origin "\$GITHUB_SHA"/);
  assert.doesNotMatch(prepare.slice(0, source), /--deepen=\d+/);
});

test("a derived release remeasures space for the compact database and its exact widget before switching", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const build = workflow.indexOf('built=$(ssh');
  const switchAt = workflow.indexOf('PREPARE="bash deploy/vps/staging-gemini-data.sh', build);
  const firstCheck = workflow.slice(workflow.indexOf('browser_check=""'), workflow.indexOf('WORK="/tmp/everprop-staging-qa-release-'));
  assert.match(firstCheck, /if \[\[ -n "\$QA_REUSE_DATA_FROM" \]\]; then\n\s+remaining_bytes=\$widget_scratch_bytes/);
  assert.match(firstCheck, /remaining_bytes=.*widget_scratch_bytes \+ \(192 \+ 32\) \* 1024 \* 1024/);
  assert.match(firstCheck, /if \(\( widget_artifact_bytes \+ remaining_bytes > artifact_bytes \+ image_bytes \)\); then\n\s+image_bytes=.*widget_artifact_bytes \+ remaining_bytes - artifact_bytes/);
  const check = workflow.slice(build, switchAt);
  assert.match(check, /\$widget_artifact_bytes \$remaining_bytes \$QA_RELEASE_RESERVE_BYTES[^\n]+\$browser_digest/);
  assert.match(workflow.slice(switchAt), /RUN_SCRIPT=deploy\/vps\/staging-gemini-activate\.sh/);
  const activate = fs.readFileSync(new URL("./staging-gemini-activate.sh", import.meta.url), "utf8");
  assert.ok(activate.indexOf("trap finish EXIT") < activate.indexOf('bash "$kit/staging-gemini-data.sh" "$1" "$2" "$3" compact'));

  const data = fs.readFileSync(new URL("./staging-gemini-data.sh", import.meta.url), "utf8");
  assert.match(data, /\[\[ -z \$volume_identity \]\] \|\| die 'el perfil compacto no se aplica a una base ya inicializada'/);
  assert.ok(data.indexOf("SELECT @@innodb_redo_log_capacity") < data.indexOf('mv -- "$selection"'));
});

const reuseCompatibility = fileURLToPath(new URL("./staging-gemini-reuse-compatibility.sh", import.meta.url));

test("derived staging release removes only its regenerated transport after terminal success", (t) => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const start = workflow.indexOf("qa_completion='grep -qx EXIT=0 run.log'");
  const end = workflow.indexOf('if [ "$ACTION" = "qa-widget-report" ]; then', start);
  assert.ok(start >= 0 && end > start);
  const completion = workflow.slice(start, end);
  const root = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-qa-transport-"));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const transport = ["kit.tar", "qa-schema.sql", "qa-patch.tar", "deploy/vps/source", "everprop-api/tests/e2e/source"];

  for (const [name, action, environment, base, log, success, removed] of [
    ["finished", "qa-release", "staging", "base", "activation\nEXIT=0\n", true, true],
    ["failed", "qa-release", "staging", "base", "EXIT=1\n", false, false],
    ["nonfinal marker", "qa-release", "staging", "base", "EXIT=0\nunfinished\n", false, false],
    ["full release", "qa-release", "staging", "", "EXIT=0\n", true, false],
    ["ordinary deployment", "deploy", "production", "", "EXIT=0\n", true, false],
    ["connection lost", "qa-release", "staging", "base", "EXIT=0\n", false, false],
  ]) {
    const directory = path.join(root, name);
    fs.mkdirSync(directory);
    for (const filename of transport) {
      const fullPath = path.join(directory, filename);
      fs.mkdirSync(path.dirname(fullPath), { recursive: true });
      fs.writeFileSync(fullPath, "generated from git\n");
    }
    fs.writeFileSync(path.join(directory, "run.log"), log);
    fs.writeFileSync(path.join(directory, "run.pid"), "2000000000\n");
    fs.writeFileSync(path.join(directory, "unrelated"), "keep\n");
    const result = spawnSync("bash", ["-euc", `
      SSH_OPTS=()
      DEST=staging
      ssh() {
        [[ "$1" == staging ]] || return 1
        if [[ "$QA_TEST_TIMEOUT" == yes ]]; then return 255; fi
        bash -c "$2"
      }
      ${completion}
    `], {
      encoding: "utf8",
      env: { ...process.env, WORK: directory, ACTION: action, DEPLOY_ENV: environment, QA_RELEASE_BASE: base,
        QA_TEST_TIMEOUT: name === "connection lost" ? "yes" : "no" },
    });
    assert.equal(result.status === 0, success, `${name}: ${result.stderr}`);
    for (const filename of transport) assert.equal(fs.existsSync(path.join(directory, filename)), !removed, name);
    assert.equal(fs.readFileSync(path.join(directory, "run.log"), "utf8"), log, name);
    assert.equal(fs.readFileSync(path.join(directory, "run.pid"), "utf8"), "2000000000\n", name);
    assert.equal(fs.readFileSync(path.join(directory, "unrelated"), "utf8"), "keep\n", name);
  }
});

test("ordinary database reuse permits tests and the visit gateway in the release sources", (t) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-qa-reuse-paths-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  assert.match(workflow, /staging-gemini-reuse-compatibility\.sh "\$QA_REUSE_DATA_FROM" "\$GITHUB_SHA"/);
  const git = (...args) => {
    const result = spawnSync("git", ["-c", "user.name=QA", "-c", "user.email=qa@example.invalid", ...args], {
      cwd: directory, encoding: "utf8",
    });
    assert.equal(result.status, 0, result.stderr);
    return result.stdout.trim();
  };
  git("init", "--quiet");
  const empty = git("commit-tree", git("write-tree"), "-m", "Source");
  for (const [filename, status] of [
    ["everprop-api/app/Domain/AgentRuntime/Tools/ToolGateway.php", 0],
    ["everprop-api/tests/e2e/gemini-widget.mjs", 0],
    ["everprop-api/app/Domain/AgentRuntime/Tools/ToolGateway.php.bak", 1],
    ["everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php", 1],
    ["everprop-api/composer.lock", 1],
    ["everprop-public/index.html", 1],
    ["deploy/vps/staging-gemini-data-grant.sql", 1],
    ["deploy/vps/staging-gemini-schema.sh", 1],
  ]) {
    const file = path.join(directory, filename);
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, "changed\n");
    git("add", "--", filename);
    const candidate = git("commit-tree", git("write-tree"), "-p", empty, "-m", "Candidate");
    const result = spawnSync("bash", [reuseCompatibility, empty, candidate], {
      cwd: directory, encoding: "utf8",
    });
    assert.equal(result.status, status, `${filename}: ${result.stderr}`);
    assert.equal(result.stdout, "");
    git("rm", "--quiet", "--cached", "--", filename);
  }
});

test("reviewed application changes bind each release to its runtime and database", (t) => {
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-qa-reviewed-reuse-"));
  t.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  const repository = fileURLToPath(new URL("../../", import.meta.url));
  const source = "cff948c0f7dd8d887f4599f464254f2600e16182";
  const fix = "091d55cf6d904f8be265beb9ab08aff47edaccaa";
  const qualificationSource = "fcfff8041b2c06e83e23030e7d9d52d9cb7d2221";
  const qualificationFix = "4eae50bb96f66aba6942624526a33b1578445b9f";
  const expenseSource = "a9eb96e3070abc10556c1fcb3981ce2e45999f00";
  const expenseFix = "030e31620380bd370dff84f7853ec3f517aa9210";
  const attributionSource = "7ecbd7a4bcdfdc7564a53b201f9eaa896473e5f9";
  const attributionFix = "dc2cfcce0625813c93840579950b37c23ecdeac6";
  const contactSource = "3b1946d64e6858fa0699488c558ddf45a85759af";
  const contactFix = "ffd66980270db23feae6f2ab0c40ab2b9a2bb7dc";
  const expectedDatabase = "cf8a2f5f617d7c66652da653dc064c904ea7f065";
  const releasePairs = [[source, fix], [qualificationSource, qualificationFix], [expenseSource, expenseFix],
    [attributionSource, attributionFix], [contactSource, contactFix]];
  for (const revision of releasePairs.flat()) {
    const result = spawnSync("git", ["cat-file", "-e", revision + "^{commit}"], { cwd: repository });
    if (result.status !== 0) {
      t.skip("The reviewed release commits are required in the checkout.");
      return;
    }
  }
  const checkout = spawnSync("git", ["clone", "--shared", "--no-checkout", "--quiet", repository, directory], { encoding: "utf8" });
  assert.equal(checkout.status, 0, checkout.stderr);
  const git = (...args) => {
    const result = spawnSync("git", ["-c", "user.name=QA", "-c", "user.email=qa@example.invalid", ...args], {
      cwd: directory, encoding: "utf8",
    });
    assert.equal(result.status, 0, result.stderr);
    return result.stdout.trim();
  };
  const check = (origin, revision) => spawnSync("bash", [reuseCompatibility, origin, revision], {
    cwd: directory, encoding: "utf8",
  });
  assert.equal(check(source, fix).status, 0);
  assert.equal(check(source, fix).stdout.trim(), expectedDatabase);
  assert.equal(check(git("rev-parse", source + "^"), fix).status, 1);
  assert.equal(check(qualificationSource, qualificationFix).status, 0);
  assert.equal(check(qualificationSource, qualificationFix).stdout.trim(), expectedDatabase);
  assert.equal(check(source, qualificationFix).status, 1);
  assert.equal(check(expenseSource, expenseFix).stdout.trim(), expectedDatabase);
  assert.equal(check(qualificationSource, expenseFix).status, 1);
  assert.equal(check(attributionSource, attributionFix).stdout.trim(), expectedDatabase);
  assert.equal(check(expenseSource, attributionFix).status, 1);
  assert.equal(check(contactSource, contactFix).stdout.trim(), expectedDatabase);
  assert.equal(check(attributionSource, contactFix).status, 1);
  for (const [file, expected] of [
    ["everprop-api/app/Domain/AgentRuntime/Coordinator/AgentCoordinator.php", 1],
    ["everprop-api/app/Domain/AgentRuntime/Tools/ToolGateway.php", 1],
    ["everprop-api/app/Domain/AgentRuntime/Knowledge/KnowledgeService.php", 1],
    ["everprop-api/composer.lock", 1],
    ["everprop-public/package-lock.json", 1],
    ["deploy/vps/staging-gemini-data-grant.sql", 1],
    ["everprop-api/tests/e2e/gemini-widget.mjs", 0],
  ]) {
    for (const [runtime, reviewedFix] of releasePairs) {
      git("read-tree", reviewedFix);
      const changed = git("rev-parse", reviewedFix + ":docs/tickets/EVP-331-evaluacion-gemini-widget.md");
      git("update-index", "--cacheinfo", "100644," + changed + "," + file);
      const candidate = git("commit-tree", git("write-tree"), "-p", reviewedFix, "-m", "Other change");
      const result = check(runtime, candidate);
      assert.equal(result.status, expected, file);
      assert.equal(result.stdout.trim(), expected === 0 ? expectedDatabase : "", file);
    }
  }
});

function checkActivation(t, { reuse, success = false, pin = "", capacity = "" }) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-qa-recover-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const previous = "c".repeat(40);
  const release = "d".repeat(40);
  const image = "sha256:" + "e".repeat(64);
  const fingerprint = "f".repeat(64);
  const state = path.join(dir, "state");
  const runtime = path.join(state, "runtime");
  const data = path.join(state, "database-" + previous);
  fs.mkdirSync(state, { mode: 0o700 });
  fs.mkdirSync(runtime, { mode: 0o700 });
  fs.mkdirSync(data, { mode: 0o700 });
  fs.writeFileSync(path.join(state, "database-active"), previous + "\n", { mode: 0o600 });
  fs.writeFileSync(path.join(runtime, "runtime.env"), "ORIGINAL_RUNTIME_CONFIGURATION\n", { mode: 0o600 });
  fs.writeFileSync(path.join(dir, "db"), previous + "\n");
  const schema = path.join(dir, "schema.sql");
  fs.writeFileSync(schema, "-- QA schema\n");
  if (reuse) {
    fs.copyFileSync(schema, path.join(data, "schema.sql"));
    for (const recipe of ["staging-gemini-data.compose.yaml", "staging-gemini-data-volume.compose.yaml",
      "staging-gemini-data-compact.compose.yaml", "staging-gemini-data-compact.cnf", "staging-gemini-data-grant.sql"]) {
      fs.writeFileSync(path.join(dir, recipe), "fixture\n");
      fs.copyFileSync(path.join(dir, recipe), path.join(data, recipe));
    }
  }
  for (const recipe of ["staging-gemini-runtime.compose.yaml", "staging-gemini-case-worker.compose.yaml"]) {
    fs.writeFileSync(path.join(dir, recipe), "services: {}\n");
    fs.copyFileSync(path.join(dir, recipe), path.join(runtime, recipe));
  }
  const activeScript = fileURLToPath(new URL("./staging-gemini-activate.sh", import.meta.url));
  fs.copyFileSync(activeScript, path.join(dir, "staging-gemini-activate.sh"));
  fs.writeFileSync(path.join(dir, "staging-gemini-preflight.sh"), `
set -e
[[ $(cat "$E2E_GEMINI_DATA_DIR/database-active") == "$QA_TEST_PREVIOUS" ]]
[[ $(cat "$QA_TEST_DIR/db") == "$QA_TEST_PREVIOUS" ]]
case "$1" in
    "$QA_TEST_PREVIOUS") grep -qx ORIGINAL_RUNTIME_CONFIGURATION "$E2E_GEMINI_DATA_DIR/runtime/runtime.env" ;;
    "$QA_TEST_RELEASE") [[ $QA_TEST_SUCCESS == true ]] && grep -qx NEXT_RUNTIME_CONFIGURATION "$E2E_GEMINI_DATA_DIR/runtime/runtime.env" ;;
    *) exit 1 ;;
esac
printf 'api {"fixture_fingerprint":"%s"}\\nworker {"fixture_fingerprint":"%s"}\\n' "$QA_TEST_FINGERPRINT" "$QA_TEST_FINGERPRINT"
`);
  fs.writeFileSync(path.join(dir, "staging-gemini-data.sh"), `
set -e
[[ "$QA_TEST_REUSE" == false ]]
[[ $4 == compact ]]
printf '%s\\n' "$3" > "$E2E_GEMINI_DATA_DIR/database-active"
printf '%s\\n' "$3" > "$QA_TEST_DIR/db"
`);
  fs.writeFileSync(path.join(dir, "staging-gemini-runtime.sh"), `
set -e
if [[ "$QA_TEST_REUSE" == true ]]; then
    [[ $4 == "$QA_TEST_PREVIOUS" && /proc/$$/fd/9 -ef $E2E_GEMINI_DATA_DIR/setup.lock ]]
    flock -n 9
fi
if [[ "$QA_TEST_SUCCESS" == true ]]; then
    printf 'NEXT_RUNTIME_CONFIGURATION\\n' > "$E2E_GEMINI_DATA_DIR/runtime/runtime.env"
    exit 0
fi
printf 'INCOMPLETE_RUNTIME\\n' > "$E2E_GEMINI_DATA_DIR/runtime/runtime.env"
exit 42
`);
  fs.writeFileSync(path.join(dir, "docker"), `#!/usr/bin/env bash
set -euo pipefail
shift 2
case "$1 $2" in
    'exec everprop-staging-e2e-data-mysql-1')
        [[ $(cat "$QA_TEST_DIR/db") == "$QA_TEST_PREVIOUS" ]]
        printf '%s\\n' "$QA_TEST_FINGERPRINT" ;;
    'inspect --type')
        if [[ "\${!#}" == everprop-staging-e2e-data-mysql-1 ]]; then
            printf '%s\\n' "everprop-staging-e2e-data_qa_mysql_$QA_TEST_PREVIOUS"
        elif [[ "$*" == *org.opencontainers.image.revision* ]]; then
            printf '%s\\n' "$QA_TEST_PREVIOUS"
        else printf '%s\\n' "$QA_TEST_IMAGE"; fi ;;
    'image inspect') printf '%s\\n' "$QA_TEST_IMAGE" ;;
    'compose --project-name')
        case " $* " in
            *' config -q '*) ;;
            *' up -d '*)
                if [[ $3 == everprop-staging-e2e-data ]]; then
                    [[ "$E2E_GEMINI_MYSQL_VOLUME" == "everprop-staging-e2e-data_qa_mysql_$QA_TEST_PREVIOUS" ]]
                    printf '%s\\n' "$QA_TEST_PREVIOUS" > "$QA_TEST_DIR/db"
                else
                    grep -qx ORIGINAL_RUNTIME_CONFIGURATION "$E2E_GEMINI_RUNTIME_ENV_FILE"
                fi
                printf '%s\\n' "$3" >> "$QA_TEST_DIR/restored" ;;
            *) exit 1 ;;
        esac ;;
    'ps --no-trunc'|'ps --filter') ;;
    *) exit 2 ;;
esac
`, { mode: 0o700 });
  fs.writeFileSync(path.join(dir, "staging-gemini-release-capacity.sh"), `
set -euo pipefail
[[ /proc/$$/fd/9 -ef $E2E_GEMINI_DATA_DIR/setup.lock ]]
flock -n 9
[[ "$1" == 1048576 && "$3" == 10737418240 && "$4" == "$QA_TEST_DIR" && -z "$5" && "$6" == "$QA_TEST_FINGERPRINT" && "$7" == "$E2E_GEMINI_DATA_DIR" ]]
if grep -qx ORIGINAL_RUNTIME_CONFIGURATION "$E2E_GEMINI_DATA_DIR/runtime/runtime.env"; then
    [[ $2 == 33554432 ]]
    phase=before
else
    grep -qx NEXT_RUNTIME_CONFIGURATION "$E2E_GEMINI_DATA_DIR/runtime/runtime.env"
    [[ $2 == 16777216 ]]
    phase=after
fi
printf '%s\\n' "$phase" >> "$QA_TEST_DIR/capacity"
[[ "$QA_TEST_CAPACITY" != "$phase" ]]
`);
  const schemaHash = spawnSync("sha256sum", [schema], { encoding: "utf8" }).stdout.split(" ")[0];
  const result = spawnSync("bash", [path.join(dir, "staging-gemini-activate.sh"), schema,
    schemaHash, release, image, image, ...(reuse ? [previous] : []),
    ...(pin || capacity ? [pin === "correct" ? previous : pin === "wrong" ? "a".repeat(40) : "-"] : []),
    ...(capacity ? ["1048576", "16777216", "10737418240", "-", fingerprint] : [])], {
    env: { ...process.env, PATH: dir + path.delimiter + process.env.PATH, DEPLOY_ENV: "staging",
      E2E_GEMINI_DATA_DIR: state, QA_TEST_DIR: dir, QA_TEST_PREVIOUS: previous, QA_TEST_IMAGE: image,
      QA_TEST_FINGERPRINT: fingerprint, QA_TEST_REUSE: String(reuse), QA_TEST_SUCCESS: String(success),
      QA_TEST_RELEASE: release, QA_TEST_CAPACITY: capacity }, encoding: "utf8",
  });
  if (pin === "wrong") {
    assert.equal(result.status, 1);
    assert.match(result.stderr, /no coincide la base física de QA esperada/);
    assert.equal(fs.readFileSync(path.join(runtime, "runtime.env"), "utf8"), "ORIGINAL_RUNTIME_CONFIGURATION\n");
    assert.equal(fs.existsSync(path.join(dir, "restored")), false);
    assert.equal(fs.readdirSync(runtime).some((name) => name.startsWith(".pre-activation.")), false);
    return;
  }
  if (capacity) {
    assert.equal(fs.readFileSync(path.join(dir, "capacity"), "utf8"), capacity === "before" ? "before\n" : "before\nafter\n");
  }
  if (capacity === "before") {
    assert.equal(result.status, 1, result.stderr);
    assert.equal(fs.readFileSync(path.join(runtime, "runtime.env"), "utf8"), "ORIGINAL_RUNTIME_CONFIGURATION\n");
    assert.equal(fs.existsSync(path.join(dir, "restored")), false);
    return;
  }
  assert.equal(result.status, capacity === "after" ? 1 : success ? 0 : 42, result.stderr);
  if (success && capacity !== "after") {
    assert.match(result.stdout, new RegExp("reused database_revision=" + previous + " runtime_revision=" + release));
    assert.equal(fs.existsSync(path.join(dir, "restored")), false);
  } else {
    assert.match(result.stdout, new RegExp("restored revision=" + previous));
    assert.equal(fs.readFileSync(path.join(dir, "restored"), "utf8"),
      (reuse ? "" : "everprop-staging-e2e-data\n") + "everprop-staging-e2e-runtime\n");
  }
  assert.equal(fs.readFileSync(path.join(state, "database-active"), "utf8").trim(), previous);
  assert.equal(fs.readdirSync(runtime).some((name) => name.startsWith(".pre-activation.")), false);
}

test("a failed derived runtime reopens the previous private volume and configuration", (t) => checkActivation(t, { reuse: false }));
test("a failed runtime with reused data restores the app without restarting MySQL", (t) => checkActivation(t, { reuse: true }));
test("a compatible runtime keeps the physical database revision and fingerprint", (t) => checkActivation(t, { reuse: true, success: true }));
test("a CRM-029 activation accepts the pinned database", (t) => checkActivation(t, { reuse: true, success: true, pin: "correct" }));
test("a CRM-029 activation rejects a different database before touching the runtime", (t) => checkActivation(t, { reuse: true, pin: "wrong" }));
test("a reused database measures capacity before and after activation under the same lock", (t) =>
  checkActivation(t, { reuse: true, success: true, capacity: "available" }));
test("insufficient capacity before reusing the database leaves the old runtime running", (t) =>
  checkActivation(t, { reuse: true, success: true, capacity: "before" }));
test("losing widget capacity during activation restores the previous runtime without restarting MySQL", (t) =>
  checkActivation(t, { reuse: true, success: true, capacity: "after" }));

test("the patch admits the pinned expense source alongside the three original files", (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-reuse-source-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const env = { ...process.env, DEPLOY_ENV: "staging" };
  const run = (command, args, override = {}) =>
    spawnSync(command, args, { cwd: dir, env: { ...env, ...override }, encoding: "utf8" });
  const git = (...args) => {
    const result = run("git", args);
    assert.equal(result.status, 0, result.stderr);
    return result.stdout.trim();
  };
  const write = (file, content) => {
    const absolute = path.join(dir, file);
    fs.mkdirSync(path.dirname(absolute), { recursive: true });
    fs.writeFileSync(absolute, content);
  };
  const commit = () => {
    git("add", ".");
    git("commit", "-qm", "Fixture");
    return git("rev-parse", "HEAD");
  };
  git("init", "-q");
  git("config", "user.name", "QA fixture");
  git("config", "user.email", "qa@example.invalid");
  const runtime = "everprop-api/app/Domain/AgentRuntime";
  const files = [runtime + "/Coordinator/AgentCoordinator.php", runtime + "/Coordinator/OutputGuard.php", runtime + "/Tools/ToolGateway.php"];
  const knowledge = runtime + "/Knowledge/KnowledgeService.php";
  const workflow = ".github/workflows/deploy-vps.yml";
  const recipe = "      - name: Compilar imagen Panel en GitHub Actions\n        uses: docker/build-push-action@v6\n        with:\n          build-args: PANEL_QA_BUILD=true\n";
  write(workflow, recipe);
  write("everprop-api/.dockerignore", "tests\n!.env.example\n");
  for (const file of files) write(file, "<?php\n// Base\n");
  write(knowledge, "<?php\n// Conocimiento original\n");
  const base = commit();
  for (const file of files) write(file, "<?php\n// Candidata\n");
  const head = commit();
  const archive = path.join(dir, "patch.tar");
  function prepare(revision, override) {
    if (fs.existsSync(archive)) fs.unlinkSync(archive);
    return run("bash", [reuseSource, base, revision, archive], override);
  }
  const ok = prepare(head);
  assert.equal(ok.status, 0, ok.stderr);
  const contents = run("tar", ["-tf", archive]);
  assert.deepEqual(contents.stdout.trim().split("\n").filter((entry) => !entry.endsWith("/")), files);
  assert.equal(prepare(head, { DEPLOY_ENV: "production" }).status, 1);

  write("everprop-api/tests/e2e/gemini-widget-case-worker.php", "<?php\n// Se empaqueta por separado.\n");
  assert.equal(prepare(commit()).status, 0);
  assert.deepEqual(run("tar", ["-tf", archive]).stdout, contents.stdout);

  write(knowledge, "<?php\n// No corresponde a la revisión\n");
  const unreviewed = commit();
  assert.match(prepare(unreviewed).stderr, /servicio de conocimiento difiere/);
  git("archive", "-o", archive, unreviewed, ...files, knowledge);
  const fixtureDigest = run("sha256sum", [archive]).stdout.split(" ")[0];
  const rejectedImage = run("bash", [reuseImages, base, unreviewed, archive, fixtureDigest]);
  assert.equal(rejectedImage.status, 1);
  assert.match(rejectedImage.stderr, /servicio de conocimiento difiere/);

  write(knowledge, fs.readFileSync(new URL("../../" + knowledge, import.meta.url)));
  const reviewed = prepare(commit());
  assert.equal(reviewed.status, 0, reviewed.stderr);
  const reviewedPaths = run("tar", ["-tf", archive]).stdout.trim().split("\n").filter((entry) => !entry.endsWith("/"));
  assert.deepEqual(reviewedPaths.sort(), [...files, knowledge].sort());

  write("everprop-api/Dockerfile.dockerignore", "!tests\n");
  assert.match(prepare(commit()).stderr, /requieren un release completo/);
  fs.unlinkSync(path.join(dir, "everprop-api/Dockerfile.dockerignore"));

  write(workflow, recipe.replace("PANEL_QA_BUILD=true", "PANEL_QA_BUILD=false"));
  assert.match(prepare(commit()).stderr, /configuración de compilación del panel/);
  write(workflow, recipe);
  write("everprop-api/composer.lock", "changed");
  assert.match(prepare(commit()).stderr, /requieren un release completo/);
});
