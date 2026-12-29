import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
import { createRequire } from 'node:module';
const require = createRequire(import.meta.url);
const source = fs.readFileSync(new URL('../src/components/admin/NewLeadForm.tsx', import.meta.url), 'utf8');
// EVP-180: the real profile helpers (pure, no runtime imports), so the optional "Datos del cliente" block is exercised too.
const profileLib = { exports: {}, Date };
vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/lib/lead-extended-profile.ts', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText, profileLib);
const discardReasons = (() => { const context = { exports: {} }; vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/lib/lead-discard-reason.ts', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText, context); return context.exports; })();
function formView({ fail = false, dirty = false, props = {} } = {}) {
  const state = [], calls = [], errors = [];
  let cursor = 0, values = { name: 'Cliente ejemplo', phone: '3415550100', email: '', origin: 'WhatsApp', stage: 'new', priority: 'NORMAL', budget: '1200', currency: 'USD', notes: 'Consultar lote', agentId: 'a1' };
  const jsx = (type, props) => ({ type, props });
  const components = new Proxy({}, { get: (_, key) => key });
  let schema;
  const dependencies = {
    react: { useState: initial => { const index = cursor++; if (!(index in state)) state[index] = initial; return [state[index], value => { state[index] = value; }]; }, useEffect: () => {}, useMemo: fn => fn(), useRef: initial => { const index = cursor++; if (!(index in state)) state[index] = { current: initial }; return state[index]; } },
    'react/jsx-runtime': { jsx, jsxs: jsx },
    'react-hook-form': { Controller: 'Controller', useForm: () => ({ control: {}, register: () => ({}), watch: name => values[name], reset: data => { calls.push(['reset']); values = { ...data }; dirty = false; }, formState: { errors: {}, isDirty: dirty }, handleSubmit: (onValid, onError) => () => { const parsed = schema.safeParse(values); return parsed.success ? onValid(parsed.data) : onError({ phone: { message: 'Contacto inválido' } }); } }) },
    '@hookform/resolvers/zod': { zodResolver: value => { schema = value; } },
    zod: require('zod'),
    'next/navigation': { useRouter: () => ({ push: url => calls.push(['navigate', url]), refresh: () => {} }) },
    'next/link': { default: 'Link' },
    'lucide-react': components,
    sonner: { toast: { success: () => {}, error: message => errors.push(message) } },
    '@/hooks/use-current-session': { useCurrentSession: () => ({ user: { id: 'a1', name: 'Asesor ejemplo' }, isAdvisor: true }) },
    '@/hooks/use-lead-advisors': { useLeadAdvisors: () => ({ advisors: [], error: '' }) },
    '@/lib/data-mode': { isMockDataMode: false },
    '@/lib/utils': { cn: (...args) => args.filter(Boolean).join(' ') },
    '@/components/admin/LeadTable': { STAGE_LABELS: { new: { label: 'Nuevo' } } },
    '@/lib/lead-interests': { isProjectUnit: () => false },
    '@/lib/lead-extended-profile': profileLib.exports,
    '@/lib/everprop-api': { createEverpropLead: async data => { calls.push(['save', data]); if (fail) throw Error('Sin conexión'); return { id: 'created' }; },
      updateEverpropLead: async (id, data) => { calls.push(['update', id, data]); return {}; } },
    '@/lib/lead-discard-reason': discardReasons,
  };
  const context = { exports: {}, console: { error: () => {} }, Date, crypto: { randomUUID: () => "new-lead" }, require: name => dependencies[name] || components };
  vm.runInNewContext(ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2022 } }).outputText, context);
  const render = () => { cursor = 0; return context.exports.NewLeadForm(props); };
  const text = node => node == null ? '' : ['string', 'number'].includes(typeof node) ? String(node) : Array.isArray(node) ? node.map(text).join(' ') : text(node.props?.children);
  function find(node, predicate) {
    if (!node || typeof node !== 'object') return;
    if (!Array.isArray(node) && predicate(node)) return node;
    for (const child of Array.isArray(node) ? node : [node.props?.children]) { const result = find(child, predicate); if (result) return result; }
  }
  const submit = () => find(render(), node => node.type === 'form').props.onSubmit();
  const button = label => find(render(), node => node.type === 'Button' && text(node).includes(label));
  return { render, submit, button, text, find, calls, errors, getValues: () => values, setValues: data => { values = { ...values, ...data }; } };
}

