"use client";

import { useEffect, useState } from "react";
import { apiFetch, EverpropApiError } from "@/lib/everprop-api";

import { isMockDataMode } from "@/lib/data-mode";
import { useCurrentSession } from "@/hooks/use-current-session";
import { publishAiSettings } from "@/lib/channel-ai-modes";
import { SettingsConfirmation } from "./SettingsConfirmation";

type Mode = "AUTONOMOUS" | "COPILOT" | "DISABLED";
type Channel = "WEB_CHAT" | "INSTAGRAM_DM" | "FACEBOOK_MESSENGER" | "WHATSAPP";
type Settings = { mode: Mode; ai_enabled: boolean; copilot_enabled: boolean; channels?: Partial<Record<Channel, Mode>>; ai_available: boolean; copilot_available: boolean };

const MODES: { value: Mode; title: string; help: string }[] = [
  { value: "AUTONOMOUS", title: "Respuestas automáticas", help: "El asistente responde a los chats nuevos y deriva a un asesor cuando hace falta." },
  { value: "COPILOT", title: "Solo sugerencias (Copiloto)", help: "Los mensajes esperan a un asesor. La IA prepara borradores cuando el asesor los pide; una persona decide si los envía." },
  { value: "DISABLED", title: "IA apagada", help: "El equipo atiende los mensajes sin respuestas automáticas ni sugerencias." },
];

const CHANNELS: { value: Channel; title: string }[] = [
  { value: "WEB_CHAT", title: "Chat web" },
  { value: "INSTAGRAM_DM", title: "Instagram" },
  { value: "FACEBOOK_MESSENGER", title: "Messenger" },
  { value: "WHATSAPP", title: "WhatsApp" },
];

const modeTitle = (mode?: Mode) => MODES.find(item => item.value === mode)?.title || "Sin informar";

/** EVP-242: one mode per channel; the server stores it and audits the change with the channel, before and after. */
export function AiSettings() {
  const { user } = useCurrentSession();
  const mockWriter = ["TENANT_ADMIN", "SUPER_ADMIN"].includes(user?.apiRole || "") || (!user?.apiRole && user?.role === "ADMIN");
  const [pending, setPending] = useState<{ channel: Channel; mode: Mode } | null>(null);
  const [settings, setSettings] = useState<Settings | null>(null);
  const [hidden, setHidden] = useState(false);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState("");

  useEffect(() => {
    if (isMockDataMode) {
      if (!mockWriter) { setHidden(true); return; }
      setHidden(false);
      setSettings({ mode: "COPILOT", ai_enabled: false, copilot_enabled: true, channels: { WEB_CHAT: "COPILOT", INSTAGRAM_DM: "COPILOT", FACEBOOK_MESSENGER: "COPILOT", WHATSAPP: "COPILOT" }, ai_available: true, copilot_available: true });
      return;
    }
    let alive = true;
    apiFetch<{ data: Settings }>("/api/v1/admin/conversations-ai")
      .then(({ data }) => { if (alive) setSettings(data); })
      .catch((error) => {
        if (!alive) return;
        if (error instanceof EverpropApiError && [401, 403].includes(error.status)) { setHidden(true); return; }
        setMessage("No pudimos cargar la configuración de la IA. Recargá la página.");
      });
    return () => { alive = false; };
  }, [mockWriter]);

  // EVP-361: the channel cards show each channel's mode read-only; keep them in step with what is loaded and saved here.
  useEffect(() => { if (settings) publishAiSettings(settings); }, [settings]);

  const modeOf = (channel: Channel) => settings?.channels?.[channel] ?? settings?.mode;

  async function change(channel: Channel, mode: Mode) {
    if (saving || hidden || !settings || modeOf(channel) === mode) return;
    setSaving(true);
    setMessage("");
    try {
      const { data } = isMockDataMode
        ? { data: { ...settings, channels: { ...settings.channels, [channel]: mode } } }
        : await apiFetch<{ data: Settings }>("/api/v1/admin/conversations-ai", { method: "PUT", body: JSON.stringify({ channel, mode }) });
      setSettings(data);
      setPending(null);
      setMessage(`Modo de ${CHANNELS.find(item => item.value === channel)?.title} guardado.`);
    } catch {
      setPending(null);
      setMessage("No se pudo guardar el cambio. Volvé a intentarlo.");
    } finally {
      setSaving(false);
    }
  }

  if (hidden) return <section><h2>Inteligencia artificial</h2><p>Define cómo se atienden los mensajes de la inmobiliaria.</p><p>Solo lectura. Tu cuenta no puede consultar esta configuración. Pedile el detalle a quien administra la inmobiliaria.</p></section>;

  const modes = CHANNELS.map(({ value }) => modeOf(value));
  const pendingChannel = CHANNELS.find(item => item.value === pending?.channel)?.title;

  return (
    <section aria-busy={saving} aria-labelledby="ai-settings-title" className="space-y-4 rounded-2xl border border-border bg-card p-5">
      <div>
        <h2 id="ai-settings-title" className="font-semibold">Inteligencia artificial</h2>
        <p className="mt-1 text-sm text-muted-foreground">Se aplica solo a tu inmobiliaria, desde el próximo mensaje. Cada canal tiene su propio modo.</p>
      </div>
      {settings === null && !message && <p className="text-sm text-muted-foreground">Cargando…</p>}
      {settings && (
        <fieldset disabled={saving} className="space-y-3" aria-describedby="ai-mode-help">
          <legend className="text-sm font-medium">Modo de atención por canal</legend>
          <dl id="ai-mode-help" className="space-y-1 text-sm text-muted-foreground">
            {MODES.map(({ value, title, help }) => <div key={value}><dt className="inline font-medium text-foreground">{title}: </dt><dd className="inline">{help}</dd></div>)}
          </dl>
          <p className="text-sm text-muted-foreground">Cambiar un canal a sugerencias o apagar su IA deriva sus chats automáticos recientes a un asesor. Volver a respuestas automáticas no quita al asesor de los chats que ya atiende.</p>
          {CHANNELS.map(({ value, title }) => (
            <label key={value} className="flex flex-col gap-2 rounded-xl border border-border p-4 sm:flex-row sm:items-center sm:justify-between">
              <span className="text-sm font-medium">{title}</span>
              <select name={`ai-mode-${value}`} value={modeOf(value)}
                className="min-h-11 rounded-lg border border-border bg-background px-3 text-sm focus-visible:outline-2 focus-visible:outline-offset-2"
                onChange={(event) => setPending({ channel: value, mode: event.target.value as Mode })}>
                {MODES.map(mode => <option key={mode.value} value={mode.value}>{mode.title}</option>)}
              </select>
            </label>
          ))}
          {modes.includes("AUTONOMOUS") && !settings.ai_available && <p className="text-sm font-medium">Las respuestas automáticas están seleccionadas, pero no habilitadas en la plataforma. Los mensajes esperan a un asesor.</p>}
          {modes.some(mode => mode !== "DISABLED") && !settings.copilot_available && <p className="text-sm font-medium">Las sugerencias no están habilitadas en la plataforma.</p>}
        </fieldset>
      )}
      <SettingsConfirmation open={pending !== null} title={`¿Cambiar el modo de ${pendingChannel}?`} before={modeTitle(pending ? modeOf(pending.channel) : undefined)} after={modeTitle(pending?.mode)} busy={saving} onCancel={() => setPending(null)} onConfirm={() => { if (pending) void change(pending.channel, pending.mode); }} />
      {message && <p role="status" className="text-sm">{message}</p>}
    </section>
  );
}
