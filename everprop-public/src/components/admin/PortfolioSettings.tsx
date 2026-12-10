"use client";

import { useEffect, useState } from "react";
import { EverpropApiError } from "@/lib/everprop-api";
import { useCurrentSession } from "@/hooks/use-current-session";
import { canEditPortfolioSettings, loadPortfolioSettings, PORTFOLIO_SETTING_LIMITS, savePortfolioSettings, type PortfolioSettings as Settings } from "@/lib/portfolio-api";
import { SettingsConfirmation } from "./SettingsConfirmation";

type Field = keyof Settings;
const FIELDS: { key: Field; label: string; unit: string; hint: string }[] = [
  { key: "min_follow_ups", label: "Seguimientos mínimos", unit: "seguimientos", hint: "" },
  { key: "window_business_days", label: "En los últimos", unit: "días hábiles", hint: "" },
  { key: "protection_business_days", label: "Protección", unit: "días hábiles", hint: ", desde el último seguimiento" },
];

const describe = (s: Settings) => `${s.min_follow_ups} seguimientos en ${s.window_business_days} días hábiles; protección de ${s.protection_business_days} días hábiles.`;

/** EVP-232: the portfolio rule (N follow-ups in D business days, P days of protection). Admins and sales managers only. */
export function PortfolioSettings() {
  const { user } = useCurrentSession();
  const allowed = canEditPortfolioSettings(user);
  const [saved, setSaved] = useState<Settings | null>(null);
  const [draft, setDraft] = useState<Record<Field, string> | null>(null);
  const [pending, setPending] = useState<Settings | null>(null);
  const [saving, setSaving] = useState(false);
  const [message, setMessage] = useState("");

  function load(data: Settings) {
    setSaved(data);
    setDraft({ min_follow_ups: String(data.min_follow_ups), window_business_days: String(data.window_business_days), protection_business_days: String(data.protection_business_days) });
  }

  useEffect(() => {
    if (!allowed) return;
    let alive = true;
    loadPortfolioSettings()
      .then((data) => { if (alive) load(data); })
      .catch(() => { if (alive) setMessage("No pudimos cargar las reglas de cartera. Recargá la página."); });
    return () => { alive = false; };
  }, [allowed]);

  if (!allowed) return null;

  const invalid = draft ? FIELDS.filter(({ key }) => {
    const n = Number(draft[key]); const [min, max] = PORTFOLIO_SETTING_LIMITS[key];
    return draft[key] === "" || !Number.isInteger(n) || n < min || n > max;
  }).map(({ key }) => key) : [];
  const next = draft && !invalid.length ? { min_follow_ups: Number(draft.min_follow_ups), window_business_days: Number(draft.window_business_days), protection_business_days: Number(draft.protection_business_days) } : null;
  const changed = next && saved && FIELDS.some(({ key }) => next[key] !== saved[key]);

  async function save(values: Settings) {
    setSaving(true);
    setMessage("");
    try {
      load(await savePortfolioSettings(values));
      setMessage("Reglas de cartera guardadas.");
    } catch (error) {
      setMessage(error instanceof EverpropApiError && error.status === 422
        ? "Revisá los valores: seguimientos de 1 a 10, días de 1 a 60, solo números enteros."
        : error instanceof EverpropApiError && error.status === 403
          ? "Tu cuenta no puede cambiar las reglas de cartera."
          : "No se pudo guardar. Volvé a intentarlo.");
    } finally {
      setPending(null);
      setSaving(false);
    }
  }

  return (
    <section aria-labelledby="portfolio-settings-title" className="space-y-4 rounded-2xl border border-border bg-card p-5">
      <div>
        <h2 id="portfolio-settings-title" className="font-semibold">Cartera de clientes</h2>
        <p className="mt-1 text-sm text-muted-foreground">Define cuándo un asesor puede sumar un lead a su cartera y cuánto tiempo queda protegido.</p>
      </div>
      {!draft && !message && <p className="text-sm text-muted-foreground">Cargando…</p>}
      {draft && saved && (
        <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); if (next && changed) setPending(next); }}>
          <fieldset disabled={saving} className="grid gap-4 sm:grid-cols-3">
            <legend className="sr-only">Reglas de cartera</legend>
            {FIELDS.map(({ key, label, unit, hint }) => {
              const [min, max] = PORTFOLIO_SETTING_LIMITS[key];
              const bad = invalid.includes(key);
              return (
                <div key={key} className="space-y-1">
                  <label htmlFor={`portfolio-${key}`} className="text-sm font-medium">{label}</label>
                  <div className="flex items-center gap-2">
                    <input id={`portfolio-${key}`} type="number" inputMode="numeric" min={min} max={max} step={1} required value={draft[key]}
                      aria-invalid={bad} aria-describedby={`portfolio-${key}-hint`}
                      onChange={(e) => setDraft({ ...draft, [key]: e.target.value })}
                      className="min-h-11 w-20 rounded-lg border border-border bg-background px-2 text-sm" />
                    <span className="text-sm text-muted-foreground">{unit}</span>
                  </div>
                  <p id={`portfolio-${key}-hint`} className={`text-xs ${bad ? "text-red-600 dark:text-red-400" : "text-muted-foreground"}`}>
                    {bad ? `Ingresá un número entero de ${min} a ${max}.` : `De ${min} a ${max}${hint}.`}
                  </p>
                </div>
              );
            })}
          </fieldset>
          <p className="rounded-xl bg-muted p-3 text-sm">
            {next
              ? <>Un asesor puede agregar un lead suyo a la cartera cuando tiene al menos <strong>{next.min_follow_ups} {next.min_follow_ups === 1 ? "seguimiento" : "seguimientos"}</strong> en los últimos <strong>{next.window_business_days} {next.window_business_days === 1 ? "día hábil" : "días hábiles"}</strong>. Queda protegido <strong>{next.protection_business_days} {next.protection_business_days === 1 ? "día hábil" : "días hábiles"}</strong> desde el último seguimiento, y cada seguimiento nuevo renueva el plazo. Si vence, sale de la cartera y hay que volver a agregarlo. Si se reasigna el lead, la cartera pasa al nuevo asesor. Se cuentan los días de lunes a viernes; los feriados cuentan como hábiles.</>
              : "Corregí los valores marcados para ver cómo queda la regla."}
          </p>
          <div className="flex flex-wrap gap-3">
            <button type="submit" disabled={!next || !changed || saving} className="min-h-11 rounded-xl bg-blue-600 px-4 text-sm font-semibold text-white disabled:opacity-50">Guardar reglas</button>
            {changed && <button type="button" onClick={() => load(saved)} className="min-h-11 rounded-xl border border-border px-4 text-sm font-semibold hover:bg-muted">Descartar cambios</button>}
          </div>
        </form>
      )}
      <SettingsConfirmation open={pending !== null} title="¿Guardar las reglas de cartera?" before={saved ? describe(saved) : ""} after={pending ? describe(pending) : ""} busy={saving} onCancel={() => setPending(null)} onConfirm={() => { if (pending) void save(pending); }} />
      {message && <p role="status" className="text-sm">{message}</p>}
    </section>
  );
}
