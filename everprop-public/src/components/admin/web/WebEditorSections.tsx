/* eslint-disable @next/next/no-img-element */
import type { ReactNode } from "react";
import { ArrowUp, Trash2 } from "lucide-react";
import { Button } from "@/components/ui/button";
import { errorsFor, KeyFactField, LotFields, MapFields, SloganField, StatusFields } from "@/components/admin/LandingV11Fields";
import type { LandingAsset, LandingImage, LandingProject } from "@/lib/project-landing";

// EVP-341: una sección del editor por grupo de campos. Mismos campos y límites que valida la API
// (ProjectLanding::validate); cada control lleva data-field con la ruta de EVP-337 §4.

export const inputClass = "mt-1 min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-base text-slate-900 focus:outline-2 focus:outline-blue-600";

type Errors = Record<string, string[]>;
export type SectionProps = { project: LandingProject; change: (patch: Partial<LandingProject>) => void; errors: Errors; assets: LandingAsset[]; canPublish: boolean };

function ErrorText({ id, messages }: { id: string; messages: string[] }) {
  return messages.length ? <span id={id} className="mt-1 block text-sm font-normal text-red-700">{messages.join(" ")}</span> : null;
}

function Hint({ children }: { children: ReactNode }) {
  return <span className="mt-1 block text-sm font-normal text-slate-500">{children}</span>;
}

function TextField({ label, path, value, onChange, max, errors, multiline = false, hint, errorKey = path, field = path }: {
  label: string; path: string; value: string | null | undefined; onChange: (value: string) => void; max: number; errors: Errors; multiline?: boolean | "long"; hint?: ReactNode; errorKey?: string;
  /** Ruta data-field; null cuando el control vive dentro de un ítem que ya la lleva (gallery[0], documents[1]). */
  field?: string | null;
}) {
  const messages = errorsFor(errors, errorKey);
  const props = {
    id: path, "data-field": field ?? undefined, value: value ?? "", maxLength: max, className: inputClass,
    "aria-invalid": messages.length > 0, "aria-describedby": messages.length ? `${path}-error` : undefined,
    onChange: (event: React.ChangeEvent<HTMLInputElement | HTMLTextAreaElement>) => onChange(event.target.value),
  };
  return <label className="block text-sm font-medium text-slate-900" htmlFor={path}>
    {label}<span className="ml-2 font-normal text-slate-500">{(value ?? "").length}/{max}</span>
    {multiline ? <textarea {...props} rows={multiline === "long" ? 10 : 4} /> : <input {...props} />}
    {hint && <Hint>{hint}</Hint>}
    <ErrorText id={`${path}-error`} messages={messages} />
  </label>;
}

function AssetSelect({ label, id, value, onChange, assets, accept, errors, errorKey }: {
  label: string; id: string; value: string; onChange: (url: string) => void; assets: LandingAsset[]; accept: "image" | "pdf"; errors: Errors; errorKey: string;
}) {
  const messages = errorsFor(errors, errorKey);
  const options = assets.filter((asset) => accept === "pdf" ? asset.mime_type === "application/pdf" : asset.mime_type.startsWith("image/"));
  return <label className="block text-sm font-medium text-slate-900" htmlFor={id}>{label}
    <select id={id} className={inputClass} value={value} onChange={(event) => onChange(event.target.value)} aria-invalid={messages.length > 0} aria-describedby={messages.length ? `${id}-error` : undefined}>
      <option value="">Sin archivo</option>
      {value && !options.some((asset) => asset.url === value) && <option value={value}>Archivo actual</option>}
      {options.map((asset) => <option key={asset.url} value={asset.url}>{asset.title}</option>)}
    </select>
    <ErrorText id={`${id}-error`} messages={messages} />
  </label>;
}

