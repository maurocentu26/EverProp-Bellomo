import { apiFetch } from "@/lib/everprop-api";

export type ExpiringPortfolio = {
  lead_id: string;
  lead_name: string;
  holder: { id: string; name: string };
  expires_at: string;
};

export async function loadExpiringPortfolio(): Promise<ExpiringPortfolio[]> {
  const entries: ExpiringPortfolio[] = [];
  let page: number | null = 1;
  while (page !== null) {
    const response: { data: ExpiringPortfolio[]; meta: { next_page: number | null } } = await apiFetch(`/api/v1/admin/portfolio?status=EXPIRING&page=${page}`);
    entries.push(...response.data);
    const next: number | null = response.meta.next_page;
    if (next !== null && (!Number.isInteger(next) || next <= page)) throw new Error("La cartera devolvió una página inválida.");
    page = next;
  }
  return entries;
}
