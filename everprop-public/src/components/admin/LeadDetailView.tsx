"use client";

import { leadWhatsAppMessage } from "@/lib/lead-whatsapp-message";
import { useCallback, useEffect, useMemo, useRef, useState, type KeyboardEvent } from "react";
import Link from "next/link";
import { useRouter } from "next/navigation";
import {
  ArrowLeft,
  Building2,
  Calculator,
  ChevronDown,
  CircleAlert,
  CircleCheck,
  Clock3,
  Edit3,
  ExternalLink,
  IdCard,
  Layers3,
  Mail,
  MessageCircle,
  MoreHorizontal,
  Phone,
  Plus,
  RefreshCw,
  ShieldCheck,
  StickyNote,
  Trash2,
  UserPlus,
  UserRound,
} from "lucide-react";
import { toast } from "sonner";

import {
  leads as sampleLeads,
  projects as sampleProjects,
  properties as sampleProperties,
  type Lead,
  type LeadFollowUp,
  type LeadInterest,
  type LeadInterestCategory,
  type Project,
  type Property,
  type Visit,
} from "@/data/admin-sample";
import { getAdvisor } from "@/data/auth-sample";
import {
  appendLeadFollowUpToStorage,
  loadLeadFollowUpList,
  loadLeadList,
  loadProjectList,
  loadPropertyList,
  saveLeadList,
  savePropertyList,
} from "@/lib/admin-storage";
import {
  createInterestForProperty,
  getInterestAssetIds,
  getInterestPendingFields,
  normalizeLeadInterests,
  syncLeadWithInterests,
} from "@/lib/lead-interests";
import { useAuth } from "@/lib/auth-context";
import { createNotification } from "@/lib/notifications";
import { getLeadFollowUps, isCommercialContact } from "@/lib/lead-follow-up";
import { isMockDataMode } from "@/lib/data-mode";
import {
  loadEverpropLeads,
  deleteEverpropLead,
  loadEverpropLeadById,
  isLeadVersionConflict,
  LEAD_VERSION_CONFLICT_MESSAGE,
  loadEverpropCatalog,
  updateEverpropLead,
  loadEverpropLeadFollowUps,
  createEverpropLeadFollowUp,
  attachEverpropLeadProperty,
  createEverpropLeadInterest,
  updateEverpropLeadInterest,
  deleteEverpropLeadInterest,
  loadEverpropVisits,
  createEverpropVisit,
  cancelEverpropVisit,
} from "@/lib/everprop-api";
import { cn } from "@/lib/utils";
import { useIsMobile } from "@/hooks/use-mobile";
import { Button } from "@/components/ui/button";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import VisitManager from "@/components/admin/VisitManager";
import FinancingCalculator from "@/components/admin/FinancingCalculator";
import { LeadInterestEditor } from "@/components/admin/LeadInterestEditor";
import { LeadProfileEditor } from "@/components/admin/LeadProfileEditor";
import { LeadAdvisorEditor } from "@/components/admin/LeadAdvisorEditor";
import { LeadFollowUpEditor } from "@/components/admin/LeadFollowUpEditor";
import { LeadFollowUpStatus } from "@/components/admin/LeadFollowUpStatus";
import { LeadFollowUpTimeline } from "@/components/admin/LeadFollowUpTimeline";
import { LeadStageUpdateModal } from "@/components/admin/LeadStageUpdateModal";
import { discardReasonText, type DiscardReason } from "@/lib/lead-discard-reason";
import { LeadPortfolioPanel, type PortfolioAddState } from "@/components/admin/LeadPortfolioPanel";
import { LeadPortfolioBadge } from "@/components/admin/LeadPortfolioBadge";
import type { PortfolioBadge } from "@/lib/portfolio-api";
import { FINAL_DELIVERY_ENABLED } from "@/lib/release-visibility";
import { LeadFinancingAgreements } from "@/components/admin/LeadFinancingAgreements";
import { LeadExtendedProfileSection } from "@/components/admin/LeadExtendedProfileSection";
import { cleanProfile, mapApiProfile, validateProfile, type LeadExtendedProfile } from "@/lib/lead-extended-profile";

const CATEGORY_LABELS: Record<LeadInterestCategory, string> = {
  loteo: "Loteos",
  edificio: "Edificios",
  comercial: "Locales y cocheras",
};

const STAGE_LABELS: Record<string, string> = {
  new: "Nuevo",
  contacted: "Contactado",
  visiting: "Visita Agendada",
  negotiation: "Negociación",
  closing: "Cierre / Ganado",
  discarded: "Descartado",
};

const STAGE_STYLES: Record<string, string> = {
  new: "border-slate-300 bg-slate-100 text-slate-800 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200",
  contacted: "border-blue-300 bg-blue-100 text-blue-900 dark:border-blue-800 dark:bg-blue-950/80 dark:text-blue-200",
  visiting: "border-purple-300 bg-purple-100 text-purple-900 dark:border-purple-800 dark:bg-purple-950/80 dark:text-purple-200",
  negotiation: "border-amber-300 bg-amber-100 text-amber-900 dark:border-amber-800 dark:bg-amber-950/80 dark:text-amber-200",
  closing: "border-emerald-300 bg-emerald-100 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/80 dark:text-emerald-200",
};

type InterestEditorState = { mode: "new" } | { mode: "edit"; interest: LeadInterest } | null;
type LeadDetailSection = "activity" | "client" | "interests" | "financing";

function formatMoney(amount: number, currency?: string | null) {
  const value = amount.toLocaleString("es-AR");
  return currency ? `${currency} ${value}` : `${value} (moneda no confirmada)`;
}

