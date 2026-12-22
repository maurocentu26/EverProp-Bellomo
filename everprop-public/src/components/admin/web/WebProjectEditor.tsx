"use client";

import { useCallback, useEffect, useRef, useState, type ReactNode } from "react";
import Link from "next/link";
import { ArrowLeft, Eye, EyeOff, History, RotateCcw, Save, Send } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from "@/components/ui/sheet";
import { LandingCardPreview } from "@/components/admin/LandingV11Fields";
import { LandingPreviewPane } from "@/components/admin/LandingPreviewPane";
import {
  DocumentsSection, FeaturesSection, IdentitySection, inputClass, LocationSection, MediaSection, PublicationSection, StatusSection, type SectionProps,
} from "@/components/admin/web/WebEditorSections";
import { apiFetch, EverpropApiError } from "@/lib/everprop-api";
import {
  discardDraft, editableProject, landingPayload, listVersions, loadLandingEditor, publish, restoreVersion, saveDraft, uploadLandingAsset,
  type LandingAsset, type LandingEditorData, type LandingMeta, type LandingProject, type LandingVersion, type ProjectOption,
} from "@/lib/project-landing";
import {
  editorSections, errorCountBySection, fieldSection, focusField, OPEN_SECTION_EVENT, webStatus, webStatusLabels, type EditorSectionId,
} from "@/lib/landing-editor";

/** Lo que recibe la ranura de vista previa (EVP-340 monta ahí LandingPreviewPane). */
export type PreviewSlotContext = {
  projectId: string;
  /** Aumenta después de cada guardado, publicación, descarte o restauración: la vista previa debe recargarse. */
  refreshKey: number;
  /** Ruta del campo enfocado en el formulario, para resaltarlo en la vista previa. */
  selectedPath?: string;
  /** Abre la sección del campo y lo enfoca. Usar como `onSelect` del puente. */
  focusField: (path: string) => boolean;
};

type Props = {
  projectId: string;
  previewSlot?: ReactNode | ((context: PreviewSlotContext) => ReactNode);
  initialPreview?: boolean;
};

type PendingUpload = { projectId: string; url: string; mime_type: string; title: string; upload_token: string };
type Action = "draft" | "publish" | "discard" | "restore";

const timeFormat = new Intl.DateTimeFormat("es-AR", { dateStyle: "short", timeStyle: "short" });

function missingRequirements(project: LandingProject) {
  const land = project.category === "LAND_DEVELOPMENT" && project.commercial_status !== "FUTURE";
  return [
    !project.name?.trim() && { path: "name", label: "Nombre público" },
    !project.slug?.trim() && { path: "slug", label: "URL del proyecto" },
    !project.summary?.trim() && { path: "summary", label: "Bajada" },
    !project.category && { path: "category", label: "Categoría" },
    !project.location.city?.trim() && { path: "location.city", label: "Ciudad" },
    !project.location.province?.trim() && { path: "location.province", label: "Provincia" },
    !project.commercial_status && { path: "commercial_status", label: "Estado comercial" },
    land && !project.lot_size?.from_m2 && { path: "lot_size", label: "Medidas del loteo" },
    land && !project.services?.length && { path: "services", label: "Servicios del loteo" },
    project.is_featured && !project.cover && { path: "cover", label: "Portada para destacar en el inicio" },
  ].filter((item): item is { path: string; label: string } => !!item);
}

