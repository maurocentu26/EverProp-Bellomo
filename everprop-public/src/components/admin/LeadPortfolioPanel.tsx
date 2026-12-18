"use client";

import { useEffect, useImperativeHandle, useMemo, useRef, useState, type Ref } from "react";
import { ShieldCheck } from "lucide-react";
import { toast } from "sonner";
import type { Lead, LeadFollowUp } from "@/data/admin-sample";
import { useAuth } from "@/lib/auth-context";
import { isCommercialContact } from "@/lib/lead-follow-up";
import { EverpropApiError } from "@/lib/everprop-api";
import {
  addLeadToPortfolio,
  keepsIdempotencyKey,
  loadLeadPortfolio,
  portfolioAccess,
  portfolioBadgeText,
  toPortfolioBadge,
  type PortfolioBadge,
  portfolioEligibilityText,
  removeLeadFromPortfolio,
  type LeadPortfolio,
  type SampleLeadContext,
} from "@/lib/portfolio-api";
import { cn } from "@/lib/utils";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";

const count = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

export type PortfolioAddState = "ready" | "busy" | null;

/**
 * EVP-232: portfolio state and actions in the lead detail. Renewing is registering a follow-up (`onRenew`).
 * `onBadge` feeds the header indicator and `onAddState` its "Agregar a cartera" action (EVP-302), which runs `addRef`:
 * null hides it, because the lead does not qualify or the user cannot add it. Pass stable setters (effect dependencies).
 */
