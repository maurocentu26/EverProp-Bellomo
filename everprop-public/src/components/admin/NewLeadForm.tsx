"use client";
import { useLeadAdvisors } from "@/hooks/use-lead-advisors";

import { useEffect, useMemo, useRef, useState } from "react";
import { useRouter } from "next/navigation";
import Link from "next/link";
import { zodResolver } from "@hookform/resolvers/zod";
import { Controller, useForm } from "react-hook-form";
import { toast } from "sonner";
import * as z from "zod";
import {
  AlertTriangle,
  ArrowLeft,
  Building2,
  Car,
  Check,
  ChevronDown,
  Home,
  IdCard,
  Mail,
  MapPin,
  Phone,
  Search,
  UserPlus,
  Store,
  User,
  X,
  type LucideIcon,
} from "lucide-react";

import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogTitle } from "@/components/ui/dialog";
import { STAGE_LABELS } from "@/components/admin/LeadTable";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from "@/components/ui/card";
import { Field, FieldDescription, FieldError, FieldLabel } from "@/components/ui/field";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import {
  inferLeadInterestCategory,
  leads as sampleLeads,
  projects as sampleProjects,
  properties as sampleProperties,
  type Lead,
  type LeadInterest,
  type LeadInterestCategory,
  type Project,
  type Property,
} from "@/data/admin-sample";
import { appendLeadToStorage, loadLeadList, loadProjectList, loadPropertyList, saveLeadList } from "@/lib/admin-storage";
import { useCurrentSession } from "@/hooks/use-current-session";
import { isMockDataMode } from "@/lib/data-mode";
import {
  attachEverpropLeadProperty,
  createEverpropLead,
  createEverpropLeadInterest,
  loadEverpropCatalog,
  loadEverpropLeadById,
  loadEverpropLeadNameProjectSuggestions,
  isLeadVersionConflict,
  type LeadNameProjectSuggestion,
  LEAD_VERSION_CONFLICT_MESSAGE,
  updateEverpropLead,
} from "@/lib/everprop-api";
import { createLeadInterest, isProjectUnit } from "@/lib/lead-interests";
import { cleanProfile, mapApiProfile, profileHasData, validateProfile, type LeadExtendedProfile } from "@/lib/lead-extended-profile";
import { LeadExtendedProfileSection } from "@/components/admin/LeadExtendedProfileSection";
import { createNotification } from "@/lib/notifications";
import { cn } from "@/lib/utils";
import { portfolioBadgeText } from "@/lib/portfolio-api";
import { DiscardReasonFields } from "@/components/admin/DiscardReasonFields";
import { discardReasonError, discardReasonText, type DiscardReason } from "@/lib/lead-discard-reason";

export type AssetCategory = LeadInterestCategory;

interface AssetCategoryOption {
  id: AssetCategory;
  title: string;
  subtitle: string;
  icon: LucideIcon;
  color: string;
}

const CATEGORIES: AssetCategoryOption[] = [
  {
    id: "loteo",
    title: "Loteos",
    subtitle: "Lotes en barrios privados y desarrollos",
    icon: MapPin,
    color: "text-emerald-600 border-emerald-200 bg-emerald-50 hover:bg-emerald-100/70 dark:text-emerald-400 dark:border-emerald-800 dark:bg-emerald-950/40 dark:hover:bg-emerald-950/60",
  },
  {
    id: "edificio",
    title: "Edificios",
    subtitle: "Departamentos, casas y dúplex",
    icon: Home,
    color: "text-amber-600 border-amber-200 bg-amber-50 hover:bg-amber-100/70 dark:text-amber-400 dark:border-amber-800 dark:bg-amber-950/40 dark:hover:bg-amber-950/60",
  },
  {
    id: "comercial",
    title: "Locales y cocheras",
    subtitle: "Espacios de estacionamiento, locales y oficinas",
    icon: Store,
    color: "text-indigo-600 border-indigo-200 bg-indigo-50 hover:bg-indigo-100/70 dark:text-indigo-400 dark:border-indigo-800 dark:bg-indigo-950/40 dark:hover:bg-indigo-950/60",
  },
];

const ORIGINS = ["Web", "WhatsApp", "Portal", "Referido", "Instagram", "Web / Formulario", "Carga manual"];

const formSchema = z
  .object({
    name: z.string().trim().min(2, "El nombre debe tener al menos 2 caracteres.").max(60, "El nombre no puede superar 60 caracteres."),
    origin: z.string().min(1, "Seleccioná un origen."),
    email: z
      .string()
      .trim()
      .optional()
      .refine((value) => !value || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value), "Ingresá un email válido."),
    phone: z
      .string()
      .trim()
      .optional()
      .refine((value) => !value || /^[+0-9\s().-]{6,30}$/.test(value), "Ingresá un teléfono válido."),
    stage: z.enum(["new", "contacted", "visiting", "negotiation", "closing", "discarded"]),
    notes: z.string().trim().max(5000, "Las notas no pueden superar 5000 caracteres.").optional().or(z.literal("")),
    agentId: z.string().optional(),
    priority: z.enum(["NORMAL", "LOW", "HIGH", "URGENT"]).optional(),
    budget: z.string().optional().refine(value => !value || (Number.isFinite(Number(value)) && Number(value) >= 0), "Ingresá un presupuesto válido."),
    currency: z.enum(["USD", "ARS"]).optional(),
  })
  .refine(
    (data) => Boolean(data.email?.trim() || data.phone?.trim()),
    {
      message: "Ingresá al menos un medio de contacto: WhatsApp o Correo electrónico.",
      path: ["phone"],
    }
  );

type FormValues = z.infer<typeof formSchema>;

type Props = {
  companyId?: string;
  leadId?: string;
  initialLead?: Lead;
  isEditing?: boolean;
};

