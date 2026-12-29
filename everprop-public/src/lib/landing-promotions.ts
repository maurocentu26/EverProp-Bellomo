import { apiFetch } from "@/lib/everprop-api";
import { reelRule, uploadLandingAsset, type LandingAsset } from "@/lib/project-landing";

// EVP-360: reels del emergente de la landing. La lista es corta y ordenada: siempre se guarda entera.
export const MAX_PROMOTIONS = 3;

export type Promotion = {
  project_public_id: string;
  project_name: string;
  /** false si el proyecto está oculto o eliminado: la landing no muestra su promoción. */
  project_visible: boolean;
  video_url: string;
  is_active: boolean;
};
export type PromotionInput = Pick<Promotion, "project_public_id" | "video_url" | "is_active">;

const path = "/api/v1/admin/web/promotions";

export async function loadPromotions(signal?: AbortSignal) {
  return (await apiFetch<{ data: Promotion[] }>(path, { signal })).data;
}

export async function savePromotions(promotions: PromotionInput[]) {
  const body = { promotions: promotions.map(({ project_public_id, video_url, is_active }) => ({ project_public_id, video_url, is_active })) };
  return (await apiFetch<{ data: Promotion[] }>(path, { method: "PUT", body: JSON.stringify(body) })).data;
}

/** Sube el video a Cloudflare R2 y lo registra en el proyecto. Devuelve su URL pública. */
export async function uploadReel(projectId: string, file: File) {
  const { projectId: target, ...payload } = await uploadLandingAsset(projectId, file, reelRule);
  const { data } = await apiFetch<{ data: LandingAsset }>(`/api/v1/admin/projects/${target}/landing/media/confirm`,
    { method: "POST", body: JSON.stringify(payload), signal: AbortSignal.timeout(120_000) });
  return data.url;
}

export function movePromotion<T>(list: T[], from: number, to: number): T[] {
  if (to < 0 || to >= list.length) return list;
  const next = [...list];
  next.splice(to, 0, ...next.splice(from, 1));
  return next;
}
