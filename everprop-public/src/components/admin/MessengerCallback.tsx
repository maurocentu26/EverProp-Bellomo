"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { apiFetch } from "@/lib/everprop-api";
import { AccountAvatar, BackToSettings, ConnectionErrorNotice, ConnectionNotice, MessengerLogo, StatusBadge } from "./ChannelUi";

type Page = { id: string; name: string };
type Step = { kind: "loading" } | { kind: "choose" } | { kind: "connecting" } | { kind: "success"; page: Page; again: boolean }
  | { kind: "cancelled" } | { kind: "invalid" } | { kind: "error"; error: unknown; during: "pages" | "connect" };
const endpoint = "/api/v1/admin/integrations/messenger";

/** EVP-245: Facebook Login for Business returns here; the admin confirms one Page (name and ID) before connecting. */
export function MessengerCallback() {
  const started = useRef(false);
  const [state, setState] = useState<string | null>(null);
  const [pages, setPages] = useState<Page[]>([]);
  const [connectedIds, setConnectedIds] = useState<string[]>([]);
  const [selected, setSelected] = useState("");
  const [step, setStep] = useState<Step>({ kind: "loading" });

  useEffect(() => {
    if (started.current) return;
    started.current = true;
    const params = new URLSearchParams(window.location.search);
    // Remove the one-use code before rendering links; never put it in storage or subsequent navigation.
    window.history.replaceState(null, "", window.location.pathname);
    const value = params.get("state");
    const code = params.get("code");
    const cancelled = params.has("error");
    const incomplete = !value || (!code && !cancelled);
    const operation = incomplete ? Promise.reject(new Error("Incomplete callback")) : apiFetch<{ data: { pages: Page[] } }>(`${endpoint}/pages`, {
      method: "POST", body: JSON.stringify({ state: value, ...(cancelled ? { error: "access_denied" } : { code }) }), signal: AbortSignal.timeout(45_000),
    });
    operation.then(({ data }) => {
      if (cancelled) { setStep({ kind: "cancelled" }); return; }
      setState(value); setPages(data.pages); setSelected(data.pages.length === 1 ? data.pages[0].id : "");
      setStep({ kind: "choose" });
    }).catch(error => setStep(incomplete ? { kind: "invalid" } : cancelled ? { kind: "cancelled" } : { kind: "error", error, during: "pages" }));
    if (incomplete) return;
    // Read-only, only to mark the Pages that are already connected. A failure here changes nothing.
    apiFetch<{ data: { connections: { page_id: string; status: string }[] } }>(`${endpoint}/config`)
      .then(({ data }) => setConnectedIds(data.connections.filter(item => item.status === "ACTIVE").map(item => item.page_id)))
      .catch(() => {});
  }, []);

  async function connect() {
    const page = pages.find(item => item.id === selected);
    if (!state || !page) return;
    setStep({ kind: "connecting" });
    try {
      await apiFetch(`${endpoint}/connect`, { method: "POST", body: JSON.stringify({ state, page_id: page.id }), signal: AbortSignal.timeout(45_000) });
      setStep({ kind: "success", page, again: connectedIds.includes(page.id) });
    } catch (error) {
      setStep({ kind: "error", error, during: "connect" });
    } finally { setPages([]); setState(null); }
  }

  const choosing = step.kind === "choose" || step.kind === "connecting";
  const authorized = !["loading", "invalid", "cancelled"].includes(step.kind) && !(step.kind === "error" && step.during === "pages");
  const finished = !["loading", "choose", "connecting"].includes(step.kind);
  return <main className="channel-callback admin-workspace">
    <div className="channel-callback-card">
      <header className="channel-callback-head">
        <span className="settings-saas-icon settings-icon-messenger" aria-hidden="true"><MessengerLogo className="size-6" /></span>
        <div><p className="channel-callback-eyebrow">Configuración · Canales</p><h1>Conectar Facebook Messenger</h1></div>
      </header>
      <ol className="channel-steps" aria-label="Pasos de la conexión">
        <li data-done={authorized || undefined} aria-current={!authorized ? "step" : undefined}>Autorizar en Facebook</li>
        <li data-done={step.kind === "success" || undefined} aria-current={choosing || (step.kind === "error" && step.during === "connect") ? "step" : undefined}>Elegir la Página</li>
        <li data-done={step.kind === "success" || undefined} aria-current={step.kind === "success" ? "step" : undefined}>Listo</li>
      </ol>

      {step.kind === "loading" && <ConnectionNotice tone="progress" heading title="Consultando tus Páginas de Facebook…"><p>Estamos confirmando el acceso con Meta. No cierres esta pestaña.</p></ConnectionNotice>}
      {choosing && <fieldset className="channel-pages" disabled={step.kind === "connecting"}>
        <legend>Páginas que administrás</legend>
        <p className="channel-pages-hint">Elegí la Página que vas a conectar. Revisá el nombre y el ID antes de confirmar.</p>
        {pages.map(page => {
          const already = connectedIds.includes(page.id);
          return <label key={page.id} className="channel-page-option">
            <input type="radio" name="page" value={page.id} checked={selected === page.id} onChange={() => setSelected(page.id)} />
            <AccountAvatar name={page.name} channel="messenger" />
            <span className="channel-account-main">
              <span><span className="channel-account-name">{page.name}</span> <span className="channel-account-meta">· ID {page.id}</span></span>
              {already && <span><StatusBadge tone="ok">Ya conectada</StatusBadge></span>}
            </span>
          </label>;
        })}
        {connectedIds.includes(selected) && <p className="channel-pages-hint">Esa Página ya está conectada: al confirmar se renueva su acceso.</p>}
        {step.kind === "connecting"
          ? <ConnectionNotice tone="progress" title="Conectando la Página…" />
          : <button type="button" disabled={!selected} onClick={() => void connect()} className="channel-btn" data-variant="primary">Conectar esta Página</button>}
      </fieldset>}
      {step.kind === "success" && <>
        <ConnectionNotice tone="success" heading focus title={`Página conectada: ${step.page.name}`}>
          <p>{step.again ? "Ya estaba conectada: renovamos su acceso." : "La Página quedó vinculada a la inmobiliaria."}</p>
        </ConnectionNotice>
        <section className="channel-next" aria-labelledby="messenger-next">
          <h2 id="messenger-next">Qué pasa ahora</h2>
          <ul>
            <li>Los mensajes nuevos de la Página llegan a la bandeja de Conversaciones.</li>
            <li>El asistente atiende según el modo de IA elegido para Messenger en Configuración › Inteligencia artificial.</li>
            <li>Podés desconectarla cuando quieras desde la tarjeta de Messenger.</li>
          </ul>
        </section>
      </>}
      {step.kind === "cancelled" && <ConnectionNotice tone="info" heading focus title="No se conectó nada"><p>No se conectó la Página de Facebook. Tu configuración sigue igual; podés volver a intentarlo desde Configuración.</p></ConnectionNotice>}
      {step.kind === "invalid" && <ConnectionNotice tone="error" heading focus title="El enlace de conexión está incompleto"><p>Faltan datos de Facebook para terminar. Iniciá la conexión de nuevo desde Configuración.</p></ConnectionNotice>}
      {step.kind === "error" && <ConnectionErrorNotice error={step.error} channel="messenger" heading focus />}

      <div className="channel-callback-actions">
        {step.kind === "success" && <Link href="/admin/conversaciones" className="channel-btn" data-variant="primary">Ir a Conversaciones</Link>}
        <BackToSettings anchor="messenger" primary={finished && step.kind !== "success"} />
      </div>
    </div>
  </main>;
}
