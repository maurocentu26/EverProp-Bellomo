"use client";

import { leadWhatsAppMessage } from "@/lib/lead-whatsapp-message";
import { useState } from "react";
import {
  MessageCircle,
  MessageSquare,
  MoreHorizontal,
  Eye,
  Phone,
  ClipboardCheck,
  Loader2,
} from "lucide-react";
import { type Lead, type LeadFollowUp, type Property } from "@/data/admin-sample";
import { Button } from "@/components/ui/button";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import Link from "next/link";
import { useRouter } from "next/navigation";
import { cn } from "@/lib/utils";
import { LeadFollowUpStatus } from "@/components/admin/LeadFollowUpStatus";
import { LeadMessagesLink } from "@/components/admin/LeadMessagesLink";
import { LeadPortfolioBadge } from "@/components/admin/LeadPortfolioBadge";
import { leadConversationHref } from "@/lib/conversation-presentation";
import { leadPortfolioBadge } from "@/lib/portfolio-api";

export const STAGE_OPTIONS: { id: Lead["stage"]; label: string; class: string }[] = [
  { id: "new", label: "Nuevo", class: "bg-slate-100 text-slate-700 border-slate-300 dark:bg-slate-800 dark:text-slate-200 dark:border-slate-700" },
  { id: "contacted", label: "Contactado", class: "bg-blue-100 text-blue-800 border-blue-300 dark:bg-blue-950/80 dark:text-blue-200 dark:border-blue-800" },
  { id: "visiting", label: "Visita Agendada", class: "bg-purple-100 text-purple-800 border-purple-300 dark:bg-purple-950/80 dark:text-purple-200 dark:border-purple-800" },
  { id: "negotiation", label: "Negociación", class: "bg-amber-100 text-amber-800 border-amber-300 dark:bg-amber-950/80 dark:text-amber-200 dark:border-amber-800" },
  { id: "closing", label: "Cerrado / Ganado", class: "bg-emerald-100 text-emerald-800 border-emerald-300 dark:bg-emerald-950/80 dark:text-emerald-200 dark:border-emerald-800" },
  { id: "discarded", label: "Descartado", class: "bg-slate-100 text-slate-700 border-slate-300 dark:bg-slate-800 dark:text-slate-200 dark:border-slate-700" },
];

export const STAGE_LABELS: Record<string, { label: string; class: string }> = Object.fromEntries(
  STAGE_OPTIONS.map((opt) => [opt.id, { label: opt.label, class: opt.class }])
);

type LeadActionsProps = {
  lead: Lead;
  showLabels?: boolean;
  onView: () => void;
  onFollowUp?: () => void;
};

