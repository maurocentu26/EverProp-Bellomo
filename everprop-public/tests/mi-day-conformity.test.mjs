import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
const read = path => fs.readFileSync(new URL(`../${path}`, import.meta.url), 'utf8');
function load(path, dependencies = {}) {
  const context = { exports: {}, Date, Intl, require: name => dependencies[name] };
  vm.runInNewContext(ts.transpileModule(read(path), { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX, target: ts.ScriptTarget.ES2022 } }).outputText, context);
  return context.exports;
}
const followUp = load('src/lib/lead-follow-up.ts');
const whatsapp = load('src/lib/lead-whatsapp-message.ts');
const { commercialQueueGroups, hasRecordedContact } = load('src/lib/commercial-queue.ts', { './lead-follow-up': followUp });
const now = new Date('2026-10-25T15:00:00Z');
const leads = ['current', 'new', 'today', 'late'].map(id => ({ id, name: id, companyId: 'c1', stage: 'new', propertyIds: [] }));
const records = ['current', 'today', 'late'].map(id => ({ id, leadId: id, companyId: 'c1', type: 'call', occurredAt: '2026-10-24T12:00:00Z', nextContactAt: id === 'late' ? '2026-10-24T12:00:00Z' : id === 'today' ? now.toISOString() : undefined }));
const groups = commercialQueueGroups(leads, records, now);
test('Mi Día orders new, overdue, today and current (EVP-166); traffic counts share the queue', () => {
  assert.deepEqual(Array.from(groups.all, item => item.lead.id), ['new', 'late', 'today', 'current']);
  assert.deepEqual(['overdue', 'today', 'new'].map(key => groups[key].length), [1, 1, 1]);
});
const jsx = (type, props) => ({ type, props });
const text = node => node == null ? '' : typeof node !== 'object' ? String(node) : Array.isArray(node) ? node.map(text).join(' ') : typeof node.type === 'function' ? text(node.type(node.props)) : text(node.props?.children);
const nodes = node => node == null || typeof node !== 'object' ? [] : Array.isArray(node) ? node.flatMap(nodes) : typeof node.type === 'function' ? [node, ...nodes(node.type(node.props))] : [node, ...nodes(node.props?.children)];
function renderCockpit({ rows = leads, contacts = records, properties = [], projects = [], selected = {}, portfolio = [], followUpTarget = null, portfolioLoad = async () => [], api = {}, capture = null, role = 'ADVISOR' } = {}) {
  let index = 0;
  const state = [rows, contacts, properties, projects, { data: [{ lead: rows[0], scheduledAt: now.toISOString() }], meta: { total: 1 } }, portfolio, false, '', now, true, 'u', '', 'all', selected, followUpTarget, null, false, rows.length];
  const component = load('src/components/admin/advisor/AdvisorCockpit.tsx', {
    'react/jsx-runtime': { jsx, jsxs: jsx },
    react: { useState: () => { const slot = index++; return [state[slot], value => { state[slot] = typeof value === "function" ? value(state[slot]) : value; }]; }, useMemo: fn => fn(), useEffect: () => {} },
    'next/link': { default: 'Link' }, 'lucide-react': {}, sonner: { toast: { success() {}, error() {} } },
    '@/lib/release-visibility': {}, '@/hooks/use-collections': { useCollections: () => ({ installments: [] }) },
    '@/data/admin-sample': {}, '@/lib/admin-storage': {}, '@/lib/installment-notifications': { getTodayDateString: () => '2026-10-25' }, '@/lib/notifications': {}, '@/lib/lead-whatsapp-message': whatsapp,
    '@/lib/commercial-queue': { commercialDay: () => '2026-10-25', commercialQueueGroups: () => commercialQueueGroups(rows, contacts, now), hasRecordedContact },
    '@/lib/portfolio-alerts': { loadExpiringPortfolio: portfolioLoad }, '@/lib/lead-follow-up': followUp, '@/lib/data-mode': { isMockDataMode: false }, '@/lib/everprop-api': api,
    '@/hooks/use-current-session': { useCurrentSession: () => ({ user: { id: 'u', name: 'Nombre Completo', role } }) },
    '@/lib/dashboard-context': { useDashboardMode: () => ({ globalSelectedAgentId: 'all' }) }, '@/hooks/use-lead-advisors': { useLeadAdvisors: () => ({ advisors: [] }) },
    '@/components/admin/QuickActionsSheet': { QuickActionsSheet: 'QuickActionsSheet', QuickActionsMenu: 'QuickActionsMenu', MONTH_BALANCE_EVENT: 'everprop:month-balance' },
    '@/components/admin/LeadFollowUpEditor': { LeadFollowUpEditor: 'LeadFollowUpEditor' }, '@/components/admin/LeadStageUpdateModal': { LeadStageUpdateModal: 'LeadStageUpdateModal' }, '@/components/admin/DiscardReasonDialog': { useDiscardReasonPrompt: () => ({ askDiscardReason: async () => null, discardReasonDialog: null }) },
    '@/lib/lead-interests': load('src/lib/lead-interests.ts', { '@/data/admin-sample': { inferLeadInterestCategory: () => undefined } }), '@/components/admin/advisor/AdminMonthBalanceWidget': {}, '@/components/admin/advisor/AdvisorDayGuide': {},
    '@/lib/portfolio-api': { leadPortfolioBadge: () => null }, '@/components/admin/LeadPortfolioBadge': { LeadPortfolioBadge: () => null },
    '@/lib/advisor-day-guide': { leadInitials: name => name[0] }, '@/components/ui/button': {}, '@/components/ui/dropdown-menu': { DropdownMenu: 'DropdownMenu', DropdownMenuContent: 'DropdownMenuContent', DropdownMenuItem: 'DropdownMenuItem', DropdownMenuTrigger: 'DropdownMenuTrigger' }, '@/lib/utils': { cn: (...parts) => parts.join(' ') }, '@/lib/inventory-labels': load('src/lib/inventory-labels.ts'),
  });
  if (capture) { capture.state = state; capture.render = () => { index = 0; return component.default(); }; }
  return component.default();
}
test('rendered board includes all four follow-up states, exact date, full name and five traffic lights', () => {
  const rendered = renderCockpit();
  const content = text(rendered).replace(/\s+/g, ' ');
  for (const label of ['Vencido', 'Vence hoy', 'Sin contacto previo', 'Al día', 'Hola, Nombre', '24/10']) assert.ok(content.includes(label), label);
  // EVP-220: the heading keeps one primary action; agenda and balance shortcuts no longer crowd it.
  const heading = nodes(rendered).find(node => node.type === 'header' && node.props?.className === 'day-heading');
  const menus = nodes(heading).filter(node => node.type === 'QuickActionsMenu');
  assert.equal(menus.length, 1);
  assert.equal(menus[0].props.showStats, false, 'Estadísticas en "+ Crear" es solo para admins');
  assert.equal(nodes(heading).some(node => /\/admin\/agenda|\/admin\/leads\/new/.test(String(node.props?.href ?? ''))), false);
  const traffic = nodes(rendered).find(node => node.props?.className === 'day-traffic');
  const cards = nodes(traffic).filter(node => node.type === 'button');
  assert.equal(cards.length, 5);
  for (const card of cards.slice(0, 4)) assert.equal(text(nodes(card).find(node => node.type === 'strong')), '1');
  assert.match(text(cards[3]), /Cita agendada para hoy/);
});
test('QA visual is absent and guide can open only by explicit action', () => {
  for (const path of ['src/components/admin/MainLayout.tsx', 'src/app/login/page.tsx']) assert.doesNotMatch(read(path), /QA visual|Entorno aislado/i);
  const guide = read('src/components/admin/advisor/AdvisorDayGuide.tsx');
  assert.match(guide, /useState\(false\)/);
  assert.equal(guide.match(/setOpen\(true\)/g)?.length, 1);
  assert.doesNotMatch(guide, /claimDayGuide|autoOpened/);
  assert.match(guide, /Empezar a llamar/);
});


