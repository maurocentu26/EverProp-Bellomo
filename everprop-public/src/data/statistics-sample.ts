import type {
  CommercialMetrics,
  CommercialStatistics,
  CurrentPortfolioAdvisor,
  CurrentPortfolioStage,
  MonthlyStatisticsMatrix,
  MonthlyStatisticsRow,
  StatisticsProjectSelection,
  StatisticsSource,
} from "@/lib/commercial-statistics-api";

const advisorOptions = [
  { id: "stats-sofia", name: "Sofía Ríos" },
  { id: "stats-marcos", name: "Marcos Villalba" },
  { id: "stats-lucia", name: "Lucía Fernández" },
];
const projectOptions = [
  { id: "stats-colinas-2", name: "Colinas 2" },
  { id: "stats-loteo-san-pablo", name: "Loteo San Pablo" },
  { id: "stats-edificio-wasi", name: "Edificio Wasi" },
];
const withoutProjectBucket = projectOptions.length;
const multipleProjectsBucket = withoutProjectBucket + 1;
const projectBuckets = [
  ...projectOptions,
  { id: null, name: "Sin proyecto" },
  { id: "multiple", name: "Varios proyectos" },
];
const stageOptions = [
  { code: "NEW", name: "Nuevo", category: "OPEN" },
  { code: "CONTACTED", name: "Contactado", category: "OPEN" },
  { code: "QUALIFIED", name: "Calificado", category: "OPEN" },
  { code: "VISIT_SCHEDULED", name: "Visita agendada", category: "OPEN" },
  { code: "NEGOTIATION", name: "Negociación", category: "OPEN" },
  { code: "WON", name: "Ganado", category: "WON" },
  { code: "LOST", name: "Descartado", category: "LOST" },
];

const sourceOptions: StatisticsSource[] = [
  { code: "WHATSAPP", name: "WhatsApp", group: "Redes sociales" },
  { code: "INSTAGRAM", name: "Instagram", group: "Redes sociales" },
  { code: "WEB_FORM", name: "Formulario web", group: "Web" },
  { code: "WEB_CHAT", name: "Chat web", group: "Web" },
  { code: "PORTAL", name: "Portales", group: null },
  { code: "WALK_IN", name: "Presencial", group: null },
  { code: "MANUAL", name: "Carga manual", group: null },
];

