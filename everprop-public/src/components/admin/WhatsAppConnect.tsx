"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { apiFetch, EverpropApiError } from "@/lib/everprop-api";
import { connectPayload, parseSignupMessage, type SignupSession } from "@/lib/whatsapp-signup";

import { Unplug } from "lucide-react";
import { isMockDataMode } from "@/lib/data-mode";
import { useCurrentSession } from "@/hooks/use-current-session";
import { SettingsConfirmation } from "./SettingsConfirmation";
import { AccountAvatar, ChannelAiMode, ChannelHelp, ConnectionNotice, StatusBadge, WhatsAppLogo, type NoticeTone } from "./ChannelUi";

type Connection = { id: string; status: "ACTIVE" | "DEGRADED" | "PENDING" | string; display_phone_number: string | null };
type Config = { enabled: boolean; app_id: string | null; config_id: string | null; graph_version: string; connections: Connection[] };
type Connected = { display_phone_number: string; state: "ACTIVE" | "REGISTRATION_PENDING" };
type State = "checking" | "hidden" | "unavailable" | "loading-sdk" | "ready" | "connecting" | "done" | "cancelled" | "error";

type FacebookSdk = {
  init(options: Record<string, unknown>): void;
  login(callback: (response: { authResponse?: { code?: string } | null }) => void, options: Record<string, unknown>): void;
};
declare global {
  interface Window { FB?: FacebookSdk; fbAsyncInit?: () => void }
}

/** Load Meta's SDK once, only for an admin who can actually connect (no third-party script for everyone else). */
function loadSdk(config: Config): Promise<FacebookSdk> {
  if (window.FB) return Promise.resolve(window.FB);
  return new Promise((resolve, reject) => {
    window.fbAsyncInit = () => {
      window.FB!.init({ appId: config.app_id, autoLogAppEvents: true, xfbml: false, version: config.graph_version });
      resolve(window.FB!);
    };
    const script = document.createElement("script");
    script.src = "https://connect.facebook.net/es_LA/sdk.js";
    script.async = true;
    script.crossOrigin = "anonymous";
    script.onerror = () => reject(new Error("sdk"));
    document.body.appendChild(script);
  });
}

/**
 * "Conectar WhatsApp" (Tech Provider W5). Meta's dialog returns a short-lived code (FB.login) and the
 * account ids (window message); both go to the backend at once, which verifies them with Meta.
 */
