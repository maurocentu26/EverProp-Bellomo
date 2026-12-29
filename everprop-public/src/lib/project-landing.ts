import { apiFetch } from "@/lib/everprop-api";

export type LandingImage = { url: string; alt: string; kind: "PHOTO" | "RENDER" };
export type LandingAsset = { url: string; title: string; mime_type: string };
export const commercialStatuses = {
  IN_WORKS: "En obra", ON_SALE: "En venta", OFF_PLAN: "Venta en pozo",
  FOR_RENT: "En alquiler", FUTURE: "Proyecto futuro", SOLD_OUT: "Vendido completamente"
} as const;
export type CommercialStatus = keyof typeof commercialStatuses;
export const landingServices = {
  ELECTRICITY: "Energía eléctrica", DRINKING_WATER: "Agua potable", SEWER: "Cloaca",
  NATURAL_GAS: "Gas natural", STREET_OPENING: "Apertura de calles", CURB: "Cordón cuneta",
  GRAVEL_STREETS: "Enripiado de calles"
} as const;
export type LandingService = keyof typeof landingServices;
// Grupo del catálogo de la landing por estado (contrato v1.1 §3.1).
export const statusGroups: Record<CommercialStatus, string> = {
  IN_WORKS: "Proyectos en obra", ON_SALE: "Proyectos en venta con escritura y posesión", OFF_PLAN: "Proyectos Huasi",
  FOR_RENT: "Proyectos en alquiler", FUTURE: "Proyectos futuros", SOLD_OUT: "Proyectos vendidos completamente"
};
// Servicios básicos de todo loteo (contrato v1.1 §3.3).
export const basicServices: LandingService[] = ["ELECTRICITY", "DRINKING_WATER", "STREET_OPENING", "CURB"];

export function composeStatusLabel(status: CommercialStatus | null | undefined, detail: string | null | undefined) {
  return status ? `${commercialStatuses[status]}${detail ? ` · ${detail}` : ""}` : null;
}

export function lotSizeLabel(size: { from_m2: number | null; to_m2: number | null } | null | undefined) {
  if (!size?.from_m2) return null;
  return size.to_m2 ? `Lotes de ${size.from_m2} a ${size.to_m2} m²` : `Lotes desde ${size.from_m2} m²`;
}

// Acepta "lat, lng" tal como lo copia Google Maps. undefined = texto incompleto o inválido.
export function parseCoordinates(text: string): { lat: number; lng: number } | null | undefined {
  if (!text.trim()) return null;
  const match = text.trim().match(/^(-?\d+(?:[.,]\d+)?)\s*[,;\s]\s*(-?\d+(?:[.,]\d+)?)$/);
  if (!match) return undefined;
  const [lat, lng] = [match[1], match[2]].map((value) => Number(value.replace(",", ".")));
  return Math.abs(lat) <= 90 && Math.abs(lng) <= 180 ? { lat, lng } : undefined;
}

// Mismos hosts que valida la API (ProjectLanding::validate); la API sigue siendo la autoridad.
export function isGoogleMapsUrl(value: string) {
  try {
    const url = new URL(value);
    const host = url.hostname.toLowerCase();
    const mapsPath = url.pathname === "/maps" || url.pathname.startsWith("/maps/");
    return url.protocol === "https:" && (["maps.app.goo.gl", "maps.google.com"].includes(host)
      || (["goo.gl", "google.com", "www.google.com", "google.com.ar", "www.google.com.ar"].includes(host) && mapsPath));
  } catch { return false; }
}
export type ProjectOption = {
  public_id: string;
  name: string;
  can_edit: boolean;
  can_publish: boolean;
  slug?: string;
  is_visible?: boolean;
  sort_order?: number;
  summary?: string;
  description?: string;
  category?: "HUASI" | "LAND_DEVELOPMENT" | "COMMERCIAL";
  status_label?: string | null;
  commercial_status?: CommercialStatus | null;
  status_detail?: string | null;
  slogan?: string | null;
  lot_size?: LandingProject["lot_size"];
  services?: LandingService[];
  key_fact?: string | null;
  maps_url?: string | null;
  is_featured?: boolean;
  featured_order?: number;
  location?: { city: string; province: string; address: string | null };
  cover?: LandingImage | null;
  logo?: { url: string; alt: string } | null;
  gallery?: LandingImage[];
  features?: string[];
  /** EVP-338: true si hay un borrador guardado sin publicar. APIs anteriores no lo envían. */
  has_draft?: boolean;
};

