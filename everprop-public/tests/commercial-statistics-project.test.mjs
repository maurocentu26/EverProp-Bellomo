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

test('project, advisor, stage and dates are sent together without a tenant override', async () => {
  let url;
  const client = load('lib/commercial-statistics-api.ts', { '@/lib/everprop-api': { apiFetch: async value => { url = value; return { data: {} }; } } });
  await client.loadCommercialStatistics(
    { from: '2026-11-01', to: '2026-11-30', advisor: 'advisor-id', projectId: 'project-id', stage: 'CONTACTED', allTime: false },
    new AbortController().signal,
  );
  const query = new URL(url, 'https://example.invalid').searchParams;
  assert.equal(query.get('project_id'), 'project-id');
  assert.equal(query.get('advisor'), 'advisor-id');
  assert.equal(query.get('stage'), 'CONTACTED');
  assert.equal(query.get('from'), '2026-11-01');
  assert.equal(query.get('to'), '2026-11-30');
  assert.equal(query.has('all_time'), false);
  assert.equal(query.has('tenant_id'), false);
});

test('filters without stage or allTime (older callers) still send dates and project', async () => {
  let url;
  const client = load('lib/commercial-statistics-api.ts', { '@/lib/everprop-api': { apiFetch: async value => { url = value; return { data: {} }; } } });
  await client.loadCommercialStatistics({ from: '2026-11-01', to: '2026-11-30', advisor: 'advisor-id', projectId: 'project-id' }, new AbortController().signal);
  const query = new URL(url, 'https://example.invalid').searchParams;
  assert.equal(query.get('project_id'), 'project-id');
  assert.equal(query.get('advisor'), 'advisor-id');
  assert.equal(query.get('from'), '2026-11-01');
  assert.equal(query.get('to'), '2026-11-30');
  assert.equal(query.has('stage'), false);
  assert.equal(query.has('tenant_id'), false);
});

test('all-time mode omits from and to and sends all_time=1 without tenant override', async () => {
  let url;
  const client = load('lib/commercial-statistics-api.ts', { '@/lib/everprop-api': { apiFetch: async value => { url = value; return { data: {} }; } } });
  await client.loadCommercialStatistics(
    { from: '2026-11-01', to: '2026-11-30', advisor: '', projectId: 'project-id', stage: 'NEGOTIATION', allTime: true },
    new AbortController().signal,
  );
  const query = new URL(url, 'https://example.invalid').searchParams;
  assert.equal(query.get('all_time'), '1');
  assert.equal(query.get('project_id'), 'project-id');
  assert.equal(query.get('stage'), 'NEGOTIATION');
  assert.equal(query.has('from'), false);
  assert.equal(query.has('to'), false);
  assert.equal(query.has('tenant_id'), false);
});

test('preview data responds to project, stage and allTime and exposes current portfolio, in_portfolio and conversations', () => {
  const { loadSampleCommercialStatistics } = load('data/statistics-sample.ts');
  const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Argentina/Buenos_Aires', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
  const filters = { from: today, to: today, advisor: '', projectId: '', stage: '', allTime: false };
  const all = loadSampleCommercialStatistics(filters).data;
  const one = loadSampleCommercialStatistics({ ...filters, projectId: 'stats-colinas-2' }).data;
  const byStage = loadSampleCommercialStatistics({ ...filters, projectId: 'stats-colinas-2', stage: 'CONTACTED' }).data;
  const full = loadSampleCommercialStatistics({ ...filters, projectId: 'stats-colinas-2', allTime: true }).data;

  assert.equal(one.project_options.length, 3);
  assert.equal(one.stage_options.length, 7);
  assert.ok(one.total.leads <= all.total.leads);
  assert.equal(one.total.active + one.total.won + one.total.lost, one.total.leads);
  assert.equal(typeof one.total.in_portfolio, 'number');
  assert.ok(one.total.answered <= one.total.conversations && one.total.resolved <= one.total.conversations);
  assert.ok(byStage.total.conversations <= one.total.conversations);
  assert.ok(one.current.total_leads >= one.total.leads);
  assert.equal(one.current.active + one.current.won + one.current.lost, one.current.total_leads);
  assert.equal(byStage.current.won, 0);
  assert.equal(byStage.current.lost, 0);
  assert.equal(full.all_time, true);
  assert.equal(full.series.length, 90);
});

test('project selections coexist with advisor and stage and use repeated API parameters', async () => {
  let url;
  const client = load('lib/commercial-statistics-api.ts', { '@/lib/everprop-api': { apiFetch: async value => { url = value; return { data: {} }; } } });
  await client.loadCommercialStatistics(
    { from: '2026-11-01', to: '2026-11-30', advisor: 'advisor-id', projectIds: ['project-a', 'project-b'], withoutProject: true, stage: 'NEW' },
    new AbortController().signal,
  );
  const query = new URL(url, 'https://example.invalid').searchParams;
  assert.deepEqual(query.getAll('project_ids[]'), ['project-a', 'project-b']);
  assert.equal(query.get('without_project'), '1');
  assert.equal(query.get('advisor'), 'advisor-id');
  assert.equal(query.get('stage'), 'NEW');
  assert.equal(query.get('project_id'), null);
});

test('project URL filters round trip and reset while preserving other query parameters', () => {
  const { readStatisticsProjects, writeStatisticsProjects } = load('lib/commercial-statistics-api.ts');
  const params = new URLSearchParams('view=tabla&project_id=legacy&without_project=1');
  assert.equal(readStatisticsProjects(params).projectIds[0], 'legacy');
  writeStatisticsProjects(params, { projectIds: ['a', 'b'], withoutProject: true });
  assert.deepEqual(params.getAll('project_ids[]'), ['a', 'b']);
  assert.equal(params.get('view'), 'tabla');
  assert.equal(params.has('project_id'), false);
  assert.equal(readStatisticsProjects(params).withoutProject, true);
  writeStatisticsProjects(params, { projectIds: [], withoutProject: false });
  assert.equal(params.toString(), 'view=tabla');
});

test('mock project groups overlap without duplicating and Sin proyecto can be combined', () => {
  const client = load('lib/commercial-statistics-api.ts');
  const { loadSampleCommercialStatistics } = load('data/statistics-sample.ts', { '@/lib/commercial-statistics-api': client });
  const filters = { from: '', to: '', advisor: '', allTime: true };
  const summary = (projectIds, withoutProject = false) => loadSampleCommercialStatistics({ ...filters, projectIds, withoutProject }).data;
  const first = summary(['stats-colinas-2']);
  const second = summary(['stats-loteo-san-pablo']);
  const both = summary(['stats-colinas-2', 'stats-loteo-san-pablo']);
  const none = summary([], true);
  const bothPlusNone = summary(['stats-colinas-2', 'stats-loteo-san-pablo'], true);
  assert.ok(both.total.leads > first.total.leads && both.total.leads > second.total.leads);
  assert.ok(both.total.leads < first.total.leads + second.total.leads);
  assert.ok(none.total.leads > 0);
  assert.equal(bothPlusNone.total.leads, both.total.leads + none.total.leads);
  assert.equal(bothPlusNone.total.conversations, both.total.conversations + none.total.conversations);
  assert.equal(both.series.reduce((sum, row) => sum + row.leads, 0), both.total.leads);
});
