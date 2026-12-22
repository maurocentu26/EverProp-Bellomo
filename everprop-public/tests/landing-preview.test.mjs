import { test, mock } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';

// EVP-340: vista previa en iframe y puente postMessage "everprop-preview/1" (diseño EVP-337 §2 y §4).
const libSource = fs.readFileSync(new URL('../src/lib/landing-preview.ts', import.meta.url), 'utf8');
const paneSource = fs.readFileSync(new URL('../src/components/admin/LandingPreviewPane.tsx', import.meta.url), 'utf8');
const compiled = ts.transpileModule(libSource, { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;

function load(apiFetch = async () => { throw new Error('apiFetch no esperado'); }) {
  const context = { exports: {}, URL, Error, Number, Math, Set, require: () => ({ apiFetch }),
    setTimeout: (...args) => setTimeout(...args), clearTimeout: (timer) => clearTimeout(timer), Date: { now: () => Date.now() } };
  vm.runInNewContext(compiled, context);
  return context.exports;
}

const lib = load();
const LANDING = 'https://staging.landing.example';
const PANEL = 'https://panel.example';
const V = 'everprop-preview/1';
const flush = () => new Promise((resolve) => setImmediate(resolve));
const token = (n = 1, seconds = 600) => ({ token: `t${n}`, expires_at: '2026-12-22T17:10:00Z', expires_in_seconds: seconds,
  preview_url: `${LANDING}/api/preview?token=t${n}&slug=las-colinas` });

function session({ fetchToken, selected } = {}) {
  const states = [];
  const selects = [];
  const posts = [];
  const frame = { postMessage: (message, targetOrigin) => posts.push({ message, targetOrigin }) };
  const tokens = { calls: 0 };
  const s = lib.createLandingPreviewSession({
    projectId: 'proj-uuid',
    panelOrigin: PANEL,
    onState: (state) => states.push(state),
    onSelect: (path) => selects.push(path),
    getFrameWindow: () => frame,
    fetchToken: fetchToken ?? (async () => token(++tokens.calls)),
  });
  if (selected) s.highlight(selected);
  return { s, states, selects, posts, frame, tokens, last: () => states.at(-1) };
}
const fromLanding = (frame, data, origin = LANDING) => ({ origin, source: frame, data });

test('EVP-340: rutas de campo con la gramática compartida de §4', () => {
  for (const path of ['name', 'summary', 'commercial_status', 'location.city', 'location.address', 'gallery[3]', 'features[0]', 'documents[1]', 'videos[0]', 'maps_url', 'coordinates']) {
    assert.equal(lib.isValidFieldPath(path), true, path);
  }
  for (const path of ['', 'Name', 'gallery[a]', 'a.b.c', '../name', 'name<script>', 'gallery[1][2]', 'name ', 'a'.repeat(65), 7, null, undefined, { path: 'name' }]) {
    assert.equal(lib.isValidFieldPath(path), false, String(path));
  }
});

test('EVP-340: se descartan mensajes de otro origen, otra ventana, otra versión, tipo desconocido o ruta inválida', () => {
  const frame = {};
  const parse = (event) => lib.parsePreviewMessage(event, LANDING, frame);
  assert.equal(parse(fromLanding(frame, { v: V, type: 'select', path: 'name' }, 'https://evil.example')), null);
  assert.equal(parse(fromLanding(frame, { v: V, type: 'select', path: 'name' }, `${LANDING}:8443`)), null);
  assert.equal(parse({ origin: LANDING, source: {}, data: { v: V, type: 'select', path: 'name' } }), null);
  assert.equal(parse(fromLanding(frame, { v: 'everprop-preview/2', type: 'select', path: 'name' })), null);
  assert.equal(parse(fromLanding(frame, { type: 'ready' })), null);
  assert.equal(parse(fromLanding(frame, { v: V, type: 'navigate', path: 'name' })), null);
  assert.equal(parse(fromLanding(frame, { v: V, type: 'select', path: 'name.<img>' })), null);
  assert.equal(parse(fromLanding(frame, `{"v":"${V}","type":"ready"}`)), null);
  assert.equal(parse(fromLanding(frame, null)), null);
  assert.equal(lib.parsePreviewMessage(fromLanding(frame, { v: V, type: 'ready' }), '', frame), null);

  assert.deepEqual({ ...parse(fromLanding(frame, { v: V, type: 'ready' })) }, { v: V, type: 'ready' });
  assert.deepEqual({ ...parse(fromLanding(frame, { v: V, type: 'token-error' })) }, { v: V, type: 'token-error' });
  assert.equal(parse(fromLanding(frame, { v: V, type: 'token-error' }, 'https://evil.example')), null);
  assert.equal(parse(fromLanding(frame, { v: V, type: 'token', token: 'x' })), null, 'la landing no puede mandar tokens al panel');
  const select = parse(fromLanding(frame, { v: V, type: 'select', path: 'gallery[2]', rect: { top: 10, left: 20, width: 300, height: 200, x: 20, y: 10 } }));
  assert.equal(select.path, 'gallery[2]');
  assert.deepEqual({ ...select.rect }, { x: 20, y: 10, width: 300, height: 200 });
  assert.equal(parse(fromLanding(frame, { v: V, type: 'select', path: 'name', rect: { x: 'a' } })).rect, null);
});

test('EVP-340: createLandingPreviewToken usa el cliente del panel (POST con sesión y CSRF) y valida la respuesta', async () => {
  const calls = [];
  let response = { data: token(1) };
  const { createLandingPreviewToken } = load(async (path, init) => { calls.push({ path, init }); return response; });
  const result = await createLandingPreviewToken('proj uuid/1', PANEL);
  assert.equal(calls[0].path, '/api/v1/admin/projects/proj%20uuid%2F1/landing/preview-token');
  assert.equal(calls[0].init.method, 'POST');
  assert.equal(result.preview_url, token(1).preview_url);
  assert.equal(result.expires_in_seconds, 600);

  for (const preview_url of ['javascript:alert(1)', 'data:text/html,hola', 'http://landing.example/api/preview', `${PANEL}/api/preview`, 'https://user:pass@landing.example/', 'no es una url']) {
    response = { data: { ...token(1), preview_url } };
    await assert.rejects(createLandingPreviewToken('p', PANEL), /inválido/, preview_url);
  }
  for (const data of [{ ...token(1), token: '' }, { ...token(1), expires_in_seconds: 0 }, { ...token(1), expires_in_seconds: '600' }, undefined]) {
    response = { data };
    await assert.rejects(createLandingPreviewToken('p', PANEL), /inválido/);
  }
  assert.equal(lib.previewOriginOf('http://localhost:3001/api/preview?token=x'), 'http://localhost:3001');
});

test('EVP-340: un select válido llama a onSelect; lo inválido o de otro origen no', async () => {
  const t = session();
  t.s.start();
  await flush();
  assert.equal(t.last().status, 'connecting');
  assert.equal(t.last().src, token(1).preview_url);
  t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'ready' }));
  assert.equal(t.last().status, 'ready');

  t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'select', path: 'summary' }, 'https://evil.example'));
  t.s.handleMessage(fromLanding(t.frame, { v: 'everprop-preview/0', type: 'select', path: 'summary' }));
  t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'select', path: 'summary;drop' }));
  t.s.handleMessage({ origin: LANDING, source: {}, data: { v: V, type: 'select', path: 'summary' } });
  assert.deepEqual(t.selects, []);
  t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'select', path: 'location.city' }));
  assert.deepEqual(t.selects, ['location.city']);
  t.s.dispose();
});

