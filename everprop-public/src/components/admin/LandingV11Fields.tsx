/* eslint-disable @next/next/no-img-element */
import { useState, type ReactNode } from "react";
import {
  basicServices, commercialStatuses, composeStatusLabel, isGoogleMapsUrl, landingServices, lotSizeLabel, nearbyCategories, parseCoordinates, statusGroups,
  type CommercialStatus, type LandingChatDetails, type LandingNearbyPoint, type LandingProject, type LandingService
} from "@/lib/project-landing";

// Campos del contrato landing v1.1 (§3.1) agrupados según dónde se ven en la landing.

const inputClass = "mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-base text-slate-900 focus:outline-2 focus:outline-blue-600";
const chipClass = "flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700 has-[:checked]:border-blue-600 has-[:checked]:bg-blue-50 has-[:checked]:text-blue-900 has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-blue-600";

type Errors = Record<string, string[]>;
type FieldProps = { project: LandingProject; change: (patch: Partial<LandingProject>) => void; errors: Errors };

/** Errores de un campo y de sus hijos (`services` incluye `services.0`). */
export function errorsFor(errors: Errors, ...names: string[]) {
  return Object.entries(errors).filter(([key]) => names.some((name) => key === name || key.startsWith(`${name}.`))).flatMap(([, messages]) => messages);
}

function ErrorText({ id, messages }: { id: string; messages: string[] }) {
  return messages.length ? <span id={id} className="mt-1 block text-sm text-red-700">{messages.join(" ")}</span> : null;
}

function a11y(errors: Errors, id: string, ...names: string[]) {
  const invalid = errorsFor(errors, ...names).length > 0;
  return { "aria-invalid": invalid, "aria-describedby": invalid ? `${id}-error` : undefined };
}

export function Section({ title, hint, children }: { title: string; hint?: string; children: ReactNode }) {
  return <section className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 sm:p-5" aria-label={title}>
    <div className="flex flex-wrap items-baseline justify-between gap-2">
      <h3 className="text-lg font-semibold text-slate-900">{title}</h3>
      {hint && <span className="text-sm text-slate-500">{hint}</span>}
    </div>
    {children}
  </section>;
}

/** Sección plegable; se abre sola si tiene errores para que el 422 nunca quede oculto. */
export function CollapsibleSection({ title, hasErrors, defaultOpen = false, children }: { title: string; hasErrors: boolean; defaultOpen?: boolean; children: ReactNode }) {
  return <details className="group rounded-xl border border-slate-200 bg-white" open={hasErrors || defaultOpen || undefined}>
    <summary className="flex min-h-12 cursor-pointer list-none items-center justify-between gap-2 px-4 py-3 text-lg font-semibold text-slate-900 sm:px-5">
      {title}
      <span aria-hidden="true" className="text-slate-500 transition group-open:rotate-180">▾</span>
    </summary>
    <div className="space-y-4 border-t border-slate-200 p-4 sm:p-5">{children}</div>
  </details>;
}

function TextInput({ project, change, errors, name, label, max, hint, type = "text" }: FieldProps & { name: "slogan" | "status_detail" | "key_fact" | "maps_url"; label: string; max: number; hint?: ReactNode; type?: string }) {
  const value = project[name] ?? "";
  return <label className="block text-sm font-medium text-slate-900" htmlFor={name}>
    {label}{type === "text" && <span className="ml-2 font-normal text-slate-500">{value.length}/{max}</span>}
    <input id={name} type={type} className={inputClass} maxLength={max} value={value} {...a11y(errors, name, name)}
      onChange={(event) => change({ [name]: event.target.value || null })} />
    {hint}
    <ErrorText id={`${name}-error`} messages={errorsFor(errors, name)} />
  </label>;
}

export function SloganField(props: FieldProps) {
  return <TextInput {...props} name="slogan" label="Eslogan" max={120} hint={<span className="mt-1 block text-sm font-normal text-slate-500">Va bajo el nombre en la tarjeta y la ficha.</span>} />;
}

