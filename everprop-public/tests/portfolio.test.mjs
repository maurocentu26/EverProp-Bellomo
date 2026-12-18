import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';

const read = path => fs.readFileSync(new URL(path, import.meta.url), 'utf8');
const load = (path, modules = {}) => {
  const context = { exports: {}, Intl, Date, URLSearchParams, Promise, require: name => { if (name in modules) return modules[name]; throw Error(name); } };
  vm.runInNewContext(ts.transpileModule(read(path), { compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 } }).outputText, context);
  return context.exports;
};
const calls = [];
const api = mock => load('../src/lib/portfolio-api.ts', {
  '@/lib/everprop-api': { apiFetch: (path, init) => { calls.push(path); return Promise.resolve({ data: [], meta: {}, init }); } },
  '@/lib/data-mode': { isMockDataMode: mock },
  '@/data/portfolio-sample': load('../src/data/portfolio-sample.ts'),
});
const ALL = ['ACTIVE', 'EXPIRING', 'EXPIRED'];

test('EVP-232 expiry text: Argentine day/month, singular, plural, today and fallen', () => {
  const { portfolioExpiryText } = api(false);
  // 23:59:59.999 in Argentina is 02:59:59.999Z the next day: the date shown must stay the Argentine one.
  const expires_at = '2026-12-23T02:59:59.999Z';
  assert.equal(portfolioExpiryText({ status: 'ACTIVE', expires_at, business_days_left: 9 }), '22/12 · 9 días hábiles');
  assert.equal(portfolioExpiryText({ status: 'EXPIRING', expires_at, business_days_left: 1 }), '22/12 · 1 día hábil');
  assert.equal(portfolioExpiryText({ status: 'EXPIRING', expires_at, business_days_left: 0 }), '22/12 · vence hoy');
  assert.equal(portfolioExpiryText({ status: 'EXPIRED', expires_at, business_days_left: 0 }), 'Venció el 22/12');
  assert.equal(portfolioExpiryText({ status: 'EXPIRED', expires_at: '2026-12-05T02:59:59.999Z', business_days_left: 0 }), 'Venció el 04/12');
});

test('EVP-232 API mode calls the contract endpoint; advisor only when chosen', async () => {
  const { loadPortfolio } = api(false);
  calls.length = 0;
  await loadPortfolio({ advisor: '', status: ['ACTIVE', 'EXPIRING'], page: 1 });
  await loadPortfolio({ advisor: 'b1100000-0000-4000-8000-000000000101', status: ['EXPIRED'], page: 2 });
  assert.deepEqual(calls, [
    '/api/v1/admin/portfolio?status=ACTIVE%2CEXPIRING&page=1',
    '/api/v1/admin/portfolio?status=EXPIRED&page=2&advisor=b1100000-0000-4000-8000-000000000101',
  ]);
});

test('EVP-232 sample covers every state, filters like the API and keeps totals consistent', async () => {
  const { loadPortfolio } = api(true);
  const team = await loadPortfolio({ advisor: '', status: ALL, page: 1 });
  assert.deepEqual(new Set(team.data.map(item => item.status)), new Set(ALL));
  for (const item of team.data) {
    const fallen = Date.parse(item.expires_at) < Date.now();
    assert.equal(item.status, fallen ? 'EXPIRED' : item.business_days_left <= 3 ? 'EXPIRING' : 'ACTIVE');
    if (fallen) assert.equal(item.business_days_left, 0);
    assert.match(item.lead_id, /^l\d+$/);
  }
  const sum = list => list.meta.totals.active + list.meta.totals.expiring + list.meta.totals.expired;
  assert.equal(sum(team), team.data.length);
  assert.deepEqual(team.data.map(item => item.expires_at), team.data.map(item => item.expires_at).sort());
  assert.equal(team.meta.by_advisor.reduce((n, row) => n + row.active + row.expiring + row.expired, 0), team.data.length);

  const own = await loadPortfolio({ advisor: 'usr-sales', status: ['EXPIRING'], page: 1 });
  assert.ok(own.data.length > 0 && own.data.every(item => item.holder.id === 'usr-sales' && item.status === 'EXPIRING'));
  assert.equal(own.meta.totals.expiring, own.data.length);
  for (const id of ['usr-sales', 'usr-sales-2']) {
    const states = (await loadPortfolio({ advisor: id, status: ALL, page: 1 })).data.map(item => item.status);
    assert.deepEqual(new Set(states), new Set(ALL), `${id} has every state in preview`);
  }
});

