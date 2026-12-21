"use client";

import { ChevronDown } from "lucide-react";
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover";
import type { StatisticsSource } from "@/lib/commercial-statistics-api";

/** Consecutive options of the same group, in the order the API returns them. */
function bySourceGroup(options: StatisticsSource[]) {
  const groups: { name: string | null; options: StatisticsSource[] }[] = [];
  for (const option of options) {
    const last = groups[groups.length - 1];
    if (option.group && last?.name === option.group) last.options.push(option);
    else groups.push({ name: option.group, options: [option] });
  }
  return groups;
}

/** A complete group reads as one ("Redes sociales"). */
export function statisticsSourceLabel(selected: string[], options: StatisticsSource[]) {
  const names = bySourceGroup(options).flatMap(group => {
    const chosen = group.options.filter(option => selected.includes(option.code));
    return group.name && chosen.length > 1 && chosen.length === group.options.length ? [group.name] : chosen.map(option => option.name);
  });
  // Selected from the URL but without leads in this tenant.
  if (selected.some(code => !options.some(option => option.code === code))) names.push("Origen sin leads");
  return names.length ? names.join(", ") : "Todos los orígenes";
}

export function StatisticsSourceFilter({ options, selected, onChange }: { options: StatisticsSource[]; selected: string[]; onChange: (selected: string[]) => void }) {
  const summary = !selected.length ? "Todos" : selected.length === 1 ? "1 seleccionado" : `${selected.length} seleccionados`;
  const toggle = (codes: string[], on: boolean) => onChange([...selected.filter(code => !codes.includes(code)), ...(on ? codes : [])]);
  const row = "flex min-h-11 cursor-pointer items-center gap-3 rounded-md px-2 hover:bg-muted";
  const box = "size-5 shrink-0 accent-primary";

  return <div className="stats-advisor">
    <span>Origen</span>
    <Popover>
      <PopoverTrigger type="button" aria-label={`Filtrar por origen, ${summary}`} className="flex min-h-11 flex-1 items-center justify-between gap-2 rounded-full bg-muted px-3.5 font-semibold focus-visible:outline-2 focus-visible:outline-ring">
        <span>{summary}</span><ChevronDown aria-hidden="true" className="size-4" />
      </PopoverTrigger>
      <PopoverContent align="start" className="w-72 p-3" aria-label="Filtro por origen">
        <fieldset>
          <legend className="mb-2 font-semibold">Elegir orígenes</legend>
          <button
            type="button"
            aria-pressed={!selected.length}
            className="min-h-11 w-full rounded-md px-2 text-left font-medium hover:bg-muted focus-visible:outline-2 focus-visible:outline-ring aria-pressed:bg-muted"
            onClick={() => onChange([])}
          >Todos los orígenes</button>
          {bySourceGroup(options).map(group => {
            const codes = group.options.map(option => option.code);
            const chosen = codes.filter(code => selected.includes(code)).length;
            return <div key={codes[0]} role={group.name ? "group" : undefined} aria-label={group.name ?? undefined}>
              {group.name && <label className={`${row} font-semibold`}>
                <input type="checkbox" className={box} checked={chosen === codes.length} ref={node => { if (node) node.indeterminate = chosen > 0 && chosen < codes.length; }} onChange={e => toggle(codes, e.target.checked)} />
                {group.name}
              </label>}
              {group.options.map(option => <label key={option.code} className={group.name ? `${row} ml-6` : row}>
                <input type="checkbox" className={box} checked={selected.includes(option.code)} onChange={e => toggle([option.code], e.target.checked)} />
                {option.name}
              </label>)}
            </div>;
          })}
        </fieldset>
      </PopoverContent>
    </Popover>
  </div>;
}