export function StatusFields(props: FieldProps) {
  const { project, change, errors } = props;
  const status = project.commercial_status;
  const setStatus = (commercial_status: CommercialStatus | null) => change({ commercial_status, status_label: composeStatusLabel(commercial_status, project.status_detail) });
  return <div className="space-y-4">
    <fieldset {...a11y(errors, "commercial_status", "commercial_status")}>
      <legend className="sr-only">Estado comercial</legend>
      <div className="flex flex-wrap gap-2">
        {Object.entries(commercialStatuses).map(([key, label]) => <label key={key} className={chipClass}>
          <input type="radio" name="commercial_status" value={key} className="sr-only" checked={status === key} onChange={() => setStatus(key as CommercialStatus)} />
          {label}
        </label>)}
        {status && <button type="button" className="min-h-11 rounded-lg px-3 text-sm text-slate-600 underline-offset-2 hover:underline" onClick={() => setStatus(null)}>Quitar estado</button>}
      </div>
      <ErrorText id="commercial_status-error" messages={errorsFor(errors, "commercial_status")} />
    </fieldset>
    <label className="block text-sm font-medium text-slate-900" htmlFor="status_detail">
      Detalle del estado <span className="font-normal text-slate-500">· opcional · {(project.status_detail ?? "").length}/100</span>
      <input id="status_detail" className={inputClass} maxLength={100} placeholder="Obras casi finalizadas" value={project.status_detail ?? ""} {...a11y(errors, "status_detail", "status_detail")}
        onChange={(event) => { const status_detail = event.target.value || null; change({ status_detail, status_label: composeStatusLabel(status, status_detail) }); }} />
      <ErrorText id="status_detail-error" messages={errorsFor(errors, "status_detail")} />
    </label>
    <p className="text-sm text-slate-600" role="status">
      {status ? <>La web muestra <strong className="text-slate-900">{composeStatusLabel(status, project.status_detail)}</strong> en el grupo <strong className="text-slate-900">{statusGroups[status]}</strong>.</> : "Sin estado: el proyecto no puede publicarse."}
    </p>
  </div>;
}

export function LotFields({ project, change, errors }: FieldProps) {
  const size = project.lot_size;
  const services = project.services ?? [];
  const setSize = (key: "from_m2" | "to_m2", raw: string) => {
    const next = { from_m2: size?.from_m2 ?? null, to_m2: size?.to_m2 ?? null, [key]: raw === "" ? null : Number(raw) };
    change({ lot_size: next.from_m2 == null && next.to_m2 == null ? null : next });
  };
  return <div className="space-y-5">
    <div>
      <div className="grid grid-cols-2 gap-3">
        <label className="block text-sm font-medium text-slate-900" htmlFor="lot_size.from_m2">Lotes desde, m²
          <input id="lot_size.from_m2" type="number" min="1" step="1" inputMode="numeric" className={inputClass} value={size?.from_m2 ?? ""}
            {...a11y(errors, "lot_size", "lot_size")} onChange={(event) => setSize("from_m2", event.target.value)} />
        </label>
        <label className="block text-sm font-medium text-slate-900" htmlFor="lot_size.to_m2">Hasta, m² <span className="font-normal text-slate-500">· opcional</span>
          <input id="lot_size.to_m2" type="number" min="1" step="1" inputMode="numeric" placeholder="Sin máximo" className={inputClass} value={size?.to_m2 ?? ""}
            {...a11y(errors, "lot_size", "lot_size")} onChange={(event) => setSize("to_m2", event.target.value)} />
        </label>
      </div>
      <ErrorText id="lot_size-error" messages={errorsFor(errors, "lot_size")} />
    </div>
    <fieldset {...a11y(errors, "services", "services")}>
      <legend className="mb-2 flex w-full flex-wrap items-center justify-between gap-2 text-sm font-medium text-slate-900">
        Servicios
        <button type="button" className="min-h-9 rounded-lg border border-slate-300 px-3 text-sm font-normal text-slate-700 hover:bg-slate-50"
          onClick={() => change({ services: [...services, ...basicServices.filter((key) => !services.includes(key))] })}>Marcar los básicos</button>
      </legend>
      <div className="flex flex-wrap gap-2">
        {Object.entries(landingServices).map(([key, label]) => <label key={key} className={chipClass}>
          <input type="checkbox" className="h-4 w-4" checked={services.includes(key as LandingService)}
            onChange={(event) => change({ services: event.target.checked ? [...services, key as LandingService] : services.filter((value) => value !== key) })} />
          {label}
        </label>)}
      </div>
      <p className="mt-2 text-sm text-slate-500">Se muestran en el orden en que los marcás.</p>
      <ErrorText id="services-error" messages={errorsFor(errors, "services")} />
    </fieldset>
  </div>;
}

export function KeyFactField(props: FieldProps) {
  return <TextInput {...props} name="key_fact" label="Dato clave" max={120}
    hint={<span className="mt-1 block text-sm font-normal text-slate-500">Pie de la tarjeta cuando no hay medidas de lote. Ej.: “Chijra - (36 locales)”.</span>} />;
}

