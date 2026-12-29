/* eslint-disable @next/next/no-img-element */
"use client";

import { useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { Clapperboard, Eye, Globe, Image as ImageIcon, Pencil, Search } from "lucide-react";
import { Button } from "@/components/ui/button";
import { apiFetch } from "@/lib/everprop-api";
import { webStatus, webStatusLabels, type WebStatus } from "@/lib/landing-editor";
import { composeStatusLabel, type ProjectOption } from "@/lib/project-landing";

// EVP-341: lista densa del Módulo web. Una fila por proyecto; editar y vista previa abren la página del proyecto.

export const categoryLabels = { LAND_DEVELOPMENT: "Loteo", HUASI: "Huasi", COMMERCIAL: "Comercial" } as const;
type Category = keyof typeof categoryLabels;

const statusTone: Record<WebStatus, string> = {
  published: "bg-emerald-50 text-emerald-800 border-emerald-200",
  draft: "bg-amber-50 text-amber-900 border-amber-200",
  hidden: "bg-slate-100 text-slate-700 border-slate-200",
  unconfigured: "bg-white text-slate-600 border-dashed border-slate-300",
};

const selectClass = "min-h-10 rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-900 focus:outline-2 focus:outline-blue-600";

export function filterProjects(projects: ProjectOption[], query: string, category: Category | "ALL", status: WebStatus | "ALL") {
  const q = query.toLowerCase().trim();
  return projects.filter((project) => (category === "ALL" || project.category === category)
    && (status === "ALL" || webStatus(project) === status)
    && (!q || [project.name, project.slug, project.slogan, project.location?.city].some((value) => value?.toLowerCase().includes(q))));
}

export default function WebProjectList() {
  const [projects, setProjects] = useState<ProjectOption[] | null>(null);
  const [error, setError] = useState("");
  const [attempt, setAttempt] = useState(0);
  const [query, setQuery] = useState("");
  const [category, setCategory] = useState<Category | "ALL">("ALL");
  const [status, setStatus] = useState<WebStatus | "ALL">("ALL");

  useEffect(() => {
    const controller = new AbortController();
    apiFetch<{ data: ProjectOption[] }>("/api/v1/admin/web/projects", { signal: controller.signal })
      .then(({ data }) => setProjects([...data].sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0) || a.name.localeCompare(b.name, "es"))))
      .catch((reason) => { if (!controller.signal.aborted) setError(reason instanceof Error ? reason.message : "No se pudo cargar el catálogo."); });
    return () => controller.abort();
  }, [attempt]);

  const visible = useMemo(() => filterProjects(projects ?? [], query, category, status), [projects, query, category, status]);
  const counts = useMemo(() => (projects ?? []).reduce<Partial<Record<WebStatus, number>>>((acc, project) => {
    const key = webStatus(project); acc[key] = (acc[key] ?? 0) + 1; return acc;
  }, {}), [projects]);

  return <div className="mx-auto max-w-7xl space-y-5">
    <header className="flex flex-wrap items-end justify-between gap-3 border-b border-slate-200 pb-4">
      <div className="flex flex-col gap-1">
        <h1 className="flex items-center gap-2 text-2xl font-bold tracking-tight text-slate-900"><Globe className="h-6 w-6 text-blue-700" aria-hidden="true" /> Módulo web</h1>
        <p className="text-sm text-slate-600">Proyectos que se muestran en la web. Los cambios se guardan como borrador hasta publicarlos.</p>
      </div>
      <Link href="/admin/web/promociones" className="inline-flex min-h-11 items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 text-sm font-medium text-slate-900 hover:bg-slate-100"><Clapperboard className="h-4 w-4" aria-hidden="true" /> Promociones</Link>
    </header>

    <div className="flex flex-wrap items-end gap-3" role="search">
      <label className="relative min-w-60 flex-1">
        <span className="sr-only">Buscar proyecto</span>
        <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" aria-hidden="true" />
        <input type="search" value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Buscar por nombre, URL, eslogan o ciudad"
          className="min-h-10 w-full rounded-lg border border-slate-300 bg-white pl-9 pr-3 text-sm text-slate-900 placeholder:text-slate-400 focus:outline-2 focus:outline-blue-600" />
      </label>
      <label className="text-sm text-slate-700">Categoría{" "}
        <select className={selectClass} value={category} onChange={(event) => setCategory(event.target.value as Category | "ALL")}>
          <option value="ALL">Todas</option>
          {Object.entries(categoryLabels).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </select>
      </label>
      <label className="text-sm text-slate-700">Estado web{" "}
        <select className={selectClass} value={status} onChange={(event) => setStatus(event.target.value as WebStatus | "ALL")}>
          <option value="ALL">Todos</option>
          {Object.entries(webStatusLabels).map(([key, label]) => <option key={key} value={key}>{label} ({counts[key as WebStatus] ?? 0})</option>)}
        </select>
      </label>
      <p className="ml-auto text-sm text-slate-500" aria-live="polite">{visible.length} de {projects?.length ?? 0}</p>
    </div>

    {error && <div role="alert" className="flex flex-wrap items-center gap-3 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-800">
      {error}
      <Button type="button" variant="outline" size="sm" onClick={() => { setError(""); setProjects(null); setAttempt((n) => n + 1); }}>Reintentar</Button>
    </div>}
    {!projects && !error && <p role="status" className="py-12 text-center text-slate-500">Cargando proyectos…</p>}
    {projects && projects.length === 0 && <p className="py-12 text-center text-slate-500">No hay proyectos disponibles para tu cuenta.</p>}
    {projects && projects.length > 0 && visible.length === 0 && <p className="py-12 text-center text-slate-500">Ningún proyecto coincide con la búsqueda o los filtros.</p>}

    {visible.length > 0 && <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
      <table className="w-full min-w-[44rem] text-left text-sm">
        <thead className="border-b border-slate-200 bg-slate-50 text-xs font-medium uppercase tracking-wide text-slate-500">
          <tr>
            <th scope="col" className="px-3 py-2">Proyecto</th>
            <th scope="col" className="px-3 py-2">Categoría</th>
            <th scope="col" className="px-3 py-2">Estado comercial</th>
            <th scope="col" className="px-3 py-2">Estado web</th>
            <th scope="col" className="px-3 py-2 text-right"><span className="sr-only">Acciones</span></th>
          </tr>
        </thead>
        <tbody className="divide-y divide-slate-100">
          {visible.map((project) => {
            const web = webStatus(project);
            const commercial = composeStatusLabel(project.commercial_status, project.status_detail) ?? project.status_label;
            return <tr key={project.public_id} className="hover:bg-slate-50">
              <td className="px-3 py-2">
                <div className="flex items-center gap-3">
                  <div className="h-10 w-14 shrink-0 overflow-hidden rounded-md bg-slate-100">
                    {project.cover?.url
                      ? <img src={project.cover.url} alt="" className="h-full w-full object-cover" loading="lazy" />
                      : <ImageIcon className="m-auto h-full w-4 text-slate-300" aria-hidden="true" />}
                  </div>
                  <div className="min-w-0">
                    <Link href={`/admin/web/${project.public_id}`} className="font-medium text-slate-900 hover:underline">{project.name}</Link>
                    <p className="truncate text-xs text-slate-500">{project.slug ? `/proyectos/${project.slug}` : "Sin URL"}</p>
                  </div>
                </div>
              </td>
              <td className="px-3 py-2 text-slate-700">{project.category ? categoryLabels[project.category] : "—"}</td>
              <td className="px-3 py-2 text-slate-700">{commercial ?? <span className="text-slate-400">Sin estado</span>}</td>
              <td className="px-3 py-2"><span className={`inline-flex whitespace-nowrap rounded-full border px-2 py-0.5 text-xs font-medium ${statusTone[web]}`}>{webStatusLabels[web]}</span></td>
              <td className="px-3 py-2">
                <div className="flex justify-end gap-1">
                  <Link href={`/admin/web/${project.public_id}?vista=previa`} aria-label={`Vista previa de ${project.name}`}
                    className="inline-flex min-h-9 items-center gap-1 rounded-lg px-2.5 text-sm text-slate-700 hover:bg-slate-100"><Eye className="h-4 w-4" aria-hidden="true" /> Vista previa</Link>
                  <Link href={`/admin/web/${project.public_id}`} aria-label={`Editar ${project.name}`}
                    className="inline-flex min-h-9 items-center gap-1 rounded-lg border border-slate-300 px-2.5 text-sm font-medium text-slate-900 hover:bg-slate-100"><Pencil className="h-4 w-4" aria-hidden="true" /> {project.can_edit ? "Editar" : "Ver"}</Link>
                </div>
              </td>
            </tr>;
          })}
        </tbody>
      </table>
    </div>}
  </div>;
}
