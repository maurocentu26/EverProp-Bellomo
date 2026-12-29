import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
function client(responder) {
 const context = {exports:{},process:{env:{}},URL,Headers,Event,DOMException,AbortSignal,document:{cookie:''},window:{location:{origin:'http://localhost:3000'},dispatchEvent(){}},fetch:async(url,init)=>({ok:true,status:200,json:async()=>responder(String(url),init)}),require(){throw Error('Unexpected runtime import');}};
 vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/lib/everprop-api.ts',import.meta.url),'utf8'),{compilerOptions:{module:ts.ModuleKind.CommonJS,target:ts.ScriptTarget.ES2022}}).outputText,context);
 return context.exports;
}

test('catalog loads only the initial property page and further pages are requested explicitly', async () => {
 const requests = [];
 const api = client((url) => {
  const request = new URL(url);
  requests.push(request);
  const page = Number(request.searchParams.get('page'));
  if (request.pathname.endsWith('/projects')) return {data: [{public_id: `project-${page}`, name: `Project ${page}`, project_type: 'LAND_DEVELOPMENT', status: 'AVAILABLE'}], meta: {last_page: 3}};
  return {data: Array.from({length: page === 3 ? 5 : 100}, (_, i) => ({public_id: `property-${(page - 1) * 100 + i}`, title: `Property ${page}-${i}`, operation: 'SALE', category: page === 1 ? 'LOT' : page === 2 ? 'LOCAL' : 'APARTMENT', status: 'AVAILABLE', project: {public_id: `project-${page}`}})), meta: {last_page: 3}};
 });
 const catalog = await api.loadEverpropCatalog();
 assert.equal(catalog.properties.length, 100);
 assert.equal(catalog.projects.length, 3);
 assert.equal(catalog.properties.at(-1).id, 'property-99');
 assert.equal(requests.filter(url => url.pathname.endsWith('/properties')).length, 1);
 const nextPage = await api.loadEverpropPropertiesPage(2, {projectId: 'project-2', status: 'available'});
 assert.equal(nextPage.length, 100);
 assert.equal(nextPage[0].id, 'property-100');
 assert.equal(nextPage[0].propertyType, 'Local');
 const nextRequest = requests.at(-1);
 assert.equal(nextRequest.searchParams.get('page'), '2');
 assert.equal(nextRequest.searchParams.get('per_page'), '100');
 assert.equal(nextRequest.searchParams.get('project'), 'project-2');
 assert.equal(nextRequest.searchParams.get('status'), 'AVAILABLE');
});
test('lead creation preserves zero budget, optional assignment and commercial fields', async () => {
 let request;
 const api = client((url, init) => {
  request = {url, body: JSON.parse(init.body)};
  return {data: {id: 'lead-a', name: 'Nuevo lead', stage: 'NEW', property_ids: []}};
 });
 await api.createEverpropLead({name: 'Nuevo lead', phone: '+5493881234567', origin: 'WhatsApp', priority: 'HIGH', budget: 0, currency: 'ARS', notes: 'Consulta', agentId: null});
 assert.match(request.url, /\/api\/v1\/admin\/leads$/);
 assert.deepEqual(request.body, {name: 'Nuevo lead', source_channel: 'WHATSAPP', email: null, phone: '+5493881234567', stage: 'NEW', priority: 'HIGH', budget: 0, currency: 'ARS', notes: 'Consulta', agent_id: null, property_id: null});
 await api.createEverpropLead({name: 'Nuevo lead', agentId: 'advisor-a'});
 assert.equal(request.body.agent_id, 'advisor-a');
 assert.equal(request.body.budget, null);
});
test('lead creation supports linking propertyId and mapLead maps full commercial profile', async () => {
 let request;
 const api = client((url, init) => {
  request = {url, body: JSON.parse(init.body)};
  return {data: {
   id: 'lead-b',
   name: 'Lead con inmueble',
   source_channel: 'WHATSAPP',
   stage: 'NEW',
   budget: 150000,
   currency: 'USD',
   priority: 'HIGH',
   properties: [{
    id: 'prop-1',
    title: 'Depto Centro',
    price: 120000,
    currency: 'USD',
    project_name: 'Torre Central',
    unit_number: '4B',
    sector_name: 'Torre 1',
   }],
  }};
 });
 const lead = await api.createEverpropLead({
  name: 'Lead con inmueble',
  propertyId: 'prop-1',
  budget: 150000,
  currency: 'USD',
  priority: 'HIGH',
 });
 assert.equal(request.body.property_id, 'prop-1');
 assert.equal(request.body.budget, 150000);
 assert.equal(request.body.currency, 'USD');
 assert.equal(lead.budget, 150000);
 assert.equal(lead.currency, 'USD');
 assert.equal(lead.priority, 'HIGH');
 assert.equal(lead.interests[0].price, 120000);
 assert.equal(lead.interests[0].projectName, 'Torre Central');
 assert.equal(lead.interests[0].unitNumber, '4B');
 assert.equal(lead.interests[0].sectorName, 'Torre 1');
 assert.equal(lead.interests[0].unitId, 'prop-1');
});