test('EVP-69 clearing a draft requires confirmation and cancelling preserves it', () => {
  const view = formView({ dirty: true });
  const openDialog = () => view.find(view.render(), node => node.type === 'Dialog' && node.props.open);
  view.button('Limpiar formulario').props.onClick();
  assert.equal(view.calls.length, 0);
  assert.ok(openDialog());
  view.button('Seguir completando').props.onClick();
  assert.equal(openDialog(), undefined);
  assert.equal(view.getValues().name, 'Cliente ejemplo');
  assert.equal(view.getValues().notes, 'Consultar lote');
  view.button('Limpiar formulario').props.onClick();
  openDialog().props.onOpenChange(false);
  assert.equal(view.calls.length, 0);
  assert.equal(view.getValues().name, 'Cliente ejemplo');
  view.button('Limpiar formulario').props.onClick();
  view.button('Sí, limpiar formulario').props.onClick();
  assert.deepEqual(view.calls, [['reset']]);
  assert.equal(view.getValues().name, '');
  assert.equal(view.getValues().notes, '');
  assert.equal(openDialog(), undefined);
  assert.equal(view.button('Limpiar formulario').props.disabled, true);
});

test('EVP-69 clearing protects an interest selection even when form fields are clean', () => {
  const view = formView();
  const category = () => view.find(view.render(), node => node.type === 'button' && view.text(node).trim().startsWith('Loteos'));
  category().props.onClick();
  assert.equal(category().props['aria-pressed'], true);
  view.button('Limpiar formulario').props.onClick();
  assert.equal(view.calls.length, 0);
  view.button('Seguir completando').props.onClick();
  assert.equal(category().props['aria-pressed'], true);
  view.button('Limpiar formulario').props.onClick();
  view.button('Sí, limpiar formulario').props.onClick();
  assert.equal(category().props['aria-pressed'], false);
  assert.deepEqual(view.calls, [['reset']]);
});

test('EVP-69 validates contact, reviews every value, cancels without writing and confirms the reviewed data', async () => {
  const view = formView();
  view.setValues({ phone: '', email: '' });
  view.submit();
  assert.equal(view.find(view.render(), node => node.type === 'Dialog').props.open, false);
  assert.equal(view.calls.length, 0);
  view.setValues({ phone: '3415550100' });
  view.submit();
  const copy = view.text(view.render());
  for (const expected of ['Cliente ejemplo', '3415550100', 'WhatsApp', 'Nuevo', 'Asesor ejemplo', 'Normal', 'USD', '1.200', 'Consultar lote', 'Sin categoría', 'Sin activo nuevo seleccionado']) assert.ok(copy.includes(expected), expected);
  assert.equal(view.calls.length, 0);
  view.button('Volver a editar').props.onClick();
  assert.equal(view.find(view.render(), node => node.type === 'Dialog').props.open, false);
  view.submit();
  const confirm = view.button('Confirmar y guardar').props.onClick;
  const saving = confirm();
  await confirm();
  assert.equal(view.button('Guardando').props.disabled, true);
  await saving;
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(view.calls.filter(call => call[0] === 'save').length, 1);
  assert.equal(view.calls[0][1].name, 'Cliente ejemplo');
  assert.equal(view.calls[0][1].phone, '3415550100');
});