test('EVP-232 access follows the contract roles; rotator and tester never see the portfolio', () => {
  const access = (mock, role) => ({ ...api(mock).portfolioAccess(mock ? { source: 'demo', role } : { source: 'api', apiRole: role }) });
  assert.deepEqual(access(false, 'TENANT_ADMIN'), { allowed: true, seesTeam: true });
  assert.deepEqual(access(false, 'SALES_MANAGER'), { allowed: true, seesTeam: true });
  assert.deepEqual(access(false, 'READ_ONLY'), { allowed: true, seesTeam: true });
  assert.deepEqual(access(false, 'SALES_ADVISOR'), { allowed: true, seesTeam: false });
  for (const role of ['ROTATOR', 'ASSISTANT_TESTER', '']) assert.deepEqual(access(false, role), { allowed: false, seesTeam: false });
  assert.deepEqual(access(true, 'ADMIN'), { allowed: true, seesTeam: true });
  assert.deepEqual(access(true, 'ADVISOR'), { allowed: true, seesTeam: false });
  for (const role of ['ROTATOR', 'TESTER', 'ENGINEER']) assert.deepEqual(access(true, role), { allowed: false, seesTeam: false });
  assert.deepEqual({ ...api(false).portfolioAccess(null) }, { allowed: false, seesTeam: false });
});

test('EVP-232 eligibility texts use the configured N and D', () => {
  const { portfolioEligibilityText, portfolioBadgeText } = api(false);
  const base = { eligible: false, follow_ups_in_window: 1, required: 2, window_business_days: 10, missing: 1, reason: 'NOT_ENOUGH_FOLLOW_UPS' };
  assert.equal(portfolioEligibilityText(base), 'Falta 1 seguimiento en los últimos 10 días hábiles para agregarlo.');
  assert.equal(portfolioEligibilityText({ ...base, missing: 3, window_business_days: 15 }), 'Faltan 3 seguimientos en los últimos 15 días hábiles para agregarlo.');
  assert.equal(portfolioEligibilityText({ ...base, eligible: true, reason: null, follow_ups_in_window: 4 }), 'Cumple la condición: 4 seguimientos en los últimos 10 días hábiles.');
  for (const reason of ['ALREADY_IN_PORTFOLIO', 'LEAD_CLOSED', 'LEAD_UNASSIGNED', 'NOT_YOUR_LEAD']) assert.ok(portfolioEligibilityText({ ...base, reason }).length > 0, reason);
  const badge = { holder_id: 'usr-sales', holder_name: 'Lucas Albarracín', status: 'ACTIVE', expires_at: '2026-12-23T02:59:59.999Z' };
  assert.equal(portfolioBadgeText(badge), 'En cartera de Lucas Albarracín · vence 22/12');
  assert.equal(portfolioBadgeText({ ...badge, status: 'EXPIRING' }), 'En cartera de Lucas Albarracín · por vencer el 22/12');
  assert.equal(portfolioBadgeText({ ...badge, status: 'EXPIRED', expires_at: '2026-12-05T02:59:59.999Z' }), 'Cartera caída el 04/12');
});

test('EVP-232 lead portfolio calls: GET, POST with Idempotency-Key, DELETE, lead id encoded', async () => {
  const seen = [];
  const { loadLeadPortfolio, addLeadToPortfolio, removeLeadFromPortfolio } = load('../src/lib/portfolio-api.ts', {
    '@/lib/everprop-api': { apiFetch: (path, init = {}) => { seen.push([init.method || 'GET', path, init.headers?.['Idempotency-Key']]); return Promise.resolve({ data: { entry: null } }); } },
    '@/lib/data-mode': { isMockDataMode: false },
    '@/data/portfolio-sample': {},
  });
  await loadLeadPortfolio('a/b', {});
  await addLeadToPortfolio('lead-1', 'key-1', {});
  await removeLeadFromPortfolio('lead-1');
  assert.deepEqual(seen, [
    ['GET', '/api/v1/admin/leads/a%2Fb/portfolio', undefined],
    ['POST', '/api/v1/admin/leads/lead-1/portfolio', 'key-1'],
    ['DELETE', '/api/v1/admin/leads/lead-1/portfolio', undefined],
  ]);
});

