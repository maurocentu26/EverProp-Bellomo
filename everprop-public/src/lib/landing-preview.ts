import { apiFetch } from "@/lib/everprop-api";

/**
 * EVP-340 (diseño EVP-337 §2 y §4): vista previa de la ficha en la landing real, dentro de un iframe,
 * y puente postMessage con el PreviewBridge de la landing (EVP-339).
 * Este módulo no conoce React: LandingPreviewPane solo conecta la sesión con el DOM.
 */

export const PREVIEW_PROTOCOL = "everprop-preview/1";

/** Gramática compartida de rutas de campo (§4): las mismas claves del payload del PUT. */
export const FIELD_PATH_PATTERN = /^[a-z_]+(\.[a-z_]+)?(\[\d+\])?$/;
const MAX_FIELD_PATH_LENGTH = 64;

export function isValidFieldPath(path: unknown): path is string {
  return typeof path === "string" && path.length <= MAX_FIELD_PATH_LENGTH && FIELD_PATH_PATTERN.test(path);
}

export type PreviewRect = { x: number; y: number; width: number; height: number };

/** Mensajes que manda la landing al panel. */
export type PreviewInboundMessage =
  | { v: typeof PREVIEW_PROTOCOL; type: "ready" }
  | { v: typeof PREVIEW_PROTOCOL; type: "select"; path: string; rect: PreviewRect | null }
  /** La landing no pudo usar el token renovado: el panel recarga el iframe con un token nuevo en la URL. */
  | { v: typeof PREVIEW_PROTOCOL; type: "token-error" };

/** Mensajes que manda el panel a la landing. */
export type PreviewOutboundMessage =
  | { v: typeof PREVIEW_PROTOCOL; type: "refresh" }
  | { v: typeof PREVIEW_PROTOCOL; type: "highlight"; path: string }
  /** Token renovado sin recargar el iframe (el inicial va en preview_url porque /api/preview activa Draft Mode). */
  | { v: typeof PREVIEW_PROTOCOL; type: "token"; token: string };

export type LandingPreviewToken = {
  token: string;
  expires_at: string;
  expires_in_seconds: number;
  preview_url: string;
};

const LOCAL_HOSTS = new Set(["localhost", "127.0.0.1", "[::1]"]);

/**
 * Solo http(s), y https salvo en desarrollo local. Nunca el origen del panel: un iframe con
 * allow-scripts + allow-same-origin del mismo origen podría quitarse el sandbox.
 */
export function previewOriginOf(previewUrl: string, panelOrigin?: string): string | null {
  let url: URL;
  try { url = new URL(previewUrl); } catch { return null; }
  if (url.username || url.password) return null;
  if (url.protocol !== "https:" && !(url.protocol === "http:" && LOCAL_HOSTS.has(url.hostname))) return null;
  if (panelOrigin && url.origin === panelOrigin) return null;
  return url.origin;
}

export class LandingPreviewError extends Error {
  constructor(message: string, readonly status: number) {
    super(message);
    this.name = "LandingPreviewError";
  }
}

/** POST /api/v1/admin/projects/{p}/landing/preview-token (EVP-338), con la sesión y el CSRF del panel. */
export async function createLandingPreviewToken(projectId: string, panelOrigin?: string): Promise<LandingPreviewToken> {
  const response = await apiFetch<{ data?: Partial<LandingPreviewToken> } | null>(
    `/api/v1/admin/projects/${encodeURIComponent(projectId)}/landing/preview-token`,
    { method: "POST" },
  );
  const data = response?.data;
  const valid = data && typeof data.token === "string" && data.token !== ""
    && typeof data.preview_url === "string" && previewOriginOf(data.preview_url, panelOrigin) !== null
    && typeof data.expires_in_seconds === "number" && Number.isFinite(data.expires_in_seconds) && data.expires_in_seconds > 0;
  if (!valid) throw new LandingPreviewError("La API devolvió un acceso a la vista previa inválido.", 0);
  return {
    token: data.token as string,
    preview_url: data.preview_url as string,
    expires_in_seconds: data.expires_in_seconds as number,
    expires_at: typeof data.expires_at === "string" ? data.expires_at : "",
  };
}

function finite(value: unknown): value is number {
  return typeof value === "number" && Number.isFinite(value);
}

function parseRect(raw: unknown): PreviewRect | null {
  if (!raw || typeof raw !== "object") return null;
  const r = raw as Record<string, unknown>;
  const x = finite(r.x) ? r.x : r.left;
  const y = finite(r.y) ? r.y : r.top;
  return finite(x) && finite(y) && finite(r.width) && finite(r.height) ? { x, y, width: r.width, height: r.height } : null;
}