test('EVP-235 creating a discarded lead asks for the reason before the review and sends it', async () => {
  const view = formView();
  const fields = () => view.find(view.render(), node => node.type === 'DiscardReasonFields');
  const review = () => view.find(view.render(), node => node.type === 'Dialog' && node.props.open);
  assert.equal(fields(), undefined, 'no reason for a new lead');
  view.setValues({ stage: 'discarded' });
  assert.ok(fields(), 'Descartado shows the reasons');

  view.submit();
  assert.equal(review(), undefined);
  assert.equal(fields().props.error, 'Elegí el motivo del descarte.');
  fields().props.onChange({ code: 'OTHER', detail: '  ' });
  view.submit();
  assert.equal(review(), undefined);
  assert.equal(fields().props.error, 'Escribí el motivo del descarte.');

  fields().props.onChange({ code: 'OTHER', detail: 'Se mudó a Salta' });
  view.submit();
  assert.ok(view.text(review()).includes('Otro: Se mudó a Salta'), 'the review shows the reason');
  await view.button('Confirmar y guardar').props.onClick();
  await new Promise(resolve => setImmediate(resolve));
  const saved = view.calls.find(call => call[0] === 'save')[1];
  assert.equal(saved.stage, 'LOST');
  assert.deepEqual({ ...saved.lostReason }, { code: 'OTHER', detail: 'Se mudó a Salta' });
});

test('EVP-69 API failure leaves the review and draft available for retry', async () => {
  const view = formView({ fail: true });
  view.submit();
  view.button('Confirmar y guardar').props.onClick();
  await new Promise(resolve => setImmediate(resolve));
  assert.ok(view.errors.some(error => error.includes('Sin conexión')));
  assert.equal(view.find(view.render(), node => node.type === 'Dialog').props.open, true);
  assert.equal(view.button('Confirmar y guardar').props.disabled, false);
  assert.ok(view.text(view.render()).includes('Cliente ejemplo'));
  assert.equal(view.calls.some(call => call[0] === 'navigate'), false);
});

const dates = { exports: {}, Intl, Date };
vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/lib/lead-follow-up.ts', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS } }).outputText, dates);
test('EVP-69 dates use the Argentine weekday, day/month and 24-hour time across UTC midnight', () => {
  assert.equal(dates.exports.formatArgentinaDateTime('2026-10-27T13:00:00Z'), 'Martes 27/10, 10:00');
  assert.equal(dates.exports.formatArgentinaDateTime('2026-10-28T01:00:00Z'), 'Martes 27/10, 22:00');
  assert.equal(dates.exports.formatArgentinaDateTime('invalid'), 'Fecha inválida');
});

test('EVP-69 cancelling a visit identifies client, unit, contacts and Argentine date before writing', async () => {
  const state = [], calls = [];
  let cursor = 0;
  const jsx = (type, props) => ({ type, props });
  const components = new Proxy({}, { get: (_, key) => key });
  const dependencies = {
    react: { useState: initial => { const index = cursor++; if (!(index in state)) state[index] = initial; return [state[index], value => { state[index] = value; }]; }, useMemo: fn => fn(), useEffect: () => {}, useRef: () => ({ current: null }) },
    'react/jsx-runtime': { jsx, jsxs: jsx },
    'lucide-react': components,
    sonner: { toast: { success: () => {}, error: () => {} } },
    '@/lib/utils': { cn: (...args) => args.join(' ') },
    '@/lib/lead-follow-up': dates.exports,
  };
  const context = { exports: {}, Date, require: name => dependencies[name] || components };
  vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/components/admin/VisitManager.tsx', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX } }).outputText, context);
  const visit = { id: 'v1', leadName: 'Cliente ejemplo', scheduledAt: '2026-10-27T13:00:00Z', phone: '3415550100', email: 'cliente@example.test', propertyId: 'p1', notes: 'Consultar medidas', status: 'scheduled' };
  const render = () => { cursor = 0; return context.exports.default({ title: 'Visitas', subtitle: '', visits: [visit], propertyOptions: [{ id: 'p1', title: 'Lote 12' }], onSchedule: () => {}, onDelete: id => calls.push(id) }); };
  const text = node => node == null ? '' : typeof node === 'string' ? node : Array.isArray(node) ? node.map(text).join(' ') : text(node.props?.children);
  function find(node, predicate) { if (!node || typeof node !== 'object') return; if (!Array.isArray(node) && predicate(node)) return node; for (const child of Array.isArray(node) ? node : [node.props?.children]) { const found = find(child, predicate); if (found) return found; } }
  const button = label => find(render(), node => node.type === 'Button' && text(node).includes(label));
  button('Cancelar cita').props.onClick();
  assert.equal(calls.length, 0);
  const review = text(find(render(), node => node.type === 'DialogDescription'));
  for (const value of ['Cliente ejemplo', 'Martes 27/10, 10:00', '3415550100', 'cliente@example.test', 'Lote 12', 'Consultar medidas']) assert.ok(review.includes(value), value);
  button('Volver sin cancelar').props.onClick();
  assert.equal(calls.length, 0);
  button('Cancelar cita').props.onClick();
  await button('Sí, cancelar cita').props.onClick();
  assert.deepEqual(calls, ['v1']);
});