test('EVP-232 sample lead flow: eligible add, one short, not yours, closed, reassignment, renewal, removal', async () => {
  const { loadLeadPortfolio, addLeadToPortfolio, removeLeadFromPortfolio, loadPortfolio } = api(true);
  const lucas = { actorId: 'usr-sales', seesTeam: false, agentId: 'usr-sales', agentName: 'Lucas Albarracín', closed: false, followUpDates: [] };
  const valentina = { ...lucas, actorId: 'usr-sales-2', agentId: 'usr-sales-2', agentName: 'Valentina Morales' };

  const eligible = await loadLeadPortfolio('l1', { ...lucas, leadName: 'Esteban Benítez' });
  assert.equal(eligible.entry, null);
  assert.equal(eligible.eligibility.eligible, true);
  assert.equal(eligible.can_add, true);
  await addLeadToPortfolio('l1', 'key', { ...lucas, leadName: 'Esteban Benítez' });
  const added = await loadLeadPortfolio('l1', lucas);
  assert.equal(added.entry.status, 'ACTIVE');
  assert.equal(added.entry.business_days_left, 10);
  assert.equal(added.entry.holder.name, 'Lucas Albarracín');
  assert.equal(added.eligibility.reason, 'ALREADY_IN_PORTFOLIO');
  assert.ok((await loadPortfolio({ advisor: 'usr-sales', status: ['ACTIVE'], page: 1 })).data.some(item => item.lead_id === 'l1'));

  const short = await loadLeadPortfolio('l2', valentina);
  assert.deepEqual([short.eligibility.reason, short.eligibility.missing], ['NOT_ENOUGH_FOLLOW_UPS', 1]);
  await assert.rejects(addLeadToPortfolio('l2', 'key', { ...valentina, leadName: 'Mariana' }));
  assert.equal((await loadLeadPortfolio('l2', { ...valentina, followUpDates: [new Date().toISOString()] })).eligibility.eligible, true);

  const notYours = await loadLeadPortfolio('l2', { ...valentina, actorId: 'usr-sales' });
  assert.deepEqual([notYours.eligibility.reason, notYours.can_add], ['NOT_YOUR_LEAD', false]);
  // Contract: only the assigned advisor adds, not even an admin; the admin can still remove.
  const asAdmin = await loadLeadPortfolio('l2', { ...valentina, actorId: 'usr-admin', seesTeam: true });
  assert.deepEqual([asAdmin.can_add, asAdmin.eligibility.reason], [false, 'NOT_YOUR_LEAD']);
  assert.equal((await loadLeadPortfolio('l4', { ...valentina, actorId: 'usr-admin', seesTeam: true })).can_remove, true);
  assert.equal((await loadLeadPortfolio('l1', { ...lucas, closed: true })).eligibility.reason, 'ALREADY_IN_PORTFOLIO');
  assert.equal((await loadLeadPortfolio('l10', { ...lucas, closed: true })).eligibility.reason, 'LEAD_CLOSED');
  assert.equal((await loadLeadPortfolio('l10', { ...lucas, agentId: undefined })).eligibility.reason, 'LEAD_UNASSIGNED');

  // Reassignment moves the portfolio to the new advisor.
  assert.equal((await loadLeadPortfolio('l3', valentina)).entry.holder.id, 'usr-sales-2');
  // A newer follow-up renews an expiring entry for the full protection period.
  assert.equal((await loadLeadPortfolio('l8', lucas)).entry.status, 'EXPIRING');
  const renewed = await loadLeadPortfolio('l8', { ...lucas, followUpDates: [new Date().toISOString()] });
  assert.deepEqual([renewed.entry.status, renewed.entry.business_days_left, renewed.can_remove], ['ACTIVE', 10, true]);
  // A fallen entry is not renewed by a follow-up: it has to be added again.
  const fallen = await loadLeadPortfolio('l5', { ...lucas, followUpDates: [new Date().toISOString()] });
  assert.deepEqual([fallen.entry.status, fallen.can_remove, fallen.eligibility.reason], ['EXPIRED', false, 'NOT_ENOUGH_FOLLOW_UPS']);

  await removeLeadFromPortfolio('l8');
  const removed = await loadLeadPortfolio('l8', lucas);
  assert.deepEqual([removed.entry, removed.can_remove], [null, false]);
});

