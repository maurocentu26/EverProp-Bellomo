"use client";

import { useEffect, useState } from "react";
import Link from "next/link";
import { ArrowDown, ArrowLeft, ArrowUp, Clapperboard, Pause, Play, Trash2, Upload } from "lucide-react";
import { Button } from "@/components/ui/button";
import { apiFetch } from "@/lib/everprop-api";
import { loadPromotions, MAX_PROMOTIONS, movePromotion, savePromotions, uploadPromotion, type Promotion, type PromotionInput } from "@/lib/landing-promotions";
import type { ProjectOption } from "@/lib/project-landing";

// EVP-360: hasta tres videos o placas para el emergente de la web. Cada acción se guarda al momento; no hay borrador.

const fieldClass = "min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 focus:outline-2 focus:outline-blue-600 disabled:bg-slate-100";
const mediaClass = "aspect-[9/16] max-h-[26rem] w-full bg-slate-950 object-contain";
const message = (reason: unknown, fallback: string) => reason instanceof Error ? reason.message : fallback;

export default function WebPromotions() {
  const [promotions, setPromotions] = useState<Promotion[] | null>(null);
  const [projects, setProjects] = useState<ProjectOption[]>([]);
  const [projectId, setProjectId] = useState("");
  const [file, setFile] = useState<File | null>(null);
  const [inputKey, setInputKey] = useState(0);
  const [busy, setBusy] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    Promise.all([
      loadPromotions(controller.signal),
      apiFetch<{ data: ProjectOption[] }>("/api/v1/admin/web/projects", { signal: controller.signal }),
    ]).then(([list, { data }]) => {
      setPromotions(list);
      setProjects(data.filter((project) => project.can_publish && project.is_visible).sort((a, b) => a.name.localeCompare(b.name, "es")));
    }).catch((reason) => { if (!controller.signal.aborted) setError(message(reason, "No se pudieron cargar las promociones.")); });
    return () => controller.abort();
  }, [attempt]);

  const list = promotions ?? [];
  const full = list.length >= MAX_PROMOTIONS;

  async function run(label: string, success: string, work: () => Promise<PromotionInput[]>) {
    if (busy) return false;
    setBusy(label); setError(""); setNotice("");
    try {
      setPromotions(await savePromotions(await work()));
      setNotice(success);
      return true;
    } catch (reason) {
      setError(message(reason, "No se pudo guardar el cambio."));
      return false;
    } finally { setBusy(""); }
  }

  const save = (next: PromotionInput[], success: string) => run("Guardando…", success, async () => next);

  async function add() {
    if (!file || !projectId || full) return;
    const added = await run("Subiendo el archivo. Puede demorar unos minutos: no cierres esta página.", "Promoción publicada en la web.",
      async () => [...list, { project_public_id: projectId, media_url: await uploadPromotion(projectId, file), is_active: true }]);
    if (added) { setFile(null); setProjectId(""); setInputKey((n) => n + 1); }
  }

  return <div className="mx-auto max-w-7xl space-y-5">
    <header className="flex flex-col gap-1 border-b border-slate-200 pb-4">
      <Link href="/admin/web" className="inline-flex min-h-9 items-center gap-1 self-start text-sm text-slate-600 hover:text-slate-900">
        <ArrowLeft className="h-4 w-4" aria-hidden="true" /> Módulo web
      </Link>
      <h1 className="flex items-center gap-2 text-2xl font-bold tracking-tight text-slate-900"><Clapperboard className="h-6 w-6 text-blue-700" aria-hidden="true" /> Promociones</h1>
      <p className="text-sm text-slate-600">Videos y placas que aparecen al entrar a la web, en formato vertical. Hasta {MAX_PROMOTIONS} en total, cada uno con un botón que lleva a su proyecto.</p>
    </header>

    {error && <div role="alert" className="flex flex-wrap items-center gap-3 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800">
      {error}
      {!promotions && <Button type="button" variant="outline" size="sm" onClick={() => { setError(""); setAttempt((n) => n + 1); }}>Reintentar</Button>}
    </div>}
    <p role="status" className={busy || notice ? "rounded-xl border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900" : "sr-only"}>{busy || notice}</p>
    {!promotions && !error && <p className="py-12 text-center text-slate-500">Cargando promociones…</p>}

    {promotions && <div className="grid items-start gap-5 lg:grid-cols-[20rem_1fr]">
      <form className="space-y-3 rounded-xl border border-slate-200 bg-white p-4" onSubmit={(event) => { event.preventDefault(); void add(); }}>
        <h2 className="text-base font-bold text-slate-900">Agregar promoción</h2>
        {full
          ? <p className="text-sm text-slate-600">Ya hay {MAX_PROMOTIONS} promociones. Quitá una para agregar otra.</p>
          : <>
            <label className="flex flex-col gap-1 text-sm font-medium text-slate-900">Proyecto
              <select required className={fieldClass} value={projectId} disabled={!!busy} onChange={(event) => setProjectId(event.target.value)}>
                <option value="">Elegí un proyecto</option>
                {projects.map((project) => <option key={project.public_id} value={project.public_id}>{project.name}</option>)}
              </select>
            </label>
            {projects.length === 0 && <p className="text-sm text-slate-600">No hay proyectos publicados en la web que puedas elegir.</p>}
            <label className="flex flex-col gap-1 text-sm font-medium text-slate-900">Video o placa
              <input key={inputKey} required type="file" accept="video/mp4,image/jpeg,image/png,image/webp" disabled={!!busy} className={`${fieldClass} py-2`}
                onChange={(event) => setFile(event.target.files?.[0] ?? null)} />
            </label>
            <p className="text-sm text-slate-600">Formato vertical, ideal 1080 × 1920 (9:16). Video MP4 de hasta 100 MB, o placa JPEG, PNG o WebP de hasta 15 MB. Con otra medida también funciona: se ve completo, con bandas en los bordes.</p>
            <Button type="submit" size="lg" className="w-full" disabled={!!busy || !file || !projectId}><Upload aria-hidden="true" /> Subir y publicar</Button>
          </>}
      </form>

      <section aria-labelledby="promociones-cargadas" className="space-y-3">
        <h2 id="promociones-cargadas" className="text-base font-bold text-slate-900">Promociones cargadas ({list.length} de {MAX_PROMOTIONS})</h2>
        {list.length === 0 && <p className="rounded-xl border border-dashed border-slate-300 py-12 text-center text-sm text-slate-500">Todavía no hay promociones. Mientras no haya ninguna, la web no muestra el emergente.</p>}
        <ol className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {list.map((item, index) => <li key={item.media_url} className="overflow-hidden rounded-xl border border-slate-200 bg-white">
            {item.media_type === "image"
              ? <img src={item.media_url} alt={`Placa de ${item.project_name}`} loading="lazy" className={mediaClass} />
              : <video src={item.media_url} controls playsInline preload="metadata" aria-label={`Video de ${item.project_name}`} className={mediaClass} />}
            <div className="space-y-2 p-3">
              <div>
                <h3 className="font-medium text-slate-900">{item.project_name}</h3>
                <p className="text-sm text-slate-600">{!item.is_active ? "Pausada: no se muestra en la web." : item.project_visible ? "Se muestra en la web." : "No se muestra: el proyecto está oculto."}</p>
              </div>
              <div className="flex flex-wrap gap-1">
                <Button type="button" variant="outline" disabled={!!busy} aria-label={`${item.is_active ? "Pausar" : "Publicar"} la promoción de ${item.project_name}`}
                  onClick={() => void save(list.map((other, i) => i === index ? { ...other, is_active: !other.is_active } : other), item.is_active ? "Promoción pausada." : "Promoción publicada en la web.")}>
                  {item.is_active ? <><Pause aria-hidden="true" /> Pausar</> : <><Play aria-hidden="true" /> Publicar</>}
                </Button>
                <Button type="button" variant="outline" size="icon-lg" disabled={!!busy || index === 0} aria-label={`Mostrar antes la promoción de ${item.project_name}`}
                  onClick={() => void save(movePromotion(list, index, index - 1), "Orden guardado.")}><ArrowUp aria-hidden="true" /></Button>
                <Button type="button" variant="outline" size="icon-lg" disabled={!!busy || index === list.length - 1} aria-label={`Mostrar después la promoción de ${item.project_name}`}
                  onClick={() => void save(movePromotion(list, index, index + 1), "Orden guardado.")}><ArrowDown aria-hidden="true" /></Button>
                <Button type="button" variant="destructive" disabled={!!busy} aria-label={`Quitar la promoción de ${item.project_name}`}
                  onClick={() => { if (window.confirm(`¿Quitar la promoción de ${item.project_name}? Deja de mostrarse en la web.`)) void save(list.filter((_, i) => i !== index), "Promoción quitada."); }}><Trash2 aria-hidden="true" /> Quitar</Button>
              </div>
            </div>
          </li>)}
        </ol>
      </section>
    </div>}
  </div>;
}
