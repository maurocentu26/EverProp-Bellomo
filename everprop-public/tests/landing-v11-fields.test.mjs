import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import * as jsx from 'react/jsx-runtime';

function load(path, require) {
  const scope = { exports: {}, require, URL };
  vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL(path, import.meta.url), 'utf8'), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
  }).outputText, scope);
  return scope.exports;
}
const landing = load('../src/lib/project-landing.ts', () => ({}));
const ui = load('../src/components/admin/LandingV11Fields.tsx', name => name === 'react/jsx-runtime' ? jsx : name === 'react' ? React : landing);

function nodes(node) {
  if (!node || typeof node !== 'object') return [];
  if (Array.isArray(node)) return node.flatMap(nodes);
  return [node, ...nodes(node.props?.children)];
}
// Componentes sin hooks: se ejecutan como función para disparar sus onChange/onClick.
function form(Component, initial = {}) {
  let project = { public_id: 'p', services: [], lot_size: null, commercial_status: null, status_detail: null, ...initial };
  const tree = () => nodes(Component({ project, errors: {}, change: patch => { project = { ...project, ...patch }; } }));
  return {
    find: predicate => tree().find(n => n.props && predicate(n.props))?.props,
    get project() { return JSON.parse(JSON.stringify(landing.landingPayload(project))); },
  };
}
const html = (Component, props) => renderToStaticMarkup(React.createElement(Component, { change: () => {}, errors: {}, ...props }));

test('EVP-223 coordinates are pasted as "lat, lng" and invalid text never becomes a coordinate', () => {
  assert.deepEqual({ ...landing.parseCoordinates('-24.252904, -65.281082') }, { lat: -24.252904, lng: -65.281082 });
  assert.deepEqual({ ...landing.parseCoordinates(' 0 -65,2 ') }, { lat: 0, lng: -65.2 });
  assert.equal(landing.parseCoordinates(''), null);
  for (const bad of ['-24.25,', 'abc', '-91, 10', '10, 181', '1, 2, 3']) assert.equal(landing.parseCoordinates(bad), undefined, bad);
});

test('EVP-223 Maps links follow the hosts accepted by the API', () => {
  for (const ok of ['https://maps.app.goo.gl/VDN1AE76KfQz9Wxr8', 'https://www.google.com/maps/place/x', 'https://goo.gl/maps/abc', 'https://www.google.com.ar/maps/@-24,-65,15z']) assert.equal(landing.isGoogleMapsUrl(ok), true, ok);
  for (const bad of ['http://maps.app.goo.gl/x', 'https://www.google.com/search?q=x', 'https://goo.gl/abc', 'https://evil.com/maps', 'no es url']) assert.equal(landing.isGoogleMapsUrl(bad), false, bad);
});

test('EVP-223 status buttons set and clear the status, and the composed label never says Pre-venta', () => {
  const f = form(ui.StatusFields, { status_detail: 'Obras casi finalizadas' });
  assert.equal(Object.keys(landing.commercialStatuses).length, 6);
  for (const [value, label] of Object.entries(landing.commercialStatuses)) {
    f.find(p => p.type === 'radio' && p.value === value).onChange();
    assert.equal(f.project.commercial_status, value);
    assert.equal(f.project.status_label, `${label} · Obras casi finalizadas`);
    assert.doesNotMatch(label, /pre.?venta/i);
  }
  f.find(p => p.children === 'Quitar estado').onClick();
  assert.equal(f.project.commercial_status, null);
  assert.equal(f.project.status_label, null);
});

test('EVP-223 lot sizes and services are stored and can be cleared; basics are added without duplicates', () => {
  const f = form(ui.LotFields, { services: ['SEWER', 'CURB'] });
  f.find(p => p.id === 'lot_size.from_m2').onChange({ target: { value: '200' } });
  f.find(p => p.id === 'lot_size.to_m2').onChange({ target: { value: '900' } });
  assert.deepEqual(f.project.lot_size, { from_m2: 200, to_m2: 900 });
  f.find(p => p.children === 'Marcar los básicos').onClick();
  assert.deepEqual(f.project.services, ['SEWER', 'CURB', 'ELECTRICITY', 'DRINKING_WATER', 'STREET_OPENING']);
  const sewer = f.find(p => Array.isArray(p.children) && p.children.includes('Cloaca')).children.find(c => c?.props?.type === 'checkbox');
  sewer.props.onChange({ target: { checked: false } });
  assert.deepEqual(f.project.services, ['CURB', 'ELECTRICITY', 'DRINKING_WATER', 'STREET_OPENING']);
  f.find(p => p.id === 'lot_size.from_m2').onChange({ target: { value: '' } });
  f.find(p => p.id === 'lot_size.to_m2').onChange({ target: { value: '' } });
  assert.equal(f.project.lot_size, null);
});

test('EVP-223 nested 422 errors are shown and linked to their controls', () => {
  const errors = { 'services.1': ['Servicio inválido.'], 'lot_size.to_m2': ['El máximo debe ser igual o mayor al mínimo.'], 'coordinates.lat': ['Latitud requerida.'], commercial_status: ['Elegí un estado.'] };
  const project = { services: [], lot_size: { from_m2: 900, to_m2: 200 }, coordinates: { lat: null, lng: -65 }, commercial_status: null };
  const markup = html(ui.LotFields, { project, errors }) + html(ui.MapFields, { project, errors }) + html(ui.StatusFields, { project, errors });
  for (const message of Object.values(errors).flat()) assert.ok(markup.includes(message), message);
  for (const id of ['lot_size', 'services', 'coordinates', 'commercial_status']) assert.match(markup, new RegExp(`aria-describedby="[^"]*${id}-error`), id);
  assert.ok(markup.includes('Sin estado: el proyecto no puede publicarse.'));
});

test('EVP-223 card preview shows what the landing card will show and hides empty fields', () => {
  const full = html(ui.LandingCardPreview, { project: { name: 'Palpalá', slogan: 'Tierra de Sueños', summary: 'Bajada', commercial_status: 'IN_WORKS', status_detail: 'Obras casi finalizadas', lot_size: { from_m2: 200, to_m2: 900 }, key_fact: 'No se ve', cover: null, logo: null } });
  for (const text of ['Palpalá', 'Tierra de Sueños', 'En obra · Obras casi finalizadas', 'Lotes de 200 a 900 m²']) assert.ok(full.includes(text), text);
  assert.ok(!full.includes('No se ve'), 'key_fact only when there is no lot size');
  const rental = html(ui.LandingCardPreview, { project: { name: 'Galería', slogan: null, summary: '', commercial_status: 'FOR_RENT', status_detail: null, lot_size: null, key_fact: 'Chijra - (36 locales)', cover: null, logo: null } });
  assert.ok(rental.includes('Chijra - (36 locales)'));
  assert.ok(!rental.includes('italic'), 'no empty slogan line');
});
