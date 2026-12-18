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
import { LeadPortfolioBadge } from "@/components/admin/LeadPortfolioBadge";
import { leadConversationHref } from "@/lib/conversation-presentation";
import { formatInterestLabel } from "@/lib/lead-interests";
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
  onFollowUp?: () => void;
};

// EVP-257 opción A: una columna de íconos en la misma fila; la fila y el nombre ya abren la ficha.
function LeadActions({ lead, onFollowUp }: LeadActionsProps) {
  const whatsappNumber = lead.phone?.replace(/\D/g, "");
  const messagesHref = leadConversationHref(lead);

  return (
    <div className="flex flex-nowrap items-center justify-end gap-1.5">
      {messagesHref && (
        <a
          href={messagesHref}
          target="_blank"
          rel="noopener noreferrer"
          className="flex h-9 w-9 items-center justify-center rounded-md border border-slate-200 bg-white text-slate-700 hover:bg-slate-100 hover:text-slate-900 dark:border-slate-700 dark:bg-slate-900/80 dark:text-slate-200 dark:hover:bg-slate-800 dark:hover:text-white"
          aria-label={`Mensajes de ${lead.name} (se abre en otra pestaña)`}
          title="Mensajes"
        >
          <MessageSquare className="h-4 w-4 shrink-0" aria-hidden="true" />
        </a>
      )}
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
          <MessageCircle className="h-4 w-4 shrink-0" aria-hidden="true" />
        </Button>
      )}
      {lead.phone && (
        <a
          href={`tel:${lead.phone?.replace(/[^+\d]/g, "")}`}
          className="flex h-9 w-9 items-center justify-center rounded-md border border-slate-200 bg-white text-slate-700 hover:bg-slate-100 hover:text-slate-900 dark:border-slate-700 dark:bg-slate-900/80 dark:text-slate-200 dark:hover:bg-slate-800 dark:hover:text-white"
          aria-label={`Llamar a ${lead.name}`}
          title="Llamar"
        >
          <Phone className="h-4 w-4 shrink-0" aria-hidden="true" />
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
          <ClipboardCheck className="h-4 w-4 shrink-0" aria-hidden="true" />
        </Button>
      )}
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

  const resolveInterestSummary = (lead: Lead) => {
    const interests = lead.interests ?? [];
    const firstInterest = interests[0];
    const propertyId = firstInterest?.unitId || firstInterest?.propertyId || lead.propertyIds[0];
    const property = propertyId ? properties.find((item) => item.id === propertyId) : undefined;
    const primaryLabel = firstInterest
      ? formatInterestLabel(firstInterest, undefined, property)
      : property?.title || "Sin interés";
    const extraCount = Math.max(0, interests.length - 1);
    const allLabels = interests.length > 0
      ? interests
          .map((item) => {
            const itemPropId = item.unitId || item.propertyId;
            const itemProp = itemPropId ? properties.find((p) => p.id === itemPropId) : undefined;
            return formatInterestLabel(item, undefined, itemProp);
          })
          .join(" · ")
      : primaryLabel;
    const priceValue = property?.price ?? firstInterest?.price;
    const priceCurrency = property?.currency ?? firstInterest?.currency ?? "USD";
    return { property, primaryLabel, extraCount, allLabels, priceValue, priceCurrency };
  };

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
      <div className="lead-mobile-list divide-y divide-slate-100 dark:divide-slate-800 @min-[58rem]:hidden">
        {leads.map((lead) => {
          const { primaryLabel, extraCount, allLabels } = resolveInterestSummary(lead);
          const currentStage = STAGE_OPTIONS.find((s) => s.id === lead.stage) || STAGE_OPTIONS[0];
          const whatsappNumber = lead.phone?.replace(/\D/g, "");
          const callHref = lead.phone ? `tel:${lead.phone.replace(/[^+\d]/g, "")}` : undefined;
          const messagesHref = leadConversationHref(lead);
          const openWhatsApp = () => {
            if (!whatsappNumber) return;
            const message = encodeURIComponent(
              leadWhatsAppMessage({ id: lead.id, name: lead.name, propertyTitle: primaryLabel !== "Sin interés" ? primaryLabel : undefined })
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
              {/* Zona 1: Identidad (Avatar + Nombre + Menú ⋯) */}
              <div className="lead-mobile-head">
                <Avatar className="size-9 shrink-0 border border-slate-100 dark:border-slate-800">
                  <AvatarFallback className="bg-slate-100 dark:bg-slate-800 text-xs font-bold text-slate-600 dark:text-slate-300">
                    {getInitials(lead.name)}
                  </AvatarFallback>
                </Avatar>
                <div className="lead-mobile-title">
                  <Link href={`/admin/leads/${lead.id}`} className="lead-mobile-name">
                    {lead.name}
                  </Link>
                  <LeadFollowUpStatus leadId={lead.id} companyId={lead.companyId} followUps={followUps} legacyUpdatedAt={lead.followUpUpdatedAt} compact />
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

              {/* EVP-257 · Inmueble y etapa en una línea. Sin precio ni selector: igual que Mi Día,
                  la etapa se cambia registrando un seguimiento. */}
              <p className="lead-mobile-interest">
                <span className="lead-mobile-property" title={allLabels}>
                  {primaryLabel}
                  {extraCount > 0 ? ` (+${extraCount})` : ""}
                </span>
                <span className="lead-mobile-stage">Etapa: <strong>{currentStage.label}</strong></span>
              </p>

              <div className="lead-mobile-meta-row">
                <LeadPortfolioBadge badge={leadPortfolioBadge(lead)} />
                <span className="lead-mobile-origin">Vía {lead.origin}</span>
              </div>

              {/* Acciones: Llamar primero; WhatsApp y Seguimiento como íconos. */}
              <div className="lead-mobile-actions">
                {callHref ? (
                  <a href={callHref} className="lead-mobile-btn-primary" onClick={() => onFollowUp?.(lead)}>
                    <Phone aria-hidden="true" />
                    <span>Llamar</span>
                  </a>
                ) : onFollowUp ? (
                  <Button type="button" data-lead-action="crm-start" onClick={() => onFollowUp(lead)} className="lead-mobile-btn-primary">
                    <ClipboardCheck aria-hidden="true" />
                    <span>Seguimiento</span>
                  </Button>
                ) : (
                  <Link href={`/admin/leads/${lead.id}`} className="lead-mobile-btn-primary">
                    <Eye aria-hidden="true" />
                    <span>Ver ficha</span>
                  </Link>
                )}
                {whatsappNumber && (
                  <Button type="button" variant="outline" onClick={openWhatsApp} className="lead-mobile-icon" aria-label={`WhatsApp a ${lead.name}`} title="WhatsApp">
                    <MessageCircle aria-hidden="true" />
                  </Button>
                )}
                {callHref && onFollowUp && (
                  <Button type="button" variant="outline" data-lead-action="crm-start" onClick={() => onFollowUp(lead)} className="lead-mobile-icon" aria-label={`Registrar seguimiento de ${lead.name}`} title="Registrar seguimiento">
                    <ClipboardCheck aria-hidden="true" />
                  </Button>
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
        className="hidden @min-[58rem]:block overflow-x-auto overflow-y-auto max-h-[70vh] rounded-2xl relative focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
      >
        <table className="w-full table-fixed text-left border-collapse">
          <colgroup><col style={{ width: "28%" }}/><col/><col style={{ width: "9.5rem" }}/><col style={{ width: "20%" }}/><col style={{ width: "13rem" }}/></colgroup>
          <thead className="sticky top-0 z-10">
            <tr className="border-b border-slate-100 dark:border-slate-800 bg-slate-50/95 backdrop-blur dark:bg-slate-900/95">
              <th className="px-4 py-3 font-semibold">Cliente</th>
              <th className="px-4 py-3 font-semibold">Activo / Precio</th>
              <th className="px-4 py-3 font-semibold">Etapa</th>
              <th className="px-4 py-3 font-semibold">Por qué ahora</th>
              <th className="px-4 py-3 font-semibold text-right">Acciones</th>
            </tr>
          </thead>
          {leads.map((lead) => {
            const { primaryLabel, extraCount, allLabels, priceValue, priceCurrency } = resolveInterestSummary(lead);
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
                  <td>
                    <div className="flex items-center gap-3 min-w-0">
                      <Avatar className="h-9 w-9 shrink-0 border border-slate-100 dark:border-slate-800">
                        <AvatarFallback className="bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-300 font-bold">
                          {getInitials(lead.name)}
                        </AvatarFallback>
                      </Avatar>
                      <div className="flex flex-col min-w-0">
                        <Link
                          href={`/admin/leads/${lead.id}`}
                          className="leads-cell-title text-slate-900 dark:text-slate-100 hover:text-blue-600 dark:hover:text-blue-400 underline-offset-4 hover:underline focus-visible:underline transition-colors"
                        >
                          {lead.name}
                        </Link>
                        <span className="leads-cell-meta truncate">{lead.email || lead.phone || "Sin contacto"} · vía {lead.origin}</span>
                      </div>
                    </div>
                  </td>

                  {/* Columna: Activo / Interés */}
                  <td>
                    <div className="flex flex-col min-w-0">
                      <div className="flex items-center gap-1.5 min-w-0">
                        <span className="min-w-0 truncate font-medium text-slate-700 dark:text-slate-300" title={allLabels}>
                          {primaryLabel}
                        </span>
                        {extraCount > 0 && (
                          <span
                            title={allLabels}
                            className="shrink-0 rounded-md border border-blue-200 bg-blue-50 px-1.5 py-0.5 text-[10px] font-bold text-blue-700 dark:border-blue-900 dark:bg-blue-950/60 dark:text-blue-300"
                          >
                            +{extraCount}
                          </span>
                        )}
                      </div>
                      <span className="leads-cell-meta leads-cell-price font-bold tabular-nums">
                        {priceValue != null ? `${priceCurrency} ${priceValue.toLocaleString("es-AR", { maximumFractionDigits: 2 })}` : "-"}
                      </span>
                    </div>
                  </td>

                  {/* Columna: Estado con Dropdown Inline */}
                  <td>
                    <div className="relative flex items-center">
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
                          "leads-stage-select w-full cursor-pointer rounded-lg border px-2.5 font-bold shadow-sm transition-all focus:outline-none focus:ring-2 focus:ring-blue-400 disabled:opacity-60 disabled:cursor-not-allowed",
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

                  {/* Columna: Seguimiento + cartera */}
                  <td>
                    <div className="leads-cell-status">
                      <LeadFollowUpStatus leadId={lead.id} companyId={lead.companyId} followUps={followUps} legacyUpdatedAt={lead.followUpUpdatedAt} compact />
                      <LeadPortfolioBadge badge={leadPortfolioBadge(lead)} />
                    </div>
                  </td>

                  {/* Columna: Acciones (íconos, misma fila) */}
                  <td>
                    <LeadActions lead={lead} onFollowUp={onFollowUp ? () => onFollowUp(lead) : undefined} />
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
