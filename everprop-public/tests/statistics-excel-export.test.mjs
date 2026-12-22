import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
import ExcelJS from 'exceljs';

const read = (path) => fs.readFileSync(new URL(path, import.meta.url), 'utf8');

function loadModule(path) {
  const code = ts.transpileModule(read(path), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022, esModuleInterop: true },
  }).outputText;
  const ctx = {
    exports: {},
    Intl,
    Date,
    Number,
    String,
    Math,
    require(mod) {
      if (mod === 'exceljs') return ExcelJS;
      if (mod === '@/lib/statistics-series') return loadModule('../src/lib/statistics-series.ts');
      throw new Error(`Unexpected module: ${mod}`);
    },
  };
  vm.runInNewContext(code, ctx);
  return ctx.exports;
}
const loadExportHelper = () => loadModule('../src/lib/statistics-excel-export.ts');

const sampleStats = {
  from: '2026-12-01',
  to: '2026-12-20',
  timezone: 'America/Argentina/Buenos_Aires',
  has_simulated_data: false,
  total: {
    simulated_leads: 0, leads: 42, active: 18, won: 6, lost: 4, in_portfolio: 12,
    attended: 35, period_won: 5, undated_won: 1, conversations: 30, answered: 28, resolved: 20,
    conversion: 14.3, close_rate: 60, response_minutes: 12, resolution_minutes: 45,
  },
  series: [
    { date: '2026-12-01', leads: 10, period_won: 2 },
    { date: '2026-12-02', leads: 8, period_won: 1 },
  ],
  advisors: [
    {
      id: 'a1', name: '=MALICIOUS()', simulated_leads: 0, leads: 20, active: 9, won: 4, lost: 1,
      in_portfolio: 7, attended: 19, period_won: 4, undated_won: 0, conversations: 15, answered: 15,
      resolved: 12, conversion: 20, close_rate: 80, response_minutes: 8, resolution_minutes: 30,
    },
  ],
  advisor_options: [{ id: 'a1', name: 'Marcos' }],
  current: {
    total_leads: 100, active: 40, active_contacted: 30, won: 25, lost: 15,
    by_stage: [{ code: 'NEW', name: 'Nuevo', category: 'OPEN', count: 10, contacted: 2 }],
    by_advisor: [],
  },
  table: {
    months: ['2026-11', '2026-12'],
    from: '2026-11-01',
    to: '2026-12-20',
    portfolio_available: true,
    operations_by_project: { rows: [{ id: 'p1', name: 'Loteo San Pablo', values: [2, 3], total: 5 }], totals: [2, 3], total: 5 },
    operations_by_advisor: { rows: [{ id: 'a1', name: 'Marcos', values: [2, 3], total: 5 }], totals: [2, 3], total: 5 },
    new_leads_by_advisor: { rows: [{ id: 'a1', name: 'Marcos', values: [12, 20], total: 32 }], totals: [12, 20], total: 32 },
    new_leads_by_project: { rows: [{ id: 'p1', name: 'Loteo San Pablo', values: [12, 20], total: 32 }], totals: [12, 20], total: 32 },
    portfolio_by_advisor: { rows: [{ id: 'a1', name: 'Marcos', values: [5, 7], total: 12 }], totals: [5, 7], total: 12 },
    interviews: [4, 6],
    whatsapp: [8, 14],
  },
};

test('EVP-322 describeExportScope lista filtros activos y advierte exportación total sin filtros', () => {
  const { describeExportScope } = loadExportHelper();

  const withFilters = describeExportScope({
    allTime: false,
    periodLabel: 'del 01/12/2026 al 20/12/2026',
    advisorName: 'Marcos',
    projectName: 'Loteo San Pablo',
    stageName: 'Negociación',
    hasAdvisorFilter: true,
    hasProjectFilter: true,
    hasStageFilter: true,
  });
  assert.equal(withFilters.hasFilters, true);
  assert.equal(withFilters.activeFilters.length, 4);
  assert.equal(withFilters.warning, null);

  const withoutFilters = describeExportScope({
    allTime: true,
    periodLabel: 'todo el historial',
    advisorName: 'Todo el equipo',
    projectName: 'Todos los proyectos',
    stageName: '',
    hasAdvisorFilter: false,
    hasProjectFilter: false,
    hasStageFilter: false,
  });
  assert.equal(withoutFilters.hasFilters, false);
  assert.equal(withoutFilters.activeFilters.length, 0);
  assert.match(withoutFilters.warning, /TODA la información/);
});