function ImageField({ label, path, errorKey, value, onChange, assets, errors, actions }: {
  label: string; path: string; errorKey: string; value: LandingImage | null; onChange: (image: LandingImage | null) => void; assets: LandingAsset[]; errors: Errors; actions?: ReactNode;
}) {
  return <div data-field={path} className="grid gap-3 rounded-xl border border-slate-200 p-3 sm:grid-cols-[6rem_minmax(0,1fr)]">
    <div className="aspect-[4/3] w-24 overflow-hidden rounded-lg bg-slate-100">
      {value?.url ? <img src={value.url} alt="" className="h-full w-full object-cover" /> : <span className="flex h-full items-center justify-center text-xs text-slate-500">Sin imagen</span>}
    </div>
    <div className="min-w-0 space-y-3">
      <AssetSelect label={label} id={`${errorKey}.url`} value={value?.url ?? ""} assets={assets} accept="image" errors={errors} errorKey={errorKey}
        onChange={(url) => onChange(url ? { url, alt: value?.alt ?? "", kind: value?.kind ?? "RENDER" } : null)} />
      {value && <div className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_10rem]">
        <TextField label="Texto alternativo" path={`${errorKey}.alt`} value={value.alt} max={300} errors={errors} errorKey={`${errorKey}.alt`} field={null} onChange={(alt) => onChange({ ...value, alt })} />
        <label className="block text-sm font-medium text-slate-900">Tipo
          <select className={inputClass} value={value.kind} onChange={(event) => onChange({ ...value, kind: event.target.value as LandingImage["kind"] })}>
            <option value="PHOTO">Fotografía</option><option value="RENDER">Render</option>
          </select>
        </label>
      </div>}
      {actions}
    </div>
  </div>;
}

function move<T>(list: T[], index: number, delta: number) {
  const next = [...list];
  [next[index + delta], next[index]] = [next[index], next[index + delta]];
  return next;
}

function ItemActions({ index, noun, onMove, onRemove }: { index: number; noun: string; onMove: () => void; onRemove: () => void }) {
  return <div className="flex flex-wrap gap-2">
    <Button type="button" variant="outline" size="sm" disabled={index === 0} onClick={onMove} aria-label={`Subir ${noun} ${index + 1}`}><ArrowUp aria-hidden="true" /> Subir</Button>
    <Button type="button" variant="outline" size="sm" onClick={onRemove} aria-label={`Quitar ${noun} ${index + 1}`}><Trash2 aria-hidden="true" /> Quitar</Button>
  </div>;
}

export function IdentitySection({ project, change, errors }: SectionProps) {
  const categoryErrors = errorsFor(errors, "category");
  return <>
    <div className="grid gap-5 md:grid-cols-2">
      <TextField label="Nombre público" path="name" value={project.name} max={160} errors={errors} onChange={(name) => change({ name })} />
      <label className="block text-sm font-medium text-slate-900" htmlFor="category">Categoría
        <select id="category" data-field="category" className={inputClass} value={project.category ?? ""} aria-invalid={categoryErrors.length > 0}
          onChange={(event) => change({ category: event.target.value as LandingProject["category"] })}>
          <option value="" disabled>Seleccioná una categoría</option>
          <option value="HUASI">Departamentos Huasi</option>
          <option value="LAND_DEVELOPMENT">Loteos y urbanizaciones</option>
          <option value="COMMERCIAL">Locales y cocheras</option>
        </select>
        <ErrorText id="category-error" messages={categoryErrors} />
      </label>
    </div>
    <SloganField project={project} change={change} errors={errors} />
    <TextField label="Bajada para tarjetas y destacado" path="summary" value={project.summary} max={400} multiline errors={errors} onChange={(summary) => change({ summary })} hint="Distinta del eslogan." />
    <TextField label="Descripción pública" path="description" value={project.description} max={20000} multiline="long" errors={errors} onChange={(description) => change({ description })}
      hint="Texto plano con la memoria descriptiva. El link de Google Maps va en Ubicación." />
  </>;
}

export function StatusSection({ project, change, errors }: SectionProps) {
  return <StatusFields project={project} change={change} errors={errors} />;
}

export function LocationSection({ project, change, errors }: SectionProps) {
  const location = project.location;
  return <>
    <div className="grid gap-5 md:grid-cols-2">
      <TextField label="Ciudad" path="location.city" value={location.city} max={160} errors={errors} onChange={(city) => change({ location: { ...location, city } })} />
      <TextField label="Provincia" path="location.province" value={location.province} max={160} errors={errors} onChange={(province) => change({ location: { ...location, province } })} />
    </div>
    <TextField label="Dirección pública" path="location.address" value={location.address} max={300} errors={errors} onChange={(address) => change({ location: { ...location, address: address || null } })} hint="Opcional. Si queda vacía, la web no muestra calle." />
    <MapFields project={project} change={change} errors={errors} />
  </>;
}

