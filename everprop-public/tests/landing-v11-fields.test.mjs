import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
import * as jsx from 'react/jsx-runtime';

function load(path, require) {
  const scope = { exports: {}, require };
  vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL(path, import.meta.url), 'utf8'), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, jsx: ts.JsxEmit.ReactJSX },
  }).outputText, scope);
  return scope.exports;
}
const landing = load('../src/lib/project-landing.ts', () => ({}));
const Fields = load('../src/components/admin/LandingV11Fields.tsx', name => name === 'react/jsx-runtime' ? jsx : landing).default;
function controls(node) {
  if (!node || typeof node !== 'object') return [];
  if (Array.isArray(node)) return node.flatMap(controls);
  return [node, ...controls(node.props?.children)];
}
function editor(initial = {}, errors = {}) {
  let project = { public_id: 'test-project', services: [], ...initial };
  return {
    input(id) { return controls(Fields({ project, errors, change: patch => { project = { ...project, ...patch }; } })).find(n => n.props?.id === id); },
    set(id, value) { this.input(id).props.onChange({ target: { value } }); },
    payload() { return JSON.parse(JSON.stringify(landing.landingPayload(project))); },
  };
}

test('EVP-223 text, sizes and coordinates survive serialization and can all be cleared', () => {
  const e = editor();
  for (const [id, value] of Object.entries({ slogan: 'Sueños', status_detail: 'Con posesión', key_fact: 'Dato', maps_url: 'https://maps.app.goo.gl/test', 'lot_size.from_m2': '300', 'lot_size.to_m2': '900', 'coordinates.lat': '0', 'coordinates.lng': '-65.2' })) e.set(id, value);
  const stored = e.payload();
  assert.deepEqual(stored.lot_size, { from_m2: 300, to_m2: 900 });
  assert.deepEqual(stored.coordinates, { lat: 0, lng: -65.2 });
  const reloaded = editor(stored);
  for (const id of ['slogan', 'status_detail', 'key_fact', 'maps_url', 'lot_size.from_m2', 'lot_size.to_m2', 'coordinates.lat', 'coordinates.lng']) reloaded.set(id, '');
  for (const key of ['slogan', 'status_detail', 'key_fact', 'maps_url', 'lot_size', 'coordinates']) assert.equal(reloaded.payload()[key], null, key);
});

test('EVP-223 status vocabulary exposes six choices and never introduces Pre-venta', () => {
  const e = editor();
  assert.equal(Object.keys(landing.commercialStatuses).length, 6);
  for (const [value, label] of Object.entries(landing.commercialStatuses)) {
    e.set('commercial_status', value);
    assert.equal(e.payload().commercial_status, value);
    assert.equal(e.payload().status_label, label);
    assert.doesNotMatch(label, /pre.?venta/i);
  }
  e.set('commercial_status', '');
  assert.equal(e.payload().commercial_status, null);
  assert.equal(e.payload().status_label, null);
});

test('EVP-223 nested validation errors are programmatically linked to numeric controls', () => {
  const e = editor({}, { lot_size: ['Completá las medidas'], coordinates: ['Completá las coordenadas'] });
  for (const [id, group] of [['lot_size.from_m2', 'lot_size'], ['lot_size.to_m2', 'lot_size'], ['coordinates.lat', 'coordinates'], ['coordinates.lng', 'coordinates']]) {
    assert.equal(e.input(id).props['aria-invalid'], true, id);
    assert.ok(e.input(id).props['aria-describedby'].includes(`${group}-error`), id);
  }
});
