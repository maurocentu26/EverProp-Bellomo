"use client";

import { useCallback, useEffect, useRef, useState } from "react";
import { FileText, Send, X } from "lucide-react";
import "./chat-widget.css";
import { chatStorageKey, dropToken, loadToken, pickStore, saveToken } from "@/lib/chat-session";
import { PROJECT_PATH, readChatHost } from "@/lib/chat-host";
import { ChatRichContent, type ChatProjectCard } from "./ChatRichContent";

type WidgetMedia = { kind: string; name: string; mime: string; size: number; url: string };
type WidgetMessage = { sequence: number; from: "visitor" | "assistant" | "advisor"; text: string | null; at: string; media?: WidgetMedia | null; rich?: { projects: ChatProjectCard[] } | null };
type RichUpdate = { sequence: number; rich: NonNullable<WidgetMessage["rich"]> | null };
type MessageFeed = { data: WidgetMessage[]; next_after: number; rich_updates?: RichUpdate[] };
type Pending = { clientId: string; text: string; failed: boolean; pagePath: string | null };
type Store = ReturnType<typeof pickStore>;
// boot: not mounted yet (server and first client render match) · restoring: a saved session is loading its history.
type Phase = "boot" | "restoring" | "ready" | "expired";

const RICH_REFRESH_LIMIT = 20;
const TENANT_HEADER = process.env.NODE_ENV === "development" ? process.env.NEXT_PUBLIC_EVERPROP_TENANT || "bellomo" : null;

async function call<T>(path: string, init: RequestInit & { token?: string | null } = {}): Promise<{ status: number; body: T | null }> {
  const headers = new Headers({ Accept: "application/json" });
  if (init.body) headers.set("Content-Type", "application/json");
  if (init.token) headers.set("Authorization", `Bearer ${init.token}`);
  if (TENANT_HEADER) headers.set("X-Everprop-Tenant", TENANT_HEADER);
  const response = await fetch(path, { ...init, headers, credentials: "omit", cache: "no-store", signal: AbortSignal.timeout(10_000) });
  return { status: response.status, body: (await response.json().catch(() => null)) as T | null };
}

/**
 * Visitor chat. Anonymous: the session token only grants access to this one conversation.
 * Messages are durable on the server before they show up; retries reuse the same client id.
 */