test('EVP-340: refresh y highlight van con el origen exacto de la landing, nunca "*"', async () => {
  const t = session({ selected: 'name' });
  t.s.start();
  await flush();
  t.s.refresh(); // todavía conectando: queda pendiente
  t.s.highlight('description');
  assert.equal(t.posts.length, 0);
  t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'ready' }));
  assert.deepEqual(t.posts.map((p) => ({ ...p.message })), [{ v: V, type: 'refresh' }, { v: V, type: 'highlight', path: 'description' }]);
  t.s.refresh();
  t.s.highlight('gallery[0]');
  t.s.highlight('no válida');
  t.s.highlight(undefined);
  assert.deepEqual(t.posts.slice(2).map((p) => ({ ...p.message })), [{ v: V, type: 'refresh' }, { v: V, type: 'highlight', path: 'gallery[0]' }]);
  for (const post of t.posts) assert.equal(post.targetOrigin, LANDING);
  t.s.dispose();
});

const messages = (t) => t.posts.map((p) => ({ ...p.message }));

test('EVP-340: con la landing lista, renueva un minuto antes por postMessage, sin cambiar el src', async () => {
  mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 0 });
  try {
    const t = session({ selected: 'cover' });
    t.s.start();
    await flush();
    t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'ready' }));
    assert.equal(t.tokens.calls, 1);
    t.posts.length = 0;
    mock.timers.tick(539_999);
    await flush();
    assert.equal(t.tokens.calls, 1);
    mock.timers.tick(1);
    await flush();
    assert.equal(t.tokens.calls, 2);
    assert.deepEqual(messages(t), [{ v: V, type: 'token', token: 't2' }]);
    assert.equal(t.posts[0].targetOrigin, LANDING);
    assert.equal(t.last().status, 'ready');
    assert.equal(t.last().src, token(1).preview_url, 'el iframe no se recarga');
    assert.ok(t.states.every((s) => s.status !== 'connecting' || s.src === token(1).preview_url));
    assert.equal(t.states.filter((s) => s.status === 'loading').length, 1, 'renovar no vuelve a "cargando"');
    mock.timers.tick(540_000);
    await flush();
    assert.equal(t.tokens.calls, 3);
    assert.deepEqual(messages(t).at(-1), { v: V, type: 'token', token: 't3' });
    t.s.dispose();
    mock.timers.tick(10 * 60_000);
    await flush();
    assert.equal(t.tokens.calls, 3, 'después de dispose no se piden más tokens');
  } finally { mock.timers.reset(); }
});

