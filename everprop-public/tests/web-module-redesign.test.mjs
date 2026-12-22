// EVP-341: cliente de borrador con respaldo al PUT, estado web, rutas de campos y focusField.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import * as jsx from 'react/jsx-runtime';

const compile = (path) => ts.transpileModule(fs.readFileSync(new URL(path, import.meta.url), 'utf8'), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
}).outputText;

function load(path, require, extra = {}) {
  const scope = { exports: {}, require, URL, ...extra };
  vm.runInNewContext(compile(path), scope);
  return scope.exports;
}

const editor = load('../src/lib/landing-editor.ts', () => ({}), { setTimeout, CustomEvent: class { constructor(type, init) { this.type = type; Object.assign(this, init); } } });
const plainLanding = load('../src/lib/project-landing.ts', () => ({ apiFetch: async () => ({}) }));

/** project-landing con un apiFetch falso: `routes` responde por "MÉTODO ruta" o lanza { status }. */
function client(routes) {
  const calls = [];
  const apiFetch = async (path, init = {}) => {
    const key = `${init.method ?? 'GET'} ${path}`;
    calls.push({ key, body: init.body && JSON.parse(init.body) });
    const answer = routes[key];
    if (answer === undefined) { const error = new Error('No encontrado'); error.status = 404; throw error; }
    if (answer instanceof Error) throw answer;
    return answer;
  };
  return { api: load('../src/lib/project-landing.ts', () => ({ apiFetch })), calls };
}
const base = '/api/v1/admin/projects/p-1/landing';
const payload = { name: 'Valle Verde', is_visible: true, slug: 'valle-verde' };
const meta = { has_draft: true, draft_updated_at: '2026-12-22T15:00:00Z', published_version: 3, first_published_at: null };
const httpError = (status, errors) => Object.assign(new Error('La API respondió'), { status, errors });

test('saveDraft uses the draft endpoint and never publishes when it exists', async () => {
  const { api, calls } = client({ [`PUT ${base}/draft`]: { draft: payload, meta } });
  const result = await api.saveDraft('p-1', payload);
  assert.equal(result.legacy, false);
  assert.deepEqual({ ...result.meta }, meta);
  assert.deepEqual(calls.map((call) => call.key), [`PUT ${base}/draft`]);
  assert.deepEqual(calls[0].body, payload);
});

test('with an older API (404/405) the client falls back to the current PUT', async () => {
  for (const status of [404, 405]) {
    const { api, calls } = client({ [`PUT ${base}/draft`]: httpError(status), [`POST ${base}/publish`]: httpError(status), [`PUT ${base}`]: { data: { ...payload, public_id: 'p-1' } } });
    const saved = await api.saveDraft('p-1', payload);
    assert.equal(saved.legacy, true);
    assert.equal(saved.data.name, 'Valle Verde');
    const published = await api.publish('p-1', payload);
    assert.equal(published.legacy, true);
    assert.deepEqual(calls.map((call) => call.key), [`PUT ${base}/draft`, `PUT ${base}`, `POST ${base}/publish`, `PUT ${base}`]);
    assert.deepEqual(calls[1].body, payload);
  }
  const { api } = client({});
  assert.deepEqual({ ...(await api.listVersions('p-1')), versions: [] }, { legacy: true, versions: [] });
  assert.equal((await api.discardDraft('p-1')).legacy, true);
});

test('validation and permission errors are never retried with the PUT', async () => {
  for (const status of [403, 422, 500]) {
    const { api, calls } = client({ [`PUT ${base}/draft`]: httpError(status, { name: ['Requerido.'] }), [`PUT ${base}`]: { data: payload } });
    await assert.rejects(api.saveDraft('p-1', payload), (error) => error.status === status);
    assert.deepEqual(calls.map((call) => call.key), [`PUT ${base}/draft`]);
  }
});

