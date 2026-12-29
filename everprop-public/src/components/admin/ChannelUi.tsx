import type { ReactNode } from "react";
import Link from "next/link";
import { AlertTriangle, CheckCircle2, CircleHelp, Info, Loader2, MessagesSquare, XCircle } from "lucide-react";
import { EverpropApiError } from "@/lib/everprop-api";
import { useChannelAiMode, type AiChannel, type AiMode } from "@/lib/channel-ai-modes";

/** EVP-361: shared pieces of the channel cards (Configuración) and of the Meta callback pages. Presentation only. */
export type ChannelKind = "whatsapp" | "instagram" | "messenger" | "webchat";
export type Tone = "ok" | "warn" | "error" | "off" | "info";
export type NoticeTone = "progress" | "success" | "warning" | "error" | "info";

export function InstagramLogo({ className = "size-5" }: { className?: string }) {
  return (
    <svg viewBox="0 0 24 24" className={className} aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round">
      <rect x="2.5" y="2.5" width="19" height="19" rx="5.5" />
      <circle cx="12" cy="12" r="4.2" />
      <circle cx="17.6" cy="6.4" r="1.1" fill="currentColor" stroke="none" />
    </svg>
  );
}

export function WhatsAppLogo({ className = "size-5" }: { className?: string }) {
  return (
    <svg viewBox="0 0 24 24" className={className} aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
      <path d="M20.5 11.7a8.5 8.5 0 0 1-12.5 7.5L3.5 20.5l1.4-4.3a8.5 8.5 0 1 1 15.6-4.5Z" />
      <path d="M9.3 8.8c.2-.4.4-.4.7-.4h.5c.2 0 .4.1.5.4l.7 1.7c.1.2.1.5-.1.7l-.5.6c-.1.1-.2.3-.1.5.4.8 1.2 1.6 2 2 .2.1.4 0 .5-.1l.6-.5c.2-.2.5-.2.7-.1l1.7.7c.3.1.4.3.4.5v.5c0 .3 0 .5-.4.7-.5.3-1.4.5-2.6.1-1.6-.5-3.4-2.1-4.2-3.7-.7-1.4-.5-2.5-.1-3.1Z" fill="currentColor" stroke="none" />
    </svg>
  );
}

export function MessengerLogo({ className = "size-5" }: { className?: string }) {
  return (
    <svg viewBox="0 0 24 24" className={className} aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
      <path d="M12 3C6.8 3 2.8 6.8 2.8 11.6c0 2.7 1.3 5.1 3.4 6.7V21l2.8-1.5c.9.3 2 .4 3 .4 5.2 0 9.2-3.8 9.2-8.3C21.2 6.8 17.2 3 12 3Z" />
      <path d="m7.8 13.7 3-3.2 2.1 1.7 3.2-2.2-3 3.3-2.1-1.7-3.2 2.1Z" fill="currentColor" stroke="none" />
    </svg>
  );
}

export function ChannelLogo({ channel, className }: { channel: ChannelKind; className?: string }) {
  if (channel === "instagram") return <InstagramLogo className={className} />;
  if (channel === "messenger") return <MessengerLogo className={className} />;
  if (channel === "whatsapp") return <WhatsAppLogo className={className} />;
  return <MessagesSquare className={className ?? "size-5"} aria-hidden="true" />;
}

/** Status pill: the word carries the meaning, the color and dot only reinforce it. */
export function StatusBadge({ tone, children }: { tone: Tone; children: ReactNode }) {
  return <span className="channel-badge" data-tone={tone}><span className="channel-badge-dot" aria-hidden="true" />{children}</span>;
}

/** No profile picture comes from the API (EVP-361 §5): initials with the channel's mark. */
export function AccountAvatar({ name, channel }: { name: string; channel: ChannelKind }) {
  const initials = name.replace(/^@/, "").split(/[\s._-]+/).filter(Boolean).slice(0, 2).map(part => part[0]?.toUpperCase()).join("") || "?";
  return (
    <span className="channel-avatar" aria-hidden="true">
      {initials}
      <span className={`channel-avatar-mark settings-icon-${channel === "webchat" ? "blue" : channel}`}><ChannelLogo channel={channel} className="size-3" /></span>
    </span>
  );
}

const noticeIcons = { progress: Loader2, success: CheckCircle2, warning: AlertTriangle, error: XCircle, info: Info };
// Stable identity: React calls it on mount only, so a re-render never steals the focus back (key the notice to re-run).
const focusOnMount = (node: HTMLElement | null) => node?.focus();