test('EVP-135: the create form sends its idempotency key and learns when the contact already had an open lead', async () => {
 let request;
 const api = client((url, init) => {
  request = {url, headers: new Headers(init.headers), body: JSON.parse(init.body)};
  return {data: {id: 'lead-open', name: 'Laura', source_channel: 'MANUAL', stage: 'NEW', property_ids: []}, duplicate: true};
 });
 const lead = await api.createEverpropLead({name: 'Laura', phone: '11 5555-0000', idempotencyKey: 'form-key-0001'});
 assert.equal(request.headers.get('Idempotency-Key'), 'form-key-0001');
 assert.equal(request.body.idempotencyKey, undefined, 'the key travels as a header, not in the body');
 assert.equal(lead.duplicate, true);
 assert.equal(lead.id, 'lead-open');
 assert.equal(lead.origin, 'Carga manual');
});

test('EVP-134: editors send the loaded version and a 409 is recognized as a version conflict', async () => {
 let request;
 let status = 200;
 const context = {exports:{},process:{env:{}},URL,Headers,Event,DOMException,AbortSignal,document:{cookie:''},window:{location:{origin:'http://localhost:3000'},dispatchEvent(){}},
  fetch:async(url,init)=>{ request = {url: String(url), body: init?.body ? JSON.parse(init.body) : null}; return status === 200
   ? {ok:true,status,json:async()=>(request.body ? {status:'updated',version:8} : {data:{id:'lead-a',name:'Ana',version:7,property_ids:[]}})}
   : {ok:false,status,json:async()=>({error:{code:'LEAD_VERSION_CONFLICT',message:'Otra persona modificó este lead mientras lo editabas.'},data:{version:8}})}; },
  require(){throw Error('Unexpected runtime import');}};
 vm.runInNewContext(ts.transpileModule(fs.readFileSync(new URL('../src/lib/everprop-api.ts',import.meta.url),'utf8'),{compilerOptions:{module:ts.ModuleKind.CommonJS,target:ts.ScriptTarget.ES2022}}).outputText,context);
 const api = context.exports;
 assert.equal((await api.loadEverpropLeadById('lead-a')).version, 7);
 assert.equal((await api.updateEverpropLead('lead-a', {notes: 'Version A', version: 7})).version, 8);
 assert.deepEqual(request.body, {notes: 'Version A', version: 7});
 await api.updateEverpropLead('lead-a', {stage: 'WON'});
 assert.deepEqual(request.body, {stage: 'WON'}, 'single-field actions do not send a version');
 status = 409;
 const error = await api.updateEverpropLead('lead-a', {notes: 'Version B', version: 7}).catch((e) => e);
 assert.equal(api.isLeadVersionConflict(error), true);
 assert.equal(api.isLeadVersionConflict(new Error('x')), false);
});

