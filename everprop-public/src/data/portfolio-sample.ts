import type { LeadPortfolio, PortfolioBadge, PortfolioCounts, PortfolioEntry, PortfolioFilters, PortfolioList, PortfolioSettings, PortfolioStatus, SampleLeadContext } from "@/lib/portfolio-api";

// EVP-232: mock-mode portfolio. Holders are the mock advisors (auth-sample) and leads are admin-sample ids,
// so the session filter and the links to the lead work in preview.
const settings: PortfolioSettings = { min_follow_ups: 2, window_business_days: 10, protection_business_days: 10 };
export const loadSamplePortfolioSettings = (): PortfolioSettings => ({ ...settings });
export const saveSamplePortfolioSettings = (next: PortfolioSettings) => (Object.assign(settings, next), { ...settings });
const holders = { lucas: { id: "usr-sales", name: "Lucas Albarracín" }, valentina: { id: "usr-sales-2", name: "Valentina Morales" } };
const rows: [string, string, keyof typeof holders, number, string[]][] = [
  ["l3", "Gonzalo Argañaraz", "lucas", 8, ["Loteo San Pablo"]],
  ["l8", "Romina Gutiérrez", "lucas", 1, ["Valle Verde"]],
  ["l6", "Facundo Carrillo", "lucas", 6, ["Loteo San Pablo"]],
  ["l5", "Arq. Jorge Bustos (Martín Fierro S.R.L.)", "lucas", -3, ["Valle Verde", "La Arbolada 2"]],
  ["l4", "Carlos & Viviana Pereyra", "valentina", 9, ["Valle Verde"]],
  ["l9", "Estudio Jurídico Morales & Asoc.", "valentina", 2, []],
  ["l7", "Ing. Fernando Quispe", "valentina", -1, ["Edificio Wasi"]],
];
// Follow-ups registered before the preview started: Esteban (l1) meets the condition, Mariana (l2) is one short.
const seededFollowUps: Record<string, number> = { l1: 2, l2: 1 };

const argentinaDay = new Intl.DateTimeFormat("en-CA", { timeZone: "America/Argentina/Buenos_Aires", year: "numeric", month: "2-digit", day: "2-digit" });
const dayOf = (value: string | Date) => argentinaDay.format(new Date(value));
const today = () => dayOf(new Date());
const isBusinessDay = (day: Date) => day.getUTCDay() % 6 !== 0;
// Business days are Monday to Friday; holidays count as business days (EVP-157, criterion 10).
function shiftBusinessDays(date: string, days: number) {
  const day = new Date(`${date}T12:00:00Z`);
  for (let left = Math.abs(days); left > 0;) {
    day.setUTCDate(day.getUTCDate() + Math.sign(days));
    if (isBusinessDay(day)) left--;
  }
  return day.toISOString().slice(0, 10);
}
function businessDaysUntil(date: string) {
  let days = 0;
  for (const day = new Date(`${today()}T12:00:00Z`); day.toISOString().slice(0, 10) < date;) {
    day.setUTCDate(day.getUTCDate() + 1);
    if (isBusinessDay(day)) days++;
  }
  return days;
}
// End of that day in Argentina (UTC-3), as the API returns it.
const endOfDay = (date: string) => new Date(`${date}T23:59:59.999-03:00`).toISOString();

/** Protection runs P business days from the last follow-up; status follows the days left. */
function protect(base: Omit<PortfolioEntry, "status" | "expires_at" | "business_days_left">, lastFollowUpAt: string): PortfolioEntry {
  const expires = shiftBusinessDays(dayOf(lastFollowUpAt), settings.protection_business_days);
  const fallen = expires < today();
  const daysLeft = fallen ? 0 : businessDaysUntil(expires);
  const status: PortfolioStatus = fallen ? "EXPIRED" : daysLeft <= 3 ? "EXPIRING" : "ACTIVE";
  return { ...base, last_follow_up_at: lastFollowUpAt, expires_at: endOfDay(expires), business_days_left: daysLeft, status };
}

function seed([leadId, name, holder, daysLeft, projects]: (typeof rows)[number]): PortfolioEntry {
  const lastFollowUp = shiftBusinessDays(shiftBusinessDays(today(), daysLeft), -settings.protection_business_days);
  return protect({
    lead_id: leadId, lead_name: name, holder: holders[holder],
    added_at: new Date(`${shiftBusinessDays(lastFollowUp, -1)}T13:00:00Z`).toISOString(),
    last_follow_up_at: null,
    follow_ups_in_window: daysLeft < 0 ? 0 : 2 + (daysLeft % 2),
    projects: projects.map(project => ({ id: `project-${project}`, name: project })),
  }, new Date(`${lastFollowUp}T15:30:00Z`).toISOString());
}

