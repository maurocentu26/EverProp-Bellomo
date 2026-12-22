import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const script = fileURLToPath(new URL("./staging-gemini-release-capacity.sh", import.meta.url));

function check(t, { reserve = "300", driver = "overlay2", tight = "", noDocker = false, containerd = false } = {}) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-release-capacity-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  const staging = path.join(dir, "staging");
  const docker = path.join(dir, "docker-data");
  const containerdPath = path.join(dir, "containerd");
  fs.mkdirSync(path.join(staging, "gemini-qa-data"), { recursive: true });
  fs.mkdirSync(path.join(docker, "volumes"), { recursive: true });
  fs.mkdirSync(path.join(docker, "overlay2"));
  fs.mkdirSync(containerdPath);
  const calls = path.join(dir, "calls");
  fs.writeFileSync(calls, "");
  fs.writeFileSync(path.join(dir, "docker"), `#!/usr/bin/env bash
set -euo pipefail
[[ "$*" == "--host unix:///var/run/docker.sock info --format {{.DockerRootDir}}|{{.Driver}}" ]]
printf 'docker info\\n' >> "$QA_TEST_CALLS"
[[ "$QA_TEST_NO_DOCKER" == false ]] || exit 1
printf '%s|%s\\n' "$QA_TEST_DOCKER" "$QA_TEST_DRIVER"
`, { mode: 0o700 });
  fs.writeFileSync(path.join(dir, "df"), `#!/usr/bin/env bash
set -euo pipefail
[[ "$1 $2 $3" == "--output=avail -B1 --" ]]
mount=$(basename "$4")
printf 'df %s\\n' "$mount" >> "$QA_TEST_CALLS"
if [[ "$mount" == "$QA_TEST_TIGHT" ]]; then
    printf 'Avail\\n599\\n'
else
    printf 'Avail\\n600\\n'
fi
`, { mode: 0o700 });
  const result = spawnSync("bash", [script, "100", "200", reserve, staging, containerd ? containerdPath : ""], {
    env: { ...process.env, PATH: dir + path.delimiter + process.env.PATH, DEPLOY_ENV: "staging",
      QA_TEST_CALLS: calls, QA_TEST_DOCKER: docker, QA_TEST_DRIVER: driver, QA_TEST_TIGHT: tight, QA_TEST_NO_DOCKER: String(noDocker) },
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
  const upload = workflow.slice(workflow.indexOf("- name: Subir artefactos"));
  const checkAt = upload.indexOf("< deploy/vps/staging-gemini-release-capacity.sh");
  assert.match(upload.slice(0, checkAt), /if \[ "\$ACTION" = "qa-release" \]/);
  assert.match(upload.slice(0, checkAt), /ssh .*"sudo -n setsid --wait env DEPLOY_ENV=staging bash -s -- /);
  assert.ok(checkAt > 0 && checkAt < upload.indexOf("rm -rf"));
  assert.ok(checkAt < upload.indexOf('scp "${SCP_OPTS[@]}"'));
});

test("qa-release meters and streams image loads without a second copy on the VPS", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const writtenFiles = workflow.split("\n").find((line) => line.includes("artifact_bytes=$(stat"));
  assert.match(writtenFiles, /kit\.tar .*qa-schema\.sql/);
  assert.doesNotMatch(writtenFiles, /img-|-api-|-panel-/);
  assert.match(workflow, /image_bytes=\$\(python3[^\n]+\n\s+[^\n]+img-api-[^\n]+img-panel-/);
  assert.match(workflow, /if \[ "\$ACTION" = "qa-release" \]; then\n\s+ssh [^\n]+bash -o pipefail -c 'gunzip -c \| sudo -n docker load'[^\n]+< "\$img_tar"\n\s+else\n\s+scp [^\n]+"\$img_tar"/);
});
