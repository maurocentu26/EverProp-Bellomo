export const PROJECT_PATH = /^\/proyectos\/[a-z0-9]+(?:-[a-z0-9]+)*\/?$/;

type ChatHost = { origin: string; pagePath: string | null };

/** Read the current route at the time of a message, including after SPA navigation. */
export function readChatHost(): Promise<ChatHost | null> {
  if (window.parent === window) return Promise.resolve(null);
  const requestId = crypto.randomUUID();

  return new Promise((resolve) => {
    const finish = (host: ChatHost | null) => {
      window.clearTimeout(timeout);
      window.removeEventListener("message", receive);
      resolve(host);
    };
    const receive = (event: MessageEvent) => {
      if (event.source !== window.parent || !/^https?:\/\//.test(event.origin) ||
        event.data?.type !== "eversys:context" || event.data.requestId !== requestId) return;
      const path = event.data.path;
      finish({ origin: event.origin, pagePath: typeof path === "string" && path.length <= 140 && PROJECT_PATH.test(path) ? path : null });
    };
    const timeout = window.setTimeout(() => finish(null), 200);
    window.addEventListener("message", receive);
    // No chat text, authorization token or tenant identifier crosses the frame boundary.
    window.parent.postMessage({ type: "eversys:context-request", requestId }, "*");
  });
}
