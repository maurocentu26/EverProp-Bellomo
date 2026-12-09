import {
  commercialStatuses, landingServices,
  type CommercialStatus, type LandingProject, type LandingService
} from "@/lib/project-landing";

const inputClass = "mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-base text-slate-900 focus:outline-2 focus:outline-blue-600";

type Props = {
  project: LandingProject;
  change: (patch: Partial<LandingProject>) => void;
  errors: Record<string, string[]>;
};

export default function LandingV11Fields({ project, change, errors }: Props) {
  function error(name: string) {
    return errors[name] ? <span id={`${name}-error`} className="mt-1 block text-sm text-red-700">{errors[name].join(" ")}</span> : null;
  }

  function validation(name: string, group: string) {
    const describedBy = [name, group].filter(key => errors[key]).map(key => `${key}-error`).join(" ");
    return { "aria-invalid": !!describedBy, "aria-describedby": describedBy || undefined };
  }

  function text(name: keyof Pick<LandingProject, "slogan" | "status_detail" | "key_fact" | "maps_url">, label: string, max: number, type = "text") {
    return <label className="block text-sm font-medium" htmlFor={name}>{label}
      <input id={name} type={type} className={inputClass} maxLength={max} value={project[name] ?? ""}
        aria-invalid={!!errors[name]} aria-describedby={errors[name] ? `${name}-error` : undefined}
        onChange={(event) => change({ [name]: event.target.value || null })} />
      {error(name)}
    </label>;
  }

  const status = project.commercial_status ? commercialStatuses[project.commercial_status] : null;
  const statusLabel = status ? `${status}${project.status_detail ? ` · ${project.status_detail}` : ""}` : "Sin estado comercial";
  const size = project.lot_size;
  const coordinates = project.coordinates;

  return <section className="space-y-5 rounded-xl border border-slate-200 p-4" aria-labelledby="landing-v11-heading">
    <div>
      <h3 id="landing-v11-heading" className="text-lg font-semibold">Datos que verá el cliente</h3>
      <p className="text-sm text-slate-600">Estos datos se muestran en el catálogo y en la ficha del proyecto.</p>
    </div>
    <div className="grid gap-5 md:grid-cols-2">
      {text("slogan", "Eslogan", 120)}
      <label className="block text-sm font-medium" htmlFor="commercial_status">Estado comercial
        <select id="commercial_status" className={inputClass} value={project.commercial_status ?? ""}
          aria-invalid={!!errors.commercial_status} aria-describedby={errors.commercial_status ? "commercial_status-error" : undefined}
          onChange={(event) => {
            const commercial_status = (event.target.value || null) as CommercialStatus | null;
            change({ commercial_status, status_label: commercial_status ? commercialStatuses[commercial_status] + (project.status_detail ? ` · ${project.status_detail}` : "") : null });
          }}>
          <option value="">Sin estado</option>
          {Object.entries(commercialStatuses).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </select>{error("commercial_status")}
      </label>
      {text("status_detail", "Detalle del estado", 100)}
      <div className="self-end rounded-lg border border-slate-200 bg-slate-50 px-4 py-3 text-sm" role="status">
        <span className="block text-xs font-medium uppercase tracking-wide text-slate-500">Vista previa del estado</span>
        <strong className="text-slate-900">{statusLabel}</strong>
      </div>
      {text("key_fact", "Dato clave", 120)}
      {text("maps_url", "Enlace de Google Maps", 2048, "url")}
    </div>
    <div className="grid gap-5 md:grid-cols-2">
      <div>
        <p className="text-sm font-medium">Medidas de lotes</p>
        <div className="grid grid-cols-2 gap-3">
          <label className="block text-sm" htmlFor="lot_size.from_m2">Desde, m²
            <input id="lot_size.from_m2" type="number" min="1" step="1" inputMode="numeric" className={inputClass}
              value={size?.from_m2 ?? ""} {...validation("lot_size.from_m2", "lot_size")}
              onChange={(event) => change({ lot_size: event.target.value === "" && !size?.to_m2 ? null : { from_m2: event.target.value === "" ? null : Number(event.target.value), to_m2: size?.to_m2 ?? null } })} />
            {error("lot_size.from_m2")}
          </label>
          <label className="block text-sm" htmlFor="lot_size.to_m2">Hasta, m²
            <input id="lot_size.to_m2" type="number" min="1" step="1" inputMode="numeric" className={inputClass}
              value={size?.to_m2 ?? ""} {...validation("lot_size.to_m2", "lot_size")}
              onChange={(event) => change({ lot_size: event.target.value === "" && !size?.from_m2 ? null : { from_m2: size?.from_m2 ?? null, to_m2: event.target.value === "" ? null : Number(event.target.value) } })} />
            {error("lot_size.to_m2")}
          </label>
        </div>{error("lot_size")}
      </div>
      <div>
        <p className="text-sm font-medium">Coordenadas del mapa</p>
        <div className="grid grid-cols-2 gap-3">
          {(["lat", "lng"] as const).map((axis) => <label key={axis} className="block text-sm" htmlFor={`coordinates.${axis}`}>{axis === "lat" ? "Latitud" : "Longitud"}
            <input id={`coordinates.${axis}`} type="number" step="any" inputMode="decimal" className={inputClass}
              value={coordinates?.[axis] ?? ""} {...validation(`coordinates.${axis}`, "coordinates")}
              onChange={(event) => {
                const other = axis === "lat" ? "lng" : "lat";
                change({ coordinates: event.target.value === "" && coordinates?.[other] == null ? null : {
                  lat: axis === "lat" ? (event.target.value === "" ? null : Number(event.target.value)) : coordinates?.lat ?? null,
                  lng: axis === "lng" ? (event.target.value === "" ? null : Number(event.target.value)) : coordinates?.lng ?? null
                } });
              }} />{error(`coordinates.${axis}`)}
          </label>)}
        </div>{error("coordinates")}
      </div>
    </div>
    <fieldset>
      <legend className="mb-2 text-sm font-medium">Servicios del loteo</legend>
      <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
        {Object.entries(landingServices).map(([key, label]) => <label key={key} className="flex min-h-11 items-center gap-2 rounded-lg border border-slate-200 px-3 py-2 text-sm">
          <input type="checkbox" className="h-4 w-4" checked={(project.services ?? []).includes(key as LandingService)}
            onChange={(event) => change({ services: event.target.checked ? [...(project.services ?? []), key as LandingService] : (project.services ?? []).filter((value) => value !== key) })} />
          {label}
        </label>)}
      </div>{error("services")}
    </fieldset>
  </section>;
}
