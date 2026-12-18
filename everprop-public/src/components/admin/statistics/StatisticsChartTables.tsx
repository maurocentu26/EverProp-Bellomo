import type { CommercialMetrics, CommercialStatistics } from "@/lib/commercial-statistics-api";
import { groupStatisticsSeries } from "@/lib/statistics-series";
import {
  additionalMetrics, attentionColumns, comparisonColumns, currentPortfolioColumns, durationStatus, evolutionStepLabel,
  formatNumber, formatPercent, periodPortfolioStates, portfolioColumns, shortDate, sortAdvisors, statisticsIndicators,
} from "./StatisticsCharts";
import { StatisticsSpreadsheet } from "./StatisticsSpreadsheet";

const percentage = (value: number, total: number) => formatPercent(total ? (100 * value) / total : null);
const totalRow = (values: (string | number)[]) => [{ key: "total", label: "Total", values }];

export function StatisticsChartTables({ data, periodText }: { data: CommercialStatistics; periodText: string }) {
  const { total, advisors, current, series } = data;
  const summaryIndicators = statisticsIndicators(total, periodText);
  const summaryLabels = new Set(summaryIndicators.map(({ label }) => label));
  const indicators = [...summaryIndicators, ...statisticsIndicators(total, periodText, true).filter(({ label }) => !summaryLabels.has(label))];
  const states = periodPortfolioStates(total);
  const { step, bins: leads } = groupStatisticsSeries(series, "leads");
  const { bins: closed } = groupStatisticsSeries(series, "period_won");
  const rankingColumns = [...comparisonColumns, {
    label: "Conversión", value: (row: CommercialMetrics) => formatPercent(row.conversion),
  }];
  const advisorRows = (
    advisors: CommercialStatistics["advisors"],
    columns: { value: (row: CommercialMetrics) => string | number }[],
  ) => advisors.map(advisor => ({
    key: advisor.id ?? "unassigned", label: advisor.name, values: columns.map(column => column.value(advisor)),
  }));
  const periodTotals = (columns: { value: (row: CommercialMetrics) => string | number }[]) => totalRow(
    columns.map(column => advisors.length ? column.value(total) : "Sin datos"),
  );

  return <>
    <StatisticsSpreadsheet title="Indicadores principales" columns={["Métrica", "Valor"]}
      rows={indicators.map(({ label, value, detail, tone }) => ({
        key: label, label, values: [<div className="max-w-72 whitespace-normal text-start" key={label}>
          <strong>{value}</strong>
          {tone && <span className={`stats-chip ms-2 ${tone}`}>{durationStatus(tone)}</span>}
          <p className="stats-muted">{detail}</p>
        </div>],
      }))} />
    <StatisticsSpreadsheet title="Estado de la cartera" columns={["Estado", "Cantidad", "%"]}
      description={`En Cartera de Protección: ${total.in_portfolio == null ? "No disponible" : formatNumber(total.in_portfolio)}. Es un subconjunto de los estados.`}
      rows={total.leads ? states.map(({ label, value }) => ({
        key: label, label, values: [value, percentage(value, total.leads)],
      })) : []}
      footer={totalRow([total.leads, percentage(total.leads, total.leads)])} />
    <StatisticsSpreadsheet title="Estado actual de la cartera (hoy)" columns={["Etapa", "Cantidad", "%"]}
      description={current ? `Leads actuales sin límite de fecha de ingreso. En seguimiento activo: ${formatNumber(current.active_contacted)}.` : undefined}
      rows={current?.total_leads ? current.by_stage.map(stage => ({
        key: stage.code,
        label: <>{stage.name}<span className="stats-muted block">{formatNumber(stage.contacted)} con seguimiento</span></>,
        values: [stage.count, percentage(stage.count, current.total_leads)],
      })) : []}
      footer={totalRow(current ? [current.total_leads, percentage(current.total_leads, current.total_leads)] : ["Sin datos", "Sin datos"])} />
    <StatisticsSpreadsheet title="Evolución del período" columns={["Intervalo", "Leads ingresados", "Cierres ganados"]}
      description={evolutionStepLabel(step)}
      rows={leads.map((bin, index) => ({
        key: bin.from,
        label: bin.from === bin.to ? shortDate(bin.from) : `${shortDate(bin.from)} al ${shortDate(bin.to)}`,
        values: [bin.value, closed[index].value],
      }))}
      footer={totalRow([leads, closed].map(bins => bins.length ? bins.reduce((sum, bin) => sum + bin.value, 0) : "Sin datos"))} />
    <StatisticsSpreadsheet title="Ranking de asesores" columns={["Asesor", ...rankingColumns.map(column => column.label)]}
      description="Ordenado por cierres del período. Los tiempos del total se ponderan por conversaciones."
      rows={advisorRows(sortAdvisors(advisors, "period_won"), rankingColumns)} footer={periodTotals(rankingColumns)} />
    <StatisticsSpreadsheet title="Atención por asesor" columns={["Asesor", ...attentionColumns.map(column => column.label)]}
      description="Solo respuestas de personas. Los tiempos del total se ponderan por conversaciones."
      rows={advisorRows(sortAdvisors(advisors, "response_minutes", true), attentionColumns)} footer={periodTotals(attentionColumns)} />
    <StatisticsSpreadsheet title="Detalle de cartera" columns={["Asesor", ...portfolioColumns.map(column => column.label)]}
      description="Estado de hoy de los leads ingresados en el período."
      rows={advisorRows(advisors, portfolioColumns)} footer={periodTotals(portfolioColumns)} />
    <StatisticsSpreadsheet title="Cartera actual por asesor (hoy)" columns={["Asesor", ...currentPortfolioColumns.map(column => column.label)]}
      description="Leads actuales sin límite de fecha de ingreso."
      rows={(current?.by_advisor ?? []).map(advisor => ({
        key: advisor.id ?? "unassigned", label: advisor.name, values: currentPortfolioColumns.map(column => column.value(advisor)),
      }))}
      footer={totalRow(currentPortfolioColumns.map(column => current ? column.value(current) : "Sin datos"))} />
    <StatisticsSpreadsheet title="Métricas adicionales" columns={["Métrica", "Valor"]}
      rows={additionalMetrics.map(label => ({ key: label, label, values: ["Sin datos"] }))} />
  </>;
}