export function MediaSection({ project, change, errors, assets, uploader }: SectionProps & { uploader: ReactNode }) {
  const firstImage = assets.find((asset) => asset.mime_type.startsWith("image/"));
  return <>
    {uploader}
    <div className="grid gap-4 xl:grid-cols-2">
      <ImageField label="Portada" path="cover" errorKey="cover" value={project.cover} assets={assets} errors={errors}
        onChange={(cover) => change({ cover, is_featured: !!cover && project.is_featured })} />
      <div data-field="logo" className="space-y-3 rounded-xl border border-slate-200 p-3">
        <AssetSelect label="Logo" id="logo.url" value={project.logo?.url ?? ""} assets={assets} accept="image" errors={errors} errorKey="logo"
          onChange={(url) => change({ logo: url ? { url, alt: project.logo?.alt ?? "" } : null })} />
        {project.logo && <TextField label="Texto alternativo del logo" path="logo.alt" field={null} value={project.logo.alt} max={300} errors={errors} onChange={(alt) => change({ logo: { ...project.logo!, alt } })} />}
      </div>
    </div>
    <div className="space-y-3">
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h3 className="text-base font-semibold text-slate-900">Galería <span className="font-normal text-slate-500">· {project.gallery.length}/100</span></h3>
        <Button type="button" variant="outline" size="sm" disabled={project.gallery.length >= 100 || !firstImage}
          onClick={() => change({ gallery: [...project.gallery, { url: firstImage!.url, alt: "", kind: "PHOTO" }] })}>Agregar imagen</Button>
      </div>
      {project.gallery.length === 0 && <p className="text-sm text-slate-500">Sin imágenes en la galería.</p>}
      {project.gallery.map((image, index) => (
        <ImageField key={index} label={`Imagen ${index + 1}`} path={`gallery[${index}]`} errorKey={`gallery.${index}`} value={image} assets={assets} errors={errors}
          onChange={(next) => change({ gallery: next ? project.gallery.map((item, i) => (i === index ? next : item)) : project.gallery.filter((_, i) => i !== index) })}
          actions={<ItemActions index={index} noun="imagen" onMove={() => change({ gallery: move(project.gallery, index, -1) })} onRemove={() => change({ gallery: project.gallery.filter((_, i) => i !== index) })} />} />
      ))}
      <ErrorText id="gallery-error" messages={errors.gallery ?? []} />
    </div>
  </>;
}

export function FeaturesSection({ project, change, errors }: SectionProps) {
  // Medidas y servicios son de loteos; el dato clave, del resto. Si ya hay un valor cargado se muestra igual.
  const showLot = project.category === "LAND_DEVELOPMENT" || !!project.lot_size || (project.services ?? []).length > 0;
  const showKeyFact = project.category !== "LAND_DEVELOPMENT" || !!project.key_fact;
  const featureErrors = errorsFor(errors, "features");
  return <>
    {showLot && <LotFields project={project} change={change} errors={errors} />}
    {showKeyFact && <KeyFactField project={project} change={change} errors={errors} />}
    <label className="block text-sm font-medium text-slate-900" htmlFor="features">Características <span className="font-normal text-slate-500">· {project.features.length}/100</span>
      <textarea id="features" data-field="features" className={inputClass} rows={6} value={project.features.join("\n")} aria-invalid={featureErrors.length > 0} aria-describedby="features-hint"
        onChange={(event) => change({ features: event.target.value === "" ? [] : event.target.value.split("\n") })} />
      <span id="features-hint" className="mt-1 block text-sm font-normal text-slate-500">Una por línea, en el orden en que se muestran. Solo amenidades, como “Ascensor”: medidas, servicios y estado tienen su propio campo.</span>
      <ErrorText id="features-error" messages={featureErrors} />
    </label>
  </>;
}

