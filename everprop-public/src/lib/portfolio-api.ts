import { apiFetch } from "@/lib/everprop-api";
import { isMockDataMode } from "@/lib/data-mode";
// ponytail: static on purpose, so list badges render synchronously; the fictional sample (a few rows) ships in the
// production bundle, as admin-sample already does. Upgrade: dynamic import loaded once on mount in mock mode.
import * as sample from "@/data/portfolio-sample";

// EVP-232: shapes from the portfolio API contract published in EVP-157 (v1, 2026-12-09).
export type PortfolioStatus = "ACTIVE" | "EXPIRING" | "EXPIRED";
export type PortfolioBadge = { holder_id: string; holder_name: string; status: PortfolioStatus; expires_at: string };
export type PortfolioEntry = {
  lead_id: string;
  lead_name: string;
  holder: { id: string; name: string };
  status: PortfolioStatus;
  added_at: string;
  expires_at: string;
  business_days_left: number;
  last_follow_up_at: string | null;
  follow_ups_in_window: number;
  projects: { id: string; name: string }[];
};
export type PortfolioCounts = { active: number; expiring: number; expired: number };
export type PortfolioList = {
  data: PortfolioEntry[];
  meta: { next_page: number | null; totals: PortfolioCounts; by_advisor: ({ id: string; name: string } & PortfolioCounts)[] | null; projects: { id: string; name: string }[] };
};
/** EVP-302: option for leads without any project of interest, next to the project ids in `projects`. */
export const WITHOUT_PROJECT = "none";
export type PortfolioFilters = { advisor: string; status: PortfolioStatus[]; page: number; projects?: string[] };

export const PORTFOLIO_STATUS: Record<PortfolioStatus, { label: string; tone: string }> = {
  ACTIVE: { label: "Vigente", tone: "stats-tone-mint" },
  EXPIRING: { label: "Por vencer", tone: "stats-tone-sun" },
  EXPIRED: { label: "Caída", tone: "stats-tone-rose" },
};

export function loadPortfolio(filters: PortfolioFilters, signal?: AbortSignal): Promise<PortfolioList> {
  if (isMockDataMode) return Promise.resolve(sample.loadSamplePortfolio(filters));
  const params = new URLSearchParams({ status: filters.status.join(","), page: String(filters.page) });
  if (filters.advisor) params.set("advisor", filters.advisor);
  for (const id of filters.projects ?? []) {
    if (id === WITHOUT_PROJECT) params.set("without_project", "1");
    else params.append("project_id[]", id);
  }
  return apiFetch<PortfolioList>(`/api/v1/admin/portfolio?${params}`, { signal });
}

// en-GB keeps both digits (es-AR drops the leading zero): dd/mm as the contract texts say.
const dayMonth = new Intl.DateTimeFormat("en-GB", { timeZone: "America/Argentina/Buenos_Aires", day: "2-digit", month: "2-digit" });
export const formatPortfolioDate = (iso: string) => dayMonth.format(new Date(iso));

export function portfolioExpiryText(entry: Pick<PortfolioEntry, "status" | "expires_at" | "business_days_left">) {
  if (entry.status === "EXPIRED") return `Venció el ${formatPortfolioDate(entry.expires_at)}`;
  const days = entry.business_days_left;
  return `${formatPortfolioDate(entry.expires_at)} · ${days === 0 ? "vence hoy" : count(days, "día hábil", "días hábiles")}`;
}

export type PortfolioSettings = { min_follow_ups: number; window_business_days: number; protection_business_days: number };
/** Contract ranges for PUT; the API answers 422 outside them. */
export const PORTFOLIO_SETTING_LIMITS: Record<keyof PortfolioSettings, [number, number]> = {
  min_follow_ups: [1, 10], window_business_days: [1, 60], protection_business_days: [1, 60],
};
const settingsPath = "/api/v1/admin/portfolio-settings";

export async function loadPortfolioSettings(): Promise<PortfolioSettings> {
  if (isMockDataMode) return sample.loadSamplePortfolioSettings();
  return (await apiFetch<{ data: PortfolioSettings }>(settingsPath)).data;
}

export async function savePortfolioSettings(next: PortfolioSettings): Promise<PortfolioSettings> {
  if (isMockDataMode) return sample.saveSamplePortfolioSettings(next);
  return (await apiFetch<{ data: PortfolioSettings }>(settingsPath, { method: "PUT", body: JSON.stringify(next) })).data;
}

/** Only tenant admins and sales managers change the rule; the API answers 403 to anyone else. */
export function canEditPortfolioSettings(user: { source?: string; apiRole?: string; role?: string } | null | undefined) {
  return user?.source === "api" ? ["TENANT_ADMIN", "SALES_MANAGER"].includes(user.apiRole || "") : user?.role === "ADMIN";
}

