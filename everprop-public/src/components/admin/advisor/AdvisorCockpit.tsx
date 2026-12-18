"use client";
import { loadExpiringPortfolio, type ExpiringPortfolio } from "@/lib/portfolio-alerts";
import { leadWhatsAppMessage } from "@/lib/lead-whatsapp-message";
import { FINAL_DELIVERY_ENABLED } from "@/lib/release-visibility";
import { useCollections } from "@/hooks/use-collections";

import { useState, useEffect, useMemo, type UIEvent } from "react";
import Link from "next/link";
import { ArrowRight, AlertCircle, Clock, UserPlus, CalendarDays, ClipboardCheck, Eye, HelpCircle, MessageCircle, MoreHorizontal, Phone, Plus, Search } from "lucide-react";
import { toast } from "sonner";
import { 
  type Lead, 
  type LeadFollowUp, 
  type LeadInterest,
  type Property, 
  type Project,
  leads as sampleLeads, 
  properties as sampleProperties,
  projects as sampleProjects,
} from "@/data/admin-sample";
import { 
  loadLeadFollowUpList, 
  loadLeadList, 
  appendLeadFollowUpToStorage,
  saveLeadList,
} from "@/lib/admin-storage";
import { evaluateInstallmentStatus, getTodayDateString } from "@/lib/installment-notifications";
import { isNotificationForUser } from "@/lib/notifications";
import { commercialDay, commercialQueueGroups, hasRecordedContact } from "@/lib/commercial-queue";
import { isCommercialContact } from "@/lib/lead-follow-up";
import { normalizeLeadInterests } from "@/lib/lead-interests";
import { isMockDataMode } from "@/lib/data-mode";
import { 
  loadEverpropLeads, 
  loadEverpropCatalog, 
  updateEverpropLead, 
  updateEverpropLeadProperty,
  createEverpropLeadFollowUp,
  loadEverpropAllFollowUps,
  loadEverpropTodayVisits,
  type TodayVisits,
} from "@/lib/everprop-api";
import { useCurrentSession } from "@/hooks/use-current-session";
import { useDashboardMode } from "@/lib/dashboard-context";
import { useLeadAdvisors } from "@/hooks/use-lead-advisors";
import { LeadFollowUpEditor } from "@/components/admin/LeadFollowUpEditor";
import { LeadStageUpdateModal } from "@/components/admin/LeadStageUpdateModal";
import { useDiscardReasonPrompt } from "@/components/admin/DiscardReasonDialog";
import type { DiscardReason } from "@/lib/lead-discard-reason";
import { AdminMonthBalanceWidget } from "@/components/admin/advisor/AdminMonthBalanceWidget";
import { AdvisorDayGuide } from "@/components/admin/advisor/AdvisorDayGuide";
import { MONTH_BALANCE_EVENT, QuickActionsMenu, QuickActionsSheet } from "@/components/admin/QuickActionsSheet";
import { leadInitials } from "@/lib/advisor-day-guide";
import { Button } from "@/components/ui/button";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import { getLeadFollowUps, parseArgentinaDate } from "@/lib/lead-follow-up";
import { cn } from "@/lib/utils";
import { leadPortfolioBadge } from "@/lib/portfolio-api";
import { LeadPortfolioBadge } from "@/components/admin/LeadPortfolioBadge";

const STAGE_OPTIONS: { id: Lead["stage"]; label: string; apiCode: string; color: string }[] = [
  { id: "new", label: "Nuevo", apiCode: "NEW", color: "bg-slate-100 text-slate-800 border-slate-300 dark:bg-slate-800 dark:text-slate-200 dark:border-slate-700" },
  { id: "contacted", label: "Contactado", apiCode: "CONTACTED", color: "bg-blue-100 text-blue-900 border-blue-300 dark:bg-blue-950/80 dark:text-blue-200 dark:border-blue-800" },
  { id: "visiting", label: "Visita Agendada", apiCode: "VISIT_SCHEDULED", color: "bg-purple-100 text-purple-900 border-purple-300 dark:bg-purple-950/80 dark:text-purple-200 dark:border-purple-800" },
  { id: "negotiation", label: "Negociación", apiCode: "NEGOTIATION", color: "bg-amber-100 text-amber-900 border-amber-300 dark:bg-amber-950/80 dark:text-amber-200 dark:border-amber-800" },
  { id: "closing", label: "Cerrado / Ganado", apiCode: "WON", color: "bg-emerald-100 text-emerald-900 border-emerald-300 dark:bg-emerald-950/80 dark:text-emerald-200 dark:border-emerald-800" },
  { id: "discarded", label: "Descartado", apiCode: "LOST", color: "bg-slate-100 text-slate-700 border-slate-300 dark:bg-slate-800 dark:text-slate-200" },
];

// Phone carousel order (EVP-216): the most urgent light first.
const FOCUS_ORDER = ["overdue", "today", "new", "visits", "portfolio"] as const;
type FocusFilter = typeof FOCUS_ORDER[number];

function interestParts(property?: Property, interest?: LeadInterest, project?: Project) {
  const unit = (property?.unitNumber || interest?.unitNumber)?.trim();
  const sector = (property?.sectorName || interest?.sectorName)?.trim();
  const unitPrefix = property?.propertyType === "apartment" || interest?.category === "edificio" ? "Departamento" : "Lote";
  return [project?.name || interest?.projectName,
    sector && (/^manzana\b/i.test(sector) ? sector : `Manzana ${sector}`),
    unit ? (/^(lote|departamento)\b/i.test(unit) ? unit : `${unitPrefix} ${unit}`) : property?.title || interest?.propertyTitle,
  ].filter((part): part is string => Boolean(part));
}