/**
 * Valida un mensaje entrante: origen exacto de la landing, ventana del iframe (si se indica),
 * versión del protocolo, tipo conocido y ruta con la gramática de §4. Cualquier otro caso devuelve null.
 */
export function parsePreviewMessage(
  event: { origin: string; data: unknown; source?: unknown },
  expectedOrigin: string,
  expectedSource?: unknown,
): PreviewInboundMessage | null {
  if (!expectedOrigin || event.origin !== expectedOrigin) return null;
  if (expectedSource !== undefined && event.source !== expectedSource) return null;
  const data = event.data;
  if (!data || typeof data !== "object") return null;
  const message = data as Record<string, unknown>;
  if (message.v !== PREVIEW_PROTOCOL) return null;
  if (message.type === "ready") return { v: PREVIEW_PROTOCOL, type: "ready" };
  if (message.type === "token-error") return { v: PREVIEW_PROTOCOL, type: "token-error" };
  if (message.type === "select" && isValidFieldPath(message.path)) {
    return { v: PREVIEW_PROTOCOL, type: "select", path: message.path, rect: parseRect(message.rect) };
  }
  return null;
}

/** Renovar un minuto antes del vencimiento, contado con el reloj local desde que llegó el token. */
export const RENEW_BEFORE_MS = 60_000;
/** Piso para no entrar en un bucle si la API emite tokens de menos de un minuto. */
export const MIN_RENEW_DELAY_MS = 5_000;
/** Si la landing no manda "ready" en este tiempo, el panel avisa que la edición con clic no está disponible. */
export const READY_TIMEOUT_MS = 20_000;

export function renewalDelayMs(expiresInSeconds: number) {
  return Math.max(MIN_RENEW_DELAY_MS, expiresInSeconds * 1000 - RENEW_BEFORE_MS);
}

export type PreviewPaneState =
  | { status: "loading" }
  | { status: "error"; message: string }
  | { status: "connecting" | "ready"; src: string; warning: string | null };

export const PREVIEW_MESSAGES = {
  tokenFailed: "No se pudo abrir la vista previa.",
  renewFailed: "No se pudo renovar el acceso a la vista previa. Lo que ves puede estar desactualizado.",
  notResponding: "La landing no confirmó la conexión: la vista se muestra, pero la edición con clic no está disponible.",
} as const;

type Timer = ReturnType<typeof setTimeout>;

export type LandingPreviewSessionOptions = {
  projectId: string;
  onState: (state: PreviewPaneState) => void;
  onSelect: (path: string) => void;
  /** Ventana del iframe (contentWindow) para enviar mensajes y comprobar event.source. */
  getFrameWindow: () => { postMessage: (message: unknown, targetOrigin: string) => void } | null | undefined;
  panelOrigin?: string;
  fetchToken?: (projectId: string, panelOrigin?: string) => Promise<LandingPreviewToken>;
  now?: () => number;
  setTimer?: (callback: () => void, ms: number) => Timer;
  clearTimer?: (timer: Timer) => void;
};

/**
 * Sesión de vista previa de un proyecto: pide el token, lo renueva antes de vencer, valida los mensajes
 * del iframe y le envía refresh/highlight con el origen exacto de la landing (nunca "*").
 */