test('EVP-314: channel origins are shown and locked, and an edit never turns an unknown origin into WEB_FORM', async () => {
 let body;
 const api = client((url, init) => { body = JSON.parse(init.body); return {status: 'updated', version: 2}; });
 const origin = (source_channel) => { const lead = api.mapLead({id: 'l', name: 'Ana', source_channel}); return [lead.origin, lead.originLocked]; };
 assert.deepEqual(origin('INSTAGRAM_DM'), ['Instagram', true]);
 assert.deepEqual(origin('FACEBOOK_MESSENGER'), ['Messenger', true]);
 assert.deepEqual(origin('WEB_CHAT'), ['Chat web', true]);
 for (const code of ['WHATSAPP', 'WEB_FORM', 'PORTAL', 'REFERRAL', 'INSTAGRAM', 'MANUAL']) assert.equal(origin(code)[1], false, code);
 assert.deepEqual(origin(undefined), ['Web / Formulario', false]);

 await api.updateEverpropLead('l', {name: 'Ana', origin: 'Messenger'});
 assert.deepEqual(body, {name: 'Ana'});
 await api.updateEverpropLead('l', {origin: 'Referido'});
 assert.deepEqual(body, {source_channel: 'REFERRAL'});
});

test('EVP-301: mapLead maps multiple apiLead.interests including project-only interests and CRUD endpoints work', async () => {
 const calls = [];
 const api = client((url, init) => {
  calls.push({url, method: init?.method || 'GET', body: init?.body ? JSON.parse(init.body) : null});
  return {data: {
   id: 'lead-multi',
   name: 'Carla',
   stage: 'NEW',
   property_ids: ['prop-2'],
   interests: [
    {id: 'int-1', project_id: 'proj-1', project_name: 'Santa Emilia', property_id: null, operation: 'SALE', category: 'LOT', status: 'ACTIVE', interest_level: 'HIGH', notes: 'Interés general'},
    {id: 'int-2', project_id: 'proj-2', project_name: 'Valle Verde', property_id: 'prop-2', property_title: 'Lote 7', unit_number: '7', sector_name: 'A', operation: 'SALE', category: 'LOT', status: 'NEGOTIATING', interest_level: 'HOT', quoted_price: 85000, quoted_currency_code: 'USD'},
   ],
  }};
 });
 const mapped = api.mapLead({
  id: 'lead-multi',
  name: 'Carla',
  interests: [
   {id: 'int-1', project_id: 'proj-1', project_name: 'Santa Emilia', property_id: null, operation: 'SALE', category: 'LOT', status: 'ACTIVE', interest_level: 'HIGH'},
   {id: 'int-2', project_id: 'proj-2', project_name: 'Valle Verde', property_id: 'prop-2', property_title: 'Lote 7', unit_number: '7', sector_name: 'A', operation: 'SALE', category: 'LOT', status: 'NEGOTIATING', interest_level: 'HOT', quoted_price: 85000, quoted_currency_code: 'USD'},
  ],
 });
 assert.equal(mapped.interests.length, 2);
 assert.equal(mapped.interests[0].projectId, 'proj-1');
 assert.equal(mapped.interests[0].projectName, 'Santa Emilia');
 assert.equal(mapped.interests[0].propertyId, undefined);
 assert.equal(mapped.interests[1].unitId, 'prop-2');
 assert.equal(mapped.interests[1].status, 'negotiation');
 assert.equal(mapped.interests[1].price, 85000);

 await api.createEverpropLeadInterest('lead-multi', {projectId: 'proj-1', category: 'loteo', notes: 'Solo proyecto'});
 assert.match(calls.at(-1).url, /\/api\/v1\/admin\/leads\/lead-multi\/interests$/);
 assert.equal(calls.at(-1).method, 'POST');
 assert.deepEqual(calls.at(-1).body, {project_id: 'proj-1', property_id: null, operation: 'SALE', category: 'LOT', preferences: null, notes: 'Solo proyecto'});

 await api.updateEverpropLeadInterest('lead-multi', 'int-1', {projectId: 'proj-1', propertyId: 'prop-2'});
 assert.match(calls.at(-1).url, /\/api\/v1\/admin\/leads\/lead-multi\/interests\/int-1$/);
 assert.equal(calls.at(-1).method, 'PATCH');
 assert.equal(calls.at(-1).body.property_id, 'prop-2');

 await api.deleteEverpropLeadInterest('lead-multi', 'int-1');
 assert.match(calls.at(-1).url, /\/api\/v1\/admin\/leads\/lead-multi\/interests\/int-1$/);
 assert.equal(calls.at(-1).method, 'DELETE');
});