/** Who can open the portfolio and who sees the whole team; the API enforces the same rule (EVP-157). */
export function portfolioAccess(user: { source?: string; apiRole?: string; role?: string } | null | undefined) {
  const role = user?.source === "api" ? user.apiRole || "" : user?.role || "";
  const seesTeam = isMockDataMode ? role === "ADMIN" : ["TENANT_ADMIN", "SALES_MANAGER", "READ_ONLY"].includes(role);
  const allowed = seesTeam || (isMockDataMode ? role === "ADVISOR" : role === "SALES_ADVISOR");
  return { allowed, seesTeam };
}

export type PortfolioEligibilityReason = "ALREADY_IN_PORTFOLIO" | "LEAD_CLOSED" | "LEAD_UNASSIGNED" | "NOT_YOUR_LEAD" | "NOT_ENOUGH_FOLLOW_UPS";
export type PortfolioEligibility = {
  eligible: boolean;
  reason: PortfolioEligibilityReason | null;
  follow_ups_in_window: number;
  required: number;
  window_business_days: number;
  missing: number;
};
export type LeadPortfolio = { entry: PortfolioEntry | null; eligibility: PortfolioEligibility; can_add: boolean; can_remove: boolean };
/** Only mock mode reads this; the API resolves actor, holder, stage and follow-ups on the server. */
export type SampleLeadContext = { actorId: string; seesTeam: boolean; leadName: string; agentId?: string; agentName?: string; closed: boolean; followUpDates: string[] };

const leadPortfolioPath = (leadId: string) => `/api/v1/admin/leads/${encodeURIComponent(leadId)}/portfolio`;

export async function loadLeadPortfolio(leadId: string, context: SampleLeadContext, signal?: AbortSignal): Promise<LeadPortfolio> {
  if (isMockDataMode) return sample.loadSampleLeadPortfolio(leadId, context);
  return (await apiFetch<{ data: LeadPortfolio }>(leadPortfolioPath(leadId), { signal })).data;
}

/**
 * A retry reuses the key only when the first try may have reached the server: network or timeout (0), 408, 429, 5xx.
 * A definitive 4xx (not eligible, 403, 409) gets a fresh key, or a replayed error would block a later valid add.
 */
export const keepsIdempotencyKey = (status: number) => status === 0 || status === 408 || status === 429 || status >= 500;

/** The caller reuses the key on retries of the same click, so a double submit never adds twice. */
export async function addLeadToPortfolio(leadId: string, idempotencyKey: string, context: SampleLeadContext) {
  if (isMockDataMode) return sample.addSampleLeadToPortfolio(leadId, context);
  await apiFetch(leadPortfolioPath(leadId), { method: "POST", headers: { "Idempotency-Key": idempotencyKey } });
}

export async function removeLeadFromPortfolio(leadId: string) {
  if (isMockDataMode) return sample.removeSampleLeadFromPortfolio(leadId);
  await apiFetch(leadPortfolioPath(leadId), { method: "DELETE" });
}

function count(n: number, one: string, many: string) {
  return `${n} ${n === 1 ? one : many}`;
}

/** Texts use the configured N and D that the API returns, never hardcoded defaults. */
export function portfolioEligibilityText(eligibility: PortfolioEligibility) {
  const window = `los últimos ${count(eligibility.window_business_days, "día hábil", "días hábiles")}`;
  switch (eligibility.reason) {
    case null: return `Cumple la condición: ${count(eligibility.follow_ups_in_window, "seguimiento", "seguimientos")} en ${window}.`;
    case "ALREADY_IN_PORTFOLIO": return "Ya está en cartera.";
    case "LEAD_CLOSED": return "El lead está cerrado o descartado: no se puede agregar a cartera.";
    case "LEAD_UNASSIGNED": return "Asigná un asesor para poder agregarlo a cartera.";
    case "NOT_YOUR_LEAD": return "Solo el asesor asignado puede agregarlo a su cartera.";
    case "NOT_ENOUGH_FOLLOW_UPS": return `${eligibility.missing === 1 ? "Falta" : "Faltan"} ${count(eligibility.missing, "seguimiento", "seguimientos")} en ${window} para agregarlo.`;
  }
}

/** "En cartera de X · vence dd/mm", or the fallen state, for the lead header, table, cards and warnings. */
export function portfolioBadgeText({ holder_name, status, expires_at }: PortfolioBadge) {
  const date = formatPortfolioDate(expires_at);
  if (status === "EXPIRED") return `Cartera caída el ${date}`;
  return `En cartera de ${holder_name} · ${status === "EXPIRING" ? "por vencer el" : "vence"} ${date}`;
}

export const toPortfolioBadge = (entry: PortfolioEntry): PortfolioBadge => ({ holder_id: entry.holder.id, holder_name: entry.holder.name, status: entry.status, expires_at: entry.expires_at });

/** Badge for lists: the leads API embeds it; mock mode reads the sample portfolio. */
export const leadPortfolioBadge = (lead: { id: string; portfolio?: PortfolioBadge | null }) =>
  isMockDataMode ? sample.samplePortfolioBadge(lead.id) : lead.portfolio ?? null;
