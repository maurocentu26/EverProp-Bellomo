"use client";

import { useEffect, useState } from "react";
import { apiFetch, EverpropApiError } from "@/lib/everprop-api";
import { isMockDataMode } from "@/lib/data-mode";
import { SettingsConfirmation } from "./SettingsConfirmation";

type Connection = { id: string; page_id: string; page_name: string | null; status: string };
type Config = { enabled: boolean; connections: Connection[] };
const endpoint = "/api/v1/admin/integrations/messenger";

/** EVP-245: Facebook Page for Messenger. Only admins with manageIntegrations see this card. */
export function MessengerConnect() {
  const [config, setConfig] = useState<Config | null>(isMockDataMode ? { enabled: false, connections: [] } : null);
  const [hidden, setHidden] = useState(false);
  const [busy, setBusy] = useState(false);
  const [confirm, setConfirm] = useState(false);
  const [remove, setRemove] = useState<Connection | null>(null);
  const [message, setMessage] = useState("");

  useEffect(() => {
    if (isMockDataMode) return;
    let alive = true;
    apiFetch<{ data: Config }>(`${endpoint}/config`).then(({ data }) => { if (alive) setConfig(data); })
      .catch(error => {
        if (!alive) return;
        if (error instanceof EverpropApiError && [401, 403].includes(error.status)) setHidden(true);
        else setMessage("No pudimos consultar Messenger. Recargá la página para volver a intentarlo.");
      });
    return () => { alive = false; };
  }, []);

  async function start() {
    setConfirm(false); setBusy(true); setMessage("");
    try {
      const { data } = await apiFetch<{ data: { authorization_url: string } }>(`${endpoint}/authorize`, { method: "POST" });
      window.location.assign(data.authorization_url);
    } catch {
      setBusy(false); setMessage("No pudimos iniciar la conexión. Recargá Configuración e intentá nuevamente.");
    }
  }

  async function disconnect(connection: Connection) {
    setRemove(null); setBusy(true); setMessage("");
    try {
      await apiFetch(`${endpoint}/${encodeURIComponent(connection.id)}/disconnect`, { method: "POST", signal: AbortSignal.timeout(15_000) });
      const { data } = await apiFetch<{ data: Config }>(`${endpoint}/config`);
      setConfig(data); setMessage("La Página fue desconectada. Ya no se reciben sus mensajes en EverProp.");
    } catch {
      setMessage("No pudimos desconectar la Página. Recargá Configuración e intentá nuevamente.");
    } finally { setBusy(false); }
  }

  if (hidden) return null;

  return <section id="messenger" className="space-y-3 rounded-2xl border border-border bg-card p-4">
    <h2 className="font-semibold">Facebook Messenger</h2>
    <p className="text-sm text-muted-foreground">Conectá la Página de Facebook de la inmobiliaria para recibir y responder sus mensajes desde EverProp. Facebook te pedirá elegir la Página y autorizar el acceso a sus mensajes.</p>
    {!config && !message && <p role="status">Comprobando conexión…</p>}
    {config && !config.enabled && <p className="text-sm">La conexión con Messenger todavía no está habilitada en este entorno.</p>}
    {config?.connections.length === 0 && <p className="text-sm">No hay una Página de Facebook conectada.</p>}
    {!!config?.connections.length && <ul aria-label="Páginas de Facebook conectadas" className="divide-y divide-border rounded-xl border border-border">
      {config.connections.map(connection => <li key={connection.id} className="space-y-2 p-3 text-sm">
        <p className="break-words font-semibold">{connection.page_name ?? "Página de Facebook"} <span className="font-normal text-muted-foreground">· ID {connection.page_id}</span></p>
        <p>{connection.status === "ACTIVE" ? "Conectado" : "Acceso retirado. Desconectá la Página y volvé a conectarla."}</p>
        <button type="button" disabled={busy} onClick={() => setRemove(connection)} className="min-h-11 rounded-lg border border-border px-3 font-semibold disabled:opacity-50">Desconectar</button>
      </li>)}
    </ul>}
    <p role="status" className="text-sm">{busy ? "Procesando la conexión con Messenger…" : message}</p>
    {config?.enabled && <button type="button" disabled={busy} onClick={() => setConfirm(true)} className="min-h-11 rounded-xl bg-blue-600 px-4 text-sm font-semibold text-white disabled:opacity-50">Conectar Página de Facebook</button>}
    <SettingsConfirmation open={confirm} title="¿Conectar una Página de Facebook?" before={config?.connections.length ? "Página configurada" : "Sin Página conectada"} after="La Página que elijas en Facebook podrá recibir y responder mensajes desde EverProp." busy={busy} onCancel={() => setConfirm(false)} onConfirm={() => void start()} />
    <SettingsConfirmation open={remove !== null} title="¿Desconectar la Página?" before={remove ? `${remove.page_name ?? "Página"} conectada` : ""} after="Sin Página conectada: sus mensajes dejan de llegar a EverProp." busy={busy} onCancel={() => setRemove(null)} onConfirm={() => { if (remove) void disconnect(remove); }} />
  </section>;
}