export function ChatWidget({ widgetId, title = "Bellomito", embedded = false, framed = false }: { widgetId: string; title?: string; embedded?: boolean; framed?: boolean }) {
  const [token, setToken] = useState<string | null>(null);
  const [phase, setPhase] = useState<Phase>("boot");
  const [persistent, setPersistent] = useState(true);
  const [loadFailed, setLoadFailed] = useState(false);
  const store = useRef<Store>(null);
  const [messages, setMessages] = useState<WidgetMessage[]>([]);
  const [pending, setPending] = useState<Pending[]>([]);
  const [draft, setDraft] = useState("");
  const [hostOrigin, setHostOrigin] = useState<string>();
  const [error, setError] = useState("");
  const lastSequence = useRef(0);
  const displayedRich = useRef(new Set<number>());
  const pendingPoll = useRef<{ token: string; response: ReturnType<typeof call<MessageFeed>> } | null>(null);
  const sessionPromise = useRef<Promise<string | null> | null>(null);
  const bottom = useRef<HTMLLIElement>(null);
  const textarea = useRef<HTMLTextAreaElement>(null);
  const key = chatStorageKey(widgetId);

  // Read storage after mount only, so the server and the first client render show the same "loading" markup.
  useEffect(() => {
    const local = () => window.localStorage;
    store.current = pickStore([local, () => window.sessionStorage]);
    let legacy: Store = null;
    try { legacy = window.sessionStorage; } catch { /* blocked */ }
    let isLocal = false;
    try { isLocal = store.current !== null && store.current === window.localStorage; } catch { /* blocked */ }
    const saved = loadToken(store.current, key, Date.now(), legacy);
    setPersistent(isLocal);
    setToken(saved.token);
    setPhase(saved.token ? "restoring" : saved.expired ? "expired" : "ready");
  }, [key]);

  useEffect(() => { void readChatHost().then((host) => setHostOrigin(host?.origin)); }, []);

  const startSession = useCallback(async (): Promise<string | null> => {
    const response = await call<{ data: { token: string; expires_at?: string } }>("/api/v1/public/chat/sessions", {
      method: "POST", body: JSON.stringify({ widget_id: widgetId }),
    }).catch(() => null);
    if (!response || response.status !== 201 || !response.body) {
      setError(response?.status === 429 ? "Demasiados intentos. Probá en un minuto." : "El chat no está disponible en este momento.");
      return null;
    }
    const expiresAt = Date.parse(response.body.data.expires_at ?? "");
    saveToken(store.current, key, response.body.data.token, Number.isNaN(expiresAt) ? undefined : expiresAt);
    setToken(response.body.data.token);
    setPhase("ready");
    setError("");
    return response.body.data.token;
  }, [widgetId, key]);

  // Expired or revoked: say so instead of showing the welcome as if there had never been a conversation.
  const expire = useCallback((failed: string) => {
    dropToken(store.current, key, failed); setToken(null); sessionPromise.current = null; lastSequence.current = 0; setMessages([]);
    displayedRich.current.clear(); pendingPoll.current = null;
    setLoadFailed(false); setPhase("expired");
  }, [key]);

  const poll = useCallback(async () => {
    if (!token) return;
    const inflight = pendingPoll.current;
    if (inflight?.token === token) {
      await inflight.response.catch(() => null);
      return;
    }
    const query = new URLSearchParams({ after: String(lastSequence.current) });
    for (const sequence of Array.from(displayedRich.current).slice(0, RICH_REFRESH_LIMIT)) {
      query.append("rich_sequences[]", String(sequence));
    }
    const pending = { token, response: call<MessageFeed>(`/api/v1/public/chat/messages?${query}`, { token }) };
    pendingPoll.current = pending;
    const response = await pending.response.catch(() => null);
    if (pendingPoll.current !== pending) return;
    pendingPoll.current = null;
    if (response?.status === 401) { expire(token); return; }
    if (!response || response.status !== 200) {
      // Network or server trouble: keep the session and retry, but never leave "Cargando…" up forever.
      setLoadFailed(true); setPhase((current) => current === "restoring" ? "ready" : current);
      return;
    }
    setLoadFailed(false);
    setPhase((current) => current === "restoring" ? "ready" : current);
    const fresh = response.body?.data ?? [];
    // The server holds the cursor back behind replies that are not visible yet, so none is skipped.
    if (typeof response.body?.next_after === "number") lastSequence.current = response.body.next_after;
    const updates = response.body?.rich_updates ?? [];
    for (const message of fresh) {
      if (message.rich?.projects.length) displayedRich.current.add(message.sequence);
      else displayedRich.current.delete(message.sequence);
    }
    for (const update of updates) {
      // Move checked cards to the tail so long conversations rotate through bounded batches.
      displayedRich.current.delete(update.sequence);
      if (update.rich?.projects.length) displayedRich.current.add(update.sequence);
    }
    if (fresh.length > 0 || updates.length > 0) {
      setMessages((current) => {
        const bySequence = new Map([...current, ...fresh].map((message) => [message.sequence, message]));
        for (const { sequence, rich } of updates) {
          const message = bySequence.get(sequence);
          if (message) bySequence.set(sequence, { ...message, rich });
        }
        return [...bySequence.values()].sort((a, b) => a.sequence - b.sequence);
      });
    }
  }, [token, expire]);

  useEffect(() => {
    void poll();
    const timer = window.setInterval(() => void poll(), 3000);
    return () => window.clearInterval(timer);
  }, [poll]);

  useEffect(() => { bottom.current?.scrollIntoView({ block: "end" }); }, [messages.length, pending.length]);

  // Keyboard users are inside the iframe after opening it; Escape must reach the host page loader,
  // which only accepts this message from its own iframe and origin. The message carries no data.
  useEffect(() => {
    if (window.parent === window) return;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape" && !document.querySelector("dialog[open]")) window.parent.postMessage({ type: "eversys:close" }, "*");
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);

  async function deliver(item: Pending) {
    // Concurrent first messages share one session instead of creating two conversations.
    sessionPromise.current ??= token ? Promise.resolve(token) : startSession();
    const active = await sessionPromise.current;
    if (!active) sessionPromise.current = null;
    if (!active) { setPending((list) => list.map((p) => p.clientId === item.clientId ? { ...p, failed: true } : p)); return; }
    const response = await call("/api/v1/public/chat/messages", {
      method: "POST", token: active, body: JSON.stringify({ client_message_id: item.clientId, text: item.text, page_path: item.pagePath }),
    }).catch(() => null);
    if (response?.status === 401) {
      // The session ran out before the poll noticed: show it, and the retry opens a new conversation.
      expire(active);
      setPending((list) => list.map((p) => p.clientId === item.clientId ? { ...p, failed: true } : p));
      return;
    }
    if (response && (response.status === 201 || response.status === 200)) {
      await poll();
      setPending((list) => list.filter((p) => p.clientId !== item.clientId));
    } else {
      setPending((list) => list.map((p) => p.clientId === item.clientId ? { ...p, failed: true } : p));
    }
  }

  function submit(event: React.FormEvent) {
    event.preventDefault();
    const text = draft.trim();
    if (!text) return;
    const item = { clientId: crypto.randomUUID(), text, failed: false, pagePath: null };
    setPending((list) => [...list, item]);
    setDraft("");
    void readChatHost().then((host) => {
      const contextual = { ...item, pagePath: host?.pagePath ?? null };
      if (host) setHostOrigin(host.origin);
      setPending((list) => list.map((entry) => entry.clientId === item.clientId ? contextual : entry));
      return deliver(contextual);
    });
  }

  return (
    <section className="bellomo-chat" data-embedded={embedded || undefined} aria-label={title}>
      <header className="bellomo-chat__header">
        <div className="bellomo-chat__identity">
          <span className="bellomo-chat__mark" aria-hidden="true" />
          <div className="bellomo-chat__heading">
            {embedded ? <h2>{title}</h2> : <h1>{title}</h1>}
            {/* Automatic replies are labelled per message, even when advisers share this channel. */}
            <p>Te respondemos por este chat. Las respuestas automáticas dicen «Asistente virtual».</p>
          </div>
        </div>
        {framed && <button type="button" className="bellomo-chat__close" aria-label="Cerrar chat"
          onClick={() => window.parent.postMessage({ type: "eversys:close" }, "*")}>
          <X size={22} aria-hidden />
        </button>}
      </header>
      {!persistent && phase !== "boot" && (
        <p className="bellomo-chat__storage">Este navegador no guarda el chat: si cerrás la página, no vas a poder retomar esta conversación.</p>
      )}
      {loadFailed && <p role="status" className="bellomo-chat__notice bellomo-chat__notice--warning">No pudimos cargar tus mensajes. Seguimos intentando…</p>}
      {error && <p role="alert" className="bellomo-chat__notice bellomo-chat__notice--error">{error}</p>}
      <div className="bellomo-chat__history">
        <ol aria-label="Mensajes" aria-live="polite" role="list" className="bellomo-chat__messages">
          {phase === "expired" && (
            <li className="bellomo-chat__notice--warning bellomo-chat__empty">Tu conversación anterior venció. Si escribís, empezás una nueva.</li>
          )}
          {messages.length === 0 && pending.length === 0 && (phase === "boot" || phase === "restoring") && (
            <li className="bellomo-chat__empty">Cargando tu conversación…</li>
          )}
          {messages.length === 0 && pending.length === 0 && phase === "ready" && (
            <li className="bellomo-chat__empty">¡Hola! ¿Qué proyecto o zona te interesa?</li>
          )}
          {messages.map((m) => (
            <li key={m.sequence} className="bellomo-chat__message" data-visitor={m.from === "visitor" || undefined}>
              <div className={m.rich?.projects.length ? "bellomo-chat__bubble bellomo-chat__bubble--wide" : "bellomo-chat__bubble"}>
                {m.from !== "visitor" && <p className="bellomo-chat__author">{m.from === "advisor" ? "Asesor" : "Asistente virtual"}</p>}
                {m.media && token && <MediaFile media={m.media} token={token} />}
                {m.text && <p className="whitespace-pre-wrap break-words">{m.text}</p>}
                {m.from === "assistant" && m.rich && <ChatRichContent key={m.rich.projects.map((project) => project.id).join(",")} projects={m.rich.projects} hostOrigin={hostOrigin}
                  onNavigate={(path) => {
                    if (hostOrigin && PROJECT_PATH.test(path)) window.parent.postMessage({ type: "eversys:navigate", path }, hostOrigin);
                  }}
                  onAction={(action, project) => {
                    setDraft(action === "visit"
                      ? `Quiero solicitar una visita a ${project.name}.`
                      : `¿Me pueden contactar por WhatsApp para consultar por ${project.name}?`);
                    textarea.current?.focus();
                  }} />}
              </div>
            </li>
          ))}
          {pending.map((p) => (
            <li key={p.clientId} className="bellomo-chat__message" data-visitor>
              <div className="bellomo-chat__bubble bellomo-chat__bubble--pending">
                <p className="whitespace-pre-wrap break-words">{p.text}</p>
                {p.failed ? (
                  <button type="button" onClick={() => { setPending((list) => list.map((x) => x.clientId === p.clientId ? { ...x, failed: false } : x)); void deliver(p); }}
                    className="bellomo-chat__retry">No se envió · Reintentar</button>
                ) : <p className="bellomo-chat__delivery">Enviando…</p>}
              </div>
            </li>
          ))}
          <li ref={bottom} aria-hidden className="bellomo-chat__end" />
        </ol>
      </div>
      <form onSubmit={submit} className="bellomo-chat__composer">
        <label htmlFor="widget-message" className="sr-only">Tu mensaje</label>
        <textarea id="widget-message" ref={textarea} value={draft} rows={2} maxLength={2000} onChange={(e) => setDraft(e.target.value)}
          onKeyDown={(e) => {
            if (e.key !== "Enter" || e.shiftKey || e.nativeEvent.isComposing || e.nativeEvent.keyCode === 229) return;
            e.preventDefault();
            submit(e);
          }}
          className="bellomo-chat__input" placeholder="Escribí tu consulta…" />
        <button type="submit" disabled={draft.trim() === ""} aria-label="Enviar" className="bellomo-chat__send">
          <Send size={20} aria-hidden />
          <span className="bellomo-chat__send-label">Enviar</span>
        </button>
      </form>
    </section>
  );
}

/**
 * Files need the visitor's bearer token, which never goes in a URL: fetched here and shown from a blob URL.
 * A PDF opens in a new tab from that blob.
 */
function MediaFile({ media, token }: { media: WidgetMedia; token: string }) {
  const [url, setUrl] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);
  useEffect(() => {
    let objectUrl: string | null = null;
    let alive = true;
    const headers = new Headers({ Authorization: `Bearer ${token}` });
    if (TENANT_HEADER) headers.set("X-Everprop-Tenant", TENANT_HEADER);
    fetch(media.url, { headers, credentials: "omit", cache: "no-store", signal: AbortSignal.timeout(20_000) })
      .then((r) => (r.ok ? r.blob() : Promise.reject(new Error(String(r.status)))))
      .then((blob) => { objectUrl = URL.createObjectURL(blob); if (alive) setUrl(objectUrl); })
      .catch(() => { if (alive) setFailed(true); });
    return () => { alive = false; if (objectUrl) URL.revokeObjectURL(objectUrl); };
  }, [media.url, token]);

  if (failed) return <p className="bellomo-chat__delivery">No se pudo cargar el archivo.</p>;
  if (media.kind === "IMAGE") {
    return url
      // eslint-disable-next-line @next/next/no-img-element -- blob of an authorized file
      ? <a href={url} target="_blank" rel="noopener noreferrer" className="bellomo-chat__photo"><img src={url} alt={media.name} /></a>
      : <div className="bellomo-chat__photo-placeholder" role="img" aria-label="Cargando foto" />;
  }
  return (
    <a href={url ?? undefined} target="_blank" rel="noopener noreferrer" download={media.name} aria-disabled={!url}
      className="bellomo-chat__file">
      <FileText className="h-6 w-6 shrink-0" aria-hidden />
      <span className="min-w-0">
        <span className="block truncate font-semibold">{media.name}</span>
        <span className="block text-xs text-[var(--chat-muted)]">{url ? "PDF · tocá para abrir" : "Preparando PDF…"}</span>
      </span>
    </a>
  );
}