/** Result of a connection step. `focus` moves the focus to its title (after a redirect or when the trigger vanishes). */
export function ConnectionNotice({ tone, title, children, actions, focus = false, heading = false }: {
  tone: NoticeTone; title: string; children?: ReactNode; actions?: ReactNode; focus?: boolean; heading?: boolean;
}) {
  const Icon = noticeIcons[tone];
  const Title = heading ? "h2" : "p";
  return (
    <div className="channel-notice" data-tone={tone} role={tone === "error" ? "alert" : "status"} aria-busy={tone === "progress" || undefined}>
      <span className="channel-notice-icon" aria-hidden="true"><Icon className={tone === "progress" ? "size-5 animate-spin motion-reduce:animate-none" : "size-5"} /></span>
      <div className="channel-notice-body">
        <Title className="channel-notice-title" tabIndex={focus ? -1 : undefined} ref={focus ? focusOnMount : undefined}>{title}</Title>
        {children}
        {actions && <div className="channel-notice-actions">{actions}</div>}
      </div>
    </div>
  );
}

const modeLabels: Record<AiMode, string> = { AUTONOMOUS: "Respuestas automáticas", COPILOT: "Solo sugerencias (Copiloto)", DISABLED: "IA apagada" };

/** Read-only: the mode is changed in «Inteligencia artificial», which keeps its own confirmation and audit. */
export function ChannelAiMode({ channel }: { channel: AiChannel }) {
  const mode = useChannelAiMode(channel);
  if (!mode) return null;
  return <p className="channel-ai">IA en este canal: <strong>{modeLabels[mode]}</strong> · <a href="#ai">Cambiar</a></p>;
}

const help: Record<ChannelKind, string[]> = {
  instagram: [
    "Necesitás una cuenta profesional de Instagram (empresa o creador) y entrar con esa cuenta cuando Instagram lo pida.",
    "Aceptá los dos permisos: perfil y mensajes. Sin alguno de ellos la conexión no se completa.",
    "El acceso dura unos 60 días y se renueva solo. Si la tarjeta avisa que vence pronto, tocá «Renovar acceso» o volvé a conectar.",
    "Para desconectar la cuenta, quitá EverProp desde Instagram: Configuración › Apps y sitios web. Desde ese momento dejan de llegar sus mensajes.",
  ],
  messenger: [
    "Tenés que ser administrador de la Página de Facebook, con permiso para responder mensajes.",
    "Aceptá todos los permisos que pide Facebook y elegí la Página en el paso siguiente.",
    "Si una Página figura como «Acceso retirado», desconectala y volvé a conectarla.",
    "Desconectar corta los mensajes nuevos en EverProp; las conversaciones anteriores quedan en la bandeja.",
  ],
  whatsapp: [
    "Se abre una ventana de Meta donde elegís la cuenta de WhatsApp Business y el número. Permití las ventanas emergentes.",
    "Si Meta todavía no habilitó el número, la tarjeta lo muestra como pendiente: volvé a conectar en unos minutos.",
    "Desconectar corta los mensajes nuevos de ese número en la bandeja del equipo.",
  ],
  webchat: [
    "Es el chat que aparece en la web de la inmobiliaria; las conversaciones llegan a la misma bandeja.",
    "Lo activa el equipo de EverProp. Si figura sin activar, pedilo a soporte.",
  ],
};

/** Native disclosure: keyboard and screen readers work without extra code. */
export function ChannelHelp({ channel }: { channel: ChannelKind }) {
  return (
    <details className="channel-help">
      <summary><CircleHelp className="size-4" aria-hidden="true" />Ver ayuda</summary>
      <ul>
        {help[channel].map(item => <li key={item}>{item}</li>)}
        {channel !== "webchat" && <li>Hacelo desde una computadora: Meta abre su propia ventana de inicio de sesión.</li>}
      </ul>
    </details>
  );
}

type ErrorCopy = { tone: NoticeTone; title: string; cause: string; action: string };
const providerName = (channel: ChannelKind) => channel === "instagram" ? "Instagram" : channel === "whatsapp" ? "WhatsApp" : "Facebook";
const accountName = (channel: ChannelKind) => channel === "messenger" ? "Página" : channel === "whatsapp" ? "número" : "cuenta";

/**
 * Maps the API's stable error code to our own copy (cause + next step). The API's message is never rendered: the
 * EVP-78 rule keeps provider details out of the panel, and unknown codes fall back to a generic, safe explanation.
 */