export type LandingVideo = { title: string; url: string; poster: string; duration_seconds: number };

export type LandingProject = {
  public_id: string; slug: string; name: string; summary: string; description: string;
  category: "HUASI" | "LAND_DEVELOPMENT" | "COMMERCIAL";
  location: { city: string; province: string; address: string | null };
  status_label: string | null; is_visible: boolean; is_featured: boolean;
  slogan: string | null; commercial_status: CommercialStatus | null; status_detail: string | null;
  lot_size: { from_m2: number | null; to_m2: number | null } | null;
  services: LandingService[]; key_fact: string | null; maps_url: string | null;
  coordinates: { lat: number | null; lng: number | null } | null;
  sort_order: number; featured_order: number; cover: LandingImage | null;
  logo: { url: string; alt: string } | null; gallery: LandingImage[];
  features: string[]; documents: { title: string; url: string }[]; updated_at: string | null;
  videos?: LandingVideo[];
};

export function landingPayload(project: LandingProject) {
  const { public_id, updated_at, ...payload } = project;
  void public_id; void updated_at;
  return payload;
}

// EVP-341: borrador, publicación y versiones (contrato EVP-337 §1, implementado en EVP-338).
// Si la API todavía no tiene esas rutas (404/405), se usa el PUT actual, que guarda y publica directo.
export type LandingPayload = ReturnType<typeof landingPayload>;
export type LandingMeta = { has_draft: boolean; draft_updated_at: string | null; published_version: number; first_published_at: string | null };
export type LandingVersion = { version_no: number; published_at: string; published_by: { name: string } | null };
export type LandingEditorData = { data: LandingProject; assets: LandingAsset[]; draft?: LandingPayload | null; meta?: LandingMeta };
type DraftResult = { legacy: boolean; draft: LandingPayload | null; meta: LandingMeta | null; data?: LandingProject };

const landingPath = (projectId: string) => `/api/v1/admin/projects/${encodeURIComponent(projectId)}/landing`;

function isMissingRoute(reason: unknown) {
  const status = (reason as { status?: unknown } | null)?.status;
  return status === 404 || status === 405;
}

async function legacyPut(projectId: string, payload: LandingPayload): Promise<DraftResult> {
  const { data } = await apiFetch<{ data: LandingProject }>(landingPath(projectId), { method: "PUT", body: JSON.stringify(payload) });
  return { legacy: true, draft: null, meta: null, data };
}

export function loadLandingEditor(projectId: string, signal?: AbortSignal) {
  return apiFetch<LandingEditorData>(landingPath(projectId), { signal });
}

/** Lo que se edita: el borrador si existe, si no lo publicado. */
export function editableProject({ data, draft }: Pick<LandingEditorData, "data" | "draft">): LandingProject {
  return draft ? { ...data, ...draft } : data;
}

export async function saveDraft(projectId: string, payload: LandingPayload): Promise<DraftResult> {
  try {
    const result = await apiFetch<{ draft: LandingPayload; meta: LandingMeta }>(`${landingPath(projectId)}/draft`, { method: "PUT", body: JSON.stringify(payload) });
    return { legacy: false, draft: result.draft, meta: result.meta };
  } catch (reason) {
    if (isMissingRoute(reason)) return legacyPut(projectId, payload);
    throw reason;
  }
}

