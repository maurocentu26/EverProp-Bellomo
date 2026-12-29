"use client";

import { useEffect, useState } from "react";
import { apiFetch, EverpropApiError } from "@/lib/everprop-api";
import { isMockDataMode } from "@/lib/data-mode";
import { SettingsConfirmation } from "./SettingsConfirmation";
import { AccountAvatar, ChannelAiMode, ChannelHelp, ConnectionErrorNotice, ConnectionNotice, InstagramLogo, StatusBadge, type Tone } from "./ChannelUi";

type TokenStatus = "VALID" | "EXPIRING" | "UNKNOWN" | "EXPIRED" | "REVOKED";
type Connection = { id: string; username: string | null; display_name: string; status: string; token_status: TokenStatus | string; expires_at: string | null };
type Config = { enabled: boolean; connections: Connection[] };
type Notice = { kind: "success"; title: string; text: string } | { kind: "error"; error: unknown };
const endpoint = "/api/v1/admin/integrations/instagram";

const TOKEN: Record<TokenStatus, { tone: Tone; label: string; help?: string }> = {
  VALID: { tone: "ok", label: "Conectada" },
  EXPIRING: { tone: "warn", label: "Vence pronto", help: "El acceso vence pronto y no se pudo renovar solo: renovalo o volvé a conectar Instagram." },
  UNKNOWN: { tone: "warn", label: "Vigencia sin confirmar", help: "Vigencia sin confirmar. Volvé a conectar para confirmar el acceso." },
  EXPIRED: { tone: "error", label: "Acceso vencido", help: "Acceso vencido: los mensajes nuevos no llegan. Volvé a conectar Instagram." },
  REVOKED: { tone: "error", label: "Acceso retirado", help: "Acceso retirado desde Instagram: los mensajes nuevos no llegan. Volvé a conectar Instagram." },
};
const token = (connection: Connection) => TOKEN[connection.token_status as TokenStatus] ?? TOKEN.REVOKED;
const formatDate = (value: string) => new Date(value).toLocaleDateString("es-AR", { day: "numeric", month: "long", year: "numeric" });

