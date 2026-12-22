import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
const read = path => fs.readFileSync(new URL(path, import.meta.url), 'utf8');
const compile = path => ts.transpileModule(read(path), { compilerOptions: { module: ts.ModuleKind.CommonJS, jsx: ts.JsxEmit.ReactJSX } }).outputText;
const nodes = tree => !tree || typeof tree !== 'object' ? [] : Array.isArray(tree) ? tree.flatMap(nodes) : [tree, ...nodes(tree.props?.children)];
const text = tree => tree == null ? '' : typeof tree === 'string' || typeof tree === 'number' ? String(tree) : Array.isArray(tree) ? tree.map(text).join('') : text(tree.props?.children);
function charts() {
 const grouping = {exports:{}}; vm.runInNewContext(compile('../src/lib/statistics-series.ts'),grouping);
 const state=[]; let cursor=0;
 const context={exports:{},Intl,require(name){
  if(name==='react')return {useState(value){const i=cursor++;if(!(i in state))state[i]=value;return [state[i],v=>state[i]=v];}};
  if(name==='react/jsx-runtime')return {jsx:(type,props)=>({type,props}),jsxs:(type,props)=>({type,props})};
  if(name==='@/lib/statistics-series')return grouping.exports;
  throw Error(name);
 }};
 vm.runInNewContext(compile('../src/components/admin/statistics/StatisticsCharts.tsx'),context);
 return {...context.exports,render(name,props){cursor=0;return context.exports[name](props);}};
}
test('EVP-76 es-AR, singular, plural and missing metrics',()=>{
 const c=charts();assert.equal(c.formatNumber(12345),'12.345');
 assert.equal(c.countLabel(1,'lead nuevo','leads nuevos'),'1 lead nuevo');
 assert.equal(c.countLabel(2,'lead nuevo','leads nuevos'),'2 leads nuevos');
 assert.equal(c.formatDuration(null),'Sin datos');assert.equal(c.formatPercent(null),'Sin datos');
});
test('EVP-76 evolution has one scale, direct values, accessible text and working range filter',()=>{
 const c=charts(),ranges=[];
 const series=Array.from({length:90},(_,i)=>({date:new Date(Date.UTC(2026,7,i+1)).toISOString().slice(0,10),leads:i===0?1000:0,period_won:0}));
 let tree=c.render('EvolutionChart',{series,onRange:(...range)=>ranges.push(range)});
 assert.doesNotMatch(text(tree),/Escala/); assert.match(text(tree),/Ver valores de la evolución/);
 assert.equal(nodes(tree).filter(n=>n.type==='dt').length,13);
 nodes(tree).find(n=>n.type==='button').props.onClick();assert.deepEqual(ranges[0],['2026-08-01','2026-08-07']);
 nodes(tree).find(n=>n.type==='select').props.onChange({target:{value:'period_won'}});
 tree=c.render('EvolutionChart',{series,onRange:()=>{}});assert.match(text(tree),/cierres con fecha registrada/);
 assert.match(text(c.render('EvolutionChart',{series:[],onRange:()=>{}})),/Sin datos/);
});
test('EVP-76 advisor labels remain readable without color and unavailable averages stay missing',()=>{
 const c=charts(),chosen=[];
 const tree=c.render('AdvisorChart',{advisors:[{id:'one',name:'Responsable',period_won:1},{id:null,name:'Sin asignar',period_won:0}],onAdvisor:id=>chosen.push(id)});
 assert.match(text(tree),/Responsable1/);assert.match(text(tree),/Sin asignar0/);
 nodes(tree).find(n=>n.type==='button').props.onClick(); assert.deepEqual(chosen,['one']);
 assert.equal(nodes(tree).filter(n=>n.type==='button')[1].props.disabled,true);
 const attention=charts().render('AdvisorChart',{advisors:[{id:'one',name:'Responsable',response_minutes:null,answered:0}],onAdvisor:()=>{},attention:true});
 assert.match(text(attention),/Sin datos/);
});
test('EVP-76 existing route and permission gate, no internal notice or fabricated metrics, responsive containment',()=>{
 const page=read('../src/app/admin/estadisticas/page.tsx'),css=read('../src/app/admin-design.css');
 assert.match(page,/user.source === "api" && \["TENANT_ADMIN", "SALES_MANAGER"\]/);
 assert.match(page,/loadCommercialStatistics\(\{ \.\.\.filters, includeTable \}, controller.signal\)/);
 assert.doesNotMatch(page,/Base con datos de prueba|Datos de muestra|QA|total.simulated_leads/);
 assert.match(css,/\.stats-view :is\(input,select,button,summary\) \{ font-size: 17px/);
 const mobile=css.slice(css.lastIndexOf('@media (max-width: 767px)'));
 assert.match(mobile,/\.stats-kpis, \.stats-charts \{ grid-template-columns: minmax\(0,1fr\)/);
 assert.match(mobile,/content: attr\(data-label\)/);
 assert.doesNotMatch(read('../src/components/admin/statistics/StatisticsCharts.tsx'),/minWidth|overflow-x-auto/);
 assert.equal((page.match(/Atrás/g)||[]).length,1);
});

test('EVP-76 page renders four period-aware KPIs and preserves loading, retry and custom period controls',()=>{
 const {state,render}=statisticsPage({mock:false,user:{source:'api',apiRole:'TENANT_ADMIN',role:'ADMIN'}});
 const total={leads:1,period_won:1,won:1,active:0,lost:0,attended:1,conversion:100,close_rate:100,response_minutes:null,resolution_minutes:null,conversations:1,answered:0,resolved:0,undated_won:0};
 const data={total,from:'2026-10-01',to:'2026-10-25',advisor_options:[],advisors:[],series:[],has_simulated_data:true};
 assert.match(text(render()),/Consultando métricas/);
 state[4]=data;state[8]=false;let tree=render();
 assert.equal(nodes(tree).filter(n=>n.props?.className?.startsWith('stats-kpi ')).length,4);
 assert.match(text(tree),/1 lead nuevo del 1\/10\/2026 al 25\/10\/2026/);
 assert.match(text(tree),/1 cierre ganado con fecha registrada/);
 assert.match(text(tree),/Reservas del períodoSin datos/);
 assert.match(text(tree),/Montos y moneda de operacionesSin datos/);
 assert.doesNotMatch(text(tree),/simulados|prueba|Datos de muestra/);
 nodes(tree).find(n=>n.type==='button'&&text(n)==='Personalizado').props.onClick();
 tree=render();assert.equal(nodes(tree).filter(n=>n.type==='input'&&n.props.type==='date').length,2);
 state[7]='Falló la carga';tree=render();assert.match(text(tree),/Reintentar/);
 assert.equal(nodes(tree).filter(n=>n.props?.className?.startsWith('stats-kpi ')).length,0);
});

function statisticsPage({ mock, user, request = () => Promise.resolve({ data: null }) }) {
 const sample={exports:{}};vm.runInNewContext(compile('../src/data/statistics-sample.ts'),sample);
 const api={exports:{},URLSearchParams,require:()=>({})};vm.runInNewContext(compile('../src/lib/commercial-statistics-api.ts'),api);
 const window={
  location:{href:'https://example.invalid/admin/estadisticas'},
  history:{replaceState(_state,_title,url){window.location.href=String(url);}},
 };
 const state=[],effects=[],calls=[];let cursor=0,cleanup;
 const context={exports:{},Intl,AbortController,URL,window,require(name){
  if(name==='react')return {
   useEffect:fn=>effects.push(fn),
   useRef(value){const i=cursor++;if(!(i in state))state[i]={current:value};return state[i];},
   useState(value){const i=cursor++;if(!(i in state))state[i]=typeof value==='function'?value():value;return [state[i],v=>state[i]=v];},
  };
  if(name==='react/jsx-runtime')return {jsx:(type,props)=>({type,props}),jsxs:(type,props)=>({type,props})};
  if(name==='@/lib/data-mode')return {isMockDataMode:mock};
  if(name==='@/hooks/use-current-session')return {useCurrentSession:()=>({isReady:true,isAdvisor:user.role==='ADVISOR',user})};
  if(name==='@/components/admin/statistics/StatisticsCharts')return charts();
  if(name==='@/components/admin/statistics/StatisticsTable')return tableModules();
  if(name==='@/data/statistics-sample')return sample.exports;
  if(name==='next/navigation')return {useSearchParams:()=>new URL(window.location.href).searchParams};
  if(name==='@/lib/commercial-statistics-api')return {
   ...api.exports, loadCommercialStatistics(filters, signal){calls.push('api');return request(filters,signal);},
  };
  if(name==='@/components/admin/statistics/StatisticsProjectFilter')return {
   StatisticsProjectFilter:'ProjectFilter',StatisticsProjectChips:'ProjectChips',statisticsProjectLabel:()=>'Todos los proyectos',
  };
  if(name==='@/lib/statistics-excel-export')return {
   describeExportScope:()=>({hasFilters:true,activeFilters:[],headline:'',warning:null}),
   exportStatisticsToExcel:()=>'estadisticas.xlsx',
  };
  if(name==='@/components/ui/dialog')return {
   Dialog:({open,children})=>open?{type:'dialog',props:{children}}:null,
   DialogContent:'div',DialogHeader:'div',DialogTitle:'h2',DialogDescription:'p',DialogFooter:'div',
  };
  return new Proxy({}, {get:(_,key)=>key});
 }};
 vm.runInNewContext(compile('../src/app/admin/estadisticas/page.tsx'),context);
 return {
  state,calls,window,
  render(){cursor=0;effects.length=0;return context.exports.default().props.children.type();},
  async load(){cleanup?.();cleanup=effects[0]();await settleStatistics();},
 };
}

async function settleStatistics() {
 for (let i=0;i<10;i++) await Promise.resolve();
}

function deferredStatistics() {
 const requests=[];
 const page = statisticsPage({
  mock:false, user:{source:'api',apiRole:'TENANT_ADMIN',role:'ADMIN'},
  request(filters,signal) {
   return new Promise(resolve => {
    requests.push({ filters, signal, complete(leads) {
     resolve({ data: {
      from: filters.from, to: filters.to, series: [], advisors: [], advisor_options: [],
      project_options:[{id:'a',name:'Proyecto A'},{id:'b',name:'Proyecto B'}],
      total:{leads,active:leads,period_won:0,won:0,lost:0,in_portfolio:0,conversion:null,conversations:0,answered:0,response_minutes:null},
     } });
    } });
   });
  },
 });
 return {page,requests};
}

function visibleNodes(tree) {
 if (!tree || typeof tree !== 'object' || tree.props?.hidden) return [];
 return Array.isArray(tree) ? tree.flatMap(visibleNodes) : [tree, ...visibleNodes(tree.props?.children)];
}

test('EVP-303 keeps project options while loading and shows only the latest project response', async () => {
 const {page,requests}=deferredStatistics();
 const projectControl = tree => nodes(tree).find(node=>node.type==='ProjectFilter');
 page.render();await page.load();
 requests[0].complete(100);await settleStatistics();
 let tree=page.render();
 assert.equal(text(visibleNodes(tree).find(node=>node.props?.className==='stats-number' && text(node)==='100')),'100');
 projectControl(tree).props.onChange({projectIds:['a'],withoutProject:false});
 tree=page.render();
 assert.equal(projectControl(tree).props.options.length,2);
 assert.equal(projectControl(tree).props.selection.projectIds[0],'a');
 assert.ok(!visibleNodes(tree).some(node=>node.props?.className==='stats-number'));
 await page.load();
 projectControl(page.render()).props.onChange({projectIds:['a','b'],withoutProject:false});
 assert.equal(requests[1].signal.aborted,true);
 page.render();await page.load();
 requests[2].complete(42);await settleStatistics();
 requests[1].complete(69);await settleStatistics();
 tree=page.render();
 const values=visibleNodes(tree).filter(node=>node.props?.className==='stats-number').map(text);
 assert.ok(values.includes('42'));
 assert.ok(!values.includes('69'));
 assert.deepEqual(new URL(page.window.location.href).searchParams.getAll('project_ids[]'),['a','b']);
});

test('EVP-303 changing projects reapplies the committed custom dates without submitting the draft', async () => {
 const {page,requests}=deferredStatistics();
 const dateInputs = () => nodes(page.render()).filter(node=>node.type==='input'&&node.props.type==='date');
 const submitRange = () => nodes(page.render()).find(node=>node.type==='form').props.onSubmit({preventDefault(){}});
 page.render();await page.load();
 requests[0].complete(100);await settleStatistics();
 nodes(page.render()).find(node=>node.type==='button'&&text(node)==='Personalizado').props.onClick();
 dateInputs()[0].props.onChange({target:{value:'2026-07-01'}});
 dateInputs()[1].props.onChange({target:{value:'2026-07-19'}});
 submitRange();
 page.render();await page.load();
 requests[1].complete(50);await settleStatistics();
 dateInputs()[0].props.onChange({target:{value:'2026-07-03'}});
 const choose = nodes(page.render()).find(node=>node.type==='ProjectFilter');
 choose.props.onChange({projectIds:['b'],withoutProject:true});
 page.render();await page.load();
 assert.equal(requests[2].filters.projectIds[0],'b');
 assert.equal(requests[2].filters.withoutProject,true);
 assert.equal(requests[2].filters.from,'2026-07-01');
 assert.equal(requests[2].filters.to,'2026-07-19');
 assert.equal(dateInputs()[0].props.value,'2026-07-03');
 requests[2].complete(25);await settleStatistics();
 submitRange();
 page.render();await page.load();
 assert.equal(requests[3].filters.from,'2026-07-03');
 assert.equal(requests[3].filters.projectIds[0],'b');
});
test('EVP-76 real data still denies advisors and local users; only API admins/managers can load',async()=>{
 for(const [source,apiRole,allowed] of [['api','SALES_ADVISOR',false],['local','TENANT_ADMIN',false],['api','TENANT_ADMIN',true],['api','SALES_MANAGER',true]]){
  const page=statisticsPage({mock:false,user:{source,apiRole,role:allowed?'ADMIN':'ADVISOR'}});
  const tree=page.render();await page.load();
  assert.equal(page.calls.length,allowed?1:0);
  if(!allowed){assert.equal(text(tree),'Estadísticas está disponible para gerentes y administradores.');assert.doesNotMatch(text(tree),/sesión de la API/);}
 }
});
test('EVP-76 mock renders sample without API calls, filters dates/advisors and shows missing averages',async()=>{
 const page=statisticsPage({mock:true,user:{source:'local',role:'ADVISOR'}});
 page.render();await page.load();let tree=page.render();
 assert.match(text(tree),/Estadísticas/);assert.match(text(tree),/Sofía Ríos/);
 assert.ok(page.state[4].total.leads>0);const monthTotal=page.state[4].total.leads;
 assert.equal(nodes(tree).filter(n=>n.props?.className?.startsWith('stats-kpi ')).length,4);
 assert.equal((text(tree).match(/Atrás/g)||[]).length,0); // Advisor shell already provides Back.
 nodes(tree).find(n=>n.type==='button'&&text(n)==='Hoy').props.onClick();
 page.render();await page.load();tree=page.render();
 assert.equal(page.state[4].series.length,1);assert.ok(page.state[4].total.leads<monthTotal);
 nodes(tree).find(n=>n.type==='select').props.onChange({target:{value:'stats-lucia'}});
 page.render();await page.load();tree=page.render();const data=page.state[4];
 assert.equal(data.advisors.length,1);assert.equal(data.advisors[0].name,'Lucía Fernández');
 assert.equal(data.total.response_minutes,null);assert.match(text(tree),/Sin datos/);
 assert.equal(data.total.leads,data.series.reduce((sum,row)=>sum+row.leads,0));
 assert.equal(data.total.leads,data.total.active+data.total.won+data.total.lost);
 assert.equal(data.total.leads,data.advisors[0].leads);assert.equal(page.calls.length,0);
 assert.doesNotMatch(text(tree),/Datos de muestra|QA|sesión de la API/);
 const sample={exports:{}};vm.runInNewContext(compile('../src/data/statistics-sample.ts'),sample);
 const empty=sample.exports.loadSampleCommercialStatistics({from:'2000-01-01',to:'2000-01-02',advisor:''}).data;
 assert.equal(empty.total.leads,0);assert.equal(empty.total.conversion,null);assert.equal(empty.series.length,0);
 assert.equal(empty.advisors.length,0);
 const menu=read('../src/components/admin/AdminNavigationMenu.tsx');
 assert.match(menu,/canViewCommercialStats: isMockDataMode \|\| \(user\?\.source === "api" && \["TENANT_ADMIN", "SALES_MANAGER"\]/);
 const navigation={exports:{},require(name){if(name==='@/lib/release-visibility')return {isReleaseRouteVisible:()=>true};return new Proxy({}, {get:(_,key)=>key});}};
 vm.runInNewContext(compile('../src/components/sidebar/navigation.ts'),navigation);
 for(const mock of [false,true]){
  const groups=navigation.exports.getAvailableNavigationGroups({isEngineer:false,isAdvisor:true,isMockMode:mock,canViewCommercialStats:mock});
  assert.equal(groups.some(group=>group.items.some(item=>item.href==='/admin/estadisticas')),mock);
 }
});

test('EVP-159 Equipo table mobile data-labels match column headers including En cartera',async()=>{
 const page=statisticsPage({mock:true,user:{role:'ADMIN',source:'mock'}});
 page.render();await page.load();let tree=page.render();
 tree.props.onValueChange('Equipo');
 tree=page.render();
 // EVP-272: Equipo also shows main's "Cartera actual por asesor" table; check the first (period) table only.
 const table=nodes(tree).find(n=>n.type==='table');
 const headers=nodes(table).filter(n=>n.type==='th'&&n.props?.scope==='col').map(n=>text(n));
 const firstRowLabels=nodes(table).filter(n=>n.type==='td').slice(0,headers.length-1).map(n=>n.props?.['data-label']);
 assert.deepEqual(headers,['Asesor','Ingresados','Contactados','Activos','En cartera','Ganados','Descartados','Conversión']);
 assert.deepEqual(firstRowLabels,headers.slice(1));
});

function tableModules() {
 const modules = new Map();
 const chart = charts();
 let id = 0;
 function load(path) {
  if (modules.has(path)) return modules.get(path);
  const context = { exports: {}, Intl, require(name) {
   if (name === 'react') return { useId: () => `heading-${++id}` };
   if (name === 'react/jsx-runtime') return { jsx: (type, props) => ({ type, props }), jsxs: (type, props) => ({ type, props }) };
   if (name === './StatisticsCharts') return chart;
   if (name === '@/lib/statistics-series') return load('../src/lib/statistics-series.ts');
   if (name.startsWith('./')) return load(`../src/components/admin/statistics/${name.slice(2)}.tsx`);
   throw Error(name);
  } };
  vm.runInNewContext(compile(path), context);
  modules.set(path, context.exports);
  return context.exports;
 }
 return load('../src/components/admin/statistics/StatisticsTable.tsx');
}

function expandTable(node) {
 if (Array.isArray(node)) return node.map(expandTable);
 if (!node?.props) return node;
 if (typeof node.type === 'function') return expandTable(node.type(node.props));
 return { ...node, props: { ...node.props, children: expandTable(node.props.children) } };
}

function namedTable(tree, title) {
 const table = nodes(tree).find(node => node.type === 'table' &&
  nodes(node).some(child => child.type === 'caption' && text(child) === title));
 assert.ok(table, `Missing table: ${title}`);
 return table;
}

function cells(table, section, rowIndex = 0) {
 const group = nodes(table).find(node => node.type === section);
 const row = nodes(group).filter(node => node.type === 'tr')[rowIndex];
 return nodes(row).filter(node => node.type === 'td').map(text);
}

test('EVP-208 Tabla retains the monthly planilla and renders every chart section with semantic and keyboard access', async () => {
 const page = statisticsPage({ mock: true, user: { role: 'ADMIN', source: 'mock' } });
 page.render(); await page.load();
 page.render().props.onValueChange('Tabla');
 page.render(); await page.load();
 const table = nodes(page.render()).find(node => node.type?.name === 'StatisticsTable');
 const tree = expandTable(table);
 const anchors = nodes(tree).filter(node => node.type === 'a' && node.props.href?.startsWith('#'));
 assert.deepEqual(anchors.map(text), ['Planilla mensual', 'Detalle de la vista de gráficos']);
 for (const anchor of anchors) assert.ok(nodes(tree).some(node => node.props.id === anchor.props.href.slice(1)));
 for (const title of [
  'Operaciones por proyecto', 'Fichas cargadas por asesor', 'Indicadores principales',
  'Estado de la cartera', 'Estado actual de la cartera (hoy)', 'Evolución del período',
  'Ranking de asesores', 'Atención por asesor', 'Detalle de cartera', 'Cartera actual por asesor (hoy)', 'Métricas adicionales',
 ]) {
  const table = namedTable(tree, title);
  const headers = nodes(table).filter(node => node.type === 'th');
  assert.ok(headers.some(th => th.props.scope === 'col'), title);
  assert.ok(headers.some(th => th.props.scope === 'row'), title);
 }
 assert.ok(nodes(tree).filter(node => node.props.role === 'region' && node.props.tabIndex === 0).length >= 14);
 assert.match(text(namedTable(tree, 'Cartera actual por asesor (hoy)')), /Sin asignar/);
 assert.match(text(namedTable(tree, 'Fichas cargadas por proyecto')), /Varios proyectos/);
 assert.match(text(tree), /«Varios proyectos» agrupa fichas con vínculos vigentes en más de un proyecto visible\. Cada ficha se cuenta una sola vez\./);
});

test('EVP-208 Tabla uses the same date bins and totals as the evolution chart for a day, week, and month', async () => {
 const page = statisticsPage({ mock: true, user: { role: 'ADMIN', source: 'mock' } });
 page.render(); await page.load();
 const data = page.state[4];
 const { StatisticsTable } = tableModules();
 const totals = (chart, series) => nodes(chart.render('EvolutionChart', { series, onRange() {} }))
  .find(node => node.props.className === 'stats-evolution-total');
 for (const [length, step] of [[14, 1], [45, 7], [410, 30]]) {
  const series = Array.from({ length }, (_, i) => ({
   date: new Date(Date.UTC(2025, 0, i + 1)).toISOString().slice(0, 10), leads: 1 + i % 3, period_won: i % 2,
  }));
  const tree = expandTable(StatisticsTable({ data: { ...data, series }, periodText: 'en el período', advisor: '', onAdvisor() {} }));
  const table = namedTable(tree, 'Evolución del período');
  const chart = charts();
  const leads = totals(chart, series);
  const firstChart = chart.render('EvolutionChart', { series, onRange() {} });
  nodes(firstChart).find(node => node.type === 'select').props.onChange({ target: { value: 'period_won' } });
  const won = totals(chart, series);
  assert.deepEqual(cells(table, 'tfoot'), [text(leads.props.children[0]), text(won.props.children[0])]);
  const detail = nodes(table).find(node => node.type === 'tbody');
  assert.equal(nodes(detail).filter(node => node.type === 'tr').length, Math.ceil(length / step));
  const firstBin = nodes(firstChart).find(node => node.type === 'button').props['aria-label'];
  assert.match(firstBin, new RegExp(`^Filtrar del ${series[0].date} al ${series[step - 1].date}:`));
  assert.equal(cells(table, 'tbody')[0], chart.formatNumber(series.slice(0, step).reduce((sum, row) => sum + row.leads, 0)));
 }
});

test('EVP-208 Tabla shares filtered metrics, preserves missing data, and renders chart details without a monthly payload', async () => {
 const page = statisticsPage({ mock: true, user: { role: 'ADMIN', source: 'mock' } });
 page.render(); await page.load();
 const data = page.state[4];
 const { StatisticsTable } = tableModules();
 const render = data => expandTable(StatisticsTable({ data, periodText: 'en el período', advisor: '', onAdvisor() {} }));
 const mockChart = charts();
 const detail = render({ ...data, table: undefined });
 assert.match(text(detail), /Planilla mensual.*no está disponible/i);
 const attendance = namedTable(detail, 'Atención por asesor');
 assert.deepEqual(cells(attendance, 'tfoot'), [
  mockChart.formatNumber(data.total.conversations), mockChart.formatNumber(data.total.answered),
  mockChart.formatNumber(data.total.conversations - data.total.answered), mockChart.formatDuration(data.total.response_minutes),
  mockChart.formatNumber(data.total.resolved), mockChart.formatDuration(data.total.resolution_minutes),
 ]);
 const indicators = namedTable(detail, 'Indicadores principales');
 for (const item of ['Esperan respuesta de una persona', 'Leads ingresados', 'Cierres del período', 'Primera respuesta', 'Cobertura humana']) {
  assert.ok(nodes(indicators).some(node => node.type === 'th' && text(node) === item));
 }
 const empty = render({ ...data, current: undefined, advisors: [], series: [], total: { ...data.total, leads: 0, conversations: 0, answered: 0, resolved: 0, in_portfolio: null, response_minutes: null, resolution_minutes: null, conversion: null } });
 assert.deepEqual(cells(namedTable(empty, 'Atención por asesor'), 'tfoot'), ['Sin datos', 'Sin datos', 'Sin datos', 'Sin datos', 'Sin datos', 'Sin datos']);
 const responseRow = nodes(namedTable(empty, 'Indicadores principales')).find(node => node.type === 'tr'
  && nodes(node).some(child => child.type === 'th' && text(child) === 'Primera respuesta'));
 assert.equal((text(responseRow).match(/Sin datos/g) ?? []).length, 1);
 assert.match(text(empty), /Sin datos para estos filtros/);
});

test('EVP-208 Equipo and Tabla agree after the same combined adviser, stage and project filter', async () => {
 const page = statisticsPage({ mock: true, user: { role: 'ADMIN', source: 'mock' } });
 page.render(); await page.load();
 const view = page.render();
 nodes(view).find(node => node.type === 'ProjectFilter').props.onChange({ projectIds: ['stats-colinas-2', 'stats-loteo-san-pablo'], withoutProject: false });
 let tree = page.render();
 nodes(tree).filter(node => node.type === 'select')[0].props.onChange({ target: { value: 'stats-lucia' } });
 tree = page.render();
 nodes(tree).filter(node => node.type === 'select')[1].props.onChange({ target: { value: 'CONTACTED' } });
 page.render(); await page.load();
 page.render().props.onValueChange('Equipo');
 const chart = nodes(page.render()).find(node => node.type === 'table');
 const chartValues = cells(chart, 'tbody');
 assert.equal(page.state[4].advisors.length, 1);
 assert.equal(page.state[4].advisors[0].id, 'stats-lucia');
 page.render().props.onValueChange('Tabla');
 page.render(); await page.load();
 const table = nodes(page.render()).find(node => node.type?.name === 'StatisticsTable');
 const detail = namedTable(expandTable(table), 'Detalle de cartera');
 assert.match(text(detail), /Lucía Fernández/);
 assert.doesNotMatch(text(detail), /Sofía Ríos|Marcos Villalba/);
 assert.deepEqual(cells(detail, 'tbody').map(value => value === '–0' ? '0' : value), chartValues);
});
