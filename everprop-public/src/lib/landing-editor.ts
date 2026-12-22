// EVP-341: secciones del editor del Módulo web, rutas de campos (gramática de EVP-337 §4) y estado web.
// Sin dependencias de React: lo usan el editor, la lista y el puente de vista previa (EVP-340).

export const editorSections = [
  { id: "identity", label: "Identidad" },
  { id: "status", label: "Estado comercial" },
  { id: "location", label: "Ubicación" },
  { id: "media", label: "Medios" },
  { id: "features", label: "Características y servicios" },
  { id: "documents", label: "Documentos y videos" },
  { id: "publication", label: "Publicación" },
] as const;
export type EditorSectionId = (typeof editorSections)[number]["id"];

/** Gramática compartida con la landing: `name`, `location.city`, `gallery[3]`. */
export const fieldPathPattern = /^[a-z_]+(\.[a-z_]+)?(\[\d+\])?$/;

const sectionByRoot: Record<string, EditorSectionId> = {
  name: "identity", category: "identity", slogan: "identity", summary: "identity", description: "identity",
  commercial_status: "status", status_detail: "status", status_label: "status",
  location: "location", maps_url: "location", coordinates: "location",
  cover: "media", logo: "media", gallery: "media",
  features: "features", services: "features", lot_size: "features", key_fact: "features",
  documents: "documents", videos: "documents",
  slug: "publication", is_visible: "publication", is_featured: "publication", sort_order: "publication", featured_order: "publication",
};
const listRoots = new Set(["gallery", "features", "documents", "videos"]);

/** Clave de error de Laravel (`gallery.3.url`, `lot_size.to_m2`) → ruta de campo (`gallery[3]`, `lot_size`). */
export function fieldPath(errorKey: string) {
  const [root, second] = errorKey.split(".");
  if (root === "location" && second) return `location.${second}`;
  if (listRoots.has(root) && second && /^\d+$/.test(second)) return `${root}[${second}]`;
  return root;
}

export function fieldSection(path: string): EditorSectionId | null {
  return sectionByRoot[path.split(/[.[]/)[0]] ?? null;
}

/** Errores del 422 contados por sección del editor. */
export function errorCountBySection(errors: Record<string, string[]>) {
  const counts: Partial<Record<EditorSectionId, number>> = {};
  for (const key of Object.keys(errors)) {
    const section = fieldSection(fieldPath(key));
    if (section) counts[section] = (counts[section] ?? 0) + 1;
  }
  return counts;
}

export type WebStatus = "published" | "draft" | "hidden" | "unconfigured";
export const webStatusLabels: Record<WebStatus, string> = {
  published: "Publicado", draft: "Cambios sin publicar", hidden: "Oculto", unconfigured: "Sin configurar",
};

/** Estado web de un proyecto en la lista. Sin URL nunca llegó a configurarse para la web. */
export function webStatus(project: { slug?: string | null; is_visible?: boolean; has_draft?: boolean }): WebStatus {
  if (!project.slug) return "unconfigured";
  if (project.has_draft) return "draft";
  return project.is_visible ? "published" : "hidden";
}

/** Evento que abre la sección que contiene un campo; lo escucha el editor. */
export const OPEN_SECTION_EVENT = "everprop:open-section";

function findField(path: string, root: ParentNode) {
  const candidates = [path, path.replace(/\[\d+\]$/, ""), path.split(".")[0]];
  for (const candidate of candidates) {
    const element = root.querySelector<HTMLElement>(`[data-field="${candidate}"]`);
    if (element) return element;
  }
  return null;
}

/**
 * Abre la sección del campo, lo enfoca y lo resalta. Lo usa el puente de vista previa (EVP-340):
 * `onSelect={(path) => focusField(path)}`. Devuelve false si la ruta es inválida o no hay control.
 */
export function focusField(path: string, root: ParentNode = document) {
  if (!fieldPathPattern.test(path)) return false;
  const element = findField(path, root);
  if (!element) return false;
  const section = element.closest<HTMLElement>("[data-section]");
  if (section?.hidden) section.dispatchEvent(new CustomEvent(OPEN_SECTION_EVENT, { bubbles: true, detail: section.dataset.section }));
  const target = element.matches("input, select, textarea, button, [tabindex]")
    ? element
    : element.querySelector<HTMLElement>("input:not([type=hidden]), select, textarea, button") ?? element;
  // La sección se muestra en el próximo render; se enfoca después.
  setTimeout(() => {
    element.scrollIntoView?.({ block: "center", behavior: "smooth" });
    target.focus({ preventScroll: true });
    element.setAttribute("data-highlight", "true");
    setTimeout(() => element.removeAttribute("data-highlight"), 1600);
  }, 0);
  return true;
}
