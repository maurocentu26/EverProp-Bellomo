"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { ShieldCheck, X } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { useCurrentSession } from "@/hooks/use-current-session";
import { isMockDataMode } from "@/lib/data-mode";
import { PORTFOLIO_STATUS, canEditPortfolioSettings, formatPortfolioDate, loadPortfolio, portfolioAccess, portfolioExpiryText, removeLeadFromPortfolio, type PortfolioEntry, type PortfolioList, type PortfolioStatus } from "@/lib/portfolio-api";

const panelClass = "stats-panel";
const VIEWS: { id: string; label: string; status: PortfolioStatus[] }[] = [
  { id: "protected", label: "Protegidos", status: ["ACTIVE", "EXPIRING"] },
  { id: "expiring", label: "Por vencer", status: ["EXPIRING"] },
  { id: "expired", label: "Caídos", status: ["EXPIRED"] },
];
const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

export default function PortfolioPage() {
  const { user, isReady } = useCurrentSession();
  const { allowed, seesTeam } = portfolioAccess(user);
  // The API forces the advisor's own portfolio; mock mode emulates it with the session id.
  const ownId = !seesTeam && isMockDataMode ? user?.id || "" : "";
  // Holder (an advisor only lists their own), admin or manager; READ_ONLY only reads. The API checks it again.
  const canAct = !seesTeam || canEditPortfolioSettings(user);
  const [toRemove, setToRemove] = useState<PortfolioEntry | null>(null);
  const [removing, setRemoving] = useState(false);
  const [notice, setNotice] = useState("");
  const [view, setView] = useState(VIEWS[0]);
  const [advisor, setAdvisor] = useState("");
  const [list, setList] = useState<PortfolioList | null>(null);
  const [entries, setEntries] = useState<PortfolioEntry[]>([]);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [reload, setReload] = useState(0);
  const filtersRef = useRef(0);

  useEffect(() => {
    if (!allowed) return;
    const controller = new AbortController();
    loadPortfolio({ advisor: ownId || advisor, status: view.status, page: 1 }, controller.signal).then(result => {
      if (!controller.signal.aborted) { setList(result); setEntries(result.data); setError(""); setLoading(false); }
    }).catch(reason => {
      if (!controller.signal.aborted) { setError(reason instanceof Error ? reason.message : "No se pudo cargar la cartera."); setLoading(false); }
    });
    return () => controller.abort();
  }, [allowed, advisor, ownId, view, reload]);

  function choose(next: { view?: (typeof VIEWS)[number]; advisor?: string }) {
    if ((next.view ?? view) === view && (next.advisor ?? advisor) === advisor) return; // same filters: no new request
    filtersRef.current += 1;
    setLoading(true); setError("");
    if (next.view) setView(next.view);
    if (next.advisor !== undefined) setAdvisor(next.advisor);
  }
  async function loadMore() {
    if (!list?.meta.next_page) return;
    const filters = filtersRef.current;
    setLoading(true);
    try {
      const result = await loadPortfolio({ advisor: ownId || advisor, status: view.status, page: list.meta.next_page });
      // The filter changed meanwhile: this page belongs to the old list, and the new load owns the spinner.
      if (filtersRef.current !== filters) return;
      setList(result); setEntries(current => [...current, ...result.data]);
      setLoading(false);
    } catch (reason) {
      if (filtersRef.current !== filters) return;
      setError(reason instanceof Error ? reason.message : "No se pudo cargar la cartera.");
      setLoading(false);
    }
  }
  async function remove() {
    if (!toRemove || removing) return;
    setRemoving(true);
    try {
      await removeLeadFromPortfolio(toRemove.lead_id);
      setNotice(`${toRemove.lead_name} se dio de baja de la cartera.`);
      setToRemove(null);
      setLoading(true); setReload(n => n + 1);
    } catch (reason) {
      setNotice(reason instanceof Error ? reason.message : "No se pudo dar de baja. Volvé a intentarlo.");
      setToRemove(null);
    } finally { setRemoving(false); }
  }

  if (!isReady || !user) return <p role="status">Cargando sesión…</p>;
  if (!allowed) return <p role="alert" className={panelClass}>Cartera está disponible para asesores, gerentes y administradores.</p>;
  const totals = list?.meta.totals;
  const team = seesTeam ? list?.meta.by_advisor || [] : [];
  const advisorName = team.find(item => item.id === advisor)?.name;
  return <div className="inventory-view stats-view mx-auto max-w-7xl pb-8">
    <header className="stats-head">
      <div><h1>Cartera</h1><p>{seesTeam ? "Clientes protegidos por cada asesor" : "Los clientes que protegés para asegurar tu comisión"}</p></div>
      <div className="stats-controls">
        <div className="stats-pills" role="group" aria-label="Estado en cartera">{VIEWS.map(item => <button key={item.id} type="button" aria-pressed={view.id === item.id} onClick={() => choose({ view: item })}>{item.label}</button>)}</div>
        {seesTeam && <label className="stats-advisor"><span>Asesor</span><select value={advisor} onChange={e => choose({ advisor: e.target.value })}><option value="">Todo el equipo</option>{team.map(item => <option key={item.id} value={item.id}>{item.name}</option>)}</select></label>}
      </div>
    </header>
    {advisor && <div className="stats-subbar"><p aria-live="polite">Cartera de {advisorName || "un asesor"}</p><button type="button" className="stats-link" onClick={() => choose({ advisor: "" })}><X aria-hidden="true" size={18} />Ver todo el equipo</button></div>}
    {notice && <p role="status" className={panelClass}>{notice}</p>}
    <Dialog open={toRemove !== null} onOpenChange={open => { if (!open && !removing) setToRemove(null); }}>
      <DialogContent showCloseButton={false} className="mi-day leads-workspace lead-review sm:max-w-lg">
        <DialogHeader>
          <DialogTitle>Dar de baja de la cartera</DialogTitle>
          <DialogDescription>{toRemove ? `${toRemove.lead_name} deja de estar protegido para ${toRemove.holder.name}.` : ""} Para volver a protegerlo hay que agregarlo de nuevo y cumplir otra vez la condición.</DialogDescription>
        </DialogHeader>
        <DialogFooter className="mt-4 gap-2">
          <Button variant="outline" onClick={() => setToRemove(null)} disabled={removing} className="min-h-11">Cancelar</Button>
          <Button variant="destructive" onClick={remove} disabled={removing} className="min-h-11">{removing ? "Dando de baja…" : "Dar de baja"}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
    {error && <div role="alert" className={panelClass}><p>{error}</p><Button variant="outline" className="mt-3" onClick={() => { setLoading(true); setReload(n => n + 1); }}>Reintentar</Button></div>}
    {!list && loading && <div className="h-64 animate-pulse rounded-3xl bg-muted" aria-hidden="true" />}
    {list && totals && !error && <div aria-busy={loading} className={`stats-body flex flex-col gap-5 ${loading ? "pointer-events-none opacity-50" : ""}`}>
      <div className="stats-kpis portfolio-kpis">
        {([
          ["Protegidos", totals.active + totals.expiring, "Clientes con la protección vigente"],
          ["Por vencer", totals.expiring, "Vencen en 3 días hábiles o menos: registrá un seguimiento para renovarlos"],
          ["Caídos", totals.expired, "Perdieron la protección en los últimos 30 días"],
        ] as const).map(([label, value, detail], index) => <section key={label} className={`stats-kpi ${index === 0 ? "stats-kpi-focus" : ""}`}><h2>{label}</h2><p className="stats-number">{value}</p><p>{detail}</p></section>)}
      </div>
      {seesTeam && !advisor && team.length > 0 && <section className={`${panelClass} stats-compare`}>
        <div className="stats-panel-head"><div><h2>Por asesor</h2><p className="stats-muted">Tocá un nombre para ver solo su cartera</p></div></div>
        <div className="stats-table"><table><thead><tr>{["Asesor", "Protegidos", "Por vencer", "Caídos"].map(label => <th scope="col" key={label}>{label}</th>)}</tr></thead>
          <tbody>{team.map(row => <tr key={row.id}><th scope="row"><button type="button" className="stats-link" onClick={() => choose({ advisor: row.id })}>{row.name}</button></th><td data-label="Protegidos">{row.active + row.expiring}</td><td data-label="Por vencer">{row.expiring}</td><td data-label="Caídos">{row.expired}</td></tr>)}</tbody></table></div>
      </section>}
      <section className={`${panelClass} stats-compare`}>
        <div className="stats-panel-head"><div><h2>{view.label}</h2><p className="stats-muted">{plural(entries.length, "cliente", "clientes")}, primero los que vencen antes</p></div></div>
        {entries.length > 0 ? <div className="stats-table portfolio-table"><table><caption className="sr-only">Clientes en cartera: {view.label}</caption>
          <thead><tr>{["Cliente", ...(seesTeam ? ["Asesor"] : []), "Proyectos", "Último seguimiento", "Seguimientos en el período", "Vence", "Estado"].map(label => <th scope="col" key={label}>{label}</th>)}</tr></thead>
          <tbody>{entries.map(item => <tr key={item.lead_id}>
            <th scope="row"><Link href={`/admin/leads/${encodeURIComponent(item.lead_id)}`} className="stats-link">{item.lead_name}</Link></th>
            {seesTeam && <td data-label="Asesor">{item.holder.name}</td>}
            <td data-label="Proyectos">{item.projects.map(project => project.name).join(", ") || "Sin proyecto"}</td>
            <td data-label="Último seguimiento">{item.last_follow_up_at ? formatPortfolioDate(item.last_follow_up_at) : "Sin seguimientos"}</td>
            <td data-label="Seguimientos en el período">{item.follow_ups_in_window}</td>
            <td data-label="Vence">{portfolioExpiryText(item)}</td>
            <td data-label="Estado"><span className={`stats-chip ${PORTFOLIO_STATUS[item.status].tone}`}>{PORTFOLIO_STATUS[item.status].label}</span>
            {/* Actions sit under the chip: an eighth column does not fit next to the sidebar. */}
            {canAct && item.status !== "EXPIRED" && <div className="portfolio-actions">
              {/* Renewing is registering a follow-up: the lead's own quick editor opens. */}
              <Link href={`/admin/leads/${encodeURIComponent(item.lead_id)}?renovar=1`} aria-label={`Renovar: registrar un seguimiento de ${item.lead_name}`} className="inline-flex min-h-11 items-center justify-center rounded-xl bg-blue-600 px-3 text-xs font-bold text-white hover:bg-blue-700">Renovar</Link>
              <Button variant="outline" aria-label={`Dar de baja a ${item.lead_name}`} onClick={() => setToRemove(item)} className="min-h-11 rounded-xl px-3 text-xs font-bold">Dar de baja</Button>
            </div>}</td>
          </tr>)}</tbody></table></div>
          : <p className="stats-muted"><ShieldCheck aria-hidden="true" className="inline size-5" /> {view.id === "protected" ? (seesTeam ? "No hay clientes protegidos con estos filtros." : "Todavía no tenés clientes en cartera. Se agregan desde la ficha del lead.") : view.id === "expiring" ? "Ningún cliente está por vencer." : "Ningún cliente se cayó de la cartera en los últimos 30 días."}</p>}
        {list.meta.next_page && <Button variant="outline" className="mt-4" onClick={loadMore} disabled={loading}>Ver más clientes</Button>}
      </section>
      <details className={panelClass}><summary className="cursor-pointer font-semibold">Cómo funciona la cartera</summary><div className="mt-4 space-y-3 leading-relaxed text-muted-foreground">
        <p>La cartera es aparte de los leads que trabajás: son los clientes que elegís proteger para asegurar tu comisión si se cierra la operación.</p>
        <p>Un cliente entra desde su ficha cuando tiene los seguimientos mínimos en los últimos días hábiles. Cada seguimiento registrado renueva la protección; un mensaje sin respuesta también cuenta.</p>
        <p>Si pasa el plazo sin seguimiento, la protección se cae. Para recuperarla hay que volver a agregarlo y cumplir otra vez la condición. Si el lead se reasigna, la cartera pasa al nuevo asesor.</p>
      </div></details>
    </div>}
  </div>;
}
