"use client";

import { useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { DiscardReasonFields } from "@/components/admin/DiscardReasonFields";
import { discardReasonError, type DiscardReason } from "@/lib/lead-discard-reason";

/**
 * EVP-235: `await askDiscardReason(name)` opens the dialog and resolves with the reason, or null when cancelled.
 * Render `discardReasonDialog` once in the component that asks.
 */
export function useDiscardReasonPrompt() {
  const [leadName, setLeadName] = useState<string | null>(null);
  const [reason, setReason] = useState<DiscardReason>({ code: "", detail: "" });
  const [error, setError] = useState<string | null>(null);
  const resolver = useRef<((value: DiscardReason | null) => void) | null>(null);

  const close = (value: DiscardReason | null) => {
    resolver.current?.(value);
    resolver.current = null;
    setLeadName(null);
  };

  const askDiscardReason = (name: string) =>
    new Promise<DiscardReason | null>((resolve) => {
      resolver.current?.(null); // a new question cancels a pending one
      resolver.current = resolve;
      setReason({ code: "", detail: "" });
      setError(null);
      setLeadName(name);
    });

  const confirm = () => {
    const message = discardReasonError(reason);
    if (message) {
      setError(message);
      return;
    }
    close({ code: reason.code, detail: reason.detail.trim() });
  };

  const discardReasonDialog = (
    <Dialog open={leadName !== null} onOpenChange={(open) => { if (!open) close(null); }}>
      <DialogContent showCloseButton={false} className="admin-workspace w-[calc(100%-2rem)] sm:max-w-md">
        <DialogHeader>
          <DialogTitle>Descartar lead</DialogTitle>
          <DialogDescription>
            ¿Por qué se descarta a <strong className="text-foreground">{leadName}</strong>? El motivo queda en la ficha y en el historial.
          </DialogDescription>
        </DialogHeader>
        <DiscardReasonFields value={reason} onChange={(value) => { setReason(value); setError(null); }} error={error} />
        <DialogFooter className="mt-2 gap-2">
          <Button type="button" variant="outline" onClick={() => close(null)} className="min-h-11">Cancelar</Button>
          <Button type="button" variant="destructive" onClick={confirm} className="min-h-11">Descartar</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );

  return { askDiscardReason, discardReasonDialog };
}
