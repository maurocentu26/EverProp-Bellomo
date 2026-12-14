"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";
import { apiFetch } from "@/lib/everprop-api";

type Page = { id: string; name: string };
const endpoint = "/api/v1/admin/integrations/messenger";

/** EVP-245: Facebook Login for Business returns here; the admin confirms one Page (name and ID) before connecting. */
export function MessengerCallback() {
  const started = useRef(false);
  const [state, setState] = useState<string | null>(null);
  const [pages, setPages] = useState<Page[]>([]);
  const [selected, setSelected] = useState("");
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("Consultando tus Páginas de Facebook…");

  useEffect(() => {
    if (started.current) return;
    started.current = true;
    const params = new URLSearchParams(window.location.search);
    // Remove the one-use code before rendering links; never put it in storage or subsequent navigation.
    window.history.replaceState(null, "", window.location.pathname);
    const value = params.get("state");
    const code = params.get("code");
    const cancelled = params.has("error");
    const operation = !value || (!code && !cancelled) ? Promise.reject(new Error("Incomplete callback")) : apiFetch<{ data: { pages: Page[] } }>(`${endpoint}/pages`, {
      method: "POST", body: JSON.stringify({ state: value, ...(cancelled ? { error: "access_denied" } : { code }) }), signal: AbortSignal.timeout(45_000),
    });
    operation.then(({ data }) => {
      setState(value); setPages(data.pages); setSelected(data.pages.length === 1 ? data.pages[0].id : "");
      setMessage("Elegí la Página que vas a conectar. Revisá el nombre y el ID antes de confirmar.");
    }).catch(() => setMessage(cancelled ? "No se conectó la Página de Facebook. Podés volver a intentarlo desde Configuración." : "No pudimos obtener tus Páginas. Revisá en Configuración y volvé a iniciar la conexión."));
  }, []);

  async function connect() {
    const page = pages.find(item => item.id === selected);
    if (!state || !page) return;
    setBusy(true);
    try {
      await apiFetch(`${endpoint}/connect`, { method: "POST", body: JSON.stringify({ state, page_id: page.id }), signal: AbortSignal.timeout(45_000) });
      setMessage(`Página conectada: ${page.name}. Ya podés recibir y responder sus mensajes desde EverProp.`);
    } catch {
      setMessage("No pudimos conectar la Página. Revisá en Configuración; si no aparece conectada, volvé a iniciar la conexión.");
    } finally { setPages([]); setState(null); setBusy(false); }
  }

  return <main className="mx-auto max-w-xl space-y-4 p-6">
    <h1 className="text-2xl font-bold">Conectar Facebook Messenger</h1>
    <p role="status">{busy ? "Conectando la Página…" : message}</p>
    {pages.length > 0 && <fieldset className="space-y-2 rounded-xl border border-border p-3">
      <legend className="px-1 text-sm font-semibold">Páginas que administrás</legend>
      {pages.map(page => <label key={page.id} className="flex min-h-11 items-center gap-3 text-sm">
        <input type="radio" name="page" value={page.id} checked={selected === page.id} disabled={busy} onChange={() => setSelected(page.id)} />
        <span className="break-words"><span className="font-semibold">{page.name}</span> <span className="text-muted-foreground">· ID {page.id}</span></span>
      </label>)}
      <button type="button" disabled={busy || !selected} onClick={() => void connect()} className="min-h-11 rounded-xl bg-blue-600 px-4 text-sm font-semibold text-white disabled:opacity-50">Conectar esta Página</button>
    </fieldset>}
    <Link href="/admin/settings#messenger" className="inline-flex min-h-11 items-center rounded-xl border border-border px-4 font-semibold">Volver a Configuración</Link>
  </main>;
}
