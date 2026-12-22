import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
import React from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import * as jsx from 'react/jsx-runtime';

// Helper to compile TS to CJS
const compile = (relativePath) =>
  ts.transpileModule(fs.readFileSync(new URL(relativePath, import.meta.url), 'utf8'), {
    compilerOptions: {
      module: ts.ModuleKind.CommonJS,
      target: ts.ScriptTarget.ES2022,
      jsx: ts.JsxEmit.ReactJSX,
    },
  }).outputText;

// Transpile project-landing.ts
const landingExports = {
  exports: {},
  require: () => ({
    apiFetch: async () => ({ data: {} }),
  }),
};
vm.runInNewContext(compile('../src/lib/project-landing.ts'), landingExports);
const { landingPayload } = landingExports.exports;

test('EVP-90: landingPayload cleans metadata and prepares clean landing payload', () => {
  const sampleProject = {
    public_id: 'p-123',
    slug: 'el-rocio',
    name: 'El Rocío',
    is_visible: true,
    sort_order: 10,
    featured_order: 0,
    summary: 'Barrio abierto en San Lorenzo Chico',
    description: 'Extensa descripción con detalles del desarrollo.',
    category: 'LAND_DEVELOPMENT',
    status_label: 'En pozo',
    commercial_status: 'OFF_PLAN',
    status_detail: null,
    slogan: 'Tierra de sueños',
    lot_size: { from_m2: 300, to_m2: null },
    services: ['ELECTRICITY', 'DRINKING_WATER'],
    key_fact: null,
    maps_url: 'https://maps.app.goo.gl/example',
    coordinates: { lat: -24.25, lng: -65.28 },
    is_featured: false,
    location: {
      city: 'San Lorenzo',
      province: 'Salta',
      address: 'Ruta 28 km 4',
    },
    cover: {
      url: 'https://example.com/cover.jpg',
      alt: 'Acceso principal',
      kind: 'PHOTO',
    },
    logo: {
      url: 'https://example.com/logo.png',
      alt: 'Logo El Rocío',
    },
    gallery: [
      {
        url: 'https://example.com/gal1.jpg',
        alt: 'Vista aérea',
        kind: 'RENDER',
      },
    ],
    features: ['Agua corriente', 'Luz subterránea', 'Seguridad 24hs'],
    documents: [],
    updated_at: '2026-10-28T14:00:00Z',
  };

  const payload = landingPayload(sampleProject);

  assert.equal(payload.slug, 'el-rocio');
  assert.equal(payload.is_visible, true);
  assert.equal(payload.category, 'LAND_DEVELOPMENT');
  assert.equal(payload.status_label, 'En pozo');
  assert.equal(payload.commercial_status, 'OFF_PLAN');
  assert.deepEqual(payload.services, ['ELECTRICITY', 'DRINKING_WATER']);
  assert.deepEqual(payload.coordinates, { lat: -24.25, lng: -65.28 });
  assert.equal(payload.summary, 'Barrio abierto en San Lorenzo Chico');
  assert.equal(payload.cover.url, 'https://example.com/cover.jpg');
  assert.equal(payload.logo.url, 'https://example.com/logo.png');
  assert.deepEqual(payload.features, ['Agua corriente', 'Luz subterránea', 'Seguridad 24hs']);
  assert.equal('public_id' in payload, false, 'public_id must be stripped from payload');
  assert.equal('updated_at' in payload, false, 'updated_at must be stripped from payload');
});

test('EVP-90/EVP-341: the web module lists projects with search, category and web status filters', () => {
  const editor = { exports: {}, require: () => ({}) };
  vm.runInNewContext(compile('../src/lib/landing-editor.ts'), editor);
  const context = {
    exports: {},
    require: (name) => {
      if (name === 'react/jsx-runtime') return jsx;
      if (name === 'react') return React;
      if (name === 'next/link') return { default: ({ children, href, ...props }) => React.createElement('a', { href, ...props }, children) };
      if (name === 'lucide-react') return new Proxy({}, { get: (_, prop) => (props) => React.createElement('span', { 'data-icon': String(prop), ...props }) });
      if (name === '@/components/ui/button') return { Button: ({ children, ...props }) => React.createElement('button', props, children) };
      if (name === '@/lib/everprop-api') return { apiFetch: () => new Promise(() => {}) };
      if (name === '@/lib/landing-editor') return editor.exports;
      if (name === '@/lib/project-landing') return landingExports.exports;
      throw new Error(`Unhandled mock require: ${name}`);
    },
  };
  vm.runInNewContext(compile('../src/components/admin/web/WebProjectList.tsx'), context);
  const html = renderToStaticMarkup(React.createElement(context.exports.default, {}));

  assert.ok(html.includes('Módulo web'), 'Should have main title');
  assert.ok(html.includes('Buscar por nombre, URL, eslogan o ciudad'), 'Should have search placeholder');
  for (const label of ['Loteo', 'Huasi', 'Comercial', 'Publicado', 'Cambios sin publicar', 'Oculto', 'Sin configurar']) assert.ok(html.includes(label), label);
  assert.ok(html.includes('Cargando proyectos'), 'Loading state while the API answers');
  assert.ok(!html.includes('bg-gradient'), 'Must not contain gradients (corporate design system)');
});