test('EVP-232 lead detail: panel mounted, add reported to the header, renew opens the follow-up', () => {
  const panel = read('../src/components/admin/LeadPortfolioPanel.tsx');
  // EVP-302: the header offers it only to who can add an eligible lead; the panel keeps the reason when it is not.
  assert.match(panel, /state && !error && state\.can_add && state\.eligibility\.eligible \? \(busy \? "busy" : "ready"\) : null/);
  assert.doesNotMatch(panel, />\s*Agregar a cartera\s*</);
  assert.match(panel, /portfolioEligibilityText\(eligibility\)/);
  assert.match(panel, /onClick=\{onRenew\}/);
  // One key per lead and click; kept only for retries that may have reached the server.
  assert.match(panel, /if \(addKey\.current\?\.leadId !== lead\.id\) addKey\.current = \{ leadId: lead\.id, key: crypto\.randomUUID\(\) \}/);
  assert.match(panel, /if \(!\(reason instanceof EverpropApiError && keepsIdempotencyKey\(reason\.status\)\)\) addKey\.current = null;/);
  const { keepsIdempotencyKey } = api(false);
  for (const status of [0, 408, 429, 500, 503]) assert.equal(keepsIdempotencyKey(status), true, String(status));
  for (const status of [400, 403, 404, 409, 422]) assert.equal(keepsIdempotencyKey(status), false, String(status));
  const detail = read('../src/components/admin/LeadDetailView.tsx');
  assert.match(detail, /<LeadPortfolioPanel lead=\{lead\} agentName=\{assignedAgent\?\.name\} followUps=\{leadFollowUpItems\} onRenew=\{\(\) => setFollowUpEditorOpen\(true\)\} onBadge=\{setPortfolioBadge\} addRef=\{addToPortfolio\} onAddState=\{setPortfolioAdd\} \/>/);
  // EVP-302: a button in the action row from 768px up, and an item of "Más acciones" below that; both lock while adding.
  const actions = detail.slice(detail.indexOf('className="lead-record-actions'), detail.indexOf('</DropdownMenuContent>'));
  assert.equal((actions.match(/\{portfolioAdd && \(/g) || []).length, 2);
  assert.equal((actions.match(/disabled=\{portfolioAdd === "busy"\}/g) || []).length, 2);
  assert.match(actions, /className="max-md:hidden! min-h-11/);
  assert.match(actions, /<DropdownMenuItem className="min-h-11[^"]*md:hidden"/);
});

test('EVP-302 project filter: server params, options, OR with "Sin proyecto" and totals in the sample', async () => {
  const sent = [];
  const live = load('../src/lib/portfolio-api.ts', {
    '@/lib/everprop-api': { apiFetch: path => { sent.push(new URL(path, 'http://x').searchParams); return Promise.resolve({ data: [], meta: {} }); } },
    '@/lib/data-mode': { isMockDataMode: false },
    '@/data/portfolio-sample': {},
  });
  await live.loadPortfolio({ advisor: 'a1', status: ['ACTIVE'], page: 1, projects: ['p1', 'none', 'p2'] });
  assert.deepEqual(sent[0].getAll('project_id[]'), ['p1', 'p2']);
  assert.deepEqual([sent[0].get('without_project'), sent[0].get('advisor')], ['1', 'a1']);
  await live.loadPortfolio({ advisor: '', status: ['ACTIVE'], page: 1, projects: [] });
  assert.equal(sent[1].has('project_id[]') || sent[1].has('without_project'), false);

  const { loadPortfolio, WITHOUT_PROJECT } = api(true);
  const load2 = (projects, advisor = '') => loadPortfolio({ advisor, status: ['ACTIVE', 'EXPIRING', 'EXPIRED'], page: 1, projects });
  const sum = row => row.active + row.expiring + row.expired;
  const all = await load2([]);
  assert.ok(all.meta.projects.length > 1);
  for (const project of all.meta.projects) {
    const one = await load2([project.id]);
    assert.ok(one.data.length > 0 && one.data.every(item => item.projects.some(p => p.id === project.id)), project.name);
    assert.equal(sum(one.meta.totals), one.data.length);
    assert.equal(one.meta.by_advisor.reduce((n, row) => n + sum(row), 0), one.data.length);
    assert.equal(one.meta.projects.length, all.meta.projects.length, 'options survive the filter');
    const own = await load2([project.id], 'usr-sales');
    assert.ok(own.data.every(item => item.holder.id === 'usr-sales'), 'AND with the advisor');
  }
  const without = await load2([WITHOUT_PROJECT]);
  assert.ok(without.data.length > 0 && without.data.every(item => item.projects.length === 0));
  const first = await load2([all.meta.projects[0].id]);
  assert.equal((await load2([all.meta.projects[0].id, WITHOUT_PROJECT])).data.length, first.data.length + without.data.length);

  const page = read('../src/app/admin/cartera/page.tsx');
  assert.equal((page.match(/, projects \}/g) || []).length, 2, 'first page and "Ver más" send the filter');
  assert.match(page, /if \(!advisor && !projects\.length\) setAdvisors/);
});

test('EVP-232 badge: API embeds it, mock reads the sample, and every surface shows it', () => {
  const live = api(false);
  const badge = { holder_id: 'x', holder_name: 'Ana', status: 'ACTIVE', expires_at: '2026-12-23T02:59:59.999Z' };
  assert.equal(live.leadPortfolioBadge({ id: 'l3', portfolio: badge }), badge);
  assert.equal(live.leadPortfolioBadge({ id: 'l3' }), null);
  const mock = api(true);
  assert.equal(mock.leadPortfolioBadge({ id: 'l3', portfolio: null }).holder_name, 'Lucas Albarracín');
  assert.equal(mock.leadPortfolioBadge({ id: 'l1' }), null);
  assert.match(read('../src/lib/everprop-api.ts'), /portfolio: apiLead\.portfolio \?\? null/);
  for (const [path, usage] of [
    ['../src/components/admin/LeadDetailView.tsx', '<LeadPortfolioBadge badge={portfolioBadge} />'],
    ['../src/components/admin/LeadTable.tsx', '<LeadPortfolioBadge badge={leadPortfolioBadge(lead)} />'],
    ['../src/components/admin/CardLead.tsx', '<LeadPortfolioBadge badge={portfolio ?? null} />'],
    ['../src/components/admin/kanban/KanbanCard.tsx', 'portfolio={leadPortfolioBadge(lead)}'],
    ['../src/components/admin/LeadKanban.tsx', 'portfolio={leadPortfolioBadge(activeLead)}'],
    ['../src/components/admin/advisor/AdvisorCockpit.tsx', '<LeadPortfolioBadge badge={leadPortfolioBadge(lead)} />'],
    ['../src/components/admin/NewLeadForm.tsx', 'created.portfolio ? `${portfolioBadgeText(created.portfolio)}. `'],
  ]) assert.ok(read(path).includes(usage), path);
  assert.equal((read('../src/components/admin/LeadTable.tsx').match(/<LeadPortfolioBadge /g) || []).length, 2, 'mobile and desktop rows');
});

test('EVP-232 page: team-only advisor filter, lead links and menu entries', () => {
  const page = read('../src/app/admin/cartera/page.tsx');
  assert.match(page, /const \{ allowed, seesTeam \} = portfolioAccess\(user\)/);
  assert.match(page, /\{seesTeam && <label className="stats-advisor">/);
  assert.match(page, /href=\{`\/admin\/leads\/\$\{encodeURIComponent\(item\.lead_id\)\}`\}/);
  assert.match(page, /if \(filtersRef\.current !== filters\) return;/);
  assert.match(page, /data-label="Vence"/);
  // Renovar and Dar de baja also live in the section: holder, admin or manager, never on a fallen entry.
  assert.match(page, /const canAct = !seesTeam \|\| canEditPortfolioSettings\(user\)/);
  assert.match(page, /\{canAct && item\.status !== "EXPIRED" && <div className="portfolio-actions">/);
  assert.match(page, /href=\{`\/admin\/leads\/\$\{encodeURIComponent\(item\.lead_id\)\}\?renovar=1`\}/);
  assert.match(page, /await removeLeadFromPortfolio\(toRemove\.lead_id\)/);
  assert.match(read('../src/app/admin/leads/[id]/page.tsx'), /openFollowUp=\{renovar === "1"\}/);
  assert.match(read('../src/components/admin/LeadDetailView.tsx'), /useState\(openFollowUp\)/);
  const nav = read('../src/components/sidebar/navigation.ts');
  assert.equal((nav.match(/href: "\/admin\/cartera"/g) || []).length, 2);
});

test('EVP-232 settings: GET/PUT contract, admin and manager only, the sample applies the new rule', async () => {
  const seen = [];
  const live = load('../src/lib/portfolio-api.ts', {
    '@/lib/everprop-api': { apiFetch: (path, init = {}) => { seen.push([init.method || 'GET', path, init.body]); return Promise.resolve({ data: { min_follow_ups: 3 } }); } },
    '@/lib/data-mode': { isMockDataMode: false },
    '@/data/portfolio-sample': {},
  });
  assert.equal((await live.loadPortfolioSettings()).min_follow_ups, 3);
  const values = { min_follow_ups: 3, window_business_days: 15, protection_business_days: 20 };
  await live.savePortfolioSettings(values);
  assert.deepEqual(seen, [['GET', '/api/v1/admin/portfolio-settings', undefined], ['PUT', '/api/v1/admin/portfolio-settings', JSON.stringify(values)]]);
  for (const role of ['TENANT_ADMIN', 'SALES_MANAGER']) assert.equal(live.canEditPortfolioSettings({ source: 'api', apiRole: role }), true, role);
  for (const role of ['READ_ONLY', 'SALES_ADVISOR', 'ROTATOR', '']) assert.equal(live.canEditPortfolioSettings({ source: 'api', apiRole: role }), false, role);
  assert.equal(live.canEditPortfolioSettings({ source: 'api', apiRole: 'ADMIN', role: 'ADMIN' }), false, 'mock role never counts in API mode');
  assert.deepEqual(Object.entries(live.PORTFOLIO_SETTING_LIMITS).map(([k, v]) => [k, [...v]]), [['min_follow_ups', [1, 10]], ['window_business_days', [1, 60]], ['protection_business_days', [1, 60]]]);

  const mock = api(true);
  assert.deepEqual({ ...await mock.loadPortfolioSettings() }, { min_follow_ups: 2, window_business_days: 10, protection_business_days: 10 });
  await mock.savePortfolioSettings({ min_follow_ups: 1, window_business_days: 5, protection_business_days: 10 });
  const ctx = { actorId: 'usr-sales-2', seesTeam: false, agentId: 'usr-sales-2', agentName: 'Valentina Morales', leadName: 'Mariana', closed: false, followUpDates: [] };
  const l2 = (await mock.loadLeadPortfolio('l2', ctx)).eligibility;
  assert.deepEqual([l2.eligible, l2.required, l2.window_business_days], [true, 1, 5], 'one seeded follow-up is now enough');

  const panel = read('../src/components/admin/PortfolioSettings.tsx');
  assert.match(panel, /if \(!allowed\) return null;/);
  assert.match(panel, /<SettingsConfirmation open=\{pending !== null\}/);
  assert.match(read('../src/app/admin/settings/page.tsx'), /<PortfolioSettings \/>/);
});