test('publish, versions and restore follow the EVP-337 §1 contract', async () => {
  const versions = [{ version_no: 3, published_at: '2026-12-22T15:00:00Z', published_by: { name: 'Admin' } }];
  const { api, calls } = client({
    [`POST ${base}/publish`]: { data: payload, meta: { ...meta, has_draft: false } },
    [`GET ${base}/versions`]: { data: versions },
    [`POST ${base}/versions/2/restore`]: { draft: payload, meta },
    [`DELETE ${base}/draft`]: null,
  });
  assert.equal((await api.publish('p-1', payload)).legacy, false);
  assert.equal((await api.listVersions('p-1')).versions[0].version_no, 3);
  assert.equal((await api.restoreVersion('p-1', 2)).draft.slug, 'valle-verde');
  assert.equal((await api.discardDraft('p-1')).legacy, false);
  assert.equal(calls[0].body, undefined, 'publish sends no payload: it publishes the saved draft');
});

test('the editor edits the draft when there is one, otherwise what is published', () => {
  const data = { public_id: 'p-1', name: 'Publicado', summary: 'Bajada', updated_at: null };
  assert.equal(plainLanding.editableProject({ data, draft: null }).name, 'Publicado');
  const merged = plainLanding.editableProject({ data, draft: { name: 'Borrador' } });
  assert.equal(merged.name, 'Borrador');
  assert.equal(merged.public_id, 'p-1');
  assert.equal(merged.summary, 'Bajada');
});

test('web status: Sin configurar, Cambios sin publicar, Oculto and Publicado', () => {
  const cases = [
    [{ slug: '', is_visible: true, has_draft: true }, 'unconfigured', 'Sin configurar'],
    [{ slug: 'x', is_visible: true, has_draft: true }, 'draft', 'Cambios sin publicar'],
    [{ slug: 'x', is_visible: false, has_draft: true }, 'draft', 'Cambios sin publicar'],
    [{ slug: 'x', is_visible: false }, 'hidden', 'Oculto'],
    [{ slug: 'x', is_visible: true, has_draft: false }, 'published', 'Publicado'],
  ];
  for (const [project, status, label] of cases) {
    assert.equal(editor.webStatus(project), status, JSON.stringify(project));
    assert.equal(editor.webStatusLabels[status], label);
  }
});

test('422 keys map to field paths and are counted by section', () => {
  const map = { 'gallery.3.url': 'gallery[3]', 'features.0': 'features[0]', 'location.city': 'location.city', 'lot_size.to_m2': 'lot_size', 'coordinates.lat': 'coordinates', 'services.1': 'services', 'cover.alt': 'cover', 'documents.1.title': 'documents[1]', 'videos.0.title': 'videos[0]', name: 'name' };
  for (const [key, path] of Object.entries(map)) {
    assert.equal(editor.fieldPath(key), path, key);
    assert.match(path, editor.fieldPathPattern);
  }
  assert.equal(editor.fieldSection('gallery[3]'), 'media');
  assert.equal(editor.fieldSection('location.city'), 'location');
  assert.equal(editor.fieldSection('slug'), 'publication');
  assert.equal(editor.fieldSection('desconocido'), null);
  const counts = editor.errorCountBySection({ name: ['x'], 'gallery.0.url': ['x'], 'gallery.1.alt': ['x'], 'lot_size.to_m2': ['x'], slug: ['x'] });
  assert.deepEqual({ ...counts }, { identity: 1, media: 2, features: 1, publication: 1 });
  assert.deepEqual([...editor.editorSections.map((section) => section.label)], ['Identidad', 'Estado comercial', 'Ubicación', 'Medios', 'Características y servicios', 'Documentos y videos', 'Publicación']);
});

function fakeDom(fields) {
  const events = [];
  const section = { hidden: true, dataset: { section: 'media' }, dispatchEvent: (event) => events.push(event) };
  const elements = Object.fromEntries(fields.map((field) => {
    const inner = { focused: false, focus() { this.focused = true; } };
    const element = {
      attrs: {}, scrolled: false, inner,
      matches: () => false,
      querySelector: () => inner,
      closest: () => section,
      scrollIntoView() { this.scrolled = true; },
      focus() {},
      setAttribute(name, value) { this.attrs[name] = value; },
      removeAttribute(name) { delete this.attrs[name]; },
    };
    return [field, element];
  }));
  const root = { querySelector: (selector) => elements[selector.match(/^\[data-field="(.*)"\]$/)?.[1]] ?? null };
  return { root, elements, events };
}