export function connectionErrorCopy(error: unknown, channel: ChannelKind): ErrorCopy {
  const code = error instanceof EverpropApiError ? error.code : undefined;
  const status = error instanceof EverpropApiError ? error.status : undefined;
  const provider = providerName(channel);
  const account = accountName(channel);
  switch (code) {
    case "CANCELLED":
      return { tone: "info", title: "No se conectó nada", cause: `Cancelaste el permiso en ${provider}. Tu configuración sigue igual.`, action: "Cuando quieras, volvé a intentarlo desde Configuración." };
    case "PERMISSIONS_REQUIRED":
      return { tone: "error", title: "Faltan permisos", cause: `No se aceptaron todos los permisos que pide ${provider}.`, action: "Volvé a conectar y dejá activados todos los permisos." };
    case "NO_PAGES":
      return { tone: "error", title: "No encontramos Páginas para conectar", cause: "Tu usuario de Facebook no administra ninguna Página con permiso para responder mensajes.", action: "Pedí acceso de administrador a la Página o entrá con otro usuario de Facebook." };
    case "PAGE_NOT_ALLOWED":
      return { tone: "error", title: "Esa Página no quedó autorizada", cause: "La Página elegida no está entre las que autorizaste en Facebook.", action: "Volvé a conectar y marcá esa Página cuando Facebook lo pida." };
    case "PAGE_TAKEN":
    case "ACCOUNT_TAKEN":
    case "PHONE_TAKEN":
      return { tone: "warning", title: channel === "whatsapp" ? "Este número ya está conectado en otro espacio" : `Esta ${account} ya está conectada en otro espacio`, cause: "Ya figura en otra inmobiliaria de EverProp, y sus mensajes solo pueden llegar a un lugar.", action: "Quitá la conexión en el otro espacio o escribinos para revisarlo." };
    case "INVALID_STATE":
      return { tone: "error", title: "La conexión venció", cause: "Pasó demasiado tiempo o se inició desde otra sesión de EverProp.", action: "Iniciala de nuevo desde Configuración." };
    case "REFRESH_TOO_EARLY":
      return { tone: "info", title: "Todavía no se puede renovar", cause: "Meta permite renovar el acceso recién 24 horas después de conectar o de la última renovación.", action: "La cuenta sigue funcionando. Probá de nuevo mañana." };
    case "RECONNECT_REQUIRED":
      return { tone: "warning", title: "Hay que volver a conectar", cause: `${provider} necesita que confirmes el acceso otra vez.`, action: "Tocá «Reconectar» y completá los pasos." };
    case "CONNECTION_BUSY":
    case "CONNECT_IN_PROGRESS":
    case "CONNECTION_CHANGED":
      return { tone: "warning", title: "Hay otra operación en curso", cause: "Alguien del equipo está cambiando esta conexión en este momento.", action: "Esperá unos segundos y revisá el estado en Configuración." };
    case "CONNECTION_CONFLICT":
      return { tone: "error", title: "La conexión necesita revisión", cause: "La conexión existente quedó en un estado que no podemos resolver desde el panel.", action: "Escribinos a soporte para revisarla." };
    case "ONBOARDING_DISABLED":
      return { tone: "info", title: "La conexión no está habilitada", cause: `La conexión con ${provider} todavía no está habilitada en este entorno.`, action: "Consultá con el equipo de EverProp." };
    case "META_UNREACHABLE":
    case "META_FAILED":
    case "EXCHANGE_FAILED":
    case "TOKEN_FAILED":
    case "IDENTITY_FAILED":
    case "EXPIRY_FAILED":
    case "SUBSCRIBE_FAILED":
    case "SUBSCRIPTION_FAILED":
      return { tone: "error", title: "Meta no completó la conexión", cause: "Meta no respondió o no confirmó el acceso. Suele ser momentáneo.", action: "Esperá un minuto y volvé a intentarlo desde Configuración." };
  }
  if (status !== undefined && [401, 419].includes(status)) return { tone: "error", title: "Tu sesión de EverProp venció", cause: "Para conectar una cuenta tenés que tener la sesión iniciada.", action: "Iniciá sesión y volvé a conectar desde Configuración." };
  if (status === 0) return { tone: "error", title: "No pudimos comunicarnos con EverProp", cause: "Puede ser la conexión a internet o una demora del servidor.", action: "Revisá el estado en Configuración antes de volver a intentarlo." };
  return { tone: "error", title: "No pudimos completar la conexión", cause: "No sabemos si la conexión llegó a completarse.", action: "Revisá el estado en Configuración; si no aparece conectada, volvé a intentarlo." };
}

/** Error notice with its cause and next step; `retry` adds the action button where the flow can restart in place. */
export function ConnectionErrorNotice({ error, channel, focus, heading, retry }: { error: unknown; channel: ChannelKind; focus?: boolean; heading?: boolean; retry?: ReactNode }) {
  const copy = connectionErrorCopy(error, channel);
  return (
    <ConnectionNotice tone={copy.tone} title={copy.title} focus={focus} heading={heading} actions={retry}>
      <p>{copy.cause}</p>
      <p className="channel-notice-next"><strong>Qué podés hacer:</strong> {copy.action}</p>
    </ConnectionNotice>
  );
}

/** «Volver a Configuración» on the callback pages, back to the channel's card. */
export function BackToSettings({ anchor, primary = false }: { anchor: ChannelKind; primary?: boolean }) {
  return <Link href={`/admin/settings#${anchor}`} className="channel-btn" data-variant={primary ? "primary" : "secondary"}>Volver a Configuración</Link>;
}
