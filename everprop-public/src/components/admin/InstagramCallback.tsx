"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { apiFetch } from "@/lib/everprop-api";
import { AccountAvatar, BackToSettings, ConnectionErrorNotice, ConnectionNotice, InstagramLogo, StatusBadge } from "./ChannelUi";

type Account = { id?: string; username: string; display_name?: string | null };
type Result = { kind: "progress" } | { kind: "success"; account: Account; again: boolean } | { kind: "cancelled" } | { kind: "invalid" } | { kind: "error"; error: unknown };
const endpoint = "/api/v1/admin/integrations/instagram";

/** Instagram Login returns here. EVP-361: same single POST of the one-use code, with a clear result screen. */
export function InstagramCallback() {
  const started = useRef(false);
  const [result, setResult] = useState<Result>({ kind: "progress" });

  useEffect(() => {
    if (started.current) return;
    started.current = true;
    const params = new URLSearchParams(window.location.search);
    // Remove the one-use code before rendering links; never put it in storage or subsequent navigation.
    window.history.replaceState(null, "", window.location.pathname);
    const state = params.get("state");
    const code = params.get("code");
    const cancelled = params.has("error");
    const incomplete = !state || (!code && !cancelled);
    // Read-only, before the code is used: only tells «connected» from «reconnected». A failure here changes nothing.
    const before = incomplete || cancelled ? Promise.resolve([]) : apiFetch<{ data: { connections: Account[] } }>(`${endpoint}/config`, { signal: AbortSignal.timeout(8_000) }).then(({ data }) => data.connections, () => []);
    void before.then(existing => (incomplete ? Promise.reject(new Error("Incomplete callback")) : apiFetch<{ data: Account }>(`${endpoint}/connect`, {
      method: "POST", body: JSON.stringify({ state, ...(cancelled ? { error: "access_denied" } : { code }) }), signal: AbortSignal.timeout(45_000),
    })).then(({ data }) => setResult(cancelled ? { kind: "cancelled" } : { kind: "success", account: data, again: existing.some(item => item.username === data.username) }))
      .catch(error => setResult(incomplete ? { kind: "invalid" } : cancelled ? { kind: "cancelled" } : { kind: "error", error })));
  }, []);

  const done = result.kind !== "progress";
  const success = result.kind === "success";
  const stoppedAtStart = result.kind === "cancelled" || result.kind === "invalid";
  return <main className="channel-callback admin-workspace">
    <div className="channel-callback-card">
      <header className="channel-callback-head">
        <span className="settings-saas-icon settings-icon-instagram" aria-hidden="true"><InstagramLogo className="size-6" /></span>
        <div><p className="channel-callback-eyebrow">Configuración · Canales</p><h1>Conectar Instagram</h1></div>
      </header>
      <ol className="channel-steps" aria-label="Pasos de la conexión">
        <li data-done={!stoppedAtStart || undefined} aria-current={stoppedAtStart ? "step" : undefined}>Autorizar en Instagram</li>
        <li data-done={success || undefined} aria-current={result.kind === "progress" || result.kind === "error" ? "step" : undefined}>Confirmar en EverProp</li>
        <li data-done={success || undefined} aria-current={success ? "step" : undefined}>Listo</li>
      </ol>

      {result.kind === "progress" && <ConnectionNotice tone="progress" heading title="Completando la conexión con Instagram…"><p>Estamos confirmando el acceso con Meta. Puede tardar unos segundos; no cierres esta pestaña.</p></ConnectionNotice>}
      {result.kind === "success" && <>
        <ConnectionNotice tone="success" heading focus title={result.again ? "Cuenta reconectada" : "Instagram conectado"}>
          <p>{result.again ? "La cuenta ya estaba conectada: renovamos su acceso." : "La cuenta quedó vinculada a la inmobiliaria."}</p>
        </ConnectionNotice>
        <div className="channel-account" data-standalone="true">
          <AccountAvatar name={result.account.username} channel="instagram" />
          <div className="channel-account-main">
            <p className="channel-account-name">@{result.account.username}</p>
            {result.account.display_name && <p className="channel-account-meta"><span>{result.account.display_name}</span></p>}
          </div>
          <div className="channel-account-side"><StatusBadge tone="ok">Conectada</StatusBadge></div>
        </div>
        <section className="channel-next" aria-labelledby="instagram-next">
          <h2 id="instagram-next">Qué pasa ahora</h2>
          <ul>
            <li>Los mensajes directos nuevos llegan a la bandeja de Conversaciones.</li>
            <li>El asistente atiende según el modo de IA elegido para Instagram en Configuración › Inteligencia artificial.</li>
            <li>El acceso se renueva solo. Si vence o se retira, la tarjeta de Instagram te avisa.</li>
          </ul>
        </section>
      </>}
      {result.kind === "cancelled" && <ConnectionNotice tone="info" heading focus title="No se conectó nada"><p>Cancelaste el permiso en Instagram. Tu configuración sigue igual; podés volver a intentarlo desde Configuración.</p></ConnectionNotice>}
      {result.kind === "invalid" && <ConnectionNotice tone="error" heading focus title="El enlace de conexión está incompleto"><p>Faltan datos de Instagram para terminar. Iniciá la conexión de nuevo desde Configuración.</p></ConnectionNotice>}
      {result.kind === "error" && <ConnectionErrorNotice error={result.error} channel="instagram" heading focus />}

      <div className="channel-callback-actions">
        {result.kind === "success" && <Link href="/admin/conversaciones" className="channel-btn" data-variant="primary">Ir a Conversaciones</Link>}
        <BackToSettings anchor="instagram" primary={done && result.kind !== "success"} />
      </div>
    </div>
  </main>;
}