test('traffic palette meets AA in both themes and phones turn the lights into one row of tabs (EVP-216)', () => {
  const css = read('src/app/admin-design.css');
  const luminance = hex => {
    const rgb = hex.match(/[a-f0-9]{2}/gi).map(value => parseInt(value, 16) / 255).map(value => value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4);
    return rgb[0] * .2126 + rgb[1] * .7152 + rgb[2] * .0722;
  };
  for (const [background, foreground] of [['ffe4e6','9f1239'],['fef3c7','92400e'],['dbeafe','1e40af'],['d1fae5','065f46'],['4c172b','fecdd3'],['422c15','fde68a'],['172e50','bfdbfe'],['12382c','a7f3d0']]) {
    const values = [luminance(background), luminance(foreground)].sort((a,b) => b-a);
    assert.ok((values[0] + .05) / (values[1] + .05) >= 4.5);
    assert.ok(css.includes(`#${background}`) && css.includes(`#${foreground}`));
  }
  assert.match(css, /\.mi-day\.day-board \.day-traffic \{ grid-template-columns: repeat\(5, minmax\(0, 1fr\)\)/);
  assert.match(css, /\.mi-day\.day-board \.day-focus-track \{[^}]*scroll-snap-type: x mandatory/);
});

test('phone focus carousel: one card per light in traffic order, first person and "1 de N" (EVP-216)', () => {
  const rendered = renderCockpit();
  const track = nodes(rendered).find(node => node.props?.id === 'day-focus-track');
  const cards = nodes(track).filter(node => node.type === 'section');
  assert.deepEqual(cards.map(card => text(nodes(card).find(node => node.props?.className === 'day-focus-kicker')).replace(/\s+/g, ' ').trim()), ['Vencidos · 1 de 1', 'Para hoy · 1 de 1', 'Nuevos · 1 de 1', 'Citas · 1 de 1', 'Cartera por vencer']);
  assert.deepEqual(cards.slice(0, 3).map(card => nodes(card).find(node => node.type === 'Link')?.props.href), ['/admin/leads/late', '/admin/leads/today', '/admin/leads/new']);
  // Compact row: one call button per card, WhatsApp lives behind the card tap.
  for (const card of cards.slice(0, 4)) {
    const actions = nodes(nodes(card).find(node => node.props?.className === 'day-focus-actions'));
    assert.equal(actions.filter(node => node.props?.className === 'day-focus-call').length, 1);
    assert.equal(nodes(card).some(node => String(node.props?.href ?? '').startsWith('https://wa.me/')), false);
  }
  const empty = renderCockpit({ rows: [leads[0]], contacts: [records[0]] });
  const overdue = nodes(nodes(empty).find(node => node.props?.id === 'day-focus-track')).find(node => node.type === 'section');
  assert.match(text(overdue), /No tenés seguimientos vencidos/);
  assert.equal(nodes(overdue).some(node => node.props?.className === 'day-focus-actions'), false);
});

test('property labels, pills and WhatsApp add prefixes only when missing', () => {
  const properties = [
    { id: 'p1', projectId: 'project', sectorName: 'Manzana AP8', unitNumber: 'Lote 18', price: 100, currency: 'USD' },
    { id: 'p2', projectId: 'project', sectorName: 'AP9', unitNumber: '19', price: 200, currency: 'USD' },
    { id: 'p3', projectId: 'project', sectorName: 'manzana AP10', unitNumber: 'Departamento 2', propertyType: 'apartment', price: 300, currency: 'USD' },
  ];
  const row = { ...leads[1], phone: '+543755555555', propertyIds: properties.map(p => p.id) };
  for (const [id, label] of [['p1', 'Manzana AP8 · Lote 18'], ['p2', 'Manzana AP9 · Lote 19'], ['p3', 'manzana AP10 · Departamento 2']]) {
    const rendered = renderCockpit({ rows: [row], contacts: [], properties, projects: [{ id: 'project', name: 'Loteo San Pablo 1' }], selected: { new: id } });
    const content = text(rendered);
    assert.doesNotMatch(content, /Manzana Manzana|Lote Lote|Departamento Departamento/i);
    const select = nodes(rendered).find(node => node.type === 'select' && node.props['aria-label'] === `Inmuebles de ${row.name}`);
    assert.ok(select);
    assert.equal(select.props.value, id);
    const selectedOption = nodes(select).find(node => node.type === 'option' && node.props.value === id);
    assert.equal(text(selectedOption), `Loteo San Pablo 1 · ${label}`);
    const whatsapp = nodes(rendered).find(node => node.type === 'a' && node.props.href?.startsWith('https://wa.me/'));
    const message = new URL(whatsapp.props.href).searchParams.get('text');
    assert.ok(message.includes(`Loteo San Pablo 1 · ${label}`));
    assert.doesNotMatch(message, /Manzana Manzana|Lote Lote/i);
  }
});

test('card states equal traffic counts even when contacted clients have no follow-up history', () => {
  const rows = [...leads,
    { ...leads[0], id: 'contacted-unknown', stage: 'contacted' },
    { ...leads[0], id: 'contacted-activity', stage: 'contacted', lastActivity: '2026-10-23T12:00:00Z' },
    { ...leads[0], id: 'contacted-date', stage: 'contacted', lastContactAt: '2026-10-22T12:00:00Z' },
  ];
  const rendered = renderCockpit({ rows });
  const result = nodes(rendered).find(node => node.props?.id === 'commercial-lead-results');
  const cards = nodes(result).filter(node => node.type === 'article');
  const count = label => cards.filter(card => nodes(card).some(node => node.type === 'span' && text(node) === label)).length;
  const traffic = nodes(rendered).find(node => node.props?.className === 'day-traffic');
  const counts = nodes(traffic).filter(node => node.type === 'strong').map(node => Number(text(node)));
  assert.deepEqual([count('Vencido'), count('Vence hoy'), count('Sin contacto previo')], counts.slice(0, 3));
  assert.equal(count('Al día'), cards.length - counts.slice(0, 3).reduce((sum, value) => sum + value, 0));
  const cardFor = id => cards.find(card => nodes(card).some(node => node.props?.href === `/admin/leads/${id}`));
  // EVP-257: el badge "Sin contacto previo" ya lo dice; no se repite debajo.
  assert.match(text(cardFor('new')), /Sin contacto previo/);
  assert.doesNotMatch(text(cardFor('new')), /Último contacto|Todavía no hay contactos/);
  // EVP-257: la etapa se lee en la card y se cambia solo al registrar un seguimiento.
  assert.match(text(cardFor('new')), /Etapa:\s*Nuevo/);
  assert.equal(nodes(cardFor('new')).some(node => node.type === 'option' && node.props?.value === 'contacted'), false);
  assert.doesNotMatch(text(cardFor('contacted-unknown')), /Último contacto|Todavía no hay contactos/);
  assert.match(text(cardFor('contacted-activity')), /Último contacto:.*23\/10/);
  assert.match(text(cardFor('contacted-date')), /Último contacto:.*22\/10/);
});

test('EVP-351: lead with stage new but contacted interest never shows Sin contacto previo badge', () => {
  const rows = [
    ...leads,
    { ...leads[0], id: 'interest-contacted', stage: 'new', interests: [{ id: 'i1', status: 'contacted' }] },
  ];
  const rendered = renderCockpit({ rows });
  const result = nodes(rendered).find(node => node.props?.id === 'commercial-lead-results');
  const cards = nodes(result).filter(node => node.type === 'article');
  const card = cards.find(c => nodes(c).some(node => node.props?.href === '/admin/leads/interest-contacted'));
  assert.ok(card);
  assert.match(text(card), /Etapa:\s*Contactado/);
  assert.doesNotMatch(text(card), /Sin contacto previo/);
  assert.match(text(card), /Al día/);
  const balanceSource = read('src/components/admin/advisor/AdminMonthBalanceWidget.tsx');
  assert.match(balanceSource, /isUncontactedStage\(lead\)\s*\?\s*\(\s*<span[^>]*>Sin contacto previo<\/span>/);
});


test('EVP-233 portfolio light shows the actual protected client and link', () => {
  const view = renderCockpit({ portfolio: [{ lead_id: 'new', lead_name: 'new', holder: { id: 'u', name: 'Advisor' }, expires_at: '2026-10-27T23:59:59Z' }] });
  const track = nodes(view).find(node => node.props?.id === 'day-focus-track');
  const card = nodes(track).filter(node => node.type === 'section').at(-1);
  assert.match(text(card), /Cartera por vencer/);
  assert.match(text(card), /1 de 1/);
  assert.equal(nodes(card).find(node => node.type === 'Link').props.href, '/admin/leads/new');
});


test('EVP-233 closed leads do not appear as portfolio follow-up alerts', () => {
  const view = renderCockpit({ rows: [{ ...leads[0], stage: 'closing' }], portfolio: [{ lead_id: 'current', lead_name: 'Won customer', holder: { id: 'u', name: 'Advisor' }, expires_at: '2026-10-27T23:59:59Z' }] });
  const track = nodes(view).find(node => node.props?.id === 'day-focus-track');
  const card = nodes(track).filter(node => node.type === 'section').at(-1);
  assert.doesNotMatch(text(card), /Won customer/);
  assert.match(text(card), /No tenés cartera por vencer/);
});


test('EVP-233 a successful follow-up refreshes the portfolio light from the server', async () => {
  const target = leads[1];
  const recorded = { ...records[0], leadId: target.id, type: 'whatsapp', companyId: 'c1' };
  let reads = 0;
  const capture = {};
  const view = renderCockpit({ followUpTarget: target, capture, portfolio: [{ lead_id: target.id, lead_name: target.name, holder: { id: 'u' } }],
    api: { createEverpropLeadFollowUp: async () => recorded }, portfolioLoad: async () => { reads++; return []; } });
  const form = nodes(view).find(node => node.type === 'LeadFollowUpEditor');
  await form.props.onConfirm(recorded);
  assert.equal(reads, 1);
  assert.deepEqual(capture.state[5], []);
  const card = nodes(nodes(capture.render()).find(node => node.props?.id === 'day-focus-track')).filter(node => node.type === 'section').at(-1);
  assert.match(text(card), /No tenés cartera por vencer/);
});

test('EVP-257 the stage after a follow-up changes only the property chosen in the card', async () => {
  const target = { id: 'multi', name: 'Multi', companyId: 'c1', stage: 'contacted', propertyIds: ['p1', 'p2'], agentId: 'u' };
  const recorded = { ...records[0], leadId: target.id, type: 'call' };
  const patched = [];
  const capture = {};
  const properties = [{ id: 'p1', title: 'Lote 1' }, { id: 'p2', title: 'Lote 2' }];
  const view = renderCockpit({ rows: [target], contacts: [], properties, selected: { multi: 'p2' }, followUpTarget: target, capture,
    api: { createEverpropLeadFollowUp: async () => recorded, updateEverpropLead: async () => ({}), updateEverpropLeadProperty: async (_, id) => { patched.push(id); } } });
  const form = nodes(view).find(node => node.type === 'LeadFollowUpEditor');
  assert.equal(form.props.propertyLabel, 'Lote 2');
  await form.props.onConfirm(recorded);
  const modal = nodes(capture.render()).find(node => node.type === 'LeadStageUpdateModal');
  assert.equal(modal.props.propertyLabel, 'Lote 2');
  await modal.props.onConfirm('visiting');
  assert.deepEqual(patched, ['p2']);
  const stages = Object.fromEntries(capture.state[0][0].interests.map(interest => [interest.propertyId, interest.status]));
  assert.deepEqual(stages, { p1: 'contacted', p2: 'visiting' });
});

test('EVP-219 QuickActionsSheet shows Ver estadísticas for Admin and Balance del mes for Advisor', () => {
  const { QuickActionsSheet } = load('src/components/admin/QuickActionsSheet.tsx', {
    'react/jsx-runtime': { jsx, jsxs: jsx, Fragment: ({ children }) => children },
    react: { useState: initial => [initial, () => {}] },
    'next/link': { default: 'Link' }, 'lucide-react': new Proxy({}, { get: () => 'Icon' }),
    '@/components/ui/sheet': { Sheet: 'Sheet', SheetContent: 'SheetContent', SheetDescription: 'SheetDescription', SheetTitle: 'SheetTitle', SheetTrigger: 'SheetTrigger' },
    '@/components/ui/dropdown-menu': { DropdownMenu: 'DropdownMenu', DropdownMenuContent: 'DropdownMenuContent', DropdownMenuItem: 'DropdownMenuItem', DropdownMenuSeparator: 'DropdownMenuSeparator', DropdownMenuTrigger: 'DropdownMenuTrigger' },
  });
  const adminTree = QuickActionsSheet({ trigger: { type: 'button', props: {} }, onBalance: () => {}, showStats: true });
  assert.ok(nodes(adminTree).some(node => node.type === 'Link' && node.props?.href === '/admin/estadisticas' && text(node).includes('Ver estadísticas')));
  assert.equal(text(adminTree).includes('Balance del mes'), false);
  const advisorTree = QuickActionsSheet({ trigger: { type: 'button', props: {} }, onBalance: () => {} });
  assert.ok(text(advisorTree).includes('Balance del mes'));
  assert.equal(nodes(advisorTree).some(node => node.props?.href === '/admin/estadisticas'), false);
});

test('EVP-219 AdminNavbar renders bottom dock for Admin with Activos and hides heading + in Mi Día', () => {
  const renderNavbar = session => {
    const state = [false, false, [], 'ready', new Set(), false];
    let index = 0;
    const { AdminNavbar } = load('src/components/admin/AdminNavbar.tsx', {
      'react/jsx-runtime': { jsx, jsxs: jsx, Fragment: ({ children }) => children },
      react: { useEffect: () => {}, useRef: current => ({ current }), useState: initial => { const slot = index++; return [state[slot] ?? initial, () => {}]; } },
      'next/link': { default: 'Link' }, 'next/navigation': { usePathname: () => '/admin', useRouter: () => ({ push() {} }) },
      'framer-motion': { motion: { span: 'span' }, useAnimation: () => ({ start() {} }) },
      'lucide-react': new Proxy({}, { get: () => 'Icon' }), sonner: { toast: { success() {}, error() {} } },
      '@/lib/topbar-scroll': { nextTopbarState: s => s }, '@/lib/notification-tray': { isForMe: () => false },
      '@/components/ui/button': { Button: 'Button' }, '@/components/admin/AdminAccountMenu': { AdminAccountMenu: 'AdminAccountMenu' },
      '@/components/admin/QuickActionsSheet': { QuickActionsSheet: 'QuickActionsSheet', MONTH_BALANCE_EVENT: 'everprop:month-balance' },
      '@/components/admin/AdminFullscreenMenu': { AdminFullscreenMenu: 'AdminFullscreenMenu' },
      '@/components/admin/NotificationTray': { NotificationTray: 'NotificationTray' },
      '@/components/admin/navbar/GlobalSearch': { GlobalSearch: 'GlobalSearch' },
      '@/hooks/use-current-session': { useCurrentSession: () => session },
      '@/hooks/use-mobile': { MOBILE_QUERY: '(max-width: 767px)', useIsMobile: () => true },
      '@/lib/notifications': { fetchNotifications: async () => [], isNotificationForUser: () => false, showDesktopNotification: () => {} },
      '@/lib/everprop-api': {}, '@/lib/data-mode': { isMockDataMode: true }, '@/lib/utils': { cn: (...p) => p.filter(Boolean).join(' ') },
      '@/components/ui/sidebar': { useSidebar: () => ({ state: 'expanded', toggleSidebar() {} }) },
      '@/components/theme/ThemeToggle': { ThemeToggle: 'ThemeToggle' }, '@/components/theme/PanelTextSize': { PanelTextSizeControl: 'PanelTextSizeControl' },
      '@/components/admin/NotificationPermissionPrompt': { NotificationPermissionPrompt: 'NotificationPermissionPrompt' },
      '@/lib/notification-audio': { playCorporateNotificationChime: () => {} },
    });
    return AdminNavbar({});
  };
  const adminDock = nodes(renderNavbar({ user: { id: 'a1', name: 'Marcos', role: 'ADMIN' }, isAdmin: true, isAdvisor: false, isEngineer: false }))
    .find(node => node.type === 'nav' && node.props?.className === 'advisor-dock');
  assert.ok(adminDock, 'Admin recibe barra inferior');
  assert.deepEqual(nodes(adminDock).filter(node => node.type === 'Link').map(node => node.props.href), ['/admin', '/admin/leads', '/admin/properties', '/admin/agenda']);
  assert.equal(nodes(adminDock).find(node => node.type === 'QuickActionsSheet')?.props.showStats, true);
  assert.equal(nodes(adminDock).some(node => node.props?.href === '/admin/conversaciones'), false);

  const advisorDock = nodes(renderNavbar({ user: { id: 'u1', name: 'Lucas', role: 'ADVISOR' }, isAdmin: false, isAdvisor: true, isEngineer: false }))
    .find(node => node.type === 'nav' && node.props?.className === 'advisor-dock');
  assert.deepEqual(nodes(advisorDock).filter(node => node.type === 'Link').map(node => node.props.href), ['/admin', '/admin/leads', '/admin/conversaciones', '/admin/agenda']);
  assert.equal(nodes(advisorDock).find(node => node.type === 'QuickActionsSheet')?.props.showStats, false);

  const engineerDock = nodes(renderNavbar({ user: { id: 'e1', name: 'Ing', role: 'ENGINEER' }, isAdmin: false, isAdvisor: false, isEngineer: true }))
    .find(node => node.type === 'nav' && node.props?.className === 'advisor-dock');
  assert.equal(engineerDock, undefined, 'Ingeniería queda fuera de alcance');

  const adminCockpit = renderCockpit({ role: 'ADMIN' });
  const heading = nodes(adminCockpit).find(node => node.type === 'header' && node.props?.className === 'day-heading');
  assert.equal(nodes(heading).some(node => node.type === 'QuickActionsSheet'), false, 'El + del encabezado desaparece para Admin');
});
