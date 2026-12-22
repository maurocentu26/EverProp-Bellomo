import type { Cell, Workbook, Worksheet } from "exceljs";
import type { CommercialMetrics, CommercialStatistics, MonthlyStatisticsMatrix } from "@/lib/commercial-statistics-api";
import { groupStatisticsSeries } from "@/lib/statistics-series";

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

const monthFormat = new Intl.DateTimeFormat("es-AR", { month: "short", year: "2-digit", timeZone: "UTC" });
const dateFormat = new Intl.DateTimeFormat("es-AR", { day: "2-digit", month: "2-digit", year: "numeric", timeZone: "UTC" });
const formatDay = (day: string) => dateFormat.format(new Date(`${day}T12:00:00Z`));

// Cells stay numeric so the sheet can still be summed and sorted: the format only changes how they read.
const FORMATS = {
  count: '#,##0;-#,##0;"–"',
  whole: "#,##0",
  percent: "0.0%",
  duration: '[<0.0416666][m]" min";[h]" h "mm" min"',
};
type Format = keyof typeof FORMATS;
type Value = string | number | null | undefined;
type CellInput = Value | { value: Value; format: Format };
type Column = { label: string; format?: Format };
type MetricColumn = Column & { value: (row: CommercialMetrics) => Value };
type Filter = { label: string; value: string; chosen: boolean };

const NO_DATA = "s/d";
const COLORS = { header: "FF1F3A5F", total: "FFE3E9F0", band: "FFF5F7FA", border: "FFB8C2CC", muted: "FF55606B", chosen: "FFFFE08A" };
// The panel's fallback font: Avenir cannot travel inside the file and Segoe UI comes with Windows.
const HEADING_FONT = "Segoe UI";
const LINE = { style: "thin", color: { argb: COLORS.border } } as const;
const BORDERS = { top: LINE, bottom: LINE, left: LINE, right: LINE };
const MUTED = { italic: true, size: 9, color: { argb: COLORS.muted } };
const solid = (argb: string) => ({ type: "pattern", pattern: "solid", fgColor: { argb } }) as const;

/** Excel does not grow rows with wrapped text when it opens a generated file, so the height is estimated here. */
const wrappedHeight = (text: string, width: number, line = 15) => line * Math.max(1, Math.ceil((text.length * 1.05) / width)) + 3;

function writeValue(cell: Cell, input: CellInput, columnFormat: Format = "count") {
  const { value, format } = typeof input === "object" && input !== null ? input : { value: input, format: columnFormat };
  // Excel prints a negative time as #####.
  if (typeof value === "number" && Number.isFinite(value) && !(format === "duration" && value < 0)) {
    cell.value = format === "percent" ? value / 100 : format === "duration" ? Math.round(value) / 1440 : value;
    cell.numFmt = FORMATS[format];
  } else {
    cell.value = typeof value === "string" ? safeExcelCell(value) : NO_DATA;
  }
}

/** Text line across the whole width of the sheet. */
function addText(sheet: Worksheet, text: string, font: Partial<Cell["font"]>, line = 15) {
  const row = sheet.addRow([]);
  row.getCell(1).value = safeExcelCell(text);
  sheet.mergeCells(row.number, 1, row.number, sheet.columns.length);
  row.getCell(1).font = font;
  row.getCell(1).alignment = { wrapText: true, vertical: "middle" };
  const width = sheet.columns.reduce((sum, column) => sum + (column.width ?? 9), 0);
  row.height = wrappedHeight(text, (width * 11) / (font.size ?? 11), line);
}