test('EVP-340: "token-error" vuelve a cargar el iframe con un token nuevo en la URL; si es de otro origen se descarta', async () => {
  mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 0 });
  try {
    const t = session({ selected: 'name' });
    t.s.start();
    await flush();
    t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'ready' }));
    t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'token-error' }));
    await flush();
    assert.equal(t.tokens.calls, 1, 'sin token enviado, un token-error no pide otro');
    mock.timers.tick(540_000);
    await flush();
    assert.deepEqual(messages(t).at(-1), { v: V, type: 'token', token: 't2' });
    t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'token-error' }, 'https://evil.example'));
    t.s.handleMessage({ origin: LANDING, source: {}, data: { v: V, type: 'token-error' } });
    t.s.handleMessage(fromLanding(t.frame, { v: 'everprop-preview/2', type: 'token-error' }));
    await flush();
    assert.equal(t.tokens.calls, 2);
    assert.equal(t.last().src, token(1).preview_url);
    t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'token-error' }));
    await flush();
    assert.equal(t.tokens.calls, 3);
    assert.equal(t.last().status, 'connecting');
    assert.equal(t.last().src, token(3).preview_url);
    t.posts.length = 0;
    t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'ready' }));
    assert.deepEqual(messages(t), [{ v: V, type: 'highlight', path: 'name' }]);
    t.s.dispose();
  } finally { mock.timers.reset(); }
});