export async function discardDraft(projectId: string): Promise<{ legacy: boolean }> {
  try {
    await apiFetch(`${landingPath(projectId)}/draft`, { method: "DELETE" });
    return { legacy: false };
  } catch (reason) {
    if (isMissingRoute(reason)) return { legacy: true };
    throw reason;
  }
}

/** Publica el borrador guardado. Con la API anterior publica `payload` con el PUT. */
export async function publish(projectId: string, payload: LandingPayload): Promise<DraftResult> {
  try {
    const result = await apiFetch<{ data?: LandingProject; meta?: LandingMeta } | null>(`${landingPath(projectId)}/publish`, { method: "POST" });
    return { legacy: false, draft: null, meta: result?.meta ?? null, data: result?.data };
  } catch (reason) {
    if (isMissingRoute(reason)) return legacyPut(projectId, payload);
    throw reason;
  }
}

export async function listVersions(projectId: string): Promise<{ legacy: boolean; versions: LandingVersion[] }> {
  try {
    const { data } = await apiFetch<{ data: LandingVersion[] }>(`${landingPath(projectId)}/versions`);
    return { legacy: false, versions: data };
  } catch (reason) {
    if (isMissingRoute(reason)) return { legacy: true, versions: [] };
    throw reason;
  }
}

export async function restoreVersion(projectId: string, versionNo: number): Promise<DraftResult> {
  const result = await apiFetch<{ draft: LandingPayload; meta: LandingMeta }>(`${landingPath(projectId)}/versions/${versionNo}/restore`, { method: "POST" });
  return { legacy: false, draft: result.draft, meta: result.meta };
}

type UploadRule = { types: string[]; maxMb: number; error: string; timeoutMs: number };
const materialRule: UploadRule = {
  types: ["image/jpeg", "image/png", "image/webp", "image/avif", "application/pdf"], maxMb: 15,
  error: "Elegí una imagen JPEG, PNG, WebP, AVIF o un PDF de hasta 15 MB.", timeoutMs: 120_000,
};
/** EVP-360: videos y placas de Promociones. El enlace de subida de la API vence a los 15 minutos. */
const promotionError = "Elegí un video MP4 de hasta 100 MB o una imagen JPEG, PNG o WebP de hasta 15 MB.";
export const reelRule: UploadRule = { types: ["video/mp4"], maxMb: 100, error: promotionError, timeoutMs: 840_000 };
export const placaRule: UploadRule = { types: ["image/jpeg", "image/png", "image/webp"], maxMb: 15, error: promotionError, timeoutMs: 120_000 };

export async function uploadLandingAsset(projectId: string, file: File, rule: UploadRule = materialRule) {
  if (!rule.types.includes(file.type) || file.size < 1 || file.size > rule.maxMb * 1024 * 1024) throw new Error(rule.error);
  const { data: ticket } = await apiFetch<{ data: { upload_url: string; public_url: string; upload_token: string; headers: Record<string, string | string[]> } }>(`/api/v1/admin/projects/${projectId}/landing/media/upload-url`, { method: "POST", body: JSON.stringify({ filename: file.name, mime_type: file.type, file_size: file.size }) });
  const headers = new Headers();
  Object.entries(ticket.headers).forEach(([key, value]) => { if (!["host", "content-length"].includes(key.toLowerCase())) headers.set(key, Array.isArray(value) ? value.join(", ") : value); });
  let response: Response;
  try {
    response = await fetch(ticket.upload_url, { method: "PUT", headers, body: file, credentials: "omit", signal: AbortSignal.timeout(rule.timeoutMs) });
  } catch {
    throw new Error("No se pudo enviar el archivo a R2. Revisá tu conexión y la configuración CORS del almacenamiento.");
  }
  if (!response.ok) throw new Error("R2 rechazó la carga. Reintentá o revisá la configuración de almacenamiento.");
  return { projectId, url: ticket.public_url, mime_type: file.type, title: file.name.replace(/<[^>]*>/g, "").slice(0, 160) || "Archivo", upload_token: ticket.upload_token };
}