export function LeadPortfolioPanel({ lead, agentName, followUps, onRenew, onBadge, addRef, onAddState }: { lead: Lead; agentName?: string; followUps: LeadFollowUp[]; onRenew: () => void; onBadge: (badge: PortfolioBadge | null) => void; addRef: Ref<() => void>; onAddState: (state: PortfolioAddState) => void }) {
  const { currentUser } = useAuth();
  const { allowed, seesTeam } = portfolioAccess(currentUser);
  const followUpDates = followUps.filter(isCommercialContact).map(item => new Date(item.occurredAt).toISOString());
  const datesKey = followUpDates.join();
  const context = useMemo<SampleLeadContext>(() => ({
    actorId: currentUser?.id || "", seesTeam, leadName: lead.name,
    agentId: lead.agentId || undefined, agentName: agentName || lead.agentName,
    closed: lead.stage === "closing" || lead.stage === "discarded",
    followUpDates: datesKey ? datesKey.split(",") : [],
  }), [currentUser?.id, seesTeam, lead.name, lead.agentId, lead.agentName, agentName, lead.stage, datesKey]);
  const [state, setState] = useState<LeadPortfolio | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [confirmRemove, setConfirmRemove] = useState(false);
  const [reload, setReload] = useState(0);
  const addKey = useRef<{ leadId: string; key: string } | null>(null);

  // Refetch after a follow-up (renewal), reassignment or stage change: the API recomputes the expiry.
  useEffect(() => {
    if (!allowed) return;
    const controller = new AbortController();
    loadLeadPortfolio(lead.id, context, controller.signal).then(result => {
      if (!controller.signal.aborted) { setState(result); setError(""); setBusy(false); onBadge(result.entry ? toPortfolioBadge(result.entry) : null); }
    }).catch(reason => {
      if (!controller.signal.aborted) { setBusy(false); setError(reason instanceof Error ? reason.message : "No se pudo cargar la cartera."); }
    });
    return () => controller.abort();
  }, [allowed, lead.id, context, reload, onBadge]);

  // `busy` ends when the refetch lands: releasing it earlier would offer the same add again for a moment.
  async function run(action: () => Promise<void>, done: string) {
    setBusy(true);
    try {
      await action();
      toast.success(done);
    } catch (reason) {
      toast.error(reason instanceof Error ? reason.message : "No se pudo actualizar la cartera.");
    } finally {
      setReload(n => n + 1);
    }
  }
  const add = () => run(async () => {
    if (addKey.current?.leadId !== lead.id) addKey.current = { leadId: lead.id, key: crypto.randomUUID() };
    try {
      await addLeadToPortfolio(lead.id, addKey.current.key, context);
      addKey.current = null;
    } catch (reason) {
      if (!(reason instanceof EverpropApiError && keepsIdempotencyKey(reason.status))) addKey.current = null;
      throw reason;
    }
  }, "Cliente agregado a tu cartera");
  const remove = () => run(async () => {
    await removeLeadFromPortfolio(lead.id);
    setConfirmRemove(false);
  }, "Cliente dado de baja de la cartera");

  const addState: PortfolioAddState = state && !error && state.can_add && state.eligibility.eligible ? (busy ? "busy" : "ready") : null;
  useEffect(() => { onAddState(addState); }, [addState, onAddState]);
  useImperativeHandle(addRef, () => add);

  if (!allowed) return null;

  const entry = state?.entry;
  const protectedNow = !!entry && entry.status !== "EXPIRED";
  const eligibility = state?.eligibility;
  const title = !state ? "Cartera" : entry ? portfolioBadgeText(toPortfolioBadge(entry)) : "Fuera de cartera";
  const detail = !state || !eligibility ? "" : protectedNow
    ? entry.status === "EXPIRING"
      ? `Por vencer: ${entry.business_days_left === 0 ? "vence hoy" : `${entry.business_days_left === 1 ? "queda" : "quedan"} ${count(entry.business_days_left, "día hábil", "días hábiles")}`}. Registrá un seguimiento para renovarla.`
      : `${count(entry.follow_ups_in_window, "seguimiento", "seguimientos")} en el período. Cada seguimiento renueva la protección.`
    : `${entry ? "Para recuperarla hay que volver a agregarlo. " : ""}${portfolioEligibilityText(eligibility)}`;

  return (
    <section
      aria-labelledby="lead-portfolio-title"
      aria-busy={!state && !error}
      className={cn(
        "flex flex-wrap items-center justify-between gap-3 rounded-2xl border p-4",
        protectedNow && entry.status === "EXPIRING"
          ? "border-amber-200 bg-amber-50 dark:border-amber-900/60 dark:bg-amber-950/20"
          : "border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900",
      )}
    >
      <div className="min-w-0 flex-1 basis-56">
        <p className="flex items-center gap-1.5 text-xs font-semibold text-slate-500 dark:text-slate-400"><ShieldCheck className="size-3.5" aria-hidden="true" />Cartera de clientes</p>
        <h2 id="lead-portfolio-title" className="text-sm font-bold text-slate-900 dark:text-slate-100">{error ? "No se pudo cargar la cartera" : title}</h2>
        {error ? <p role="alert" className="mt-0.5 text-xs text-slate-600 dark:text-slate-300">{error}</p>
          : state ? <p className="mt-0.5 text-xs text-slate-600 dark:text-slate-300">{detail}</p>
          : <p role="status" className="mt-0.5 text-xs text-slate-500">Cargando…</p>}
      </div>
      <div className="flex flex-wrap gap-2">
        {error && <Button variant="outline" className="min-h-11 rounded-xl px-4 text-xs font-bold" onClick={() => { setState(null); setError(""); setReload(n => n + 1); }}>Reintentar</Button>}
        {state && protectedNow && state.can_remove && <>
          <Button onClick={onRenew} disabled={busy} className="min-h-11 rounded-xl bg-blue-600 px-4 text-xs font-bold text-white hover:bg-blue-700">Renovar</Button>
          <Button variant="outline" onClick={() => setConfirmRemove(true)} disabled={busy} className="min-h-11 rounded-xl px-4 text-xs font-bold dark:border-slate-700">Dar de baja</Button>
        </>}
      </div>

      <Dialog open={confirmRemove} onOpenChange={open => !open && setConfirmRemove(false)}>
        <DialogContent showCloseButton={false} className="mi-day leads-workspace lead-review sm:max-w-lg dark:border-slate-800 dark:bg-slate-900">
          <DialogHeader>
            <DialogTitle className="dark:text-slate-100">Dar de baja de la cartera</DialogTitle>
            <DialogDescription className="dark:text-slate-400">
              {lead.name} deja de estar protegido{entry ? ` para ${entry.holder.name}` : ""}. Para volver a protegerlo hay que agregarlo de nuevo y cumplir otra vez la condición.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter className="mt-4 gap-2">
            <Button variant="outline" onClick={() => setConfirmRemove(false)} className="min-h-11 dark:border-slate-800 dark:text-slate-300 dark:hover:bg-slate-800">Cancelar</Button>
            <Button variant="destructive" onClick={remove} disabled={busy} className="min-h-11">Dar de baja</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </section>
  );
}