const scope = { allTime: false, periodLabel: 'del 01/12/2026 al 20/12/2026', advisorName: 'Todo el equipo', projectName: 'Todos los proyectos', hasAdvisorFilter: false, hasProjectFilter: false, hasStageFilter: false };

// Reads the generated file back, so what is checked is what Excel opens.
async function exportedWorkbook(data, options = scope) {
  const wb = await loadExportHelper().buildStatisticsWorkbook(data, options);
  const read = new ExcelJS.Workbook();
  await read.xlsx.load(await wb.xlsx.writeBuffer());
  return read;
}
function findRow(sheet, label, from = 1) {
  for (let number = from; number <= sheet.rowCount; number++) if (sheet.getCell(number, 1).value === label) return sheet.getRow(number);
  throw new Error(`Falta la fila ${label} en ${sheet.name}`);
}

test('EVP-322 el Excel conserva hojas, valores numéricos y sanitiza fórmulas', async () => {
  const wb = await exportedWorkbook(sampleStats);
  assert.deepEqual(wb.worksheets.map(sheet => sheet.name), ['Resumen', 'Equipo', 'Evolución', 'Operaciones por proyecto', 'Operaciones por ejecutivo', 'Fichas por asesor', 'Fichas por proyecto', 'Cartera mensual']);
  const team = wb.getWorksheet('Equipo');
  assert.equal(findRow(team, "'=MALICIOUS()").getCell(2).value, 20);
  assert.equal(findRow(team, 'Total').getCell(2).value, 42);
  const summary = wb.getWorksheet('Resumen');
  assert.equal(findRow(summary, 'Esperan respuesta de una persona').getCell(2).value, 2);
  assert.equal(findRow(summary, 'Descartados').getCell(2).value, 4);
  assert.equal(findRow(wb.getWorksheet('Fichas por asesor'), 'WhatsApp').getCell(4).value, 22);
});

test('EVP-322 «En cartera» sale en el Excel solo cuando la API lo informa', async () => {
  const labels = wb => ['Resumen', 'Equipo'].flatMap(name => wb.getWorksheet(name).getSheetValues().flat());
  const wb = await exportedWorkbook(sampleStats);
  assert.equal(findRow(wb.getWorksheet('Resumen'), 'En Cartera de Protección').getCell(2).value, 12);
  assert.ok(labels(wb).includes('En cartera'));
  const without = structuredClone(sampleStats);
  without.total.in_portfolio = without.advisors[0].in_portfolio = null;
  assert.ok(!labels(await exportedWorkbook(without)).some(value => /^En cartera/i.test(value)));
});

test('EVP-322 porcentajes y tiempos se leen con unidad y siguen siendo números', async () => {
  const summary = (await exportedWorkbook(sampleStats)).getWorksheet('Resumen');
  const conversion = findRow(summary, 'Conversión (ganados / ingresados)').getCell(2);
  assert.ok(Math.abs(conversion.value - 0.143) < 1e-9);
  assert.equal(conversion.numFmt, '0.0%');
  // ExcelJS reads a duration back as a date: 12 minutes after its epoch.
  const response = findRow(summary, 'Primera respuesta (promedio)').getCell(2);
  assert.equal(response.value.toISOString().slice(11, 16), '00:12');
  assert.match(response.numFmt, /min/);
  const empty = structuredClone(sampleStats);
  Object.assign(empty.total, { conversion: null, response_minutes: null });
  const noData = (await exportedWorkbook(empty)).getWorksheet('Resumen');
  assert.equal(findRow(noData, 'Conversión (ganados / ingresados)').getCell(2).value, 's/d');
  assert.equal(findRow(noData, 'Primera respuesta (promedio)').getCell(2).value, 's/d');
});

test('EVP-322 cada hoja entra en el ancho de una A4 y repite título y filtros al imprimir', async () => {
  const wb = await exportedWorkbook(sampleStats);
  for (const sheet of wb.worksheets) {
    const { paperSize, fitToPage, fitToWidth, fitToHeight } = sheet.pageSetup;
    assert.deepEqual({ paperSize, fitToPage, fitToWidth, fitToHeight }, { paperSize: 9, fitToPage: true, fitToWidth: 1, fitToHeight: 1 }, sheet.name);
    assert.match(sheet.pageSetup.printTitlesRow, /^1:\d+$/);
    assert.equal(sheet.getCell('B2').value, 'Del 01/12/2026 al 20/12/2026', sheet.name);
    assert.equal(sheet.getCell('B3').value, 'Todo el equipo', sheet.name);
    assert.ok(sheet.views[0].ySplit >= 5, sheet.name);
  }
  const header = findRow(wb.getWorksheet('Equipo'), 'Asesor', 6).getCell(2);
  assert.equal(header.font.bold, true);
  assert.equal(header.fill.fgColor.argb, 'FF1F3A5F');
  assert.equal(header.border.bottom.style, 'thin');
});

