import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, mkdirSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { checkBranch } from './check-pr-policy.mjs';

test('develop keeps the existing ticket formats and main exception', () => {
  for (const head of ['main', 'ticket/EVP-14-feriados', 'ticket/EVP-L01-copiloto', 'ticket/EVP-0.1-reglas']) checkBranch('develop', head);
  for (const head of ['develop', 'feature/foo', 'ticket/EVP-14', 'release/1.0']) assert.throws(() => checkBranch('develop', head));
});

test('main accepts release/hotfix only and rejects direct develop/ticket PRs', () => {
  for (const head of ['release/1.0.0', 'hotfix/arreglar-login']) checkBranch('main', head);
  for (const head of ['develop', 'main', 'ticket/EVP-17-reglas', 'release/', 'hotfix/']) assert.throws(() => checkBranch('main', head));
});

test('EVP-191: a release to main may carry the AI/conversations module (only the branch name is checked)', () => {
  const policy = fileURLToPath(new URL('./check-pr-policy.mjs', import.meta.url));
  const out = execFileSync(process.execPath, [policy], {
    env: { ...process.env, BASE: 'main', HEAD: 'release/evp-191-ia-conversaciones', PR_TREE: 'ignored' }, encoding: 'utf8',
  });
  assert.match(out, /OK: release\/evp-191-ia-conversaciones → main/);
});

test('trusted policy rejects a PR even when its own script always succeeds', () => {
  const cwd = mkdtempSync(join(tmpdir(), 'evp17-untrusted-'));
  try {
    mkdirSync(join(cwd, '.github/scripts'), { recursive: true });
    writeFileSync(join(cwd, '.github/scripts/check-pr-policy.mjs'), 'process.exit(0);');
    const policy = fileURLToPath(new URL('./check-pr-policy.mjs', import.meta.url));
    assert.throws(() => execFileSync(process.execPath, [policy], {
      cwd, env: { ...process.env, BASE: 'main', HEAD: 'develop' }, stdio: 'pipe',
    }), (error) => error.status === 1 && /main solo admite/.test(String(error.stderr)));
  } finally {
    rmSync(cwd, { recursive: true, force: true });
  }
});