export function MapFields(props: FieldProps) {
  const { project, change, errors } = props;
  const [draft, setDraft] = useState<string | null>(null);
  const saved = project.coordinates?.lat != null && project.coordinates?.lng != null ? `${project.coordinates.lat}, ${project.coordinates.lng}` : "";
  const text = draft ?? saved;
  const invalidCoordinates = text.trim() !== "" && parseCoordinates(text) === undefined;
  // Si ya llegó el 422 de la API, se muestra ese mensaje y no el aviso local.
  const mapsWarning = project.maps_url && !isGoogleMapsUrl(project.maps_url) && errorsFor(errors, "maps_url").length === 0;
  const coordinateErrors = errorsFor(errors, "coordinates");
  return <div className="space-y-4">
    <TextInput {...props} name="maps_url" label="Link de Google Maps" max={2048} type="url"
      hint={<span className={`mt-1 block text-sm font-normal ${mapsWarning ? "text-amber-800" : "text-slate-500"}`}>
        {mapsWarning ? "Usá un link de maps.app.goo.gl o google.com/maps; la API rechaza otros." : "Abre el botón “Abrir en Google Maps” de la ficha."}
        {project.maps_url && !mapsWarning && <> <a href={project.maps_url} target="_blank" rel="noopener noreferrer" className="text-blue-700 underline">Probar link</a></>}
      </span>} />
    <label className="block text-sm font-medium text-slate-900" htmlFor="coordinates">Coordenadas del pin
      <input id="coordinates" inputMode="decimal" placeholder="-24.252904, -65.281082" className={inputClass} value={text}
        aria-invalid={invalidCoordinates || coordinateErrors.length > 0} aria-describedby="coordinates-hint coordinates-error"
        onChange={(event) => {
          setDraft(event.target.value);
          const parsed = parseCoordinates(event.target.value);
          if (parsed !== undefined) change({ coordinates: parsed });
          else if (project.coordinates) change({ coordinates: { lat: null, lng: null } });
        }}
        onBlur={() => setDraft(invalidCoordinates ? text : null)} />
      <span id="coordinates-hint" className={`mt-1 block text-sm font-normal ${invalidCoordinates ? "text-amber-800" : "text-slate-500"}`}>
        {invalidCoordinates ? "Escribí latitud y longitud separadas por coma, como las copia Google Maps." : "En Google Maps, clic derecho sobre el lugar y copiá las coordenadas."}
      </span>
      <ErrorText id="coordinates-error" messages={coordinateErrors} />
    </label>
  </div>;
}

