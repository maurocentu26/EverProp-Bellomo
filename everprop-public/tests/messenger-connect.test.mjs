import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';

// EVP-245: same harness as instagram-connect.test.mjs, for the Messenger card and its callback.
const nodes = tree => !tree || typeof tree !== 'object' ? [] : Array.isArray(tree) ? tree.flatMap(nodes) : [tree, ...nodes(tree.props?.children)];
const text = tree => tree == null ? '' : typeof tree === 'string' ? tree : Array.isArray(tree) ? tree.map(text).join('') : text(tree.props?.children);
const button = (tree, label) => nodes(tree).find(n => n.type === 'button' && text(n) === label);
const settle = async () => { for (let i = 0; i < 20; i++) await Promise.resolve(); };

function mount(name, { forbidden = false, callback = '', fail = false, pages = [{ id: '1122334455', name: 'Inmobiliaria Sintética' }, { id: '999', name: 'Otra Página' }] } = {}) {
  const state = [], refs = [], effects = [], calls = [], locations = [], history = [];
  let cursor = 0, refCursor = 0, channelUi;
  const jsx = (type, props) => typeof type === 'function' ? type(props) : { type, props };
  class ApiError extends Error { constructor() { super('private provider details'); this.status = 403; } }
  const config = { enabled: true, connections: [{ id: 'synthetic-connection', page_id: '1122334455', page_name: 'Inmobiliaria Sintética', status: 'ACTIVE' }] };
  const context = { exports: {}, URL, URLSearchParams, AbortSignal, Date, window: {
    location: { search: callback, pathname: '/integrations/messenger/callback', assign: value => locations.push(value) },
    history: { replaceState: (...args) => history.push(args) },
  }, require(module) {
    if (module === 'react') return { useRef(value) { const i = refCursor++; return refs[i] ??= { current: value }; }, useEffect: fn => effects.push(fn), useState(value) { const i = cursor++; if (!(i in state)) state[i] = value; return [state[i], value => state[i] = value]; } };
    if (module === 'react/jsx-runtime') return { jsx, jsxs: jsx };
    if (module === 'next/link') return { default: 'a' };
    if (module === '@/lib/data-mode') return { isMockDataMode: false };
    if (module === './SettingsConfirmation') return { SettingsConfirmation: props => props.open ? jsx('dialog', { children: [props.title, jsx('button', { children: 'Confirmar', onClick: props.onConfirm }), jsx('button', { children: 'Cancelar', onClick: props.onCancel })] }) : null };
    if (module === '@/lib/everprop-api') return { EverpropApiError: ApiError, async apiFetch(path, options) {
      calls.push({ path, options }); if (forbidden || (fail && path.endsWith('/connect'))) throw new ApiError();
      return { data: path.endsWith('/authorize') ? { authorization_url: 'https://www.facebook.com/v24.0/dialog/oauth?state=synthetic' } : path.endsWith('/pages') ? { pages } : path.endsWith('/connect') ? config.connections[0] : config };
    } };
    if (module === './ChannelUi') return channelUi ??= (() => { const ctx = { exports: {}, require: context.require }; vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/components/admin/ChannelUi.tsx', import.meta.url), 'utf8'), { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX } }).outputText, ctx); return ctx.exports; })();
    if (module === 'lucide-react') return new Proxy({}, { get: () => () => null });
    if (module === '@/lib/channel-ai-modes') return { useChannelAiMode: () => undefined, publishAiSettings() {} };
    throw new Error(module);
  } };
  const source = fs.readFileSync(new URL(`../src/components/admin/${name}.tsx`, import.meta.url), 'utf8');
  vm.runInNewContext(ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX } }).outputText, context);
  return { calls, locations, history, effects, render() { cursor = 0; refCursor = 0; effects.length = 0; return context.exports[name](); }, async load() { for (const effect of [...effects]) effect(); await settle(); } };
}

test('Messenger card shows the connected Page and asks before authorizing or disconnecting', async () => {
  const p = mount('MessengerConnect'); p.render(); await p.load();
  assert.match(text(p.render()), /Inmobiliaria Sintética/); assert.match(text(p.render()), /Conectado/);
  button(p.render(), 'Conectar otra Página').props.onClick();
  button(p.render(), 'Cancelar').props.onClick(); assert.equal(p.calls.length, 1);
  button(p.render(), 'Conectar otra Página').props.onClick(); await button(p.render(), 'Confirmar').props.onClick(); await settle();
  assert.equal(p.calls[1].path, '/api/v1/admin/integrations/messenger/authorize'); assert.equal(p.locations.length, 1);
  button(p.render(), 'Desconectar').props.onClick(); assert.equal(p.calls.length, 2);
  await button(p.render(), 'Confirmar').props.onClick(); await settle();
  assert.equal(p.calls[2].path, '/api/v1/admin/integrations/messenger/synthetic-connection/disconnect');
});

test('Messenger card is not rendered without manageIntegrations', async () => {
  const p = mount('MessengerConnect', { forbidden: true }); p.render(); await p.load();
  assert.equal(p.render(), null);
});

test('Messenger callback removes the code, shows name and ID, and connects only the chosen Page', async () => {
  const p = mount('MessengerCallback', { callback: '?code=synthetic-code&state=synthetic-state' });
  p.render(); const firstEffect = p.effects[0]; await p.load(); firstEffect(); await settle();
  // EVP-361: a read-only config lookup marks Pages already connected; the code is sent once, only to /pages.
  const posts = () => p.calls.filter(call => call.options?.method === 'POST');
  assert.equal(posts().length, 1); assert.ok(posts()[0].path.endsWith('/pages')); assert.equal(JSON.parse(posts()[0].options.body).code, 'synthetic-code');
  assert.ok(p.calls.filter(call => !call.options?.method).every(call => !JSON.stringify(call).includes('synthetic-code')));
  assert.equal(p.history[0][2], '/integrations/messenger/callback');
  const rendered = text(p.render());
  assert.match(rendered, /Inmobiliaria Sintética · ID 1122334455/); assert.match(rendered, /Otra Página · ID 999/);
  assert.doesNotMatch(rendered, /synthetic-code|synthetic-state/);
  assert.equal(button(p.render(), 'Conectar esta Página').props.disabled, true); // two Pages: nothing preselected
  nodes(p.render()).find(n => n.type === 'input' && n.props.value === '1122334455').props.onChange();
  await button(p.render(), 'Conectar esta Página').props.onClick(); await settle();
  assert.deepEqual(JSON.parse(posts()[1].options.body), { state: 'synthetic-state', page_id: '1122334455' });
  assert.match(text(p.render()), /Página conectada: Inmobiliaria Sintética/);
});

test('Messenger callback cancellation and failures never report a connection', async () => {
  for (const options of [{ callback: '?error=access_denied&state=synthetic-state' }, { callback: '' }]) {
    const p = mount('MessengerCallback', options); p.render(); await p.load();
    assert.doesNotMatch(text(p.render()), /Página conectada|private provider details/);
    assert.ok(nodes(p.render()).some(n => n.props?.href === '/admin/settings#messenger'));
  }
  const p = mount('MessengerCallback', { callback: '?code=c&state=s', fail: true, pages: [{ id: '1', name: 'Única' }] });
  p.render(); await p.load();
  await button(p.render(), 'Conectar esta Página').props.onClick(); await settle();
  assert.doesNotMatch(text(p.render()), /Página conectada|private provider details/);
});