export function InstagramConnect() {
  const [config, setConfig] = useState<Config | null>(isMockDataMode ? { enabled: false, connections: [] } : null);
  const [hidden, setHidden] = useState(false);
  const [busy, setBusy] = useState<"" | "connect" | "refresh">("");
  const [confirm, setConfirm] = useState(false);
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

  async function refresh(connection: Connection) {
    setBusy("refresh"); setNotice(null);
    try {
      await apiFetch(`${endpoint}/${encodeURIComponent(connection.id)}/refresh`, { method: "POST", signal: AbortSignal.timeout(15_000) });
      const { data } = await apiFetch<{ data: Config }>(`${endpoint}/config`);
      const renewed = data.connections.find(item => item.id === connection.id);
      setConfig(data);
      setNotice({ kind: "success", title: "Acceso renovado", text: renewed?.expires_at ? `Meta confirmó el acceso. Queda vigente hasta el ${formatDate(renewed.expires_at)}.` : "Meta confirmó el acceso a la cuenta." });
    } catch (error) {
      setNotice({ kind: "error", error });
    } finally { setBusy(""); }
  }

  if (hidden) return <section><h2>Instagram de la inmobiliaria</h2><p>Solo lectura. Tu cuenta no puede consultar esta conexión. Pedile el detalle a quien administra la inmobiliaria.</p></section>;

  const connections = config?.connections ?? [];
  const worst = connections.some(item => token(item).tone === "error") ? "error" : connections.some(item => token(item).tone === "warn") ? "warn" : "ok";

  return <section className="channel-panel" aria-busy={!!busy || !config || undefined}>
    <h2>Instagram de la inmobiliaria</h2>
    {!config && !loadFailed && <ConnectionNotice tone="progress" title="Comprobando la conexión con Instagram…" />}
    {loadFailed && <ConnectionNotice tone="error" title="No pudimos consultar Instagram"><p>Recargá la página para volver a intentarlo.</p></ConnectionNotice>}
    {config && <div className="channel-summary">
      {connections.length === 0
        ? <><StatusBadge tone="off">{config.enabled ? "Sin conectar" : "No habilitado"}</StatusBadge><p>{config.enabled ? "Conectá la cuenta profesional de la inmobiliaria para recibir y responder sus mensajes directos desde la bandeja." : "La conexión con Instagram todavía no está habilitada en este entorno."}</p></>
        : worst === "ok"
          ? <><StatusBadge tone="ok">Conectado</StatusBadge><p>Los mensajes directos llegan a la bandeja del equipo.</p></>
          : <><StatusBadge tone={worst}>{worst === "error" ? "Requiere acción" : "Requiere atención"}</StatusBadge><p>{worst === "error" ? "Una cuenta perdió el acceso: sus mensajes nuevos no llegan hasta que la reconectes." : "Revisá el acceso de la cuenta para que los mensajes sigan llegando."}</p></>}
    </div>}

    {busy === "connect" && <ConnectionNotice tone="progress" title="Abriendo Instagram…"><p>Te llevamos a Instagram para que autorices la cuenta.</p></ConnectionNotice>}
    {busy === "refresh" && <ConnectionNotice tone="progress" title="Renovando el acceso…" />}
    {!busy && notice?.kind === "success" && <ConnectionNotice key={notice.title} tone="success" title={notice.title} focus><p>{notice.text}</p></ConnectionNotice>}
    {!busy && notice?.kind === "error" && <ConnectionErrorNotice key="error" error={notice.error} channel="instagram" focus />}

    {connections.length > 0 && <ul aria-label="Cuentas de Instagram conectadas" className="channel-accounts">
      {connections.map(connection => {
        const state = token(connection);
        const name = connection.username ? `@${connection.username}` : connection.display_name;
        const usable = connection.token_status === "VALID" || connection.token_status === "EXPIRING";
        return <li key={connection.id} className="channel-account">
          <AccountAvatar name={connection.username || connection.display_name} channel="instagram" />
          <div className="channel-account-main">
            <p className="channel-account-name">{name}</p>
            <p className="channel-account-meta">
              {connection.username && connection.display_name && <span>{connection.display_name}</span>}
              {connection.expires_at && <span>Acceso vigente hasta el <time dateTime={connection.expires_at}>{formatDate(connection.expires_at)}</time></span>}
            </p>
            {state.help && <p className="channel-account-help">{state.help}</p>}
            {usable && <ChannelAiMode channel="INSTAGRAM_DM" />}
          </div>
          <div className="channel-account-side">
            {state.tone !== "ok" && <StatusBadge tone={state.tone}>{state.label}</StatusBadge>}
            <div className="channel-account-actions">
              {usable
                ? <button type="button" disabled={!!busy} onClick={() => void refresh(connection)} className="channel-btn" data-variant="secondary">Renovar acceso</button>
                : config?.enabled && <button type="button" disabled={!!busy} onClick={() => setConfirm(true)} className="channel-btn" data-variant="primary">Reconectar</button>}
            </div>
          </div>
        </li>;
      })}
    </ul>}

    <div className="channel-footer">
      {config?.enabled && <button type="button" disabled={!!busy} onClick={() => setConfirm(true)} className="channel-btn" data-variant={connections.length ? "secondary" : "primary"}>{connections.length ? "Conectar otra cuenta" : "Conectar Instagram"}</button>}
      <ChannelHelp channel="instagram" />
    </div>
    <SettingsConfirmation open={confirm} title="¿Conectar Instagram?" before={connections.length ? "Cuenta configurada" : "Sin cuenta conectada"} after="La cuenta profesional que autorices en Instagram podrá recibir y responder mensajes desde EverProp." busy={busy === "connect"} onCancel={() => setConfirm(false)} onConfirm={() => void start()}
      channel={{ icon: <InstagramLogo className="size-6" />, confirmLabel: "Ir a Instagram", description: "Te llevamos a Instagram para que inicies sesión con la cuenta profesional de la inmobiliaria.", notes: ["Entrá con la cuenta de la inmobiliaria, no con una personal.", "Aceptá los permisos de perfil y de mensajes.", "Al terminar volvés a EverProp y te mostramos el resultado."] }} />
  </section>;
}