export default function WebProjectEditor({ projectId, previewSlot, initialPreview = false }: Props) {
  const [option, setOption] = useState<ProjectOption | null>(null);
  const [published, setPublished] = useState<LandingProject | null>(null);
  const [project, setProject] = useState<LandingProject | null>(null);
  const [assets, setAssets] = useState<LandingAsset[]>([]);
  const [meta, setMeta] = useState<LandingMeta | null>(null);
  const [legacy, setLegacy] = useState(false);
  const [loadError, setLoadError] = useState("");
  const [attempt, setAttempt] = useState(0);
  const [dirty, setDirty] = useState(false);
  const [action, setAction] = useState<Action | null>(null);
  const [error, setError] = useState("");
  const [errors, setErrors] = useState<Record<string, string[]>>({});
  const [notice, setNotice] = useState("");
  const [active, setActive] = useState<EditorSectionId>("identity");
  const [previewOpen, setPreviewOpen] = useState(true);
  const [refreshKey, setRefreshKey] = useState(0);
  // La vista previa pide su token con la URL guardada (borrador o publicada), no con la que se está tipeando.
  const [savedSlug, setSavedSlug] = useState("");
  const [selectedPath, setSelectedPath] = useState<string>();
  const [historyOpen, setHistoryOpen] = useState(false);
  const [versions, setVersions] = useState<{ legacy: boolean; items: LandingVersion[] } | null>(null);
  const [uploading, setUploading] = useState(false);
  const [pendingUpload, setPendingUpload] = useState<PendingUpload | null>(null);
  const rootRef = useRef<HTMLDivElement>(null);
  const previewRef = useRef<HTMLElement>(null);
  const errorRef = useRef<HTMLDivElement>(null);

  const apply = useCallback((result: LandingEditorData) => {
    setPublished(result.data);
    const editable = editableProject(result);
    setProject(editable);
    setSavedSlug(editable?.slug ?? "");
    setAssets(result.assets);
    setMeta(result.meta ?? null);
    setLegacy(!result.meta);
    setDirty(false);
  }, []);

  useEffect(() => {
    const controller = new AbortController();
    Promise.all([
      apiFetch<{ data: ProjectOption[] }>("/api/v1/admin/web/projects", { signal: controller.signal }),
      loadLandingEditor(projectId, controller.signal),
    ]).then(([list, result]) => {
      setOption(list.data.find((item) => item.public_id === projectId) ?? null);
      apply(result);
    }).catch((reason) => {
      if (!controller.signal.aborted) setLoadError(reason instanceof Error ? reason.message : "No se pudo cargar el proyecto.");
    });
    return () => controller.abort();
  }, [projectId, attempt, apply]);

  // focusField despacha este evento cuando el campo está en una sección cerrada.
  useEffect(() => {
    const root = rootRef.current;
    if (!root) return;
    const open = (event: Event) => {
      const section = (event as CustomEvent<string>).detail;
      if (editorSections.some((item) => item.id === section)) setActive(section as EditorSectionId);
    };
    root.addEventListener(OPEN_SECTION_EVENT, open);
    return () => root.removeEventListener(OPEN_SECTION_EVENT, open);
  }, [project === null]); // eslint-disable-line react-hooks/exhaustive-deps -- se registra cuando aparece el formulario

  useEffect(() => {
    if (initialPreview && project) previewRef.current?.scrollIntoView({ block: "start" });
  }, [initialPreview, project === null]); // eslint-disable-line react-hooks/exhaustive-deps -- solo al cargar

  const busy = dirty || uploading || !!pendingUpload || !!action;
  useEffect(() => {
    if (!busy) return;
    const warn = (event: BeforeUnloadEvent) => event.preventDefault();
    window.addEventListener("beforeunload", warn);
    return () => window.removeEventListener("beforeunload", warn);
  }, [busy]);

  const focus = useCallback((path: string) => focusField(path, rootRef.current ?? document), []);

  if (loadError) {
    return <div role="alert" className="mx-auto max-w-3xl space-y-3 rounded-xl border border-red-200 bg-red-50 p-4 text-red-800">
      <p>{loadError}</p>
      <div className="flex gap-2">
        <Button type="button" variant="outline" onClick={() => { setLoadError(""); setAttempt((n) => n + 1); }}>Reintentar</Button>
        <Link href="/admin/web" className="inline-flex min-h-9 items-center px-2 text-sm underline">Volver al Módulo web</Link>
      </div>
    </div>;
  }
  if (!project || !published) return <p role="status" className="py-16 text-center text-slate-500">Cargando proyecto…</p>;

  const canEdit = !!option?.can_edit;
  const canPublish = !!option?.can_publish;
  const editable = canEdit && !action && !uploading;
  const missing = missingRequirements(project);
  const errorCounts = errorCountBySection(errors);
  const missingCounts = missing.reduce<Partial<Record<EditorSectionId, number>>>((counts, item) => {
    const section = fieldSection(item.path);
    if (section) counts[section] = (counts[section] ?? 0) + 1;
    return counts;
  }, {});
  const blockedByMissing = project.is_visible && missing.length > 0;
  const hasServerDraft = !!meta?.has_draft;
  const status = dirty ? "Cambios sin guardar"
    : hasServerDraft ? `Borrador guardado${meta?.draft_updated_at ? ` el ${timeFormat.format(new Date(meta.draft_updated_at))}` : ""} · sin publicar`
    : `${webStatusLabels[webStatus(published)]}${meta?.published_version ? ` · versión ${meta.published_version}` : ""}`;

  function change(patch: Partial<LandingProject>) {
    setProject((value) => value ? { ...value, ...patch } : value);
    setDirty(true); setNotice("");
  }

  async function run(kind: Action, task: () => Promise<string | void>) {
    setAction(kind); setError(""); setErrors({}); setNotice("");
    try {
      const message = await task();
      if (message) setNotice(message);
      setRefreshKey((n) => n + 1);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "No se pudo completar la acción.");
      if (reason instanceof EverpropApiError && reason.errors) {
        setErrors(reason.errors);
        const first = editorSections.find((section) => errorCountBySection(reason.errors!)[section.id]);
        if (first) setActive(first.id);
      }
      requestAnimationFrame(() => errorRef.current?.focus());
    } finally { setAction(null); }
  }

  const reload = async () => apply(await loadLandingEditor(projectId));
  const liveNotice = "Se verá en la web al recargarla, dentro de 60 segundos si la integración está activa.";

  const saveDraftAction = () => run("draft", async () => {
    const result = await saveDraft(projectId, landingPayload(project));
    if (result.legacy && result.data) { apply({ data: result.data, assets }); return `Cambios guardados en la web. ${liveNotice}`; }
    // El servidor normaliza (por ejemplo status_label); se edita lo que guardó.
    const saved = editableProject({ data: published, draft: result.draft });
    setProject(saved);
    setSavedSlug(saved?.slug ?? "");
    setMeta(result.meta); setDirty(false);
    return "Borrador guardado. La web publicada no cambia hasta que publiques.";
  });

  // Con la API anterior el botón no se muestra: "Guardar cambios" ya publica.
  const publishAction = () => run("publish", async () => {
    if (dirty) await saveDraft(projectId, landingPayload(project));
    await publish(projectId, landingPayload(project));
    await reload();
    return `Publicado. ${liveNotice}`;
  });

  const discardAction = () => {
    const question = hasServerDraft ? "¿Descartar el borrador? El proyecto vuelve a lo publicado." : "¿Descartar los cambios sin guardar?";
    if (!window.confirm(question)) return;
    void run("discard", async () => {
      if (hasServerDraft) await discardDraft(projectId);
      await reload();
      return hasServerDraft ? "Borrador descartado." : "Cambios descartados.";
    });
  };

  async function openHistory() {
    setHistoryOpen(true); setVersions(null);
    try {
      const result = await listVersions(projectId);
      setVersions({ legacy: result.legacy, items: result.versions });
    } catch (reason) {
      setVersions({ legacy: false, items: [] });
      setError(reason instanceof Error ? reason.message : "No se pudo cargar el historial.");
    }
  }

  const restoreAction = (version: number) => {
    if (dirty && !window.confirm("Hay cambios sin guardar. ¿Reemplazarlos con esta versión?")) return;
    setHistoryOpen(false);
    void run("restore", async () => {
      await restoreVersion(projectId, version);
      await reload();
      return `Versión ${version} copiada al borrador. Revisala y publicá para aplicarla.`;
    });
  };

  async function confirmUpload(pending: PendingUpload) {
    const { projectId: target, ...payload } = pending;
    const { data } = await apiFetch<{ data: LandingAsset }>(`/api/v1/admin/projects/${target}/landing/media/confirm`, { method: "POST", body: JSON.stringify(payload), signal: AbortSignal.timeout(60_000) });
    setAssets((current) => [...current.filter((asset) => asset.url !== data.url), data]);
    setPendingUpload(null);
    setNotice("Archivo cargado. Elegilo como imagen o documento y guardá el borrador.");
  }

  async function upload(file?: File) {
    if (!file || !editable || pendingUpload) return;
    setUploading(true); setError(""); setNotice("");
    try {
      const pending = await uploadLandingAsset(projectId, file);
      setPendingUpload(pending);
      await confirmUpload(pending);
    } catch (reason) {
      setError(reason instanceof Error ? reason.message : "No se pudo cargar el archivo.");
    } finally { setUploading(false); }
  }

  async function retryConfirmation() {
    if (!pendingUpload || uploading) return;
    setUploading(true); setError("");
    try { await confirmUpload(pendingUpload); }
    catch (reason) { setError(reason instanceof Error ? reason.message : "No se pudo confirmar el archivo."); }
    finally { setUploading(false); }
  }

  const uploader = <div className="space-y-2 rounded-xl border border-dashed border-slate-300 bg-slate-50 p-3">
    <label className="block text-sm font-medium text-slate-900">Cargar imagen o PDF
      <input type="file" accept="image/jpeg,image/png,image/webp,image/avif,application/pdf" disabled={!editable || !!pendingUpload} className={inputClass}
        onChange={(event) => { const file = event.target.files?.[0]; event.target.value = ""; void upload(file); }} />
    </label>
    <p className="text-sm text-slate-600">Hasta 15 MB. Solo material aprobado para ser público · {assets.length} archivos disponibles.</p>
    {uploading && <p role="status" className="text-sm">Cargando y verificando el archivo…</p>}
    {pendingUpload && !uploading && <div className="flex flex-wrap items-center gap-2 text-sm">
      <span role="status">El archivo se subió, pero falta confirmar su registro.</span>
      <Button type="button" variant="outline" size="sm" onClick={() => void retryConfirmation()}>Reintentar confirmación</Button>
      <Button type="button" variant="outline" size="sm" onClick={() => { setPendingUpload(null); setNotice("Registro descartado."); }}>Descartar</Button>
    </div>}
  </div>;

  const sectionProps: SectionProps = { project, change, errors, assets, canPublish };
  const sections: Record<EditorSectionId, ReactNode> = {
    identity: <IdentitySection {...sectionProps} />,
    status: <StatusSection {...sectionProps} />,
    location: <LocationSection {...sectionProps} />,
    media: <MediaSection {...sectionProps} uploader={uploader} />,
    features: <FeaturesSection {...sectionProps} />,
    documents: <DocumentsSection {...sectionProps} />,
    publication: <PublicationSection {...sectionProps} missing={missing} onGoTo={focus} />,
  };
  const preview = typeof previewSlot === "function"
    ? previewSlot({ projectId, refreshKey, selectedPath, focusField: focus })
    // EVP-340: la landing real en modo borrador; sin URL (slug) o con una API sin borradores, la tarjeta de siempre.
    : previewSlot ?? (savedSlug && !legacy
      ? <LandingPreviewPane key={savedSlug} projectId={projectId} refreshKey={refreshKey} selectedPath={selectedPath} onSelect={focus} />
      : <LandingCardPreview project={project} />);

  return <div ref={rootRef} className="mx-auto max-w-[96rem] space-y-4">
    <header className="flex flex-wrap items-end justify-between gap-3">
      <div className="min-w-0">
        <Link href="/admin/web" className="inline-flex min-h-9 items-center gap-1 text-sm text-slate-600 hover:text-slate-900"
          onClick={(event) => { if (dirty && !window.confirm("Hay cambios sin guardar. ¿Salir igual?")) event.preventDefault(); }}>
          <ArrowLeft className="h-4 w-4" aria-hidden="true" /> Módulo web
        </Link>
        <h1 className="truncate text-2xl font-bold tracking-tight text-slate-900">{project.name || "Proyecto sin nombre"}</h1>
      </div>
    </header>

    <div className="sticky top-0 z-20 -mx-2 flex flex-wrap items-center justify-between gap-3 border-y border-slate-200 bg-white/95 px-2 py-2 backdrop-blur" role="region" aria-label="Acciones del proyecto">
      <p className="text-sm text-slate-700" role="status" aria-live="polite">
        <span className={`mr-2 inline-block h-2 w-2 rounded-full ${dirty || hasServerDraft ? "bg-amber-500" : published.is_visible ? "bg-emerald-600" : "bg-slate-400"}`} aria-hidden="true" />
        {status}
      </p>
      <div className="flex flex-wrap items-center gap-2">
        <Button type="button" variant="ghost" size="sm" onClick={() => void openHistory()} disabled={!!action}><History aria-hidden="true" /> Historial</Button>
        <Button type="button" variant="ghost" size="sm" onClick={discardAction} disabled={!editable || (!dirty && !hasServerDraft)}><RotateCcw aria-hidden="true" /> Descartar</Button>
        <Button type="button" variant="outline" size="sm" aria-pressed={previewOpen}
          onClick={() => { setPreviewOpen((open) => !open); if (!previewOpen) requestAnimationFrame(() => previewRef.current?.scrollIntoView({ block: "start", behavior: "smooth" })); }}>
          {previewOpen ? <EyeOff aria-hidden="true" /> : <Eye aria-hidden="true" />} Vista previa
        </Button>
        <Button type="button" variant={canPublish && !legacy ? "outline" : "default"} size="sm" onClick={saveDraftAction} disabled={!editable || !dirty || !!pendingUpload}>
          <Save aria-hidden="true" /> {action === "draft" ? "Guardando…" : legacy ? "Guardar cambios" : "Guardar borrador"}
        </Button>
        {canPublish && !legacy && <Button type="button" size="sm" onClick={publishAction} disabled={!editable || !!pendingUpload || blockedByMissing || (!dirty && !hasServerDraft)}
          title={blockedByMissing ? "Completá los requisitos de Publicación" : undefined}>
          <Send aria-hidden="true" /> {action === "publish" ? "Publicando…" : "Publicar"}
        </Button>}
      </div>
    </div>

    {legacy && <p className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700">Esta API todavía no guarda borradores: guardar aplica los cambios directo en la web.</p>}
    {!canEdit && <p className="rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm text-slate-700">Tu cuenta puede consultar esta presentación, pero no editarla.</p>}
    {error && <div ref={errorRef} tabIndex={-1} role="alert" className="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800">
      <p className="font-medium">{error}</p>
      {Object.keys(errors).length > 1 && <p className="mt-1">Revisá las secciones marcadas en rojo.</p>}
    </div>}
    {notice && <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{notice}</p>}

    <div className={`grid gap-6 ${previewOpen ? "lg:grid-cols-[minmax(0,1fr)_minmax(22rem,42%)]" : ""}`}>
      <div className="grid min-w-0 gap-4 md:grid-cols-[12rem_minmax(0,1fr)]">
        <nav aria-label="Secciones del proyecto" className="md:sticky md:top-16 md:self-start">
          <ul className="flex gap-1 overflow-x-auto pb-1 md:flex-col md:overflow-visible md:pb-0">
            {editorSections.map((section) => {
              const errorCount = errorCounts[section.id] ?? 0;
              const pending = missingCounts[section.id] ?? 0;
              return <li key={section.id} className="shrink-0">
                <button type="button" aria-current={active === section.id ? "true" : undefined} onClick={() => setActive(section.id)}
                  className={`flex min-h-10 w-full items-center justify-between gap-2 rounded-lg px-3 text-left text-sm transition ${active === section.id ? "bg-slate-900 font-medium text-white" : "text-slate-700 hover:bg-slate-100"}`}>
                  {section.label}
                  {errorCount > 0
                    ? <span className="rounded-full bg-red-600 px-1.5 text-xs font-semibold text-white" aria-label={`${errorCount} con error`}>{errorCount}</span>
                    : pending > 0 && <span className="h-2 w-2 rounded-full bg-amber-500" aria-label={`${pending} pendiente${pending === 1 ? "" : "s"} para publicar`} />}
                </button>
              </li>;
            })}
          </ul>
        </nav>

        <form className="min-w-0 [&_[data-highlight=true]]:rounded-lg [&_[data-highlight=true]]:outline-2 [&_[data-highlight=true]]:outline-offset-4 [&_[data-highlight=true]]:outline-blue-600"
          onSubmit={(event) => { event.preventDefault(); if (editable && dirty) saveDraftAction(); }}
          onFocus={(event) => setSelectedPath((event.target as HTMLElement).closest("[data-field]")?.getAttribute("data-field") ?? undefined)}>
          <fieldset disabled={!editable} className="min-w-0">
            {editorSections.map((section) => (
              <section key={section.id} data-section={section.id} hidden={active !== section.id} aria-labelledby={`section-${section.id}`}
                className="space-y-5 rounded-xl border border-slate-200 bg-white p-4 sm:p-5">
                <h2 id={`section-${section.id}`} className="text-lg font-semibold text-slate-900">{section.label}</h2>
                {sections[section.id]}
              </section>
            ))}
          </fieldset>
        </form>
      </div>

      {previewOpen && <aside ref={previewRef} aria-label="Vista previa" className="min-w-0 lg:sticky lg:top-16 lg:max-h-[calc(100vh-5rem)] lg:self-start lg:overflow-auto">
        {preview}
      </aside>}
    </div>

    <Sheet open={historyOpen} onOpenChange={setHistoryOpen}>
      <SheetContent side="right">
        <SheetHeader>
          <SheetTitle>Historial de publicaciones</SheetTitle>
          <SheetDescription>Restaurar copia la versión al borrador; no cambia la web hasta publicar.</SheetDescription>
        </SheetHeader>
        <div className="space-y-2 overflow-auto px-4 pb-4">
          {!versions && <p role="status" className="text-sm text-slate-500">Cargando…</p>}
          {versions?.legacy && <p className="text-sm text-slate-600">El historial estará disponible cuando la API guarde versiones.</p>}
          {versions && !versions.legacy && versions.items.length === 0 && <p className="text-sm text-slate-600">Todavía no hay publicaciones registradas.</p>}
          {versions?.items.map((version) => <div key={version.version_no} className="flex items-center justify-between gap-3 rounded-lg border border-slate-200 p-3">
            <div className="text-sm">
              <p className="font-medium text-slate-900">Versión {version.version_no}{version.version_no === meta?.published_version ? " · publicada" : ""}</p>
              <p className="text-slate-600">{timeFormat.format(new Date(version.published_at))}{version.published_by?.name ? ` · ${version.published_by.name}` : ""}</p>
            </div>
            <Button type="button" variant="outline" size="sm" disabled={!canEdit || !!action} onClick={() => restoreAction(version.version_no)}>Restaurar</Button>
          </div>)}
        </div>
      </SheetContent>
    </Sheet>
  </div>;
}
