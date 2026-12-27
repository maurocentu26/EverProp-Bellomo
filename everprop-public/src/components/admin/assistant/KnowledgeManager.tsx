"use client";

import { useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { Archive, ArrowLeft, BookOpenCheck, CheckCircle2, FileText, Gauge, Pencil, Plus, RefreshCw } from "lucide-react";
import { toast } from "sonner";
import { useCurrentSession } from "@/hooks/use-current-session";
import { Dialog, DialogContent, DialogDescription, DialogTitle } from "@/components/ui/dialog";
import { isMockDataMode } from "@/lib/data-mode";
import { knowledgeSample } from "@/data/knowledge-sample";
import { approveKnowledge, assignKnowledgeProject, createKnowledge, listKnowledge, listKnowledgeProjects, revokeKnowledge, setProjectFinancing, type KnowledgeDocument, type KnowledgeProject } from "@/lib/assistant-api";

const WRITERS = ["TENANT_ADMIN", "SALES_MANAGER", "SUPER_ADMIN"];
type DocumentView = KnowledgeDocument & { body?: string; topic?: string; kind?: string };
type Pending = { action: "approve" | "revoke"; doc: DocumentView } | { action: "scope"; doc: DocumentView; scope: string } | { action: "create" };
const emptyForm = { title: "", body: "", audience: "PUBLIC" as "PUBLIC" | "INTERNAL", validUntil: "", projectId: "" };
/** EVP-261: a document's scope in one select: no project, general financing terms (every allowed project), or one project. */
const GENERAL_FINANCING = "general-financing";
const scopeOf = (doc: DocumentView) => doc.project?.id ?? (doc.financing_general ? GENERAL_FINANCING : "");
const scopeInput = (scope: string) => ({ project_id: scope && scope !== GENERAL_FINANCING ? scope : null, financing_general: scope === GENERAL_FINANCING });
const dateLabel = (value: string) => new Date(value).toLocaleDateString("es-AR", { timeZone: "America/Argentina/Buenos_Aires" });
const isExpired = (doc: DocumentView) => Boolean(doc.valid_until && new Date(doc.valid_until) < new Date());
const isLive = (doc: DocumentView) => doc.status === "APPROVED" && !isExpired(doc);
const statusLabel = (doc: DocumentView) => doc.status === "REVOKED" ? "Archivado · el asistente no lo usa" : doc.status === "DRAFT" ? "Borrador · pendiente de publicar" : isExpired(doc) ? "Vencido · el asistente no lo usa" : "Publicado · el asistente lo usa";
const statusTone = (doc: DocumentView) => doc.status === "REVOKED" ? "knowledge-tone-gray" : doc.status === "DRAFT" ? "knowledge-tone-sun" : isExpired(doc) ? "knowledge-tone-rose" : "knowledge-tone-mint";

function DocumentDetails({ doc }: { doc: DocumentView }) {
  const StatusIcon = doc.status === "REVOKED" ? Archive : doc.status === "DRAFT" ? Pencil : CheckCircle2;
  return <>
    <p className={`knowledge-status ${statusTone(doc)}`}><StatusIcon size={18} aria-hidden />{statusLabel(doc)}</p>
    <dl className="knowledge-meta">
      <div><dt>Tipo</dt><dd>{doc.kind ?? "Sin informar"}</dd></div>
      <div><dt>Proyecto</dt><dd>{doc.project?.name ?? (doc.financing_general ? "Condiciones generales de financiación" : doc.topic ?? "General (todos los proyectos)")}</dd></div>
      <div><dt>Versión</dt><dd>{doc.version}</dd></div>
      <div><dt>Actualizado</dt><dd>{dateLabel(doc.updated_at)}</dd></div>
      <div><dt>Quién puede consultarlo</dt><dd>{doc.audience === "PUBLIC" ? "Público" : "Solo el equipo"}</dd></div>
      <div><dt>Vigente hasta</dt><dd>{doc.valid_until ? dateLabel(doc.valid_until) : "Sin fecha de vencimiento"}</dd></div>
      {doc.approved_at && <div><dt>Publicado</dt><dd>{dateLabel(doc.approved_at)}</dd></div>}
    </dl>
    <details className="knowledge-content"><summary>Ver contenido</summary><p>{doc.body ?? "El contenido de este documento no está disponible para consultar desde el panel."}</p></details>
  </>;
}

export function KnowledgeManager() {
  const { user, isAdvisor } = useCurrentSession();
  // Demo admins carry no API role; in mock mode they still need to try every write flow.
  const canWrite = WRITERS.includes(user?.apiRole ?? "") || (isMockDataMode && !user?.apiRole && user?.role === "ADMIN");
  const [docs, setDocs] = useState<DocumentView[]>([]);
  const [error, setError] = useState("");
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [editing, setEditing] = useState(false);
  const [form, setForm] = useState(emptyForm);
  const [pending, setPending] = useState<Pending | null>(null);
  const [projects, setProjects] = useState<KnowledgeProject[]>([]);

  const refresh = useCallback(async () => {
    setLoading(true);
    try {
      setDocs(isMockDataMode ? knowledgeSample.map(doc => ({ ...doc })) : (await listKnowledge()).data);
      // Admins and managers only: the list is outside an advisor's inventory scope (403 for them).
      setProjects(isMockDataMode || !canWrite ? [] : (await listKnowledgeProjects()).data);
      setError("");
    } catch {
      setError("No pudimos cargar los documentos. Volvé a intentarlo.");
    } finally { setLoading(false); }
  }, [canWrite]);
  useEffect(() => { void refresh(); }, [refresh]);

  async function confirm() {
    if (!canWrite || !pending || busy) return;
    setBusy(true);
    try {
      if (isMockDataMode) {
        if (pending.action === "create") {
          setDocs(current => [...current, { id: `mock-${Date.now()}`, title: form.title.trim(), body: form.body.trim(), audience: form.audience, status: "DRAFT", version: 1, updated_at: new Date().toISOString(), approved_at: null, valid_until: form.validUntil ? new Date(`${form.validUntil}T23:59:59`).toISOString() : null, kind: "Texto" }]);
        } else {
          setDocs(current => current.map(doc => doc.id === pending.doc.id ? { ...doc, status: pending.action === "approve" ? "APPROVED" : "REVOKED", approved_at: pending.action === "approve" ? new Date().toISOString() : doc.approved_at } : doc));
        }
      } else {
        if (pending.action === "create") await createKnowledge({ title: form.title.trim(), body: form.body.trim(), audience: form.audience, valid_until: form.validUntil ? new Date(`${form.validUntil}T23:59:59`).toISOString() : undefined, ...scopeInput(form.projectId) });
        else if (pending.action === "scope") await assignKnowledgeProject(pending.doc.id, scopeInput(pending.scope));
        else await (pending.action === "approve" ? approveKnowledge(pending.doc.id) : revokeKnowledge(pending.doc.id));
        await refresh();
      }
      toast.success(pending.action === "create" ? "Borrador guardado. Revisalo antes de publicarlo." : pending.action === "approve" ? "Documento publicado." : pending.action === "scope" ? "Proyecto actualizado. El documento volvió a borrador: publicalo de nuevo." : "Documento archivado.");
      if (pending.action === "create") { setForm(emptyForm); setEditing(false); }
      setPending(null);
    } catch { toast.error("No pudimos guardar el cambio. Revisá los datos y volvé a intentarlo."); }
    finally { setBusy(false); }
  }

  /** EVP-261: a document's scope decides whether its financing terms may reach a visitor; a published one goes back to draft. */
  async function changeProject(doc: DocumentView, scope: string) {
    if (!canWrite || busy || isMockDataMode) return;
    if (doc.status === "APPROVED") return setPending({ action: "scope", doc, scope });
    setBusy(true);
    try { await assignKnowledgeProject(doc.id, scopeInput(scope)); await refresh(); toast.success("Proyecto del documento actualizado."); }
    catch { toast.error("No pudimos cambiar el proyecto. Volvé a intentarlo."); }
    finally { setBusy(false); }
  }

  async function toggleFinancing(project: KnowledgeProject) {
    if (!canWrite || busy || isMockDataMode) return;
    setBusy(true);
    try {
      await setProjectFinancing(project.id, !project.financing_allowed);
      await refresh();
      toast.success(project.financing_allowed ? `El asistente ya no informa la financiación de ${project.name}.` : `El asistente informa la financiación de ${project.name} desde sus documentos publicados.`);
    } catch { toast.error("No pudimos guardar el cambio. Volvé a intentarlo."); }
    finally { setBusy(false); }
  }

  const live = docs.filter(isLive).length;
  const drafts = docs.filter(doc => doc.status === "DRAFT").length;
  const scopeOptions = <><option value="">General (sin financiación)</option><option value={GENERAL_FINANCING}>Condiciones generales de financiación</option>{projects.map(project => <option key={project.id} value={project.id}>{project.name}</option>)}</>;
  return <section className="knowledge-view mx-auto flex w-full max-w-7xl flex-col gap-6 pb-6">
    {!isAdvisor && <Link href="/admin" className="knowledge-back"><ArrowLeft size={20} aria-hidden />Atrás</Link>}
    <header><div><h1>Conocimiento IA</h1><p>Lo que el asistente puede consultar para responder</p></div>
      <div className="knowledge-actions">
        {user?.apiRole === "SUPER_ADMIN" && <Link href="/admin/conocimiento/uso" className="knowledge-button"><Gauge size={20} aria-hidden />Uso de la IA</Link>}
        <button type="button" disabled={loading || busy} onClick={() => void refresh()}><RefreshCw size={20} aria-hidden />Actualizar</button>
        {canWrite && <button type="button" className="inventory-cta knowledge-primary" onClick={() => setEditing(true)}><Plus size={20} aria-hidden />Agregar documento</button>}
      </div>
    </header>
    <div className="knowledge-layout">
      <div className="knowledge-main">
        {canWrite && editing && <form className="knowledge-card knowledge-form" onSubmit={event => { event.preventDefault(); if (form.title.trim() && form.body.trim()) setPending({ action: "create" }); }}>
          <h2>Nuevo documento</h2>
          <p className="knowledge-muted">Escribí la respuesta tal como querés que la use el asistente. Queda como borrador hasta que la publiques.</p>
          <label>Título<input required maxLength={200} value={form.title} onChange={event => setForm({ ...form, title: event.target.value })} placeholder="Ej.: ¿Aceptan auto como parte de pago?" /></label>
          <label>Contenido<textarea required maxLength={60000} rows={8} value={form.body} onChange={event => setForm({ ...form, body: event.target.value })} placeholder="La respuesta completa, con las condiciones." /></label>
          <div className="knowledge-form-row">
            <label>Quién puede consultarlo<select value={form.audience} onChange={event => setForm({ ...form, audience: event.target.value as "PUBLIC" | "INTERNAL" })}><option value="PUBLIC">Público</option><option value="INTERNAL">Solo el equipo</option></select></label>
            <label>Vigente hasta (opcional)<input type="date" value={form.validUntil} onChange={event => setForm({ ...form, validUntil: event.target.value })} /></label>
            <label>Proyecto<select value={form.projectId} onChange={event => setForm({ ...form, projectId: event.target.value })}>{scopeOptions}</select></label>
          </div>
          <div className="knowledge-actions"><button type="submit" disabled={busy} className="inventory-cta knowledge-primary">Guardar borrador</button><button type="button" onClick={() => setEditing(false)}>Cerrar formulario</button></div>
        </form>}
        {loading ? <p role="status">Cargando documentos…</p> : error ? <div role="alert" className="knowledge-card"><p>{error}</p><button type="button" onClick={() => void refresh()}>Reintentar</button></div> : <>
          <h2>{docs.length.toLocaleString("es-AR")} {docs.length === 1 ? "documento" : "documentos"}</h2>
          {docs.length === 0 ? <div className="knowledge-card"><BookOpenCheck size={32} aria-hidden /><h3>Todavía no hay documentos</h3><p>{canWrite ? "Agregá las respuestas y condiciones que el asistente puede consultar." : "Cuando el equipo agregue documentos, vas a poder consultarlos acá."}</p></div> : <ul className="knowledge-grid">{docs.map(doc => <li key={doc.id} className="knowledge-card knowledge-row">
            <div className="knowledge-row-head">
              <span className={`knowledge-icon ${statusTone(doc)}`} aria-hidden><FileText size={22} /></span>
              <div className="knowledge-row-title"><h3>{doc.title}</h3><p className="knowledge-muted">{[doc.kind, doc.topic, `actualizado ${dateLabel(doc.updated_at)}`].filter(Boolean).join(" · ")}</p></div>
              {canWrite && doc.status !== "REVOKED" && <div className="knowledge-actions knowledge-row-actions">
                {doc.status === "DRAFT" && <button type="button" disabled={busy} className="inventory-cta knowledge-primary" onClick={() => setPending({ action: "approve", doc })}>Publicar</button>}
                <button type="button" disabled={busy} onClick={() => setPending({ action: "revoke", doc })}>Archivar</button>
                {projects.length > 0 && <label className="sr-only" htmlFor={`project-${doc.id}`}>Proyecto de {doc.title}</label>}
                {projects.length > 0 && <select id={`project-${doc.id}`} disabled={busy} value={scopeOf(doc)} onChange={event => void changeProject(doc, event.target.value)}>
                  {/* A deleted project is out of the list: without its own option the select would show "General". */}
                  {doc.project && !projects.some(project => project.id === doc.project?.id) && <option value={doc.project.id} disabled>{doc.project.name}</option>}
                  {scopeOptions}
                </select>}
              </div>}
            </div>
            <DocumentDetails doc={doc} />
          </li>)}</ul>}
        </>}
      </div>
      <aside className="knowledge-side" aria-label="Resumen del conocimiento">
        <div className="knowledge-focus"><p>El asistente usa hoy</p><strong>{live}</strong><p>{live === 1 ? "documento publicado" : "documentos publicados"}{drafts ? ` · ${drafts === 1 ? "1 borrador espera" : `${drafts} borradores esperan`} que lo publiques` : ""}</p>
          {canWrite && <button type="button" className="knowledge-focus-action" onClick={() => setEditing(true)}><Plus size={20} aria-hidden />Agregar una respuesta</button>}</div>
        {projects.length > 0 && <div className="knowledge-card knowledge-note"><h3>Financiación por proyecto</h3>
          <p>Con la opción activa, el asistente informa las condiciones de financiación de ese proyecto tal como figuran en sus documentos publicados y en los marcados como condiciones generales de financiación. Nunca el precio ni la disponibilidad de una unidad.</p>
          <ul>{projects.map(project => <li key={project.id}><label><input type="checkbox" checked={project.financing_allowed} disabled={!canWrite || busy} onChange={() => void toggleFinancing(project)} /> {project.name}</label></li>)}</ul></div>}
        <div className="knowledge-card knowledge-note"><h3>Precios y disponibilidad</h3><p>Siempre salen del inventario en vivo, nunca de estos documentos. Si un documento tiene precios viejos, archivalo.</p></div>
        <div className="knowledge-card knowledge-note"><h3>Cómo se usa</h3><p>Los borradores, archivados y vencidos no se usan para responder. Al publicar, el asistente lo empieza a usar de inmediato.</p></div>
      </aside>
    </div>
    {canWrite && <Dialog open={Boolean(pending)} onOpenChange={open => { if (!open && !busy) setPending(null); }}>
      <DialogContent showCloseButton={false} className="knowledge-view knowledge-dialog admin-workspace sm:max-w-2xl">
        <DialogTitle>{pending?.action === "create" ? "¿Guardar este borrador?" : pending?.action === "approve" ? "¿Publicar este documento?" : pending?.action === "scope" ? "¿Cambiar el proyecto de este documento?" : "¿Archivar este documento?"}</DialogTitle>
        <DialogDescription className="knowledge-description">{pending?.action === "create" ? "El asistente no lo usará hasta que lo publiques." : pending?.action === "approve" ? "El asistente podrá consultarlo mientras esté vigente. Revisá los datos antes de continuar." : pending?.action === "scope" ? "Vuelve a borrador: el asistente deja de usarlo hasta que lo publiques de nuevo." : "El asistente dejará de usarlo de inmediato. El documento seguirá visible en el panel."}</DialogDescription>
        {pending?.action === "create" ? <><h3>{form.title}</h3><p className="knowledge-body">{form.body}</p><p>{form.audience === "PUBLIC" ? "Público" : "Solo el equipo"} · {form.validUntil ? `Vigente hasta ${dateLabel(`${form.validUntil}T23:59:59`)}` : "Sin fecha de vencimiento"}</p></> : pending && <><h3>{pending.doc.title}</h3><DocumentDetails doc={pending.doc} /></>}
        <div className="knowledge-actions"><button type="button" disabled={busy} onClick={() => setPending(null)}>Cancelar</button><button type="button" className="inventory-cta knowledge-primary" disabled={busy} onClick={() => void confirm()}>{busy ? "Guardando…" : "Confirmar"}</button></div>
      </DialogContent>
    </Dialog>}
  </section>;
}
