import * as XLSX from "xlsx";
import type { CommercialStatistics, MonthlyStatisticsMatrix } from "@/lib/commercial-statistics-api";

export type StatisticsExportScope = {
  allTime: boolean;
  periodLabel: string;
  advisorName: string;
  projectName: string;
  stageName?: string;
  hasAdvisorFilter: boolean;
  hasProjectFilter: boolean;
  hasStageFilter: boolean;
};

export type ExportScopeSummary = {
  hasFilters: boolean;
  activeFilters: { label: string; value: string }[];
  headline: string;
  warning: string | null;
};

const monthFormat = new Intl.DateTimeFormat("es-AR", { month: "short", year: "2-digit", timeZone: "UTC" });

/** Neutraliza celdas que comiencen con caracteres de fórmula para evitar CSV/Excel formula injection. */
export function safeExcelCell(value: string | number | null | undefined): string | number {
  if (value === null || value === undefined) return "";
  if (typeof value === "number") return Number.isFinite(value) ? value : "";
  return /^[=+\-@\t\r]/.test(value) ? `'${value}` : value;
}

export function describeExportScope(scope: StatisticsExportScope): ExportScopeSummary {
  const activeFilters: { label: string; value: string }[] = [];
  if (!scope.allTime) activeFilters.push({ label: "Período", value: scope.periodLabel });
  if (scope.hasAdvisorFilter) activeFilters.push({ label: "Asesor", value: scope.advisorName });
  if (scope.hasProjectFilter) activeFilters.push({ label: "Proyecto", value: scope.projectName });
  if (scope.hasStageFilter && scope.stageName) activeFilters.push({ label: "Etapa", value: scope.stageName });

  if (activeFilters.length === 0) {
    return {
      hasFilters: false,
      activeFilters: [],
      headline: "No tenés filtros aplicados.",
      warning: "Se va a generar un archivo Excel en formato de tablas con TODA la información disponible.",
    };
  }

  return {
    hasFilters: true,
    activeFilters,
    headline: "Se va a generar un archivo Excel en formato de tablas con los filtros aplicados actualmente:",
    warning: null,
  };
}

function autoColumnWidths(rows: (string | number)[][]) {
  const widths: number[] = [];
  for (const row of rows) {
    row.forEach((cell, idx) => {
      const len = String(cell ?? "").length;
      widths[idx] = Math.min(48, Math.max(widths[idx] ?? 10, len + 3));
    });
  }
  return widths.map((wch) => ({ wch }));
}

function sheetFromAoa(rows: (string | number)[][]): XLSX.WorkSheet {
  const sheet = XLSX.utils.aoa_to_sheet(rows);
  sheet["!cols"] = autoColumnWidths(rows);
  return sheet;
}

function monthlyMatrixRows(
  title: string,
  dimension: string,
  months: string[],
  matrix: MonthlyStatisticsMatrix,
  activity?: { name: string; values: (number | null)[] }[],
): (string | number)[][] {
  const monthHeaders = months.map((m) => monthFormat.format(new Date(`${m}-01T12:00:00Z`)));
  const rows: (string | number)[][] = [
    [safeExcelCell(title)],
    [dimension, ...monthHeaders, "Total"],
  ];

  for (const row of matrix.rows) {
    rows.push([
      safeExcelCell(row.name),
      ...months.map((_, index) => (row.values[index] === null || row.values[index] === undefined ? "s/d" : row.values[index] as number)),
      row.total,
    ]);
  }

  rows.push([
    "Total",
    ...months.map((_, index) => (matrix.totals[index] === null || matrix.totals[index] === undefined ? "s/d" : matrix.totals[index] as number)),
    matrix.total,
  ]);

  if (activity) {
    for (const extra of activity) {
      const hasAny = extra.values.some((v) => v !== null && v !== undefined);
      const sum = hasAny ? extra.values.reduce<number>((acc, v) => acc + (v ?? 0), 0) : "s/d";
      rows.push([
        safeExcelCell(extra.name),
        ...months.map((_, index) => (extra.values[index] === null || extra.values[index] === undefined ? "s/d" : extra.values[index] as number)),
        sum,
      ]);
    }
  }

  return rows;
}

