import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const selector = fileURLToPath(new URL("./staging-gemini-widget-selection.sh", import.meta.url));
const revision = "a".repeat(40);

function shell(code, ...args) {
  const result = spawnSync("bash", ["-c", 'source "$1"; shift; ' + code, "qa", selector, ...args], { encoding: "utf8" });
  assert.equal(result.error, undefined);
  return result;
}

test("batch selectors are order-independent and leave zero-provider proofs separate", () => {
  const key = (list) => shell('qa_widget_selection "$1" "$2" && printf "%s" "$qa_marker"', list, revision);
  const first = key("batch:WIDGET-02,WIDGET-03");
  assert.equal(first.status, 0);
  assert.equal(first.stdout, key("batch:WIDGET-03,WIDGET-02").stdout);
  for (const invalid of ["batch:FAIL-011,WIDGET-02", "batch:WIDGET-02,FAIL-020", "batch:WIDGET-02, WIDGET-03"]) {
    assert.equal(key(invalid).status, 1);
  }
});

test("a case cannot charge again after a legacy or batch attempt, while a proven skipped case can run", (t) => {
  const root = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-qa-registry-"));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const work = path.join(root, revision);
  const attempt = path.join(work, "attempt.Test0001");
  fs.mkdirSync(attempt, { recursive: true, mode: 0o700 });
  const reserved = (id) => shell('qa_case_reserved "$1" "$2" "$3"', root, revision, id).status === 0;
  assert.equal(reserved("WIDGET-01"), false);
  fs.writeFileSync(path.join(root, `paid-attempt-${revision}`), attempt, { mode: 0o600 });
  assert.equal(reserved("WIDGET-01"), true);
  const key = shell('qa_widget_selection "$1" "$2" && printf "%s" "$qa_marker"', "batch:WIDGET-02,WIDGET-03", revision).stdout;
  fs.writeFileSync(path.join(work, key), attempt, { mode: 0o600 });
  assert.equal(reserved("WIDGET-02"), true);
  fs.writeFileSync(path.join(attempt, "selected-cases"), "WIDGET-02\nWIDGET-03\n", { mode: 0o600 });
  assert.equal(reserved("WIDGET-02"), true);
  assert.equal(reserved("WIDGET-04"), false);
  fs.writeFileSync(path.join(attempt, "unstarted-cases"), "WIDGET-03\n", { mode: 0o600 });
  assert.equal(reserved("WIDGET-03"), false);
  assert.equal(reserved("WIDGET-02"), true);
});
