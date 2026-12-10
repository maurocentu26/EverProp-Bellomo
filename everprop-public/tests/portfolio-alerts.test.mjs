import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
function loader(respond) {
  const scope = { exports: {}, require: () => ({ apiFetch: respond }) };
  vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/lib/portfolio-alerts.ts', import.meta.url), 'utf8'), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
  }).outputText, scope);
  return scope.exports.loadExpiringPortfolio;
}
test('EVP-233 reads all pages of server-authorized expiring portfolio', async () => {
  const calls = [];
  const load = loader(async path => {
    calls.push(path);
    return calls.length === 1 ? { data: [{ lead_id: 'a' }], meta: { next_page: 2 } } : { data: [{ lead_id: 'b' }], meta: { next_page: null } };
  });
  assert.deepEqual(Array.from(await load(), row => row.lead_id), ['a', 'b']);
  assert.deepEqual(calls, ['/api/v1/admin/portfolio?status=EXPIRING&page=1', '/api/v1/admin/portfolio?status=EXPIRING&page=2']);
});
test('EVP-233 rejects repeated pagination instead of looping forever', async () => {
  const load = loader(async () => ({ data: [], meta: { next_page: 1 } }));
  await assert.rejects(load(), /página inválida/);
});
test('EVP-233 does not convert an unavailable portfolio into an empty success', async () => {
  const load = loader(async () => { throw new Error('API unavailable'); });
  await assert.rejects(load(), /API unavailable/);
});