/** One line per filter. The chosen ones stand out by weight and contrast too, so they also read in a black and white print. */
function addFilter(sheet: Worksheet, { label, value, chosen }: Filter) {
  const row = sheet.addRow([]);
  const [name, content] = [row.getCell(1), row.getCell(2)];
  sheet.mergeCells(row.number, 2, row.number, sheet.columns.length);
  name.value = label;
  content.value = safeExcelCell(value);
  name.font = { name: HEADING_FONT, size: 11, bold: chosen, color: { argb: chosen ? "FFFFFFFF" : COLORS.muted } };
  name.fill = solid(chosen ? COLORS.header : COLORS.band);
  content.font = { name: HEADING_FONT, size: chosen ? 12 : 11, bold: chosen, color: { argb: chosen ? "FF000000" : COLORS.muted } };
  if (chosen) content.fill = solid(COLORS.chosen);
  for (const cell of [name, content]) {
    cell.border = BORDERS;
    cell.alignment = { vertical: "middle", wrapText: true, indent: 1 };
  }
  const width = sheet.columns.slice(1).reduce((sum, column) => sum + (column.width ?? 9), 0);
  // 409 is the tallest row Excel allows.
  row.height = Math.min(409, wrappedHeight(value, width * 0.75, 17) + 2);
}

/** A4 page that fits the paper width and repeats its first rows (title and filters) on every printed page. */
function addSheet(wb: Workbook, name: string, title: string, filters: Filter[], widths: number[], orientation: "portrait" | "landscape") {
  const headRows = 1 + filters.length;
  const sheet = wb.addWorksheet(name, {
    pageSetup: {
      paperSize: 9, orientation, fitToPage: true, fitToWidth: 1, fitToHeight: 0, horizontalCentered: true, printTitlesRow: `1:${headRows}`,
      margins: { left: 0.4, right: 0.4, top: 0.5, bottom: 0.6, header: 0.3, footer: 0.3 },
    },
    headerFooter: { oddFooter: "&L&8EverProp · &A&R&8Página &P de &N" },
    views: [{ state: "frozen", ySplit: headRows, showGridLines: false }],
  });
  sheet.columns = widths.map(width => ({ width }));
  addText(sheet, title, { name: HEADING_FONT, bold: true, size: 20, color: { argb: COLORS.header } }, 32);
  filters.forEach(filter => addFilter(sheet, filter));
  return sheet;
}

/** Without a title the table is the only one of its sheet: its header stays frozen and repeats on every printed page. */
function addTable(sheet: Worksheet, title: string | null, columns: Column[], rows: CellInput[][], { total, extra = [], note }: {
  total?: CellInput[]; extra?: CellInput[][]; note?: string;
} = {}) {
  if (title) {
    sheet.addRow([]);
    addText(sheet, title, { bold: true, size: 12, color: { argb: COLORS.header } }, 17);
  }
  if (note) addText(sheet, note, MUTED, 13);
  if (!title) {
    const header = sheet.rowCount + 1;
    sheet.pageSetup.printTitlesRow = `1:${header}`;
    sheet.views = [{ state: "frozen", ySplit: header, xSplit: 1, showGridLines: false }];
  }

  const addCells = (values: CellInput[], style?: (cell: Cell, column: number) => void) => {
    const row = sheet.addRow([]);
    row.height = Math.max(...columns.map((column, index) => {
      const cell = row.getCell(index + 1);
      writeValue(cell, values[index], column.format);
      const text = typeof cell.value === "string" && cell.value !== NO_DATA ? cell.value : "";
      cell.border = BORDERS;
      cell.alignment = { horizontal: index === 0 ? "left" : "right", vertical: "middle", wrapText: text !== "" };
      if (cell.value === NO_DATA) cell.font = { color: { argb: COLORS.muted } };
      style?.(cell, index);
      return wrappedHeight(text, sheet.getColumn(index + 1).width ?? 9);
    }));
  };

  addCells(columns.map(column => column.label), (cell, index) => {
    cell.font = { bold: true, color: { argb: "FFFFFFFF" } };
    cell.fill = solid(COLORS.header);
    if (index) cell.alignment = { horizontal: "center", vertical: "middle", wrapText: true };
  });
  rows.forEach((values, index) => addCells(values, index % 2 ? cell => { cell.fill = solid(COLORS.band); } : undefined));
  if (!rows.length) addText(sheet, "Sin datos para estos filtros.", MUTED);
  if (total) addCells(total, cell => { cell.font = { bold: true }; cell.fill = solid(COLORS.total); });
  extra.forEach(values => addCells(values));
}