// ponytail: in-memory store, so adds and removals survive client navigation but reset on a full reload.
let store: Map<string, PortfolioEntry> | null = null;
const entries = () => (store ??= new Map(rows.map(row => [row[0], seed(row)])));

const count = (list: PortfolioEntry[]): PortfolioCounts => ({
  active: list.filter(item => item.status === "ACTIVE").length,
  expiring: list.filter(item => item.status === "EXPIRING").length,
  expired: list.filter(item => item.status === "EXPIRED").length,
});

/** `advisor` empty = team view (admin); the page passes the mock advisor's own id, as the API forces it. */
export function loadSamplePortfolio(filters: PortfolioFilters): PortfolioList {
  const all = [...entries().values()];
  const own = all.filter(item => !filters.advisor || item.holder.id === filters.advisor);
  // "none" is WITHOUT_PROJECT; the value import would be circular with portfolio-api.
  const wanted = filters.projects ?? [];
  const inProject = (item: PortfolioEntry) => !wanted.length || (item.projects.length ? item.projects.some(project => wanted.includes(project.id)) : wanted.includes("none"));
  const scoped = own.filter(inProject);
  const team = Object.values(holders).map(holder => ({ ...holder, ...count(all.filter(item => item.holder.id === holder.id && inProject(item))) }));
  const projects = [...new Map(own.flatMap(item => item.projects).map(project => [project.id, project])).values()].sort((a, b) => a.name.localeCompare(b.name, "es"));
  return {
    data: scoped.filter(item => filters.status.includes(item.status)).sort((a, b) => a.expires_at.localeCompare(b.expires_at)),
    meta: { next_page: null, totals: count(scoped), by_advisor: team, projects },
  };
}

/** Applies what the API does on read: reassignment moves the entry and a newer follow-up renews it. */
function current(leadId: string, context: SampleLeadContext) {
  let entry = entries().get(leadId);
  if (!entry || entry.status === "EXPIRED") return entry ?? null;
  if (context.agentId) entry = { ...entry, holder: { id: context.agentId, name: context.agentName || entry.holder.name } };
  const last = context.followUpDates.reduce((latest, date) => (date > latest ? date : latest), entry.last_follow_up_at || "");
  if (last !== entry.last_follow_up_at) entry = protect({ ...entry, follow_ups_in_window: entry.follow_ups_in_window + 1 }, last);
  entries().set(leadId, entry);
  return entry;
}

export function loadSampleLeadPortfolio(leadId: string, context: SampleLeadContext): LeadPortfolio {
  const entry = current(leadId, context);
  const windowStart = shiftBusinessDays(today(), -settings.window_business_days);
  const inWindow = (seededFollowUps[leadId] ?? 0) + context.followUpDates.filter(date => dayOf(date) >= windowStart).length;
  const missing = Math.max(settings.min_follow_ups - inWindow, 0);
  // Contract: only the assigned advisor adds; the holder, admin or manager can remove.
  const assigned = !!context.agentId && context.agentId === context.actorId;
  const reason = entry && entry.status !== "EXPIRED" ? "ALREADY_IN_PORTFOLIO"
    : context.closed ? "LEAD_CLOSED"
    : !context.agentId ? "LEAD_UNASSIGNED"
    : !assigned ? "NOT_YOUR_LEAD"
    : missing > 0 ? "NOT_ENOUGH_FOLLOW_UPS"
    : null;
  return {
    entry,
    eligibility: { eligible: reason === null, reason, follow_ups_in_window: inWindow, required: settings.min_follow_ups, window_business_days: settings.window_business_days, missing },
    can_add: assigned,
    can_remove: (assigned || context.seesTeam) && !!entry && entry.status !== "EXPIRED",
  };
}

export function addSampleLeadToPortfolio(leadId: string, context: SampleLeadContext) {
  const { eligibility } = loadSampleLeadPortfolio(leadId, context);
  if (eligibility.reason === "ALREADY_IN_PORTFOLIO") return;
  if (!eligibility.eligible) throw new Error("El lead no cumple la condición para entrar en cartera.");
  const now = new Date().toISOString();
  const last = context.followUpDates.reduce((latest, date) => (date > latest ? date : latest), "") || now;
  entries().set(leadId, protect({
    lead_id: leadId, lead_name: context.leadName, holder: { id: context.agentId!, name: context.agentName || "Asesor asignado" },
    added_at: now, last_follow_up_at: null, follow_ups_in_window: eligibility.follow_ups_in_window, projects: [],
  }, last));
}

export function removeSampleLeadFromPortfolio(leadId: string) {
  entries().delete(leadId);
}

export function samplePortfolioBadge(leadId: string): PortfolioBadge | null {
  const entry = entries().get(leadId);
  return entry ? { holder_id: entry.holder.id, holder_name: entry.holder.name, status: entry.status, expires_at: entry.expires_at } : null;
}
