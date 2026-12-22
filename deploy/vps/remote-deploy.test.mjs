import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import test from "node:test";
import { fileURLToPath } from "node:url";

const script = fileURLToPath(new URL("./remote-deploy.sh", import.meta.url));
const revision = "a".repeat(40);
const image = (digit) => "sha256:" + digit.repeat(64);

function deploy(t, fault = "", { bootstrap = false, environment = "staging" } = {}) {
  const base = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-deploy-test-"));
  t.after(() => fs.rmSync(base, { recursive: true, force: true }));
  for (const name of ["bin", "tags", "active", "sources/everprop-api/database/schema/forward"]) {
    fs.mkdirSync(path.join(base, name), { recursive: true });
  }
  const set = (name, value, options) => fs.writeFileSync(path.join(base, name), value, options);
  set("sources/everprop-api/database/schema/forward/2026-12-21.001_visit.sql", "INSERT INTO schema_versions VALUES ('example');\n");
  const archive = path.join(base, "code.tar");
  const tar = spawnSync("tar", ["-cf", archive, "-C", path.join(base, "sources"), "."], { encoding: "utf8" });
  assert.equal(tar.status, 0, tar.stderr);
  set("bin/id", "#!/bin/sh\necho 0\n", { mode: 0o700 });
  set("bin/sleep", "#!/bin/sh\nexit 0\n", { mode: 0o700 });
  set("bin/curl", "#!/bin/sh\nexit 0\n", { mode: 0o700 });
  set("bin/docker", `#!/usr/bin/env bash
set -eu
printf '%s\n' "$*" >> "$BASE/docker.log"
name=\${!#}
case "$1/$2" in
  image/ls) if [[ -f "$BASE/tags/$name" ]]; then cat "$BASE/tags/$name"; fi ;;
  image/inspect)
    [[ -f "$BASE/tags/$name" ]] || exit 1
    if [[ "$*" == *org.opencontainers.image.revision* ]]; then printf '%s\n' old; else cat "$BASE/tags/$name"; fi ;;
  inspect/--type) printf 'true|'; cat "$BASE/active/\${name##*-}" ;;
  exec/"$IMAGE_PREFIX-mysql") printf '2026-12-21.001\n' ;;
  exec/"$IMAGE_PREFIX-api") exit 0 ;;
  exec/"$IMAGE_PREFIX-panel")
    [[ "$DEPLOY_TEST_FAULT" != panel-health || $(cat "$BASE/active/panel") != '${image("4")}' ]] || exit 1 ;;
  *)
    if [[ $1 == tag ]]; then
      old=$2
      if [[ "$old" != sha256:* ]]; then old=$(cat "$BASE/tags/$old"); fi
      printf '%s\n' "$old" > "$BASE/tags/$3"
    elif [[ $1 == compose ]]; then
      while [[ $1 != up ]]; do shift; done
      shift 4
      for service; do
        target=$service
        if [[ $service == worker ]]; then target=api; fi
        wanted=$(cat "$BASE/tags/$IMAGE_PREFIX-$target:current")
        if [[ "$DEPLOY_TEST_FAULT" == rollback-api && $service == api && "$wanted" == '${image("1")}' ]]; then exit 1; fi
        if [[ "$DEPLOY_TEST_FAULT" == old-ready && $service == api && "$wanted" == '${image("3")}' ]]; then exit 1; fi
        if [[ "$DEPLOY_TEST_FAULT" != stale-worker || $service != worker || "$wanted" != '${image("3")}' ]]; then
          printf '%s\n' "$wanted" > "$BASE/active/$service"
        fi
        if [[ "$DEPLOY_TEST_FAULT" == partial && $service == api && "$wanted" == '${image("3")}' ]]; then exit 1; fi
        if [[ "$DEPLOY_TEST_FAULT" == rollback-api && $service == panel && "$wanted" == '${image("4")}' ]]; then exit 1; fi
      done
    else
      exit 2
    fi ;;
esac
`, { mode: 0o700 });
  const prefix = environment === "staging" ? "everprop-staging" : "everprop";
  for (const [component, old, next, rollback] of [["api", "1", "3", "5"], ["panel", "2", "4", "6"]]) {
    set(`tags/${prefix}-${component}:${revision}`, image(next));
    if (bootstrap) continue;
    set(`tags/${prefix}-${component}:current`, image(old));
    set(`tags/${prefix}-${component}:rollback`, image(rollback));
    set(`active/${component}`, image(old));
    set(`REVISION.${component}`, `before-${component}\n`);
  }
  if (!bootstrap) set("active/worker", image("1"));
  const result = spawnSync("bash", [script, "deploy", archive, revision, "all"], {
    env: { ...process.env, PATH: path.join(base, "bin") + path.delimiter + process.env.PATH, BASE: base,
      DEPLOY_ENV: environment, IMAGE_PREFIX: prefix, DEPLOY_TEST_FAULT: fault, SKIP_BUILD: "1", REQUIRE_BACKUP: "0" },
    encoding: "utf8",
  });
  return { ...result, get: (name) => fs.readFileSync(path.join(base, name), "utf8").trim(), prefix };
}

test("a healthy staging deploy updates all three containers and records the two revisions", (t) => {
  const run = deploy(t);
  assert.equal(run.status, 0, run.stderr);
  assert.deepEqual(["api", "worker", "panel"].map((s) => run.get(`active/${s}`)), [image("3"), image("3"), image("4")]);
  assert.deepEqual([run.get("REVISION.api"), run.get("REVISION.panel")], [revision, revision]);
  assert.equal(run.get(`tags/${run.prefix}-api:rollback`), image("1"));
  assert.match(run.get("deploys.log"), /deploy all .* ok$/);
});

for (const fault of ["panel-health", "partial", "old-ready", "stale-worker"]) {
  test(`staging recovers the previous group after ${fault}`, (t) => {
    const run = deploy(t, fault);
    assert.equal(run.status, 1, run.stdout);
    assert.deepEqual(["api", "worker", "panel"].map((s) => run.get(`active/${s}`)), [image("1"), image("1"), image("2")]);
    assert.deepEqual([run.get("REVISION.api"), run.get("REVISION.panel")], ["before-api", "before-panel"]);
    assert.equal(run.get(`tags/${run.prefix}-api:rollback`), image("5"));
    assert.equal(run.get(`tags/${run.prefix}-panel:rollback`), image("6"));
    assert.match(run.get("deploys.log"), /FALLO-rollback$/);
  });
}

test("staging tries the panel recovery even if restoring the backend fails", (t) => {
  const run = deploy(t, "rollback-api");
  assert.equal(run.status, 1, run.stdout);
  assert.equal(run.get("active/api"), image("3"));
  assert.equal(run.get("active/panel"), image("2"));
  assert.equal(run.get(`tags/${run.prefix}-api:rollback`), image("1"));
  assert.equal(run.get(`tags/${run.prefix}-panel:rollback`), image("2"));
  assert.match(run.get("deploys.log"), /FALLO-recuperacion-incompleta$/);
});

test("first staging setup and the production path retain individual service activation", (t) => {
  for (const run of [deploy(t, "", { bootstrap: true }), deploy(t, "", { environment: "production" })]) {
    assert.equal(run.status, 0, run.stderr);
    assert.deepEqual(["api", "worker", "panel"].map((s) => run.get(`active/${s}`)), [image("3"), image("3"), image("4")]);
    assert.doesNotMatch(run.get("docker.log"), /--no-deps api worker panel/);
  }
});