export function WhatsAppConnect() {
  const { user } = useCurrentSession();
  const mockWriter = ["TENANT_ADMIN", "SUPER_ADMIN"].includes(user?.apiRole || "") || (!user?.apiRole && user?.role === "ADMIN");
  const [connectConfirm, setConnectConfirm] = useState(false);
  const [state, setState] = useState<State>("checking");
  const [message, setMessage] = useState<{ tone: NoticeTone; title: string; text: string } | null>(null);
  const [connected, setConnected] = useState<Connected | null>(null);
  const [sdkReady, setSdkReady] = useState(false);
  const [connections, setConnections] = useState<Connection[]>([]);
  const [confirming, setConfirming] = useState<string | null>(null);
  const [disconnecting, setDisconnecting] = useState(false);

  const reloadConnections = useCallback(async () => {
    try {
      const { data } = await apiFetch<{ data: Config }>("/api/v1/admin/integrations/whatsapp/config");
      setConnections(data.connections ?? []);
    } catch { /* the list refreshes on the next visit */ }
  }, []);

  async function disconnect(id: string) {
    if (disconnecting || state === "hidden") return;
    setDisconnecting(true);
    try {
      if (isMockDataMode) setConnections(current => current.filter(item => item.id !== id));
      else await apiFetch(`/api/v1/admin/integrations/whatsapp/${encodeURIComponent(id)}/disconnect`, { method: "POST" });
      setMessage({ tone: "success", title: "WhatsApp desconectado", text: "Los mensajes de ese número ya no llegan a la bandeja. Las conversaciones anteriores quedan guardadas." });
      setConfirming(null);
      if (!isMockDataMode) await reloadConnections();
    } catch {
      setConfirming(null);
      setMessage({ tone: "error", title: "No pudimos desconectar", text: "El número sigue conectado. Volvé a intentarlo en unos segundos." });
    } finally {
      setDisconnecting(false);
    }
  }
  const config = useRef<Config | null>(null);
  const code = useRef<string | null>(null);
  const session = useRef<SignupSession | null>(null);
  const sent = useRef(false);

  const submit = useCallback(async () => {
    const body = connectPayload(code.current, session.current);
    if (!body || sent.current) return;
    sent.current = true;
    setState("connecting");
    try {
      const result = await apiFetch<{ data: Connected }>("/api/v1/admin/integrations/whatsapp/connect", { method: "POST", body: JSON.stringify(body) });
      setConnected(result.data);
      void reloadConnections();
      setState("done");
    } catch {
      setMessage({ tone: "error", title: "No pudimos conectar WhatsApp", text: "Meta no confirmó la cuenta o el número. Volvé a intentarlo; si sigue pasando, escribinos a soporte." });
      setState("error");
    } finally {
      code.current = null;
      session.current = null;
    }
  }, [reloadConnections]);

  useEffect(() => {
    if (isMockDataMode) {
      if (!mockWriter) { setState("hidden"); return; }
      setConnections([{ id: "sample-whatsapp", status: "ACTIVE", display_phone_number: "sample" }]);
      setSdkReady(true); setState("ready");
      return;
    }
    let alive = true;
    apiFetch<{ data: Config }>("/api/v1/admin/integrations/whatsapp/config")
      .then(async ({ data }) => {
        if (!alive) return;
        config.current = data;
        setConnections(data.connections ?? []);
        if (!data.enabled) { setState("unavailable"); return; }
        setState("loading-sdk");
        await loadSdk(data);
        if (alive) { setSdkReady(true); setState("ready"); }
      })
      .catch((error) => {
        if (!alive) return;
        // Without manageIntegrations the card is not shown at all.
        if (error instanceof EverpropApiError && [401, 403].includes(error.status)) { setState("hidden"); return; }
        setMessage({ tone: "error", title: "No pudimos cargar la conexión con Meta", text: "Recargá la página para volver a intentarlo." });
        setState("error");
      });

    function onMessage(event: MessageEvent) {
      const parsed = parseSignupMessage(event.origin, event.data);
      if (!parsed) return;
      if (parsed.kind === "finish") { session.current = parsed.session; void submit(); return; }
      code.current = null;
      session.current = null;
      setMessage(parsed.kind === "error" ? { tone: "error", title: "No pudimos completar la conexión", text: "Meta cortó el proceso antes de terminar. Volvé a intentarlo." } : { tone: "info", title: "No se conectó nada", text: "Cerraste la ventana de Meta antes de terminar. Tu configuración sigue igual." });
      setState(parsed.kind === "error" ? "error" : "cancelled");
    }
    window.addEventListener("message", onMessage);
    return () => { alive = false; window.removeEventListener("message", onMessage); };
  }, [submit, mockWriter]);

  // Straight from the click: the SDK is already loaded, so Meta's popup is not blocked.
  function start() {
    setConnectConfirm(false);
    if (isMockDataMode) { setConnections([{ id: "sample-whatsapp", status: "ACTIVE", display_phone_number: "sample" }]); setState("ready"); setMessage({ tone: "success", title: "Conexión guardada", text: "Datos de ejemplo: no se conectó ningún número real." }); return; }
    const sdk = window.FB;
    if (!sdk || !config.current?.config_id) return;
    code.current = null;
    session.current = null;
    sent.current = false;
    setMessage(null);
    setState("connecting");
    sdk.login((response) => {
      const received = response.authResponse?.code;
      if (!received) { setState((current) => (current === "connecting" ? "cancelled" : current)); return; }
      code.current = received;
      void submit();
    }, {
      config_id: config.current.config_id,
      response_type: "code",
      override_default_response_type: true,
      extras: { setup: {} },
    });
  }

  if (state === "hidden") return <section><h2>WhatsApp de la inmobiliaria</h2><p>Conecta los mensajes de la empresa con la bandeja del equipo.</p><p>Solo lectura. Tu cuenta no puede consultar esta conexión. Pedile el detalle a quien administra la inmobiliaria.</p></section>;


  const pending = connections.some(item => item.status !== "ACTIVE");
  const notice = state === "connecting"
    ? { tone: "progress" as const, title: "Conectando con Meta…", text: "Completá los pasos en la ventana de Meta. No cierres esta pestaña." }
    : state === "done" && connected
      ? connected.state === "ACTIVE"
        ? { tone: "success" as const, title: "WhatsApp conectado", text: "Los mensajes de ese número ya llegan a la bandeja del equipo." }
        : { tone: "warning" as const, title: "Número conectado, falta que Meta lo habilite", text: "Configurado. Meta todavía no habilitó el número. Volvé a conectar en unos minutos." }
      : message;

  return (
    <section className="channel-panel" aria-busy={["checking", "loading-sdk", "connecting"].includes(state) || disconnecting || undefined}>
      <h2>WhatsApp de la inmobiliaria</h2>
      {(state === "checking" || state === "loading-sdk") && <ConnectionNotice tone="progress" title={state === "checking" ? "Comprobando la conexión con WhatsApp…" : "Preparando la conexión con Meta…"} />}
      {!["checking", "loading-sdk"].includes(state) && !(state === "error" && !connections.length && !sdkReady) && <div className="channel-summary">
        {connections.length === 0
          ? <><StatusBadge tone="off">{state === "unavailable" ? "No habilitado" : "Sin conectar"}</StatusBadge><p>{state === "unavailable" ? "La conexión con WhatsApp todavía no está habilitada en este entorno." : "Conectá la cuenta de WhatsApp Business de la inmobiliaria para recibir y responder sus mensajes en la bandeja. Se abre una ventana de Meta donde elegís la cuenta y el número."}</p></>
          : pending
            ? <><StatusBadge tone="warn">Pendiente en Meta</StatusBadge><p>Meta todavía no habilitó el número: los mensajes van a llegar cuando termine.</p></>
            : <><StatusBadge tone="ok">Conectado</StatusBadge><p>Los mensajes del número llegan a la bandeja del equipo.{state === "unavailable" && " Conectar otro número no está habilitado en este entorno."}</p></>}
      </div>}
      {notice && <ConnectionNotice key={notice.title} tone={notice.tone} title={notice.title} focus={notice.tone !== "progress"}><p>{notice.text}</p></ConnectionNotice>}
      {connections.length > 0 && (
        <ul className="channel-accounts" aria-label="Números conectados">
          {connections.map((connection) => {
            const active = connection.status === "ACTIVE";
            return <li key={connection.id} className="channel-account">
              <AccountAvatar name="WhatsApp Business" channel="whatsapp" />
              <div className="channel-account-main">
                <p className="channel-account-name">Número de WhatsApp Business</p>
                {/* EVP-78: the phone number itself never renders in the panel. */}
                <p className="channel-account-meta"><span>{connection.display_phone_number ? "Configurado" : "Sin configurar"}</span></p>
                {!active && <p className="channel-account-help">Pendiente de habilitación en Meta. Volvé a conectar en unos minutos si no cambia.</p>}
                {active && <ChannelAiMode channel="WHATSAPP" />}
              </div>
              <div className="channel-account-side">
                {!active && <StatusBadge tone="warn">Pendiente en Meta</StatusBadge>}
                <div className="channel-account-actions">
                  <button type="button" disabled={disconnecting} onClick={() => setConfirming(connection.id)} className="channel-btn" data-variant="danger-outline">Desconectar</button>
                </div>
              </div>
            </li>;
          })}
        </ul>
      )}
      <div className="channel-footer">
        {["ready", "cancelled", "error", "done"].includes(state) && (
          <button type="button" onClick={() => setConnectConfirm(true)} disabled={!sdkReady} className="channel-btn" data-variant={state === "ready" && connections.length ? "secondary" : "primary"}>
            {state === "done" ? "Volver a conectar" : state === "ready" ? (connections.length ? "Conectar otro número" : "Conectar WhatsApp") : "Reintentar"}
          </button>
        )}
        <ChannelHelp channel="whatsapp" />
      </div>
      <SettingsConfirmation open={confirming !== null} title="¿Desconectar WhatsApp?" before="Conectado a la bandeja del equipo" after="Desconectado. El equipo dejará de recibir y enviar mensajes de esta cuenta." busy={disconnecting} onCancel={() => setConfirming(null)} onConfirm={() => { if (confirming) void disconnect(confirming); }}
        channel={{ destructive: true, icon: <Unplug className="size-6" />, confirmLabel: "Desconectar número", description: "El equipo deja de recibir y enviar mensajes de este número desde EverProp. Podés volver a conectarlo cuando quieras.", notes: ["Las conversaciones anteriores quedan en la bandeja.", "Afecta a todo el equipo de la inmobiliaria."] }} />
      <SettingsConfirmation open={connectConfirm} title="¿Conectar WhatsApp?" before={connections.length ? "Cuenta configurada" : "Sin configurar"} after="Cuenta que elijas en Meta conectada a la bandeja del equipo" busy={false} onCancel={() => setConnectConfirm(false)} onConfirm={start}
        channel={{ icon: <WhatsAppLogo className="size-6" />, confirmLabel: "Abrir Meta", description: "Se abre una ventana de Meta donde elegís la cuenta de WhatsApp Business y el número.", notes: ["Permití las ventanas emergentes de este sitio.", "No cierres la ventana de Meta hasta que termine."] }} />
    </section>
  );
}