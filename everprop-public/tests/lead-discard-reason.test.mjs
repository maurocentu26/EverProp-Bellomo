import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';

// EVP-235: a lead never reaches Descartado without a reason from the closed list.
const read = path => fs.readFileSync(new URL(path, import.meta.url), 'utf8');
const strings = new Proxy({}, { get: (_, key) => key });
function load(path, context) {
  vm.runInNewContext(ts.transpileModule(read(path), { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2022 } }).outputText, context);
  return context.exports;
}
const lib = load('../src/lib/lead-discard-reason.ts', { exports: {} });

test('EVP-235 the panel offers exactly the API reasons, in the same order', () => {
  const php = read('../../everprop-api/app/Domain/CRM/Support/LeadDiscardReason.php');
  const api = [...php.matchAll(/'([A-Z_]+)' => '([^']+)'/g)].map(([, code, label]) => ({ code, label }));
  assert.equal(api.length, 5);
  assert.deepEqual(Array.from(lib.DISCARD_REASONS, ({ code, label }) => ({ code, label })), api);
});

test('EVP-235 a listed reason is required and Otro needs its text', () => {
  assert.equal(lib.discardReasonError({ code: '', detail: '' }), 'Elegí el motivo del descarte.');
  assert.equal(lib.discardReasonError({ code: 'NOT_A_REASON', detail: 'x' }), 'Elegí el motivo del descarte.');
  assert.equal(lib.discardReasonError({ code: 'OTHER', detail: '   ' }), 'Escribí el motivo del descarte.');
  assert.equal(lib.discardReasonError({ code: 'OTHER', detail: 'x'.repeat(401) }), 'El motivo no puede superar 400 caracteres.');
  assert.equal(lib.discardReasonError({ code: 'OTHER', detail: 'Se mudó a Salta' }), null);
  assert.equal(lib.discardReasonError({ code: 'COMPETITOR', detail: '' }), null);
  // Same text the API stores in lost_reason.
  assert.equal(lib.discardReasonText({ code: 'OTHER', detail: '  Se mudó a Salta ' }), 'Otro: Se mudó a Salta');
  assert.equal(lib.discardReasonText({ code: 'NO_INSTALLMENT', detail: 'ignorado' }), 'No llega a la cuota');
});

test('EVP-235 the API client sends the reason and reads it back', async () => {
  const requests = [];
  const api = load('../src/lib/everprop-api.ts', {
    exports: {}, process: { env: {} }, URL, Headers, Event, DOMException, AbortSignal, document: { cookie: '' },
    window: { location: { origin: 'http://localhost:3000' }, dispatchEvent() {} },
    fetch: async (url, init) => {
      const body = init?.body ? JSON.parse(init.body) : null;
      requests.push(body);
      return { ok: true, status: 200, json: async () => (body?.phone ? { data: { id: 'lead-b', name: 'Beto', stage: 'LOST', lost_reason: 'Compró en la competencia', property_ids: [] } }
        : body ? { status: 'updated', version: 2 } : { data: { id: 'lead-a', name: 'Ana', stage: 'LOST', lost_reason: 'Otro: Se mudó', property_ids: [] } }) };
    },
    require() { throw Error('Unexpected runtime import'); },
  });

  await api.updateEverpropLead('lead-a', { stage: 'LOST', lostReason: { code: 'OTHER', detail: ' Se mudó ' } });
  assert.deepEqual(requests.at(-1), { stage: 'LOST', lost_reason: 'OTHER', lost_reason_detail: 'Se mudó' });
  await api.updateEverpropLead('lead-a', { stage: 'LOST', lostReason: { code: 'COMPETITOR', detail: 'ignorado' } });
  assert.deepEqual(requests.at(-1), { stage: 'LOST', lost_reason: 'COMPETITOR', lost_reason_detail: null });
  await api.updateEverpropLead('lead-a', { stage: 'NEW' });
  assert.deepEqual(requests.at(-1), { stage: 'NEW' }, 'no reason fields outside a discard');

  const created = await api.createEverpropLead({ name: 'Beto', phone: '3415550100', stage: 'LOST', lostReason: { code: 'COMPETITOR', detail: '' } });
  assert.equal(requests.at(-1).lost_reason, 'COMPETITOR');
  assert.equal(created.lostReason, 'Compró en la competencia');
  assert.equal((await api.loadEverpropLeadById('lead-a')).lostReason, 'Otro: Se mudó');
});