function addMonthlyTable(sheet: Worksheet, dimension: string, months: string[], matrix: MonthlyStatisticsMatrix, {
  activity = [], note,
}: { activity?: { name: string; values: (number | null)[] }[]; note?: string } = {}) {
  const line = (name: string, values: (number | null)[], total: number | null) => [name, ...months.map((_, index) => values[index]), total];
  addTable(
    sheet, null,
    [dimension, ...months.map(month => monthFormat.format(new Date(`${month}-01T12:00:00Z`))), "Total"].map(label => ({ label })),
    matrix.rows.map(row => line(row.name, row.values, row.total)),
    {
      note,
      total: line("Total", matrix.totals, matrix.total),
      extra: activity.map(({ name, values }) => line(name, values,
        values.some(value => value !== null) ? values.reduce<number>((sum, value) => sum + (value ?? 0), 0) : null)),
    },
  );
}

/** A very long project list would take over the screen and every printed page: then only the title or the table header repeats. */
function limitRepeatedRows(sheet: Worksheet) {
  const last = Number(sheet.pageSetup.printTitlesRow?.split(":")[1]);
  let height = 0;
  for (let row = 1; row <= last; row++) height += sheet.getRow(row).height;
  if (height <= 260) return;
  const [view] = sheet.views;
  const singleTable = view.state === "frozen" && Boolean(view.xSplit);
  const repeated = singleTable ? last : 1;
  sheet.pageSetup.printTitlesRow = `${repeated}:${repeated}`;
  sheet.views = [{ state: "frozen", ySplit: 1, xSplit: singleTable ? 1 : 0, showGridLines: false }];
}

/** Shrinks a sheet onto one page while it stays readable; longer ones keep the paper width and use more pages. */
function fitOnePage(sheet: Worksheet) {
  const { orientation, margins } = sheet.pageSetup;
  const paperHeight = orientation === "landscape" ? 595 : 842;
  const printable = paperHeight - 72 * ((margins?.top ?? 0) + (margins?.bottom ?? 0));
  let height = 0;
  sheet.eachRow({ includeEmpty: true }, row => { height += row.height || 15; });
  if (printable / height >= 0.7) sheet.pageSetup.fitToHeight = 1;
}