function LeadActions({ lead, onView, onFollowUp, showLabels = true }: LeadActionsProps) {
  const whatsappNumber = lead.phone?.replace(/\D/g, "");

  return (
    <div className={cn("flex flex-wrap items-center justify-end gap-2", showLabels && "lead-actions-expanded")}>
      <LeadMessagesLink lead={lead} />
      {whatsappNumber && (
        <Button
          variant="ghost"
          size="icon"
          className="h-9 w-9 border-emerald-200 bg-emerald-50/70 text-emerald-700 hover:bg-emerald-100 hover:text-emerald-800 dark:border-emerald-900/80 dark:bg-emerald-950/50 dark:text-emerald-300 dark:hover:bg-emerald-900/60 dark:hover:text-emerald-200"
          onClick={() => {
            const propTitle = lead.interests?.[0]?.propertyTitle;
            const message = encodeURIComponent(
              leadWhatsAppMessage({ id: lead.id, name: lead.name, propertyTitle: propTitle })
            );
            window.open(`https://wa.me/${whatsappNumber}?text=${message}`, "_blank");
          }}
          aria-label={`Enviar WhatsApp a ${lead.name}`}
          title="Contactar por WhatsApp"
        >
          <MessageCircle className="h-4 w-4 shrink-0" aria-hidden="true" />{showLabels && <span>WhatsApp</span>}
        </Button>
      )}
      {lead.phone && (
        <a
          href={`tel:${lead.phone?.replace(/[^+\d]/g, "")}`}
          className="flex h-9 w-9 items-center justify-center rounded-md border border-slate-200 bg-white text-slate-700 hover:bg-slate-100 hover:text-slate-900 dark:border-slate-700 dark:bg-slate-900/80 dark:text-slate-200 dark:hover:bg-slate-800 dark:hover:text-white"
          aria-label={`Llamar a ${lead.name}`}
          title="Llamar"
        >
          <Phone className="h-4 w-4 shrink-0" aria-hidden="true" />{showLabels && <span>Llamar</span>}
        </a>
      )}
      {onFollowUp && (
        <Button
          variant="ghost"
          size="icon"
          data-lead-action="crm-start"
          className="h-9 w-9 border-blue-200 bg-blue-50/70 text-blue-700 hover:bg-blue-100 hover:text-blue-800 dark:border-blue-900/80 dark:bg-blue-950/60 dark:text-blue-300 dark:hover:bg-blue-900/60 dark:hover:text-blue-200"
          onClick={onFollowUp}
          aria-label={`Registrar seguimiento de ${lead.name}`}
          title="Registrar seguimiento"
        >
          <ClipboardCheck className="h-4 w-4 shrink-0" aria-hidden="true" />{showLabels && <span>Seguimiento</span>}
        </Button>
      )}
      <Button
        variant="ghost"
        size="icon"
        data-lead-action={!onFollowUp ? "crm-start" : undefined}
        className="h-9 w-9 border-slate-200 bg-white text-slate-700 hover:bg-slate-100 hover:text-slate-900 dark:border-slate-700 dark:bg-slate-900/80 dark:text-slate-200 dark:hover:bg-slate-800 dark:hover:text-white"
        onClick={onView}
        aria-label={`Abrir ficha de ${lead.name}`}
        title="Abrir ficha del lead"
      >
        <Eye className="h-4 w-4 shrink-0" aria-hidden="true" />{showLabels && <span>Ver ficha</span>}
      </Button>
    </div>
  );
}

export type LeadTableProps = {
  leads: Lead[];
  properties?: Property[];
  followUps: LeadFollowUp[];
  onStageChange?: (leadId: string, stage: Lead["stage"]) => Promise<void> | void;
  onFollowUp?: (lead: Lead) => void;
};