function stageModal(props) {
  const state = [];
  let cursor = 0;
  const jsx = (type, p) => ({ type, props: p });
  const { LeadStageUpdateModal } = load('../src/components/admin/LeadStageUpdateModal.tsx', {
    exports: {}, console,
    require: name => ({
      react: { useState: initial => { const i = cursor++; if (!(i in state)) state[i] = initial; return [state[i], value => { state[i] = value; }]; } },
      'react/jsx-runtime': { jsx, jsxs: jsx },
      '@/lib/utils': { cn: (...args) => args.filter(Boolean).join(' ') },
      '@/lib/lead-discard-reason': lib,
    })[name] ?? strings,
  });
  const confirmed = [];
  const render = () => { cursor = 0; return LeadStageUpdateModal({ open: true, leadName: 'Ana', onClose() {}, onConfirm: async (...args) => { confirmed.push(args); }, ...props }); };
  const text = node => node == null ? '' : ['string', 'number'].includes(typeof node) ? String(node) : Array.isArray(node) ? node.map(text).join(' ') : text(node.props?.children);
  const find = (node, predicate) => {
    if (!node || typeof node !== 'object') return undefined;
    if (!Array.isArray(node) && predicate(node)) return node;
    for (const child of Array.isArray(node) ? node : [node.props?.children]) { const found = find(child, predicate); if (found) return found; }
    return undefined;
  };
  const option = title => find(render(), node => node.type === 'button' && text(node).includes(title));
  const fields = () => find(render(), node => node.type === 'DiscardReasonFields');
  const save = () => find(render(), node => node.type === 'Button' && text(node).includes('Actualizar Etapa')).props.onClick();
  return { option, fields, save, confirmed };
}

test('EVP-235 the stage modal offers Descartado and confirms it only with a reason', async () => {
  const modal = stageModal({ currentStage: 'contacted' });
  assert.equal(modal.fields(), undefined);
  modal.option('Descartado').props.onClick();
  assert.ok(modal.fields(), 'choosing Descartado shows the reasons');

  await modal.save();
  assert.equal(modal.confirmed.length, 0);
  assert.equal(modal.fields().props.error, 'Elegí el motivo del descarte.');
  modal.fields().props.onChange({ code: 'OTHER', detail: ' ' });
  await modal.save();
  assert.equal(modal.confirmed.length, 0);
  assert.equal(modal.fields().props.error, 'Escribí el motivo del descarte.');

  modal.fields().props.onChange({ code: 'OTHER', detail: ' Se mudó a Salta ' });
  await modal.save();
  assert.equal(modal.confirmed.length, 1);
  assert.equal(modal.confirmed[0][0], 'discarded');
  assert.deepEqual({ ...modal.confirmed[0][1] }, { code: 'OTHER', detail: 'Se mudó a Salta' });
});

test('EVP-235 other stages and an already discarded lead need no reason', async () => {
  const advancing = stageModal({ currentStage: 'contacted' });
  advancing.option('En Negociación').props.onClick();
  assert.equal(advancing.fields(), undefined);
  await advancing.save();
  assert.deepEqual(advancing.confirmed.map(([stage, reason]) => [stage, reason]), [['negotiation', undefined]]);

  const discarded = stageModal({ currentStage: 'discarded' });
  assert.equal(discarded.fields(), undefined);
  await discarded.save();
  assert.deepEqual(discarded.confirmed.map(([stage, reason]) => [stage, reason]), [['discarded', undefined]]);
});

test('EVP-235 every place that discards asks for the reason and sends it', () => {
  // One-click stage changes (kanban, leads table, Mi día) open the reason dialog first; cancelling changes nothing.
  for (const path of ['../src/components/admin/LeadKanban.tsx', '../src/app/admin/leads/page.tsx', '../src/components/admin/advisor/AdvisorCockpit.tsx']) {
    const source = read(path);
    assert.match(source, /await askDiscardReason\(/, path);
    assert.match(source, /if \(lostReason === null\) return;/, path);
    assert.match(source, /\{discardReasonDialog\}/, path);
    assert.match(source, /\.\.\.\(lostReason \? \{ lostReason \} : \{\}\)/, path);
  }
  // The lead page: the stage modal brings the reason, and the page shows it.
  const detail = read('../src/components/admin/LeadDetailView.tsx');
  assert.match(detail, /stage: stageApiMap\[newStage\] \|\| "CONTACTED", \.\.\.\(lostReason \? \{ lostReason \} : \{\}\)/);
  assert.match(detail, /Motivo del descarte:<\/span> \{lead\.lostReason\}/);
  // Create and edit form.
  const form = read('../src/components/admin/NewLeadForm.tsx');
  assert.equal(form.match(/\.\.\.\(needsDiscardReason \? \{ lostReason: discardReason \} : \{\}\)/g)?.length, 2, 'create and edit send it');
  // The profile editor does not offer Descartado, so it cannot discard at all.
  assert.doesNotMatch(read('../src/components/admin/LeadProfileEditor.tsx'), /value="discarded"/);
});
