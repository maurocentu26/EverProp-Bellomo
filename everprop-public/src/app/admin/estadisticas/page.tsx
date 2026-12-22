"use client";

import Link from "next/link";
import { Tabs } from "@base-ui/react/tabs";
import { isMockDataMode } from "@/lib/data-mode";
import { Suspense, useEffect, useRef, useState } from "react";
import { useSearchParams } from "next/navigation";
import { ArrowRight, BarChart3, FileSpreadsheet, X } from "lucide-react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { useCurrentSession } from "@/hooks/use-current-session";
import {
  loadCommercialStatistics, readStatisticsProjects, writeStatisticsProjects,
  type CommercialStatistics, type StatisticsProjectSelection,
} from "@/lib/commercial-statistics-api";
import { describeExportScope, exportStatisticsToExcel } from "@/lib/statistics-excel-export";
import { StatisticsProjectFilter, StatisticsProjectChips, statisticsProjectLabel } from "@/components/admin/statistics/StatisticsProjectFilter";
import {
  AdvisorChart, EvolutionChart, additionalMetrics, attentionColumns, comparisonColumns, countLabel, currentPortfolioColumns,
  durationStatus, durationTone, formatNumber, panelClass, periodPortfolioStates, portfolioColumns, statisticsIndicators,
} from "@/components/admin/statistics/StatisticsCharts";
import { StatisticsTable } from "@/components/admin/statistics/StatisticsTable";

type Filters = { from: string; to: string; advisor: string; stage: string; allTime: boolean } & StatisticsProjectSelection;
const chartViews = ["Resumen", "Equipo", "Atención"] as const;
const views = [...chartViews, "Tabla"] as const;
type View = typeof views[number];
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
function initialFilters(): Filters { return { ...dates("month"), advisor: "", projectIds: [], withoutProject: false, stage: "", allTime: false }; }

export default function CommercialStatisticsPage() {
  return <Suspense fallback={<p role="status">Cargando estadísticas…</p>}><CommercialStatisticsPanel /></Suspense>;
}