// EVP-262: the lead name is editable on edit and on "completar ficha"; the DNI locks once stored.
const editingLead = (documentNumber) => ({ id: 'lead-1', name: 'Cliente ejemplo', phone: '3415550100', email: '', origin: 'WhatsApp', stage: 'new', notes: '', agentId: 'a1',
  interests: [], propertyIds: [], unitIds: [], createdAt: '2026-12-01T12:00:00Z', profile: documentNumber ? { personal: { documentNumber } } : null });

test('EVP-262 editing a lead keeps the name editable and saves the new trimmed name', async () => {
  const view = formView({ props: { isEditing: true, initialLead: editingLead('30.123.456') } });
  const nameField = view.find(view.render(), node => node.type === 'Controller' && node.props.name === 'name');
  const nameInput = view.find(nameField.props.render({ field: { name: 'name', value: 'Cliente ejemplo' }, fieldState: { invalid: false } }), node => node.props?.id === 'lead-name');
  assert.ok(nameInput);
  assert.ok(!nameInput.props.disabled && !nameInput.props.readOnly);
  assert.equal(view.text(view.render()).includes('Bloqueado en edición'), false);
  view.setValues({ name: '  Nombre Nuevo  ' });
  view.submit();
  await view.button('Confirmar y guardar').props.onClick();
  await new Promise(resolve => setImmediate(resolve));
  const update = view.calls.find(call => call[0] === 'update');
  assert.ok(update, 'updateEverpropLead called');
  assert.equal(update[1], 'lead-1');
  assert.equal(update[2].name, 'Nombre Nuevo');
});

test('EVP-314 the edit form sends the origin only when it changed and locks the ones set by a channel', async () => {
  const saveWith = async (lead, values) => {
    const view = formView({ props: { isEditing: true, initialLead: lead } });
    view.setValues(values);
    view.submit();
    await view.button('Confirmar y guardar').props.onClick();
    await new Promise(resolve => setImmediate(resolve));
    return view.calls.find(call => call[0] === 'update')[2];
  };
  const instagram = { ...editingLead(null), origin: 'Instagram', originLocked: true };
  const untouched = await saveWith(instagram, { origin: 'Instagram', phone: '3415550199' });
  assert.equal(untouched.phone, '3415550199');
  assert.equal('origin' in untouched, false);
  assert.equal((await saveWith({ ...editingLead(null), originLocked: false }, { origin: 'Referido' })).origin, 'Referido');

  const select = lead => {
    const view = formView({ props: { isEditing: true, initialLead: lead } });
    const field = view.find(view.render(), node => node.type === 'Controller' && node.props.name === 'origin');
    const node = view.find(field.props.render({ field: { name: 'origin', value: lead.origin }, fieldState: { invalid: false } }), item => item.type === 'select');
    return { disabled: node.props.disabled, options: node.props.children.map(option => option.props.value) };
  };
  const messenger = select({ ...editingLead(null), origin: 'Messenger', originLocked: true });
  assert.equal(messenger.disabled, true);
  assert.equal(messenger.options[0], 'Messenger');
  const manual = select(editingLead(null));
  assert.ok(!manual.disabled);
  assert.equal(manual.options.filter(option => option === 'WhatsApp').length, 1);
});