export function buildStatisticsWorkbook(
  data: CommercialStatistics,
  scope: Pick<StatisticsExportScope, "allTime" | "periodLabel" | "advisorName" | "projectName" | "stageName">,
): XLSX.WorkBook {
  const wb = XLSX.utils.book_new();
  const exportedAt = new Intl.DateTimeFormat("es-AR", {
    timeZone: "America/Argentina/Buenos_Aires",
    dateStyle: "short",
    timeStyle: "short",
  }).format(new Date());

  // 1. Hoja Resumen
  const summaryRows: (string | number)[][] = [
    ["Reporte de Estadísticas Comerciales"],
    ["Período", safeExcelCell(scope.allTime ? `Todo el historial (${scope.periodLabel})` : scope.periodLabel)],
    ["Asesor", safeExcelCell(scope.advisorName)],
    ["Proyecto", safeExcelCell(scope.projectName)],
    ["Etapa", safeExcelCell(scope.stageName || "Todas las etapas")],
    ["Exportado", exportedAt],
    [],
    ["Indicador del período", "Valor"],
    ["Leads del período", data.total.leads],
    ["Activos", data.total.active],
    ["Ganados", data.total.won],
    ["Perdidos", data.total.lost],
    ["En cartera de protección", data.total.in_portfolio ?? "No disponible"],
    ["Atendidos", data.total.attended],
    ["Cierres del período", data.total.period_won],
    ["Conversión (%)", data.total.conversion ?? "s/d"],
    ["Tasa de cierre (%)", data.total.close_rate ?? "s/d"],
    ["Conversaciones", data.total.conversations],
    ["Respondidas", data.total.answered],
    ["Resueltas", data.total.resolved],
    ["Tiempo de respuesta (min)", data.total.response_minutes ?? "s/d"],
    ["Tiempo de resolución (min)", data.total.resolution_minutes ?? "s/d"],
  ];

  if (data.current) {
    summaryRows.push(
      [],
      ["Estado actual de la cartera (hoy)", "Valor"],
      ["Total leads", data.current.total_leads],
      ["Activos hoy", data.current.active],
      ["En seguimiento activo", data.current.active_contacted],
      ["Ganados (histórico)", data.current.won],
      ["Perdidos (histórico)", data.current.lost],
    );
    if (data.current.by_stage.length > 0) {
      summaryRows.push([], ["Etapa actual", "Categoría", "Leads", "Contactados"]);
      for (const stage of data.current.by_stage) {
        summaryRows.push([safeExcelCell(stage.name), safeExcelCell(stage.category), stage.count, stage.contacted]);
      }
    }
  }
  XLSX.utils.book_append_sheet(wb, sheetFromAoa(summaryRows), "Resumen");

  // 2. Hoja Equipo (por asesor)
  const advisorRows: (string | number)[][] = [
    ["Asesor", "Leads", "Activos", "Ganados", "Perdidos", "En cartera", "Atendidos", "Cierres del período", "Conversión (%)", "Tasa de cierre (%)", "Resp. (min)", "Resol. (min)"],
    ...data.advisors.map((a) => [
      safeExcelCell(a.name),
      a.leads,
      a.active,
      a.won,
      a.lost,
      a.in_portfolio ?? "s/d",
      a.attended,
      a.period_won,
      a.conversion ?? "s/d",
      a.close_rate ?? "s/d",
      a.response_minutes ?? "s/d",
      a.resolution_minutes ?? "s/d",
    ]),
  ];
  XLSX.utils.book_append_sheet(wb, sheetFromAoa(advisorRows), "Equipo");

  // 3. Hoja Evolución
  const seriesRows: (string | number)[][] = [
    ["Fecha", "Leads", "Cierres del período"],
    ...data.series.map((point) => [safeExcelCell(point.date), point.leads, point.period_won]),
  ];
  XLSX.utils.book_append_sheet(wb, sheetFromAoa(seriesRows), "Evolución");

  // 4. Hojas de planilla mensual (cuando está disponible)
  if (data.table) {
    const { months } = data.table;
    const opsRows: (string | number)[][] = [
      ...monthlyMatrixRows("Operaciones por proyecto", "Proyecto", months, data.table.operations_by_project),
      [],
      ...monthlyMatrixRows("Operaciones por ejecutivo comercial", "Ejecutivo", months, data.table.operations_by_advisor),
    ];
    XLSX.utils.book_append_sheet(wb, sheetFromAoa(opsRows), "Operaciones");

    const leadsRows: (string | number)[][] = [
      ...monthlyMatrixRows(
        "Fichas cargadas por asesor",
        "Asesor",
        months,
        data.table.new_leads_by_advisor,
        [
          { name: "Entrevistas", values: data.table.interviews },
          { name: "WhatsApp", values: data.table.whatsapp },
        ],
      ),
      [],
      ...monthlyMatrixRows("Fichas cargadas por proyecto", "Proyecto", months, data.table.new_leads_by_project),
    ];
    XLSX.utils.book_append_sheet(wb, sheetFromAoa(leadsRows), "Fichas");

    if (data.table.portfolio_available) {
      const portfolioRows = monthlyMatrixRows("Cartera por vendedor", "Vendedor", months, data.table.portfolio_by_advisor);
      XLSX.utils.book_append_sheet(wb, sheetFromAoa(portfolioRows), "Cartera mensual");
    }
  }

  return wb;
}

export function exportStatisticsToExcel(
  data: CommercialStatistics,
  scope: Pick<StatisticsExportScope, "allTime" | "periodLabel" | "advisorName" | "projectName" | "stageName">,
): string {
  const wb = buildStatisticsWorkbook(data, scope);
  const slug = scope.allTime ? "historico-completo" : `${data.from}-a-${data.to}`;
  const filename = `estadisticas-everprop-${slug}.xlsx`;
  XLSX.writeFile(wb, filename);
  return filename;
}
