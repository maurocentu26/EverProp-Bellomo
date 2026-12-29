import { useEffect, useSyncExternalStore } from "react";
import { apiFetch } from "@/lib/everprop-api";
import { isMockDataMode } from "@/lib/data-mode";

export type AiMode = "AUTONOMOUS" | "COPILOT" | "DISABLED";
export type AiChannel = "WEB_CHAT" | "INSTAGRAM_DM" | "FACEBOOK_MESSENGER" | "WHATSAPP";
type AiSettingsSnapshot = { mode?: AiMode; channels?: Partial<Record<AiChannel, AiMode>> };

/**
 * EVP-361: the channel cards show each channel's AI mode read-only. AiSettings publishes what it loads and saves, so
 * a change there shows up in the cards at once; without AiSettings on screen (a filtered category), the first card
 * that needs it loads it once. Without manageIntegrations the read fails and the cards simply show no mode.
 */
let snapshot: AiSettingsSnapshot | null = null;
let requested = false;
const listeners = new Set<() => void>();

export function publishAiSettings(settings: AiSettingsSnapshot) {
  snapshot = settings;
  requested = true;
  listeners.forEach(listener => listener());
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => { listeners.delete(listener); };
}

export function useChannelAiMode(channel: AiChannel): AiMode | undefined {
  const current = useSyncExternalStore(subscribe, () => snapshot, () => null);
  useEffect(() => {
    if (requested || isMockDataMode) return;
    requested = true;
    apiFetch<{ data: AiSettingsSnapshot }>("/api/v1/admin/conversations-ai")
      .then(({ data }) => publishAiSettings(data))
      .catch(() => { /* no mode shown; AiSettings explains its own errors */ });
  }, []);
  return current?.channels?.[channel] ?? current?.mode;
}
