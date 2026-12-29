"use client";

import type { ReactNode } from "react";
import { Dialog, DialogContent, DialogTitle, DialogDescription } from "@/components/ui/dialog";

/**
 * Confirmation for settings that affect the whole company. EVP-361: the channel cards pass `channel` to get the
 * connection layout (what changes, a named confirm button, red when it cuts messages); everything else keeps the
 * «Valor anterior / Valor nuevo» layout.
 */
export function SettingsConfirmation({ open, title, before, after, busy, onCancel, onConfirm, channel }: {
  open: boolean; title: string; before: string; after: string; busy: boolean; onCancel: () => void; onConfirm: () => void;
  channel?: { description: string; confirmLabel: string; destructive?: boolean; icon?: ReactNode; notes?: string[] };
}) {
  return <Dialog open={open} onOpenChange={value => { if (!value && !busy) onCancel(); }}>
    <DialogContent showCloseButton={false} className={`settings-view settings-dialog admin-workspace${channel ? " channel-dialog" : ""}`} data-destructive={channel?.destructive || undefined}>
      {channel?.icon && <span className="channel-dialog-icon" aria-hidden="true">{channel.icon}</span>}
      <DialogTitle>{title}</DialogTitle>
      <DialogDescription>{channel ? channel.description : "Este cambio afecta a la inmobiliaria y a su equipo. Revisá los valores antes de confirmar."}</DialogDescription>
      {channel
        ? <dl className="channel-dialog-change"><div><dt>Ahora</dt><dd>{before}</dd></div><div><dt>Después de confirmar</dt><dd>{after}</dd></div></dl>
        : <dl><dt>Valor anterior</dt><dd>{before}</dd><dt>Valor nuevo</dt><dd>{after}</dd></dl>}
      {!!channel?.notes?.length && <ul className="channel-dialog-notes">{channel.notes.map(note => <li key={note}>{note}</li>)}</ul>}
      <div className="settings-actions">
        <button type="button" disabled={busy} onClick={onCancel} className={channel ? "channel-btn" : undefined} data-variant="secondary">Cancelar</button>
        <button type="button" disabled={busy} onClick={onConfirm} className={channel ? "channel-btn" : undefined} data-variant={channel?.destructive ? "danger" : "primary"}>{busy ? (channel ? "Procesando…" : "Guardando…") : channel?.confirmLabel ?? "Confirmar"}</button>
      </div>
    </DialogContent>
  </Dialog>;
}
