import { useId, type ReactNode } from "react";
import { formatNumber, panelClass } from "./StatisticsCharts";

type SpreadsheetRow = { key: string; label: ReactNode; values: ReactNode[] };

function cellValue(value: ReactNode) {
  if (value === 0) return <><span aria-hidden="true">–</span><span className="sr-only">0</span></>;
  return typeof value === "number" ? formatNumber(value) : value;
}

export function StatisticsSpreadsheet({ title, columns, rows, footer, description }: {
  title: string;
  columns: string[];
  rows: SpreadsheetRow[];
  footer?: SpreadsheetRow[];
  description?: ReactNode;
}) {
  const titleId = useId();
  const renderRow = (row: SpreadsheetRow) => <tr key={row.key}>
    <th scope="row">{row.label}</th>
    {row.values.map((value, index) => <td key={columns[index + 1]}>{cellValue(value)}</td>)}
  </tr>;

  return <section className={panelClass}>
    <div className="stats-panel-head">
      <div><h3 id={titleId} className="text-lg font-bold">{title}</h3>{description && <p className="stats-muted">{description}</p>}</div>
    </div>
    {!rows.length && <p className="stats-muted mb-3">Sin datos para estos filtros.</p>}
    <div className="stats-spreadsheet" role="region" aria-labelledby={titleId} tabIndex={0}>
      <table>
        <caption className="sr-only">{title}</caption>
        <thead><tr>{columns.map(column => <th scope="col" key={column}>{column}</th>)}</tr></thead>
        <tbody>{rows.map(renderRow)}</tbody>
        {footer && <tfoot>{footer.map(renderRow)}</tfoot>}
      </table>
    </div>
  </section>;
}