export function DocumentsSection({ project, change, errors, assets }: SectionProps) {
  const firstPdf = assets.find((asset) => asset.mime_type === "application/pdf");
  const videos = project.videos ?? [];
  return <>
    <div className="space-y-3">
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h3 className="text-base font-semibold text-slate-900">Documentos <span className="font-normal text-slate-500">· {project.documents.length}/30</span></h3>
        <Button type="button" variant="outline" size="sm" disabled={project.documents.length >= 30 || !firstPdf}
          onClick={() => change({ documents: [...project.documents, { url: firstPdf!.url, title: "" }] })}>Agregar PDF</Button>
      </div>
      {!firstPdf && <p className="text-sm text-slate-500">Cargá un PDF en Medios para poder agregarlo.</p>}
      {project.documents.map((document, index) => (
        <div key={index} data-field={`documents[${index}]`} className="space-y-3 rounded-xl border border-slate-200 p-3">
          <div className="grid gap-3 md:grid-cols-2">
            <AssetSelect label={`PDF ${index + 1}`} id={`documents.${index}.url`} value={document.url} assets={assets} accept="pdf" errors={errors} errorKey={`documents.${index}.url`}
              onChange={(url) => change({ documents: project.documents.map((item, i) => (i === index ? { ...item, url } : item)) })} />
            <TextField label="Título" path={`documents.${index}.title`} field={null} value={document.title} max={160} errors={errors}
              onChange={(title) => change({ documents: project.documents.map((item, i) => (i === index ? { ...item, title } : item)) })} />
          </div>
          <ItemActions index={index} noun="documento" onMove={() => change({ documents: move(project.documents, index, -1) })} onRemove={() => change({ documents: project.documents.filter((_, i) => i !== index) })} />
        </div>
      ))}
      <ErrorText id="documents-error" messages={errors.documents ?? []} />
    </div>
    <div className="space-y-3">
      <h3 className="text-base font-semibold text-slate-900">Videos <span className="font-normal text-slate-500">· {videos.length}/10</span></h3>
      {videos.length === 0 && <p className="text-sm text-slate-500">Este proyecto no tiene videos cargados.</p>}
      {videos.map((video, index) => (
        <div key={index} data-field={`videos[${index}]`} className="grid gap-3 rounded-xl border border-slate-200 p-3 sm:grid-cols-[6rem_minmax(0,1fr)]">
          <img src={video.poster} alt="" className="aspect-video w-24 rounded-lg bg-slate-100 object-cover" />
          <div className="min-w-0 space-y-3">
            <TextField label="Título del video" path={`videos.${index}.title`} field={null} value={video.title} max={160} errors={errors}
              onChange={(title) => change({ videos: videos.map((item, i) => (i === index ? { ...item, title } : item)) })} />
            <ItemActions index={index} noun="video" onMove={() => change({ videos: move(videos, index, -1) })} onRemove={() => change({ videos: videos.filter((_, i) => i !== index) })} />
          </div>
        </div>
      ))}
      <ErrorText id="videos-error" messages={errors.videos ?? []} />
    </div>
  </>;
}

export function PublicationSection({ project, change, errors, canPublish, missing, onGoTo }: SectionProps & { missing: { path: string; label: string }[]; onGoTo: (path: string) => void }) {
  const orderErrors = (key: string) => errorsFor(errors, key);
  return <>
    <div className="flex flex-col gap-3">
      <label className="flex min-h-11 items-center gap-3 text-sm font-medium text-slate-900">
        <input type="checkbox" data-field="is_visible" className="h-5 w-5" disabled={!canPublish} checked={project.is_visible}
          onChange={(event) => change({ is_visible: event.target.checked, is_featured: event.target.checked && project.is_featured })} />
        Mostrar en la web
      </label>
      <label className="flex min-h-11 items-center gap-3 text-sm font-medium text-slate-900">
        <input type="checkbox" data-field="is_featured" className="h-5 w-5" disabled={!canPublish || !project.is_visible || !project.cover} checked={project.is_featured}
          onChange={(event) => change({ is_featured: event.target.checked })} />
        Destacar en el inicio <span className="font-normal text-slate-500">· requiere portada</span>
      </label>
      {!canPublish && <p className="text-sm text-slate-600">Tu cuenta puede editar el borrador, pero no cambiar la visibilidad ni publicar.</p>}
    </div>
    <TextField label="URL del proyecto" path="slug" value={project.slug} max={120} errors={errors} onChange={(slug) => change({ slug })}
      hint={<>Minúsculas, números y guiones. Queda fija después de la primera publicación{project.slug ? <> · /proyectos/<strong className="text-slate-700">{project.slug}</strong></> : null}.</>} />
    <div className="grid gap-5 md:grid-cols-2">
      {([["sort_order", "Orden en el catálogo"], ["featured_order", "Orden en el destacado"]] as const).map(([key, label]) => (
        <label key={key} className="block text-sm font-medium text-slate-900" htmlFor={key}>{label}
          <input id={key} data-field={key} type="number" min={0} max={4294967295} step={1} className={inputClass} value={project[key]} aria-invalid={orderErrors(key).length > 0}
            onChange={(event) => change({ [key]: Number(event.target.value) })} />
          <Hint>Los números menores aparecen primero.</Hint>
          <ErrorText id={`${key}-error`} messages={orderErrors(key)} />
        </label>
      ))}
    </div>
    {missing.length > 0
      ? <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          <p className="font-medium">{project.is_visible ? "Para publicar con la web visible falta:" : "Para mostrarlo en la web va a faltar:"}</p>
          <ul className="mt-1 space-y-1">{missing.map((item) => <li key={item.path}>
            <button type="button" className="text-left underline underline-offset-2" onClick={() => onGoTo(item.path)}>{item.label}</button>
          </li>)}</ul>
        </div>
      : <p className="text-sm text-emerald-800">Tiene todo lo necesario para publicarse.</p>}
  </>;
}
