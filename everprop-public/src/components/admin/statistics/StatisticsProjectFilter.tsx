"use client";

import { useState } from "react";
import { ChevronDown, X } from "lucide-react";
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover";
import { MAX_STATISTICS_PROJECTS, type StatisticsProjectSelection } from "@/lib/commercial-statistics-api";

type Project = { id: string; name: string };
type Props = {
  options: Project[];
  selection: StatisticsProjectSelection;
  onChange: (selection: StatisticsProjectSelection) => void;
};

function projectName(options: Project[], id: string) {
  return options.find(project => project.id === id)?.name ?? "Proyecto seleccionado";
}

export function statisticsProjectLabel(selection: StatisticsProjectSelection, options: Project[], listAll = false) {
  const { projectIds, withoutProject } = selection;
  const names = projectIds.length > 2 && !listAll
    ? [`${projectIds.length} proyectos`]
    : projectIds.map(id => projectName(options, id));
  if (withoutProject) names.push("Sin proyecto");
  return names.length ? names.join(", ") : "Todos los proyectos";
}

export function StatisticsProjectFilter({ options, selection, onChange }: Props) {
  const [search, setSearch] = useState("");
  const { projectIds, withoutProject } = selection;
  const total = projectIds.length + Number(withoutProject);
  const summary = total === 0 ? "Todos" : total === 1 ? "1 seleccionado" : `${total} seleccionados`;
  const atLimit = projectIds.length >= MAX_STATISTICS_PROJECTS;
  const normalized = (text: string) => text.normalize("NFD").replace(/[\u0300-\u036F]/g, "").toLocaleLowerCase("es-AR");
  const query = normalized(search.trim());
  const matches = options.filter(project => normalized(project.name).includes(query));

  return <div className="stats-advisor">
    <span>Proyectos</span>
    <Popover onOpenChange={open => { if (!open) setSearch(""); }}>
      <PopoverTrigger type="button" aria-label={`Filtrar por proyectos, ${summary}`} className="flex min-h-11 flex-1 items-center justify-between gap-2 rounded-full bg-muted px-3.5 font-semibold focus-visible:outline-2 focus-visible:outline-ring">
        <span>{summary}</span><ChevronDown aria-hidden="true" className="size-4" />
      </PopoverTrigger>
      <PopoverContent align="start" className="w-72 p-3" aria-label="Filtro por proyectos">
        <fieldset>
          <legend className="mb-2 font-semibold">Elegir proyectos</legend>
          <button
            type="button"
            aria-pressed={total === 0}
            className="min-h-11 w-full rounded-md px-2 text-left font-medium hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring aria-pressed:bg-muted"
            onClick={() => onChange({ projectIds: [], withoutProject: false })}
          >Todos los proyectos</button>
          <label className="flex min-h-11 cursor-pointer items-center gap-3 rounded-md px-2 hover:bg-muted">
            <input type="checkbox" className="size-5 shrink-0 accent-primary" checked={withoutProject} onChange={e => onChange({ projectIds, withoutProject: e.target.checked })} />
            Sin proyecto
          </label>
          <label className="mt-2 grid gap-1 text-sm font-medium">
            Buscar proyecto
            <input
              type="search"
              value={search}
              onChange={e => setSearch(e.target.value)}
              className="min-h-11 min-w-0 rounded-md border border-border px-2 text-base focus-visible:outline-2 focus-visible:outline-ring"
            />
          </label>
          {atLimit && <p className="mt-2 text-sm text-muted-foreground">Máximo de {MAX_STATISTICS_PROJECTS} proyectos.</p>}
          <ul className="mt-2">
            {matches.map(project => {
              const checked = projectIds.includes(project.id);
              return <li key={project.id}>
                <label className="flex min-h-11 cursor-pointer items-center gap-3 rounded-md px-2 hover:bg-muted has-disabled:cursor-not-allowed has-disabled:opacity-60">
                  <input
                    type="checkbox"
                    className="size-5 shrink-0 accent-primary"
                    checked={checked}
                    disabled={!checked && atLimit}
                    onChange={e => onChange({
                      projectIds: e.target.checked ? [...projectIds, project.id] : projectIds.filter(id => id !== project.id),
                      withoutProject,
                    })}
                  />
                  {project.name}
                </label>
              </li>;
            })}
          </ul>
          {!matches.length && <p role="status" className="mt-2 text-sm text-muted-foreground">No hay proyectos que coincidan.</p>}
        </fieldset>
      </PopoverContent>
    </Popover>
  </div>;
}

export function StatisticsProjectChips({ options, selection, onChange }: Props) {
  const { projectIds, withoutProject } = selection;
  if (!projectIds.length && !withoutProject) return null;
  const chips = projectIds.map(id => ({ id, name: projectName(options, id) }));
  if (withoutProject) chips.push({ id: "", name: "Sin proyecto" });
  return <ul aria-label="Proyectos seleccionados" className="flex flex-wrap gap-2">
    {chips.map(({ id, name }) => <li key={id} className="max-w-full">
      <button
        type="button"
        aria-label={`Quitar ${name}`}
        className="inline-flex min-h-11 max-w-full items-center gap-2 rounded-full border border-border bg-card px-3 text-left text-sm font-semibold hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
        onClick={() => onChange(id
          ? { projectIds: projectIds.filter(projectId => projectId !== id), withoutProject }
          : { projectIds, withoutProject: false })}
      >{name}<X aria-hidden="true" className="size-4 shrink-0" /></button>
    </li>)}
  </ul>;
}