test('EVP-314 the quick editor keeps an untouched origin, reports a picked one and the detail view sends it', () => {
  const editor = lead => {
    const state = [], saved = [];
    let cursor = 0;
    const jsx = (type, props) => ({ type, props });
    const components = new Proxy({}, { get: (_, key) => key });
    const dependencies = {
      react: { useState: initial => { const index = cursor++; if (!(index in state)) state[index] = initial; return [state[index], value => { state[index] = value; }]; } },
      'react/jsx-runtime': { jsx, jsxs: jsx },
    };
    const context = { exports: {}, Date, require: name => dependencies[name] || components };
    vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/components/admin/LeadProfileEditor.tsx', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2022 } }).outputText, context);
    const find = (node, predicate) => { if (!node || typeof node !== 'object') return; if (!Array.isArray(node) && predicate(node)) return node; for (const child of Array.isArray(node) ? node : [node.props?.children]) { const found = find(child, predicate); if (found) return found; } };
    const render = (current = lead) => { cursor = 0; return context.exports.LeadProfileEditor({ lead: current, onClose: () => {}, onSave: next => saved.push(next) }); };
    return { saved, select: current => find(render(current), node => node.type === 'select'), submit: current => find(render(current), node => node.type === 'form').props.onSubmit({ preventDefault: () => {} }) };
  };
  const messenger = editor({ ...editingLead(null), origin: 'Messenger', originLocked: true });
  assert.equal(messenger.select().props.disabled, true);
  assert.equal(messenger.select().props.value, 'Messenger');
  messenger.submit();
  assert.equal(messenger.saved[0].origin, 'Messenger');

  const manual = editor(editingLead(null));
  assert.ok(!manual.select().props.disabled);
  // Reloaded after a version conflict: an untouched origin follows the lead, so it is not sent back over someone else's change.
  assert.equal(manual.select({ ...editingLead(null), origin: 'Portal' }).props.value, 'Portal');
  manual.select().props.onChange({ target: { value: 'Referido' } });
  manual.submit();
  assert.equal(manual.saved[0].origin, 'Referido');

  const detail = fs.readFileSync(new URL('../src/components/admin/LeadDetailView.tsx', import.meta.url), 'utf8');
  assert.ok(detail.includes('...(nextLead.origin !== lead?.origin ? { origin: nextLead.origin } : {}),'));
});

test('EVP-262 the lead form locks the DNI only when the lead already has one stored', () => {
  const section = lead => {
    const view = formView({ props: { isEditing: true, initialLead: lead } });
    view.find(view.render(), node => node.type === 'details').props.onToggle({ currentTarget: { open: true } });
    return view.find(view.render(), node => node.props?.idPrefix === 'lead-form-client');
  };
  assert.equal(section(editingLead('30.123.456')).props.lockDocumentNumber, true);
  assert.equal(section(editingLead('  ')).props.lockDocumentNumber, false);
  assert.equal(section(editingLead(null)).props.lockDocumentNumber, false);
  assert.equal(section(editingLead('S/D')).props.lockDocumentNumber, false); // no digits: not a DNI yet, like the API
});

test('EVP-262 "completar ficha" in the drawer does not disable the name', () => {
  const file = ts.createSourceFile('NewLeadDrawer.tsx', fs.readFileSync(new URL('../src/components/admin/NewLeadDrawer.tsx', import.meta.url), 'utf8'), ts.ScriptTarget.ES2022, true, ts.ScriptKind.TSX);
  const attributes = [];
  const visit = node => {
    if (ts.isJsxSelfClosingElement(node) || ts.isJsxOpeningElement(node)) {
      const names = node.attributes.properties.filter(ts.isJsxAttribute).map(attribute => [attribute.name.getText(), attribute.initializer?.getText()]);
      if (names.some(([name, value]) => name === 'id' && value === '"lead-name"')) attributes.push(...names.map(([name]) => name));
    }
    ts.forEachChild(node, visit);
  };
  visit(file);
  assert.ok(attributes.includes('id'), 'name input found');
  assert.equal(attributes.includes('disabled'), false);
  assert.equal(attributes.includes('readOnly'), false);
});

