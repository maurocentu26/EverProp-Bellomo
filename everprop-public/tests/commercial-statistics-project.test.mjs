import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';

function load(file, dependencies = {}) {
  const context = { exports: {}, URLSearchParams, Date, Intl, require: key => dependencies[key] };
  const source = fs.readFileSync(new URL(`../src/${file}`, import.meta.url), 'utf8');
  vm.runInNewContext(ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText, context);
  return context.exports;
}

test('project, advisor and dates are sent together without a tenant override', async () => {
  let url;
  const client = load('lib/commercial-statistics-api.ts', { '@/lib/everprop-api': { apiFetch: async value => { url = value; return { data: {} }; } } });
  await client.loadCommercialStatistics({ from: '2026-11-01', to: '2026-11-30', advisor: 'advisor-id', projectId: 'project-id' }, new AbortController().signal);
  const query = new URL(url, 'https://example.invalid').searchParams;
  assert.equal(query.get('project_id'), 'project-id');
  assert.equal(query.get('advisor'), 'advisor-id');
  assert.equal(query.get('from'), '2026-11-01');
  assert.equal(query.get('to'), '2026-11-30');
  assert.equal(query.has('tenant_id'), false);
});

test('preview data responds to project selection and keeps project options', () => {
  const { loadSampleCommercialStatistics } = load('data/statistics-sample.ts');
  const filters = { from: '2026-12-01', to: '2026-12-02', advisor: '', projectId: '' };
  const all = loadSampleCommercialStatistics(filters).data;
  const one = loadSampleCommercialStatistics({ ...filters, projectId: 'stats-colinas-2' }).data;
  assert.equal(one.project_options.length, 2);
  assert.ok(one.total.leads <= all.total.leads);
  assert.equal(one.total.active + one.total.won + one.total.lost, one.total.leads);
});