test('EVP-340: renovar antes del "ready" o hacia otro origen cambia el src', async () => {
  mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 0 });
  try {
    const t = session();
    t.s.start();
    await flush();
    mock.timers.tick(540_000); // nunca llegó "ready"
    await flush();
    assert.equal(t.tokens.calls, 2);
    assert.equal(t.last().status, 'connecting');
    assert.equal(t.last().src, token(2).preview_url);
    assert.equal(t.posts.length, 0);
    t.s.dispose();

    let calls = 0;
    const moved = session({ fetchToken: async () => (++calls === 1 ? token(1)
      : { ...token(calls), preview_url: `https://otra.landing.example/api/preview?token=t${calls}&slug=las-colinas` }) });
    moved.s.start();
    await flush();
    moved.s.handleMessage(fromLanding(moved.frame, { v: V, type: 'ready' }));
    mock.timers.tick(540_000);
    await flush();
    assert.equal(moved.posts.length, 0, 'el token no se manda a otro origen');
    assert.equal(moved.last().status, 'connecting');
    assert.equal(moved.s.origin, 'https://otra.landing.example');
    moved.s.dispose();
  } finally { mock.timers.reset(); }
});
test('EVP-340: tokens cortos usan un piso y volver a la pestaña con el token vencido lo renueva', async () => {
  assert.equal(lib.renewalDelayMs(30), lib.MIN_RENEW_DELAY_MS);
  assert.equal(lib.renewalDelayMs(600), 540_000);
  mock.timers.enable({ apis: ['Date'], now: 0 });
  try {
    let calls = 0;
    const t = session({ fetchToken: async () => token(++calls) });
    // Timers que nunca disparan, como en una pestaña oculta.
    t.s.start();
    await flush();
    t.s.resume();
    await flush();
    assert.equal(calls, 1, 'antes de tiempo no renueva');
    mock.timers.tick(540_000);
    t.s.resume();
    await flush();
    assert.equal(calls, 2);
    t.s.dispose();
  } finally { mock.timers.reset(); }
});

test('EVP-340: error del token muestra el mensaje y Reintentar vuelve a pedirlo', async () => {
  let fail = true;
  let calls = 0;
  const t = session({ fetchToken: async () => { calls++; if (fail) throw new Error('El proyecto todavía no tiene slug.'); return token(calls); } });
  t.s.start();
  await flush();
  assert.equal(t.last().status, 'error');
  assert.match(t.last().message, /No se pudo abrir la vista previa\. El proyecto todavía no tiene slug\./);
  t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'select', path: 'name' }));
  assert.deepEqual(t.selects, [], 'sin vista no se aceptan mensajes');
  fail = false;
  t.s.retry();
  assert.equal(t.last().status, 'loading');
  await flush();
  assert.equal(t.last().status, 'connecting');
  t.s.dispose();
});

test('EVP-340: si falla la renovación se conserva la vista con un aviso; si la landing no responde, se avisa', async () => {
  mock.timers.enable({ apis: ['setTimeout', 'Date'], now: 0 });
  try {
    let calls = 0;
    const t = session({ fetchToken: async () => { calls++; if (calls === 2) throw new Error('401'); return token(calls); } });
    t.s.start();
    await flush();
    mock.timers.tick(lib.READY_TIMEOUT_MS);
    assert.equal(t.last().status, 'connecting');
    assert.equal(t.last().warning, lib.PREVIEW_MESSAGES.notResponding);
    t.s.handleMessage(fromLanding(t.frame, { v: V, type: 'ready' }));
    assert.equal(t.last().warning, null, 'el ready tardío limpia el aviso');
    mock.timers.tick(540_000);
    await flush();
    assert.equal(t.last().status, 'ready');
    assert.equal(t.last().src, token(1).preview_url);
    assert.equal(t.last().warning, lib.PREVIEW_MESSAGES.renewFailed);
    t.s.retry(); // con la landing lista, Reintentar manda el token sin recargar
    await flush();
    assert.equal(t.last().status, 'ready');
    assert.equal(t.last().src, token(1).preview_url);
    assert.equal(t.last().warning, null);
    assert.deepEqual({ ...t.posts.at(-1).message }, { v: V, type: 'token', token: 't3' });
    t.s.dispose();
  } finally { mock.timers.reset(); }
});

test('EVP-340: el iframe está aislado y ningún postMessage usa "*"', () => {
  assert.match(paneSource, /sandbox="allow-scripts allow-same-origin allow-forms"/);
  assert.match(paneSource, /referrerPolicy="no-referrer"/);
  assert.match(paneSource, /src=\{state\.src\}/);
  for (const source of [libSource, paneSource]) assert.doesNotMatch(source, /postMessage\([^)]*["'`]\*["'`]/);
  assert.match(libSource, /target\.postMessage\(message, origin\)/);
  for (const label of ['Escritorio', 'Tablet', 'Móvil', 'Reintentar']) assert.ok(paneSource.includes(label), label);
  // Componente autocontenido para la ranura previewSlot: no importa el editor (EVP-341).
  assert.doesNotMatch(paneSource, /ProjectWebEditor|LandingV11Fields|project-landing/);
});