function profileSectionView(props) {
  const jsx = (type, nodeProps) => ({ type, props: nodeProps });
  const dependencies = {
    react: { useState: initial => [initial, () => {}], useEffect: () => {} },
    'react/jsx-runtime': { jsx, jsxs: jsx, Fragment: 'Fragment' },
    'lucide-react': new Proxy({}, { get: (_, key) => key }),
    '@/data/admin-sample': { JUJUY_CITIES: [] },
    '@/lib/data-mode': { isMockDataMode: true },
    '@/lib/everprop-api': { loadEverpropProfileSuggestions: async () => null },
    '@/lib/lead-extended-profile': profileLib.exports,
    '@/lib/utils': { cn: (...args) => args.filter(Boolean).join(' ') },
  };
  const context = { exports: {}, require: name => dependencies[name] ?? new Proxy({}, { get: (_, key) => key }) };
  vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/components/admin/LeadExtendedProfileSection.tsx', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2022 } }).outputText, context);
  const value = profileLib.exports.emptyProfile();
  value.personal.documentNumber = '30.123.456';
  const tree = context.exports.LeadExtendedProfileSection({ idPrefix: 'x', value, onChange: () => {}, ...props });
  const all = [];
  const walk = node => { if (Array.isArray(node)) return node.forEach(walk); if (!node || typeof node !== 'object') return; all.push(node); walk(node.props?.children); };
  walk(tree);
  const text = node => node == null || typeof node === 'boolean' ? '' : ['string', 'number'].includes(typeof node) ? String(node) : Array.isArray(node) ? node.map(text).join(' ') : text(node.props?.children);
  return { input: id => all.find(node => node.type === 'input' && node.props.id === id), copy: text(tree) };
}

test('EVP-262 LeadExtendedProfileSection locks only the DNI when lockDocumentNumber is set', () => {
  const locked = profileSectionView({ lockDocumentNumber: true });
  const dni = locked.input('x-personal-documentNumber');
  assert.equal(dni.props.disabled, true);
  assert.equal(dni.props.readOnly, true);
  assert.ok(locked.copy.includes('Bloqueado en edición'));
  assert.ok(locked.copy.includes('El DNI del contacto no se puede modificar una vez cargado.'));
  for (const id of ['x-personal-taxId', 'x-personal-taxCondition', 'x-personal-nationality', 'x-guarantor-documentNumber']) {
    assert.ok(!locked.input(id).props.disabled, id);
  }

  const open = profileSectionView({ lockDocumentNumber: false });
  assert.ok(!open.input('x-personal-documentNumber').props.disabled);
  assert.ok(!open.input('x-personal-documentNumber').props.readOnly);
  assert.equal(open.copy.includes('Bloqueado en edición'), false);
  assert.ok(!profileSectionView({}).input('x-personal-documentNumber').props.disabled);
});

const interestsLib = { exports: {}, crypto: { randomUUID: () => 'int-new' } };
vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/lib/lead-interests.ts', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText, {
  ...interestsLib,
  require: name => name === '@/data/admin-sample' ? { inferLeadInterestCategory: () => 'loteo' } : {},
});

test('EVP-301 formatInterestLabel formats project-only and project+unit and does not mark unit as required pending field', () => {
  const { formatInterestLabel, getInterestPendingFields } = interestsLib.exports;
  assert.equal(formatInterestLabel({ id: '1', companyId: 'c1', projectId: 'p1', projectName: 'Santa Emilia', createdAt: '', updatedAt: '' }), 'Santa Emilia');
  assert.equal(formatInterestLabel({ id: '2', companyId: 'c1', projectId: 'p1', projectName: 'Santa Emilia', unitNumber: '7', createdAt: '', updatedAt: '' }), 'Santa Emilia · Lote / Unidad 7');
  assert.equal(getInterestPendingFields({ id: '1', companyId: 'c1', projectId: 'p1', category: 'loteo', preferences: 'Esquina', notes: 'Ok', createdAt: '', updatedAt: '' }).length, 0);
});

