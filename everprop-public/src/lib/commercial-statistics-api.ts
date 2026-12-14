import { apiFetch } from "@/lib/everprop-api";

export type CommercialMetrics = {
  simulated_leads: number; leads: number; active: number; won: number; lost: number; in_portfolio: number | null; attended: number;
  period_won: number; undated_won: number; current_active?: number; conversations: number; answered: number; resolved: number;
  conversion: number | null; close_rate: number | null;
  response_minutes: number | null; resolution_minutes: number | null;
};
export type CurrentPortfolioStage = { code: string; name: string; category: string; count: number; contacted: number };
export type CurrentPortfolioAdvisor = {
  id: string | null; name: string; total_leads: number; active: number; active_contacted: number; won: number; lost: number;
};
export type CurrentPortfolioSnapshot = {
  total_leads: number; active: number; active_contacted: number; won: number; lost: number;
  by_stage: CurrentPortfolioStage[];
  by_advisor: CurrentPortfolioAdvisor[];
};
export type CommercialStatistics = {
  total: CommercialMetrics;
  has_simulated_data: boolean;
  series: { date: string; leads: number; period_won: number }[];
  advisors: (CommercialMetrics & { id: string | null; name: string })[];
  advisor_options: { id: string; name: string }[];
  project_options?: { id: string; name: string }[];
  stage_options?: { code: string; name: string; category: string }[];
  current?: CurrentPortfolioSnapshot;
  all_time?: boolean;
  from: string; to: string; timezone: string;
};
export function loadCommercialStatistics(
  filters: { from: string; to: string; advisor: string; projectId: string; stage: string; allTime?: boolean },
  signal: AbortSignal,
) {
  const params = new URLSearchParams();
  if (filters.allTime) {
    params.set("all_time", "1");
  } else {
    params.set("from", filters.from);
    params.set("to", filters.to);
  }
  if (filters.advisor) params.set("advisor", filters.advisor);
  if (filters.projectId) params.set("project_id", filters.projectId);
  if (filters.stage) params.set("stage", filters.stage);
  return apiFetch<{ data: CommercialStatistics }>(`/api/v1/admin/commercial-statistics?${params}`, { signal });
}
