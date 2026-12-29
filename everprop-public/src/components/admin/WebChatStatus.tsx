"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { EverpropApiError } from "@/lib/everprop-api";
import { isMockDataMode } from "@/lib/data-mode";
import { loadAssistantWidget, type AssistantWidgetConfig } from "@/lib/assistant-api";
import { AccountAvatar, ChannelAiMode, ChannelHelp, ConnectionNotice, StatusBadge } from "./ChannelUi";

/** EVP-361: read-only status of the web chat (the widget is provisioned by the EverProp team, not from the panel). */
export function WebChatStatus() {
  const [widget, setWidget] = useState<AssistantWidgetConfig | null>(isMockDataMode ? { widget_id: "sample-widget", display_name: "Chat web de ejemplo", ai_enabled: false } : null);
  const [hidden, setHidden] = useState(false);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    if (isMockDataMode) return;
    const controller = new AbortController();
    loadAssistantWidget(controller.signal).then(({ data }) => setWidget(data)).catch(error => {
      if (controller.signal.aborted) return;
      if (error instanceof EverpropApiError && [401, 403].includes(error.status)) setHidden(true);
      else setFailed(true);
    });
    return () => controller.abort();
  }, []);

  if (hidden) return null;

  return <section className="channel-panel" aria-busy={(!widget && !failed) || undefined}>
    <h2>Chat web</h2>
    {!widget && !failed && <ConnectionNotice tone="progress" title="Comprobando el chat web…" />}
    {failed && <ConnectionNotice tone="error" title="No pudimos consultar el chat web"><p>Recargá la página para volver a intentarlo.</p></ConnectionNotice>}
    {widget && <div className="channel-summary">
      {widget.widget_id
        ? <><StatusBadge tone="ok">Activo</StatusBadge><p>Las consultas del chat de la web llegan a la bandeja del equipo.</p></>
        : <><StatusBadge tone="off">Sin activar</StatusBadge><p>El chat web todavía no está activado para la inmobiliaria. Lo activa el equipo de EverProp.</p></>}
    </div>}
    {widget?.widget_id && <ul aria-label="Chat web" className="channel-accounts">
      <li className="channel-account">
        <AccountAvatar name={widget.display_name || "Chat web"} channel="webchat" />
        <div className="channel-account-main">
          <p className="channel-account-name">{widget.display_name || "Chat web"}</p>
          <p className="channel-account-meta"><span>Aparece en la web de la inmobiliaria</span></p>
          <ChannelAiMode channel="WEB_CHAT" />
        </div>
        <div className="channel-account-side">
          <div className="channel-account-actions">
            <Link href="/admin/web" className="channel-btn" data-variant="secondary">Ver módulo web</Link>
          </div>
        </div>
      </li>
    </ul>}
    <div className="channel-footer"><ChannelHelp channel="webchat" /></div>
  </section>;
}