test('EVP-322 los filtros elegidos se destacan en todas las hojas y los no elegidos quedan atenuados', async () => {
  const wb = await exportedWorkbook(sampleStats, { ...scope, projectName: 'Loteo San Pablo, Valle Verde, Altos', hasProjectFilter: true });
  for (const sheet of wb.worksheets) {
    assert.deepEqual([2, 3, 4, 5].map(row => sheet.getCell(row, 1).value), ['Período', 'Asesor', 'Proyecto', 'Etapa'], sheet.name);
    assert.deepEqual([2, 3, 4, 5].map(row => Boolean(sheet.getCell(row, 2).font.bold)), [true, false, true, false], sheet.name);
    assert.equal(sheet.getCell('B4').value, 'Loteo San Pablo, Valle Verde, Altos');
    assert.equal(sheet.getCell('B4').fill.fgColor.argb, 'FFFFE08A');
    assert.equal(sheet.getCell('A1').font.name, sheet.getCell('B4').font.name);
  }
  const all = (await exportedWorkbook(sampleStats, { ...scope, allTime: true })).getWorksheet('Resumen');
  assert.ok([2, 3, 4, 5].every(row => !all.getCell(row, 2).font.bold));

  // 50 projects, the most the panel allows: the filters must not fill the frozen area nor every printed page.
  const many = await exportedWorkbook(sampleStats, { ...scope, projectName: Array.from({ length: 50 }, (_, index) => `Proyecto de prueba ${index}`).join(', '), hasProjectFilter: true });
  assert.equal(many.getWorksheet('Resumen').pageSetup.printTitlesRow, '1:1');
  const monthly = many.getWorksheet('Fichas por asesor');
  assert.equal(monthly.views[0].ySplit, 1);
  assert.equal(monthly.getCell(Number(monthly.pageSetup.printTitlesRow.split(':')[0]), 1).value, 'Asesor');
});

test('EVP-322 una planilla larga usa varias páginas y repite el encabezado de meses', async () => {
  const long = structuredClone(sampleStats);
  long.table.new_leads_by_project.rows = Array.from({ length: 60 }, (_, index) => ({ id: `p${index}`, name: `Proyecto ${index}`, values: [1, 1], total: 2 }));
  const sheet = (await exportedWorkbook(long)).getWorksheet('Fichas por proyecto');
  assert.equal(sheet.pageSetup.fitToHeight, 0);
  const lastRepeated = Number(sheet.pageSetup.printTitlesRow.split(':')[1]);
  assert.equal(sheet.getCell(lastRepeated, 1).value, 'Proyecto');
  assert.equal(sheet.views[0].ySplit, lastRepeated);
});

test('EVP-322 avisa cuando la planilla mensual no cubre todo el período y agrupa historiales largos', async () => {
  const long = structuredClone(sampleStats);
  long.from = '2025-06-01';
  long.table.from = '2026-01-01';
  long.series = Array.from({ length: 400 }, (_, index) => ({ date: new Date(Date.UTC(2025, 5, 1 + index)).toISOString().slice(0, 10), leads: 1, period_won: 0 }));
  const wb = await exportedWorkbook(long, { ...scope, allTime: true });
  assert.match(wb.getWorksheet('Operaciones por proyecto').getCell('A6').value, /lo anterior no está incluido/);
  assert.doesNotMatch((await exportedWorkbook(sampleStats)).getWorksheet('Operaciones por proyecto').getCell('A6').value, /no está incluido/);
  const evolution = wb.getWorksheet('Evolución');
  assert.ok(evolution.rowCount < 30);
  assert.equal(findRow(evolution, 'Total').getCell(2).value, 400);
});

test('EVP-322 la página de estadísticas integra el botón y el diálogo de confirmación antes de exportar', () => {
  const page = read('../src/app/admin/estadisticas/page.tsx');
  assert.match(page, /Exportar Excel/);
  assert.match(page, /Exportar estadísticas a Excel/);
  assert.match(page, /describeExportScope/);
  assert.match(page, /includeTable: true/);
});
