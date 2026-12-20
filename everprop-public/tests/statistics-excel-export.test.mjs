import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';
import ts from 'typescript';
import * as XLSX from 'xlsx';

const read = (path) => fs.readFileSync(new URL(path, import.meta.url), 'utf8');

function loadExportHelper() {
  const code = ts.transpileModule(read('../src/lib/statistics-excel-export.ts'), {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
  }).outputText;
  const ctx = {
    exports: {},
    Intl,
    Date,
    Number,
    String,
    Math,
    require(mod) {
      if (mod === 'xlsx') return XLSX;
      throw new Error(`Unexpected module: ${mod}`);
    },
  };
  vm.runInNewContext(code, ctx);
  return ctx.exports;
}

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

test('EVP-322 buildStatisticsWorkbook genera hojas tabulares y sanitiza fórmulas', () => {
  const { buildStatisticsWorkbook } = loadExportHelper();
  const wb = buildStatisticsWorkbook(sampleStats, {
    allTime: false,
    periodLabel: 'del 01/12/2026 al 20/12/2026',
    advisorName: 'Todo el equipo',
    projectName: 'Todos los proyectos',
  });

  assert.deepEqual(wb.SheetNames, ['Resumen', 'Equipo', 'Evolución', 'Operaciones', 'Fichas', 'Cartera mensual']);
  const teamRows = XLSX.utils.sheet_to_json(wb.Sheets['Equipo'], { header: 1 });
  assert.equal(teamRows[0][0], 'Asesor');
  assert.equal(teamRows[1][0], "'=MALICIOUS()");
  assert.equal(teamRows[1][1], 20);
});

test('EVP-322 la página de estadísticas integra el botón y el diálogo de confirmación antes de exportar', () => {
  const page = read('../src/app/admin/estadisticas/page.tsx');
  assert.match(page, /Exportar Excel/);
  assert.match(page, /Exportar estadísticas a Excel/);
  assert.match(page, /describeExportScope/);
  assert.match(page, /includeTable: true/);
});