export default function LeadDetailView({ leadId, openFollowUp = false }: { leadId: string; openFollowUp?: boolean }) {
  const { currentUser } = useAuth();
  const canAssign = currentUser?.role === "ADMIN" || currentUser?.role === "ROTATOR";
  const showFinancing = FINAL_DELIVERY_ENABLED && currentUser?.role !== "ROTATOR";
  const router = useRouter();
  const [allLeads, setAllLeads] = useState<Lead[]>([]);
  const [lead, setLead] = useState<Lead | null>(null);
  const [allProperties, setAllProperties] = useState<Property[]>([]);
  const [allProjects, setAllProjects] = useState<Project[]>([]);
  const [loadError, setLoadError] = useState("");
  const [followUps, setFollowUps] = useState<LeadFollowUp[]>([]);
  const [activeSection, setActiveSection] = useState<LeadDetailSection>("activity");
  const [railOpen, setRailOpen] = useState(false);
  const isMobile = useIsMobile();
  const [advisorEditorOpen, setAdvisorEditorOpen] = useState(false);
  const [followUpEditorOpen, setFollowUpEditorOpen] = useState(openFollowUp);
  const [profileEditorOpen, setProfileEditorOpen] = useState(false);
  const [interestEditor, setInterestEditor] = useState<InterestEditorState>(null);
  const [interestToDelete, setInterestToDelete] = useState<LeadInterest | null>(null);
  const [leadToDelete, setLeadToDelete] = useState(false);
  const [stageUpdateModalOpen, setStageUpdateModalOpen] = useState(false);
  // EVP-180: draft of the "Datos del cliente" tab; null = untouched, shows what the API returned.
  const [profileDraft, setProfileDraft] = useState<LeadExtendedProfile | null>(null);
  const [profileErrors, setProfileErrors] = useState<Record<string, string>>({});
  const [savingClientProfile, setSavingClientProfile] = useState(false);
  // The API leaves DNI, CUIT, incomes and guarantor out for READ_ONLY and rejects its edits (403).
  const readOnlyProfile = currentUser?.apiRole === "READ_ONLY";
  const [portfolioBadge, setPortfolioBadge] = useState<PortfolioBadge | null>(null);
  const [portfolioAdd, setPortfolioAdd] = useState<PortfolioAddState>(null);
  const addToPortfolio = useRef<() => void>(null);
  const panelsTrackRef = useRef<HTMLDivElement>(null);

  // EVP-319: sincroniza la pestaña activa cuando en mobile se cambia de apartado con scroll horizontal.
  const selectSection = useCallback((nextSection: LeadDetailSection, scrollPanel = true) => {
    setActiveSection(nextSection);
    document.getElementById(`lead-tab-${nextSection}`)?.scrollIntoView({ block: "nearest", inline: "nearest" });
    if (!scrollPanel) return;
    const track = panelsTrackRef.current;
    if (!track || track.scrollWidth <= track.clientWidth + 4) return;
    const slide = track.querySelector<HTMLElement>(`[data-section="${nextSection}"]`);
    if (slide) track.scrollTo({ left: slide.offsetLeft, behavior: "smooth" });
  }, []);

  useEffect(() => {
    const track = panelsTrackRef.current;
    if (!track) return;
    const syncFromElement = (el: Element | null | undefined) => {
      const id = el?.getAttribute("data-section") as LeadDetailSection | null;
      if (!id) return;
      setActiveSection((prev) => {
        if (prev !== id) {
          document.getElementById(`lead-tab-${id}`)?.scrollIntoView({ block: "nearest", inline: "nearest" });
        }
        return id;
      });
    };

    if ("onscrollsnapchange" in HTMLElement.prototype) {
      const handleSnap = (event: Event) => {
        if (track.scrollWidth <= track.clientWidth + 4) return;
        syncFromElement((event as Event & { snapTargetInline?: Element | null }).snapTargetInline);
      };
      track.addEventListener("scrollsnapchange", handleSnap);
      return () => track.removeEventListener("scrollsnapchange", handleSnap);
    }

    const slides = Array.from(track.querySelectorAll<HTMLElement>("[data-section]"));
    if (slides.length === 0 || typeof IntersectionObserver === "undefined") return;
    const observer = new IntersectionObserver(
      (entries) => {
        if (track.scrollWidth <= track.clientWidth + 4) return;
        const settled = entries.find((entry) => entry.isIntersecting && entry.intersectionRatio >= 0.6);
        if (settled) syncFromElement(settled.target);
      },
      { root: track, threshold: 0.6 },
    );
    slides.forEach((slide) => observer.observe(slide));
    return () => observer.disconnect();
  }, [lead?.id, showFinancing]);

  useEffect(() => {
    let active = true;
    async function loadData() {
      if (!isMockDataMode) {
        try {
          const [singleLead, apiLeads, catalog, apiFollowUps, apiVisits] = await Promise.all([
            loadEverpropLeadById(leadId).catch(() => null),
            loadEverpropLeads().catch(() => []),
            loadEverpropCatalog(),
            loadEverpropLeadFollowUps(leadId),
            loadEverpropVisits(),
          ]);
          if (!active) return;
          const foundLead = singleLead ?? (apiLeads.find((candidate) => candidate.id === leadId) ?? null);
          setAllLeads(apiLeads.length > 0 ? apiLeads : (singleLead ? [singleLead] : []));
          setAllProperties(catalog.properties);
          setAllProjects(catalog.projects);
          setFollowUps(apiFollowUps);
          setLead(foundLead ? { ...foundLead, visits: apiVisits.filter((visit) => visit.leadId === leadId) } : null);
          return;
        } catch (e) {
          console.error("Error loading lead detail from API:", e);
          if (active) setLoadError("No se pudo cargar la ficha. Volvé a cargar la página para reintentar.");
          return;
        }
      }
      if (!active) return;
      const initialLeads = loadLeadList(sampleLeads, "c1");
      const foundLead = initialLeads.find((candidate) => candidate.id === leadId) ?? null;
      const companyId = foundLead?.companyId ?? "c1";
      setAllLeads(initialLeads);
      setAllProperties(loadPropertyList(sampleProperties, companyId));
      setAllProjects(loadProjectList(sampleProjects, companyId));
      setFollowUps(loadLeadFollowUpList([], companyId));
      setLead(foundLead);
    }
    void loadData();
    return () => {
      active = false;
    };
  }, [leadId]);

  const interests = useMemo(() => lead ? normalizeLeadInterests(lead, allProperties) : [], [allProperties, lead]);
  const projectById = useMemo(() => new Map(allProjects.map((project) => [project.id, project])), [allProjects]);
  const propertyById = useMemo(() => new Map(allProperties.map((property) => [property.id, property])), [allProperties]);

  function updateLeadData(nextLead: Lead) {
    if (!lead || nextLead.companyId !== lead.companyId) {
      toast.error("No se puede guardar información de otra empresa.");
      return;
    }
    const nextLeads = allLeads.map((candidate) => candidate.id === nextLead.id ? nextLead : candidate);
    if (isMockDataMode) saveLeadList(nextLeads, nextLead.companyId);
    setAllLeads(nextLeads);
    setLead(nextLead);
  }

  async function handleSaveProfile(nextLead: Lead) {
    if (!isMockDataMode) {
      try {
        const stageApiMap: Record<string, string> = {
          new: "NEW",
          contacted: "CONTACTED",
          visiting: "VISIT_SCHEDULED",
          negotiation: "NEGOTIATION",
          closing: "WON",
          discarded: "LOST",
        };
        const saved = await updateEverpropLead(nextLead.id, {
          name: nextLead.name,
          email: nextLead.email,
          phone: nextLead.phone,
          ...(nextLead.origin !== lead?.origin ? { origin: nextLead.origin } : {}),
          ...(nextLead.stage !== lead?.stage ? { stage: stageApiMap[nextLead.stage] || "NEW" } : {}),
          notes: nextLead.notes,
          version: nextLead.version,
        });
        const savedLead = { ...nextLead, version: saved?.version ?? nextLead.version };
        setLead(savedLead);
        setAllLeads(allLeads.map((c) => (c.id === nextLead.id ? savedLead : c)));
        setProfileEditorOpen(false);
        toast.success("Ficha del cliente actualizada en la base de datos");
        return;
      } catch (e: any) {
        if (isLeadVersionConflict(e) && lead) {
          // Show the other person's save behind the open editor; same key (lastActivity) keeps the draft mounted.
          const fresh = await loadEverpropLeadById(nextLead.id).catch(() => null);
          if (fresh) setLead({ ...fresh, lastActivity: lead.lastActivity });
          toast.warning(LEAD_VERSION_CONFLICT_MESSAGE);
          return;
        }
        toast.error("Error al actualizar lead: " + (e.message || "Error desconocido"));
        return;
      }
    }
    updateLeadData(nextLead);
    setProfileEditorOpen(false);
    toast.success("Ficha del cliente actualizada");
  }

  async function handleSaveClientProfile() {
    if (!lead || !profileDraft || savingClientProfile) return;
    const errors = validateProfile(profileDraft);
    setProfileErrors(errors);
    if (Object.keys(errors).length > 0) {
      toast.error("Revisá los datos marcados antes de guardar.");
      return;
    }
    const payload = cleanProfile(profileDraft);
    if (isMockDataMode) {
      updateLeadData({ ...lead, profile: payload as Record<string, unknown> });
      setProfileDraft(null);
      toast.success("Datos del cliente guardados");
      return;
    }
    setSavingClientProfile(true);
    try {
      await updateEverpropLead(lead.id, { profile: payload, version: lead.version });
      // Reload: the API is the source of truth for the merged profile and the new version.
      const fresh = await loadEverpropLeadById(lead.id);
      updateLeadData({ ...fresh, visits: lead.visits });
      setProfileDraft(null);
      toast.success("Datos del cliente guardados");
    } catch (e: unknown) {
      if (isLeadVersionConflict(e)) {
        // EVP-134: keep the draft, take the other save's version so the next click is a deliberate overwrite.
        const fresh = await loadEverpropLeadById(lead.id).catch(() => null);
        if (fresh) setLead({ ...lead, version: fresh.version });
        toast.warning("Otra persona modificó este lead mientras editabas. Tus datos siguen en el formulario: si guardás de nuevo, reemplazan los suyos.");
      } else {
        toast.error("No se pudieron guardar los datos del cliente: " + (e instanceof Error ? e.message : "Error desconocido"));
      }
    } finally {
      setSavingClientProfile(false);
    }
  }

  async function handleDeleteLead() {
    if (!lead) return;
    if (!isMockDataMode) {
      try {
        await deleteEverpropLead(lead.id);
        toast.success("Lead eliminado con éxito.");
        router.push("/admin/leads");
      } catch (e: any) {
        toast.error("Error al eliminar lead: " + (e.message || "Error desconocido"));
      }
      return;
    }
    const nextLeads = allLeads.filter((c) => c.id !== lead.id);
    saveLeadList(nextLeads, lead.companyId);
    toast.success("Lead eliminado.");
    router.push("/admin/leads");
  }

  async function handleSaveInterest(nextInterest: LeadInterest) {
    if (!lead || nextInterest.companyId !== lead.companyId) {
      toast.error("El interés no pertenece a la empresa activa.");
      return;
    }
    const nextInterests = interestEditor?.mode === "edit"
      ? interests.map((interest) => interest.id === nextInterest.id ? nextInterest : interest)
      : [...interests, nextInterest];
    const syncedLead = syncLeadWithInterests(lead, nextInterests, allProperties);

    const targetPropertyId = nextInterest.unitId || nextInterest.propertyId || null;
    if (!isMockDataMode && !nextInterest.projectId && !targetPropertyId) {
      toast.error("Seleccioná un proyecto para guardar el interés.");
      return;
    }
    if (!isMockDataMode) {
      try {
        const payload = {
          projectId: nextInterest.projectId || null,
          propertyId: targetPropertyId,
          operation: "SALE",
          category: nextInterest.category || null,
          preferences: nextInterest.preferences || null,
          notes: nextInterest.notes || null,
        };
        if (interestEditor?.mode === "edit") {
          await updateEverpropLeadInterest(lead.id, nextInterest.id, payload);
        } else {
          await createEverpropLeadInterest(lead.id, payload);
        }
      } catch (err: any) {
        toast.error(err instanceof Error ? err.message : "No se pudo guardar el interés.");
        return;
      }
    }

    if (isMockDataMode) updateLeadData(syncedLead);
    else {
      try {
        const savedLead = await loadEverpropLeadById(lead.id);
        if (savedLead) updateLeadData({ ...savedLead, visits: lead.visits });
      } catch {
        toast.warning("El interés quedó guardado. No se pudo actualizar la ficha; recargá para verlo.");
      }
    }
    setInterestEditor(null);
    toast.success(interestEditor?.mode === "edit" ? "Interés actualizado" : "Interés agregado");
  }

  async function handleDeleteInterest() {
    if (!lead || !interestToDelete) return;
    const nextInterests = interests.filter((interest) => interest.id !== interestToDelete.id);
    const syncedLead = syncLeadWithInterests(lead, nextInterests, allProperties);
    if (!isMockDataMode) {
      try {
        await deleteEverpropLeadInterest(lead.id, interestToDelete.id);
        const savedLead = await loadEverpropLeadById(lead.id);
        if (savedLead) updateLeadData({ ...savedLead, visits: lead.visits });
        else updateLeadData(syncedLead);
      } catch (err: any) {
        toast.error(err instanceof Error ? err.message : "No se pudo quitar el interés.");
        return;
      }
    } else {
      updateLeadData(syncedLead);
    }

    setInterestToDelete(null);
    toast.success("Interés eliminado", { description: `${lead.name} continúa registrado y conserva sus demás intereses.` });
  }

  async function handleScheduleVisit(visit: Visit) {
    if (!lead) return;
    if (!isMockDataMode) {
      await createEverpropVisit({
        lead_id: lead.id,
        property_id: visit.propertyId,
        scheduled_at: visit.scheduledAt,
        notes: visit.notes,
      });
      try {
        const visits = await loadEverpropVisits();
        updateLeadData({ ...lead, visits: visits.filter((item) => item.leadId === lead.id) });
      } catch {
        toast.warning("La cita quedó guardada. No se pudo actualizar la agenda; recargá para verla.");
      }
      return;
    }
    const finalVisit: Visit = {
      ...visit,
      leadId: lead.id,
      leadName: lead.name,
      agentId: visit.agentId ?? lead.agentId,
    };
    const propertyId = visit.propertyId;
    let nextInterests = interests;
    if (propertyId && !getInterestAssetIds(interests).includes(propertyId)) {
      const property = allProperties.find((candidate) => candidate.id === propertyId);
      if (property) {
        nextInterests = [...interests, createInterestForProperty(lead, property)];
        if (!isMockDataMode) {
          attachEverpropLeadProperty(lead.id, propertyId).catch((err) =>
            console.error("Error linking property on visit:", err)
          );
        }
      }
    }
    const syncedLead = syncLeadWithInterests(lead, nextInterests, allProperties);
    const nextLead: Lead = { ...syncedLead, visits: [...(lead.visits ?? []), finalVisit], lastActivity: new Date().toISOString() };
    const nextProperties = propertyId
      ? allProperties.map((property) => property.id === propertyId ? { ...property, visits: [...(property.visits ?? []), finalVisit] } : property)
      : allProperties;
    const nextLeads = allLeads.map((candidate) => candidate.id === nextLead.id ? nextLead : candidate);
    setLead(nextLead);
    setAllLeads(nextLeads);
    setAllProperties(nextProperties);
    saveLeadList(nextLeads, lead.companyId);
    savePropertyList(nextProperties, lead.companyId);
    toast.success("Visita agendada y sincronizada con el activo");
  }

  async function handleReassignAgentConfirmed(agentId?: string) {
    if (!lead) return;
    const newAdvisor = isMockDataMode ? getAdvisor(agentId) : undefined;
    const updatedLead: Lead = {
      ...lead,
      agentId,
      agentName: newAdvisor?.name,
    };

    if (!isMockDataMode) {
      try {
        const saved = await updateEverpropLead(lead.id, {
          agentId: agentId || null,
        });
        updatedLead.agentName = undefined;
        updatedLead.version = saved?.version ?? updatedLead.version;
      } catch (err: any) {
        toast.error(err instanceof Error ? err.message : "No se pudo reasignar el lead.");
        return;
      }
    }

    updateLeadData(updatedLead);
    if (isMockDataMode && agentId) {
      try {
        const channel = new BroadcastChannel("everprop_events");
        channel.postMessage({ type: "LEAD_REASSIGNED", targetAgentId: agentId, leadName: lead.name });
        channel.close();
        createNotification(agentId, `Se te ha reasignado el lead "${lead.name}"`, {
          title: "Lead reasignado",
          leadId: lead.id,
          actionUrl: `/admin/leads/${lead.id}`,
          eventType: "LEAD_REASSIGNED",
        });
      } catch (error) {
        console.error(error);
      }
    }
    setAdvisorEditorOpen(false);
    toast.success(agentId ? "Asesor responsable actualizado" : "Lead dejado sin asignar");
  }

  async function handleSaveFollowUp(followUp: LeadFollowUp) {
    if (!lead || followUp.companyId !== lead.companyId || followUp.leadId !== lead.id) {
      toast.error("El seguimiento no pertenece al lead y la empresa activos.");
      return;
    }

    const recorded = isMockDataMode ? followUp : await createEverpropLeadFollowUp(lead.id, {
      type: followUp.type,
      occurredAt: followUp.occurredAt,
      summary: followUp.summary,
      result: followUp.result,
      nextAction: followUp.nextAction,
      nextContactAt: followUp.nextContactAt,
      agentId: followUp.agentId,
    });
    setFollowUps(isMockDataMode
      ? appendLeadFollowUpToStorage(recorded, followUps, lead.companyId)
      : [recorded, ...followUps]);

    let nextLead = lead;
    if (isMockDataMode && isCommercialContact(followUp) && followUp.nextContactAt) {
      const syntheticVisit: Visit = {
        id: `followup-${followUp.id}`,
        leadId: lead.id,
        leadName: lead.name,
        agentId: followUp.agentId,
        propertyId: undefined,
        scheduledAt: followUp.nextContactAt,
        status: "scheduled",
        notes: followUp.nextAction || `Próximo contacto · ${followUp.type}`,
        phone: lead.phone,
        email: lead.email,
      };
      nextLead = { ...lead, visits: [...(lead.visits ?? []), syntheticVisit] };
    }

    if (isCommercialContact(followUp)) {
      const previousTimestamp = nextLead.followUpUpdatedAt
        ? new Date(nextLead.followUpUpdatedAt).getTime()
        : Number.NEGATIVE_INFINITY;
      if (new Date(followUp.occurredAt).getTime() > previousTimestamp) {
        nextLead = { ...nextLead, followUpUpdatedAt: followUp.occurredAt };
      }
    }

    if (!isMockDataMode) {
      try {
        const visits = await loadEverpropVisits();
        nextLead = { ...nextLead, visits: visits.filter((visit) => visit.leadId === lead.id) };
      } catch {
        toast.warning("El seguimiento quedó guardado. No se pudo actualizar la agenda; recargá la página para verla.");
      }
    }
    if (nextLead !== lead) {
      updateLeadData(nextLead);
    }

    setFollowUpEditorOpen(false);
    toast.success(
      followUp.type === "note" ? "Nota agregada al historial" : "Seguimiento comercial registrado",
    );
    if (isCommercialContact(recorded)) setStageUpdateModalOpen(true);
  }

  async function handleConfirmStageUpdate(newStage: Exclude<Lead["stage"], "new">, lostReason?: DiscardReason) {
    if (!lead) return;
    const stageApiMap: Record<string, string> = {
      contacted: "CONTACTED",
      visiting: "VISIT_SCHEDULED",
      negotiation: "NEGOTIATION",
      closing: "WON",
      discarded: "LOST",
    };
    const stageLabels: Record<string, string> = {
      contacted: "Contactado",
      visiting: "Visita Agendada",
      negotiation: "Negociación",
      closing: "Cierre / Ganado",
      discarded: "Descartado",
    };

    const updatedLead: Lead = {
      ...lead,
      stage: newStage,
      // EVP-235: the modal sends the reason on every move into Descartado; reopening clears it, as the API does.
      lostReason: lostReason ? discardReasonText(lostReason) : newStage === "discarded" ? lead.lostReason : undefined,
      lastActivity: new Date().toISOString(),
    };
    if (!isMockDataMode) {
      try {
        const saved = await updateEverpropLead(lead.id, { stage: stageApiMap[newStage] || "CONTACTED", ...(lostReason ? { lostReason } : {}) });
        updatedLead.version = saved?.version ?? updatedLead.version;
        // The API wrote the discard note: refresh the history so it shows without a reload.
        if (lostReason) void loadEverpropLeadFollowUps(lead.id).then(setFollowUps).catch(() => {});
      } catch (err) {
        toast.error("No se pudo actualizar la etapa. Podés reintentar.");
        throw err;
      }
    }
    updateLeadData(updatedLead);
    setStageUpdateModalOpen(false);
    toast.success(`Etapa comercial actualizada a "${stageLabels[newStage] || newStage}"`);
  }

  if (loadError) return <p role="alert" className="rounded-xl border border-amber-500/40 p-4 text-sm">{loadError}</p>;
  if (!lead) return null;

  const generalPendingData = [
    !lead.phone ? "Teléfono" : null,
    !lead.email ? "Email" : null,
    !lead.notes ? "Notas generales" : null,
    interests.length === 0 ? "Interés inmobiliario" : null,
  ].filter((item): item is string => item !== null);
  const interestAssetIds = getInterestAssetIds(interests);
  const primaryProperty = interestAssetIds[0]
    ? (propertyById.get(interestAssetIds[0]) || allProperties.find((p) => p.id === interestAssetIds[0]))
    : undefined;
  const primaryProject = primaryProperty?.projectId
    ? allProjects.find((p) => p.id === primaryProperty.projectId)
    : interests[0]?.projectId
    ? allProjects.find((p) => p.id === interests[0].projectId)
    : undefined;
  const assignedAgent = isMockDataMode
    ? getAdvisor(lead.agentId, lead.agentName)
    : lead.agentId
    ? { name: lead.agentName || "Asesor asignado", role: "Asesor comercial" }
    : undefined;
  const leadFollowUpItems = getLeadFollowUps(followUps, lead.id, lead.companyId);
  const activeVisitsCount = (lead.visits ?? []).filter((visit) => visit.status !== "cancelled").length;

  const latestFollowUp = leadFollowUpItems[0];
  const nextStepTitle = !lead.agentId
    ? "Asigná un asesor"
    : latestFollowUp?.nextAction || (latestFollowUp || lead.followUpUpdatedAt ? "Definí el próximo contacto" : "Registrá el primer contacto");
  const nextStepDetail = !lead.agentId
    ? canAssign
      ? "Sin asesor no se puede registrar un seguimiento."
      : "Pedile a un administrador que lo asigne. Sin asesor no se puede registrar un seguimiento."
    : latestFollowUp?.nextContactAt
    ? new Date(latestFollowUp.nextContactAt).toLocaleString("es-AR", {
        timeZone: "America/Argentina/Buenos_Aires",
        dateStyle: "medium",
        timeStyle: "short",
      })
    : undefined;

  let cleanPhone = lead.phone ? lead.phone.replace(/[^0-9]/g, "") : "";
  if (cleanPhone && !cleanPhone.startsWith("54")) cleanPhone = "549" + cleanPhone;

  const navigationSections: Array<{
    id: LeadDetailSection;
    label: string;
    icon: typeof Clock3;
    badge?: number;
  }> = [
    { id: "activity", label: "Actividad", icon: Clock3, badge: leadFollowUpItems.length + activeVisitsCount },
    { id: "client", label: "Datos del cliente", icon: IdCard },
    { id: "interests", label: "Intereses", icon: Building2, badge: interests.length },
    ...(showFinancing ? [{ id: "financing" as const, label: "Financiación", icon: Calculator }] : []),
  ];

  function handleTabKeyDown(event: KeyboardEvent<HTMLButtonElement>, index: number) {
    const last = navigationSections.length - 1;
    const keyTargets: Record<string, number> = {
      ArrowRight: index === last ? 0 : index + 1,
      ArrowLeft: index === 0 ? last : index - 1,
      Home: 0,
      End: last,
    };
    const nextIndex = keyTargets[event.key];
    if (nextIndex === undefined) return;
    event.preventDefault();
    const nextSection = navigationSections[nextIndex].id;
    selectSection(nextSection);
    document.getElementById(`lead-tab-${nextSection}`)?.focus();
  }

  const priorityLabel =
    ({ low: "Baja", normal: "Normal", high: "Alta", urgent: "Urgente" } as Record<string, string>)[lead.priority?.toLowerCase() || ""] ||
    lead.priority ||
    "Sin informar";

  const entryDate = lead.createdAt ? new Date(lead.createdAt) : undefined;
  const entryDay = entryDate?.toLocaleDateString("es-AR", { timeZone: "America/Argentina/Buenos_Aires", day: "2-digit", month: "2-digit", year: "numeric" });
  const entryTime = entryDate?.toLocaleTimeString("es-AR", { timeZone: "America/Argentina/Buenos_Aires", hour: "2-digit", minute: "2-digit", hourCycle: "h23" });

  const essentialInfoContent = (
    <div className="lead-essential-body space-y-4">
      <section aria-labelledby="lead-rail-contact">
        <h2 id="lead-rail-contact" className="lead-rail-heading">Contacto</h2>
        <ul className="mt-1">
          <li>
            {lead.phone ? (
              <a href={`tel:${lead.phone.replace(/[^+\d]/g, "")}`} className="lead-contact-row font-semibold text-slate-900 hover:text-blue-700 dark:text-slate-100 dark:hover:text-blue-400">
                <Phone className="size-4 shrink-0 text-slate-400" aria-hidden="true" />
                {lead.phone}
              </a>
            ) : (
              <p className="lead-contact-row text-slate-500 dark:text-slate-400">
                <Phone className="size-4 shrink-0 text-slate-400" aria-hidden="true" /> Teléfono sin informar
              </p>
            )}
          </li>
          <li>
            {lead.email ? (
              <a href={`mailto:${lead.email}`} className="lead-contact-row lead-email font-semibold text-slate-900 hover:text-blue-700 dark:text-slate-100 dark:hover:text-blue-400">
                <Mail className="size-4 shrink-0 text-slate-400" aria-hidden="true" />
                <span className="min-w-0">{lead.email}</span>
              </a>
            ) : (
              <p className="lead-contact-row text-slate-500 dark:text-slate-400">
                <Mail className="size-4 shrink-0 text-slate-400" aria-hidden="true" /> Email sin informar
              </p>
            )}
          </li>
        </ul>
      </section>

      <section aria-labelledby="lead-rail-entry" className="border-t border-slate-200 pt-4 dark:border-slate-800">
        <h2 id="lead-rail-entry" className="lead-rail-heading">Ingreso</h2>
        <dl className="lead-facts mt-2">
          {entryDate && (
            <div>
              <dt>Fecha y hora</dt>
              <dd><time dateTime={lead.createdAt}>{entryDay}, {entryTime}</time></dd>
            </div>
          )}
          <div>
            <dt>Origen</dt>
            <dd>{lead.origin}</dd>
          </div>
        </dl>
      </section>

      <section aria-labelledby="lead-rail-management" className="border-t border-slate-200 pt-4 dark:border-slate-800">
        <h2 id="lead-rail-management" className="lead-rail-heading">Gestión</h2>
        <dl className="lead-facts mt-2">
          <div className="col-span-full">
            <dt>Asesor</dt>
            <dd className="flex min-w-0 items-center justify-between gap-2">
              <span className="min-w-0 truncate">{assignedAgent?.name ?? "Sin asignar"}</span>
              {canAssign && (
                <button
                  type="button"
                  aria-label={lead.agentId ? "Cambiar asesor" : "Asignar asesor"}
                  title={lead.agentId ? "Cambiar asesor" : "Asignar asesor"}
                  onClick={() => { setRailOpen(false); setAdvisorEditorOpen(true); }}
                  className="lead-icon-action -my-2 shrink-0 text-blue-700 hover:bg-blue-50 dark:text-blue-400 dark:hover:bg-blue-950/40"
                >
                  {lead.agentId ? (
                    <RefreshCw className="size-4" aria-hidden="true" />
                  ) : (
                    <UserPlus className="size-4" aria-hidden="true" />
                  )}
                </button>
              )}
            </dd>
          </div>
          <div>
            <dt>Presupuesto</dt>
            <dd>{lead.budget != null ? formatMoney(lead.budget, lead.currency) : "Sin informar"}</dd>
          </div>
          <div>
            <dt>Prioridad</dt>
            <dd>{priorityLabel}</dd>
          </div>
        </dl>
      </section>

      <section aria-labelledby="lead-rail-interests" className="border-t border-slate-200 pt-4 dark:border-slate-800">
        <div className="flex items-center justify-between gap-2">
          <h2 id="lead-rail-interests" className="lead-rail-heading">
            Activos de interés{interests.length > 0 ? ` (${interests.length})` : ""}
          </h2>
          <button
            type="button"
            aria-label="Agregar interés"
            title="Agregar interés"
            onClick={() => { setRailOpen(false); setInterestEditor({ mode: "new" }); }}
            className="lead-icon-action"
          >
            <Plus className="size-4" aria-hidden="true" />
          </button>
        </div>
        {interests.length === 0 ? (
          <p className="mt-1.5 text-slate-500 dark:text-slate-400">Sin activos ni proyectos vinculados.</p>
        ) : (
          <ul className="mt-2 space-y-2">
            {interests.map((interest) => {
              const project = interest.projectId ? projectById.get(interest.projectId) : undefined;
              const property = interest.propertyId ? propertyById.get(interest.propertyId) : undefined;
              const unit = interest.unitId ? propertyById.get(interest.unitId) : undefined;
              const primaryLabel = project?.name || interest.projectName || property?.title || interest.propertyTitle || "Sin proyecto";
              const unitLabel = unit
                ? `${unit.unitNumber || unit.title}${unit.sectorName ? ` · ${unit.sectorName}` : ""}`
                : property?.title && property.title !== primaryLabel
                ? property.title
                : [interest.unitNumber, interest.sectorName].filter(Boolean).join(" · ") || null;
              const targetAssetId = (unit ?? property)?.id || interest.propertyId || interest.unitId;
              const stageLabel = interest.status ? (STAGE_LABELS[interest.status as keyof typeof STAGE_LABELS] || interest.status) : null;
              return (
                <li
                  key={interest.id}
                  className="flex items-start justify-between gap-2 rounded-xl border border-slate-200/80 bg-slate-50/80 px-3 py-2 dark:border-slate-800 dark:bg-slate-800/40"
                >
                  <button
                    type="button"
                    onClick={() => { setRailOpen(false); selectSection("interests"); }}
                    className="min-w-0 flex-1 text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 rounded-md"
                  >
                    <p className="truncate font-bold text-slate-900 dark:text-slate-100">{primaryLabel}</p>
                    <span className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-slate-600 dark:text-slate-300">
                      {unitLabel && <span className="min-w-0 truncate">{unitLabel}</span>}
                      {stageLabel && (
                        <span className="lead-meta-label rounded-full bg-slate-200/70 px-2 py-0.5 font-semibold text-slate-700 dark:bg-slate-700/70 dark:text-slate-200">
                          {stageLabel}
                        </span>
                      )}
                    </span>
                  </button>
                  {targetAssetId && (
                    <Link
                      href={`/admin/properties/${targetAssetId}`}
                      aria-label={`Ver activo ${primaryLabel}`}
                      title="Ver activo"
                      className="lead-icon-action shrink-0"
                    >
                      <ExternalLink className="size-4" aria-hidden="true" />
                    </Link>
                  )}
                </li>
              );
            })}
          </ul>
        )}
      </section>

      {lead.notes && (
        <section aria-labelledby="lead-rail-notes" className="border-t border-slate-200 pt-4 dark:border-slate-800">
          <h2 id="lead-rail-notes" className="lead-rail-heading flex items-center gap-1.5">
            <StickyNote className="size-4 shrink-0" aria-hidden="true" /> Notas generales
          </h2>
          <p className="mt-2 whitespace-pre-wrap text-slate-700 dark:text-slate-300">{lead.notes}</p>
        </section>
      )}

      <section role="status" className="border-t border-slate-200 pt-4 dark:border-slate-800">
        {generalPendingData.length > 0 ? (
          <>
            <div className="flex items-center justify-between gap-2">
              <h2 className="lead-rail-heading flex items-center gap-1.5 text-amber-900 dark:text-amber-200">
                <CircleAlert className="size-4 shrink-0" aria-hidden="true" />
                {generalPendingData.length === 1 ? "Falta 1 dato" : `Faltan ${generalPendingData.length} datos`}
              </h2>
              <Link
                href={`/admin/leads/${lead.id}/edit`}
                aria-label="Completar ficha"
                title="Completar ficha"
                className="lead-icon-action text-blue-700 hover:bg-blue-50 dark:text-blue-400 dark:hover:bg-blue-950/40"
              >
                <Edit3 className="size-4" aria-hidden="true" />
              </Link>
            </div>
            <div className="mt-2 flex flex-wrap gap-1.5">
              {generalPendingData.map((item) => (
                <span
                  key={item}
                  className="rounded-md border border-amber-200 bg-amber-50 px-2 py-0.5 font-semibold text-amber-900 dark:border-amber-900 dark:bg-amber-950/60 dark:text-amber-200"
                >
                  {item}
                </span>
              ))}
            </div>
          </>
        ) : (
          <p className="flex items-center gap-1.5 font-semibold text-emerald-800 dark:text-emerald-300">
            <CircleCheck className="size-4 shrink-0" aria-hidden="true" /> Información general completa
          </p>
        )}
      </section>
    </div>
  );

  return (
    <div className="mi-day leads-workspace lead-detail w-full space-y-4 pb-28 md:pb-12">
      {/* Cabecera fija: identidad, etapa y acciones de contacto */}
      <header className="lead-record-header sticky z-20 flex flex-wrap items-center gap-3 rounded-2xl border border-slate-200 bg-white p-3 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <Link
          href="/admin/leads"
          aria-label="Volver a Mis Leads"
          title="Volver a Mis Leads"
          className="inline-flex size-11 shrink-0 items-center justify-center rounded-xl text-slate-600 hover:bg-slate-100 hover:text-blue-700 dark:text-slate-300 dark:hover:bg-slate-800"
        >
          <ArrowLeft className="size-4" aria-hidden="true" />
        </Link>
        <Avatar className="hidden size-10 shrink-0 rounded-xl bg-blue-600 text-sm font-bold text-white sm:flex">
          <AvatarFallback className="bg-blue-600 text-white">
            {lead.name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]).join("")}
          </AvatarFallback>
        </Avatar>
        <div className="flex min-w-0 flex-1 flex-wrap items-center gap-x-2.5 gap-y-1 md:min-w-56">
          <h1 id="lead-name" title={lead.name} className="min-w-0 max-w-full truncate font-bold tracking-tight text-slate-950 dark:text-slate-100">
            {lead.name}
          </h1>
          <button
            type="button"
            aria-haspopup="dialog"
            aria-label={`Etapa: ${STAGE_LABELS[lead.stage] || lead.stage}. Cambiar etapa`}
            title="Cambiar etapa"
            onClick={() => setStageUpdateModalOpen(true)}
            className={cn(
              "inline-flex min-h-11 max-w-full items-center gap-1 rounded-xl border px-3 text-left font-bold focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500",
              STAGE_STYLES[lead.stage] || STAGE_STYLES.new,
            )}
          >
            {STAGE_LABELS[lead.stage] || lead.stage}
            <ChevronDown className="size-3.5" aria-hidden="true" />
          </button>
          {lead.stage === "discarded" && lead.lostReason && (
            <p className="min-w-0 max-w-full text-slate-600 dark:text-slate-300">
              <span className="font-semibold">Motivo del descarte:</span> {lead.lostReason}
            </p>
          )}
          <LeadPortfolioBadge badge={portfolioBadge} />
          <p className="lead-meta-label basis-full text-slate-600 dark:text-slate-300">
            {entryDate ? <>Ingresó el <time dateTime={lead.createdAt}>{entryDay} a las {entryTime}</time> · {lead.origin}</> : <>Origen: {lead.origin}</>}
          </p>
        </div>

        {/* En móvil esta botonera pasa a una barra fija abajo (admin-design.css) */}
        <div className="lead-record-actions ml-auto flex shrink-0 items-center gap-2">
          {/* EVP-319: acceso siempre al alcance a los datos esenciales cuando la columna fija no entra */}
          <button
            type="button"
            aria-expanded={railOpen}
            aria-haspopup="dialog"
            aria-controls="lead-essential-sheet"
            aria-label="Datos esenciales del cliente"
            title="Datos esenciales del cliente"
            onClick={() => setRailOpen(true)}
            className="lead-essential-trigger relative inline-flex min-h-11 min-w-11 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-800 transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
          >
            <UserRound className="size-4 text-blue-600 dark:text-blue-400" aria-hidden="true" />
            {generalPendingData.length > 0 && (
              <span className="absolute -top-1 -right-1 flex size-4 items-center justify-center rounded-full bg-amber-500 text-[10px] font-bold text-white">
                {generalPendingData.length}
              </span>
            )}
          </button>
          {/* EVP-302: first, so the other actions do not move when it goes away. On mobile it lives in "Más acciones". */}
          {portfolioAdd && (
            <Button
              variant="outline"
              aria-label="Agregar a cartera"
              title="Agregar a cartera"
              onClick={() => addToPortfolio.current?.()}
              disabled={portfolioAdd === "busy"}
              className="max-md:hidden! min-h-11 min-w-11 gap-1.5 rounded-xl px-3 font-bold dark:border-slate-700"
            >
              <ShieldCheck className="size-4 text-blue-600 dark:text-blue-400" aria-hidden="true" />
              <span className="sr-only">Agregar a cartera</span>
            </Button>
          )}
          {lead.phone && (
            <a
              href={`tel:${lead.phone.replace(/[^+\d]/g, "")}`}
              aria-label="Llamar al cliente"
              title="Llamar"
              className="inline-flex min-h-11 min-w-11 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-800 transition-colors hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100 dark:hover:bg-slate-700"
            >
              <Phone className="size-4 text-blue-600 dark:text-blue-400" aria-hidden="true" />
              <span className="sr-only">Llamar</span>
            </a>
          )}
          {cleanPhone && (
            <a
              href={`https://wa.me/${cleanPhone}?text=${encodeURIComponent(
                leadWhatsAppMessage({ id: lead.id, name: lead.name, propertyTitle: interests[0]?.propertyTitle })
              )}`}
              target="_blank"
              rel="noopener noreferrer"
              aria-label="Enviar WhatsApp"
              title="WhatsApp"
              className="inline-flex min-h-11 min-w-11 items-center justify-center rounded-xl border border-emerald-200 bg-emerald-50 text-emerald-700 transition-colors hover:bg-emerald-100 dark:border-emerald-900 dark:bg-emerald-950/50 dark:text-emerald-300 dark:hover:bg-emerald-950"
            >
              <MessageCircle className="size-4" aria-hidden="true" />
              <span className="sr-only">WhatsApp</span>
            </a>
          )}
          <Button
            onClick={() => setFollowUpEditorOpen(true)}
            disabled={!lead.agentId}
            aria-label="Registrar seguimiento"
            title="Registrar seguimiento"
            className="min-h-11 gap-1.5 rounded-xl bg-blue-600 px-4 font-bold text-white shadow-sm hover:bg-blue-700 disabled:opacity-50"
          >
            <Plus className="size-4" aria-hidden="true" />
            <span className="2xl:hidden">Seguimiento</span>
            <span className="hidden 2xl:inline">Registrar seguimiento</span>
          </Button>
          <DropdownMenu>
            <DropdownMenuTrigger
              aria-label="Más acciones"
              title="Más acciones"
              className="inline-flex min-h-11 min-w-11 items-center justify-center rounded-xl border border-slate-200 bg-white text-slate-700 transition-colors hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-200 dark:hover:bg-slate-700"
            >
              <MoreHorizontal className="size-4" aria-hidden="true" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className={portfolioAdd ? "w-60" : "w-48"}>
              {portfolioAdd && (
                <DropdownMenuItem className="min-h-11 font-bold uppercase md:hidden" disabled={portfolioAdd === "busy"} onClick={() => addToPortfolio.current?.()}>
                  <ShieldCheck aria-hidden="true" /> Agregar a cartera
                </DropdownMenuItem>
              )}
              <DropdownMenuItem className="min-h-11" onClick={() => router.push(`/admin/leads/${lead.id}/edit`)}>
                <Edit3 aria-hidden="true" /> Editar ficha
              </DropdownMenuItem>
              {currentUser?.role === "ADMIN" && (
                <DropdownMenuItem className="min-h-11" variant="destructive" onClick={() => setLeadToDelete(true)}>
                  <Trash2 aria-hidden="true" /> Eliminar cliente
                </DropdownMenuItem>
              )}
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
      </header>

      <div className="lead-detail-grid">
        {/* Columna de gestión e información esencial: siempre visible en escritorio */}
        <aside
          aria-label="Gestión del cliente"
          className="lead-record-rail rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900"
        >
          <div id="lead-rail-content" className="p-4">
            {essentialInfoContent}
          </div>
        </aside>

        {/* Mismos datos cuando la columna no entra: panel lateral en escritorio, hoja inferior en celular y tablet */}
        <Sheet open={railOpen} onOpenChange={setRailOpen}>
          <SheetContent
            id="lead-essential-sheet"
            side={isMobile ? "bottom" : "right"}
            className="admin-workspace mi-day lead-essential-sheet gap-0 border-slate-200 bg-white p-0 data-[side=bottom]:mx-auto data-[side=bottom]:max-h-[82dvh] data-[side=bottom]:max-w-xl data-[side=bottom]:rounded-t-2xl data-[side=right]:sm:max-w-md dark:border-slate-800 dark:bg-slate-900"
          >
            <SheetHeader className="border-b border-slate-200 px-4 py-3.5 pr-14 dark:border-slate-800">
              <SheetTitle className="truncate font-bold text-slate-950 dark:text-slate-100">{lead.name}</SheetTitle>
              <SheetDescription className="text-slate-500 dark:text-slate-400">
                {STAGE_LABELS[lead.stage] || lead.stage} · {assignedAgent?.name ?? "Sin asesor asignado"}
              </SheetDescription>
            </SheetHeader>
            <div className="min-h-0 flex-1 overflow-y-auto px-4 py-4">
              {essentialInfoContent}
            </div>
          </SheetContent>
        </Sheet>

        <div className="lead-detail-main min-w-0 space-y-4">
          <div className="lead-top-banners">
            {/* Próximo paso: sin asesor es un bloqueo y se resuelve acá mismo */}
            <section
              aria-labelledby="lead-next-step-title"
              className={cn(
                "flex flex-wrap items-center justify-between gap-3 rounded-2xl border p-4",
                lead.agentId
                  ? "border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900"
                  : "border-amber-200 bg-amber-50 dark:border-amber-900/60 dark:bg-amber-950/20",
              )}
            >
              <div className="min-w-0 flex-1 basis-56">
                <p className="lead-meta-label font-semibold text-slate-500 dark:text-slate-400">Próximo paso</p>
                <h2 id="lead-next-step-title" className="font-bold text-slate-900 dark:text-slate-100">{nextStepTitle}</h2>
                {nextStepDetail && <p className="mt-0.5 text-slate-600 dark:text-slate-300">{nextStepDetail}</p>}
              </div>
              {lead.agentId ? (
                <LeadFollowUpStatus
                  compact
                  leadId={lead.id}
                  companyId={lead.companyId}
                  followUps={followUps}
                  legacyUpdatedAt={lead.followUpUpdatedAt}
                />
              ) : canAssign ? (
                <Button
                  variant="outline"
                  onClick={() => setAdvisorEditorOpen(true)}
                  aria-label="Asignar asesor"
                  title="Asignar asesor"
                  className="min-h-11 gap-1.5 rounded-xl px-4 font-bold dark:border-slate-700"
                >
                  <UserPlus className="size-4" aria-hidden="true" />
                  <span>Asignar asesor</span>
                </Button>
              ) : null}
            </section>

            <LeadPortfolioPanel lead={lead} agentName={assignedAgent?.name} followUps={leadFollowUpItems} onRenew={() => setFollowUpEditorOpen(true)} onBadge={setPortfolioBadge} addRef={addToPortfolio} onAddState={setPortfolioAdd} />
          </div>

          <div
            role="tablist"
            aria-label="Apartados de la ficha del cliente"
            className="lead-detail-tabs border-b border-slate-200 dark:border-slate-800"
          >
            {navigationSections.map((section, index) => {
              const Icon = section.icon;
              const isActive = activeSection === section.id;
              return (
                <button
                  key={section.id}
                  type="button"
                  role="tab"
                  id={`lead-tab-${section.id}`}
                  aria-selected={isActive}
                  aria-controls={`lead-panel-${section.id}`}
                  tabIndex={isActive ? 0 : -1}
                  onClick={() => selectSection(section.id)}
                  onKeyDown={(event) => handleTabKeyDown(event, index)}
                  className="lead-detail-tab"
                >
                  <Icon className="size-4 shrink-0" aria-hidden="true" />
                  <span>{section.label}</span>
                  {section.badge !== undefined && (
                    <span className="lead-tab-badge">
                      {section.badge}
                    </span>
                  )}
                </button>
              );
            })}
          </div>

          <div ref={panelsTrackRef} className="lead-panels-track" aria-label="Contenido de los apartados">
            <div
              id="lead-panel-activity"
              data-section="activity"
              data-active={activeSection === "activity" ? "true" : "false"}
              role="tabpanel"
              aria-labelledby="lead-tab-activity"
              className="lead-panel-slide"
            >
              <div className="lead-activity-grid">
                <section
                  aria-labelledby="lead-follow-up-timeline-title"
                  className="lead-surface-card rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900"
                >
                  <h2 id="lead-follow-up-timeline-title" className="font-bold text-slate-900 dark:text-slate-100">
                    Historial de contacto
                  </h2>
                  <div className="mt-4">
                    <LeadFollowUpTimeline leadId={lead.id} companyId={lead.companyId} followUps={followUps} legacyUpdatedAt={lead.followUpUpdatedAt} />
                  </div>
                </section>
                <section className="lead-surface-card rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
                  <VisitManager
                    title="Gestión de visitas y citas"
                    subtitle="Agendá citas para cualquiera de sus activos de interés."
                    visits={lead.visits ?? []}
                    onSchedule={handleScheduleVisit}
                    onDelete={async (visitId) => {
                      if (!isMockDataMode) await cancelEverpropVisit(visitId);
                      updateLeadData({
                        ...lead,
                        visits: (lead.visits ?? []).map((visit) =>
                          visit.id === visitId ? { ...visit, status: "cancelled" as const } : visit
                        ),
                      });
                    }}
                    defaultGuestName={lead.name}
                    defaultPhone={lead.phone}
                    defaultEmail={lead.email}
                    defaultAgentId={lead.agentId}
                    propertyOptions={allProperties.filter((property) => interestAssetIds.includes(property.id))}
                  />
                </section>
              </div>
            </div>

            <section
              id="lead-panel-client"
              data-section="client"
              data-active={activeSection === "client" ? "true" : "false"}
              role="tabpanel"
              aria-labelledby="lead-tab-client"
              className="lead-panel-slide space-y-4"
            >
              <div className="flex flex-col gap-3 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:flex-row sm:items-center sm:justify-between dark:border-slate-800 dark:bg-slate-900">
                <div>
                  <h2 className="font-bold tracking-tight text-slate-950 dark:text-slate-100">Datos del cliente</h2>
                  <p className="mt-0.5 text-slate-500 dark:text-slate-400">
                    Identidad, domicilios, datos laborales, garante y vivienda actual. Todos los campos son opcionales.
                  </p>
                </div>
                {!readOnlyProfile && (
                  <div className="flex flex-col-reverse gap-2 sm:flex-row">
                    {profileDraft && (
                      <Button variant="outline" disabled={savingClientProfile} onClick={() => { setProfileDraft(null); setProfileErrors({}); }} className="min-h-11 font-semibold">
                        Descartar cambios
                      </Button>
                    )}
                    <Button disabled={!profileDraft || savingClientProfile} onClick={handleSaveClientProfile} className="min-h-11 bg-blue-600 px-4 font-bold text-white hover:bg-blue-700">
                      {savingClientProfile ? "Guardando…" : "Guardar datos del cliente"}
                    </Button>
                  </div>
                )}
              </div>
              <LeadExtendedProfileSection
                idPrefix="lead-client"
                value={profileDraft ?? mapApiProfile(lead.profile)}
                onChange={setProfileDraft}
                errors={profileErrors}
                disabled={readOnlyProfile || savingClientProfile}
                showSensitive={!readOnlyProfile}
                lockDocumentNumber={/\d/.test(mapApiProfile(lead.profile).personal.documentNumber)}
              />
            </section>

            <section
              id="lead-panel-interests"
              data-section="interests"
              data-active={activeSection === "interests" ? "true" : "false"}
              role="tabpanel"
              aria-labelledby="lead-tab-interests"
              className="lead-panel-slide"
            >
              <div className="lead-surface-card rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
                <div className="flex items-center justify-between gap-3 border-b border-slate-200 pb-4 dark:border-slate-800">
                  <div className="min-w-0">
                    <h2 id="lead-interests-title" className="font-bold tracking-tight text-slate-950 dark:text-slate-100">
                      Intereses del cliente
                    </h2>
                    <p className="mt-0.5 text-slate-500 dark:text-slate-400">
                      Cada ficha conserva su propio proyecto, activo, unidad, preferencias y notas.
                    </p>
                  </div>
                  <Button
                    onClick={() => setInterestEditor({ mode: "new" })}
                    aria-label="Agregar interés"
                    title="Agregar interés"
                    className="min-h-11 min-w-11 shrink-0 gap-1.5 bg-blue-600 px-3 font-semibold text-white shadow-sm hover:bg-blue-700 sm:px-4"
                  >
                    <Plus className="size-4" aria-hidden="true" />
                    <span className="hidden sm:inline">Agregar interés</span>
                  </Button>
                </div>

                {interests.length === 0 ? (
                  <div className="mt-5 flex min-h-48 flex-col items-center justify-center rounded-2xl border-2 border-dashed border-slate-300 bg-slate-50 p-6 text-center dark:border-slate-800 dark:bg-slate-900/40">
                    <Layers3 className="size-8 text-slate-400" aria-hidden="true" />
                    <h3 className="mt-3 font-bold text-slate-950 dark:text-slate-100">Todavía no hay intereses cargados</h3>
                    <p className="mt-1 max-w-md text-slate-500 dark:text-slate-400">
                      Seleccioná un proyecto (y opcionalmente una unidad) para registrar el interés del cliente.
                    </p>
                  </div>
                ) : (
                  <div className="lead-interests-grid mt-5">
                    {interests.map((interest, index) => {
                      const project = interest.projectId ? projectById.get(interest.projectId) : undefined;
                      const property = interest.propertyId ? propertyById.get(interest.propertyId) : undefined;
                      const unit = interest.unitId ? propertyById.get(interest.unitId) : undefined;
                      const pendingFields = getInterestPendingFields(interest);
                      const assetHref = (property || unit || interest.propertyId || interest.unitId)
                        ? `/admin/properties/${(unit ?? property)?.id || interest.propertyId || interest.unitId}`
                        : null;
                      return (
                        <article
                          key={interest.id}
                          className="flex min-h-full flex-col rounded-xl border border-slate-200 bg-slate-50/70 p-4 dark:border-slate-800 dark:bg-slate-800/40 sm:p-5"
                        >
                          <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0">
                              <p className="lead-meta-label font-bold uppercase tracking-wider text-blue-700 dark:text-blue-400">
                                Interés {index + 1}
                                {interest.category ? ` · ${CATEGORY_LABELS[interest.category]}` : ""}
                              </p>
                              <h3 className="mt-1 font-bold text-slate-950 dark:text-slate-100">
                                {project?.name || interest.projectName || property?.title || interest.propertyTitle || "Sin proyecto"}
                              </h3>
                            </div>
                            <div className="flex shrink-0 items-center gap-1">
                              {assetHref && (
                                <Link
                                  href={assetHref}
                                  aria-label="Ver activo"
                                  title="Ver activo"
                                  className="lead-icon-action text-blue-700 hover:bg-blue-50 dark:text-blue-400 dark:hover:bg-blue-950/40"
                                >
                                  <ExternalLink className="size-4" aria-hidden="true" />
                                </Link>
                              )}
                              <button
                                type="button"
                                aria-label="Editar interés"
                                title="Editar interés"
                                onClick={() => setInterestEditor({ mode: "edit", interest })}
                                className="lead-icon-action text-slate-700 hover:bg-slate-200/70 dark:text-slate-200 dark:hover:bg-slate-700/60"
                              >
                                <Edit3 className="size-4" aria-hidden="true" />
                              </button>
                              <button
                                type="button"
                                aria-label="Eliminar interés"
                                title="Eliminar interés"
                                onClick={() => setInterestToDelete(interest)}
                                className="lead-icon-action text-rose-700 hover:bg-rose-50 dark:text-rose-400 dark:hover:bg-rose-950/40"
                              >
                                <Trash2 className="size-4" aria-hidden="true" />
                              </button>
                            </div>
                          </div>
                          <dl className="mt-3.5 space-y-2">
                            <div>
                              <dt className="lead-meta-label font-semibold text-slate-500 dark:text-slate-400">Proyecto</dt>
                              <dd className="font-bold text-slate-900 dark:text-slate-100">{project?.name || interest.projectName || "Sin informar"}</dd>
                            </div>
                            <div>
                              <dt className="lead-meta-label font-semibold text-slate-500 dark:text-slate-400">Activo</dt>
                              <dd className="font-bold text-slate-900 dark:text-slate-100">{property?.title || interest.propertyTitle || "Sin informar"}</dd>
                            </div>
                            <div>
                              <dt className="lead-meta-label font-semibold text-slate-500 dark:text-slate-400">Unidad</dt>
                              <dd className="font-bold text-slate-900 dark:text-slate-100">
                                {unit
                                  ? `${unit.unitNumber || unit.title}${unit.sectorName ? ` · ${unit.sectorName}` : ""}`
                                  : [interest.unitNumber, interest.sectorName].filter(Boolean).join(" · ") || "Sin unidad específica"}
                              </dd>
                            </div>
                            <div>
                              <dt className="lead-meta-label font-semibold text-slate-500 dark:text-slate-400">Precio</dt>
                              <dd>{interest.price != null ? formatMoney(interest.price, interest.currency) : "Sin informar"}</dd>
                            </div>
                            <div>
                              <dt className="lead-meta-label font-semibold text-slate-500 dark:text-slate-400">Estado / interés</dt>
                              <dd>
                                {STAGE_LABELS[interest.status as keyof typeof STAGE_LABELS] || interest.status || "Sin informar"} ·{" "}
                                {({ LOW: "Bajo", MEDIUM: "Medio", HIGH: "Alto" } as Record<string, string>)[interest.interestLevel || ""] ||
                                  interest.interestLevel ||
                                  "Sin informar"}
                              </dd>
                            </div>
                          </dl>
                          <div className="mt-3.5 space-y-2 border-t border-slate-200 pt-3 dark:border-slate-800">
                            <div>
                              <p className="lead-meta-label font-semibold text-slate-500 dark:text-slate-400">Preferencias</p>
                              <p className="whitespace-pre-wrap text-slate-700 dark:text-slate-300">{interest.preferences || "Sin informar"}</p>
                            </div>
                            <div>
                              <p className="lead-meta-label font-semibold text-slate-500 dark:text-slate-400">Notas</p>
                              <p className="whitespace-pre-wrap text-slate-700 dark:text-slate-300">{interest.notes || "Sin informar"}</p>
                            </div>
                          </div>
                          <div className="mt-auto pt-3">
                            <p className="lead-meta-label font-bold text-amber-800 dark:text-amber-300">Datos sin informar</p>
                            <div className="mt-1.5 flex flex-wrap gap-1.5">
                              {pendingFields.length > 0 ? (
                                pendingFields.map((field) => (
                                  <span
                                    key={field}
                                    className="rounded-md border border-amber-200 bg-amber-50 px-2 py-0.5 font-medium text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200"
                                  >
                                    {field}
                                  </span>
                                ))
                              ) : (
                                <span className="rounded-md border border-emerald-200 bg-emerald-50 px-2 py-0.5 font-medium text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-300">
                                  Ficha completa
                                </span>
                              )}
                            </div>
                          </div>
                        </article>
                      );
                    })}
                  </div>
                )}
              </div>
            </section>

            {showFinancing && (
              <div
                id="lead-panel-financing"
                data-section="financing"
                data-active={activeSection === "financing" ? "true" : "false"}
                role="tabpanel"
                aria-labelledby="lead-tab-financing"
                className="lead-panel-slide"
              >
                <div className="lead-financing-grid">
                  <div id="financing-agreements">
                    <LeadFinancingAgreements
                      leadId={lead.id}
                      leadName={lead.name}
                      leadPhone={lead.phone}
                      companyId={lead.companyId}
                      advisorId={lead.agentId}
                      leadProjects={Array.from(new Set(interests.map((i) => i.projectId).filter(Boolean))).map((id) => ({
                        id: id as string,
                        title: projectById.get(id as string)?.name || "Proyecto",
                      }))}
                      leadAssets={interests
                        .map((i) => ({
                          id: i.propertyId || i.id,
                          title: i.propertyTitle || propertyById.get(i.propertyId || "")?.title || "Activo",
                          projectId: i.projectId,
                        }))
                        .filter((a) => a.title)}
                      onScrollToInterests={() => selectSection("interests")}
                    />
                  </div>

                  <section className="lead-surface-card rounded-2xl border border-slate-200 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
                    <h2 className="mb-4 font-bold text-slate-900 dark:text-slate-100">Calculadora de financiación</h2>
                    <FinancingCalculator
                      key={`${lead.id}-${primaryProperty?.id ?? "none"}`}
                      defaultPrice={primaryProperty?.price}
                      defaultCurrency={(primaryProperty?.currency as "USD" | "ARS") ?? "USD"}
                      leadName={lead.name}
                      leadId={lead.id}
                      advisorId={lead.agentId}
                      propertyTitle={primaryProperty?.title}
                      projectName={primaryProject?.name}
                      companyId={lead.companyId}
                      onPlanCreated={() => {
                        if (typeof window !== "undefined") {
                          window.dispatchEvent(new Event("everprop_agreements_updated"));
                        }
                      }}
                    />
                  </section>
                </div>
              </div>
            )}
          </div>
        </div>
      </div>

      {profileEditorOpen && <LeadProfileEditor key={lead.lastActivity} lead={lead} onClose={() => setProfileEditorOpen(false)} onSave={handleSaveProfile} />}
      {interestEditor && <LeadInterestEditor key={interestEditor.mode === "edit" ? interestEditor.interest.id : "new-interest"} companyId={lead.companyId} interest={interestEditor.mode === "edit" ? interestEditor.interest : undefined} projects={allProjects} properties={allProperties} onClose={() => setInterestEditor(null)} onSave={handleSaveInterest} />}
      {followUpEditorOpen && <LeadFollowUpEditor className="mi-day leads-workspace" lead={lead} onClose={() => setFollowUpEditorOpen(false)} onConfirm={handleSaveFollowUp} />}
      {lead && (
        <LeadStageUpdateModal
          open={stageUpdateModalOpen}
          leadName={lead.name}
          currentStage={lead.stage}
          onClose={() => setStageUpdateModalOpen(false)}
          onConfirm={handleConfirmStageUpdate}
        />
      )}
      {advisorEditorOpen && canAssign && <LeadAdvisorEditor leadName={lead.name} currentAgentId={lead.agentId} onClose={() => setAdvisorEditorOpen(false)} onSave={handleReassignAgentConfirmed} />}

      <Dialog open={Boolean(interestToDelete)} onOpenChange={(open) => !open && setInterestToDelete(null)}>
        <DialogContent showCloseButton={false} className="mi-day leads-workspace lead-review sm:max-w-lg dark:border-slate-800 dark:bg-slate-900">
          <DialogHeader>
            <DialogTitle className="dark:text-slate-100">Eliminar este interés</DialogTitle>
            <DialogDescription className="dark:text-slate-400">
              Se quitará el interés de {lead.name}: {interestToDelete?.projectName || "Sin proyecto"} · {interestToDelete?.propertyTitle || interestToDelete?.propertyId || "Sin activo"} · Unidad {interestToDelete?.unitId || "sin informar"}. El cliente y sus demás intereses se conservan.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter className="mt-4 gap-2">
            <Button variant="outline" onClick={() => setInterestToDelete(null)} className="dark:border-slate-800 dark:text-slate-300 dark:hover:bg-slate-800">
              Cancelar
            </Button>
            <Button variant="destructive" onClick={handleDeleteInterest}>
              Eliminar interés
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={leadToDelete} onOpenChange={(open) => !open && setLeadToDelete(false)}>
        <DialogContent showCloseButton={false} className="mi-day leads-workspace lead-review sm:max-w-lg dark:border-slate-800 dark:bg-slate-900">
          <DialogHeader>
            <DialogTitle className="dark:text-slate-100">Eliminar este cliente</DialogTitle>
            <DialogDescription className="dark:text-slate-400">
              Eliminar a {lead.name} · Teléfono: {lead.phone || "Sin informar"} · Correo: {lead.email || "Sin informar"} · Origen: {lead.origin} · Etapa: {STAGE_LABELS[lead.stage]} · Asesor: {assignedAgent?.name || "Sin asignar"} · Intereses: {interests.length}. Esta acción no se puede deshacer.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter className="mt-4 gap-2">
            <Button variant="outline" onClick={() => setLeadToDelete(false)} className="dark:border-slate-800 dark:text-slate-300 dark:hover:bg-slate-800">
              Cancelar
            </Button>
            <Button variant="destructive" onClick={handleDeleteLead}>
              Eliminar cliente
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
