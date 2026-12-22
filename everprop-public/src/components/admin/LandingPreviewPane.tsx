"use client";

import { useEffect, useRef, useState } from "react";
import { LoaderCircle, Monitor, RotateCcw, Smartphone, Tablet, TriangleAlert } from "lucide-react";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { createLandingPreviewSession, type LandingPreviewSession, type PreviewPaneState } from "@/lib/landing-preview";

/**
 * EVP-340: la ficha del proyecto tal como se ve en la landing (borrador en Draft Mode), en un iframe aislado.
 * Hacer clic en un elemento editable de la vista llama a onSelect(path); el editor enfoca ese campo.
 * Autocontenido: se monta en la ranura previewSlot del editor del Módulo web (EVP-341).
 */
export type LandingPreviewPaneProps = {
  projectId: string;
  /** Cambiarlo (por ejemplo, después de guardar el borrador) hace que la landing vuelva a leer el borrador. */
  refreshKey: number;
  /** Ruta del campo enfocado en el formulario (gramática EVP-337 §4); la vista lo resalta. */
  selectedPath?: string;
  onSelect(path: string): void;
  className?: string;
};

const widths = {
  desktop: { label: "Escritorio", icon: Monitor, px: null },
  tablet: { label: "Tablet", icon: Tablet, px: 768 },
  mobile: { label: "Móvil", icon: Smartphone, px: 390 },
} as const;
type Width = keyof typeof widths;

export function LandingPreviewPane({ projectId, refreshKey, selectedPath, onSelect, className }: LandingPreviewPaneProps) {
  const frameRef = useRef<HTMLIFrameElement>(null);
  const sessionRef = useRef<LandingPreviewSession | null>(null);
  const onSelectRef = useRef(onSelect);
  const selectedRef = useRef(selectedPath);
  const firstRefresh = useRef(true);
  const [state, setState] = useState<PreviewPaneState>({ status: "loading" });
  const [width, setWidth] = useState<Width>("desktop");

  useEffect(() => { onSelectRef.current = onSelect; }, [onSelect]);

  useEffect(() => {
    const session = createLandingPreviewSession({
      projectId,
      panelOrigin: window.location.origin,
      onState: setState,
      onSelect: (path) => onSelectRef.current(path),
      getFrameWindow: () => frameRef.current?.contentWindow,
    });
    sessionRef.current = session;
    session.highlight(selectedRef.current);
    const onMessage = (event: MessageEvent) => session.handleMessage(event);
    const onVisible = () => { if (document.visibilityState === "visible") session.resume(); };
    window.addEventListener("message", onMessage);
    document.addEventListener("visibilitychange", onVisible);
    session.start();
    return () => {
      window.removeEventListener("message", onMessage);
      document.removeEventListener("visibilitychange", onVisible);
      session.dispose();
      sessionRef.current = null;
    };
  }, [projectId]);

  useEffect(() => {
    if (firstRefresh.current) { firstRefresh.current = false; return; }
    sessionRef.current?.refresh();
  }, [refreshKey]);

  useEffect(() => {
    selectedRef.current = selectedPath;
    sessionRef.current?.highlight(selectedPath);
  }, [selectedPath]);

  const frameWidth = widths[width].px;
  const showFrame = state.status === "connecting" || state.status === "ready";

  return (
    <section aria-label="Vista previa en la landing" className={cn("flex h-full min-h-[480px] flex-col overflow-hidden rounded-xl border bg-muted/30", className)}>
      <header className="flex flex-wrap items-center justify-between gap-2 border-b bg-background px-3 py-2">
        <p className="text-sm font-medium" aria-live="polite">
          {state.status === "ready" ? "Vista previa del borrador · hacé clic en un texto o imagen para editarlo"
            : state.status === "error" ? "Vista previa no disponible" : "Cargando vista previa…"}
        </p>
        <div role="group" aria-label="Ancho de la vista previa" className="flex items-center gap-1">
          {(Object.keys(widths) as Width[]).map((key) => {
            const { label, icon: Icon } = widths[key];
            return (
              <Button key={key} type="button" size="icon-sm" variant={width === key ? "secondary" : "ghost"}
                aria-pressed={width === key} aria-label={label} title={label} onClick={() => setWidth(key)}>
                <Icon aria-hidden="true" />
              </Button>
            );
          })}
        </div>
      </header>

      {showFrame && state.warning && (
        <div role="status" className="flex items-center justify-between gap-2 border-b bg-amber-50 px-3 py-2 text-sm text-amber-900">
          <span className="flex items-center gap-2"><TriangleAlert className="size-4 shrink-0" aria-hidden="true" />{state.warning}</span>
          <Button type="button" size="sm" variant="outline" onClick={() => sessionRef.current?.retry()}>
            <RotateCcw aria-hidden="true" />Reintentar
          </Button>
        </div>
      )}

      <div className="relative flex flex-1 justify-center overflow-auto">
        {showFrame && (
          <iframe
            ref={frameRef}
            src={state.src}
            title="Vista previa de la ficha del proyecto en la landing"
            sandbox="allow-scripts allow-same-origin allow-forms"
            referrerPolicy="no-referrer"
            className="h-full min-h-[480px] border-0 bg-white transition-[width] duration-200"
            style={{ width: frameWidth ? `${frameWidth}px` : "100%", maxWidth: "100%" }}
          />
        )}
        {(state.status === "loading" || (state.status === "connecting" && !state.warning)) && (
          <div className={cn("absolute inset-0 flex items-center justify-center gap-2 text-sm text-muted-foreground",
            state.status === "connecting" ? "pointer-events-none bg-background/40" : "")}>
            <LoaderCircle className="size-4 animate-spin" aria-hidden="true" />
            {state.status === "loading" ? "Preparando el acceso a la vista previa…" : "Abriendo la landing…"}
          </div>
        )}
        {state.status === "error" && (
          <div role="alert" className="flex max-w-sm flex-col items-center justify-center gap-3 p-6 text-center text-sm">
            <TriangleAlert className="size-6 text-destructive" aria-hidden="true" />
            <p>{state.message}</p>
            <p className="text-muted-foreground">Puede que la landing no esté disponible o que el acceso haya sido rechazado. Tus cambios del formulario no se pierden.</p>
            <Button type="button" variant="outline" onClick={() => sessionRef.current?.retry()}>
              <RotateCcw aria-hidden="true" />Reintentar
            </Button>
          </div>
        )}
      </div>
    </section>
  );
}

export default LandingPreviewPane;