export async function buildStatisticsWorkbook(data: CommercialStatistics, scope: StatisticsExportScope): Promise<Workbook> {
  // Loaded on demand: only whoever exports downloads the library.
  const { default: ExcelJS } = await import("exceljs");
  const wb = new ExcelJS.Workbook();
  wb.creator = "EverProp";
  const { total, advisors, current, table } = data;
  const share = (value: number, of: number): CellInput => ({ value: of ? (100 * value) / of : null, format: "percent" });
  const duration = (value: number | null): CellInput => ({ value, format: "duration" });
  const period = scope.allTime
    ? `Todo el historial (${scope.periodLabel})`
    : scope.periodLabel.charAt(0).toUpperCase() + scope.periodLabel.slice(1);
  const filters: Filter[] = [
    { label: "Período", value: period, chosen: !scope.allTime },
    { label: "Asesor", value: scope.advisorName, chosen: scope.hasAdvisorFilter },
    { label: "Proyecto", value: scope.projectName, chosen: scope.hasProjectFilter },
    { label: "Etapa", value: scope.stageName || "Todas las etapas", chosen: scope.hasStageFilter },
  ];
  const exportedAt = new Intl.DateTimeFormat("es-AR", {
    timeZone: "America/Argentina/Buenos_Aires", day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit", hourCycle: "h23",
  }).format(new Date());

  // 1. Resumen
  const summary = addSheet(wb, "Resumen", "Reporte de Estadísticas Comerciales", filters, [48, 18, 14, 18], "portrait");
  addText(summary, `Generado el ${exportedAt}. En las tablas, «–» es cero y «s/d» es sin datos.`, MUTED);
  const valueColumns: Column[] = [{ label: "Indicador" }, { label: "Valor", format: "whole" }];
  addTable(summary, "Actividad del período", valueColumns, [
    ["Leads ingresados", total.leads],
    ["Contactados (con al menos un seguimiento)", total.attended],
    ...(total.in_portfolio === null ? [] : [["En Cartera de Protección", total.in_portfolio]]),
    ["Cierres del período", total.period_won],
    ["Conversión (ganados / ingresados)", { value: total.conversion, format: "percent" }],
    ["Tasa de cierre (ganados / cerrados)", { value: total.close_rate, format: "percent" }],
  ], {
    note: total.undated_won > 0
      ? `Hay ${total.undated_won} ganados sin fecha de cierre: no se cuentan en los cierres de ningún período.` : undefined,
  });
  addTable(summary, "Atención del período", valueColumns, [
    ["Consultas", total.conversations],
    ["Respondidas por una persona", total.answered],
    ["Esperan respuesta de una persona", total.conversations - total.answered],
    ["Primera respuesta (promedio)", duration(total.response_minutes)],
    ["Resueltas", total.resolved],
    ["Resolución (promedio)", duration(total.resolution_minutes)],
  ]);
  const shareColumns: Column[] = [{ label: "Estado" }, { label: "Leads", format: "whole" }, { label: "%" }];
  addTable(summary, "Estado de hoy de los leads ingresados en el período", shareColumns,
    ([["Activos", total.active], ["Ganados", total.won], ["Descartados", total.lost]] as const)
      .map(([label, value]) => [label, value, share(value, total.leads)]),
    { total: ["Total", total.leads, share(total.leads, total.leads)] });
  if (current) {
    addTable(summary, "Estado actual de la cartera (hoy)",
      [{ label: "Etapa" }, { label: "Leads", format: "whole" }, { label: "%" }, { label: "Con seguimiento", format: "whole" }],
      current.by_stage.map(stage => [stage.name, stage.count, share(stage.count, current.total_leads), stage.contacted]),
      {
        note: "Todos los leads, sin límite de fecha de ingreso.",
        total: ["Total", current.total_leads, share(current.total_leads, current.total_leads),
          current.by_stage.reduce((sum, stage) => sum + stage.contacted, 0)],
      });
  }

  // 2. Equipo
  const team = addSheet(wb, "Equipo", "Resultados por asesor", filters, [32, ...Array<number>(total.in_portfolio === null ? 8 : 9).fill(12)], "portrait");
  const advisorTable = (title: string, columns: MetricColumn[], note?: string) => addTable(
    team, title, [{ label: "Asesor" }, ...columns],
    advisors.map(advisor => [advisor.name, ...columns.map(column => column.value(advisor))]),
    { total: ["Total", ...columns.map(column => column.value(total))], note },
  );
  advisorTable("Leads y cierres", [
    { label: "Ingresados", value: row => row.leads },
    { label: "Contactados", value: row => row.attended },
    { label: "Activos", value: row => row.active },
    { label: "Ganados", value: row => row.won },
    { label: "Descartados", value: row => row.lost },
    ...(total.in_portfolio === null ? [] : [{ label: "En cartera", value: (row: CommercialMetrics) => row.in_portfolio }]),
    { label: "Conversión", format: "percent", value: row => row.conversion },
    { label: "Tasa de cierre", format: "percent", value: row => row.close_rate },
    { label: "Cierres del período", value: row => row.period_won },
  ], "Estado de hoy de los leads ingresados en el período. Los cierres se cuentan por su fecha, aunque el lead haya ingresado antes.");
  advisorTable("Atención", [
    { label: "Consultas", value: row => row.conversations },
    { label: "Respondidas", value: row => row.answered },
    { label: "Sin respuesta", value: row => row.conversations - row.answered },
    { label: "1.ª respuesta", format: "duration", value: row => row.response_minutes },
    { label: "Resueltas", value: row => row.resolved },
    { label: "Resolución", format: "duration", value: row => row.resolution_minutes },
  ], "Solo respuestas de personas. Los tiempos del total se ponderan por consultas.");
  if (current) {
    const counts = (row: Omit<typeof current, "by_stage" | "by_advisor">) => [row.active, row.active_contacted, row.won, row.lost, row.total_leads];
    addTable(team, "Cartera actual (hoy)",
      ["Asesor", "Activos hoy", "Con seguimiento", "Ganados", "Descartados", "Total histórico"].map(label => ({ label })),
      current.by_advisor.map(row => [row.name, ...counts(row)]),
      { total: ["Total", ...counts(current)], note: "Todos los leads, sin límite de fecha de ingreso." });
  }

  // 3. Evolución: same grouping as the chart, so a long history does not print one row per day.
  const { step, bins: leads } = groupStatisticsSeries(data.series, "leads");
  const { bins: closed } = groupStatisticsSeries(data.series, "period_won");
  const evolution = addSheet(wb, "Evolución", "Evolución del período", filters, [36, 22, 22], "portrait");
  addText(evolution, step === 30 ? "Agrupado cada 30 días." : step === 7 ? "Agrupado por semana." : "Detalle por día.", MUTED);
  addTable(evolution, null,
    [{ label: "Fecha" }, { label: "Leads ingresados" }, { label: "Cierres" }],
    leads.map((bin, index) => [
      bin.from === bin.to ? formatDay(bin.from) : `${formatDay(bin.from)} al ${formatDay(bin.to)}`, bin.value, closed[index].value,
    ]),
    { total: ["Total", ...[leads, closed].map(bins => bins.reduce((sum, bin) => sum + bin.value, 0))] });

  // 4. Planilla mensual
  if (table) {
    const { months } = table;
    const range = `Planilla mensual del ${formatDay(table.from)} al ${formatDay(table.to)}.${
      table.from > data.from ? " Muestra hasta 12 meses: lo anterior no está incluido en estos totales." : ""}`;
    // With few months the columns widen, so the filters above them have room.
    const monthWidth = Math.max(9, Math.round(56 / (months.length + 1)));
    const monthlySheet = (name: string, title: string) => {
      const sheet = addSheet(wb, name, title, filters, [32, ...months.map(() => monthWidth), monthWidth + 1], months.length > 4 ? "landscape" : "portrait");
      addText(sheet, range, MUTED);
      return sheet;
    };
    addMonthlyTable(monthlySheet("Operaciones por proyecto", "Operaciones por proyecto"), "Proyecto", months, table.operations_by_project);
    addMonthlyTable(monthlySheet("Operaciones por ejecutivo", "Operaciones por ejecutivo comercial"), "Ejecutivo", months, table.operations_by_advisor);
    addMonthlyTable(monthlySheet("Fichas por asesor", "Fichas cargadas por asesor"), "Asesor", months, table.new_leads_by_advisor, {
      activity: [{ name: "Entrevistas", values: table.interviews }, { name: "WhatsApp", values: table.whatsapp }],
      note: "Entrevistas y WhatsApp se informan aparte: no se suman al total de fichas.",
    });
    addMonthlyTable(monthlySheet("Fichas por proyecto", "Fichas cargadas por proyecto"), "Proyecto", months, table.new_leads_by_project, {
      note: table.new_leads_by_project.rows.some(row => row.id === "multiple")
        ? "«Varios proyectos» agrupa fichas vinculadas a más de un proyecto. Cada ficha se cuenta una sola vez." : undefined,
    });
    if (table.portfolio_available) {
      addMonthlyTable(monthlySheet("Cartera mensual", "Cartera por vendedor"), "Vendedor", months, table.portfolio_by_advisor, {
        note: "Clientes con protección vigente durante parte del mes. Un cliente protegido varios meses cuenta una vez en cada uno.",
      });
    }
  }

  wb.eachSheet(sheet => { limitRepeatedRows(sheet); fitOnePage(sheet); });
  return wb;
}

export async function exportStatisticsToExcel(data: CommercialStatistics, scope: StatisticsExportScope): Promise<string> {
  const wb = await buildStatisticsWorkbook(data, scope);
  const slug = scope.allTime ? "historico-completo" : `${data.from}-a-${data.to}`;
  const filename = `estadisticas-everprop-${slug}.xlsx`;
  const url = URL.createObjectURL(new Blob([await wb.xlsx.writeBuffer()], {
    type: "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
  }));
  const link = document.createElement("a");
  link.href = url;
  link.download = filename;
  link.click();
  // Revoking right away can cancel the download in some browsers.
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
  return filename;
}