export default function LeadTable({ properties = [], leads, followUps, onStageChange, onFollowUp }: LeadTableProps) {
  const router = useRouter();
  const [updatingStageLeadId, setUpdatingStageLeadId] = useState<string | null>(null);

  const getInitials = (name: string) => name.trim().split(/\s+/).slice(0, 2).map((n) => n[0]).join("").toUpperCase();

  const handleStageSelect = async (leadId: string, newStage: Lead["stage"]) => {
    if (updatingStageLeadId) return;
    try {
      setUpdatingStageLeadId(leadId);
      await onStageChange?.(leadId, newStage);
    } finally {
      setUpdatingStageLeadId(null);
    }
  };

  return (
    <div className="leads-table @container min-w-0 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-card shadow-sm">
      {/* Vista Mobile / Tablet */}
      <div className="lead-mobile-list divide-y divide-slate-100 dark:divide-slate-800 @min-[70rem]:hidden">
        {leads.map((lead) => {
          const property = properties.find((item) => item.id === lead.propertyIds[0]);
          const currentStage = STAGE_OPTIONS.find((s) => s.id === lead.stage) || STAGE_OPTIONS[0];
          const whatsappNumber = lead.phone?.replace(/\D/g, "");
          const messagesHref = leadConversationHref(lead);
          const openWhatsApp = () => {
            if (!whatsappNumber) return;
            const propTitle = lead.interests?.[0]?.propertyTitle;
            const message = encodeURIComponent(
              leadWhatsAppMessage({ id: lead.id, name: lead.name, propertyTitle: propTitle })
            );
            window.open(`https://wa.me/${whatsappNumber}?text=${message}`, "_blank");
          };

          return (
            <article
              key={lead.id}
              onClick={(e) => {
                if ((e.target as HTMLElement).closest('button, a, select, input, label, [role="menu"], [data-slot="dropdown-menu-content"]')) return;
                router.push(`/admin/leads/${lead.id}`);
              }}
              className="lead-mobile-card cursor-pointer transition-colors hover:bg-muted/50"
            >
              {/* Zona 1: Identidad + Estado + Menú ⋯ */}
              <div className="lead-mobile-head">
                <Avatar className="size-10 shrink-0 border border-slate-100 dark:border-slate-800">
                  <AvatarFallback className="bg-slate-100 dark:bg-slate-800 text-xs font-bold text-slate-600 dark:text-slate-300">
                    {getInitials(lead.name)}
                  </AvatarFallback>
                </Avatar>
                <div className="lead-mobile-identity">
                  <Link href={`/admin/leads/${lead.id}`} className="lead-mobile-name">
                    {lead.name}
                  </Link>
                  <div className="lead-mobile-badges">
                    <LeadFollowUpStatus leadId={lead.id} companyId={lead.companyId} followUps={followUps} legacyUpdatedAt={lead.followUpUpdatedAt} compact />
                    <LeadPortfolioBadge badge={leadPortfolioBadge(lead)} />
                  </div>
                  <p className="lead-mobile-origin">
                    <span className="size-1.5 rounded-full bg-slate-400 dark:bg-slate-500 shrink-0" aria-hidden="true" />
                    <span>Vía {lead.origin}</span>
                  </p>
                </div>
                <DropdownMenu>
                  <DropdownMenuTrigger
                    type="button"
                    aria-label={`Más acciones para ${lead.name}`}
                    className="lead-more-trigger"
                  >
                    <MoreHorizontal aria-hidden="true" />
                  </DropdownMenuTrigger>
                  <DropdownMenuContent align="end" sideOffset={6} className="lead-more-menu">
                    <DropdownMenuItem render={<Link href={`/admin/leads/${lead.id}`} />}>
                      <Eye aria-hidden="true" />Ver ficha
                    </DropdownMenuItem>
                    {onFollowUp && (
                      <DropdownMenuItem data-lead-action="crm-start" onClick={() => onFollowUp(lead)}>
                        <ClipboardCheck aria-hidden="true" />Registrar seguimiento
                      </DropdownMenuItem>
                    )}
                    {messagesHref && (
                      <DropdownMenuItem render={<a href={messagesHref} target="_blank" rel="noopener noreferrer" />}>
                        <MessageSquare aria-hidden="true" />Mensajes
                      </DropdownMenuItem>
                    )}
                    {lead.phone && (
                      <DropdownMenuItem render={<a href={`tel:${lead.phone.replace(/[^+\d]/g, "")}`} />}>
                        <Phone aria-hidden="true" />Llamar
                      </DropdownMenuItem>
                    )}
                    {whatsappNumber && (
                      <DropdownMenuItem onClick={openWhatsApp}>
                        <MessageCircle aria-hidden="true" />WhatsApp
                      </DropdownMenuItem>
                    )}
                  </DropdownMenuContent>
                </DropdownMenu>
              </div>

              {/* Zona 2: Interés + Precio */}
              <div className="lead-mobile-interest">
                <p className="lead-mobile-property">{property?.title || "Sin activo"}</p>
                <p className="lead-mobile-price">
                  {property ? `${property.currency} ${property.price.toLocaleString("es-AR", { maximumFractionDigits: 2 })}` : "Precio a consultar"}
                </p>
              </div>

              {/* Zona 3: Etapa */}
              <label className="lead-mobile-stage">
                <span>Etapa</span>
                <div className="relative inline-flex min-w-0 flex-1 items-center">
                  {updatingStageLeadId === lead.id && (
                    <span className="absolute left-2.5 top-1/2 -translate-y-1/2 flex items-center z-10 pointer-events-none">
                      <Loader2 className="size-3.5 animate-spin text-blue-600 dark:text-blue-400" />
                    </span>
                  )}
                  <select
                    aria-label={`Cambiar estado de ${lead.name}`}
                    disabled={updatingStageLeadId === lead.id}
                    value={lead.stage}
                    onChange={(e) => handleStageSelect(lead.id, e.target.value as Lead["stage"])}
                    className={cn(
                      "w-full cursor-pointer rounded-xl border font-bold focus:outline-none focus:ring-2 focus:ring-blue-400 disabled:opacity-60 disabled:cursor-not-allowed",
                      updatingStageLeadId === lead.id && "pl-7",
                      currentStage.class
                    )}
                  >
                    {STAGE_OPTIONS.map((opt) => (
                      <option key={opt.id} value={opt.id} className="bg-white text-slate-800 dark:bg-slate-900 dark:text-slate-100 font-medium">
                        {opt.label}
                      </option>
                    ))}
                  </select>
                </div>
              </label>

              {/* Zona 4: Acciones primarias (1 fila) */}
              <div className="lead-mobile-actions">
                {whatsappNumber && (
                  <Button
                    type="button"
                    variant="outline"
                    onClick={openWhatsApp}
                    className="lead-mobile-btn-wa"
                  >
                    <MessageCircle aria-hidden="true" />
                    <span>WhatsApp</span>
                  </Button>
                )}
                {onFollowUp ? (
                  <Button
                    type="button"
                    data-lead-action="crm-start"
                    onClick={() => onFollowUp(lead)}
                    className={cn("lead-mobile-btn-primary", !whatsappNumber && "col-span-full")}
                  >
                    <ClipboardCheck aria-hidden="true" />
                    <span>Seguimiento</span>
                  </Button>
                ) : (
                  <Link
                    href={`/admin/leads/${lead.id}`}
                    data-lead-action="crm-start"
                    className={cn("lead-mobile-btn-primary inline-flex items-center justify-center gap-2 rounded-xl font-semibold", !whatsappNumber && "col-span-full")}
                  >
                    <Eye aria-hidden="true" />
                    <span>Ver ficha</span>
                  </Link>
                )}
              </div>
            </article>
          );
        })}
      </div>

      {/* Vista Desktop (Tabla Pro) */}
      <div
        tabIndex={0}
        role="region"
        aria-label="Lista de leads"
        className="hidden @min-[70rem]:block overflow-x-auto overflow-y-auto max-h-[70vh] rounded-2xl relative focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
      >
        <table className="w-full table-fixed text-left border-collapse">
          <colgroup><col style={{ width: "26%" }}/><col style={{ width: "22%" }}/><col style={{ width: "17%" }}/><col style={{ width: "12%" }}/><col style={{ width: "23%" }}/></colgroup>
          <thead className="sticky top-0 z-10">
            <tr className="border-b border-slate-100 dark:border-slate-800 bg-slate-50/95 backdrop-blur dark:bg-slate-900/95">
              <th className="px-4 py-4 text-[11px] font-bold uppercase tracking-widest text-slate-400 dark:text-slate-500">Cliente</th>
              <th className="px-4 py-4 text-[11px] font-bold uppercase tracking-widest text-slate-400 dark:text-slate-500">Activo / Precio</th>
              <th className="px-4 py-4 text-[11px] font-bold uppercase tracking-widest text-slate-400 dark:text-slate-500">Etapa comercial</th>
              <th className="px-4 py-4 text-[11px] font-bold uppercase tracking-widest text-slate-400 dark:text-slate-500">Origen</th>
              <th className="px-4 py-4 text-[11px] font-bold uppercase tracking-widest text-slate-400 dark:text-slate-500">Por qué ahora</th>
            </tr>
          </thead>
          {leads.map((lead) => {
            const props = properties.find((p) => p.id === lead.propertyIds[0]);
            const currentStage = STAGE_OPTIONS.find((s) => s.id === lead.stage) || STAGE_OPTIONS[0];

            return (
              <tbody
                key={lead.id}
                onClick={(e) => {
                  if ((e.target as HTMLElement).closest("button, a, select, input, label")) return;
                  router.push(`/admin/leads/${lead.id}`);
                }}
                className="group border-t border-slate-100 first:border-t-0 dark:border-slate-800/80 transition-colors hover:bg-muted/60 dark:hover:bg-slate-800/50 cursor-pointer"
              >
                <tr>
                  {/* Columna: Interesado */}
                  <td className="px-4 py-4">
                    <div className="flex items-center gap-3 min-w-0">
                      <Avatar className="h-9 w-9 shrink-0 border border-slate-100 dark:border-slate-800">
                        <AvatarFallback className="bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 text-[10px] font-bold">
                          {getInitials(lead.name)}
                        </AvatarFallback>
                      </Avatar>
                      <div className="flex flex-col min-w-0">
                        <Link
                          href={`/admin/leads/${lead.id}`}
                          className="text-sm font-semibold text-slate-900 dark:text-slate-100 leading-tight hover:text-blue-600 dark:hover:text-blue-400 underline-offset-4 hover:underline focus-visible:underline transition-colors"
                        >
                          {lead.name}
                        </Link>
                        <span className="text-xs text-slate-500 dark:text-slate-400 truncate">{lead.email || lead.phone || "Sin contacto"}</span>
                        <LeadPortfolioBadge badge={leadPortfolioBadge(lead)} className="mt-1" />
                      </div>
                    </div>
                  </td>

                  {/* Columna: Activo */}
                  <td className="px-4 py-4">
                    <div className="flex flex-col min-w-0">
                      <span className="text-sm text-slate-700 dark:text-slate-300 min-w-0 truncate font-medium">
                        {props?.title || "Sin activo"}
                      </span>
                      <span className="text-xs font-bold text-blue-600 dark:text-blue-400">
                        {props ? `${props.currency} ${props.price.toLocaleString("es-AR", { maximumFractionDigits: 2 })}` : "-"}
                      </span>
                    </div>
                  </td>

                  {/* Columna: Estado con Dropdown Inline */}
                  <td className="px-4 py-4">
                    <div className="relative inline-flex items-center">
                      {updatingStageLeadId === lead.id && (
                        <span className="absolute left-2 top-1/2 -translate-y-1/2 flex items-center z-10 pointer-events-none">
                          <Loader2 className="size-3 animate-spin text-blue-600 dark:text-blue-400" />
                        </span>
                      )}
                      <select
                        aria-label={`Cambiar estado de ${lead.name}`}
                        disabled={updatingStageLeadId === lead.id}
                        value={lead.stage}
                        onChange={(e) => handleStageSelect(lead.id, e.target.value as Lead["stage"])}
                        className={cn(
                          "cursor-pointer rounded-lg border px-2.5 py-1 text-xs font-bold shadow-sm transition-all focus:outline-none focus:ring-2 focus:ring-blue-400 disabled:opacity-60 disabled:cursor-not-allowed",
                          updatingStageLeadId === lead.id && "pl-6",
                          currentStage.class
                        )}
                      >
                        {STAGE_OPTIONS.map((opt) => (
                          <option key={opt.id} value={opt.id} className="bg-white text-slate-800 dark:bg-slate-900 dark:text-slate-100 font-medium">
                            {opt.label}
                          </option>
                        ))}
                      </select>
                    </div>
                  </td>

                  {/* Columna: Origen */}
                  <td className="px-4 py-4">
                    <span className="text-xs text-slate-500 dark:text-slate-400 flex items-center gap-1.5">
                      <span className="h-1.5 w-1.5 shrink-0 rounded-full bg-slate-300 dark:bg-slate-600" />
                      {lead.origin}
                    </span>
                  </td>

                  {/* Columna: Seguimiento */}
                  <td className="px-4 py-4">
                    <LeadFollowUpStatus leadId={lead.id} companyId={lead.companyId} followUps={followUps} legacyUpdatedAt={lead.followUpUpdatedAt} compact />
                  </td>
                </tr>

                {/* Fila de acciones a todo el ancho de la fila */}
                <tr>
                  <td colSpan={5} className="leads-row-actions-cell">
                    <LeadActions
                      lead={lead}
                      onView={() => router.push(`/admin/leads/${lead.id}`)}
                      onFollowUp={onFollowUp ? () => onFollowUp(lead) : undefined}
                    />
                  </td>
                </tr>
              </tbody>
            );
          })}
        </table>
      </div>
    </div>
  );
}
