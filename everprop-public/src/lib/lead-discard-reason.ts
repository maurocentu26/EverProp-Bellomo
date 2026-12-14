// EVP-235: closed list of discard reasons. Codes and texts mirror LeadDiscardReason.php; the API stores the text.
export const DISCARD_REASONS = [
  { code: "NO_INSTALLMENT", label: "No llega a la cuota" },
  { code: "NO_DOWN_PAYMENT", label: "No llega al anticipo" },
  { code: "LOCATION", label: "No le gustó la ubicación / el lugar" },
  { code: "COMPETITOR", label: "Compró en la competencia" },
  { code: "OTHER", label: "Otro" },
] as const;

export type DiscardReasonCode = (typeof DISCARD_REASONS)[number]["code"];

/** What the user picked; `code` is "" until a reason is chosen. */
export type DiscardReason = { code: DiscardReasonCode | ""; detail: string };

export const DISCARD_REASON_DETAIL_MAX = 400;

/** Same rules as the API: a listed reason, and text for Otro. Returns the message to show, or null when valid. */
export function discardReasonError(reason: DiscardReason): string | null {
  if (!DISCARD_REASONS.some((item) => item.code === reason.code)) return "Elegí el motivo del descarte.";
  if (reason.code === "OTHER" && !reason.detail.trim()) return "Escribí el motivo del descarte.";
  if (reason.detail.length > DISCARD_REASON_DETAIL_MAX) return `El motivo no puede superar ${DISCARD_REASON_DETAIL_MAX} caracteres.`;
  return null;
}

/** The text the API stores in lost_reason, for local state before the next reload. */
export function discardReasonText(reason: DiscardReason): string {
  return reason.code === "OTHER" ? `Otro: ${reason.detail.trim()}` : DISCARD_REASONS.find((item) => item.code === reason.code)?.label ?? "";
}