function interestLabel(property?: Property, interest?: LeadInterest, project?: Project) {
  return interestParts(property, interest, project).join(" · ") || "Sin inmueble vinculado";
}

function InterestText({ parts }: { parts: string[] }) {
  return parts.length ? <span className="day-parts">{parts.map(part => <span key={part}>{part}</span>)}</span> : <span>Sin inmueble vinculado</span>;
}

export default function AdvisorCockpit() {
  const { user } = useCurrentSession();
  const { globalSelectedAgentId, setGlobalSelectedAgentId } = useDashboardMode();
  const { advisors } = useLeadAdvisors(user?.role === "ADMIN");
  const [leads, setLeads] = useState<Lead[]>([]);
  const [followUps, setFollowUps] = useState<LeadFollowUp[]>([]);
  const [properties, setProperties] = useState<Property[]>([]);
  const [projects, setProjects] = useState<Project[]>([]);
  const [apiVisits, setApiVisits] = useState<TodayVisits | null>(null);
  const [expiringPortfolio, setExpiringPortfolio] = useState<ExpiringPortfolio[] | null>(isMockDataMode ? [] : null);
  const [visitsError, setVisitsError] = useState(false);
  const [loadError, setLoadError] = useState("");
  const [clock, setClock] = useState(() => new Date());
  const [isLoaded, setIsLoaded] = useState(false);
  const [loadedUserId, setLoadedUserId] = useState<string>();
  const [searchQuery, setSearchQuery] = useState("");
  const [activeQueueFilter, setActiveQueueFilter] = useState<"all" | "overdue" | "today" | "new" | "visits" | "portfolio">("all");
  const [selectedProperties, setSelectedProperties] = useState<Record<string, string>>({});
  const [followUpLead, setFollowUpLead] = useState<Lead | null>(null);
  const [stageUpdateLead, setStageUpdateLead] = useState<Lead | null>(null);
  const { askDiscardReason, discardReasonDialog } = useDiscardReasonPrompt();
  const [showMonthBalance, setShowMonthBalance] = useState(false);
  const { installments, error: collectionsError } = useCollections();

  // Carga de datos inicial y sincronización en tiempo real
  useEffect(() => {
    let active = true;
    let loading = false;
    let refreshPending = false;

    async function loadData() {
      if (loading) { refreshPending = true; return; }
      loading = true;
      let loadedLeads: Lead[] = [];
      let loadedFollowUps: LeadFollowUp[] = [];
      let loadedProperties: Property[] = isMockDataMode ? sampleProperties : [];
      let loadedProjects: Project[] = isMockDataMode ? sampleProjects : [];


      if (!isMockDataMode) {
        try {
          const [apiLeads, catalog, apiFollowUps, visits, portfolio] = await Promise.all([
            loadEverpropLeads(),
            loadEverpropCatalog(),
            loadEverpropAllFollowUps(),
            loadEverpropTodayVisits().catch(() => null),
            loadExpiringPortfolio().catch(() => null),
          ]);
          if (active) {
            setApiVisits(visits);
            setExpiringPortfolio(portfolio);
            setVisitsError(visits === null);
            loadedLeads = apiLeads;
            loadedProperties = catalog.properties;
            loadedProjects = catalog.projects;
            loadedFollowUps = apiFollowUps;
          }
        } catch (err) {
          console.error("Error loading leads from API:", err);
          if (active) { setLoadError("No pudimos actualizar los datos. Reintentaremos automáticamente."); setIsLoaded(true); }
          loading = false;
          if (active && refreshPending) { refreshPending = false; void loadData(); }
          return;
        }
      } else {
        loadedLeads = loadLeadList(sampleLeads, "c1");
        loadedFollowUps = loadLeadFollowUpList([], "c1");
      }

      if (active) {
        setLoadError("");
        setClock(new Date());
        setLeads(loadedLeads);
        setFollowUps(loadedFollowUps);
        setProperties(loadedProperties);
        setProjects(loadedProjects);
        setLoadedUserId(user?.id);

        setIsLoaded(true);
      }
      loading = false;
      if (active && refreshPending) { refreshPending = false; void loadData(); }
    }

    void loadData();

    const handleLeadsUpdated = () => {
      void loadData();
    };

    const refreshVisible = () => { if (document.visibilityState === "visible") void loadData(); };
    const refreshTimer = window.setInterval(refreshVisible, 30000);
    window.addEventListener("focus", refreshVisible);
    document.addEventListener("visibilitychange", refreshVisible);
    window.addEventListener("everprop_leads_updated", handleLeadsUpdated);
    let channel: BroadcastChannel | null = null;
    try {
      channel = new BroadcastChannel("everprop_leads");
      channel.onmessage = handleLeadsUpdated;
    } catch {
      // ignore
    }

    return () => {
      active = false;
      window.clearInterval(refreshTimer);
      window.removeEventListener("focus", refreshVisible);
      document.removeEventListener("visibilitychange", refreshVisible);
      window.removeEventListener("everprop_leads_updated", handleLeadsUpdated);
      channel?.close();
    };
  }, [user?.id]);

  const todayStr = commercialDay(clock);
  const todayFormatted = clock.toLocaleDateString("es-AR", {
    weekday: "long", day: "numeric", month: "long", timeZone: "America/Argentina/Buenos_Aires",
  });

  const overdueInstallmentsCount = useMemo(() => {
    const today = getTodayDateString();
    return installments.filter((inst) => {
      if (isMockDataMode && user && !isNotificationForUser(inst.advisorId, user)) return false;
      const { status } = evaluateInstallmentStatus(inst, today);
      return status === "OVERDUE";
    }).length;
  }, [installments, user]);

  // Filtrar leads del asesor comercial (si es admin, ve todos los leads de la empresa)
  const myLeads = useMemo(() => {
    if (!user) return [];
    let filtered = leads;
    if (isMockDataMode && user.role !== "ADMIN") {
      filtered = filtered.filter((lead) => String(lead.agentId) === String(user.id));
    } else if (user.role === "ADMIN" && globalSelectedAgentId !== "all") {
      filtered = filtered.filter((lead) => String(lead.agentId) === globalSelectedAgentId);
    }
    return filtered;
  }, [leads, user, globalSelectedAgentId]);

  const portfolioEntries = useMemo(() => (expiringPortfolio ?? [])
    .filter(entry => user?.role !== "ADMIN" || globalSelectedAgentId === "all" || entry.holder.id === globalSelectedAgentId)
    .filter(entry => !myLeads.some(lead => lead.id === entry.lead_id && (lead.stage === "closing" || lead.stage === "discarded"))), [expiringPortfolio, user, globalSelectedAgentId, myLeads]);
  const portfolioLeads = useMemo(() => new Set(portfolioEntries.map(entry => entry.lead_id)), [portfolioEntries]);

  // Cards, tabs and visible rows share exactly the same classified snapshot.
  const queueGroups = useMemo(() => commercialQueueGroups(myLeads, followUps, clock), [myLeads, followUps, clock]);
  const waitingCount = queueGroups.all.filter(item => item.priorityWeight > 0).length;
  const queueFilterLabels = {
    all: "Todos", overdue: "Vencidos", today: "Para hoy", new: "Nuevos",
  } as const;
  const overdueLeads = queueGroups.overdue;
  const todayLeads = queueGroups.today;
  const newLeads = queueGroups.new;
  const localVisitsToday = useMemo(() => myLeads.flatMap(lead => (lead.visits ?? [])
    .filter(visit => commercialDay(visit.scheduledAt) === todayStr && visit.status === "scheduled")
    .map(visit => ({ lead, scheduledAt: visit.scheduledAt, notes: visit.notes, propertyTitle: visit.propertyTitle || (!visit.propertyId ? "Oficina" : undefined) }))), [myLeads, todayStr]);
  const [visibleLeadCount, setVisibleLeadCount] = useState(4);
  const selectQueueFilter = (filter: typeof activeQueueFilter) => {
    setActiveQueueFilter(filter);
    setSearchQuery("");
    setVisibleLeadCount(4);
  };
  // Phones show one focus card per traffic light (EVP-216): the active light keeps its card in view.
  useEffect(() => {
    const track = document.getElementById("day-focus-track");
    const card = track?.children[FOCUS_ORDER.indexOf(activeQueueFilter as FocusFilter)] as HTMLElement | undefined;
    if (!track?.offsetParent || !card) return;
    // While this scroll animates, intermediate cards must not be taken as the user's choice.
    track.dataset.lockUntil = String(Date.now() + 700);
    // The first placement is instant: a smooth scroll started while the board animates in gets dropped.
    const instant = !track.dataset.placed || matchMedia("(prefers-reduced-motion: reduce)").matches;
    track.dataset.placed = "1";
    track.scrollTo({ left: card.offsetLeft - (track.firstElementChild as HTMLElement).offsetLeft, behavior: instant ? "auto" : "smooth" });
  }, [activeQueueFilter, isLoaded]);
  // Swiping settles on a card, then that card's light becomes the active filter.
  const onFocusScroll = (event: UIEvent<HTMLDivElement>) => {
    const track = event.currentTarget;
    window.clearTimeout(Number(track.dataset.settle));
    track.dataset.settle = String(window.setTimeout(() => {
      if (Date.now() < Number(track.dataset.lockUntil ?? 0)) return;
      const cards = Array.from(track.children) as HTMLElement[];
      const distance = (card: HTMLElement) => Math.abs(card.offsetLeft - cards[0].offsetLeft - track.scrollLeft);
      const index = cards.reduce((best, card, i) => distance(card) < distance(cards[best]) ? i : best, 0);
      if (FOCUS_ORDER[index] !== activeQueueFilter) selectQueueFilter(FOCUS_ORDER[index]);
    }, 120));
  };

  const scheduledVisitsToday = useMemo(() => isMockDataMode ? localVisitsToday : apiVisits?.data ?? [], [localVisitsToday, apiVisits]);
  const visitsTotal = isMockDataMode ? localVisitsToday.length : apiVisits?.meta.total;

  // Cola prioritaria de acción
  const priorityQueue = useMemo(() => {
    let queue = activeQueueFilter === "portfolio" ? queueGroups.all.filter(item => portfolioLeads.has(item.lead.id)) : activeQueueFilter === "visits" ? queueGroups.all.filter(item => scheduledVisitsToday.some(visit => visit.lead.id === item.lead.id)) : queueGroups[activeQueueFilter];

    // Filtro de búsqueda por texto
    if (searchQuery.trim()) {
      const q = searchQuery.toLowerCase().trim();
      queue = queue.filter(({ lead }) => {
        const nameMatch = lead.name.toLowerCase().includes(q);
        const phoneMatch = lead.phone?.includes(q);
        const emailMatch = lead.email?.toLowerCase().includes(q);
        return nameMatch || phoneMatch || emailMatch;
      });
    }

    // Ordenar por urgencia descendente
    return [...queue].sort((a, b) => b.priorityWeight - a.priorityWeight);
  }, [queueGroups, activeQueueFilter, searchQuery, scheduledVisitsToday, portfolioLeads]);

  const focusCount = (filter: FocusFilter) => filter === "portfolio" ? expiringPortfolio === null ? undefined : portfolioEntries.length : filter === "visits" ? visitsTotal : queueGroups[filter].length;
  // Phones open once on the first light with contacts; tapping "Ver todos" keeps "all".
  useEffect(() => {
    const track = document.getElementById("day-focus-track");
    if (!isLoaded || activeQueueFilter !== "all" || track?.dataset.initialFilter || !matchMedia("(max-width: 767.98px)").matches) return;
    if (track) track.dataset.initialFilter = "1";
    const first = FOCUS_ORDER.find(filter => (filter === "portfolio" ? portfolioEntries.length : filter === "visits" ? visitsTotal ?? 0 : queueGroups[filter].length) > 0);
    if (first) setActiveQueueFilter(first);
  }, [isLoaded, activeQueueFilter, queueGroups, visitsTotal, portfolioEntries, expiringPortfolio]);

  // The "+" menu opens the balance from any screen: an event here, the hash after navigating.
  useEffect(() => {
    const open = () => setShowMonthBalance(true);
    if (window.location.hash === "#balance") open();
    window.addEventListener(MONTH_BALANCE_EVENT, open);
    return () => window.removeEventListener(MONTH_BALANCE_EVENT, open);
  }, []);

  // Manejo de cambio de etapa en 1 clic (por activo o general)
  async function handleStageChange(leadId: string, newStage: Lead["stage"], propertyId?: string, reason?: DiscardReason) {
    const targetLead = leads.find((l) => l.id === leadId);
    if (!targetLead) return;
    // EVP-235: a discard always carries its reason (the stage modal sends it; the day select asks here).
    const lostReason = newStage === "discarded" && targetLead.stage !== "discarded" ? (reason ?? await askDiscardReason(targetLead.name)) : undefined;
    if (lostReason === null) return;

    // Validación comercial: No se puede cambiar de etapa sin haber realizado al menos un seguimiento previo
    const hasFollowUp = hasRecordedContact(followUps, targetLead);
    if (!hasFollowUp && ["contacted", "visiting", "negotiation"].includes(newStage)) {
      toast.error("Es obligatorio registrar un seguimiento comercial antes de cambiar la etapa del lead.");
      setFollowUpLead(targetLead);
      return;
    }

    const targetPropId = propertyId || targetLead.propertyIds?.[0] || targetLead.interests?.[0]?.propertyId || targetLead.interests?.[0]?.unitId;
    const stageConfig = STAGE_OPTIONS.find((s) => s.id === newStage);


    try {
      // Sincronización API antes de confirmar el cambio
      if (!isMockDataMode) {
        const promises: Promise<unknown>[] = [
          updateEverpropLead(leadId, {
            stage: stageConfig?.apiCode || "NEW",
            ...(lostReason ? { lostReason } : {}),
          }),
        ];

        if (targetPropId) {
          promises.push(
            updateEverpropLeadProperty(leadId, targetPropId, {
              status: stageConfig?.apiCode || "NEW",
            }).catch((err) => {
              console.warn("Could not update property interest status on backend:", err);
            })
          );
        }

        await Promise.all(promises);
      }

      // Actualización local una vez confirmado el patch
      const updated = leads.map((l) => {
        if (l.id !== leadId) return l;

        // EVP-257: cada inmueble guarda su etapa. Si el lead aún no tiene intereses (datos legacy/mock),
        // se crean con la etapa vigente para que el cambio no se propague a los demás inmuebles.
        const baseInterests = l.interests?.length
          ? l.interests
          : normalizeLeadInterests(l, properties).map((interest) => ({ ...interest, status: l.stage }));
        const updatedInterests = targetPropId
          ? baseInterests.map((interest) => interest.propertyId === targetPropId || interest.unitId === targetPropId
            ? { ...interest, status: newStage }
            : interest)
          : baseInterests;

        return {
          ...l,
          stage: newStage,
          interests: updatedInterests,
        };
      });

      setLeads(updated);
      if (isMockDataMode) saveLeadList(updated, "c1");

      try {
        window.dispatchEvent(new Event("everprop_leads_updated"));
        const ch = new BroadcastChannel("everprop_leads");
        ch.postMessage({ type: "LEADS_UPDATED" });
        ch.close();
      } catch {
        // ignore
      }

      toast.success(`Etapa cambiada a "${stageConfig?.label || newStage}"`);
    } catch (err) {
      console.error("Error al actualizar etapa en backend:", err);
      toast.error("No se pudo actualizar la etapa en el servidor.");
    }
  }

  // Guardar seguimiento
  async function handleConfirmFollowUp(followUp: LeadFollowUp, target = followUpLead) {
    if (!target) return;

    // Confirm persistence before mutating the UI. Errors stay in the editor for retry.
    const recorded = isMockDataMode ? followUp : await createEverpropLeadFollowUp(target.id, {
      type: followUp.type, occurredAt: followUp.occurredAt, summary: followUp.summary,
      result: followUp.result, nextAction: followUp.nextAction,
      nextContactAt: followUp.nextContactAt, agentId: followUp.agentId,
    });
    if (!isMockDataMode) setExpiringPortfolio(await loadExpiringPortfolio().catch(() => null));
    setFollowUps(isMockDataMode
      ? appendLeadFollowUpToStorage(recorded, followUps, target.companyId)
      : [recorded, ...followUps]);
    setLeads((prev) => prev.map((item) => item.id === target.id ? {
      ...item,
      followUpUpdatedAt: isCommercialContact(recorded) && (!item.followUpUpdatedAt || recorded.occurredAt > item.followUpUpdatedAt)
        ? recorded.occurredAt : item.followUpUpdatedAt,
      lastActivity: recorded.occurredAt,
    } : item));

    toast.success("Seguimiento registrado con éxito.");
    const recordedLead = target;
    setFollowUpLead(null);
    if (isCommercialContact(recorded)) setStageUpdateLead(recordedLead);
  }

  // Confirmación de nueva etapa post-seguimiento
  async function handleConfirmStageUpdate(newStage: Exclude<Lead["stage"], "new">, lostReason?: DiscardReason) {
    if (!stageUpdateLead) return;
    // EVP-257: la etapa cambia en el inmueble elegido en la card, no siempre en el primero.
    await handleStageChange(stageUpdateLead.id, newStage, contactFor(stageUpdateLead).propertyId, lostReason);
    setStageUpdateLead(null);
  }

  if (!isLoaded) {
    return (
      <div className="space-y-6">
        <div className="h-28 animate-pulse rounded-2xl bg-slate-100" />
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
          {[1, 2, 3, 4].map((i) => (
            <div key={i} className="h-28 animate-pulse rounded-2xl bg-slate-100" />
          ))}
        </div>
        <div className="h-96 animate-pulse rounded-2xl bg-slate-100" />
      </div>
    );
  }

  // One place for the selected property, WhatsApp text and phone: rows and focus cards must agree.
  function contactFor(lead: Lead) {
    const interests = lead.interests ?? [];
    const fallbackIds = interests.length === 0 ? (lead.propertyIds ?? []) : [];
    const interestItems = interests.length > 0
      ? interests.map((entry) => {
          const itemPropId = entry.unitId || entry.propertyId;
          const itemProp = itemPropId ? properties.find((p) => p.id === itemPropId) : undefined;
          const itemProject = projects.find((proj) => proj.id === (itemProp?.projectId || entry.projectId || lead.projectId));
          return {
            key: entry.id,
            propertyId: itemPropId,
            interest: entry,
            property: itemProp,
            project: itemProject,
            label: interestLabel(itemProp, entry, itemProject),
          };
        })
      : fallbackIds.map((id) => {
          const itemProp = properties.find((p) => p.id === id);
          const itemProject = projects.find((proj) => proj.id === (itemProp?.projectId || lead.projectId));
          return {
            key: id,
            propertyId: id,
            interest: undefined,
            property: itemProp,
            project: itemProject,
            label: interestLabel(itemProp, undefined, itemProject),
          };
        });
    const selectedKey = selectedProperties[lead.id] || interestItems[0]?.key || "";
    const selected = interestItems.find((item) => item.key === selectedKey) ?? interestItems[0];
    const property = selected?.property;
    const interest = selected?.interest;
    const project = selected?.project ?? projects.find((entry) => entry.id === lead.projectId);
    const propertyLabel = selected?.label || interestLabel(property, interest, project);
    // Para los modales y el WhatsApp: solo un inmueble o proyecto real, nunca "Sin inmueble vinculado".
    const workedPropertyLabel = selected && interestParts(property, interest, project).length ? propertyLabel : undefined;
    const message = leadWhatsAppMessage({ id: lead.id, name: lead.name, propertyTitle: workedPropertyLabel });
    return { interestItems, selectedKey, propertyId: selected?.propertyId, interest, property, project, propertyLabel, workedPropertyLabel, message, phone: lead.phone?.replace(/[^+0-9]/g, "") };
  }
  function contactActions(lead: Lead, phone: string | undefined, message: string) {
    return phone ? <><a className="mi-day-secondary" href={`https://wa.me/${phone.replace(/\D/g, "")}?text=${encodeURIComponent(message)}`} target="_blank" rel="noopener noreferrer" title="WhatsApp"><MessageCircle aria-hidden /><span className="day-action-label">WhatsApp</span></a><a className="mi-day-primary" href={`tel:${phone}`} onClick={() => setFollowUpLead(lead)}><Phone aria-hidden />Llamar</a></> : <Link className="mi-day-primary" href={`/admin/leads/${lead.id}`}>Ver cliente</Link>;
  }
  const timeLabel = (value: string) => new Date(value).toLocaleTimeString("es-AR", { hour: "2-digit", minute: "2-digit", hourCycle: "h23", timeZone: "America/Argentina/Buenos_Aires" });
  const focusCards = ([
    { filter: "overdue", label: "Vencidos", short: "Vencidos", color: "day-rose", empty: "No tenés seguimientos vencidos", reason: "Su seguimiento está vencido" },
    { filter: "today", label: "Para hoy", short: "Para hoy", color: "day-amber", empty: "Nada pendiente para hoy", reason: "Acordaste contactarlo hoy" },
    { filter: "new", label: "Nuevos", short: "Nuevos", color: "day-blue", empty: "No hay leads nuevos sin contacto", reason: "Todavía no lo contactaste" },
    { filter: "visits", label: "Citas", short: "Citas", color: "day-green", empty: "No tenés citas para hoy", reason: "" },
    { filter: "portfolio", label: "Cartera por vencer", short: "Cartera", color: "day-amber", empty: expiringPortfolio === null ? "No pudimos cargar tu cartera" : "No tenés cartera por vencer", reason: "La protección está por vencer" },
  ] as const).map(card => {
    const count = focusCount(card.filter);
    if (card.filter === "visits") {
      const visit = scheduledVisitsToday[0];
      const lead = visit && (myLeads.find(entry => entry.id === visit.lead.id) ?? null);
      return { ...card, count, name: visit?.lead.name, leadId: visit?.lead.id ?? undefined, lead, reason: visit ? `Visita ${visit.scheduledAt ? `a las ${timeLabel(visit.scheduledAt)}` : "hoy"}` : "" };
    }
    if (card.filter === "portfolio") {
      const entry = portfolioEntries[0];
      const lead = myLeads.find(item => item.id === entry?.lead_id) ?? null;
      return { ...card, count, name: entry?.lead_name, leadId: entry?.lead_id, lead };
    }
    const top = [...queueGroups[card.filter]].sort((a, b) => b.priorityWeight - a.priorityWeight)[0];
    return { ...card, count, name: top?.lead.name, leadId: top?.lead.id, lead: top?.lead ?? null };
  });
  const activeFocus = focusCards.find(card => card.filter === activeQueueFilter);
  // The active card already shows the first person; the list below continues after it.
  const skipFirst = Boolean(activeFocus && activeFocus.filter !== "visits" && !searchQuery);

  return (
    <div className="advisor-workspace mi-day day-board">
      {discardReasonDialog}
      <header className="day-heading">
        {/* EVP-220: one row on desktop — greeting left, advisor filter and a single "+ Crear" right. */}
        <div className="day-heading-title"><p className="day-muted">{todayFormatted}</p><h1>Hola, {user?.name?.split(" ")[0] || "de nuevo"}</h1></div>
        <div className="day-heading-actions">
          {user?.role === "ADMIN" && <label>Asesor <select value={globalSelectedAgentId} onChange={e => setGlobalSelectedAgentId(e.target.value)}><option value="all">Todo el equipo</option>{advisors.map(advisor => <option key={advisor.id} value={advisor.id}>{advisor.name}</option>)}</select></label>}
          <span className="day-desktop-only"><QuickActionsMenu showStats={user?.role === "ADMIN"} /></span>
          {/* Advisors and admins reach these from the dock "+"; other roles have no dock, so the same menu sits here on phones. */}
          {user?.role !== "ADVISOR" && user?.role !== "ADMIN" && <QuickActionsSheet onBalance={() => setShowMonthBalance(true)} trigger={<button type="button" className="day-quick-trigger" aria-label="Crear o registrar"><Plus aria-hidden /></button>} />}
        </div>
      </header>
      {loadError && <p role="alert" className="day-alert">{loadError}</p>}
      {!isMockDataMode && expiringPortfolio === null && isLoaded && <p role="status" className="day-alert">No pudimos cargar la cartera. Volveremos a intentar al actualizar.</p>}
      {showMonthBalance && <AdminMonthBalanceWidget leads={myLeads} followUps={followUps} properties={properties} projects={projects} />}
      <section className="day-traffic" aria-label="Semáforo de urgencia">
        {([
          { filter: "overdue", count: overdueLeads.length, one: "Seguimiento vencido", many: "Seguimientos vencidos", color: "day-rose", Icon: AlertCircle },
          { filter: "today", count: todayLeads.length, one: "Lead por contactar hoy", many: "Leads por contactar hoy", color: "day-amber", Icon: Clock },
          { filter: "new", count: newLeads.length, one: "Lead nuevo sin contacto", many: "Leads nuevos sin contacto", color: "day-blue", Icon: UserPlus },
          { filter: "visits", count: visitsTotal, one: "Cita agendada para hoy", many: "Citas agendadas para hoy", color: "day-green", Icon: CalendarDays },
          { filter: "portfolio", count: expiringPortfolio === null ? undefined : portfolioEntries.length, one: "Cartera por vencer", many: "Cartera por vencer", color: "day-amber", Icon: Clock },
        ] as const).map(({ filter, count, one, many, color, Icon }, index) => <button key={filter} type="button" className={cn("day-traffic-card", color, count === 0 && "day-traffic-zero")} aria-pressed={activeQueueFilter === filter} onClick={() => selectQueueFilter(filter)}><Icon aria-hidden /><strong>{loadError ? "—" : count ?? "—"}</strong><span>{count === 1 ? one : many}</span><small aria-hidden>{focusCards[index].short}</small></button>)}
      </section>
      <button
        type="button"
        className="day-mobile-all-filter"
        aria-pressed={activeQueueFilter === "all"}
        onClick={() => selectQueueFilter("all")}
      >
        Ver todos los leads ({queueGroups.all.length})
      </button>
      <div id="day-focus-track" className="day-focus-track" onScroll={onFocusScroll} aria-label="Próximo contacto por semáforo" role="group">
        {focusCards.map(card => {
          const contact = card.lead ? contactFor(card.lead) : null;
          // Compact row: tapping the card opens the client (WhatsApp, result); only the call stays one tap away.
          return <section key={card.filter} className={cn("day-focus-card", card.color)} aria-label={`${card.label}: ${card.name ?? card.empty}`}>
            {card.name && !loadError && <span className="day-focus-avatar" aria-hidden>{leadInitials(card.name)}</span>}
            <div className="day-focus-body">
              <p className="day-focus-kicker">{card.label}{card.name && card.count ? ` · 1 de ${card.count}` : ""}</p>
              {loadError ? <h3>No pudimos actualizar tus contactos</h3> : card.name ? <>
                <h3>{card.leadId ? <Link href={`/admin/leads/${card.leadId}`}>{card.name}</Link> : card.name}</h3>
                <p>{[contact?.propertyLabel ?? "Sin inmueble vinculado", card.reason].filter(Boolean).join(" · ")}</p>
              </> : <><h3>{card.empty}</h3><p>Deslizá o tocá otra luz.</p></>}
            </div>
            {card.name && !loadError && <div className="day-focus-actions">{contact?.phone
              ? <a className="day-focus-call" href={`tel:${contact.phone}`} onClick={() => card.lead && setFollowUpLead(card.lead)} aria-label={`Llamar a ${card.name}`}><Phone aria-hidden /></a>
              : <Link className="day-focus-call" href={card.leadId ? `/admin/leads/${card.leadId}` : "/admin/agenda"} aria-label={card.leadId ? `Ver a ${card.name}` : "Ver en la agenda"}>{card.leadId ? <ArrowRight aria-hidden /> : <CalendarDays aria-hidden />}</Link>}</div>}
          </section>;
        })}
      </div>
      <div className="day-grid">

        <section className={cn("day-card day-next", activeFocus && !searchQuery && priorityQueue.length === 0 && "day-next-covered")} aria-labelledby="day-next-title">
          <div className="day-section-head"><h2 id="day-next-title"><span className={cn(skipFirst && "day-desktop-only")}>A quién llamar</span>{skipFirst && <span className="day-mobile-only">Después en {activeFocus?.label.toLowerCase()}</span>}</h2><p className="day-meta">Ordenados por urgencia</p></div>
          <div className="day-filters">
            <label className="day-search"><Search aria-hidden /><span className="sr-only">Buscar por nombre, teléfono o email</span><input value={searchQuery} onChange={e => { setSearchQuery(e.target.value); setVisibleLeadCount(4); }} placeholder="Buscar cliente…" /></label>
            <div role="group" aria-label="Filtrar por seguimiento" className="day-filter-options">{(["all", "overdue", "today", "new"] as const).map(filter => <button key={filter} type="button" aria-pressed={activeQueueFilter === filter} onClick={() => selectQueueFilter(filter)}>{queueFilterLabels[filter]} · {queueGroups[filter].length}</button>)}</div>
          </div>
          <div id="commercial-lead-results" className={cn(skipFirst && "day-skip-first")}>
            {skipFirst && priorityQueue.length === 1 && <p className="day-mobile-only day-muted">No hay más en {activeFocus?.label.toLowerCase()}. Deslizá arriba para ver el siguiente semáforo.</p>}
            {priorityQueue.slice(0, visibleLeadCount).map(item => {
              const { lead } = item;
              const { interestItems, selectedKey, interest, property, project, message, phone } = contactFor(lead);
              const status = item.isOverdue ? "Vencido" : item.isDueToday ? "Vence hoy" : item.isNew ? "Sin contacto previo" : "Al día";
              const color = item.isOverdue ? "day-rose" : item.isDueToday ? "day-amber" : item.isNew ? "day-blue" : "day-green";
              const lastInteractionAt = [item.state.lastContactAt, getLeadFollowUps(followUps, lead.id, lead.companyId)[0]?.occurredAt,
                "lastContactAt" in lead && typeof lead.lastContactAt === "string" ? lead.lastContactAt : undefined,
                lead.followUpUpdatedAt, lead.lastActivity,
              ].find(value => value && !Number.isNaN(parseArgentinaDate(value).getTime()));
              return <article className="day-next-row" key={lead.id}>
                <span className={cn("day-avatar", color)} aria-hidden>{leadInitials(lead.name)}</span>
                <div className="day-person"><div className="day-person-head"><Link href={`/admin/leads/${lead.id}`}>{lead.name}</Link><DropdownMenu><DropdownMenuTrigger type="button" className="day-mobile-more lead-more-trigger" aria-label={`Más acciones para ${lead.name}`}><MoreHorizontal aria-hidden="true" /></DropdownMenuTrigger><DropdownMenuContent align="end" sideOffset={6} className="lead-more-menu"><DropdownMenuItem onClick={() => setFollowUpLead(lead)}><ClipboardCheck aria-hidden="true" />Registrar resultado</DropdownMenuItem><DropdownMenuItem render={<Link href={`/admin/leads/${lead.id}`} />}><Eye aria-hidden="true" />Ver ficha</DropdownMenuItem></DropdownMenuContent></DropdownMenu></div><div className="day-person-badges"><span className={cn("day-chip", color)}>{status}</span><LeadPortfolioBadge badge={leadPortfolioBadge(lead)} /></div><div className="day-property-box">{interestItems.length <= 1 && <p className="day-property"><InterestText parts={interestParts(property, interest, project)} /></p>}{interestItems.length > 1 && <label className="day-property-select"><span>Intereses ({interestItems.length})</span><select aria-label={`Inmuebles de ${lead.name}`} value={selectedKey} onChange={event => setSelectedProperties(previous => ({ ...previous, [lead.id]: event.target.value }))}>{interestItems.map(option => (
                    <option key={option.key} value={option.key}>{option.label}</option>
                  ))}</select></label>}</div>{lastInteractionAt && !item.isNew ? <p className="day-meta">Último contacto: {parseArgentinaDate(lastInteractionAt).toLocaleString("es-AR", { timeZone: "America/Argentina/Buenos_Aires", day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit", hourCycle: "h23" })}</p> : null}
                  <p className="day-stage">Etapa: <strong>{STAGE_OPTIONS.find(option => option.id === (interest?.status || lead.stage))?.label ?? "Nuevo"}</strong></p></div>
                <div className="day-row-actions">
                  {contactActions(lead, phone, message)}
                  <Button variant="ghost" className="day-record" title="Registrar resultado" onClick={() => setFollowUpLead(lead)}><ClipboardCheck aria-hidden /><span className="day-action-label">Registrar resultado</span></Button>
                </div>
              </article>;
            })}
            {priorityQueue.length === 0 && <div className="day-empty"><h3>{loadError ? "No pudimos actualizar tus contactos" : searchQuery || activeQueueFilter !== "all" ? "No hay clientes con este filtro" : "No tenés contactos pendientes"}</h3><p>{loadError ? "Reintentaremos automáticamente." : "Podés revisar tu agenda o buscar entre todos tus leads."}</p><Link className="mi-day-secondary" href="/admin/leads">Ver mis leads</Link></div>}
          </div>
          {priorityQueue.length > visibleLeadCount && <Button variant="outline" className="day-show-more" onClick={() => setVisibleLeadCount(count => count + 5)}>Ver más clientes ({priorityQueue.length - visibleLeadCount})</Button>}
        </section>


        <aside className="day-side" aria-label="Tu día">
        <section className="day-focus" aria-labelledby="day-waiting">
          <div className="day-section-head"><h2 id="day-waiting">Esperan tu llamado</h2><span className="day-chip day-chip-urgent">{loadError ? "—" : overdueLeads.length === 0 ? "Sin atrasados" : `${overdueLeads.length} ${overdueLeads.length === 1 ? "atrasado" : "atrasados"}`}</span></div>
          <div className="day-number">{loadError ? "—" : waitingCount}</div>
          <div className="day-progress" role="meter" aria-label="Contactos atrasados entre los pendientes" aria-valuemin={0} aria-valuemax={Math.max(1, waitingCount)} aria-valuenow={overdueLeads.length}><i style={{ width: `${waitingCount ? overdueLeads.length / waitingCount * 100 : 0}%` }} /></div>
          <AdvisorDayGuide userId={user?.id || ""} day={todayStr} queue={queueGroups.all} ready={!loadError && loadedUserId === user?.id} onSave={handleConfirmFollowUp} />
        </section>
        <section className="day-card day-agenda" aria-labelledby="day-agenda-title">
          <div className="day-section-head"><h2 id="day-agenda-title">Hoy en tu agenda</h2><span className="day-chip day-purple">{visitsTotal ?? "—"}</span></div>
          {scheduledVisitsToday.map((visit, index) => <div className="day-agenda-row" key={`${visit.lead.id}-${index}`}><span className="day-chip day-purple">{visit.scheduledAt ? new Date(visit.scheduledAt).toLocaleTimeString("es-AR", { hour: "2-digit", minute: "2-digit", hourCycle: "h23", timeZone: "America/Argentina/Buenos_Aires" }) : "Hoy"}</span><div><h3>Visita agendada</h3><Link href={visit.lead.id ? `/admin/leads/${visit.lead.id}` : "/admin/agenda"}>{visit.lead.name}</Link>{visit.propertyTitle && <p className="day-muted">{visit.propertyTitle}</p>}{visit.notes && <p className="day-muted">{visit.notes}</p>}</div></div>)}
          {scheduledVisitsToday.length === 0 && <div className="day-empty"><CalendarDays aria-hidden /><h3>{visitsError ? "No pudimos cargar tus citas" : "Hoy tenés espacio en tu agenda"}</h3><p>{visitsError ? "Reintentaremos automáticamente. Podés consultar tu agenda." : "Tus visitas agendadas para hoy van a aparecer acá."}</p></div>}
          <Link className="mi-day-secondary" href="/admin/agenda">Abrir agenda <ArrowRight aria-hidden /></Link>
        </section>

        {FINAL_DELIVERY_ENABLED && <section className="day-card day-dues" aria-labelledby="day-dues-title"><div className="day-section-head"><h2 id="day-dues-title">Cuotas</h2>{!collectionsError && <span className={cn("day-chip", overdueInstallmentsCount > 0 && "day-rose")}>{overdueInstallmentsCount} vencidas</span>}</div><p className="day-muted" role={collectionsError ? "alert" : undefined}>{collectionsError || (overdueInstallmentsCount ? "Revisá los saldos pendientes de tus clientes." : "No tenés cuotas vencidas en tu cartera.")}</p><Link className="mi-day-secondary" href="/admin/cobranzas?status=overdue">Ver cuotas</Link></section>}
        <section className="day-card day-messages" aria-labelledby="day-messages-title"><div className="day-section-head"><h2 id="day-messages-title">Mensajes</h2><MessageCircle aria-hidden /></div><div className="day-empty"><h3>Seguí la conversación</h3><p>Revisá los últimos mensajes de tus clientes en la bandeja.</p></div><Link className="mi-day-secondary" href="/admin/conversaciones">Abrir mensajes <ArrowRight aria-hidden /></Link></section>
        <details className="day-card day-help"><summary><HelpCircle aria-hidden />¿Cómo hago…?</summary><p>Empezá por los contactos que esperan. Después de llamar, tocá «Registrar resultado» para guardar qué pasó y acordar el próximo paso.</p><Link className="mi-day-secondary" href="/admin/settings">Texto grande y configuración</Link></details>
        </aside>
      </div>

      {/* Modal de Registro de Seguimiento en 1 Clic */}
      {followUpLead && (
        <LeadFollowUpEditor
          className="mi-day"
          lead={followUpLead}
          propertyLabel={contactFor(followUpLead).workedPropertyLabel}
          onClose={() => setFollowUpLead(null)}
          onConfirm={handleConfirmFollowUp}
        />
      )}

      {/* Modal de Actualización de Etapa Post-Seguimiento */}
      {stageUpdateLead && (
        <LeadStageUpdateModal
          className="admin-workspace mi-day"
          open={Boolean(stageUpdateLead)}
          leadName={stageUpdateLead.name}
          currentStage={contactFor(stageUpdateLead).interest?.status || stageUpdateLead.stage}
          propertyLabel={contactFor(stageUpdateLead).workedPropertyLabel}
          onClose={() => setStageUpdateLead(null)}
          onConfirm={handleConfirmStageUpdate}
        />
      )}
    </div>
  );
}






