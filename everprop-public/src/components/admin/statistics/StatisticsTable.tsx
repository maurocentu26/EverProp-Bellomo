import type { CommercialStatistics, CommercialStatisticsTable, CurrentPortfolioSnapshot, MonthlyStatisticsMatrix } from "@/lib/commercial-statistics-api";
import { StatisticsChartTables } from "./StatisticsChartTables";
import { formatNumber, panelClass } from "./StatisticsCharts";
import { StatisticsSpreadsheet } from "./StatisticsSpreadsheet";

const monthFormat = new Intl.DateTimeFormat("es-AR", { month: "short", year: "2-digit", timeZone: "UTC" });
const dateFormat = new Intl.DateTimeFormat("es-AR", { dateStyle: "short", timeZone: "UTC" });

const monthlyValue = (value: number | null) => value === null ? <abbr title="Sin datos medibles">s/d</abbr> : value;

function MonthlyTable({ title, dimension, months, matrix, activity, description }: {
  title: string;
  dimension: string;
  months: string[];
  matrix: MonthlyStatisticsMatrix;
  activity?: { name: string; values: (number | null)[] }[];
  description?: string;
}) {
  const monthlyCells = (values: (number | null)[], total: number | null) => [
    ...months.map((_, index) => monthlyValue(values[index] ?? null)), monthlyValue(total),
  ];
  const columns = [dimension, ...months.map(month => monthFormat.format(new Date(`${month}-01T12:00:00Z`))), "Total"];
  return <StatisticsSpreadsheet title={title} columns={columns} description={description}
    rows={matrix.rows.map(row => ({ key: row.id ?? row.name, label: row.name, values: monthlyCells(row.values, row.total) }))}
    footer={[
      { key: "total", label: "Total", values: monthlyCells(matrix.totals, matrix.total) },
      ...(activity ?? []).map(row => ({
        key: row.name, label: row.name,
        values: monthlyCells(row.values, row.values.some(value => value !== null)
          ? row.values.reduce<number>((sum, value) => sum + (value ?? 0), 0) : null),
      })),
    ]}
  />;
}

export function StatisticsTable({ data, periodText, advisor, onAdvisor }: {
  data: CommercialStatistics;
  periodText: string;
  advisor: string;
  onAdvisor: (id: string) => void;
}) {
  return <>
    <nav aria-label="Secciones de la vista Tabla" className="flex flex-wrap gap-x-6">
      <a className="stats-link" href="#planilla-mensual">Planilla mensual</a>
      <a className="stats-link" href="#detalle-graficos">Detalle de la vista de gráficos</a>
    </nav>
    <section aria-labelledby="planilla-mensual" className="stats-body">
      <h2 id="planilla-mensual" className="scroll-mt-24" tabIndex={-1}>Planilla mensual</h2>
      <MonthlyPlanilla table={data.table} current={data.current} advisor={advisor} onAdvisor={onAdvisor} />
    </section>
    <section aria-labelledby="detalle-graficos" className="stats-body">
      <h2 id="detalle-graficos" className="scroll-mt-24" tabIndex={-1}>Detalle de la vista de gráficos</h2>
      <StatisticsChartTables data={data} periodText={periodText} />
    </section>
  </>;
}

function MonthlyPlanilla({ table, current, advisor, onAdvisor }: {
  table: CommercialStatisticsTable | undefined;
  current: CurrentPortfolioSnapshot | undefined;
  advisor: string;
  onAdvisor: (id: string) => void;
}) {
  if (!table) return <p className={panelClass}>La planilla mensual todavía no está disponible.</p>;
  const { months } = table;
  return <>
    {current && <section className={panelClass}>
      <div className="stats-panel-head">
        <div><h3 className="text-lg font-bold">Cartera activa hoy</h3><p className="stats-muted">Leads activos, con cualquier fecha de ingreso.</p></div>
        <strong>{formatNumber(current.active)}</strong>
      </div>
      <div className="stats-bars">
        {current.by_advisor.filter(row => row.active > 0).map(row => {
          const id = row.id ?? "unassigned";
          return <button key={id} type="button" className="stats-bar-button" aria-pressed={advisor === id} onClick={() => onAdvisor(advisor === id ? "" : id)}>
            <span className="stats-bar-label"><span>{row.name}</span><strong>{formatNumber(row.active)}</strong></span>
          </button>;
        })}
      </div>
      {current.active === 0 && <p className="stats-muted">Sin leads activos para estos filtros.</p>}
    </section>}
    <p className="stats-muted">
      {dateFormat.format(new Date(`${table.from}T12:00:00Z`))} al {dateFormat.format(new Date(`${table.to}T12:00:00Z`))} · hasta 12 meses en zona horaria argentina
    </p>
    <MonthlyTable title="Operaciones por proyecto" dimension="Proyecto" months={months} matrix={table.operations_by_project} />
    <MonthlyTable title="Operaciones por ejecutivo comercial" dimension="Ejecutivo" months={months} matrix={table.operations_by_advisor} />
    <MonthlyTable title="Fichas cargadas por asesor" dimension="Asesor" months={months} matrix={table.new_leads_by_advisor}
      activity={[{ name: "Entrevistas", values: table.interviews }, { name: "WhatsApp", values: table.whatsapp }]} />
    <MonthlyTable title="Fichas cargadas por proyecto" dimension="Proyecto" months={months} matrix={table.new_leads_by_project}
      description={table.new_leads_by_project.rows.some(row => row.id === "multiple")
        ? "«Varios proyectos» agrupa fichas con vínculos vigentes en más de un proyecto visible. Cada ficha se cuenta una sola vez."
        : undefined} />
    {table.portfolio_available
      ? <MonthlyTable title="Cartera por vendedor" dimension="Vendedor" months={months} matrix={table.portfolio_by_advisor} />
      : <section className={panelClass}><h3 className="text-lg font-bold">Cartera por vendedor</h3><p className="stats-muted">El historial de protección todavía no está disponible.</p></section>}
    <details className={panelClass}>
      <summary className="cursor-pointer font-semibold">Cómo se calculan estas métricas</summary>
      <div className="mt-4 space-y-3">
        <p>Las operaciones son cierres ganados con fecha registrada. Se atribuyen al titular de cartera al cierre si hay registro y al asesor asignado en los demás casos. Con el filtro de proyectos, las operaciones vinculadas a una unidad convertida cuentan en el proyecto del cierre cuando está seleccionado.</p>
        <p>Las fichas se cuentan por fecha de alta. Las entrevistas son visitas agendadas según su fecha y asesor, excluidas las canceladas. WhatsApp cuenta altas de ese canal.</p>
        <p>La cartera mensual cuenta clientes con protección vigente durante parte del mes. Si cambia el titular, se atribuyen al último titular con protección en ese mes. Los períodos anteriores sin registros disponibles no se pueden reconstruir.</p>
        <p>«–» representa cero. «s/d» señala meses sin datos medibles.</p>
      </div>
    </details>
  </>;
}
