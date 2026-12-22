import assert from "node:assert/strict";
import { spawnSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { test } from "node:test";
import { fileURLToPath } from "node:url";

const encryptScript = fileURLToPath(new URL("./staging-gemini-review-cms.sh", import.meta.url));

test("QA reports decrypt only with a matching key and intact ciphertext", (t) => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), "everprop-review-cms-"));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));

  function makeRecipient(name) {
    const cert = path.join(dir, `${name}.pem`);
    const key = path.join(dir, `${name}.key`);
    const result = spawnSync("openssl", [
      "req", "-x509", "-newkey", "rsa:2048", "-noenc", "-days", "1",
      "-subj", `/CN=${name}`, "-keyout", key, "-out", cert, "-batch",
    ]);
    assert.equal(result.status, 0, result.stderr.toString());
    return { cert, key };
  }

  function decrypt(input, { cert, key }) {
    return spawnSync("openssl", [
      "cms", "-decrypt", "-binary", "-inform", "DER", "-recip", cert, "-inkey", key,
    ], { input });
  }

  const reviewer = makeRecipient("reviewer");
  const other = makeRecipient("other");
  const report = Buffer.from("Informe sintético privado\0\xff\n".repeat(256));
  const encrypted = spawnSync("bash", [encryptScript, reviewer.cert], { input: report });
  assert.equal(encrypted.status, 0, encrypted.stderr.toString());
  assert.equal(encrypted.stdout.includes("Informe sintético privado"), false);

  const decrypted = decrypt(encrypted.stdout, reviewer);
  assert.equal(decrypted.status, 0, decrypted.stderr.toString());
  assert.deepEqual(decrypted.stdout, report);
  assert.notEqual(decrypt(encrypted.stdout, other).status, 0);

  const modified = Buffer.from(encrypted.stdout);
  modified[Math.floor(modified.length / 2)] ^= 1;
  assert.notEqual(decrypt(modified, reviewer).status, 0);

  const invalid = spawnSync("bash", [encryptScript, path.join(dir, "missing.pem")], { input: report });
  assert.equal(invalid.status, 1);
  assert.equal(invalid.stdout.length, 0);
});

test("the export checks the recipient before writing to the VPS and uploads ciphertext", () => {
  const workflow = fs.readFileSync(new URL("../../.github/workflows/deploy-vps.yml", import.meta.url), "utf8");
  const upload = workflow.slice(workflow.indexOf("- name: Subir artefactos"));
  const checkAt = upload.indexOf("bash deploy/vps/staging-gemini-review-cms.sh");
  assert.ok(checkAt > 0 && checkAt < upload.indexOf("rm -rf"));
  assert.match(upload, /scp .*\$DEST:\$WORK\/review\.tar\.gz\.cms" \/tmp\/artifacts\/review\.tar\.gz\.cms/);
  assert.match(upload, /path: \/tmp\/artifacts\/review\.tar\.gz\.cms\n/);
  assert.doesNotMatch(upload, /\/review\.tar\.gz(?=[\s"'])/);

  const report = fs.readFileSync(new URL("./staging-gemini-widget-report.sh", import.meta.url), "utf8");
  assert.match(report, /tar .* -czf - .* \|\n\s+bash .*staging-gemini-review-cms\.sh/);
  assert.match(report, /install .*"\$destination\/review\.tar\.gz\.cms"/);
});