// A fixed 90-day window relative to today keeps previews useful as the calendar changes.
export function loadSampleCommercialStatistics(filters: {
  from: string; to: string; advisor: string; projectId?: string; stage?: string; allTime?: boolean; sources?: string[];
} & Partial<StatisticsProjectSelection>): { data: CommercialStatistics } {
  const today = new Intl.DateTimeFormat("en-CA", {
    timeZone: "America/Argentina/Buenos_Aires", year: "numeric", month: "2-digit", day: "2-digit",
  }).format(new Date());
  const allDays = Array.from({ length: 90 }, (_, index) => {
    const date = new Date(`${today}T12:00:00Z`);
    date.setUTCDate(date.getUTCDate() - 89 + index);
    return { date: date.toISOString().slice(0, 10), index };
  });
  const days = filters.allTime ? allDays : allDays.filter(day => day.date >= filters.from && day.date <= filters.to);
  const selected = advisorOptions.filter(advisor => !filters.advisor || advisor.id === filters.advisor);
  const stageFilter = filters.stage || "";
  const projectIds = new Set(filters.projectIds ?? []);
  if (filters.projectId) projectIds.add(filters.projectId);
  // Fixed synthetic cohorts include a lead with two projects and a lead without one.
  const memberships = [
    [0],
    [1],
    [0, 1],
    [],
    [2],
  ];
  const projectFilter = projectIds.size > 0 || filters.withoutProject;
  function matchesProject(index: number) {
    const projects = memberships[index % memberships.length];
    return !projectFilter || projects.some(project => projectIds.has(projectOptions[project].id))
      || (filters.withoutProject && projects.length === 0);
  }

  function metrics(indexes: number[], dayIndexes: number[], currentActiveForAdvisor = 0, bucket?: number): CommercialMetrics {
    let leads = 0, won = 0, lost = 0, attended = 0, conversations = 0, answered = 0, resolved = 0;
    let responseTotal = 0, resolutionTotal = 0;
    for (const index of indexes) for (const day of dayIndexes) {
      const baseLeads = 2 + (day + index) % 4;
      const baseWon = (day + index) % 5 === 0 ? 1 : 0;
      const baseLost = (day + index) % 3 === 0 ? 1 : 0;
      let dailyLeads = 0, dailyWon = 0, dailyLost = 0;
      for (let lead = 0; lead < baseLeads; lead++) {
        const membership = day + index + lead;
        if (!matchesProject(membership)) continue;
        if (filters.sources?.length && !filters.sources.includes(sourceOptions[membership % sourceOptions.length].code)) continue;
        const stage = lead < baseWon ? "WON" : lead < baseWon + baseLost ? "LOST" : "OPEN";
        if (stageFilter && stage !== (stageFilter === "WON" || stageFilter === "LOST" ? stageFilter : "OPEN")) continue;
        if (bucket !== undefined) {
          const projects = memberships[membership % memberships.length];
          const leadBucket = projects.length > 1 ? multipleProjectsBucket : (projects[0] ?? withoutProjectBucket);
          if (leadBucket !== bucket) continue;
        }
        dailyLeads++;
        if (stage === "WON") dailyWon++;
        if (stage === "LOST") dailyLost++;
      }
      leads += dailyLeads; won += dailyWon; lost += dailyLost;
      attended += Math.min(dailyLeads, Math.max(0, dailyLeads - 1));
      // Conversations follow the filtered leads, like the API does for project and stage.
      const dailyAnswered = index === 2 ? 0 : Math.max(0, dailyLeads - 1);
      const dailyResolved = index === 2 ? 0 : Math.min(1, dailyLeads);
      conversations += dailyLeads; answered += dailyAnswered; resolved += dailyResolved;
      responseTotal += dailyAnswered * (35 + index * 80 + day % 20);
      resolutionTotal += dailyResolved * (240 + index * 120 + day % 60);
    }
    return {
      simulated_leads: leads, leads, active: leads - won - lost, won, lost, in_portfolio: Math.floor(leads / 4), attended,
      period_won: won, undated_won: 0, current_active: currentActiveForAdvisor, conversations, answered, resolved,
      conversion: leads ? 100 * won / leads : null,
      close_rate: won + lost ? 100 * won / (won + lost) : null,
      response_minutes: answered ? responseTotal / answered : null,
      resolution_minutes: resolved ? resolutionTotal / resolved : null,
    };
  }

  const allDayIndexes = allDays.map(day => day.index);
  const byAdvisor: CurrentPortfolioAdvisor[] = selected.map(advisor => {
    const full = metrics([advisorOptions.indexOf(advisor)], allDayIndexes);
    return {
      id: advisor.id,
      name: advisor.name,
      total_leads: full.leads,
      active: full.active,
      active_contacted: Math.min(full.active, Math.round(full.active * 0.7)),
      won: full.won,
      lost: full.lost,
    };
  });
  const currentTotal = byAdvisor.reduce(
    (acc, row) => ({
      total_leads: acc.total_leads + row.total_leads,
      active: acc.active + row.active,
      active_contacted: acc.active_contacted + row.active_contacted,
      won: acc.won + row.won,
      lost: acc.lost + row.lost,
    }),
    { total_leads: 0, active: 0, active_contacted: 0, won: 0, lost: 0 },
  );

  const openCodes = stageOptions.filter(s => s.category === "OPEN").map(s => s.code);
  const activeStageMap: Record<string, number> = Object.fromEntries(openCodes.map(code => [code, 0]));
  if (stageFilter && activeStageMap[stageFilter] !== undefined) {
    activeStageMap[stageFilter] = currentTotal.active;
  } else if (currentTotal.active > 0) {
    const weights = [0.25, 0.25, 0.15, 0.15, 0.2];
    let assigned = 0;
    openCodes.forEach((code, idx) => {
      const val = idx === openCodes.length - 1 ? currentTotal.active - assigned : Math.floor(currentTotal.active * weights[idx]);
      activeStageMap[code] = val;
      assigned += val;
    });
  }
  const byStage: CurrentPortfolioStage[] = stageOptions.map(stage => {
    const count = stage.code === "WON" ? currentTotal.won : stage.code === "LOST" ? currentTotal.lost : (activeStageMap[stage.code] ?? 0);
    const contacted = stage.category === "OPEN" ? Math.min(count, Math.round(count * 0.7)) : count;
    return { ...stage, count, contacted };
  });

  const indexes = selected.map(advisor => advisorOptions.indexOf(advisor));
  const periodDayIndexes = days.map(day => day.index);
  const from = filters.allTime ? allDays[0].date : filters.from;
  const to = filters.allTime ? allDays[allDays.length - 1].date : filters.to;
  const months: string[] = [];
  const cursor = new Date(`${to.slice(0, 7)}-01T12:00:00Z`);
  for (let offset = 0; offset < 12 && cursor.toISOString().slice(0, 7) >= from.slice(0, 7); offset++) {
    months.unshift(cursor.toISOString().slice(0, 7));
    cursor.setUTCMonth(cursor.getUTCMonth() - 1);
  }
  const monthlyDays = months.map(month => days.filter(day => day.date.startsWith(month)).map(day => day.index));
  const advisorMonths = selected.map((advisor, index) => ({
    ...advisor,
    metrics: monthlyDays.map(dayIndexes => metrics([indexes[index]], dayIndexes)),
  }));
  function matrix(rows: Omit<MonthlyStatisticsRow, "total">[]): MonthlyStatisticsMatrix {
    const withTotals = rows
      .map(row => ({ ...row, total: row.values.reduce<number>((sum, value) => sum + (value ?? 0), 0) }))
      .filter(row => row.total > 0);
    const totals = months.map((_, index) => withTotals.reduce((sum, row) => sum + (row.values[index] ?? 0), 0));
    return { rows: withTotals, totals, total: totals.reduce((sum, value) => sum + value, 0) };
  }
  function byProject(metric: "leads" | "period_won") {
    return matrix(projectBuckets.map((project, bucket) => ({
      ...project,
      values: monthlyDays.map(dayIndexes => metrics(indexes, dayIndexes, 0, bucket)[metric]),
    })));
  }
  return {
    data: {
      total: metrics(indexes, periodDayIndexes, currentTotal.active),
      has_simulated_data: true,
      series: days.map(day => {
        const row = metrics(indexes, [day.index]);
        return { date: day.date, leads: row.leads, period_won: row.period_won };
      }),
      advisors: selected.map((advisor, idx) => ({
        ...advisor,
        ...metrics([advisorOptions.indexOf(advisor)], periodDayIndexes, byAdvisor[idx]?.active ?? 0),
      })),
      advisor_options: advisorOptions,
      project_options: projectOptions,
      stage_options: stageOptions,
      source_options: sourceOptions,
      current: { ...currentTotal, by_stage: byStage, by_advisor: byAdvisor },
      table: {
        months,
        from: months.length === 12 ? [from, `${months[0]}-01`].sort()[1] : from,
        to,
        portfolio_available: true,
        operations_by_project: byProject("period_won"),
        operations_by_advisor: matrix(advisorMonths.map(row => ({
          id: row.id, name: row.name, values: row.metrics.map(month => month.period_won),
        }))),
        new_leads_by_advisor: matrix(advisorMonths.map(row => ({
          id: row.id, name: row.name, values: row.metrics.map(month => month.leads),
        }))),
        new_leads_by_project: byProject("leads"),
        portfolio_by_advisor: matrix(advisorMonths.map(row => ({
          id: row.id, name: row.name, values: row.metrics.map(month => month.in_portfolio),
        }))),
        interviews: monthlyDays.map(dayIndexes => Math.floor(metrics(indexes, dayIndexes).attended / 3)),
        whatsapp: monthlyDays.map((dayIndexes, index) => months[index] < allDays[0].date.slice(0, 7)
          ? null : Math.floor(metrics(indexes, dayIndexes).leads / 2)),
      },
      all_time: Boolean(filters.allTime),
      from,
      to,
      timezone: "America/Argentina/Buenos_Aires",
    },
  };
}