export function NewLeadForm({ companyId = "c1", leadId, initialLead, isEditing = false }: Props) {
  const router = useRouter();
  const { user, isAdvisor } = useCurrentSession();
  const [loadError, setLoadError] = useState("");
  const [activeLead, setActiveLead] = useState<Lead | null>(initialLead ?? null);
  const [isLoadingLead, setIsLoadingLead] = useState(Boolean(leadId && !initialLead));
  const [selectedCategory, setSelectedCategory] = useState<AssetCategory | null>(null);
  const [selectedProjectId, setSelectedProjectId] = useState("");
  const [selectedAsset, setSelectedAsset] = useState<Property | null>(null);
  const [assetSearchQuery, setAssetSearchQuery] = useState("");
  const [allProperties, setAllProperties] = useState<Property[]>([]);
  const [allProjects, setAllProjects] = useState<Project[]>([]);
  const [isSubmitting, setIsSubmitting] = useState(false);
  // EVP-336: projects mentioned in the typed name, offered (never applied) until the advisor confirms one.
  const [nameSuggestion, setNameSuggestion] = useState<{ name: string; items: LeadNameProjectSuggestion[] } | null>(null);
  const [stripProjectFromName, setStripProjectFromName] = useState(true);
  const queriedName = useRef("");
  const dismissedName = useRef("");
  const [review, setReview] = useState<FormValues | null>(null);
  const savingReview = useRef(false);
  const idempotencyKey = useRef(typeof crypto !== "undefined" && "randomUUID" in crypto ? crypto.randomUUID() : `${Date.now()}-${Math.random()}`);
  const versionAfterConflict = useRef<number | undefined>(undefined);
  const [resetPending, setResetPending] = useState(false);
  // EVP-180: optional extended profile; null = untouched (edit keeps what the API has and doesn't resend it).
  const [profileDraft, setProfileDraft] = useState<LeadExtendedProfile | null>(null);
  const [profileErrors, setProfileErrors] = useState<Record<string, string>>({});
  const [profileOpen, setProfileOpen] = useState(false);
  const profileValue = profileDraft ?? mapApiProfile(activeLead?.profile);
  // EVP-235: reason for a lead created as, or moved into, Descartado.
  const [discardReason, setDiscardReason] = useState<DiscardReason>({ code: "", detail: "" });
  const [discardReasonMessage, setDiscardReasonMessage] = useState<string | null>(null);

  const { advisors: advisorList, error: advisorsError } = useLeadAdvisors(!isAdvisor);

  useEffect(() => {
    let active = true;
    if (leadId && !initialLead) {
      async function fetchLead() {
        if (!isMockDataMode) {
          try {
            const fetched = await loadEverpropLeadById(leadId!);
            if (active && fetched) {
              setActiveLead(fetched);
              setIsLoadingLead(false);
              return;
            }
          } catch {
            if (active) { setLoadError("No se pudo cargar el cliente. Reintentá recargando la página."); setIsLoadingLead(false); }
            return;
          }
        }
        if (active) {
          const stored = loadLeadList(sampleLeads, companyId);
          const found = stored.find((l) => l.id === leadId);
          if (found) setActiveLead(found);
          setIsLoadingLead(false);
        }
      }
      void fetchLead();
    }
    return () => {
      active = false;
    };
  }, [leadId, initialLead, companyId]);

  useEffect(() => {
    let active = true;
    // ponytail: el rol rotador carga el catálogo provisoriamente para vincular inmuebles (EVP-21)
    async function loadData() {
      if (!isMockDataMode) {
        try {
          const catalog = await loadEverpropCatalog();
          if (!active) return;
          setAllProperties(catalog.properties);
          setAllProjects(catalog.projects);
          return;
        } catch {
          if (active) setLoadError("No se pudo cargar el catálogo. Reintentá recargando la página.");
          return;
        }
      }
      if (!active) return;
      setAllProperties(loadPropertyList(sampleProperties, companyId));
      setAllProjects(loadProjectList(sampleProjects, companyId));
    }
    void loadData();
    return () => {
      active = false;
    };
  }, [companyId]);

  useEffect(() => {
    let active = true;
    async function loadProjectProps() {
      if (!selectedProjectId || isMockDataMode) return;
      try {
        const { loadEverpropPropertiesByProject } = await import("@/lib/everprop-api");
        const props = await loadEverpropPropertiesByProject(selectedProjectId);
        console.log("Loaded properties for project", selectedProjectId, "count:", props.length);
        if (!active) return;
        setAllProperties(prev => {
          const map = new Map(prev.map(p => [p.id, p]));
          props.forEach(p => map.set(p.id, p));
          console.log("Updated allProperties, new size:", map.size);
          return Array.from(map.values());
        });
      } catch (e) {
        console.error("Failed to load project properties", e);
      }
    }
    void loadProjectProps();
    return () => { active = false; };
  }, [selectedProjectId]);

  const form = useForm<FormValues>({
    resolver: zodResolver(formSchema),
    defaultValues: {
      name: "",
      origin: "WhatsApp",
      email: "",
      phone: "",
      stage: "new",
      priority: "NORMAL",
      budget: "",
      currency: "USD",
      notes: "",
      agentId: isAdvisor ? user?.id : "",
    },
  });
  const hasDraft = form.formState.isDirty || Boolean(selectedCategory || selectedProjectId || selectedAsset || assetSearchQuery.trim() || profileDraft);

  useEffect(() => {
    if (activeLead) {
      form.reset({
        name: activeLead.name || "",
        origin: activeLead.origin || "Web",
        email: activeLead.email || "",
        phone: activeLead.phone || "",
        stage: activeLead.stage || "new",
        notes: activeLead.notes || "",
        agentId: activeLead.agentId || (isAdvisor ? user?.id : ""),
      });

      if (activeLead.interestCategory) {
        setSelectedCategory(activeLead.interestCategory);
      }
      if (activeLead.projectId) {
        setSelectedProjectId(activeLead.projectId);
      }
    } else if (isAdvisor && user?.id) {
      form.setValue("agentId", user.id);
    }
  }, [activeLead, form, isAdvisor, user?.id]);

  useEffect(() => {
    if (activeLead && allProperties.length > 0 && !selectedAsset) {
      const candidateId =
        activeLead.propertyIds?.[0] ||
        activeLead.interests?.[0]?.propertyId ||
        activeLead.interests?.[0]?.unitId;
      if (candidateId) {
        const found = allProperties.find((p) => p.id === candidateId);
        if (found) {
          setSelectedAsset(found);
          if (!selectedCategory) setSelectedCategory(inferLeadInterestCategory(found));
          if (!selectedProjectId && found.projectId) setSelectedProjectId(found.projectId);
        }
      }
    }
  }, [activeLead, allProperties, selectedAsset, selectedCategory, selectedProjectId]);

  const draftStorageKey = !isEditing ? `everprop:new-lead-draft:${companyId}` : "";
  const watchedName = form.watch("name");
  const watchedOrigin = form.watch("origin");
  const watchedStage = form.watch("stage");
  const needsDiscardReason = watchedStage === "discarded" && activeLead?.stage !== "discarded";
  const watchedPriority = form.watch("priority");
  const watchedBudget = form.watch("budget");
  const watchedCurrency = form.watch("currency");
  const watchedNotes = form.watch("notes");
  const watchedAgentId = form.watch("agentId");
  const watchedPhone = form.watch("phone");
  const watchedEmail = form.watch("email");
  const isContactModified = useMemo(() => {
    if (!isEditing || !activeLead) return false;
    const phoneChanged = (watchedPhone?.trim() || "") !== (activeLead.phone?.trim() || "");
    const emailChanged = (watchedEmail?.trim() || "") !== (activeLead.email?.trim() || "");
    return phoneChanged || emailChanged;
  }, [isEditing, activeLead, watchedPhone, watchedEmail]);

  useEffect(() => {
    if (!draftStorageKey || typeof sessionStorage === "undefined") return;
    try {
      const raw = sessionStorage.getItem(draftStorageKey);
      if (!raw) return;
      const saved = JSON.parse(raw);
      if (saved?.values && typeof saved.values === "object") {
        form.reset({
          name: "",
          origin: "WhatsApp",
          email: "",
          phone: "",
          stage: "new",
          priority: "NORMAL",
          budget: "",
          currency: "USD",
          notes: "",
          agentId: isAdvisor ? user?.id : "",
          ...saved.values,
        });
      }
      if (saved?.selectedCategory) setSelectedCategory(saved.selectedCategory);
      if (saved?.selectedProjectId) setSelectedProjectId(saved.selectedProjectId);
      if (saved?.assetSearchQuery) setAssetSearchQuery(saved.assetSearchQuery);
    } catch { /* ignore */ }
  }, [draftStorageKey, form, isAdvisor, user?.id]);

  useEffect(() => {
    if (!draftStorageKey || typeof sessionStorage === "undefined") return;
    try {
      const hasAnyValue = Boolean(
        watchedName?.trim() || watchedPhone?.trim() || watchedEmail?.trim() || watchedBudget?.trim() || watchedNotes?.trim() || selectedCategory || selectedProjectId || assetSearchQuery.trim()
      );
      if (!hasAnyValue) return;
      sessionStorage.setItem(
        draftStorageKey,
        JSON.stringify({
          values: {
            name: watchedName || "",
            origin: watchedOrigin || "WhatsApp",
            email: watchedEmail || "",
            phone: watchedPhone || "",
            stage: watchedStage || "new",
            priority: watchedPriority || "NORMAL",
            budget: watchedBudget || "",
            currency: watchedCurrency || "USD",
            notes: watchedNotes || "",
            agentId: watchedAgentId || (isAdvisor ? user?.id : ""),
          },
          selectedCategory,
          selectedProjectId,
          assetSearchQuery,
        })
      );
    } catch { /* ignore */ }
  }, [draftStorageKey, watchedName, watchedOrigin, watchedEmail, watchedPhone, watchedStage, watchedPriority, watchedBudget, watchedCurrency, watchedNotes, watchedAgentId, selectedCategory, selectedProjectId, assetSearchQuery, isAdvisor, user?.id]);

  useEffect(() => {
    if (!hasDraft || typeof window === "undefined") return;
    const onBeforeUnload = (event: BeforeUnloadEvent) => {
      event.preventDefault();
      event.returnValue = "";
    };
    window.addEventListener("beforeunload", onBeforeUnload);
    return () => window.removeEventListener("beforeunload", onBeforeUnload);
  }, [hasDraft]);

  const availableProjects = useMemo(() => {
    if (!selectedCategory) {
      return allProjects;
    }
    return allProjects.filter((project) => {
      if (selectedCategory === "loteo") return project.type === "land_development";
      if (selectedCategory === "edificio") return project.type === "building";
      if (selectedCategory === "comercial") return project.type === "commercial";
      return true;
    });
  }, [allProjects, selectedCategory]);

  const availableAssets = useMemo(() => {
    const query = assetSearchQuery.toLowerCase().trim();

    return allProperties
      .filter((property) => !selectedCategory || inferLeadInterestCategory(property) === selectedCategory)
      .filter((property) => !selectedProjectId || property.projectId === selectedProjectId)
      .filter((property) => {
        if (!query) return true;
        const project = property.projectId ? allProjects.find((candidate) => candidate.id === property.projectId) : null;
        return [property.title, property.unitNumber, property.sectorName, property.neighborhood, project?.name]
          .filter((value): value is string => Boolean(value))
          .some((value) => value.toLowerCase().includes(query));
      });
  }, [allProjects, allProperties, assetSearchQuery, selectedCategory, selectedProjectId]);

  const selectedProject = allProjects.find((project) => project.id === selectedProjectId);

  const handleCategorySelect = (category: AssetCategory) => {
    const nextCategory = selectedCategory === category ? null : category;
    setSelectedCategory(nextCategory);

    if (selectedProjectId && nextCategory) {
      const project = allProjects.find((p) => p.id === selectedProjectId);
      if (project) {
        let matches = true;
        if (nextCategory === "loteo" && project.type !== "land_development") matches = false;
        if (nextCategory === "edificio" && project.type !== "building") matches = false;
        if (nextCategory === "comercial" && project.type !== "commercial") matches = false;
        if (!matches) {
          setSelectedProjectId("");
        }
      }
    }

    if (selectedAsset && nextCategory && inferLeadInterestCategory(selectedAsset) !== nextCategory) {
      setSelectedAsset(null);
    }
  };

  const handleProjectSelect = (projectId: string) => {
    setSelectedProjectId(projectId);
    if (selectedAsset && selectedAsset.projectId !== projectId) setSelectedAsset(null);
  };

  const suggestProjectFromName = async (rawName: string) => {
    const name = rawName.trim();
    if (isEditing || isMockDataMode || name.length < 2 || name === queriedName.current || name === dismissedName.current) return;
    queriedName.current = name;
    try {
      const items = await loadEverpropLeadNameProjectSuggestions(name);
      setNameSuggestion(items.length > 0 ? { name, items } : null);
    } catch {
      setNameSuggestion(null); // A failed suggestion never blocks the form.
    }
  };

  const visibleNameSuggestion = nameSuggestion
    && nameSuggestion.name === watchedName?.trim()
    && !nameSuggestion.items.some((item) => item.projectId === selectedProjectId)
    ? nameSuggestion
    : null;

  const applyNameSuggestion = (item: LeadNameProjectSuggestion) => {
    const type = allProjects.find((project) => project.id === item.projectId)?.type;
    const category: AssetCategory | null = type === "land_development" ? "loteo" : type === "building" ? "edificio" : type === "commercial" ? "comercial" : null;
    if (category) setSelectedCategory(category);
    handleProjectSelect(item.projectId);
    if (stripProjectFromName && item.proposedName.trim().length >= 2) {
      form.setValue("name", item.proposedName, { shouldDirty: true, shouldValidate: true });
    }
    setNameSuggestion(null);
  };

  const dismissNameSuggestion = () => {
    dismissedName.current = nameSuggestion?.name ?? "";
    setNameSuggestion(null);
  };

  const handleAssetSelect = (asset: Property) => {
    setSelectedAsset(asset);
    setSelectedCategory(inferLeadInterestCategory(asset));
    setSelectedProjectId(asset.projectId ?? "");
  };

  const handleReset = () => {
    if (draftStorageKey && typeof sessionStorage !== "undefined") {
      try { sessionStorage.removeItem(draftStorageKey); } catch { /* ignore */ }
    }
    setSelectedCategory(null);
    setSelectedProjectId("");
    setSelectedAsset(null);
    setAssetSearchQuery("");
    setNameSuggestion(null);
    queriedName.current = "";
    dismissedName.current = "";
    setProfileDraft(null);
    setProfileErrors({});
    setDiscardReason({ code: "", detail: "" });
    setDiscardReasonMessage(null);
    form.reset({
      name: "",
      origin: "WhatsApp",
      email: "",
      phone: "",
      stage: "new",
      priority: "NORMAL",
      budget: "",
      currency: "USD",
      notes: "",
      agentId: isAdvisor ? user?.id : "",
    });
  };

  const onFormError = (errors: any) => {
    console.error("Form validation errors:", errors);
    const firstKey = Object.keys(errors)[0];
    const firstError = errors[firstKey];
    if (firstError?.message) {
      toast.error(`Error en el formulario: ${firstError.message}`);
    } else {
      toast.error("Por favor revisá los campos obligatorios del formulario.");
    }
  };

  const onSubmit = async (data: FormValues) => {
    if (advisorsError) { toast.error(advisorsError); return; }
    setIsSubmitting(true);
    const trimmedName = data.name.trim();
    const assignedAgentId = isAdvisor ? user?.id : (data.agentId || undefined);
    const projectId = selectedAsset?.projectId ?? (selectedProjectId || undefined);
    const selectedAssetIsUnit = isProjectUnit(selectedAsset ?? undefined);
    const targetCategory = selectedCategory ?? (selectedAsset ? inferLeadInterestCategory(selectedAsset) : undefined);
    
    const firstInterest: LeadInterest | undefined = (targetCategory || projectId || selectedAsset)
      ? {
          ...createLeadInterest(companyId, {
            category: targetCategory,
            projectId,
            propertyId: selectedAsset?.id,
            unitId: selectedAsset && selectedAssetIsUnit ? selectedAsset.id : undefined,
          }),
          propertyTitle: selectedAsset?.title,
          price: selectedAsset?.price,
          currency: selectedAsset?.currency,
        }
      : undefined;

    if (isEditing && activeLead) {
      const existingInterests = (activeLead.interests || []).filter(
        (i) => (!selectedAsset || (i.propertyId !== selectedAsset.id && i.unitId !== selectedAsset.id))
      );
      const updatedInterests = firstInterest ? [firstInterest, ...existingInterests] : activeLead.interests;

      const updatedLead: Lead = {
        ...activeLead,
        name: trimmedName || activeLead.name,
        phone: data.phone?.trim() || "",
        email: data.email?.trim() || "",
        origin: data.origin || activeLead.origin,
        stage: data.stage || activeLead.stage,
        lostReason: needsDiscardReason ? discardReasonText(discardReason) : (data.stage || activeLead.stage) === "discarded" ? activeLead.lostReason : undefined,
        notes: data.notes?.trim() || "",
        agentId: isAdvisor ? activeLead.agentId : assignedAgentId,
        projectId,
        propertyIds: selectedAsset ? [selectedAsset.id] : (activeLead.propertyIds || []),
        unitIds: selectedAsset && selectedAssetIsUnit ? [selectedAsset.id] : activeLead.unitIds,
        interestCategory: targetCategory ?? activeLead.interestCategory,
        interests: updatedInterests,
        ...(profileDraft ? { profile: cleanProfile(profileDraft) as Record<string, unknown> } : {}),
        lastActivity: new Date().toISOString(),
      };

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
          await updateEverpropLead(activeLead.id, {
            name: updatedLead.name,
            ...(updatedLead.origin !== activeLead.origin ? { origin: updatedLead.origin } : {}),
            email: updatedLead.email,
            phone: updatedLead.phone,
            ...(updatedLead.stage !== activeLead.stage ? { stage: stageApiMap[updatedLead.stage] || "NEW" } : {}),
            ...(needsDiscardReason ? { lostReason: discardReason } : {}),
            notes: updatedLead.notes,
            ...(!isAdvisor && updatedLead.agentId !== activeLead.agentId ? { agentId: updatedLead.agentId || null } : {}),
            ...(profileDraft ? { profile: cleanProfile(profileDraft) } : {}),
            version: versionAfterConflict.current ?? activeLead.version,
          });
          if (selectedAsset?.id) {
            await attachEverpropLeadProperty(activeLead.id, selectedAsset.id, {
              price: selectedAsset.price,
              currency: selectedAsset.currency,
            });
          } else if (selectedProjectId && !(activeLead.interests ?? []).some((i) => i.projectId === selectedProjectId)) {
            await createEverpropLeadInterest(activeLead.id, {
              projectId: selectedProjectId,
              operation: "SALE",
              category: targetCategory || null,
            });
          }
        } catch (e: any) {
          if (isLeadVersionConflict(e)) {
            // EVP-134: not setActiveLead — that effect would overwrite the draft. The next save is a deliberate overwrite.
            versionAfterConflict.current = (await loadEverpropLeadById(activeLead.id).catch(() => null))?.version;
            toast.warning("Otra persona modificó este lead mientras lo editabas. Tus cambios siguen en el formulario: si guardás de nuevo, reemplazan los suyos.");
          } else {
            toast.error("Error al actualizar lead en base de datos: " + (e.message || "Error desconocido"));
          }
          setIsSubmitting(false);
          return;
        }
      }

      if (isMockDataMode) {
        const stored = loadLeadList(sampleLeads, companyId);
        const nextLeads = stored.some((l) => l.id === updatedLead.id)
          ? stored.map((l) => (l.id === updatedLead.id ? updatedLead : l))
          : [updatedLead, ...stored];
        saveLeadList(nextLeads, companyId);
      }

      toast.success("Ficha del lead completada con éxito.");
      router.push(`/admin/leads/${activeLead.id}`);
      router.refresh();
      return;
    }

    const nextLead: Lead = {
      id: crypto.randomUUID(),
      companyId,
      name: trimmedName,
      origin: data.origin,
      propertyIds: selectedAsset ? [selectedAsset.id] : [],
      unitIds: selectedAsset && selectedAssetIsUnit ? [selectedAsset.id] : undefined,
      projectId,
      interestCategory: selectedCategory ?? undefined,
      stage: data.stage,
      lostReason: needsDiscardReason ? discardReasonText(discardReason) : undefined,
      lastActivity: new Date().toISOString(),
      phone: data.phone?.trim() || undefined,
      email: data.email?.trim() || undefined,
      notes: data.notes?.trim() || undefined,
      interests: firstInterest ? [firstInterest] : [],
      agentId: assignedAgentId,
      ...(profileDraft && profileHasData(profileDraft) ? { profile: cleanProfile(profileDraft) as Record<string, unknown> } : {}),
    };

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
        const created = await createEverpropLead({
          name: trimmedName,
          origin: nextLead.origin,
          email: nextLead.email,
          phone: nextLead.phone,
          stage: stageApiMap[nextLead.stage] || "NEW",
          priority: data.priority,
          budget: data.budget ? Number(data.budget) : undefined,
          currency: data.currency,
          notes: nextLead.notes,
          agentId: nextLead.agentId,
          propertyId: selectedAsset?.id || null,
          idempotencyKey: idempotencyKey.current,
          ...(profileDraft && profileHasData(profileDraft) ? { profile: cleanProfile(profileDraft) } : {}),
          ...(needsDiscardReason ? { lostReason: discardReason } : {}),
        });
        nextLead.id = created.id;
        if (!created.duplicate && !selectedAsset?.id && selectedProjectId) {
          await createEverpropLeadInterest(created.id, {
            projectId: selectedProjectId,
            operation: "SALE",
            category: selectedCategory || null,
          });
        }
        if (created.duplicate) {
          // EVP-232: say whose portfolio protects this client before opening the existing lead.
          const portfolio = created.portfolio ? `${portfolioBadgeText(created.portfolio)}. ` : "";
          toast.info("Este contacto ya tiene un lead abierto", { description: `${portfolio}Te llevamos a la ficha de ${created.name}. No se creó otro lead.` });
          if (draftStorageKey && typeof sessionStorage !== "undefined") {
            try { sessionStorage.removeItem(draftStorageKey); } catch { /* ignore */ }
          }
          router.push(`/admin/leads/${created.id}`);
          return;
        }
      } catch (e: any) {
        toast.error("Error al guardar lead en base de datos: " + (e.message || "Error desconocido"));
        setIsSubmitting(false);
        return;
      }
    }

    try {
      if (isMockDataMode) appendLeadToStorage(nextLead, sampleLeads, companyId);

      if (isMockDataMode && nextLead.agentId) {
        try {
          const channel = new BroadcastChannel("everprop_events");
          channel.postMessage({ type: "LEAD_REASSIGNED", targetAgentId: nextLead.agentId, leadName: nextLead.name });
          channel.close();
          createNotification(nextLead.agentId, `Se te ha asignado el nuevo lead "${nextLead.name}"`, {
            title: "Nuevo lead asignado",
            leadId: nextLead.id,
            actionUrl: `/admin/leads/${nextLead.id}`,
            eventType: "LEAD_CREATED",
          });
        } catch (err) {
          console.error(err);
        }
      }

      toast.success("Lead registrado con éxito", {
        description: selectedAsset
          ? `${trimmedName} fue asociado a ${selectedAsset.title}.`
          : `${trimmedName} se registró correctamente en el pipeline.`,
      });

      if (draftStorageKey && typeof sessionStorage !== "undefined") {
        try { sessionStorage.removeItem(draftStorageKey); } catch { /* ignore */ }
      }
      router.push("/admin/leads");
    } catch {
      toast.error("No pudimos guardar el lead en almacenamiento local");
      setIsSubmitting(false);
    }
  };

  if (loadError) return <p role="alert" className="rounded-xl border border-amber-500/40 p-4">{loadError}</p>;
  if (isEditing && isLoadingLead) {
    return (
      <div className="mi-day leads-workspace lead-form max-w-[1500px] mx-auto space-y-6">
        <div className="h-6 w-44 animate-pulse rounded-lg bg-slate-200 dark:bg-slate-800" />
        <div className="h-[36rem] animate-pulse rounded-2xl bg-slate-100 dark:bg-slate-900 border border-slate-200 dark:border-slate-800" />
      </div>
    );
  }

  return (
    <div className="mi-day leads-workspace lead-form max-w-[1500px] mx-auto space-y-6">
      <Link
        href={isEditing && (activeLead?.id || leadId) ? `/admin/leads/${activeLead?.id || leadId}` : "/admin/leads"}
        className="inline-flex items-center gap-2 text-sm font-semibold text-slate-500 hover:text-slate-900 transition-colors dark:text-slate-400 dark:hover:text-slate-100"
      >
        <ArrowLeft className="h-4 w-4" /> {isEditing ? "Volver a la ficha del lead" : "Mis Leads"}
      </Link>

      <Card className="w-full overflow-hidden border border-border bg-card shadow-sm rounded-2xl p-0">
        <div className="bg-card px-5 py-5 text-card-foreground border-b border-border sm:px-6">
          <div className="flex items-center gap-3">
            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-blue-600 text-white shadow-sm">
              <UserPlus size={20} aria-hidden="true" />
            </span>
            <div>
              <h1 className="text-xl font-bold text-card-foreground">
                {isEditing ? `Completar Ficha: ${activeLead?.name || ""}` : "Nuevo lead"}
              </h1>
              <CardDescription className="text-sm text-muted-foreground mt-1 leading-relaxed">
                {isEditing
                  ? "Actualizá los datos de contacto, requerimientos comerciales y activos de interés del prospecto."
                  : "Completá el nombre y un teléfono o correo. El interés y las notas son opcionales."}
              </CardDescription>
            </div>
          </div>
        </div>

        <form id="new-lead-page-form" onSubmit={form.handleSubmit(data => {
          const errors = profileDraft ? validateProfile(profileDraft) : {};
          setProfileErrors(errors);
          if (Object.keys(errors).length > 0) {
            setProfileOpen(true);
            toast.error("Revisá los datos del cliente marcados.");
            return;
          }
          const message = needsDiscardReason ? discardReasonError(discardReason) : null;
          setDiscardReasonMessage(message);
          if (!message) setReview(data);
        }, onFormError)}>
          <aside className="leads-focus lead-form-help"><h2>Antes de guardar</h2><p>Revisá los datos y el asesor responsable. En el siguiente paso vas a confirmar la ficha completa.</p></aside>
          <CardContent className="p-3 sm:p-6 space-y-6">
            <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-2">
              {/* ── Seccion 1: Datos basicos del lead ── */}
              <section className="space-y-4 rounded-2xl border border-slate-200 bg-slate-50/70 p-3 sm:p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900/50" aria-labelledby="lead-basic-data">
                <div className="flex items-center gap-2.5 border-b border-slate-200 dark:border-slate-800 pb-3">
                  <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-blue-100 text-blue-700 dark:bg-blue-950/80 dark:text-blue-300">
                    <User size={16} aria-hidden="true" />
                  </span>
                  <div>
                    <h2 id="lead-basic-data" className="text-sm font-bold text-slate-900 dark:text-slate-100">Datos básicos del lead</h2>
                  </div>
                </div>

                <Controller
                  name="name"
                  control={form.control}
                  render={({ field, fieldState }) => (
                    <Field data-invalid={fieldState.invalid}>
                      <div className="flex items-center justify-between">
                        <FieldLabel htmlFor="lead-name" className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                          Nombre completo <span className="text-rose-500">*</span>
                        </FieldLabel>
                      </div>
                      <Input
                        {...field}
                        id="lead-name"
                        autoComplete="name"
                        autoFocus={!isEditing}
                        aria-invalid={fieldState.invalid}
                        onBlur={() => {
                          field.onBlur();
                          void suggestProjectFromName(field.value);
                        }}
                        placeholder="Ejemplo: Marcos Gallardo"
                        className="h-10 border-slate-300 bg-white px-3 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 rounded-lg shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-100 dark:placeholder:text-slate-500"
                      />
                      {fieldState.invalid && <FieldError errors={[fieldState.error]} className="text-xs font-medium text-rose-600" />}
                      {visibleNameSuggestion && (
                        <div role="status" className="mt-2 rounded-lg border border-blue-200 bg-blue-50 p-2.5 text-xs dark:border-blue-900 dark:bg-blue-950/40">
                          <p className="font-semibold text-slate-800 dark:text-slate-100">
                            {visibleNameSuggestion.items.length === 1
                              ? `¿Proyecto de interés: ${visibleNameSuggestion.items[0].projectName}?`
                              : "¿Proyecto de interés? El nombre puede referirse a:"}
                          </p>
                          <div className="mt-2 flex flex-wrap items-center gap-2">
                            {visibleNameSuggestion.items.map((item) => (
                              <Button key={item.projectId} type="button" size="sm" onClick={() => applyNameSuggestion(item)}>
                                {visibleNameSuggestion.items.length === 1 ? "Asignar" : item.projectName}
                              </Button>
                            ))}
                            <Button type="button" size="sm" variant="ghost" onClick={dismissNameSuggestion}>No</Button>
                          </div>
                          {visibleNameSuggestion.items.some((item) => item.proposedName.trim().length >= 2) && (
                            <label className="mt-2 flex items-center gap-1.5 text-slate-600 dark:text-slate-300">
                              <input type="checkbox" checked={stripProjectFromName} onChange={(event) => setStripProjectFromName(event.target.checked)} />
                              {visibleNameSuggestion.items.length === 1
                                ? `Quitar el proyecto del nombre (queda «${visibleNameSuggestion.items[0].proposedName}»)`
                                : "Quitar el proyecto del nombre"}
                            </label>
                          )}
                        </div>
                      )}
                    </Field>
                  )}
                />

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <Controller
                    name="phone"
                    control={form.control}
                    render={({ field, fieldState }) => (
                      <Field data-invalid={fieldState.invalid}>
                        <FieldLabel htmlFor="lead-phone" className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                          WhatsApp / Teléfono
                        </FieldLabel>
                        <div className="relative">
                          <Phone size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" aria-hidden="true" />
                          <Input
                            {...field}
                            id="lead-phone"
                            type="tel"
                            inputMode="tel"
                            autoComplete="tel"
                            aria-invalid={fieldState.invalid}
                            placeholder="+54 9 11..."
                            className="h-10 border-slate-300 bg-white pl-9 pr-3 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 rounded-lg shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-100 dark:placeholder:text-slate-500"
                          />
                        </div>
                        {fieldState.invalid && <FieldError errors={[fieldState.error]} className="text-xs font-medium text-rose-600" />}
                      </Field>
                    )}
                  />

                  <Controller
                    name="email"
                    control={form.control}
                    render={({ field, fieldState }) => (
                      <Field data-invalid={fieldState.invalid}>
                        <FieldLabel htmlFor="lead-email" className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                          Email
                        </FieldLabel>
                        <div className="relative">
                          <Mail size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" aria-hidden="true" />
                          <Input
                            {...field}
                            id="lead-email"
                            type="email"
                            inputMode="email"
                            autoComplete="email"
                            aria-invalid={fieldState.invalid}
                            placeholder="lead@ejemplo.com"
                            className="h-10 border-slate-300 bg-white pl-9 pr-3 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 rounded-lg shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-100 dark:placeholder:text-slate-500"
                          />
                        </div>
                        {fieldState.invalid && <FieldError errors={[fieldState.error]} className="text-xs font-medium text-rose-600" />}
                      </Field>
                    )}
                  />
                </div>

                <p className="text-[11px] text-slate-500 dark:text-slate-400">
                  Podés ingresar WhatsApp, correo electrónico o ambos (al menos un medio de contacto es requerido).
                </p>

                {isContactModified && (
                  <div className="rounded-xl border border-amber-200 bg-amber-50/90 p-3 text-xs text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/40 dark:text-amber-200 flex items-start gap-2.5 shadow-2xs">
                    <AlertTriangle className="size-4 text-amber-600 shrink-0 mt-0.5" />
                    <div>
                      <span className="font-bold">Aviso de modificación de contacto:</span> Has editado el teléfono o correo electrónico del lead. La nueva información reemplazará la registrada previamente en el CRM.
                    </div>
                  </div>
                )}

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <Controller
                    name="origin"
                    control={form.control}
                    render={({ field, fieldState }) => (
                      <Field data-invalid={fieldState.invalid}>
                        <FieldLabel htmlFor="lead-origin" className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                          Origen del contacto
                        </FieldLabel>
                        <select
                          {...field}
                          id="lead-origin"
                          disabled={activeLead?.originLocked}
                          aria-describedby={activeLead?.originLocked ? "lead-origin-hint" : undefined}
                          aria-invalid={fieldState.invalid}
                          className="h-10 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 shadow-sm outline-none focus:border-blue-500 focus:ring-1 focus:ring-blue-500 disabled:cursor-not-allowed disabled:opacity-60 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-100"
                        >
                          {[...new Set([...(activeLead?.origin ? [activeLead.origin] : []), ...ORIGINS])].map((origin) => <option key={origin} value={origin}>{origin}</option>)}
                        </select>
                        {activeLead?.originLocked && <p id="lead-origin-hint" className="text-xs text-slate-500 dark:text-slate-400">Lo registró el canal por el que ingresó.</p>}
                        {fieldState.invalid && <FieldError errors={[fieldState.error]} className="text-xs font-medium text-rose-600" />}
                      </Field>
                    )}
                  />

                  <Controller
                    name="stage"
                    control={form.control}
                    render={({ field }) => (
                      <Field>
                        <FieldLabel htmlFor="lead-stage" className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                          Estado comercial
                        </FieldLabel>
                        <select
                          {...field}
                          id="lead-stage"
                          className="h-10 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 shadow-sm outline-none focus:border-blue-500 focus:ring-1 focus:ring-blue-500 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-100"
                        >
                          <option value="new">Nuevo</option>
                          <option value="contacted" disabled={!isEditing}>Contactado</option>
                          <option value="visiting" disabled={!isEditing}>Visitando</option>
                          <option value="negotiation" disabled={!isEditing}>Negociación</option>
                          <option value="closing">Cierre</option>
                          <option value="discarded">Descartado</option>
                        </select>
                        {!isEditing && <p className="text-xs text-muted-foreground">Creá el lead como Nuevo. Después registrá un contacto para avanzar a Contactado, Visita o Negociación.</p>}
                      </Field>
                    )}
                  />
                </div>

                {needsDiscardReason && (
                  <DiscardReasonFields value={discardReason} onChange={(value) => { setDiscardReason(value); setDiscardReasonMessage(null); }} error={discardReasonMessage} />
                )}

                {!isEditing && <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <Field>
                    <FieldLabel htmlFor="lead-priority">Prioridad</FieldLabel>
                    <select id="lead-priority" {...form.register("priority")} className="h-10 rounded-lg border bg-background px-3">
                      <option value="LOW">Baja</option><option value="NORMAL">Normal</option><option value="HIGH">Alta</option><option value="URGENT">Urgente</option>
                    </select>
                  </Field>
                  <Field>
                    <FieldLabel htmlFor="lead-budget">Presupuesto</FieldLabel>
                    <Input id="lead-budget" type="number" min="0" step="0.01" {...form.register("budget")} aria-invalid={Boolean(form.formState.errors.budget)} />
                    {form.formState.errors.budget && <FieldError errors={[form.formState.errors.budget]} />}
                  </Field>
                  <Field>
                    <FieldLabel htmlFor="lead-currency">Moneda</FieldLabel>
                    <select id="lead-currency" {...form.register("currency")} className="h-10 rounded-lg border bg-background px-3"><option value="USD">USD</option><option value="ARS">ARS</option></select>
                  </Field>
                </div>}

                <Controller
                  name="notes"
                  control={form.control}
                  render={({ field, fieldState }) => (
                    <Field data-invalid={fieldState.invalid}>
                      <FieldLabel htmlFor="lead-notes" className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                        Notas / Comentarios
                      </FieldLabel>
                      <Textarea
                        {...field}
                        id="lead-notes"
                        rows={3}
                        aria-invalid={fieldState.invalid}
                        placeholder="Información relevante de la consulta, preferencias, presupuesto estimado..."
                        className="border-slate-300 bg-white p-2.5 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 rounded-lg shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-100 dark:placeholder:text-slate-500"
                      />
                      {fieldState.invalid && <FieldError errors={[fieldState.error]} className="text-xs font-medium text-rose-600" />}
                    </Field>
                  )}
                />

                {!isAdvisor && (
                  <Controller
                    name="agentId"
                    control={form.control}
                    render={({ field }) => (
                      <Field>
                        <FieldLabel htmlFor="lead-agent" className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                          Asesor comercial asignado
                        </FieldLabel>
                        <select
                          {...field}
                          id="lead-agent"
                          className="h-10 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 shadow-sm outline-none focus:border-blue-500 focus:ring-1 focus:ring-blue-500 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-100"
                        >
                          <option value="">Sin asignar (Global)</option>
                          {advisorList.map((advisor) => (
                            <option key={advisor.id} value={advisor.id}>{advisor.name}</option>
                          ))}
                        </select>
                      </Field>
                    )}
                  />
                )}
              </section>

              {/* ── Seccion 2: Interes inmobiliario (Opcional) ── */}
              <section className="space-y-4 rounded-2xl border border-slate-200 bg-slate-50/70 p-3 sm:p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900/50" aria-labelledby="lead-interest-data">
                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200 dark:border-slate-800 pb-3">
                  <div className="flex items-center gap-2.5">
                    <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-violet-100 text-violet-700 dark:bg-violet-950/80 dark:text-violet-300">
                      <Building2 size={16} aria-hidden="true" />
                    </span>
                    <h2 id="lead-interest-data" className="text-sm font-bold text-slate-900 dark:text-slate-100">Interés inmobiliario</h2>
                  </div>
                  <span className="shrink-0 whitespace-nowrap rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-[10px] font-semibold text-slate-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-400">
                    Opcional
                  </span>
                </div>

                <Field>
                  <FieldLabel className="text-xs font-semibold text-slate-700 dark:text-slate-300">Categoría de interés</FieldLabel>
                  <div className="lead-categories grid grid-cols-2 gap-2 mt-1">
                    {CATEGORIES.map((category) => {
                      const Icon = category.icon;
                      const isSelected = selectedCategory === category.id;
                      return (
                        <button
                          key={category.id}
                          type="button"
                          aria-pressed={isSelected}
                          onClick={() => handleCategorySelect(category.id)}
                          className={cn(
                            "flex min-h-20 flex-col items-start gap-2 rounded-lg border p-3 text-left transition-all shadow-sm sm:min-h-0 sm:flex-row sm:items-center sm:gap-2.5",
                            isSelected
                              ? "border-blue-500 bg-blue-50 text-blue-900 ring-2 ring-blue-500/20 dark:bg-blue-950/40 dark:text-blue-200 dark:border-blue-500"
                              : "border-slate-200 bg-white hover:border-slate-300 text-slate-700 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-300 dark:hover:border-slate-700 dark:hover:bg-slate-900",
                          )}
                        >
                          <span className={cn("flex h-7 w-7 shrink-0 items-center justify-center rounded-md border", category.color)}>
                            <Icon size={14} aria-hidden="true" />
                          </span>
                          <div className="min-w-0 w-full sm:w-auto sm:flex-1">
                            <span className="block text-xs font-bold leading-snug">{category.title}</span>
                          </div>
                          {isSelected && <Check size={14} className="shrink-0 text-blue-600 dark:text-blue-400" aria-hidden="true" />}
                        </button>
                      );
                    })}
                  </div>
                </Field>

                <Field>
                  <FieldLabel htmlFor="lead-project" className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                    Desarrollo / Proyecto
                  </FieldLabel>
                  <select
                    id="lead-project"
                    value={selectedProjectId}
                    onChange={(event) => handleProjectSelect(event.target.value)}
                    className="mt-1 h-10 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 shadow-sm outline-none focus:border-blue-500 focus:ring-1 focus:ring-blue-500 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-100"
                  >
                    <option value="">
                      {selectedCategory ? "Todos los proyectos de esta categoría" : "Sin proyecto"}
                    </option>
                    {availableProjects.map((project) => (
                      <option key={project.id} value={project.id}>{project.name}</option>
                    ))}
                  </select>
                </Field>

                <Field>
                  <FieldLabel htmlFor="lead-property-search" className="text-xs font-semibold text-slate-700 dark:text-slate-300">
                    Activo específica
                  </FieldLabel>

                  {selectedAsset && (
                    <div className="lead-selected-asset my-2 flex flex-wrap items-center gap-2.5 rounded-lg border border-blue-300 bg-blue-50 p-2.5 shadow-sm dark:border-blue-900 dark:bg-blue-950/40">
                      <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-blue-600 text-white">
                        <Building2 size={14} aria-hidden="true" />
                      </span>
                      <div className="min-w-0 flex-1">
                        <p className="text-xs font-bold text-slate-900 truncate dark:text-slate-100">{selectedAsset.title}</p>
                        <p className="text-[10px] text-slate-500 break-words dark:text-slate-400">
                          {selectedProject?.name ?? `${selectedAsset.neighborhood}, ${selectedAsset.city}`}
                        </p>
                      </div>
                      <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        onClick={() => setSelectedAsset(null)}
                        className="h-7 w-7 shrink-0 text-slate-500 hover:bg-muted hover:text-slate-800 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-200"
                        aria-label="Quitar activo seleccionado"
                      >
                        <X size={14} aria-hidden="true" /> Quitar activo
                      </Button>
                    </div>
                  )}

                  <div className="relative mt-1">
                    <Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" aria-hidden="true" />
                    <Input
                      id="lead-property-search"
                      value={assetSearchQuery}
                      onChange={(event) => setAssetSearchQuery(event.target.value)}
                      placeholder="Buscar inmueble…"
                      className="h-10 border-slate-300 bg-white pl-9 pr-3 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 rounded-lg shadow-sm dark:border-slate-800 dark:bg-slate-950 dark:text-slate-100 dark:placeholder:text-slate-500"
                    />
                  </div>

                  <div className="mt-2 max-h-60 space-y-1.5 overflow-y-auto pr-1">
                    {availableAssets.length > 0 ? (
                      availableAssets.slice(0, 50).map((asset) => {
                        const project = asset.projectId ? allProjects.find((candidate) => candidate.id === asset.projectId) : null;
                        const isSelected = selectedAsset?.id === asset.id;
                        return (
                          <button
                            key={asset.id}
                            type="button"
                            onClick={() => handleAssetSelect(asset)}
                            className={cn(
                              "flex w-full items-center gap-2.5 rounded-lg border p-2 text-left transition-all",
                              isSelected
                                ? "border-blue-400 bg-blue-50/80 dark:border-blue-700 dark:bg-blue-950/50"
                                : "border-slate-200 bg-white hover:border-slate-300 hover:bg-muted dark:border-slate-800 dark:bg-slate-950 dark:hover:border-slate-700 dark:hover:bg-slate-900",
                            )}
                          >
                            <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-md bg-slate-100 text-xs font-bold text-blue-700 border border-slate-200 dark:bg-slate-900 dark:text-blue-400 dark:border-slate-800">
                              <Building2 size={16} aria-hidden="true" />
                            </span>
                            <span className="min-w-0 flex-1">
                              <span className="block text-xs font-semibold text-slate-900 break-words dark:text-slate-100">{asset.title}</span>
                              <span className="block text-[10px] text-slate-500 break-words dark:text-slate-400">
                                {project?.name ? `${project.name} · ` : ""}{asset.neighborhood}
                              </span>
                            </span>
                            {isSelected && <Check size={14} className="shrink-0 text-blue-600 dark:text-blue-400" aria-hidden="true" />}
                          </button>
                        );
                      })
                    ) : (
                      <p className="rounded-lg border border-dashed border-slate-200 bg-white p-4 text-center text-xs text-slate-400 dark:border-slate-800 dark:bg-slate-950 dark:text-slate-500">
                        No se encontraron activos con esos filtros.
                      </p>
                    )}
                  </div>
                </Field>
              </section>
            </div>

            {/* EVP-180: perfil extendido, cerrado por defecto para no frenar el alta rápida */}
            <details
              open={profileOpen}
              onToggle={(event) => setProfileOpen(event.currentTarget.open)}
              className="group rounded-2xl border border-slate-200 bg-slate-50/70 shadow-sm dark:border-slate-800 dark:bg-slate-900/50"
            >
              <summary className="flex min-h-11 cursor-pointer list-none flex-wrap items-center justify-between gap-2 rounded-2xl p-3 sm:px-5 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500">
                <span className="flex items-center gap-2.5">
                  <span className="flex h-7 w-7 shrink-0 items-center justify-center rounded-lg bg-emerald-100 text-emerald-700 dark:bg-emerald-950/80 dark:text-emerald-300">
                    <IdCard size={16} aria-hidden="true" />
                  </span>
                  <span>
                    <span className="block text-sm font-bold text-slate-900 dark:text-slate-100">Datos del cliente</span>
                    <span className="block text-[11px] text-slate-500 dark:text-slate-400">DNI y CUIT, domicilios, datos laborales, garante y vivienda actual</span>
                  </span>
                </span>
                <span className="flex items-center gap-2">
                  <span className="whitespace-nowrap rounded-full border border-slate-200 bg-white px-2.5 py-0.5 text-[10px] font-semibold text-slate-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-400">Opcional</span>
                  <ChevronDown size={16} className="shrink-0 text-slate-500 transition-transform group-open:rotate-180" aria-hidden="true" />
                </span>
              </summary>
              {profileOpen && (
                <div className="border-t border-slate-200 p-3 sm:p-5 dark:border-slate-800">
                  <LeadExtendedProfileSection
                    idPrefix="lead-form-client"
                    value={profileValue}
                    onChange={setProfileDraft}
                    errors={profileErrors}
                    disabled={isSubmitting}
                    createdAt={isEditing ? activeLead?.createdAt : undefined}
                    lockDocumentNumber={/\d/.test(mapApiProfile(activeLead?.profile).personal.documentNumber)}
                  />
                </div>
              )}
            </details>
          </CardContent>

          <CardFooter className="flex flex-col-reverse gap-3 border-t border-slate-200 bg-slate-50 px-6 py-4 sm:flex-row sm:items-center sm:justify-between dark:border-slate-800 dark:bg-slate-900/60">
            <Button
              type="button"
              variant="outline"
              onClick={() => {
                if (hasDraft && typeof window !== "undefined" && typeof window.confirm === "function" && !window.confirm("Tenés datos sin guardar en el borrador. ¿Querés salir y descartarlos?")) return;
                if (draftStorageKey && typeof sessionStorage !== "undefined") {
                  try { sessionStorage.removeItem(draftStorageKey); } catch { /* ignore */ }
                }
                router.push(isEditing && (activeLead?.id || leadId) ? `/admin/leads/${activeLead?.id || leadId}` : "/admin/leads");
              }}
              className="h-10 px-4 text-xs font-semibold border-slate-300 text-slate-700 hover:bg-muted dark:border-slate-700 dark:text-slate-300 dark:hover:bg-slate-800"
            >
              Cancelar
            </Button>

            <div className="flex w-full min-w-0 flex-col-reverse gap-2.5 sm:w-auto sm:flex-row sm:flex-wrap">
              {!isEditing && (
                <Button
                  type="button"
                  variant="ghost"
                  onClick={() => { if (hasDraft) setResetPending(true); }}
                  disabled={isSubmitting || !hasDraft}
                  className="h-10 px-4 text-xs font-semibold text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200"
                >
                  Limpiar formulario
                </Button>
              )}

              <Button
                type="submit"
                disabled={isSubmitting}
                className="h-10 bg-blue-600 px-6 text-xs font-bold text-white hover:bg-blue-700 shadow-sm disabled:opacity-50"
              >
                {isSubmitting ? "Guardando..." : isEditing ? "Revisar cambios" : "Revisar lead"}
              </Button>
            </div>
          </CardFooter>
        </form>
      </Card>
      <Dialog open={Boolean(review)} onOpenChange={open => !open && !isSubmitting && setReview(null)}>
        <DialogContent showCloseButton={false} className="mi-day leads-workspace lead-review sm:max-w-2xl">
          <DialogTitle>{isEditing ? "Confirmar cambios del lead" : "Confirmar nuevo lead"}</DialogTitle>
          <DialogDescription>Revisá los datos antes de guardarlos. Podés volver al formulario sin perderlos.</DialogDescription>
          {review && <dl className="lead-review-data">
            {Object.entries({
              Nombre: review.name,
              Teléfono: review.phone || "Sin informar",
              Correo: review.email || "Sin informar",
              Origen: review.origin,
              Etapa: STAGE_LABELS[review.stage]?.label || review.stage,
              ...(needsDiscardReason ? { "Motivo del descarte": discardReasonText(discardReason) } : {}),
              Asesor: isAdvisor ? (isEditing ? activeLead?.agentName : user?.name) || "Asesor actual" : advisorList.find(advisor => advisor.id === review.agentId)?.name || (review.agentId === activeLead?.agentId ? activeLead?.agentName : undefined) || "Sin asignar",
              ...(!isEditing ? { Prioridad: ({ NORMAL: "Normal", LOW: "Baja", HIGH: "Alta", URGENT: "Urgente" })[review.priority || "NORMAL"],
              Presupuesto: review.budget ? `${review.currency || "USD"} ${Number(review.budget).toLocaleString("es-AR")}` : "Sin informar" } : {}),
              Interés: CATEGORIES.find(category => category.id === selectedCategory)?.title || "Sin categoría",
              Proyecto: allProjects.find(project => project.id === (selectedAsset?.projectId || selectedProjectId))?.name || "Sin informar",
              Activo: selectedAsset ? `${selectedAsset.title} · Unidad ${selectedAsset.unitNumber || "sin informar"} · ${selectedAsset.currency} ${selectedAsset.price.toLocaleString("es-AR")}` : "Sin activo nuevo seleccionado",
              Notas: review.notes || "Sin notas",
              "Datos del cliente": profileDraft ? (profileHasData(profileDraft) ? "Se guardan los datos cargados" : "Se vacían") : (isEditing && profileHasData(profileValue) ? "Sin cambios" : "Sin cargar"),
            }).map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}
          </dl>}
          <DialogFooter>
            <Button variant="outline" disabled={isSubmitting} onClick={() => setReview(null)}>Volver a editar</Button>
            <Button disabled={isSubmitting || !review} onClick={async () => {
              if (!review || savingReview.current) return;
              savingReview.current = true;
              try { await onSubmit(review); } finally { savingReview.current = false; }
            }}>{isSubmitting ? "Guardando…" : "Confirmar y guardar"}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
      <Dialog open={resetPending} onOpenChange={setResetPending}>
        <DialogContent showCloseButton={false} className="mi-day leads-workspace lead-review sm:max-w-lg">
          <DialogTitle>¿Limpiar el formulario?</DialogTitle>
          <DialogDescription>Se borrarán los datos ingresados en este formulario. No se elimina ningún cliente guardado.</DialogDescription>
          <DialogFooter>
            <Button type="button" variant="outline" onClick={() => setResetPending(false)}>Seguir completando</Button>
            <Button type="button" variant="destructive" onClick={() => { handleReset(); setResetPending(false); }}>Sí, limpiar formulario</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