export function BellomitoFields({ project, change, errors }: FieldProps) {
  const details = project.chat_details;
  const nearby = details?.nearby ?? [];
  const covered = "chat_details.covered_area_m2";
  const month = "chat_details.delivery_month";
  function update(patch: Partial<LandingChatDetails>) {
    const next = { ...details, ...patch };
    change({ chat_details: next.covered_area_m2 != null || next.delivery_month || next.nearby?.length ? next : null });
  }
  function updatePoint(index: number, patch: Partial<LandingNearbyPoint>) {
    update({ nearby: nearby.map((point, position) => position === index ? { ...point, ...patch } : point) });
  }

  return <div className="space-y-4">
    <p className="text-sm text-slate-600">Cargá solo datos aprobados para compartir. Bellomito puede mostrarlos cuando el proyecto está publicado.</p>
    <div className="grid gap-3 sm:grid-cols-2">
      <label className="block text-sm font-medium" htmlFor={covered}>Superficie cubierta del proyecto (m²)
        <input id={covered} name={covered} type="number" min="0" step="any" inputMode="decimal" className={inputClass}
          value={details?.covered_area_m2 ?? ""} {...a11y(errors, covered, covered)}
          onChange={(event) => update({ covered_area_m2: event.target.value === "" ? null : event.target.valueAsNumber })} />
        <ErrorText id={`${covered}-error`} messages={errorsFor(errors, covered)} />
      </label>
      <label className="block text-sm font-medium" htmlFor={month}>Mes de entrega (AAAA-MM)
        <input id={month} name={month} className={inputClass} value={details?.delivery_month ?? ""} maxLength={7}
          pattern="[1-9][0-9]{3}-(0[1-9]|1[0-2])" {...a11y(errors, month, month)}
          onChange={(event) => update({ delivery_month: event.target.value || null })} />
        <ErrorText id={`${month}-error`} messages={errorsFor(errors, month)} />
      </label>
    </div>
    <div className="space-y-3">
      <h4 className="text-sm font-semibold text-slate-900">Puntos de interés cercanos</h4>
      {nearby.map((point, index) => {
        const prefix = `chat_details.nearby.${index}`;
        return <fieldset key={index} className="space-y-3 rounded-lg border border-slate-200 px-3 pb-3">
          <legend className="px-1 text-sm font-medium text-slate-900">Punto de interés {index + 1}</legend>
          <div className="grid gap-3 sm:grid-cols-2">
            <label className="block text-sm font-medium" htmlFor={`${prefix}.name`}>Nombre
              <input id={`${prefix}.name`} name={`${prefix}.name`} className={inputClass} value={point.name} required maxLength={120}
                {...a11y(errors, `${prefix}.name`, `${prefix}.name`)} onChange={(event) => updatePoint(index, { name: event.target.value })} />
              <ErrorText id={`${prefix}.name-error`} messages={errorsFor(errors, `${prefix}.name`)} />
            </label>
            <label className="block text-sm font-medium" htmlFor={`${prefix}.category`}>Categoría
              <select id={`${prefix}.category`} name={`${prefix}.category`} className={inputClass} value={point.category} required
                {...a11y(errors, `${prefix}.category`, `${prefix}.category`)}
                onChange={(event) => updatePoint(index, { category: event.target.value as LandingNearbyPoint["category"] })}>
                <option value="">Elegí una categoría</option>
                {Object.entries(nearbyCategories).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
              </select>
              <ErrorText id={`${prefix}.category-error`} messages={errorsFor(errors, `${prefix}.category`)} />
            </label>
            {(["lat", "lng"] as const).map((coordinate) => {
              const field = `${prefix}.${coordinate}`;
              const range = coordinate === "lat" ? 90 : 180;
              return <label className="block text-sm font-medium" htmlFor={field} key={coordinate}>
                {coordinate === "lat" ? "Latitud" : "Longitud"}
                <input id={field} name={field} type="number" min={-range} max={range} step="any" required className={inputClass}
                  value={point[coordinate] ?? ""} {...a11y(errors, field, field)}
                  onChange={(event) => updatePoint(index, { [coordinate]: event.target.value === "" ? null : event.target.valueAsNumber })} />
                <ErrorText id={`${field}-error`} messages={errorsFor(errors, field)} />
              </label>;
            })}
          </div>
          <button type="button" className="min-h-11 rounded-md px-2 text-sm text-slate-700 underline underline-offset-2"
            aria-label={`Quitar punto de interés ${index + 1}`}
            onClick={() => update({ nearby: nearby.filter((_, position) => position !== index) })}>Quitar punto</button>
        </fieldset>;
      })}
      <ErrorText id="chat-details-error" messages={[...(errors.chat_details ?? []), ...(errors["chat_details.nearby"] ?? [])]} />
      <button type="button" disabled={nearby.length >= 8}
        className="min-h-11 rounded-lg border border-slate-300 px-3 text-sm font-medium text-slate-900 hover:bg-slate-50 disabled:opacity-60"
        onClick={() => update({ nearby: [...nearby, { name: "", category: "", lat: null, lng: null }] })}>
        {nearby.length >= 8 ? "Máximo de 8 puntos" : "Agregar punto de interés"}
      </button>
    </div>
  </div>;
}

/** Tarjeta del catálogo tal como la arma la landing con los datos actuales del formulario. */
export function LandingCardPreview({ project }: { project: LandingProject }) {
  const status = composeStatusLabel(project.commercial_status, project.status_detail) ?? project.status_label;
  const footer = lotSizeLabel(project.lot_size) ?? project.key_fact;
  return <div className="space-y-2">
    <p className="text-sm font-medium text-slate-600">Así se ve en la landing</p>
    <article className="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <div className="relative aspect-[4/3] bg-slate-100">
        {project.cover?.url
          ? <img src={project.cover.url} alt={project.cover.alt} className="h-full w-full object-cover" />
          : <span className="flex h-full items-center justify-center text-sm text-slate-500">Sin portada</span>}
        {project.cover?.kind === "RENDER" && <span className="absolute bottom-2 left-2 rounded bg-white/90 px-2 py-0.5 text-xs text-slate-700">Render</span>}
      </div>
      <div className="space-y-1 p-4">
        {status && <p className="text-xs font-semibold uppercase tracking-wide text-blue-800">{status}</p>}
        <div className="flex items-start justify-between gap-3">
          <h4 className="text-lg font-bold text-[#00375c]">{project.name || "Sin nombre"}</h4>
          {project.logo?.url && <img src={project.logo.url} alt="" className="h-8 w-auto max-w-20 object-contain" />}
        </div>
        {project.slogan && <p className="text-sm italic text-slate-600">{project.slogan}</p>}
        {project.summary && <p className="line-clamp-3 text-sm text-slate-700">{project.summary}</p>}
        {footer && <p className="mt-2 border-t border-slate-100 pt-2 text-sm text-slate-600">{footer}</p>}
      </div>
    </article>
    <p className="text-sm text-slate-500">Se actualiza mientras editás. Lo que esté vacío no aparece en la web.</p>
  </div>;
}