export function createLandingPreviewSession(options: LandingPreviewSessionOptions) {
  const fetchToken = options.fetchToken ?? createLandingPreviewToken;
  const now = options.now ?? (() => Date.now());
  const setTimer = options.setTimer ?? ((callback, ms) => setTimeout(callback, ms));
  const clearTimer = options.clearTimer ?? ((timer) => clearTimeout(timer));

  let state: PreviewPaneState = { status: "loading" };
  let origin = "";
  let renewAt = 0;
  let generation = 0;
  let disposed = false;
  let selectedPath: string | undefined;
  let pendingRefresh = false;
  let tokenSent = false;
  let renewTimer: Timer | undefined;
  let readyTimer: Timer | undefined;

  const emit = (next: PreviewPaneState) => {
    state = next;
    if (!disposed) options.onState(next);
  };
  const stopTimers = () => {
    if (renewTimer !== undefined) clearTimer(renewTimer);
    if (readyTimer !== undefined) clearTimer(readyTimer);
    renewTimer = readyTimer = undefined;
  };
  const post = (message: PreviewOutboundMessage) => {
    const target = options.getFrameWindow();
    if (target && origin) target.postMessage(message, origin);
  };

  /** forceSrc: recargar el iframe con el token en la URL aunque la landing esté lista (respaldo tras "token-error"). */
  async function load(renewing: boolean, forceSrc = false) {
    const current = ++generation;
    stopTimers();
    if (!renewing || state.status === "error" || state.status === "loading") emit({ status: "loading" });
    let token: LandingPreviewToken;
    try {
      token = await fetchToken(options.projectId, options.panelOrigin);
    } catch (reason) {
      if (disposed || current !== generation) return;
      const detail = reason instanceof Error && reason.message ? ` ${reason.message}` : "";
      if (renewing && (state.status === "ready" || state.status === "connecting")) {
        emit({ ...state, warning: PREVIEW_MESSAGES.renewFailed });
      } else {
        origin = "";
        emit({ status: "error", message: `${PREVIEW_MESSAGES.tokenFailed}${detail}` });
      }
      return;
    }
    if (disposed || current !== generation) return;
    const nextOrigin = previewOriginOf(token.preview_url, options.panelOrigin);
    if (!nextOrigin) {
      origin = "";
      emit({ status: "error", message: `${PREVIEW_MESSAGES.tokenFailed} La dirección de la vista previa no es válida.` });
      return;
    }
    renewAt = now() + renewalDelayMs(token.expires_in_seconds);
    renewTimer = setTimer(() => { void load(true); }, renewAt - now());
    // Con la landing lista y el mismo origen, el token nuevo viaja por postMessage: la ficha no se recarga ni pierde el scroll.
    if (renewing && !forceSrc && state.status === "ready" && nextOrigin === origin && options.getFrameWindow()) {
      post({ v: PREVIEW_PROTOCOL, type: "token", token: token.token });
      tokenSent = true;
      emit({ status: "ready", src: state.src, warning: null });
      return;
    }
    origin = nextOrigin;
    tokenSent = false;
    readyTimer = setTimer(() => {
      if (!disposed && current === generation && state.status === "connecting") emit({ ...state, warning: PREVIEW_MESSAGES.notResponding });
    }, READY_TIMEOUT_MS);
    emit({ status: "connecting", src: token.preview_url, warning: null });
  }

  return {
    start() { void load(false); },
    /** Reintentar: con la vista visible renueva el token; si no, lo pide de cero. */
    retry() { void load(state.status === "ready" || state.status === "connecting"); },
    /** Llamar al volver a la pestaña: los timers de pestañas ocultas pueden atrasarse. */
    resume() {
      if (!disposed && renewAt && now() >= renewAt && (state.status === "ready" || state.status === "connecting")) void load(true);
    },
    handleMessage(event: { origin: string; data: unknown; source?: unknown }) {
      if (disposed || !origin || (state.status !== "connecting" && state.status !== "ready")) return;
      const frame = options.getFrameWindow();
      if (!frame) return;
      const message = parsePreviewMessage(event, origin, frame);
      if (!message) return;
      if (message.type === "select") {
        options.onSelect(message.path);
        return;
      }
      if (message.type === "token-error") {
        // Solo responde a un token que mandamos; así una landing con fallas no genera un bucle de pedidos.
        if (tokenSent) { tokenSent = false; void load(true, true); }
        return;
      }
      if (readyTimer !== undefined) clearTimer(readyTimer);
      readyTimer = undefined;
      const warning = state.warning === PREVIEW_MESSAGES.notResponding ? null : state.warning;
      emit({ status: "ready", src: state.src, warning });
      if (pendingRefresh) post({ v: PREVIEW_PROTOCOL, type: "refresh" });
      pendingRefresh = false;
      if (selectedPath) post({ v: PREVIEW_PROTOCOL, type: "highlight", path: selectedPath });
    },
    /** El editor guardó el borrador: la landing vuelve a leerlo. */
    refresh() {
      if (state.status === "ready") post({ v: PREVIEW_PROTOCOL, type: "refresh" });
      else if (state.status === "connecting") pendingRefresh = true;
    },
    /** Resalta en la vista el campo seleccionado en el formulario (rutas inválidas se ignoran). */
    highlight(path: string | undefined) {
      selectedPath = isValidFieldPath(path) ? path : undefined;
      if (selectedPath && state.status === "ready") post({ v: PREVIEW_PROTOCOL, type: "highlight", path: selectedPath });
    },
    dispose() {
      disposed = true;
      generation++;
      stopTimers();
    },
    get origin() { return origin; },
  };
}

export type LandingPreviewSession = ReturnType<typeof createLandingPreviewSession>;