function CommercialStatisticsPanel() {
  const searchParams = useSearchParams();
  const { user, isReady, isAdvisor } = useCurrentSession();
  const allowed = isMockDataMode || (!!user && user.source === "api" && ["TENANT_ADMIN", "SALES_MANAGER"].includes(user.apiRole || ""));
  const [view, setView] = useState<View>("Resumen");
  const [period, setPeriod] = useState<Period>("month");
  const [filters, setFilters] = useState(() => ({
    ...initialFilters(),
    ...(searchParams ? readStatisticsProjects(searchParams) : {}),
  }));
  const [draft, setDraft] = useState(filters);
  const [data, setData] = useState<CommercialStatistics | null>(null);
  const [appliedAdvisor, setAppliedAdvisor] = useState("");
  const [appliedProjects, setAppliedProjects] = useState<StatisticsProjectSelection>({ projectIds: [], withoutProject: false });
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [appliedStage, setAppliedStage] = useState("");
  const [appliedAllTime, setAppliedAllTime] = useState(false);
  const [exportDialogOpen, setExportDialogOpen] = useState(false);
  const [exporting, setExporting] = useState(false);
  const pendingRequest = useRef<AbortController | null>(null);
  const includeTable = view === "Tabla";
  useEffect(() => {
    if (!allowed) return;
    const controller = new AbortController();
    pendingRequest.current = controller;
    const request = isMockDataMode
      ? import("@/data/statistics-sample").then(({ loadSampleCommercialStatistics }) => loadSampleCommercialStatistics(filters))
      : loadCommercialStatistics({ ...filters, includeTable }, controller.signal);
    void request.then(result => {
      if (!controller.signal.aborted) {
        setData(result.data);
        setAppliedAdvisor(filters.advisor);
        setAppliedProjects({ projectIds: filters.projectIds, withoutProject: filters.withoutProject });
        setAppliedStage(filters.stage);
        setAppliedAllTime(filters.allTime);
        setError("");
        setLoading(false);
      }
    }).catch(reason => {
      if (!controller.signal.aborted) { setError(reason instanceof Error ? reason.message : "No se pudieron cargar las estadísticas."); setLoading(false); }
    });
    return () => controller.abort();
  }, [allowed, filters, includeTable]);
  function apply(next: Filters, nextDraft = next) {
    pendingRequest.current?.abort();
    const url = new URL(window.location.href);
    writeStatisticsProjects(url.searchParams, next);
    if (url.href !== window.location.href) window.history.replaceState(null, "", url);
    setDraft(nextDraft);
    setLoading(true);
    setError("");
    setFilters(next);
  }
  function selectProjects(projects: StatisticsProjectSelection) {
    apply({ ...filters, ...projects }, { ...draft, ...projects });
  }
  function choosePeriod(next: Period) {
    setPeriod(next);
    if (next === "all") apply({ ...filters, allTime: true });
    else if (next !== "custom") apply({ ...filters, ...dates(next), allTime: false });
  }
  function selectRange(from: string, to: string) { setPeriod("custom"); apply({ ...filters, from, to, allTime: false }); }
  function chooseView(value: unknown) {
    const next = views.find(item => item === value);
    if (!next) return;
    if ((next === "Tabla") !== includeTable) {
      pendingRequest.current?.abort();
      setLoading(true);
      setError("");
    }
    setView(next);
  }
  if (!isReady || !user) return <p role="status">Cargando sesión…</p>;
  if (!allowed) return <p role="alert" className={panelClass}>Estadísticas está disponible para gerentes y administradores.</p>;
  const total = data?.total;
  const current = data?.current;
  const periodText = data ? `del ${new Intl.DateTimeFormat("es-AR", { timeZone: "UTC" }).format(new Date(`${data.from}T12:00:00Z`))} al ${new Intl.DateTimeFormat("es-AR", { timeZone: "UTC" }).format(new Date(`${data.to}T12:00:00Z`))}` : "en el período seleccionado";
  const advisorName = appliedAdvisor === "unassigned" ? "Sin asignar"
    : data?.advisor_options.find(a => a.id === appliedAdvisor)?.name || "Todo el equipo";
  const projectOptions = data?.project_options ?? [];
  const projectName = statisticsProjectLabel(appliedProjects, projectOptions);
  const stageName = data?.stage_options?.find(s => s.code === appliedStage)?.name || "";
  const periods: [Period, string][] = [["today", "Hoy"], ["week", "7 días"], ["month", "Este mes"], ["quarter", "90 días"], ["all", "Todo"], ["custom", "Personalizado"]];
  const detailColumns = view === "Equipo" ? portfolioColumns : attentionColumns;
  const exportScope = {
    allTime: appliedAllTime,
    periodLabel: periodText,
    advisorName,
    projectName: statisticsProjectLabel(appliedProjects, projectOptions, true),
    stageName,
    hasAdvisorFilter: Boolean(appliedAdvisor),
    hasProjectFilter: appliedProjects.projectIds.length > 0 || appliedProjects.withoutProject,
    hasStageFilter: Boolean(appliedStage),
  };
  const exportSummary = describeExportScope(exportScope);

  async function handleConfirmExport() {
    if (!data || exporting) return;
    setExporting(true);
    try {
      let exportData = data;
      if (!exportData.table) {
        const controller = new AbortController();
        const result = isMockDataMode
          ? await import("@/data/statistics-sample").then(({ loadSampleCommercialStatistics }) => loadSampleCommercialStatistics(filters))
          : await loadCommercialStatistics({ ...filters, includeTable: true }, controller.signal);
        exportData = result.data;
      }
      const filename = await exportStatisticsToExcel(exportData, exportScope);
      setExportDialogOpen(false);
      toast.success(`Excel generado: ${filename}`);
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "No se pudo generar el archivo Excel.");
    } finally {
      setExporting(false);
    }
  }
  return <Tabs.Root className="inventory-view stats-view mx-auto max-w-7xl pb-8" value={view} onValueChange={chooseView}>
    {!isAdvisor && <Link href="/admin" className="stats-mobile-back">‹ Atrás</Link>}
    <header className="stats-head">
      <div><h1>Estadísticas</h1><p>Cómo vende y cómo atiende el equipo</p></div>
      <div className="stats-controls">
        <div className="stats-pills" role="group" aria-label="Período">{periods.map(([value, label]) => <button key={value} type="button" aria-pressed={period === value} onClick={() => choosePeriod(value)}>{label}</button>)}</div>
        <label className="stats-advisor"><span>Asesor</span><select value={period === "custom" ? draft.advisor : filters.advisor} onChange={e => period === "custom" ? setDraft({ ...draft, advisor: e.target.value }) : apply({ ...filters, advisor: e.target.value })}><option value="">Todo el equipo</option><option value="unassigned">Sin asignar</option>{data?.advisor_options.map(advisor => <option key={advisor.id} value={advisor.id}>{advisor.name}</option>)}</select></label>
        <StatisticsProjectFilter options={projectOptions} selection={filters} onChange={selectProjects} />
        <label className="stats-advisor"><span>Etapa</span><select value={period === "custom" ? draft.stage : filters.stage} onChange={e => period === "custom" ? setDraft({ ...draft, stage: e.target.value }) : apply({ ...filters, stage: e.target.value })}><option value="">Todas las etapas</option>{data?.stage_options?.map(stage => <option key={stage.code} value={stage.code}>{stage.name}</option>)}</select></label>
      </div>
    </header>
    <StatisticsProjectChips options={projectOptions} selection={filters} onChange={selectProjects} />
    {period === "custom" && <form className="stats-panel stats-custom" onSubmit={e => { e.preventDefault(); apply({ ...draft, allTime: false }); }}>
      <label>Desde<input type="date" value={draft.from} required onChange={e => setDraft({ ...draft, from: e.target.value })} /></label>
      <label>Hasta<input type="date" value={draft.to} min={draft.from} required onChange={e => setDraft({ ...draft, to: e.target.value })} /></label>
      <Button type="submit" disabled={loading}>Ver este período</Button>
    </form>}
    <div className="stats-subbar">
      <Tabs.List aria-label="Vistas de estadísticas" className="stats-pills stats-views">
        {views.map(item => <Tabs.Tab key={item} value={item}>{item}</Tabs.Tab>)}
      </Tabs.List>
      {data && !loading && !error && <p aria-live="polite">{appliedAllTime ? `Todo el historial (${periodText})` : periodText[0].toUpperCase() + periodText.slice(1)} · {advisorName} · {projectName}{stageName ? ` · ${stageName}` : ""}</p>}
      <div className="ml-auto flex flex-wrap items-center gap-2">
        {(period !== "month" || filters.advisor || filters.projectIds.length > 0 || filters.withoutProject || filters.stage) && <button type="button" className="stats-link" onClick={() => { setPeriod("month"); apply(initialFilters()); }}><X aria-hidden="true" size={18} />Restablecer filtros</button>}
        <Button
          type="button"
          variant="outline"
          disabled={loading || !data || exporting}
          onClick={() => setExportDialogOpen(true)}
          className="min-h-11 gap-2 rounded-xl font-semibold"
        >
          <FileSpreadsheet className="size-4" aria-hidden="true" />
          <span>Exportar Excel</span>
        </Button>
      </div>
    </div>

    <Dialog open={exportDialogOpen} onOpenChange={(open) => !exporting && setExportDialogOpen(open)}>
      <DialogContent className="admin-workspace sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Exportar estadísticas a Excel</DialogTitle>
          <DialogDescription>{exportSummary.headline}</DialogDescription>
        </DialogHeader>
        {exportSummary.hasFilters ? (
          <dl className="grid gap-2 rounded-xl border border-border bg-muted/50 p-3.5 text-sm">
            {exportSummary.activeFilters.map((item) => (
              <div key={item.label} className="flex items-baseline justify-between gap-3">
                <dt className="font-semibold text-muted-foreground">{item.label}</dt>
                <dd className="text-right font-medium text-foreground">{item.value}</dd>
              </div>
            ))}
          </dl>
        ) : (
          <div role="alert" className="rounded-xl border border-amber-300 bg-amber-50 p-3.5 text-sm font-medium text-amber-950 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
            {exportSummary.warning}
          </div>
        )}
        <p className="text-xs text-muted-foreground">
          Incluye Resumen, Equipo, Evolución y Planilla mensual, con formato listo para imprimir en hoja A4.
        </p>
        <DialogFooter className="gap-2">
          <Button type="button" variant="outline" disabled={exporting} onClick={() => setExportDialogOpen(false)} className="min-h-11">
            Cancelar
          </Button>
          <Button type="button" disabled={exporting} onClick={() => void handleConfirmExport()} className="min-h-11 gap-2 bg-blue-600 text-white hover:bg-blue-700">
            <FileSpreadsheet className="size-4" aria-hidden="true" />
            {exporting ? "Generando Excel…" : "Confirmar y exportar"}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    {loading && <p role="status" className="stats-muted">Consultando métricas…</p>}
    {error && <div role="alert" className="stats-panel"><p>{error}</p><Button variant="outline" className="mt-3" onClick={() => apply({ ...filters }, draft)}>Reintentar</Button></div>}
    {loading && <div className="h-64 animate-pulse rounded-3xl bg-muted" aria-hidden="true" />}
    {chartViews.map(item => <Tabs.Panel key={item} value={item}>
    {view === item && data && total && !error && <div hidden={loading} className={loading ? "hidden" : "stats-body"}>
      <div className="stats-kpis">
        {statisticsIndicators(total, periodText, view === "Atención").map(({ label, value, detail, tone }, index) => <section key={label} className={`stats-kpi ${index === 0 ? "stats-kpi-focus" : ""}`}>
          <h2>{label}</h2><p className="stats-number">{value}</p>{tone && <span className={`stats-chip ${tone}`}>{durationStatus(tone)}</span>}<p>{detail}</p>
          {index === 0 && <button type="button" className="stats-focus-action" onClick={() => setView(view === "Atención" ? "Equipo" : "Atención")}>{view === "Atención" ? "Ver por asesor" : "Ver quiénes"}<ArrowRight aria-hidden="true" size={18} /></button>}
        </section>)}
      </div>
      {view === "Resumen" && <>
        <div className="stats-charts">
          <EvolutionChart series={data.series} onRange={selectRange} />
          <section className={panelClass}>
            <div className="stats-panel-head"><div><h2>Estado de la cartera</h2><p className="stats-muted">Leads del período, por estado de hoy</p></div></div>
            <div className="stats-bars">{periodPortfolioStates(total).map(({ label, value, tone }) => <div key={label}><div className="stats-bar-label"><span>{label}</span><strong>{formatNumber(value)}</strong></div><div className="stats-track" aria-hidden="true"><div className={tone} style={{ width: `${total.leads ? 100 * value / total.leads : 0}%` }} /></div></div>)}</div>
            <p className="stats-muted">Suman {countLabel(total.leads, "lead", "leads")}.</p>
            <p className="stats-muted">En Cartera de Protección: <strong>{total.in_portfolio == null ? "No disponible" : formatNumber(total.in_portfolio)}</strong>. Es un subconjunto de los estados anteriores.</p>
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
          <div className="stats-table"><table><thead><tr>{["Asesor", ...comparisonColumns.map(column => column.label)].map(label => <th scope="col" key={label}>{label}</th>)}</tr></thead><tbody>{data.advisors.map(row => <tr key={row.id || "unassigned"}><th scope="row">{row.id ? <button type="button" className="stats-link" onClick={() => apply({ ...filters, advisor: row.id as string })}>{row.name}</button> : row.name}</th>{comparisonColumns.map(column => {
            const value = column.value(row);
            const formatted = typeof value === "number" ? formatNumber(value) : value;
            return <td data-label={column.label} key={column.label}>{column.label === "Responde en"
              ? <span className={`stats-chip ${durationTone(row.response_minutes)}`}>{formatted}</span>
              : column.label === "Cierres" ? <strong>{formatted}</strong> : formatted}</td>;
          })}</tr>)}</tbody></table></div>
          {!data.advisors.length && <p className="stats-muted"><BarChart3 aria-hidden="true" className="inline size-5" /> Sin actividad para estos filtros.</p>}
        </section>
      </>}
      {view !== "Resumen" && <>
        <AdvisorChart key={view} advisors={data.advisors} attention={view === "Atención"} onAdvisor={id => apply({ ...filters, advisor: id })} />
        <section className={`${panelClass} stats-compare`}>
          <div className="stats-panel-head"><div><h2>{view === "Equipo" ? "Detalle de cartera" : "Atención por asesor"}</h2><p className="stats-muted">{view === "Equipo" ? "Estado de hoy de los leads ingresados en el período" : "Solo respuestas de personas; no cuenta la IA ni mensajes fallidos"}</p></div></div>
          <div className="stats-table"><table><caption className="sr-only">{view}, {data.from} al {data.to}</caption><thead><tr>{["Asesor", ...detailColumns.map(column => column.label)].map(label => <th scope="col" key={label}>{label}</th>)}</tr></thead><tbody>{data.advisors.map(row => <tr key={row.id || "unassigned"}><th scope="row">{row.name}</th>{detailColumns.map(column => {
            const value = column.value(row);
            return <td key={column.label} data-label={column.label}>{typeof value === "number" ? formatNumber(value) : value}</td>;
          })}</tr>)}</tbody></table></div>
          {!data.advisors.length && <p className="stats-muted"><BarChart3 aria-hidden="true" className="inline size-5" /> Sin actividad para estos filtros.</p>}
        </section>
        {view === "Equipo" && current && <section className={`${panelClass} stats-compare`}>
          <div className="stats-panel-head"><div><h2>Cartera actual por asesor (hoy)</h2><p className="stats-muted">Stock vigente sin límite de fecha de ingreso, según filtros de proyecto, asesor y etapa</p></div></div>
          <div className="stats-table"><table><thead><tr>{["Asesor", ...currentPortfolioColumns.map(column => column.label)].map(label => <th scope="col" key={label}>{label}</th>)}</tr></thead><tbody>{current.by_advisor.map(row => <tr key={row.id || "unassigned"}><th scope="row">{row.id ? <button type="button" className="stats-link" onClick={() => apply({ ...filters, advisor: row.id as string })}>{row.name}</button> : row.name}</th>{currentPortfolioColumns.map((column, index) => {
            const value = formatNumber(column.value(row));
            return <td key={column.label} data-label={column.label}>{index === 0 ? <strong>{value}</strong> : value}</td>;
          })}</tr>)}</tbody></table></div>
          {!current.by_advisor.length && <p className="stats-muted"><BarChart3 aria-hidden="true" className="inline size-5" /> Sin leads actuales para estos filtros.</p>}
        </section>}
      </>}
      <section className={panelClass}><h2>Métricas adicionales</h2><dl className="stats-text-values">{additionalMetrics.map(label => <div key={label}><dt>{label}</dt><dd>Sin datos</dd></div>)}</dl></section>
      {total.undated_won > 0 && <p className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">{countLabel(total.undated_won, "ganado sin fecha", "ganados sin fecha")} de cierre en la cartera seleccionada. No se atribuyen a un período.</p>}
        <details className={panelClass}><summary className="cursor-pointer text-sm font-semibold focus-visible:outline-2 focus-visible:outline-blue-600">Cómo se calculan estas métricas</summary><div className="mt-4 space-y-3 text-sm leading-relaxed text-muted-foreground">
          <p>Ventas representa leads ganados (WON), no contratos ni facturación. Cierres del período cuenta fichas ganadas con fecha de cierre registrada. Si la ficha se reabre, el cierre deja de contar. Cuando hay una unidad convertida, su proyecto determina si el cierre entra en el filtro.</p>
          <p>La cohorte incluye leads creados entre las fechas elegidas (o todo el historial al seleccionar «Todo»). Conversión = ganados / ingresados. Tasa de cierre = ganados / (ganados + descartados). Activos + ganados + descartados = ingresados. Contactados exige al menos un seguimiento comercial, excluyendo notas.</p>
          <p>«Estado actual de la cartera (hoy)» muestra todos los leads vigentes de la empresa sin límite de fecha de ingreso, filtrados por proyecto, asesor y etapa. Un lead cuenta una vez si tiene propiedades vinculadas o intereses activos en cualquiera de los proyectos seleccionados. «Sin proyecto» incluye leads sin vínculos con proyectos vigentes.</p>
          <p>Respuesta y resolución usan conversaciones cuya primera consulta ingresó en el período (en «Todo», todas). Con filtro de proyecto o etapa, cuentan las conversaciones de contactos con un lead que cumple esos filtros. La primera respuesta es el primer mensaje humano enviado, entregado o leído posterior a la consulta; excluye bots, fallidos y mensajes pendientes. Se usa la fecha de envío; para registros antiguos sin esa fecha se usa entrega, lectura o registro del mensaje. Las medias se ponderan por conversaciones, no por asesores. Los tiempos son minutos corridos, incluyendo noches y fines de semana.</p>
          <p>Resolución mide desde la primera consulta hasta el cierre de conversaciones actualmente resueltas. Las reabiertas no cuentan; no mide cada ciclo histórico. Sin muestra, las tasas y los tiempos muestran “Sin datos”.</p>
          <p>Las fichas y las conversaciones se atribuyen a su responsable actual. Los cierres usan el titular de cartera al momento del cierre si hay registro. En los demás casos usan el asesor asignado. Se excluyen leads eliminados.</p>
        </div></details>
    </div>}
    </Tabs.Panel>)}
    <Tabs.Panel value="Tabla">
      {data && (!loading || data.table) && !error && <div hidden={loading} className={loading ? "hidden" : "stats-body"}>
        <StatisticsTable data={data} periodText={periodText} advisor={appliedAdvisor}
          onAdvisor={advisor => apply({ ...filters, advisor })} />
      </div>}
    </Tabs.Panel>
  </Tabs.Root>;
}