test('focusField opens the section, focuses the control and falls back from item to list', async () => {
  const { root, elements, events } = fakeDom(['gallery[3]', 'features']);
  assert.equal(editor.focusField('gallery[3]', root), true);
  assert.equal(events[0].type, editor.OPEN_SECTION_EVENT);
  assert.equal(events[0].detail, 'media');
  await new Promise((resolve) => setTimeout(resolve, 5));
  assert.equal(elements['gallery[3]'].inner.focused, true);
  assert.equal(elements['gallery[3]'].attrs['data-highlight'], 'true');
  assert.equal(editor.focusField('features[2]', root), true, 'features is one textarea');
  assert.equal(editor.focusField('documents[0]', root), false, 'no control for that path');
  assert.equal(editor.focusField('name"] , [onclick', root), false, 'paths outside the grammar are rejected');
});

test('every editor control carries a data-field path that follows the shared grammar', () => {
  const require = (name) => {
    if (name === 'react/jsx-runtime') return jsx;
    if (name === 'react') return React;
    if (name === 'lucide-react') return new Proxy({}, { get: () => () => null });
    if (name === '@/components/ui/button') return { Button: ({ children, ...props }) => React.createElement('button', props, children) };
    if (name === '@/components/admin/LandingV11Fields') return load('../src/components/admin/LandingV11Fields.tsx', (n) => n === 'react/jsx-runtime' ? jsx : n === 'react' ? React : plainLanding);
    return plainLanding;
  };
  const sections = load('../src/components/admin/web/WebEditorSections.tsx', require);
  const asset = { url: 'https://cdn/a.jpg', title: 'a', mime_type: 'image/jpeg' };
  const project = {
    name: 'Valle Verde', slug: 'valle-verde', summary: 'Bajada', description: '', category: 'LAND_DEVELOPMENT', slogan: null,
    location: { city: 'Palpalá', province: 'Jujuy', address: null }, commercial_status: 'ON_SALE', status_detail: null, status_label: null,
    lot_size: { from_m2: 300, to_m2: null }, services: ['ELECTRICITY'], key_fact: null, maps_url: null, coordinates: null,
    is_visible: true, is_featured: false, sort_order: 0, featured_order: 0,
    cover: { url: asset.url, alt: 'Portada', kind: 'PHOTO' }, logo: { url: asset.url, alt: 'Logo' },
    gallery: [{ url: asset.url, alt: 'Foto', kind: 'PHOTO' }], features: ['Plaza'], documents: [{ url: 'https://cdn/a.pdf', title: 'Plano' }],
    videos: [{ title: 'Recorrido', url: 'https://cdn/v.mp4', poster: asset.url, duration_seconds: 30 }],
  };
  const props = { project, change: () => {}, errors: {}, assets: [asset], canPublish: true, uploader: null, missing: [], onGoTo: () => {} };
  const html = ['IdentitySection', 'StatusSection', 'LocationSection', 'MediaSection', 'FeaturesSection', 'DocumentsSection', 'PublicationSection']
    .map((name) => renderToStaticMarkup(React.createElement(sections[name], props))).join('');
  const paths = [...html.matchAll(/data-field="([^"]*)"/g)].map((match) => match[1]);
  for (const path of paths) assert.match(path, editor.fieldPathPattern, path);
  for (const path of ['name', 'category', 'slogan', 'summary', 'description', 'commercial_status', 'status_detail', 'location.city', 'location.province', 'location.address', 'maps_url', 'coordinates', 'cover', 'logo', 'gallery[0]', 'features', 'services', 'lot_size', 'documents[0]', 'videos[0]', 'slug', 'is_visible', 'is_featured', 'sort_order', 'featured_order']) {
    assert.ok(paths.includes(path), `missing data-field ${path}`);
  }
});

test('EVP-337: the editor mounts the landing preview with the saved URL, never the one being typed', () => {
  const source = fs.readFileSync(new URL('../src/components/admin/web/WebProjectEditor.tsx', import.meta.url), 'utf8');
  assert.match(source, /import \{ LandingPreviewPane \} from "@\/components\/admin\/LandingPreviewPane"/);
  assert.match(source, /savedSlug && !legacy\s*\?\s*<LandingPreviewPane key=\{savedSlug\}/);
  assert.match(source, /onSelect=\{focus\}/);
  assert.doesNotMatch(source, /project\.slug && !legacy/);
});
