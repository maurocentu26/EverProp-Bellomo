import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';

const read = file => fs.readFileSync(new URL(`../src/${file}`, import.meta.url), 'utf8');
function run(source, dependencies = {}) {
  const context = { exports: {}, URLSearchParams, Date, Intl, require: key => dependencies[key] ?? {} };
  const compilerOptions = { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX };
  vm.runInNewContext(ts.transpileModule(source, { compilerOptions }).outputText, context);
  return context.exports;
}

test('EVP-304 origins travel as source_channels[] with the other filters and round trip in the URL', async () => {
  let url;
  const client = run(read('lib/commercial-statistics-api.ts'), { '@/lib/everprop-api': { apiFetch: async value => { url = value; return { data: {} }; } } });
  await client.loadCommercialStatistics({ from: '2026-11-01', to: '2026-11-30', advisor: 'a', stage: 'NEW', projectIds: ['p'], sources: ['WHATSAPP', 'WALK_IN'] }, new AbortController().signal);
  const query = new URL(url, 'https://example.invalid').searchParams;
  assert.deepEqual(query.getAll('source_channels[]'), ['WHATSAPP', 'WALK_IN']);
  assert.deepEqual([query.get('advisor'), query.get('stage'), query.getAll('project_ids[]').join()], ['a', 'NEW', 'p']);
  assert.equal(query.has('tenant_id'), false);

  const params = new URLSearchParams('view=tabla&source_channels[]=MANUAL&source_channels[]=MANUAL');
  assert.deepEqual([...client.readStatisticsSources(params)], ['MANUAL']);
  client.writeStatisticsSources(params, []);
  assert.equal(params.toString(), 'view=tabla');
});

test('EVP-304 the legend names a complete group once and never hides a selection', () => {
  const { statisticsSourceLabel } = run(read('components/admin/statistics/StatisticsSourceFilter.tsx'));
  const options = [['WHATSAPP', 'WhatsApp', 'Redes sociales'], ['INSTAGRAM', 'Instagram', 'Redes sociales'], ['WEB_FORM', 'Formulario web', 'Web'], ['WALK_IN', 'Presencial', null]]
    .map(([code, name, group]) => ({ code, name, group }));
  assert.equal(statisticsSourceLabel([], options), 'Todos los orígenes');
  assert.equal(statisticsSourceLabel(['INSTAGRAM', 'WHATSAPP', 'WALK_IN'], options), 'Redes sociales, Presencial');
  assert.equal(statisticsSourceLabel(['INSTAGRAM', 'WEB_FORM'], options), 'Instagram, Formulario web');
  assert.equal(statisticsSourceLabel(['PORTAL'], options), 'Origen sin leads');
});

test('EVP-304 preview splits every figure by origin without losing or repeating leads', () => {
  const { loadSampleCommercialStatistics } = run(read('data/statistics-sample.ts'));
  const load = (sources, more = {}) => loadSampleCommercialStatistics({ from: '', to: '', advisor: '', allTime: true, sources, ...more }).data;
  const all = load([]);
  const codes = all.source_options.map(option => option.code);
  assert.ok(codes.includes('WALK_IN') && codes.includes('MANUAL'));
  const parts = codes.map(code => load([code]));
  assert.ok(parts.every(part => part.total.leads > 0 && part.source_options.length === codes.length));
  for (const pick of [data => data.total.leads, data => data.total.conversations, data => data.current.total_leads, data => data.table.new_leads_by_advisor.total]) {
    assert.equal(parts.reduce((sum, part) => sum + pick(part), 0), pick(all));
  }
  assert.equal(load(['WHATSAPP', 'INSTAGRAM']).total.leads, parts[0].total.leads + parts[1].total.leads);
  assert.ok(load(['WALK_IN'], { projectIds: ['stats-colinas-2'], advisor: 'stats-sofia' }).total.leads < load(['WALK_IN']).total.leads);
});

test('EVP-304 "Presencial" is its own origin when reading, writing and choosing it; "Carga manual" keeps its code', () => {
  const source = read('lib/everprop-api.ts');
  const { leadOriginCode } = run(source.match(/const leadOriginCode = [^\n]+/)[0].replace('const', 'export const'));
  assert.equal(leadOriginCode('Presencial'), 'WALK_IN');
  assert.equal(leadOriginCode('Carga manual'), 'MANUAL');
  assert.match(source, /MANUAL: "Carga manual", WALK_IN: "Presencial" \}/);
  for (const file of ['NewLeadForm', 'LeadProfileEditor']) assert.match(read(`components/admin/${file}.tsx`), /ORIGINS = \[[^\]]*"Presencial"/);
  const page = read('app/admin/estadisticas/page.tsx');
  assert.match(page, /writeStatisticsSources\(url\.searchParams, next\.sources\)/);
  assert.match(page, /filters\.sources\.length > 0\) && <button/);
});
