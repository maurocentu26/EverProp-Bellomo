import { ShieldCheck } from "lucide-react";
import { portfolioBadgeText, type PortfolioBadge, type PortfolioStatus } from "@/lib/portfolio-api";
import { cn } from "@/lib/utils";

const TONES: Record<PortfolioStatus, string> = {
  ACTIVE: "border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/50 dark:text-emerald-200",
  EXPIRING: "border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950/50 dark:text-amber-200",
  EXPIRED: "border-slate-200 bg-slate-100 text-slate-700 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-300",
};

/** EVP-232: "En cartera de X · vence dd/mm" in the lead header, table, cards and Mi Día. Text, not color, carries the state. */
export function LeadPortfolioBadge({ badge, className }: { badge: PortfolioBadge | null; className?: string }) {
  if (!badge) return null;
  return (
    <span data-slot="badge" title={portfolioBadgeText(badge)} className={cn("inline-flex w-fit max-w-full items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-semibold leading-snug", TONES[badge.status], className)}>
      <ShieldCheck className="size-3.5 shrink-0" aria-hidden="true" />
      <span className="min-w-0">{portfolioBadgeText(badge)}</span>
    </span>
  );
}
