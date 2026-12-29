"use client";

import { useMemo, useState, type FormEvent } from "react";
import { Building2, Layers3, Save, SlidersHorizontal, X } from "lucide-react";

import {
  type LeadInterest,
  type LeadInterestCategory,
  type Project,
  type Property,
  inferLeadInterestCategory,
} from "@/data/admin-sample";
import { Button } from "@/components/ui/button";
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogTitle,
} from "@/components/ui/dialog";
import { isMockDataMode } from "@/lib/data-mode";
import { Textarea } from "@/components/ui/textarea";

const CATEGORY_OPTIONS: { value: LeadInterestCategory; label: string }[] = [
  { value: "loteo", label: "Loteo" },
  { value: "edificio", label: "Edificio" },
  { value: "comercial", label: "Comercial (cochera/locales)" },
];

type LeadInterestEditorProps = {
  interest?: LeadInterest;
  projects: Project[];
  properties: Property[];
  companyId: string;
  onClose: () => void;
  onSave: (interest: LeadInterest) => void | Promise<unknown>;
};

type DraftInterest = {
  category?: LeadInterestCategory | "";
  projectId?: string;
  propertyId?: string;
  unitId?: string;
  preferences?: string;
  notes?: string;
};

export function LeadInterestEditor({
  interest,
  projects,
  properties,
  companyId,
  onClose,
  onSave,
}: LeadInterestEditorProps) {
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const isEditing = Boolean(interest);
  const [draft, setDraft] = useState<DraftInterest>(() => ({
    category: interest?.category ?? "",
    projectId: interest?.projectId ?? "",
    propertyId: interest?.propertyId ?? "",
    unitId: interest?.unitId ?? "",
    preferences: interest?.preferences ?? "",
    notes: interest?.notes ?? "",
  }));

  const availableProjects = useMemo(() => {
    if (!draft.category) return projects;
    return projects.filter((project) => {
      const projectMatchesType =
        (draft.category === "loteo" && project.type === "land_development") ||
        (draft.category === "edificio" && project.type === "building") ||
        (draft.category === "comercial" && project.type === "commercial");
      const hasMatchingProperty = properties.some(
        (p) => p.projectId === project.id && inferLeadInterestCategory(p) === draft.category
      );
      return projectMatchesType || hasMatchingProperty || project.id === draft.projectId;
    });
  }, [draft.category, draft.projectId, projects, properties]);

  const unitOptions = useMemo(() => {
    const eligibleProps = properties.filter(
      (p) => (!p.status || p.status === "available" || p.id === interest?.propertyId || p.id === interest?.unitId)
    );
    let list = draft.projectId
      ? eligibleProps.filter((p) => p.projectId === draft.projectId)
      : eligibleProps.filter((p) => !p.projectId);
    if (draft.category) {
      list = list.filter((p) => inferLeadInterestCategory(p) === draft.category);
    }
    return list;
  }, [draft.projectId, draft.category, properties, interest?.propertyId, interest?.unitId]);

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (saving) return;
    const now = new Date().toISOString();

    const targetId = draft.unitId || draft.propertyId;
    const resolvedProjectId = draft.projectId || (targetId ? properties.find((p) => p.id === targetId)?.projectId : undefined) || undefined;
    setError("");
    if (!isMockDataMode && !resolvedProjectId && !targetId) {
      setError("Seleccioná un proyecto para guardar el interés.");
      return;
    }
    const targetProp = targetId ? properties.find((p) => p.id === targetId) : undefined;
    const targetProject = resolvedProjectId ? projects.find((p) => p.id === resolvedProjectId) : undefined;

    const resolvedCategory = draft.category || (targetProp ? inferLeadInterestCategory(targetProp) : undefined);
    const resolvedPropertyId = targetId || undefined;
    const resolvedUnitId = draft.unitId || (targetProp && targetProp.unitNumber ? targetProp.id : undefined);

    setSaving(true);
    try { await onSave({
      id: interest?.id ?? crypto.randomUUID(),
      companyId,
      category: resolvedCategory,
      projectId: resolvedProjectId,
      projectName: targetProject?.name,
      propertyId: resolvedPropertyId,
      unitId: resolvedUnitId,
      propertyTitle: targetProp?.title || (resolvedUnitId && targetProp?.unitNumber ? `Unidad ${targetProp.unitNumber}` : targetProject?.name),
      unitNumber: targetProp?.unitNumber,
      sectorName: targetProp?.sectorName,
      price: targetProp?.price,
      currency: targetProp?.currency || undefined,
      preferences: draft.preferences?.trim() || undefined,
      notes: draft.notes?.trim() || undefined,
      createdAt: interest?.createdAt ?? now,
      updatedAt: now,
    }); } catch { setError("No se pudo guardar el interés. Revisá la conexión e intentá nuevamente."); } finally { setSaving(false); }
  }

  return (
    <Dialog open onOpenChange={(open) => !open && !saving && onClose()}>
      <DialogContent 
        showCloseButton={false} 
        className="admin-workspace w-full sm:max-w-4xl max-h-[calc(100dvh-2rem)] overflow-hidden p-0 rounded-2xl border border-slate-200 bg-white shadow-2xl flex flex-col"
      >
        <form id="lead-interest-form" onSubmit={handleSubmit} className="flex min-h-0 w-full flex-col">
          {/* Header Compacto */}
          <header className="shrink-0 border-b border-slate-100 bg-white px-3 sm:px-6 py-4 flex items-center justify-between gap-4">
            <div className="flex items-center gap-3 min-w-0">
              <span className="hidden sm:flex size-10 shrink-0 items-center justify-center rounded-xl bg-blue-600 text-white shadow-xs">
                <Layers3 className="size-5" aria-hidden="true" />
              </span>
              <div className="min-w-0">
                <DialogTitle className="text-lg font-bold text-slate-950 whitespace-normal">
                  {isEditing ? "Editar interés" : "Agregar interés"}
                </DialogTitle>
                <DialogDescription className="text-xs text-slate-500 whitespace-normal">
                  Vinculá un proyecto y, opcionalmente, una unidad al cliente.
                </DialogDescription>
              </div>
            </div>
            <Button 
              type="button" 
              variant="ghost" 
              size="icon" 
              onClick={onClose}
              disabled={saving}
              className="h-9 w-9 text-slate-400 hover:text-slate-700 hover:bg-muted rounded-lg"
              aria-label="Cerrar modal"
            >
              <X className="size-5" aria-hidden="true" />
            </Button>
          </header>

          <div className="min-h-0 flex-1 overflow-y-auto overscroll-contain px-3 sm:px-6 py-4">
            <div className="grid gap-6 md:grid-cols-2">
              {/* Sección 1: Activo */}
              <section className="space-y-4 rounded-xl border border-slate-200 bg-slate-50/50 p-3 sm:p-4" aria-labelledby="interest-asset-title">
                <div className="flex items-center gap-2 border-b border-slate-200/80 pb-3">
                  <Building2 className="size-4 text-blue-700" aria-hidden="true" />
                  <h2 id="interest-asset-title" className="text-sm font-bold text-slate-950">Activo de interés</h2>
                </div>

                <label className="block text-xs font-bold text-slate-700">
                  Proyecto / Desarrollo <span className="text-rose-500">*</span>
                  <select
                    value={draft.projectId}
                    onChange={(event) => {
                      const newProjId = event.target.value;
                      setDraft((current) => {
                        const curProp = properties.find((p) => p.id === current.propertyId);
                        const keepProp = curProp && (!newProjId || curProp.projectId === newProjId);
                        return {
                          ...current,
                          projectId: newProjId,
                          propertyId: keepProp ? current.propertyId : "",
                          unitId: keepProp ? current.unitId : "",
                        };
                      });
                    }}
                    className="mt-1.5 h-10 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm text-slate-900 outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                  >
                    <option value="">Seleccionar proyecto</option>
                    {availableProjects.map((project) => (
                      <option key={project.id} value={project.id}>{project.name}</option>
                    ))}
                  </select>
                </label>

                <label className="block text-xs font-bold text-slate-700">
                  Unidad / Lote específico (opcional)
                  <select
                    value={draft.unitId || draft.propertyId}
                    onChange={(event) => {
                      const uId = event.target.value;
                      const uProp = properties.find((p) => p.id === uId);
                      setDraft((current) => ({
                        ...current,
                        unitId: uId,
                        propertyId: uId,
                        projectId: uProp?.projectId || current.projectId,
                        category: uProp ? inferLeadInterestCategory(uProp) : current.category,
                      }));
                    }}
                    className="mt-1.5 h-10 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm text-slate-900 outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                  >
                    <option value="">Sin unidad específica (interés en el proyecto)</option>
                    {unitOptions.map((unit) => (
                      <option key={unit.id} value={unit.id}>
                        {unit.unitNumber ? `Lote / Unidad ${unit.unitNumber}${unit.sectorName ? ` · ${unit.sectorName}` : ""}` : unit.title}
                      </option>
                    ))}
                  </select>
                </label>

                <label className="block text-xs font-bold text-slate-700">
                  Categoría (opcional)
                  <select
                    value={draft.category}
                    onChange={(event) => {
                      const nextCat = event.target.value as LeadInterestCategory | "";
                      setDraft((current) => {
                        const curProp = properties.find((p) => p.id === current.propertyId);
                        const keepProp = curProp && (!nextCat || inferLeadInterestCategory(curProp) === nextCat);
                        const curUnit = properties.find((p) => p.id === current.unitId);
                        const keepUnit = curUnit && (!nextCat || inferLeadInterestCategory(curUnit) === nextCat);
                        return {
                          ...current,
                          category: nextCat,
                          propertyId: keepProp ? current.propertyId : "",
                          unitId: keepUnit ? current.unitId : "",
                        };
                      });
                    }}
                    className="mt-1.5 h-10 w-full rounded-xl border border-slate-300 bg-white px-3 text-sm text-slate-900 outline-none focus:border-blue-500 focus:ring-2 focus:ring-blue-100"
                  >
                    <option value="">Sin categoría</option>
                    {CATEGORY_OPTIONS.map((option) => (
                      <option key={option.value} value={option.value}>{option.label}</option>
                    ))}
                  </select>
                </label>
              </section>

              {/* Sección 2: Preferencias y Notas */}
              <section className="space-y-4 rounded-xl border border-slate-200 bg-slate-50/50 p-3 sm:p-4" aria-labelledby="interest-notes-title">
                <div className="flex items-center gap-2 border-b border-slate-200/80 pb-3">
                  <SlidersHorizontal className="size-4 text-blue-700" aria-hidden="true" />
                  <h2 id="interest-notes-title" className="text-sm font-bold text-slate-950">Preferencias y notas</h2>
                </div>

                <label className="block text-xs font-bold text-slate-700">
                  Preferencias del cliente
                  <Textarea
                    value={draft.preferences}
                    onChange={(event) => setDraft((current) => ({ ...current, preferences: event.target.value }))}
                    rows={3}
                    placeholder="Ubicación, superficie, presupuesto o características buscadas..."
                    className="mt-1.5 min-h-24 border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 rounded-xl"
                  />
                </label>

                <label className="block text-xs font-bold text-slate-700">
                  Notas internas del interés
                  <Textarea
                    value={draft.notes}
                    onChange={(event) => setDraft((current) => ({ ...current, notes: event.target.value }))}
                    rows={3}
                    placeholder="Conversaciones, acuerdos u observaciones de este interés..."
                    className="mt-1.5 min-h-24 border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 placeholder:text-slate-400 focus:border-blue-500 rounded-xl"
                  />
                </label>

                <div className="rounded-xl border border-slate-200 bg-white p-3 text-xs text-slate-500">
                  El proyecto es obligatorio. La unidad, preferencias y notas son opcionales.
                </div>
              </section>
            </div>
          </div>

          {/* Footer Compacto */}
          {error && <p role="alert" className="px-4 pb-3 text-sm text-red-600 dark:text-red-300">{error}</p>}
          <footer className="shrink-0 border-t border-border bg-card px-4 py-3.5 flex flex-col-reverse sm:flex-row justify-end gap-2.5">
            <Button type="button" variant="outline" disabled={saving} onClick={onClose} className="h-10 px-4 text-xs font-semibold rounded-xl border-slate-300 hover:bg-muted">
              Cancelar
            </Button>
            <Button type="submit" disabled={saving} className="h-10 gap-1.5 bg-blue-600 px-5 text-xs font-bold text-white hover:bg-blue-700 rounded-xl shadow-sm">
              <Save className="size-4" aria-hidden="true" />
              {isEditing ? "Guardar cambios" : "Agregar interés"}
            </Button>
          </footer>
        </form>
      </DialogContent>
    </Dialog>
  );
}
