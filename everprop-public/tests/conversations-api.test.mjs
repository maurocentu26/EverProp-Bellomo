import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';

const calls = [];
const context = {
  exports: {}, URLSearchParams,
  require(name) {
    if (name.endsWith('/data-mode')) return { isMockDataMode: false };
    if (name.endsWith('/everprop-api')) return { apiFetch: async (path, init = {}) => { calls.push({ path, init }); return { data: [] }; } };
    throw new Error(`unexpected import ${name}`);
  },
};
vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/lib/conversations-api.ts', import.meta.url), 'utf8'), {
  compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
}).outputText, context);
const api = context.exports;

test('inbox filters map to the API query contract', () => {
  assert.equal(api.conversationQuery('all'), '/api/v1/admin/conversations');
  assert.equal(api.conversationQuery('waiting'), '/api/v1/admin/conversations?state=WAITING_HUMAN');
  assert.equal(api.conversationQuery('mine'), '/api/v1/admin/conversations?mine=1');
  assert.equal(api.conversationQuery('unread'), '/api/v1/admin/conversations?unread=1');
  assert.equal(api.conversationQuery('leads'), '/api/v1/admin/conversations?possible_leads=1');
});

test('EVP-125: the possible-leads badge reads the count endpoint', async () => {
  calls.length = 0;
  // The apiFetch mock answers { data: [] }: only the requested path matters here.
  await api.possibleLeadsCount().catch(() => undefined);
  assert.equal(calls.at(-1).path, '/api/v1/admin/conversations/possible-leads/count');
});

test('search is trimmed, encoded, combined with the filter and skipped when too short', () => {
  assert.equal(api.conversationQuery('waiting', '  lote 12B&x=1 '), '/api/v1/admin/conversations?state=WAITING_HUMAN&q=lote+12B%26x%3D1');
  assert.equal(api.conversationQuery('all', ' a '), '/api/v1/admin/conversations');
  assert.equal(api.conversationQuery('all', 'x'.repeat(150)), `/api/v1/admin/conversations?q=${'x'.repeat(100)}`);
});

test('an unconfirmed send is never presented as sent and inbound has no delivery label', () => {
  assert.equal(api.deliveryLabel({ direction: 'OUTBOUND', status: 'UNKNOWN' }), 'Envío sin confirmar');
  assert.equal(api.deliveryLabel({ direction: 'OUTBOUND', status: 'CANCELLED' }), 'Descartado');
  assert.equal(api.deliveryLabel({ direction: 'INBOUND', status: 'RECEIVED' }), null);
  assert.equal(api.STATE_LABELS.TRANSITION_PENDING, 'Tomando control…');
});

test('reply reuses the draft idempotency key and ids are URL-encoded', async () => {
  await api.sendReply('abc/..', 'hola', 'draft-key-000000001');
  const call = calls.at(-1);
  assert.equal(call.path, '/api/v1/admin/conversations/abc%2F../messages');
  assert.deepEqual(JSON.parse(call.init.body), { text: 'hola', idempotency_key: 'draft-key-000000001' });
});

test('internal notes go to their own endpoint, never the reply one, and do not hold the polling cursor', async () => {
  await api.addNote('abc/..', 'ojo con el 12B', 'note-key-000000001');
  const call = calls.at(-1);
  assert.equal(call.path, '/api/v1/admin/conversations/abc%2F../notes');
  assert.deepEqual(JSON.parse(call.init.body), { text: 'ojo con el 12B', idempotency_key: 'note-key-000000001' });
  assert.equal(api.deliveryLabel({ direction: 'INTERNAL', status: 'RECEIVED' }), null);
  assert.equal(api.threadCursor([{ sequence: 1, direction: 'INBOUND', status: 'RECEIVED' }, { sequence: 2, direction: 'INTERNAL', status: 'RECEIVED' }]), 2);
});

test('WhatsApp-style thread helpers: day separators, bubble time and avatar letters', () => {
  const now = new Date(2026, 9, 5, 13, 0);
  assert.equal(api.dayLabel(new Date(2026, 9, 5, 0, 1).toISOString(), now), 'Hoy');
  assert.equal(api.dayLabel(new Date(2026, 9, 4, 23, 59).toISOString(), now), 'Ayer');
  assert.match(api.dayLabel(new Date(2026, 9, 1, 10).toISOString(), now), /1 de octubre/);
  assert.match(api.dayLabel(new Date(2025, 9, 1, 10).toISOString(), now), /2025/);
  assert.doesNotMatch(api.dayLabel(new Date(2026, 9, 1, 10).toISOString(), now, 'short'), /octubre|jueves/);
  assert.equal(api.sameDay(new Date(2026, 9, 5, 0, 1).toISOString(), new Date(2026, 9, 5, 23, 59).toISOString()), true);
  assert.equal(api.sameDay(new Date(2026, 9, 4, 23, 59).toISOString(), new Date(2026, 9, 5, 0, 1).toISOString()), false);
  assert.match(api.clockTime(new Date(2026, 9, 5, 9, 5).toISOString()), /^09:05$/);
  assert.equal(api.initials('tomás  peralta gómez'), 'TP');
  assert.equal(api.initials('Visitante'), 'V');
  assert.equal(api.initials('   '), '?');
});

const msg = (sequence, direction, status, text = `m${sequence}`) => ({ sequence, direction, sender: direction === 'INBOUND' ? 'CONTACT' : 'USER', text, status, at: '' });

