import { useId } from "react";
import type { CommercialStatisticsTable, CurrentPortfolioSnapshot, MonthlyStatisticsMatrix } from "@/lib/commercial-statistics-api";
import { formatNumber, panelClass } from "./StatisticsCharts";

const monthFormat = new Intl.DateTimeFormat("es-AR", { month: "short", year: "2-digit", timeZone: "UTC" });
const dateFormat = new Intl.DateTimeFormat("es-AR", { dateStyle: "short", timeZone: "UTC" });

function cell(value: number | null) {
  if (value === null) return <abbr title="Sin datos medibles">s/d</abbr>;
  if (value === 0) return <><span aria-hidden="true">–</span><span className="sr-only">0</span></>;
  return formatNumber(value);
}

function MonthlyTable({ title, dimension, months, matrix, activity, description }: {
  title: string;
  dimension: string;
  months: string[];
  matrix: MonthlyStatisticsMatrix;
  activity?: { name: string; values: (number | null)[] }[];
  description?: string;
}) {
  const titleId = useId();
  return <section className={panelClass}>
    <div className="stats-panel-head">
      <div><h2 id={titleId}>{title}</h2>{description && <p className="stats-muted">{description}</p>}</div>
    </div>
    {!matrix.rows.length && <p className="stats-muted mb-3">Sin registros para estos filtros.</p>}
    <div className="stats-spreadsheet" role="region" aria-labelledby={titleId} tabIndex={0}>
      <table aria-labelledby={titleId}>
        <thead>
          <tr>
            <th scope="col">{dimension}</th>
            {months.map(month => <th scope="col" key={month}>{monthFormat.format(new Date(`${month}-01T12:00:00Z`))}</th>)}
            <th scope="col">Total</th>
          </tr>
        </thead>
        <tbody>
          {matrix.rows.map(row => <tr key={row.id ?? row.name}>
            <th scope="row">{row.name}</th>
            {months.map((month, index) => <td key={month}>{cell(row.values[index] ?? null)}</td>)}
            <td>{cell(row.total)}</td>
          </tr>)}
        </tbody>
        <tfoot>
          <tr>
            <th scope="row">Total</th>
            {months.map((month, index) => <td key={month}>{cell(matrix.totals[index] ?? null)}</td>)}
            <td>{cell(matrix.total)}</td>
          </tr>
          {activity?.map(row => <tr key={row.name}>
            <th scope="row">{row.name}</th>
            {months.map((month, index) => <td key={month}>{cell(row.values[index] ?? null)}</td>)}
            <td>{cell(row.values.some(value => value !== null)
              ? row.values.reduce<number>((sum, value) => sum + (value ?? 0), 0) : null)}</td>
          </tr>)}
        </tfoot>
      </table>
    </div>
  </section>;
}

export function StatisticsTable({ table, current, advisor, onAdvisor }: {
  table: CommercialStatisticsTable | undefined;
  current: CurrentPortfolioSnapshot | undefined;
  advisor: string;
  onAdvisor: (id: string) => void;
}) {
  if (!table) return <p className={panelClass}>La vista Tabla todavía no está disponible.</p>;
  const { months } = table;
  return <>
    {current && <section className={panelClass}>
      <div className="stats-panel-head">
        <div><h2>Cartera activa hoy</h2><p className="stats-muted">Leads activos, con cualquier fecha de ingreso.</p></div>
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
        ? "«Varios proyectos» agrupa fichas con interés activo en más de un proyecto. Cada ficha se cuenta una sola vez."
        : undefined} />
    {table.portfolio_available
      ? <MonthlyTable title="Cartera por vendedor" dimension="Vendedor" months={months} matrix={table.portfolio_by_advisor} />
      : <section className={panelClass}><h2>Cartera por vendedor</h2><p className="stats-muted">El historial de protección todavía no está disponible.</p></section>}
    <details className={panelClass}>
      <summary className="cursor-pointer font-semibold">Cómo se calculan estas métricas</summary>
      <div className="mt-4 space-y-3">
        <p>Las operaciones son cierres ganados con fecha registrada. Se atribuyen al titular de cartera al cierre si hay registro y al asesor asignado en los demás casos.</p>
        <p>Las fichas se cuentan por fecha de alta. Las entrevistas son visitas agendadas según su fecha y asesor, excluidas las canceladas. WhatsApp cuenta altas de ese canal.</p>
        <p>La cartera mensual cuenta clientes con protección vigente durante parte del mes. Si cambia el titular, se atribuyen al último titular con protección en ese mes. Los períodos anteriores sin registros disponibles no se pueden reconstruir.</p>
        <p>«–» representa cero. «s/d» señala meses sin datos medibles.</p>
      </div>
    </details>
  </>;
}
