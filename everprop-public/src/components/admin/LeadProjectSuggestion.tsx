"use client";

import { useEffect, useState } from "react";
import { toast } from "sonner";
import { Button } from "@/components/ui/button";
import { dismissEverpropLeadProjectSuggestions, loadEverpropLeadProjectSuggestions, type LeadNameProjectSuggestion } from "@/lib/everprop-api";

/** EVP-336: offers the project an existing lead's name mentions. "No" is stored by the API and hides it for everyone. */
export function LeadProjectSuggestion({ leadId, onAssign }: { leadId: string; onAssign: (projectId: string) => Promise<boolean> }) {
  const [items, setItems] = useState<LeadNameProjectSuggestion[]>([]);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let active = true;
    loadEverpropLeadProjectSuggestions(leadId)
      .then((loaded) => { if (active) setItems(loaded); })
      .catch(() => { /* A failed suggestion never blocks the sheet. */ });
    return () => { active = false; };
  }, [leadId]);

  if (items.length === 0) return null;

  async function assign(projectId: string) {
    setBusy(true);
    if (await onAssign(projectId)) setItems([]); // Even if the sheet could not reload: a second click would duplicate the interest.
    setBusy(false);
  }

  async function dismiss() {
    setBusy(true);
    try {
      await dismissEverpropLeadProjectSuggestions(leadId);
      setItems([]);
    } catch {
      toast.error("No se pudo descartar la sugerencia. Podés reintentar.");
    }
    setBusy(false);
  }

  return (
    <section aria-label="Proyecto sugerido" className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-blue-200 bg-blue-50 p-4 dark:border-blue-900 dark:bg-blue-950/40">
      <p className="font-semibold text-slate-800 dark:text-slate-100">
        {items.length === 1 ? `¿Proyecto de interés: ${items[0].projectName}?` : "¿Proyecto de interés? El nombre puede referirse a:"}
      </p>
      <div className="flex flex-wrap items-center gap-2">
        {items.map((item) => (
          <Button key={item.projectId} type="button" disabled={busy} className="min-h-11" onClick={() => void assign(item.projectId)}>
            {items.length === 1 ? "Asignar" : item.projectName}
          </Button>
        ))}
        <Button type="button" variant="ghost" disabled={busy} className="min-h-11 min-w-11" title="No volver a sugerir para este lead" onClick={() => void dismiss()}>No</Button>
      </div>
    </section>
  );
}