test('EVP-301 LeadInterestEditor allows saving a project-only interest without a unit and rejects missing project', async () => {
  const saved = [];
  const state = [];
  let cursor = 0;
  const jsx = (type, props) => ({ type, props });
  const components = new Proxy({}, { get: (_, key) => key });
  const dependencies = {
    react: { useState: initial => { const index = cursor++; if (!(index in state)) state[index] = typeof initial === 'function' ? initial() : initial; return [state[index], value => { state[index] = typeof value === 'function' ? value(state[index]) : value; }]; }, useMemo: fn => fn() },
    'react/jsx-runtime': { jsx, jsxs: jsx },
    'lucide-react': components,
    '@/data/admin-sample': { inferLeadInterestCategory: () => 'loteo' },
    '@/lib/data-mode': { isMockDataMode: false },
  };
  const context = { exports: {}, crypto: { randomUUID: () => 'int-proj-only' }, require: name => dependencies[name] || components };
  vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/components/admin/LeadInterestEditor.tsx', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2022 } }).outputText, context);
  const render = () => {
    cursor = 0;
    return context.exports.LeadInterestEditor({
      companyId: 'c1',
      projects: [{ id: 'proj-1', name: 'Santa Emilia', type: 'land_development' }],
      properties: [],
      onClose: () => {},
      onSave: async entry => { saved.push(entry); },
    });
  };
  const text = node => node == null || typeof node === 'boolean' ? '' : ['string', 'number'].includes(typeof node) ? String(node) : Array.isArray(node) ? node.map(text).join(' ') : text(node.props?.children);
  function find(node, predicate) {
    if (!node || typeof node !== 'object') return;
    if (!Array.isArray(node) && predicate(node)) return node;
    for (const child of Array.isArray(node) ? node : [node.props?.children]) { const r = find(child, predicate); if (r) return r; }
  }

  await find(render(), node => node.type === 'form').props.onSubmit({ preventDefault: () => {} });
  assert.equal(saved.length, 0);
  assert.ok(text(render()).includes('Seleccioná un proyecto para guardar el interés.'));

  const projectSelect = find(render(), node => node.type === 'select' && text(node).includes('Seleccionar proyecto'));
  projectSelect.props.onChange({ target: { value: 'proj-1' } });
  await find(render(), node => node.type === 'form').props.onSubmit({ preventDefault: () => {} });
  assert.equal(saved.length, 1);
  assert.equal(saved[0].projectId, 'proj-1');
  assert.equal(saved[0].projectName, 'Santa Emilia');
  assert.equal(saved[0].propertyId, undefined);
});

test('EVP-301 LeadTable renders project-only and multi-interest badge (+N) in mobile and desktop', () => {
  const jsx = (type, props) => ({ type, props });
  const components = new Proxy({}, { get: (_, key) => key });
  const dependencies = {
    react: { useState: initial => [initial, () => {}] },
    'react/jsx-runtime': { jsx, jsxs: jsx },
    'lucide-react': components,
    'next/link': { default: 'Link' },
    'next/navigation': { useRouter: () => ({ push: () => {} }) },
    '@/lib/utils': { cn: (...args) => args.filter(Boolean).join(' ') },
    '@/lib/lead-whatsapp-message': { leadWhatsAppMessage: () => 'hola' },
    '@/lib/conversation-presentation': { leadConversationHref: () => null },
    '@/lib/lead-interests': interestsLib.exports,
    '@/lib/portfolio-api': { leadPortfolioBadge: () => null },
  };
  const context = { exports: {}, require: name => dependencies[name] || components };
  vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/components/admin/LeadTable.tsx', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2022 } }).outputText, context);
  const tree = context.exports.default({
    properties: [],
    followUps: [],
    leads: [{
      id: 'l1',
      companyId: 'c1',
      name: 'Juan Pérez',
      origin: 'WhatsApp',
      propertyIds: [],
      stage: 'new',
      lastActivity: '2026-12-17T10:00:00Z',
      interests: [
        { id: 'i1', companyId: 'c1', projectId: 'p1', projectName: 'Santa Emilia', createdAt: '', updatedAt: '' },
        { id: 'i2', companyId: 'c1', projectId: 'p2', projectName: 'Valle Verde', unitNumber: '4', createdAt: '', updatedAt: '' },
      ],
    }],
  });
  const text = node => node == null || typeof node === 'boolean' ? '' : ['string', 'number'].includes(typeof node) ? String(node) : Array.isArray(node) ? node.map(text).join(' ') : text(node.props?.children);
  const rendered = text(tree);
  assert.ok(rendered.includes('Santa Emilia'));
  assert.ok(rendered.includes('+1'));
});
