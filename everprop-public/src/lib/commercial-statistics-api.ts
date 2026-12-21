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
export type MonthlyStatisticsRow = {
  id: string | null;
  name: string;
  values: (number | null)[];
  total: number;
};
export type MonthlyStatisticsMatrix = {
  rows: MonthlyStatisticsRow[];
  totals: (number | null)[];
  total: number;
};
export type CommercialStatisticsTable = {
  months: string[];
  from: string;
  to: string;
  portfolio_available: boolean;
  operations_by_project: MonthlyStatisticsMatrix;
  operations_by_advisor: MonthlyStatisticsMatrix;
  new_leads_by_advisor: MonthlyStatisticsMatrix;
  new_leads_by_project: MonthlyStatisticsMatrix;
  portfolio_by_advisor: MonthlyStatisticsMatrix;
  interviews: (number | null)[];
  whatsapp: (number | null)[];
};
export type CommercialStatistics = {
  total: CommercialMetrics;
  has_simulated_data: boolean;
  series: { date: string; leads: number; period_won: number }[];
  advisors: (CommercialMetrics & { id: string | null; name: string })[];
  advisor_options: { id: string; name: string }[];
  project_options?: { id: string; name: string }[];
  stage_options?: { code: string; name: string; category: string }[];
  source_options?: StatisticsSource[];
  current?: CurrentPortfolioSnapshot;
  table?: CommercialStatisticsTable;
  all_time?: boolean;
  from: string; to: string; timezone: string;
};
/** EVP-304: an origin with leads in the tenant; `group` gathers the ones chosen together ("Redes sociales"). */
export type StatisticsSource = { code: string; name: string; group: string | null };
export type StatisticsProjectSelection = { projectIds: string[]; withoutProject: boolean };
export const MAX_STATISTICS_PROJECTS = 50;

export function readStatisticsProjects(params: Pick<URLSearchParams, "get" | "getAll">): StatisticsProjectSelection {
  const ids = params.getAll("project_ids[]");
  const legacyId = params.get("project_id");
  if (legacyId) ids.push(legacyId);
  return {
    projectIds: [...new Set(ids.filter(Boolean))],
    withoutProject: params.get("without_project") === "1",
  };
}

export function writeStatisticsProjects(params: URLSearchParams, selection: StatisticsProjectSelection) {
  params.delete("project_id");
  params.delete("project_ids[]");
  params.delete("without_project");
  for (const id of selection.projectIds) params.append("project_ids[]", id);
  if (selection.withoutProject) params.set("without_project", "1");
}

export const readStatisticsSources = (params: Pick<URLSearchParams, "getAll">) => [...new Set(params.getAll("source_channels[]").filter(Boolean))];

export function writeStatisticsSources(params: URLSearchParams, sources: string[]) {
  params.delete("source_channels[]");
  for (const source of sources) params.append("source_channels[]", source);
}

export function loadCommercialStatistics(
  filters: { from: string; to: string; advisor: string; projectId?: string; stage?: string; allTime?: boolean; includeTable?: boolean; sources?: string[] } & Partial<StatisticsProjectSelection>,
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
  writeStatisticsProjects(params, { projectIds: filters.projectIds ?? [], withoutProject: !!filters.withoutProject });
  if (filters.projectId) params.set("project_id", filters.projectId);
  if (filters.stage) params.set("stage", filters.stage);
  writeStatisticsSources(params, filters.sources ?? []);
  if (filters.includeTable) params.set("include_table", "1");
  return apiFetch<{ data: CommercialStatistics }>(`/api/v1/admin/commercial-statistics?${params}`, { signal });
}
