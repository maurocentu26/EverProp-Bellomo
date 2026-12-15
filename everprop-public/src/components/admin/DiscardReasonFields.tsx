"use client";

import { useId } from "react";
import { Textarea } from "@/components/ui/textarea";
import { DISCARD_REASONS, DISCARD_REASON_DETAIL_MAX, type DiscardReason } from "@/lib/lead-discard-reason";

type Props = {
  value: DiscardReason;
  onChange: (value: DiscardReason) => void;
  error?: string | null;
};

/** EVP-235: the reason picker shown wherever a lead can be moved to Descartado. */
export function DiscardReasonFields({ value, onChange, error }: Props) {
  const id = useId();
  const errorId = `${id}-error`;

  return (
    // A grid stacks every row at full width, even where the workspace styles labels as inline-flex.
    <fieldset className="grid gap-2" aria-describedby={error ? errorId : undefined}>
      <legend className="mb-1 text-xs font-semibold text-slate-700 dark:text-slate-300">
        Motivo del descarte <span className="text-rose-500" aria-hidden="true">*</span>
      </legend>
      {DISCARD_REASONS.map((reason) => (
        <label
          key={reason.code}
          className="flex min-h-11 cursor-pointer items-center gap-2.5 rounded-lg border border-slate-200 px-3 text-sm text-slate-800 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50/60 dark:border-slate-700 dark:text-slate-100 dark:has-[:checked]:bg-blue-950/30"
        >
          <input
            type="radio"
            name={`${id}-reason`}
            value={reason.code}
            checked={value.code === reason.code}
            onChange={() => onChange({ ...value, code: reason.code })}
            className="size-4 accent-blue-600"
          />
          {reason.label}
        </label>
      ))}
      {value.code === "OTHER" && (
        <label className="block text-xs font-semibold text-slate-700 dark:text-slate-300">
          ¿Cuál es el motivo? <span className="text-rose-500" aria-hidden="true">*</span>
          <Textarea
            value={value.detail}
            onChange={(event) => onChange({ ...value, detail: event.target.value })}
            maxLength={DISCARD_REASON_DETAIL_MAX}
            rows={2}
            required
            aria-invalid={Boolean(error) && !value.detail.trim()}
            className="mt-1 text-sm"
          />
        </label>
      )}
      {error && (
        <p id={errorId} role="alert" className="text-xs font-medium text-rose-600">
          {error}
        </p>
      )}
    </fieldset>
  );
}
