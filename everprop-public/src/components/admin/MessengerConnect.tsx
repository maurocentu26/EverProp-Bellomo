"use client";

import { useEffect, useState } from "react";
import { Unplug } from "lucide-react";
import { apiFetch, EverpropApiError } from "@/lib/everprop-api";
import { isMockDataMode } from "@/lib/data-mode";
import { SettingsConfirmation } from "./SettingsConfirmation";
import { AccountAvatar, ChannelAiMode, ChannelHelp, ConnectionErrorNotice, ConnectionNotice, MessengerLogo, StatusBadge } from "./ChannelUi";

type Connection = { id: string; page_id: string; page_name: string | null; status: string };
type Config = { enabled: boolean; connections: Connection[] };
type Notice = { kind: "success"; title: string; text: string } | { kind: "error"; error: unknown };
const endpoint = "/api/v1/admin/integrations/messenger";

/** EVP-245: Facebook Page for Messenger. Only admins with manageIntegrations see this card. EVP-361: status card. */
export function MessengerConnect() {
  const [config, setConfig] = useState<Config | null>(isMockDataMode ? { enabled: false, connections: [] } : null);
  const [hidden, setHidden] = useState(false);
  const [busy, setBusy] = useState<"" | "connect" | "disconnect">("");
  const [confirm, setConfirm] = useState(false);
  const [remove, setRemove] = useState<Connection | null>(null);
  const [loadFailed, setLoadFailed] = useState(false);
  const [notice, setNotice] = useState<Notice | null>(null);

  useEffect(() => {
    if (isMockDataMode) return;
    let alive = true;
    apiFetch<{ data: Config }>(`${endpoint}/config`).then(({ data }) => { if (alive) setConfig(data); })
      .catch(error => {
        if (!alive) return;
        if (error instanceof EverpropApiError && [401, 403].includes(error.status)) setHidden(true);
        else setLoadFailed(true);
      });
    return () => { alive = false; };
  }, []);

  async function start() {
    setConfirm(false); setBusy("connect"); setNotice(null);
    try {
      const { data } = await apiFetch<{ data: { authorization_url: string } }>(`${endpoint}/authorize`, { method: "POST" });
      window.location.assign(data.authorization_url);
    } catch (error) {
      setBusy(""); setNotice({ kind: "error", error });
    }
  }

  async function disconnect(connection: Connection) {
    setRemove(null); setBusy("disconnect"); setNotice(null);
    try {
      await apiFetch(`${endpoint}/${encodeURIComponent(connection.id)}/disconnect`, { method: "POST", signal: AbortSignal.timeout(15_000) });
      const { data } = await apiFetch<{ data: Config }>(`${endpoint}/config`);
      setConfig(data);
      setNotice({ kind: "success", title: "Página desconectada", text: `${connection.page_name ?? "La Página"} ya no recibe mensajes nuevos en EverProp. Las conversaciones anteriores quedan en la bandeja.` });
    } catch (error) {
      setNotice({ kind: "error", error });
    } finally { setBusy(""); }
  }

  if (hidden) return null;

  const connections = config?.connections ?? [];
  const broken = connections.some(item => item.status !== "ACTIVE");
  const pageName = (connection: Connection) => connection.page_name ?? "Página de Facebook";

  return <section className="channel-panel" aria-busy={!!busy || !config || undefined}>
    <h2>Facebook Messenger</h2>
    {!config && !loadFailed && <ConnectionNotice tone="progress" title="Comprobando la conexión con Messenger…" />}
    {loadFailed && <ConnectionNotice tone="error" title="No pudimos consultar Messenger"><p>Recargá la página para volver a intentarlo.</p></ConnectionNotice>}
    {config && <div className="channel-summary">
      {connections.length === 0
        ? <><StatusBadge tone="off">{config.enabled ? "Sin conectar" : "No habilitado"}</StatusBadge><p>{config.enabled ? "Conectá la Página de Facebook de la inmobiliaria para recibir y responder sus mensajes desde la bandeja." : "La conexión con Messenger todavía no está habilitada en este entorno."}</p></>
        : broken
          ? <><StatusBadge tone="error">Requiere acción</StatusBadge><p>Una Página perdió el acceso: sus mensajes nuevos no llegan hasta que la reconectes.</p></>
          : <><StatusBadge tone="ok">Conectado</StatusBadge><p>Los mensajes de la Página llegan a la bandeja del equipo.</p></>}
    </div>}

    {busy === "connect" && <ConnectionNotice tone="progress" title="Abriendo Facebook…"><p>Te llevamos a Facebook para que elijas la Página y autorices el acceso.</p></ConnectionNotice>}
    {busy === "disconnect" && <ConnectionNotice tone="progress" title="Desconectando la Página…" />}
    {!busy && notice?.kind === "success" && <ConnectionNotice key={notice.title} tone="success" title={notice.title} focus><p>{notice.text}</p></ConnectionNotice>}
    {!busy && notice?.kind === "error" && <ConnectionErrorNotice key="error" error={notice.error} channel="messenger" focus />}

    {connections.length > 0 && <ul aria-label="Páginas de Facebook conectadas" className="channel-accounts">
      {connections.map(connection => {
        const active = connection.status === "ACTIVE";
        return <li key={connection.id} className="channel-account">
          <AccountAvatar name={pageName(connection)} channel="messenger" />
          <div className="channel-account-main">
            <p className="channel-account-name">{pageName(connection)}</p>
            <p className="channel-account-meta"><span>ID {connection.page_id}</span></p>
            {!active && <p className="channel-account-help">Acceso retirado. Desconectá la Página y volvé a conectarla.</p>}
            {active && <ChannelAiMode channel="FACEBOOK_MESSENGER" />}
          </div>
          <div className="channel-account-side">
            {!active && <StatusBadge tone="error">Acceso retirado</StatusBadge>}
            <div className="channel-account-actions">
              <button type="button" disabled={!!busy} onClick={() => setRemove(connection)} className="channel-btn" data-variant="danger-outline">Desconectar</button>
            </div>
          </div>
        </li>;
      })}
    </ul>}

    <div className="channel-footer">
      {config?.enabled && <button type="button" disabled={!!busy} onClick={() => setConfirm(true)} className="channel-btn" data-variant={connections.length ? "secondary" : "primary"}>{connections.length ? "Conectar otra Página" : "Conectar Página de Facebook"}</button>}
      <ChannelHelp channel="messenger" />
    </div>
    <SettingsConfirmation open={confirm} title="¿Conectar una Página de Facebook?" before={connections.length ? "Página configurada" : "Sin Página conectada"} after="La Página que elijas en Facebook podrá recibir y responder mensajes desde EverProp." busy={busy === "connect"} onCancel={() => setConfirm(false)} onConfirm={() => void start()}
      channel={{ icon: <MessengerLogo className="size-6" />, confirmLabel: "Ir a Facebook", description: "Te llevamos a Facebook para que autorices el acceso; después elegís la Página acá.", notes: ["Entrá con un usuario que administre la Página.", "Aceptá todos los permisos que pide Facebook.", "Antes de conectar vas a ver el nombre y el ID de la Página."] }} />
    <SettingsConfirmation open={remove !== null} title="¿Desconectar la Página?" before={remove ? `${pageName(remove)} conectada` : ""} after="Sin Página conectada: sus mensajes dejan de llegar a EverProp." busy={busy === "disconnect"} onCancel={() => setRemove(null)} onConfirm={() => { if (remove) void disconnect(remove); }}
      channel={{ destructive: true, icon: <Unplug className="size-6" />, confirmLabel: "Desconectar Página", description: "Los mensajes nuevos de esta Página dejan de llegar a la bandeja. Podés volver a conectarla cuando quieras.", notes: ["Las conversaciones anteriores quedan en la bandeja.", "Afecta a todo el equipo de la inmobiliaria."] }} />
  </section>;
}