test('polling resumes after the last message, or before the oldest send that can still change', () => {
  assert.equal(api.threadCursor([]), 0);
  assert.equal(api.threadCursor([msg(1, 'INBOUND', 'RECEIVED'), msg(2, 'OUTBOUND', 'SENT')]), 2);
  assert.equal(api.threadCursor([msg(1, 'INBOUND', 'RECEIVED'), msg(2, 'OUTBOUND', 'QUEUED'), msg(3, 'OUTBOUND', 'UNKNOWN'), msg(4, 'INBOUND', 'RECEIVED')]), 1);
});

test('merging keeps order and lets a newer delivery status replace the old copy', () => {
  const merged = api.mergeMessages([msg(1, 'INBOUND', 'RECEIVED'), msg(2, 'OUTBOUND', 'QUEUED')], [msg(2, 'OUTBOUND', 'SENT'), msg(3, 'INBOUND', 'RECEIVED')]);
  assert.equal(merged.map((m) => `${m.sequence}:${m.status}`).join(' '), '1:RECEIVED 2:SENT 3:RECEIVED');
});

test('EVP-142: a webhook delivered late is drawn where it happened, marked, and polling still resumes after the newest', () => {
  const at = (minute) => new Date(Date.UTC(2026, 10, 12, 16, minute)).toISOString();
  // Meta delivered "segundo" (sequence 1) before "primero" (sequence 3, written a minute earlier); the bot answered in between.
  const first = api.mergeMessages([], [{ ...msg(1, 'INBOUND', 'RECEIVED', 'segundo'), at: at(1), order_at: at(1) },
    { ...msg(2, 'OUTBOUND', 'SENT', 'respuesta'), at: at(2), order_at: at(2) }]);
  const thread = api.mergeMessages(first, [{ ...msg(3, 'INBOUND', 'RECEIVED', 'primero'), at: at(0), order_at: at(0) }]);
  // Joined strings: arrays built inside the vm context fail deepStrictEqual on their prototype.
  assert.equal(thread.map((m) => m.text).join(' '), 'primero segundo respuesta');
  assert.equal([...api.lateSequences(thread)].join(' '), '3');
  assert.equal(api.threadCursor(thread), 3);
  // Same instant: receipt order decides, and nothing is late.
  const tie = api.mergeMessages([], [{ ...msg(5, 'INBOUND', 'RECEIVED'), at: at(4) }, { ...msg(4, 'INBOUND', 'RECEIVED'), at: at(4) }]);
  assert.equal(tie.map((m) => m.sequence).join(' '), '4 5');
  assert.equal(api.lateSequences(tie).size, 0);
});

test('incremental reads pass the cursor and the list preview names who spoke', async () => {
  calls.length = 0;
  await api.getConversationMessages('a b', 41);
  assert.equal(calls[0].path, '/api/v1/admin/conversations/a%20b/messages?after=41');
  assert.equal(api.previewText({ last_message: { sender: 'BOT', text: 'Hola\n  ¿en qué\tte ayudo?' } }), 'IA: Hola ¿en qué te ayudo?');
  assert.equal(api.previewText({ last_message: { sender: 'CONTACT', text: null } }), 'Contenido no disponible en el panel. Ver en la aplicaci\u00f3n de origen.');
  assert.equal(api.previewText({ last_message: null }), '');
  assert.equal(api.previewText({ last_message: { sender: 'USER', text: null, type: 'IMAGE' } }), 'Asesor: 📷 Foto');
  assert.equal(api.previewText({ last_message: { sender: 'USER', text: 'Plano', type: 'DOCUMENT' } }), 'Asesor: 📄 PDF: Plano');
  assert.equal(api.fileSize(2621440), '2,5 MB');
  assert.equal(api.renderTemplate('Hola {{1}}, el lote {{2}}', ['Ana ', '']), 'Hola Ana, el lote {{2}}');
});

test('reopen sends the observed closed epoch so delayed retries cannot reopen a later closure', async () => {
  await api.reopenConversation('abc/..', 7);
  assert.equal(calls.at(-1).path, '/api/v1/admin/conversations/abc%2F../reopen');
  assert.deepEqual(JSON.parse(calls.at(-1).init.body), { expected_epoch: 7 });
});

// Synthetic provider categories; these do not reproduce a historical Instagram card.
test('nontext descriptions are shared, allowlisted and never replace original text', () => {
  for (const [event_kind, expected] of [['CONTACT', 'Contacto compartido'], ['INTERACTIVE', 'Mensaje interactivo'], ['UNSUPPORTED', 'Contenido no compatible']]) {
    const description = api.messageDescription({ text: null, event_kind });
    assert.ok(description.startsWith(expected));
    assert.equal(api.previewText({ last_message: { sender: 'CONTACT', text: null, event_kind } }), description);
  }
  assert.equal(api.messageDescription({ text: 'Mi texto\noriginal', event_kind: 'CONTACT' }), 'Mi texto\noriginal');
  assert.equal(api.messageDescription({ text: null, event_kind: 'https://private.example/phone' }), 'Contenido no disponible en el panel. Ver en la aplicación de origen.');
  assert.equal(api.messageDescription({ text: null, type: 'AUDIO' }), 'Audio. Ver en la aplicación de origen.');
  for (const event_kind of ['UNKNOWN', '__proto__', 'constructor']) {
    assert.equal(api.messageDescription({ text: null, type: 'CONTACT', event_kind }), 'Contenido no disponible en el panel. Ver en la aplicación de origen.');
  }
});

test('the assistant handoff reasons the API can return have a label (EVP-247)', () => {
  for (const reason of ['USER_REQUEST', 'NO_EVIDENCE', 'TOOL_FAILURE', 'COMMERCIAL_EXCEPTION', 'QUALIFIED_LEAD']) {
    assert.ok(api.HANDOFF_REASONS[reason], reason);
  }
  assert.equal(api.HANDOFF_REASONS.QUALIFIED_LEAD, 'Cliente calificado, listo para avanzar');
});
