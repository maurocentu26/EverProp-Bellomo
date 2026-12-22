/*
 * Eversys chat widget loader. Usage on any site allowed for the widget:
 *   <script src="https://PANEL_HOST/eversys-widget.js" data-widget-id="UUID" data-title="Chateá con Bellomo" async></script>
 * The launcher and panel live outside the chat. Visitor data stays inside the iframe.
 */
(function () {
  var script = document.currentScript || document.querySelector("script[data-widget-id][src*='eversys-widget.js']");
  if (!script || window.__eversysWidget) return;
  var widgetId = script.getAttribute("data-widget-id") || "";
  if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(widgetId)) return;
  window.__eversysWidget = true;
  var origin = new URL(script.src).origin;
  var title = (script.getAttribute("data-title") || "").trim() || "Chateá con nosotros";
  var color = script.getAttribute("data-color") || "";
  var openKey = "eversys:open:" + widgetId;

  var host = document.createElement("div");
  var root = host.attachShadow({ mode: "open" });
  var style = document.createElement("style");
  if (script.nonce) style.nonce = script.nonce;
  style.textContent = `
    :host { color-scheme: light dark; direction: ltr; --gutter: 18px; }
    button {
      position: fixed;
      right: calc(var(--view-right, 0px) + max(var(--gutter), env(safe-area-inset-right)));
      bottom: calc(var(--view-bottom, 0px) + max(var(--gutter), env(safe-area-inset-bottom)));
      z-index: 2147483000;
      display: flex; align-items: center; gap: 10px;
      min-width: 56px; min-height: 56px; padding: 8px 16px 8px 9px;
      box-sizing: border-box;
      max-width: calc(var(--view-width, 100dvw) - 2 * var(--gutter));
      border: 1px solid #b4cbed; border-radius: 99px;
      background: var(--launcher-bg, linear-gradient(90deg, #00375c, #446aa7));
      color: var(--launcher-text, white); font: 700 15px/1.25 "Avenir Next", "Segoe UI", sans-serif;
      box-shadow: 0 8px 26px #001c3a45; cursor: pointer;
      touch-action: manipulation; transition: box-shadow 160ms, translate 160ms;
    }
    button:hover { box-shadow: 0 10px 30px #001c3a60; translate: 0 -2px; }
    button:focus-visible { outline: 2px solid #00375c; outline-offset: 3px; box-shadow: 0 0 0 3px white; }
    button img { box-sizing: border-box; width: 36px; height: 36px; padding: 7px; border-radius: 50%; background: #f5f9ff; object-fit: contain; }
    button span { white-space: nowrap; text-overflow: ellipsis; overflow: hidden; }
    dialog {
      box-sizing: border-box; position: fixed;
      inset: var(--view-top, 0px) auto auto var(--view-left, 0px);
      width: var(--view-width, 100dvw); height: var(--view-height, 100dvh);
      margin: 0; max-width: none; max-height: none; padding: 0; border: 0;
      z-index: 2147483000; background: #f1f6ff;
    }
    dialog:modal { overscroll-behavior: contain; }
    dialog::backdrop { background: #041a3473; overflow: hidden; overscroll-behavior: contain; }
    iframe { display: block; width: 100%; height: 100%; border: 0; }
    @media (max-width: 37.499rem) {
      button { padding: 9px; justify-content: center; }
      button span { position: absolute; width: 1px; height: 1px; clip-path: inset(50%); }
    }
    @media (min-width: 37.5rem) and (min-height: 29rem) {
      dialog {
        --panel-width: min(37rem, calc(var(--view-width, 100dvw) - 2 * var(--gutter)));
        --panel-height: min(42rem, calc(var(--view-height, 100dvh) - 2 * var(--gutter)));
        left: calc(var(--view-left, 0px) + (var(--view-width, 100dvw) - var(--panel-width)) / 2);
        top: calc(var(--view-top, 0px) + (var(--view-height, 100dvh) - var(--panel-height)) / 2);
        width: var(--panel-width);
        height: var(--panel-height);
        border: 1px solid #92a8c6; border-radius: 24px; box-shadow: 0 14px 52px #001c3a60;
        overflow: clip;
      }
    }
    @media (min-width: 64rem) and (min-height: 29rem) {
      dialog {
        --panel-width: min(30rem, calc(var(--view-width, 100dvw) - 2 * var(--gutter)));
        inset: auto calc(var(--view-right, 0px) + max(var(--gutter), env(safe-area-inset-right)))
          calc(var(--view-bottom, 0px) + max(var(--gutter), env(safe-area-inset-bottom)) + 68px) auto;
        height: min(40rem, calc(var(--view-height, 100dvh) - 2 * var(--gutter) - 68px));
      }
    }
    @media (min-width: 90rem) and (min-height: 29rem) {
      dialog {
        --panel-width: min(41rem, calc(var(--view-width, 100dvw) - 2 * var(--gutter)));
        height: min(46rem, calc(var(--view-height, 100dvh) - 2 * var(--gutter) - 68px));
      }
    }
    @media (prefers-color-scheme: dark) {
      button { border-color: #83a5d7; }
      dialog { background: #0c1829; border-color: #597393; }
    }
    @media (prefers-reduced-motion: reduce) {
      button { transition: none; }
      button:hover { translate: none; }
    }
    @media (forced-colors: active) {
      button:focus-visible { outline-color: Highlight; }
    }`;

  var button = document.createElement("button");
  button.type = "button";
  button.setAttribute("aria-haspopup", "dialog");
  button.setAttribute("aria-expanded", "false");
  button.setAttribute("aria-controls", "eversys-widget-panel");
  var symbol = document.createElement("img");
  symbol.src = origin + "/brand/bellomo/symbol.png";
  symbol.alt = "";
  var label = document.createElement("span");
  label.textContent = title;
  button.append(symbol, label);
  if (/^#[0-9a-f]{6}$/i.test(color)) {
    // Pick the higher-contrast color for a site-specific solid override.
    var channels = color.slice(1).match(/../g).map(function (hex) {
      var value = parseInt(hex, 16) / 255;
      return value <= 0.04045 ? value / 12.92 : Math.pow((value + 0.055) / 1.055, 2.4);
    });
    var luminance = channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722;
    button.style.setProperty("--launcher-bg", color);
    button.style.setProperty("--launcher-text", luminance > 0.179 ? "#000" : "#fff");
  }

  var dialog = document.createElement("dialog");
  dialog.id = "eversys-widget-panel";
  dialog.setAttribute("aria-label", title);
  var frame = document.createElement("iframe");
  frame.id = "eversys-widget-frame";
  frame.title = title;
  frame.setAttribute("autofocus", "");
  frame.src = origin + "/widget/" + widgetId + "?frame=1&title=" + encodeURIComponent(title);
  dialog.append(frame);
  root.append(style, button, dialog);

  var docked = window.matchMedia("(min-width: 64rem) and (min-height: 29rem)");
  var modal = false;
  var viewport = window.visualViewport;
  function updateViewport() {
    host.style.setProperty("--view-width", viewport.width + "px");
    host.style.setProperty("--view-height", viewport.height + "px");
    host.style.setProperty("--view-left", viewport.offsetLeft + "px");
    host.style.setProperty("--view-top", viewport.offsetTop + "px");
    host.style.setProperty("--view-right", Math.max(0, window.innerWidth - viewport.width - viewport.offsetLeft) + "px");
    host.style.setProperty("--view-bottom", Math.max(0, window.innerHeight - viewport.height - viewport.offsetTop) + "px");
  }
  if (viewport) {
    updateViewport();
    viewport.addEventListener("resize", updateViewport);
    viewport.addEventListener("scroll", updateViewport);
  }

  function openPanel(restore) {
    modal = !docked.matches;
    if (!restore) button.focus({ preventScroll: true });
    if (modal) dialog.showModal(); else dialog.show();
    button.setAttribute("aria-expanded", "true");
    try { sessionStorage.setItem(openKey, "true"); } catch { /* storage may be blocked */ }
    if (!restore) frame.focus({ preventScroll: true });
  }
  button.addEventListener("click", function () {
    if (dialog.open) dialog.close();
    else openPanel(false);
  });
  dialog.addEventListener("close", function () {
    button.setAttribute("aria-expanded", "false");
    try { sessionStorage.setItem(openKey, "false"); } catch { /* storage may be blocked */ }
    if (!modal) button.focus({ preventScroll: true });
  });
  document.addEventListener("keydown", function (event) {
    if (!modal && event.key === "Escape" && dialog.open) dialog.close();
  });
  function isProjectPath(path) {
    return typeof path === "string" && path.length <= 140 && /^\/proyectos\/[a-z0-9]+(?:-[a-z0-9]+)*\/?$/.test(path);
  }

  // Only our own iframe can request context, close the chat, or ask the host router to open a project.
  window.addEventListener("message", function (event) {
    if (event.source !== frame.contentWindow || event.origin !== origin || !event.data) return;
    if (event.data.type === "eversys:close" && dialog.open) dialog.close();
    if (event.data.type === "eversys:context-request" && typeof event.data.requestId === "string") {
      var path = window.location.pathname;
      frame.contentWindow.postMessage({ type: "eversys:context", requestId: event.data.requestId, path: isProjectPath(path) ? path : null }, origin);
    }
    if (event.data.type === "eversys:navigate" && isProjectPath(event.data.path)) {
      // A SPA's router may preventDefault() and navigate without replacing the iframe.
      if (window.dispatchEvent(new CustomEvent("eversys:navigate", { cancelable: true, detail: { path: event.data.path } }))) {
        window.location.assign(event.data.path);
      }
    }
  });
  function mount() {
    document.body.append(host);
    try {
      if (sessionStorage.getItem(openKey) === "true") openPanel(true);
    } catch { /* storage may be blocked */ }
  }
  if (document.body) mount();
  else document.addEventListener("DOMContentLoaded", mount, { once: true });
})();
