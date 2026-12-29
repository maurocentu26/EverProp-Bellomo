import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';

const read = (path) => fs.readFileSync(new URL(path, import.meta.url), 'utf8');
const compile = (path) => ts.transpileModule(read(path), { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText;

function setup() {
  const calls = [];
  const apiFetch = async (path, init) => {
    calls.push({ path, init });
    if (path.endsWith('/upload-url')) return { data: { upload_url: 'https://r2.example/pending', public_url: 'https://public.example/reel.mp4', upload_token: 'token', headers: {} } };
    if (path.endsWith('/confirm')) return { data: { url: 'https://public.example/reel.mp4' } };
    return { data: [] };
  };
  const landing = { exports: {}, Headers, AbortSignal, Error, require: () => ({ apiFetch }), fetch: async (url, init) => { calls.push({ url, init }); return { ok: true }; } };
  vm.runInNewContext(compile('../src/lib/project-landing.ts'), landing);
  const context = { exports: {}, AbortSignal, require: (name) => name === '@/lib/everprop-api' ? { apiFetch } : landing.exports };
  vm.runInNewContext(compile('../src/lib/landing-promotions.ts'), context);
  return { ...context.exports, calls };
}

test('EVP-360: a reel is uploaded to R2, confirmed in its project and the list is saved whole', async () => {
  const { uploadPromotion, savePromotions, calls } = setup();
  const url = await uploadPromotion('p-1', new File(['reel'], 'reel.mp4', { type: 'video/mp4' }));
  assert.equal(url, 'https://public.example/reel.mp4');
  assert.deepEqual(JSON.parse(calls[0].init.body), { filename: 'reel.mp4', mime_type: 'video/mp4', file_size: 4 });
  assert.equal(calls[1].init.credentials, 'omit');
  assert.equal(calls[2].path, '/api/v1/admin/projects/p-1/landing/media/confirm');
  await savePromotions([{ project_public_id: 'p-1', project_name: 'Uno', project_visible: true, media_url: url, media_type: 'video', is_active: true }]);
  assert.equal(calls[3].path, '/api/v1/admin/web/promotions');
  assert.equal(calls[3].init.method, 'PUT');
  assert.deepEqual(JSON.parse(calls[3].init.body), { promotions: [{ project_public_id: 'p-1', media_url: url, is_active: true }] });
});

test('EVP-360: only mp4 up to 100 MB or images up to 15 MB, rejected before asking for a ticket', async () => {
  const { uploadPromotion, calls } = setup();
  for (const file of [{ type: 'video/quicktime', size: 10 }, { type: 'image/heic', size: 10 }, { type: 'application/pdf', size: 10 }, { type: 'image/png', size: 15 * 1024 * 1024 + 1 }, { type: 'video/mp4', size: 0 }, { type: 'video/mp4', size: 100 * 1024 * 1024 + 1 }]) {
    await assert.rejects(uploadPromotion('p-1', file), /MP4 de hasta 100 MB o una imagen JPEG, PNG o WebP de hasta 15 MB/);
  }
  assert.equal(calls.length, 0);
});

test('EVP-360: a placa follows the same upload path as a reel', async () => {
  const { uploadPromotion, calls } = setup();
  await uploadPromotion('p-1', new File(['placa'], 'placa.png', { type: 'image/png' }));
  assert.deepEqual(JSON.parse(calls[0].init.body), { filename: 'placa.png', mime_type: 'image/png', file_size: 5 });
  assert.equal(calls[2].path, '/api/v1/admin/projects/p-1/landing/media/confirm');
});

test('EVP-360: reordering keeps every reel and ignores moves out of range', () => {
  const { movePromotion, MAX_PROMOTIONS } = setup();
  assert.equal(MAX_PROMOTIONS, 3);
  assert.deepEqual([...movePromotion(['a', 'b', 'c'], 2, 0)], ['c', 'a', 'b']);
  assert.deepEqual([...movePromotion(['a', 'b', 'c'], 0, 1)], ['b', 'a', 'c']);
  assert.deepEqual([...movePromotion(['a', 'b'], 0, -1)], ['a', 'b']);
});

test('EVP-360: the section is reachable from the web module and names its controls', () => {
  assert.match(read('../src/components/sidebar/navigation.ts'), /title: "Promociones", href: "\/admin\/web\/promociones"/);
  assert.match(read('../src/components/admin/web/WebProjectList.tsx'), /href="\/admin\/web\/promociones"/);
  const view = read('../src/components/admin/web/WebPromotions.tsx');
  assert.match(view, /accept="video\/mp4,image\/jpeg,image\/png,image\/webp"/);
  assert.match(view, /alt=\{`Placa de/);
  assert.match(view, /1080 × 1920/);
  assert.match(view, /role="alert"/);
  assert.match(view, /project\.can_publish && project\.is_visible/);
});
