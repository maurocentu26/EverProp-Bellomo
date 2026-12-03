"use client";

import Link from "next/link";
import { isMockDataMode } from "@/lib/data-mode";
import { useEffect, useState } from "react";
import { ArrowRight, BarChart3, X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { useCurrentSession } from "@/hooks/use-current-session";
import { loadCommercialStatistics, type CommercialStatistics } from "@/lib/commercial-statistics-api";
import { AdvisorChart, EvolutionChart, countLabel, formatNumber, formatPercent, panelClass } from "@/components/admin/statistics/StatisticsCharts";

type Filters = { from: string; to: string; advisor: string; projectId: string; stage: string; allTime: boolean };
type View = "Resumen" | "Equipo";
type Period = "today" | "week" | "month" | "quarter" | "all" | "custom";
function today() {
  return new Intl.DateTimeFormat("en-CA", { timeZone: "America/Argentina/Buenos_Aires", year: "numeric", month: "2-digit", day: "2-digit" }).format(new Date());
}
function dates(period: "today" | "week" | "month" | "quarter") {
  const to = today();
  const start = new Date(`${to}T12:00:00Z`);
  start.setUTCDate(start.getUTCDate() - (period === "week" ? 6 : period === "quarter" ? 89 : 0));
  return { from: period === "month" ? `${to.slice(0, 7)}-01` : start.toISOString().slice(0, 10), to };
}
function initialFilters(): Filters { return { ...dates("month"), advisor: "", projectId: "", stage: "", allTime: false }; }

export default function CommercialStatisticsPage() {
  const { user, isReady, isAdvisor } = useCurrentSession();
  const allowed = isMockDataMode || (!!user && user.source === "api" && ["TENANT_ADMIN", "SALES_MANAGER"].includes(user.apiRole || ""));
  const [view, setView] = useState<View>("Resumen");
  const [period, setPeriod] = useState<Period>("month");
  const [draft, setDraft] = useState(initialFilters);
  const [filters, setFilters] = useState(initialFilters);
  const [data, setData] = useState<CommercialStatistics | null>(null);
  const [appliedAdvisor, setAppliedAdvisor] = useState("");
  const [appliedProject, setAppliedProject] = useState("");
  const [appliedStage, setAppliedStage] = useState("");
  const [appliedAllTime, setAppliedAllTime] = useState(false);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  useEffect(() => {
    if (!allowed) return;
    const controller = new AbortController();
    const request = isMockDataMode
      ? import("@/data/statistics-sample").then(({ loadSampleCommercialStatistics }) => loadSampleCommercialStatistics(filters))
      : loadCommercialStatistics(filters, controller.signal);
    void request.then(result => {
      if (!controller.signal.aborted) {
        setData(result.data);
        setAppliedAdvisor(filters.advisor);
        setAppliedProject(filters.projectId);
        setAppliedStage(filters.stage);
        setAppliedAllTime(filters.allTime);
        setError("");
        setLoading(false);
      }
    }).catch(reason => {
      if (!controller.signal.aborted) { setError(reason instanceof Error ? reason.message : "No se pudieron cargar las estadísticas."); setLoading(false); }
    });
    return () => controller.abort();
  }, [allowed, filters]);
  function apply(next: Filters) { setDraft(next); setLoading(true); setError(""); setFilters(next); }
  function choosePeriod(next: Period) {
    setPeriod(next);
    if (next === "all") apply({ ...filters, allTime: true });
    else if (next !== "custom") apply({ ...filters, ...dates(next), allTime: false });
  }
  function selectRange(from: string, to: string) { setPeriod("custom"); apply({ ...filters, from, to, allTime: false }); }
  if (!isReady || !user) return <p role="status">Cargando sesión…</p>;
  if (!allowed) return <p role="alert" className={panelClass}>Estadísticas está disponible para gerentes y administradores.</p>;
  const total = data?.total;
  const current = data?.current;
  const periodText = data ? `del ${new Intl.DateTimeFormat("es-AR", { timeZone: "UTC" }).format(new Date(`${data.from}T12:00:00Z`))} al ${new Intl.DateTimeFormat("es-AR", { timeZone: "UTC" }).format(new Date(`${data.to}T12:00:00Z`))}` : "en el período seleccionado";
  const advisorName = data?.advisor_options.find(a => a.id === appliedAdvisor)?.name || "Todo el equipo";
  const projectName = data?.project_options?.find(p => p.id === appliedProject)?.name || "Todos los proyectos";
  const stageName = data?.stage_options?.find(s => s.code === appliedStage)?.name || "";
  const periods: [Period, string][] = [["today", "Hoy"], ["week", "7 días"], ["month", "Este mes"], ["quarter", "90 días"], ["all", "Todo"], ["custom", "Personalizado"]];
  return <div className="inventory-view stats-view mx-auto max-w-7xl pb-8">
    {!isAdvisor && <Link href="/admin" className="stats-mobile-back">‹ Atrás</Link>}
    <header className="stats-head">
      <div><h1>Estadísticas</h1><p>Cómo vende el equipo</p></div>
      <div className="stats-controls">
        <div className="stats-pills" role="group" aria-label="Período">{periods.map(([value, label]) => <button key={value} type="button" aria-pressed={period === value} onClick={() => choosePeriod(value)}>{label}</button>)}</div>
        <label className="stats-advisor"><span>Asesor</span><select value={period === "custom" ? draft.advisor : filters.advisor} onChange={e => period === "custom" ? setDraft({ ...draft, advisor: e.target.value }) : apply({ ...filters, advisor: e.target.value })}><option value="">Todo el equipo</option>{data?.advisor_options.map(advisor => <option key={advisor.id} value={advisor.id}>{advisor.name}</option>)}</select></label>
        <label className="stats-advisor"><span>Proyecto</span><select value={period === "custom" ? draft.projectId : filters.projectId} onChange={e => period === "custom" ? setDraft({ ...draft, projectId: e.target.value }) : apply({ ...filters, projectId: e.target.value })}><option value="">Todos los proyectos</option>{data?.project_options?.map(project => <option key={project.id} value={project.id}>{project.name}</option>)}</select></label>
        <label className="stats-advisor"><span>Etapa</span><select value={period === "custom" ? draft.stage : filters.stage} onChange={e => period === "custom" ? setDraft({ ...draft, stage: e.target.value }) : apply({ ...filters, stage: e.target.value })}><option value="">Todas las etapas</option>{data?.stage_options?.map(stage => <option key={stage.code} value={stage.code}>{stage.name}</option>)}</select></label>
      </div>
    </header>
    {period === "custom" && <form className="stats-panel stats-custom" onSubmit={e => { e.preventDefault(); apply({ ...draft, allTime: false }); }}>
      <label>Desde<input type="date" value={draft.from} required onChange={e => setDraft({ ...draft, from: e.target.value })} /></label>
      <label>Hasta<input type="date" value={draft.to} min={draft.from} required onChange={e => setDraft({ ...draft, to: e.target.value })} /></label>
      <Button type="submit" disabled={loading}>Ver este período</Button>
    </form>}
    <div className="stats-subbar">
      <nav aria-label="Vistas de estadísticas" className="stats-pills">{(["Resumen", "Equipo"] as const).map(item => <button key={item} type="button" aria-pressed={view === item} onClick={() => setView(item)}>{item}</button>)}</nav>
      {data && <p aria-live="polite">{appliedAllTime ? `Todo el historial (${periodText})` : periodText[0].toUpperCase() + periodText.slice(1)} · {advisorName} · {projectName}{stageName ? ` · ${stageName}` : ""}</p>}
      {(period !== "month" || filters.advisor || filters.projectId || filters.stage) && <button type="button" className="stats-link" onClick={() => { setPeriod("month"); apply(initialFilters()); }}><X aria-hidden="true" size={18} />Restablecer filtros</button>}
    </div>
    {loading && <p role="status" className="stats-muted">Consultando métricas…</p>}
    {error && <div role="alert" className="stats-panel"><p>{error}</p><Button variant="outline" className="mt-3" onClick={() => apply({ ...filters })}>Reintentar</Button></div>}
    {!data && loading && <div className="h-64 animate-pulse rounded-3xl bg-muted" aria-hidden="true" />}
    {data && total && !error && <div aria-busy={loading} className={`stats-body ${loading ? "pointer-events-none opacity-50" : ""}`}>
      <div className="stats-kpis">
        {([
          ["Leads ingresados", formatNumber(total.leads), `${countLabel(total.leads, "lead nuevo", "leads nuevos")} ${periodText}`],
          ["Cierres del período", formatNumber(total.period_won), `${countLabel(total.period_won, "cierre ganado", "cierres ganados")} con fecha registrada · conversión ${formatPercent(total.conversion)}`],
          ["Contactados", formatNumber(total.attended), `${countLabel(total.attended, "lead atendido", "leads atendidos")} con seguimiento comercial`],
          ["Tasa de cierre", formatPercent(total.close_rate), `${formatNumber(total.won)} ganados sobre ${formatNumber(total.won + total.lost)} cerrados`],
        ] as [string, string, string][]).map(([label, value, detail], index) => <section key={label} className={`stats-kpi ${index === 0 ? "stats-kpi-focus" : ""}`}>
          <h2>{label}</h2><p className="stats-number">{value}</p><p>{detail}</p>
          {index === 0 && view === "Resumen" && <button type="button" className="stats-focus-action" onClick={() => setView("Equipo")}>Ver por asesor<ArrowRight aria-hidden="true" size={18} /></button>}
        </section>)}
      </div>
      {view === "Resumen" && <>
        <div className="stats-charts">
          <EvolutionChart series={data.series} onRange={selectRange} />
          <section className={panelClass}>
            <div className="stats-panel-head"><div><h2>Estado de la cartera</h2><p className="stats-muted">Leads del período, por estado de hoy</p></div></div>
            <div className="stats-bars">{([["Activos", total.active, "stats-tone-sky"], ["Ganados", total.won, "stats-tone-mint"], ["Descartados", total.lost, "stats-tone-gray"]] as const).map(([label, value, tone]) => <div key={label}><div className="stats-bar-label"><span>{label}</span><strong>{formatNumber(value)}</strong></div><div className="stats-track" aria-hidden="true"><div className={tone} style={{ width: `${total.leads ? 100 * value / total.leads : 0}%` }} /></div></div>)}</div>
            <p className="stats-muted">Suman {countLabel(total.leads, "lead", "leads")}.</p>
          </section>
        </div>
        {current && <section className={panelClass}>
          <div className="stats-panel-head">
            <div>
              <h2>Estado actual de la cartera (hoy)</h2>
              <p className="stats-muted">Leads actuales sin límite de fecha de ingreso · filtrados por proyecto, asesor y etapa</p>
            </div>
          </div>
          <dl className="stats-text-values">
            <div><dt>Activos hoy</dt><dd>{formatNumber(current.active)}</dd></div>
            <div><dt>En seguimiento activo</dt><dd>{formatNumber(current.active_contacted)}</dd></div>
            <div><dt>Ganados (histórico)</dt><dd>{formatNumber(current.won)}</dd></div>
            <div><dt>Descartados (histórico)</dt><dd>{formatNumber(current.lost)}</dd></div>
            <div><dt>Total histórico</dt><dd>{formatNumber(current.total_leads)}</dd></div>
          </dl>
          <div className="stats-bars">
            {current.by_stage.map(stage => <button
              key={stage.code}
              type="button"
              className="stats-bar-button"
              aria-pressed={appliedStage === stage.code}
              onClick={() => apply({ ...filters, stage: appliedStage === stage.code ? "" : stage.code })}
            >
              <span className="stats-bar-label">
                <span>{stage.name} ({formatNumber(stage.contacted)} con seguimiento)</span>
                <strong>{formatNumber(stage.count)}</strong>
              </span>
              <span className="stats-track" aria-hidden="true">
                <span className="stats-fill" style={{ width: `${current.total_leads ? 100 * stage.count / current.total_leads : 0}%` }} />
              </span>
            </button>)}
          </div>
        </section>}
        <section className={`${panelClass} stats-compare`}>
          <div className="stats-panel-head"><div><h2>Comparar asesores</h2><p className="stats-muted">Tocá un nombre para ver solo sus números</p></div><Button variant="outline" onClick={() => setView("Equipo")}>Ver ranking<ArrowRight aria-hidden="true" className="size-4" /></Button></div>
          <div className="stats-table"><table><thead><tr>{["Asesor", "Leads", "Contactados", "Activos", "Cierres"].map(label => <th scope="col" key={label}>{label}</th>)}</tr></thead><tbody>{data.advisors.map(row => <tr key={row.id || "unassigned"}><th scope="row">{row.id ? <button type="button" className="stats-link" onClick={() => apply({ ...filters, advisor: row.id as string })}>{row.name}</button> : row.name}</th><td data-label="Leads">{formatNumber(row.leads)}</td><td data-label="Contactados">{formatNumber(row.attended)}</td><td data-label="Activos">{formatNumber(row.active)}</td><td data-label="Cierres"><strong>{formatNumber(row.period_won)}</strong></td></tr>)}</tbody></table></div>
          {!data.advisors.length && <p className="stats-muted"><BarChart3 aria-hidden="true" className="inline size-5" /> Sin actividad para estos filtros.</p>}
        </section>
      </>}
      {view === "Equipo" && <>
        <AdvisorChart advisors={data.advisors} onAdvisor={id => apply({ ...filters, advisor: id })} />
        <section className={`${panelClass} stats-compare`}>
          <div className="stats-panel-head"><div><h2>Detalle de cartera</h2><p className="stats-muted">Estado de hoy de los leads ingresados en el período</p></div></div>
          <div className="stats-table"><table><caption className="sr-only">{view}, {data.from} al {data.to}</caption><thead><tr>{["Asesor", "Ingresados", "Contactados", "Activos", "Ganados", "Descartados", "Conversión"].map(label => <th scope="col" key={label}>{label}</th>)}</tr></thead><tbody>{data.advisors.map(row => <tr key={row.id || "unassigned"}><th scope="row">{row.name}</th>{[row.leads, row.attended, row.active, row.won, row.lost, formatPercent(row.conversion)].map((value, index) => <td key={index} data-label={["Ingresados", "Contactados", "Activos", "Ganados", "Descartados", "Conversión"][index]}>{typeof value === "number" ? formatNumber(value) : value}</td>)}</tr>)}</tbody></table></div>
          {!data.advisors.length && <p className="stats-muted"><BarChart3 aria-hidden="true" className="inline size-5" /> Sin actividad para estos filtros.</p>}
        </section>
        {current && <section className={`${panelClass} stats-compare`}>
          <div className="stats-panel-head"><div><h2>Cartera actual por asesor (hoy)</h2><p className="stats-muted">Stock vigente sin límite de fecha de ingreso, según filtros de proyecto, asesor y etapa</p></div></div>
          <div className="stats-table"><table><thead><tr>{["Asesor", "Activos hoy", "Con seguimiento", "Ganados", "Descartados", "Total histórico"].map(label => <th scope="col" key={label}>{label}</th>)}</tr></thead><tbody>{current.by_advisor.map(row => <tr key={row.id || "unassigned"}><th scope="row">{row.id ? <button type="button" className="stats-link" onClick={() => apply({ ...filters, advisor: row.id as string })}>{row.name}</button> : row.name}</th><td data-label="Activos hoy"><strong>{formatNumber(row.active)}</strong></td><td data-label="Con seguimiento">{formatNumber(row.active_contacted)}</td><td data-label="Ganados">{formatNumber(row.won)}</td><td data-label="Descartados">{formatNumber(row.lost)}</td><td data-label="Total histórico">{formatNumber(row.total_leads)}</td></tr>)}</tbody></table></div>
          {!current.by_advisor.length && <p className="stats-muted"><BarChart3 aria-hidden="true" className="inline size-5" /> Sin leads actuales para estos filtros.</p>}
        </section>}
      </>}
      <section className={panelClass}><h2>Métricas adicionales</h2><dl className="stats-text-values"><div><dt>Reservas del período</dt><dd>Sin datos</dd></div><div><dt>Montos y moneda de operaciones</dt><dd>Sin datos</dd></div><div><dt>Comparación con el período anterior</dt><dd>Sin datos</dd></div></dl></section>
      {total.undated_won > 0 && <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">{countLabel(total.undated_won, "ganado sin fecha", "ganados sin fecha")} de cierre en la cartera seleccionada. No se atribuyen a un período.</p>}
        <details className={panelClass}><summary className="cursor-pointer text-sm font-semibold focus-visible:outline-2 focus-visible:outline-blue-600">Cómo se calculan estas métricas</summary><div className="mt-4 space-y-3 text-sm leading-relaxed text-muted-foreground">
          <p>Ventas representa leads ganados (WON), no contratos ni facturación. Cierres del período usa su fecha de cierre registrada y el estado actual; si se reabre un lead deja de contar. No se reconstruyen cierres antiguos sin fecha.</p>
          <p>La cohorte incluye leads creados entre las fechas elegidas (o todo el historial al seleccionar «Todo»). Conversión = ganados / ingresados. Tasa de cierre = ganados / (ganados + descartados). Activos + ganados + descartados = ingresados. Contactados exige al menos un seguimiento comercial, excluyendo notas.</p>
          <p>«Estado actual de la cartera (hoy)» muestra todos los leads vigentes de la empresa sin límite de fecha de ingreso, filtrados por proyecto, asesor y etapa. El filtro de proyecto toma los leads vinculados a propiedades/lotes de ese proyecto.</p>
          <p>La atribución corresponde al responsable asignado actualmente. Una reasignación modifica la comparativa; no representa el autor histórico de la venta. Se excluyen leads eliminados.</p>
        </div></details>
    </div>}
  </div>;
}
