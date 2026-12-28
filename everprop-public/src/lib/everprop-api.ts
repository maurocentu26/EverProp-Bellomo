import type { Project, Property, PropertyFeature, Visit, Lead, LeadFollowUp, LeadFollowUpType, LeadInterestCategory } from "@/data/admin-sample";
import type { UserProfile, UserRole } from "@/data/auth-sample";
import type { ExtendedProfilePayload, ProfileSuggestions } from "@/lib/lead-extended-profile";
import type { PortfolioBadge } from "@/lib/portfolio-api";
import type { DiscardReason } from "@/lib/lead-discard-reason";

const CONFIGURED_API_URL =
  process.env.NEXT_PUBLIC_EVERPROP_API_URL ||
  process.env.NEXT_PUBLIC_API_URL ||
  "http://localhost:18080";

const TENANT =
  process.env.NEXT_PUBLIC_EVERPROP_TENANT ||
  process.env.NEXT_PUBLIC_TENANT ||
  "bellomo";

export function resolveApiUrl(): string {
  if (typeof window !== "undefined") {
    // In the browser, return window.location.origin so requests go through Next.js rewrites.
    // This makes cookies first-party, resolving CSRF mismatch and cross-domain cookie blocking.
    return window.location.origin;
  }
  return CONFIGURED_API_URL;
}

type ApiEnvelope<T> = { data: T };
type ApiPage<T> = { data: T[]; meta?: { total?: number; current_page?: number; last_page?: number } };

type ApiUser = {
  id: string;
  display_name: string;
  email: string;
  role: string;
  capabilities: string[];
  tenant?: { name?: string };
};

type ApiProject = {
  public_id: string;
  name: string;
  project_type: string;
  status: string;
  progress?: number | string | null;
  total_units?: number | null;
  city?: string | null;
  province?: string | null;
  address?: string | null;
  description?: string | null;
  masterplan_image_url?: string | null;
  properties_count?: number;
  available_units_count?: number;
  reserved_units_count?: number;
  sold_units_count?: number;
  available_sale_units_count?: number;
  available_rent_units_count?: number;
  rented_units_count?: number;
  not_sellable_units_count?: number;
  not_marketed_units_count?: number;
};

type ApiFeature = { id: number; feature_group: PropertyFeature["group"]; feature_code: string; label: string; value: unknown; unit_code?: string | null; is_filterable: boolean; sort_order: number };

type ApiProperty = {
  version?: number;
  public_id: string;
  title: string;
  operation: string;
  category: string;
  status: string;
  price?: number | string | null;
  currency_code?: string | null;
  city?: string | null;
  neighborhood?: string | null;
  rooms?: number | null;
  bedrooms?: number | null;
  bathrooms?: number | null;
  area_m2?: number | string | null;
  covered_area_m2?: number | string | null;
  uncovered_area_m2?: number | string | null;
  floor?: string | null;
  orientation?: string | null;
  disposition?: string | null;
  parking_spaces?: number | null;
  expenses?: number | string | null;
  expenses_currency_code?: "USD" | "ARS" | null;
  features?: ApiFeature[];
  main_image_url?: string | null;
  description?: string | null;
  sector_name?: string | null;
  unit_number?: string | null;
  project?: { public_id?: string } | null;
    legacy?: { data?: Record<string, any> };
  services?: Property["services"] | string[] | null;
  commercial_features?: Property["commercialFeatures"] | null;
};

export class EverpropApiError extends Error {
  constructor(
    message: string,
    public readonly status: number,
    public readonly errors?: Record<string, string[]>,
  ) {
    super(message);
    this.name = "EverpropApiError";
  }
}

export function isInvalidEverpropSession(error: unknown) {
  return error instanceof EverpropApiError && [401, 403, 419].includes(error.status);
}

function xsrfToken() {
  if (typeof document === "undefined") return "";
  const entry = document.cookie
    .split(";")
    .map((c) => c.trim())
    .find((cookie) => cookie.startsWith("XSRF-TOKEN="));
  return entry ? decodeURIComponent(entry.slice("XSRF-TOKEN=".length)) : "";
}

export async function apiFetch<T>(path: string, init: RequestInit = {}) {
  const headers = new Headers(init.headers);
  headers.set("Accept", "application/json");
  if (process.env.NODE_ENV === "development") {
    headers.set("X-Everprop-Tenant", TENANT);
  }

  // FormData (attachments) sets its own multipart boundary.
  if (init.body && !(typeof FormData !== "undefined" && init.body instanceof FormData)) headers.set("Content-Type", "application/json");
  if (init.method && !["GET", "HEAD"].includes(init.method.toUpperCase())) {
    const token = xsrfToken();
    if (token) headers.set("X-XSRF-TOKEN", token);
  }

  let response: Response;
  try {
    response = await fetch(new URL(path, resolveApiUrl()), {
      ...init,
      headers,
      credentials: "include",
      cache: "no-store",
      signal: init.signal || AbortSignal.timeout(10_000),
    });
  } catch (reason) {
    const timedOut =
      reason instanceof DOMException && ["AbortError", "TimeoutError"].includes(reason.name);
    throw new EverpropApiError(
      timedOut
        ? "La API EverProp demoró más de 10 segundos en responder."
        : "No se pudo conectar con la API EverProp.",
      0,
    );
  }

  if (response.status === 204) return null as T;

  const payload = (await response.json().catch(() => null)) as
    | { message?: string; error?: { message?: string }; errors?: Record<string, string[]> }
    | null;

  if (!response.ok) {
    const validationMessage = payload?.errors ? Object.values(payload.errors).flat()[0] : null;
    throw new EverpropApiError(
      validationMessage || payload?.error?.message || payload?.message || `La API respondió ${response.status}.`,
      response.status,
      payload?.errors,
    );
  }

  return payload as T;
}

function mapRole(role: string): UserRole {
  if (role === "ROTATOR") return "ROTATOR";
  if (role === "ASSISTANT_TESTER") return "TESTER";
  if (role === "SUPER_ADMIN" || role === "TENANT_ADMIN" || role === "SALES_MANAGER") return "ADMIN";
  return "ADVISOR";
}

function mapUser(user: ApiUser): UserProfile {
  const name = user.display_name || user.email;
  const avatar = name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0]?.toUpperCase())
    .join("");

  return {
    id: user.id,
    email: user.email,
    role: mapRole(user.role),
    apiRole: user.role,
    name,
    avatar: avatar || "EP",
    title: user.role === "ROTATOR" ? "Rotador" : user.role === "ASSISTANT_TESTER" ? "Prueba del asistente" : user.tenant?.name || "Usuario EverProp",
    permissions: user.capabilities,
    source: "api",
  };
}

function cleanText(text: string | null | undefined): string {
  if (!text) return "";
  return text
    .replace(/Roc\?+o/gi, "Rocío")
    .replace(/Roco/gi, "Rocío")
    .replace(/\?{2,}/g, "—")
    .replace(/\ufffd+/g, "—");
}

function mapProject(project: ApiProject): Project {
  const type = project.project_type.toUpperCase();
  const status = project.status.toUpperCase();

  return {
    id: project.public_id,
    companyId: "c1",
    name: cleanText(project.name),
    type: type.includes("LAND") ? "land_development" : type.includes("BUILD") ? "building" : "commercial",
    status:
      status === "UNKNOWN" ? "unknown" : status === "AVAILABLE" ? "available" : status === "COMPLETED"
        ? "completed"
        : status.includes("CONSTRUCTION")
          ? "under_construction"
          : status.includes("SALE") || status === "PUBLISHED"
            ? "pre_sale"
            : "planning",
    progress: Number(project.progress || 0),
    progressKnown: project.progress != null,
    location: {
      city: project.city || "Sin ciudad informada",
      province: project.province || "Sin provincia informada",
      address: project.address || undefined,
    },
    totalUnits: Number(project.total_units || 0),
    description: project.description || undefined,
    masterplanImage: project.masterplan_image_url || undefined,
    coverImage: project.masterplan_image_url || undefined,
    propertiesCount: project.properties_count ?? 0,
    availableUnitsCount: project.available_units_count,
    reservedUnitsCount: project.reserved_units_count,
    soldUnitsCount: project.sold_units_count,
    availableSaleUnitsCount: project.available_sale_units_count,
    availableRentUnitsCount: project.available_rent_units_count,
    rentedUnitsCount: project.rented_units_count,
    notSellableUnitsCount: project.not_sellable_units_count,
    notMarketedUnitsCount: project.not_marketed_units_count,
  };
}

const serviceKeys: Record<string, string> = {
  agua: "water", luz: "electricity", alumbrado: "lighting", cordon: "curb",
  gas: "gas", cloacas: "sewage", internet: "internet",
};

function normalizeServices(raw: unknown): Property["services"] {
  if (!raw || typeof raw !== "object") return undefined;
  const services: Record<string, boolean> = Object.create(null);
  for (const [key, value] of Object.entries(raw)) {
    const legacyEntry = /^\d+$/.test(key) && typeof value === "string";
    const name = legacyEntry ? value : key;
    services[Object.hasOwn(serviceKeys, name) ? serviceKeys[name] : name] = legacyEntry ? true : Boolean(value);
  }
  return services;
}

function mapProperty(property: ApiProperty): Property {
  const categoryLabels: Record<string, string> = {
    LOT: "Lote",
    APARTMENT: "Departamento",
    LOCAL: "Local",
    GARAGE: "Cochera",
    HOUSE: "Casa",
    TRADITIONAL: "Activo",
    UNKNOWN: "Sin tipo",
  };
  const operation = property.operation.toUpperCase();
  const status = property.status.toUpperCase();

  return {
    id: property.public_id,
    version: property.version,
    companyId: "c1",
    title: cleanText(property.title),
    operation: operation === "RENT" ? "rent" : operation === "TEMPORARY" ? "temporal" : operation === "SALE" ? "sale" : operation === "LEASING" ? "leasing" : "unknown",
    propertyType: categoryLabels[property.category.toUpperCase()] || property.category,
    price: Number(property.price || 0),
    priceKnown: property.price != null && property.currency_code != null,
    inventoryPrice: property.price == null ? null : Number(property.price),
    inventoryCurrency: property.currency_code ?? null,
    currency: property.currency_code === "ARS" ? "ARS" : "USD",
    city: property.city || "Sin ciudad informada",
    neighborhood: property.neighborhood || "",
    bedrooms: property.bedrooms || 0,
    bathrooms: property.bathrooms || 0,
    rooms: property.rooms ?? null,
    area_m2: property.area_m2 == null ? undefined : Number(property.area_m2),
    coveredAreaM2: property.covered_area_m2 == null ? null : Number(property.covered_area_m2),
    uncoveredAreaM2: property.uncovered_area_m2 == null ? null : Number(property.uncovered_area_m2),
    floor: property.floor ?? null,
    orientation: property.orientation ?? null,
    disposition: property.disposition ?? null,
    parkingSpaces: property.parking_spaces ?? null,
    expenses: property.expenses == null ? null : Number(property.expenses),
    expensesCurrency: property.expenses_currency_code ?? null,
    features: property.features?.map(feature => ({
      id: feature.id, group: feature.feature_group, code: feature.feature_code,
      label: feature.label, value: feature.value, unitCode: feature.unit_code,
      isFilterable: feature.is_filterable, sortOrder: feature.sort_order,
    })) ?? [],
    mainImage: property.main_image_url || undefined,
    description: cleanText(property.description) || undefined,
    projectId: property.project?.public_id || undefined,
    sectorName: property.sector_name || undefined,
    unitNumber: property.unit_number || undefined,
    status: status === "RENTED" ? "rented" : status === "SOLD" ? "sold" : status === "RESERVED" ? "reserved" : status === "AVAILABLE" ? "available" : status === "NOT_SELLABLE" ? "not_sellable" : status === "NOT_MARKETED" ? "not_marketed" : "unknown",
    legacyData: property.legacy?.data || undefined,
    services: normalizeServices(property.services),
    commercialFeatures: property.commercial_features || undefined,
  };
}

export async function loginEverprop(email: string, password: string) {
  await apiFetch<null>("/sanctum/csrf-cookie");
  const response = await apiFetch<ApiEnvelope<ApiUser>>("/api/v1/auth/login", {
    method: "POST",
    body: JSON.stringify({ email, password }),
  });
  return mapUser(response.data);
}

export async function currentEverpropUser() {
  try {
    const response = await apiFetch<ApiEnvelope<ApiUser>>("/api/v1/auth/me");
    return mapUser(response.data);
  } catch (error) {
    if (isInvalidEverpropSession(error)) return null;
    throw error;
  }
}

async function finishBrowserCleanup<T>(operation: Promise<T>): Promise<T | undefined> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  try {
    return await Promise.race([operation, new Promise<undefined>(resolve => {
      timer = setTimeout(() => resolve(undefined), 1500);
    })]);
  } finally { if (timer !== undefined) clearTimeout(timer); }
}

export async function logoutEverprop() {
  try {
    if (typeof navigator !== "undefined" && "serviceWorker" in navigator) {
      const registration = await finishBrowserCleanup(navigator.serviceWorker.getRegistration("/"));
      const subscription = registration?.pushManager ? await finishBrowserCleanup(registration.pushManager.getSubscription()) : undefined;
      if (subscription) {
        try {
          await apiFetch("/api/v1/admin/push/subscriptions", { method: "DELETE", body: JSON.stringify({ endpoint: subscription.endpoint }) });
        } finally {
          await finishBrowserCleanup(subscription.unsubscribe());
        }
      }
    }
  } finally {
    await apiFetch<null>("/api/v1/auth/logout", { method: "POST" });
  }
}

async function loadCatalogPages<T>(path: string, maxPages?: number): Promise<T[]> {
  const rows: T[] = [];
  let page = 1;
  let lastPage = 1;
  do {
    const separator = path.includes("?") ? "&" : "?";
    const response = await apiFetch<ApiPage<T>>(`${path}${separator}per_page=100&page=${page}`);
    rows.push(...response.data);
    lastPage = response.meta?.last_page ?? 1;
    page += 1;
    if (maxPages && page > maxPages) break;
  } while (page <= lastPage);
  return rows;
}

async function catalogFrom(prefix: "/api/v1/admin" | "/api/v1/public") {
  const [projects, properties] = await Promise.all([
    loadCatalogPages<ApiProject>(`${prefix}/projects`), // Fetch all projects (few items)
    loadCatalogPages<ApiProperty>(`${prefix}/properties`, 1), // Only page 1 of properties!
  ]);
  return {
    projects: projects.map(mapProject),
    properties: properties.map(mapProperty),
    source: prefix.includes("admin") ? ("admin-api" as const) : ("public-api" as const),
  };
}

export async function loadEverpropPropertiesPage(page: number, filters?: { projectId?: string; status?: string; category?: string; operation?: string }): Promise<Property[]> {
  let url = `/api/v1/admin/properties?per_page=100&page=${page}`;
  if (filters?.projectId && filters.projectId !== 'all') url += `&project=${filters.projectId}`;
  // The API validates category against its enum; free-text types from the data only filter locally.
  if (filters?.category && ['LOT', 'GARAGE', 'LOCAL', 'TRADITIONAL', 'APARTMENT', 'HOUSE'].includes(filters.category)) url +=`&category=${encodeURIComponent(filters.category)}`;
  if (filters?.operation && filters.operation !== 'all') url += `&operation=${encodeURIComponent(filters.operation === 'temporal' ? 'TEMPORARY' : filters.operation.toUpperCase())}`;
  if (filters?.status && filters.status !== 'all') {
    // If the frontend uses 'reserved' we map it, else pass as is
    const apiStatus = filters.status === 'reserved' ? 'RESERVED' : filters.status.toUpperCase();
    url += `&status=${apiStatus}`;
  }
  const response = await apiFetch<ApiPage<ApiProperty>>(url);
  return response.data.map(mapProperty);
}

export async function loadEverpropProjects() {
  const prefix = "/api/v1/admin";
  const projects = await loadCatalogPages<ApiProject>(`${prefix}/projects`);
  return projects.map(mapProject);
}

export async function loadEverpropPropertiesByProject(projectId: string) {
  const prefix = "/api/v1/admin";
  const properties = await loadCatalogPages<ApiProperty>(`${prefix}/properties?project=${projectId}`);
  return properties.map(mapProperty).filter(p => p.projectId === projectId);
}

export async function loadEverpropCatalog() {
  return catalogFrom("/api/v1/admin");
}

export async function everpropHealth() {
  const response = await apiFetch<{ status?: string }>("/healthz");
  return ["ok", "up", "ready"].includes(response.status || "");
}

export type CreatePropertyPayload = {
  title: string;
  operation?: Property['operation'];
  propertyType?: string;
  price?: number;
  currency?: "USD" | "ARS";
  city: string;
  province?: string;
  neighborhood?: string;
  projectId?: string;
  sectorName?: string;
  unitNumber?: string;
  rooms?: number | null;
  bedrooms?: number;
  bathrooms?: number;
  area_m2?: number;
  coveredAreaM2?: number | null;
  uncoveredAreaM2?: number | null;
  floor?: string | null;
  orientation?: string | null;
  disposition?: string | null;
  parkingSpaces?: number | null;
  expenses?: number | null;
  expensesCurrency?: "USD" | "ARS" | null;
  description?: string;
  services?: Property["services"];
  commercialFeatures?: Record<string, any>;
};

export async function createEverpropProperty(data: CreatePropertyPayload, intakeRequestKey?: string) {
  const categoryMap: Record<string, string> = {
    Lote: "LOT",
    Departamento: "APARTMENT",
    Local: "LOCAL",
    Cochera: "GARAGE",
    Casa: "HOUSE",
    Propiedad: "TRADITIONAL",
  };

  let projectId: number | null = null;
  if (data.projectId && !intakeRequestKey) {
    const project = await apiFetch<ApiEnvelope<{id: number}>>(`/api/v1/admin/projects/${encodeURIComponent(data.projectId)}`);
    projectId = project.data.id;
    if (!Number.isInteger(projectId)) throw new Error("No se pudo identificar el proyecto seleccionado.");
  }
  const payload = {
    title: data.title,
    operation: (data.operation === "temporal" ? "TEMPORARY" : (data.operation || "sale").toUpperCase()),
    category: categoryMap[data.propertyType || ""] || "LOT",
    // Status is decided by the API: publishers get AVAILABLE, other editors NOT_MARKETED.
    price: data.price == null ? null : Number(data.price),
    currency_code: data.price == null ? null : (data.currency || "USD"),
    city: data.city,
    province: data.province || "Jujuy",
    neighborhood: data.neighborhood || null,
    project_id: projectId,
    sector_name: data.sectorName || null,
    unit_number: data.unitNumber || null,
    rooms: data.rooms ?? null,
    bedrooms: data.bedrooms ?? null,
    bathrooms: data.bathrooms ?? null,
    area_m2: data.area_m2 ?? null,
    covered_area_m2: data.coveredAreaM2 ?? null,
    uncovered_area_m2: data.uncoveredAreaM2 ?? null,
    floor: data.floor || null,
    orientation: data.orientation || null,
    disposition: data.disposition || null,
    parking_spaces: data.parkingSpaces ?? null,
    expenses: data.expenses ?? null,
    expenses_currency_code: data.expenses == null ? null : data.expensesCurrency,
    description: data.description || null,
    services_json: data.services || null,
    commercial_features_json: data.commercialFeatures || null,
  };

  if (intakeRequestKey && !data.projectId) throw new Error("Falta el proyecto del ingreso.");
  const { project_id, ...unitPayload } = payload;
  const response = await apiFetch<ApiEnvelope<ApiProperty>>(intakeRequestKey ? `/api/v1/admin/project-intakes/${encodeURIComponent(data.projectId!)}/units` : "/api/v1/admin/properties", {
    method: "POST",
    body: JSON.stringify(intakeRequestKey ? { ...unitPayload, request_key: intakeRequestKey } : { ...unitPayload, project_id }),
  });

  return mapProperty(response.data);
}

export async function updateEverpropPropertyStatus(publicId: string, status: "available" | "reserved" | "sold" | "not_marketed", version?: number) {
  return updateEverpropProperty(publicId, { status, version });
}

export type ApiLeadInterest = {
  id: string;
  project_id?: string | null;
  project_name?: string | null;
  property_id?: string | null;
  property_title?: string | null;
  property_deleted?: boolean;
  unit_number?: string | null;
  sector_name?: string | null;
  operation?: string | null;
  category?: string | null;
  prototype_label?: string | null;
  payment_method?: string | null;
  installments_count?: number | null;
  interest_level?: string | null;
  status?: string | null;
  quoted_price?: number | null;
  quoted_currency_code?: string | null;
  preferences?: string | null;
  notes?: string | null;
  created_at?: string | null;
  updated_at?: string | null;
};

export type ApiLead = {
  source_channel?: string;
  id: string;
  version?: number;
  db_id?: number;
  name: string;
  email?: string;
  phone?: string;
  title?: string;
  stage?: string;
  stage_label?: string;
  priority?: string;
  budget?: number;
  currency?: string;
  notes?: string;
  /** EVP-235: reason of the current discard; null once reopened. */
  lost_reason?: string | null;
  agent_id?: number | string;
  agent_name?: string;
  last_touch_at?: string;
  follow_up_updated_at?: string;
  property_ids?: string[];
  interests?: ApiLeadInterest[];
  properties?: Array<{
    id: string;
    title: string;
    price?: number | null;
    currency?: string | null;
    category?: string | null;
    project_id?: string | null;
    project_name?: string | null;
    unit_number?: string | null;
    sector_name?: string | null;
    interest_level?: string | null;
    status?: string | null;
    notes?: string | null;
  }>;
  /** EVP-177: contacts.profile_json.extended; null when never filled. Turned into form state by mapApiProfile(). */
  profile?: Record<string, unknown> | null;
  created_at?: string;
  updated_at?: string;
  portfolio?: PortfolioBadge | null;
};

export function mapLead(apiLead: ApiLead): Lead {
  const stageMap: Record<string, Lead["stage"]> = {
    NEW: "new",
    CONTACTED: "contacted",
    QUALIFIED: "contacted",
    VISIT_SCHEDULED: "visiting",
    NEGOTIATION: "negotiation",
    WON: "closing",
    LOST: "discarded",
  };

  const propertyIds = apiLead.property_ids && apiLead.property_ids.length > 0
    ? apiLead.property_ids
    : (apiLead.properties || []).map((p) => p.id);

  const mapApiCategory = (raw?: string | null): LeadInterestCategory | undefined => {
    const upper = (raw || "").toUpperCase();
    if (upper === "LOT" || upper === "LOTEO") return "loteo";
    if (upper === "LOCAL" || upper === "COMMERCIAL" || upper === "GARAGE" || upper === "COCHERA") return "comercial";
    if (upper === "APARTMENT" || upper === "HOUSE" || upper === "TRADITIONAL") return "edificio";
    return undefined;
  };

  const mapInterestStatus = (raw?: string | null): string => {
    const upper = (raw || "").toUpperCase();
    if (upper === "VISIT_SCHEDULED" || upper === "VISITING") return "visiting";
    if (upper === "NEGOTIATING" || upper === "NEGOTIATION") return "negotiation";
    if (upper === "CONVERTED" || upper === "WON" || upper === "CLOSING") return "closing";
    if (upper === "DISCARDED" || upper === "LOST") return "discarded";
    if (upper === "NEW") return "new";
    return "contacted";
  };

  const interests = Array.isArray(apiLead.interests)
    ? apiLead.interests.map((item) => ({
        id: item.id,
        companyId: "c1",
        projectId: item.project_id || undefined,
        projectName: item.project_name || undefined,
        propertyId: item.property_id || undefined,
        propertyTitle: item.property_title || undefined,
        unitId: item.property_id && item.unit_number ? item.property_id : undefined,
        unitNumber: item.unit_number || undefined,
        sectorName: item.sector_name || undefined,
        price: item.quoted_price != null ? Number(item.quoted_price) : undefined,
        currency: item.quoted_currency_code || undefined,
        category: mapApiCategory(item.category),
        status: mapInterestStatus(item.status),
        interestLevel: item.interest_level || "MEDIUM",
        preferences: item.preferences || undefined,
        notes: item.notes || undefined,
        createdAt: item.created_at || apiLead.created_at || new Date().toISOString(),
        updatedAt: item.updated_at || apiLead.updated_at || new Date().toISOString(),
      }))
    : (apiLead.properties || []).map((p) => ({
        id: p.id,
        companyId: "c1",
        propertyId: p.id,
        propertyTitle: p.title,
        price: p.price != null ? Number(p.price) : undefined,
        projectName: p.project_name || undefined,
        unitNumber: p.unit_number || undefined,
        unitId: p.unit_number ? p.id : undefined,
        sectorName: p.sector_name || undefined,
        currency: p.currency || "USD",
        category: mapApiCategory(p.category),
        projectId: p.project_id || undefined,
        status: mapInterestStatus(p.status),
        interestLevel: p.interest_level || "MEDIUM",
        notes: p.notes || undefined,
        createdAt: apiLead.created_at || new Date().toISOString(),
        updatedAt: apiLead.updated_at || new Date().toISOString(),
      }));

  return {
    id: apiLead.id,
    companyId: "c1",
    name: cleanText(apiLead.name),
    origin: ({ WHATSAPP: "WhatsApp", WEB_FORM: "Web / Formulario", PORTAL: "Portal", REFERRAL: "Referido", INSTAGRAM: "Instagram", INSTAGRAM_DM: "Instagram", FACEBOOK_MESSENGER: "Messenger", WEB_CHAT: "Chat web", MANUAL: "Carga manual" } as Record<string, string>)[apiLead.source_channel || "WEB_FORM"] || apiLead.source_channel || "Web / Formulario",
    propertyIds,
    budget: apiLead.budget ?? undefined,
    currency: apiLead.currency,
    priority: apiLead.priority,
    stage: stageMap[apiLead.stage?.toUpperCase() || ""] || "new",
    lastActivity: apiLead.updated_at || apiLead.created_at || new Date().toISOString(),
    createdAt: apiLead.created_at || undefined,
    followUpUpdatedAt: apiLead.last_touch_at || apiLead.follow_up_updated_at || undefined,
    phone: apiLead.phone || undefined,
    email: apiLead.email || undefined,
    notes: cleanText(apiLead.notes) || undefined,
    lostReason: cleanText(apiLead.lost_reason) || undefined,
    version: apiLead.version,
    profile: apiLead.profile ?? undefined,
    interests,
    agentId: apiLead.agent_id ? String(apiLead.agent_id) : undefined,
    agentName: apiLead.agent_name || undefined,
    portfolio: apiLead.portfolio ?? null,
  };
}

async function loadAllCrmPages<T>(path: string, maxPages?: number): Promise<T[]> {
  const rows: T[] = [];
  let page: number | null = 1;
  let pagesFetched = 0;
  while (page !== null) {
    const separator = path.includes("?") ? "&" : "?";
    const response: { data: T[]; meta?: { next_page: number | null } } = await apiFetch(`${path}${separator}page=${page}`);
    rows.push(...response.data);
    pagesFetched++;
    if (maxPages && pagesFetched >= maxPages) break;
    
    const next: number | null = response.meta?.next_page ?? null;
    if (next !== null && next <= page) throw new Error("Paginación inválida del CRM");
    page = next;
  }
  return rows;
}

export async function loadEverpropLeads(): Promise<Lead[]> {
  // Only fetch page 1 by default
  return (await loadAllCrmPages<ApiLead>("/api/v1/admin/leads", 1)).map(mapLead);
}

export async function loadEverpropLeadsPage(page: number): Promise<Lead[]> {
  const response: { data: ApiLead[] } = await apiFetch(`/api/v1/admin/leads?page=${page}`);
  return response.data.map(mapLead);
}

const leadOriginCode = (origin: string) => ({ "WhatsApp": "WHATSAPP", "Web / Formulario": "WEB_FORM", "Web": "WEB_FORM", "Portal Inmobiliario": "PORTAL", "Portal": "PORTAL", "Referido": "REFERRAL", "Instagram": "INSTAGRAM", "Carga manual": "MANUAL" } as Record<string, string>)[origin] || "WEB_FORM";

/** EVP-235: request fields of a discard (type-only import keeps this module free of runtime dependencies). */
const lostReasonFields = (reason: DiscardReason) => ({ lost_reason: reason.code, lost_reason_detail: reason.code === "OTHER" ? reason.detail.trim() : null });

export async function createEverpropLead(data: {
  origin?: string;
  name: string;
  email?: string;
  phone?: string;
  stage?: string;
  priority?: string;
  budget?: number;
  currency?: "USD" | "ARS";
  notes?: string;
  agentId?: string | number | null;
  propertyId?: string | null;
  /** EVP-135: one key per form, reused on retries, so a double submit never creates two leads. */
  idempotencyKey?: string;
  /** EVP-180: payload already built by cleanProfile(); omitted when the form left it empty. */
  profile?: ExtendedProfilePayload;
  /** EVP-235: required by the API when the lead is created as discarded. */
  lostReason?: DiscardReason;
}): Promise<Lead & { duplicate?: boolean }> {
  const response = await apiFetch<{ data: ApiLead; duplicate?: boolean }>("/api/v1/admin/leads", {
    method: "POST",
    headers: data.idempotencyKey ? { "Idempotency-Key": data.idempotencyKey } : undefined,
    body: JSON.stringify({
      name: data.name,
      source_channel: data.origin ? leadOriginCode(data.origin) : undefined,
      email: data.email || null,
      phone: data.phone || null,
      stage: data.stage || "NEW",
      priority: (data.priority || "NORMAL").toUpperCase(),
      budget: data.budget ?? null,
      currency: data.currency || "USD",
      notes: data.notes || null,
      agent_id: data.agentId ? (typeof data.agentId === "number" ? data.agentId : String(data.agentId)) : null,
      property_id: data.propertyId || null,
      ...(data.profile ? { profile: data.profile } : {}),
      ...(data.lostReason ? lostReasonFields(data.lostReason) : {}),
    }),
  });

  // duplicate: the contact already had an open lead (or this was a retry); the API returns that lead.
  return { ...mapLead(response.data), duplicate: response.duplicate === true };
}

export async function updateEverpropLead(
  leadPublicId: string,
  data: {
    origin?: string;
    name?: string;
    email?: string;
    phone?: string;
    stage?: string;
    priority?: string;
    notes?: string;
    agentId?: string | number | null;
    version?: number;
    profile?: ExtendedProfilePayload;
    /** EVP-235: required by the API when the stage moves to discarded. */
    lostReason?: DiscardReason;
  }
) {
  const payload: Record<string, any> = {};
  if (data.origin !== undefined) payload.source_channel = leadOriginCode(data.origin);
  if (data.name !== undefined) payload.name = data.name;
  if (data.email !== undefined) payload.email = data.email || null;
  if (data.phone !== undefined) payload.phone = data.phone || null;
  if (data.stage !== undefined) payload.stage = data.stage;
  if (data.priority !== undefined) payload.priority = data.priority;
  if (data.notes !== undefined) payload.notes = data.notes || null;
  if (data.agentId !== undefined) {
    payload.agent_id = data.agentId ? (typeof data.agentId === "number" ? data.agentId : String(data.agentId)) : null;
  }
  if (data.version !== undefined) payload.version = data.version;
  if (data.profile !== undefined) payload.profile = data.profile;
  if (data.lostReason) Object.assign(payload, lostReasonFields(data.lostReason));

  return apiFetch<{ status: string; version?: number }>(`/api/v1/admin/leads/${leadPublicId}`, {
    method: "PUT",
    body: JSON.stringify(payload),
  });
}

/** EVP-134: someone else saved the lead after this editor loaded it (API 409 LEAD_VERSION_CONFLICT). */
export function isLeadVersionConflict(error: unknown) {
  return error instanceof EverpropApiError && error.status === 409;
}

export const LEAD_VERSION_CONFLICT_MESSAGE =
  "Otra persona modificó este lead mientras lo editabas. Cargamos sus cambios y tu texto sigue en el formulario: revisalo y guardá de nuevo.";

export async function deleteEverpropLead(leadPublicId: string) {
  return apiFetch<{ status: string }>(`/api/v1/admin/leads/${leadPublicId}`, {
    method: "DELETE",
  });
}

/** EVP-177: this tenant's previous barrios, localidades, provincias and condiciones IVA, for autocomplete. */
export async function loadEverpropProfileSuggestions(): Promise<ProfileSuggestions> {
  return (await apiFetch<{ data: ProfileSuggestions }>("/api/v1/admin/leads/profile-suggestions")).data;
}

export type LeadNameProjectSuggestion = { projectId: string; projectName: string; proposedName: string };

/** EVP-336: projects the typed lead name mentions, for the advisor to confirm. POST keeps the name out of URLs. */
export async function loadEverpropLeadNameProjectSuggestions(name: string): Promise<LeadNameProjectSuggestion[]> {
  return fetchProjectSuggestions("/api/v1/admin/lead-name-project-suggestions", { method: "POST", body: JSON.stringify({ name }) });
}

/** EVP-336: same suggestion for an existing lead; empty once it was dismissed or the lead ever had an interest. */
export async function loadEverpropLeadProjectSuggestions(leadPublicId: string): Promise<LeadNameProjectSuggestion[]> {
  return fetchProjectSuggestions(`/api/v1/admin/leads/${leadPublicId}/project-suggestions`);
}

export async function dismissEverpropLeadProjectSuggestions(leadPublicId: string): Promise<void> {
  await apiFetch(`/api/v1/admin/leads/${leadPublicId}/project-suggestions`, { method: "DELETE" });
}

async function fetchProjectSuggestions(path: string, init?: RequestInit): Promise<LeadNameProjectSuggestion[]> {
  const response = await apiFetch<{ data: Array<{ project_id: string; project_name: string; proposed_name: string }> }>(path, init);
  return response.data.map((item) => ({ projectId: item.project_id, projectName: item.project_name, proposedName: item.proposed_name }));
}

export async function loadEverpropLeadById(leadPublicId: string): Promise<Lead> {
  const response = await apiFetch<{ data: ApiLead }>(`/api/v1/admin/leads/${leadPublicId}`);
  return mapLead(response.data);
}

export type ApiLeadFollowUp = {
  id: string;
  sequence?: number;
  companyId: string;
  leadId: string;
  agentId: string;
  agentName?: string;
  agentAvatar?: string;
  type: LeadFollowUpType;
  occurredAt: string;
  summary: string;
  result: string;
  nextAction?: string;
  nextContactAt?: string;
  createdAt?: string;
};

export async function loadEverpropLeadFollowUps(leadPublicId: string): Promise<LeadFollowUp[]> {
  const response = await apiFetch<{ data: ApiLeadFollowUp[] }>(`/api/v1/admin/leads/${leadPublicId}/follow-ups`);
  return (response.data || []).map((item) => ({
    id: item.id,
    sequence: item.sequence,
    companyId: item.companyId || "c1",
    leadId: item.leadId,
    agentId: item.agentId,
    agentName: item.agentName || undefined,
    type: item.type,
    occurredAt: item.occurredAt,
    summary: item.summary,
    result: item.result,
    nextAction: item.nextAction || undefined,
    nextContactAt: item.nextContactAt || undefined,
  }));
}

function notifyCrmUpdated() {
  if (typeof window === "undefined") return;
  window.dispatchEvent(new Event("everprop_leads_updated"));
  try {
    if (typeof BroadcastChannel !== "undefined") {
      const channel = new BroadcastChannel("everprop_leads");
      channel.postMessage({ type: "LEADS_UPDATED" });
      channel.close();
    }
  } catch { /* A cross-tab refresh must never turn a saved contact into an error. */ }
}

export async function createEverpropLeadFollowUp(
  leadPublicId: string,
  data: {
    type: LeadFollowUpType;
    occurredAt: string;
    summary: string;
    result: string;
    nextAction?: string;
    nextContactAt?: string;
    agentId?: string | number | null;
  }
): Promise<LeadFollowUp> {
  const response = await apiFetch<{ data: ApiLeadFollowUp }>(`/api/v1/admin/leads/${leadPublicId}/follow-ups`, {
    method: "POST",
    body: JSON.stringify({
      type: data.type,
      occurred_at: data.occurredAt,
      summary: data.summary,
      result: data.result,
      next_action: data.nextAction || null,
      next_contact_at: data.nextContactAt || null,
      agent_id: data.agentId ? (typeof data.agentId === "number" ? data.agentId : String(data.agentId)) : null,
    }),
  });

  notifyCrmUpdated();
  const item = response.data;
  return {
    id: item.id,
    sequence: item.sequence,
    companyId: item.companyId || "c1",
    leadId: item.leadId,
    agentId: item.agentId,
    agentName: item.agentName || undefined,
    type: item.type,
    occurredAt: item.occurredAt,
    summary: item.summary,
    result: item.result,
    nextAction: item.nextAction || undefined,
    nextContactAt: item.nextContactAt || undefined,
  };
}

export async function loadEverpropAllFollowUps(): Promise<LeadFollowUp[]> {
  const rows = await loadAllCrmPages<ApiLeadFollowUp>("/api/v1/admin/follow-ups");
  return rows.map((item) => ({
    id: item.id,
    sequence: item.sequence,
    companyId: item.companyId || "c1",
    leadId: item.leadId,
    agentId: item.agentId,
    agentName: item.agentName || undefined,
    type: item.type,
    occurredAt: item.occurredAt,
    summary: item.summary,
    result: item.result,
    nextAction: item.nextAction || undefined,
    nextContactAt: item.nextContactAt || undefined,
  }));
}

function mapInterestCategoryToApi(category?: string | null): string | null {
  if (category === "loteo") return "LOT";
  if (category === "comercial") return "LOCAL";
  if (category === "edificio") return "APARTMENT";
  return null;
}

export type EverpropLeadInterestInput = {
  projectId?: string | null;
  propertyId?: string | null;
  operation?: string;
  category?: string | null;
  preferences?: string | null;
  notes?: string | null;
};

export async function createEverpropLeadInterest(leadPublicId: string, data: EverpropLeadInterestInput) {
  return apiFetch<{ data: ApiLeadInterest }>(`/api/v1/admin/leads/${leadPublicId}/interests`, {
    method: "POST",
    body: JSON.stringify({
      project_id: data.projectId || null,
      property_id: data.propertyId || null,
      operation: data.operation || "SALE",
      category: mapInterestCategoryToApi(data.category),
      preferences: data.preferences?.trim() || null,
      notes: data.notes?.trim() || null,
    }),
  });
}

export async function updateEverpropLeadInterest(
  leadPublicId: string,
  interestPublicId: string,
  data: EverpropLeadInterestInput
) {
  return apiFetch<{ data: ApiLeadInterest }>(`/api/v1/admin/leads/${leadPublicId}/interests/${interestPublicId}`, {
    method: "PATCH",
    body: JSON.stringify({
      project_id: data.projectId || null,
      property_id: data.propertyId || null,
      operation: data.operation || "SALE",
      category: mapInterestCategoryToApi(data.category),
      preferences: data.preferences?.trim() || null,
      notes: data.notes?.trim() || null,
    }),
  });
}

export async function deleteEverpropLeadInterest(leadPublicId: string, interestPublicId: string) {
  return apiFetch<{ status: string }>(`/api/v1/admin/leads/${leadPublicId}/interests/${interestPublicId}`, {
    method: "DELETE",
  });
}

export async function attachEverpropLeadProperty(
  leadPublicId: string,
  propertyPublicId: string | number,
  options?: {
    replacesPropertyId?: string;
    interestLevel?: string;
    notes?: string;
    price?: number;
    currency?: string;
  }
) {
  return apiFetch<{ status: string; data: any }>(`/api/v1/admin/leads/${leadPublicId}/properties`, {
    method: "POST",
    body: JSON.stringify({
      property_id: String(propertyPublicId),
      replaces_property_id: options?.replacesPropertyId,
      interest_level: options?.interestLevel || "MEDIUM",
      notes: options?.notes || null,
      quoted_price: options?.price ?? null,
      quoted_currency_code: options?.currency ?? null,
    }),
  });
}

export async function updateEverpropLeadProperty(
  leadPublicId: string,
  propertyPublicId: string | number,
  data: {
    status?: string;
    interestLevel?: string;
    notes?: string;
  }
) {
  const propertyStatusMap: Record<string, string> = {
    new: "ACTIVE",
    NEW: "ACTIVE",
    contacted: "ACTIVE",
    CONTACTED: "ACTIVE",
    active: "ACTIVE",
    ACTIVE: "ACTIVE",
    visiting: "VISIT_SCHEDULED",
    VISITING: "VISIT_SCHEDULED",
    visit_scheduled: "VISIT_SCHEDULED",
    VISIT_SCHEDULED: "VISIT_SCHEDULED",
    negotiation: "NEGOTIATING",
    NEGOTIATION: "NEGOTIATING",
    negotiating: "NEGOTIATING",
    NEGOTIATING: "NEGOTIATING",
    closing: "CONVERTED",
    CLOSING: "CONVERTED",
    won: "CONVERTED",
    WON: "CONVERTED",
    converted: "CONVERTED",
    CONVERTED: "CONVERTED",
    discarded: "DISCARDED",
    DISCARDED: "DISCARDED",
  };

  const payload: Record<string, any> = {};
  if (data.status !== undefined) {
    payload.status = propertyStatusMap[data.status] || propertyStatusMap[data.status.toUpperCase()] || "ACTIVE";
  }
  if (data.interestLevel !== undefined) payload.interest_level = data.interestLevel.toUpperCase();
  if (data.notes !== undefined) payload.notes = data.notes;

  return apiFetch<{ status: string; data: any }>(
    `/api/v1/admin/leads/${leadPublicId}/properties/${propertyPublicId}`,
    {
      method: "PATCH",
      body: JSON.stringify(payload),
    }
  );
}

export async function detachEverpropLeadProperty(leadPublicId: string, propertyPublicId: string) {
  return apiFetch<{ status: string }>(`/api/v1/admin/leads/${leadPublicId}/properties/${propertyPublicId}`, {
    method: "DELETE",
  });
}


export async function loadEverpropPropertyById(propertyPublicId: string): Promise<Property> {
  const response = await apiFetch<ApiEnvelope<ApiProperty>>(`/api/v1/admin/properties/${propertyPublicId}`);
  return mapProperty(response.data);
}

export type UpdatePropertyPayload = {
  title?: string;
  operation?: Property['operation'];
  propertyType?: string;
  status?: Property['status'];
  price?: number | null;
  currency?: "USD" | "ARS" | null;
  city?: string;
  province?: string;
  neighborhood?: string;
  sectorName?: string | null;
  unitNumber?: string | null;
  area_m2?: number | null;
  rooms?: number | null;
  bedrooms?: number | null;
  bathrooms?: number | null;
  coveredAreaM2?: number | null;
  uncoveredAreaM2?: number | null;
  floor?: string | null;
  orientation?: string | null;
  disposition?: string | null;
  parkingSpaces?: number | null;
  expenses?: number | null;
  expensesCurrency?: "USD" | "ARS" | null;
  description?: string | null;
  services?: Property["services"] | null;
  commercialFeatures?: Property["commercialFeatures"] | null;
  version?: number;
};

export async function updateEverpropProperty(publicId: string, data: UpdatePropertyPayload) {
  const categoryMap: Record<string, string> = {
    Lote: "LOT",
    Departamento: "APARTMENT",
    Local: "LOCAL",
    Cochera: "GARAGE",
    Casa: "HOUSE",
    Propiedad: "TRADITIONAL",
  };
  const statusMap: Record<string, string> = {
    available: "AVAILABLE",
    reserved: "RESERVED",
    sold: "SOLD",
    rented: "RENTED",
    not_sellable: "NOT_SELLABLE",
    not_marketed: "NOT_MARKETED",
    unknown: "UNKNOWN",
  };

  if (!data.version) throw new Error("Recargá la ficha antes de editar: falta la versión actual de la propiedad.");
  const payload: Record<string, any> = {
    version: data.version,
  };

  if (data.title !== undefined) payload.title = data.title;
  if (data.operation !== undefined) payload.operation = data.operation === "temporal" ? "TEMPORARY" : data.operation.toUpperCase();
  if (data.propertyType !== undefined) payload.category = categoryMap[data.propertyType] || "UNKNOWN";
  if (data.status !== undefined) payload.status = statusMap[data.status] || "UNKNOWN";
  if (data.price !== undefined) {
    payload.price = data.price === null ? null : Number(data.price);
  }
  if (data.currency !== undefined) payload.currency_code = data.currency;
  if (data.city !== undefined) payload.city = data.city;
  if (data.province !== undefined) payload.province = data.province;
  if (data.neighborhood !== undefined) payload.neighborhood = data.neighborhood;
  if (data.sectorName !== undefined) payload.sector_name = data.sectorName;
  if (data.unitNumber !== undefined) payload.unit_number = data.unitNumber;
  if (data.area_m2 !== undefined) payload.area_m2 = data.area_m2 ? Number(data.area_m2) : null;
  if (data.rooms !== undefined) payload.rooms = data.rooms;
  if (data.bedrooms !== undefined) payload.bedrooms = data.bedrooms ?? null;
  if (data.bathrooms !== undefined) payload.bathrooms = data.bathrooms ?? null;
  if (data.coveredAreaM2 !== undefined) payload.covered_area_m2 = data.coveredAreaM2;
  if (data.uncoveredAreaM2 !== undefined) payload.uncovered_area_m2 = data.uncoveredAreaM2;
  if (data.floor !== undefined) payload.floor = data.floor;
  if (data.orientation !== undefined) payload.orientation = data.orientation;
  if (data.disposition !== undefined) payload.disposition = data.disposition;
  if (data.parkingSpaces !== undefined) payload.parking_spaces = data.parkingSpaces;
  if (data.expenses !== undefined || data.expensesCurrency !== undefined) {
    payload.expenses = data.expenses ?? null;
    payload.expenses_currency_code = data.expensesCurrency ?? null;
  }
  if (data.description !== undefined) payload.description = data.description;
  if (data.services !== undefined) payload.services_json = data.services;
  if (data.commercialFeatures !== undefined) payload.commercial_features_json = data.commercialFeatures;

  const response = await apiFetch<ApiEnvelope<ApiProperty>>(`/api/v1/admin/properties/${publicId}`, {
    method: "PATCH",
    body: JSON.stringify(payload),
  });

  return mapProperty(response.data);
}

export type PropertyFeatureInput = {
  group: PropertyFeature["group"];
  code: string;
  label: string;
  value: unknown;
  isFilterable?: boolean;
};

export async function createEverpropPropertyFeature(publicId: string, feature: PropertyFeatureInput) {
  const response = await apiFetch<ApiEnvelope<ApiFeature>>(
    `/api/v1/admin/properties/${encodeURIComponent(publicId)}/features`, {
      method: "POST",
      body: JSON.stringify({
        feature_group: feature.group,
        feature_code: feature.code,
        label: feature.label,
        feature_value: feature.value,
        is_filterable: feature.isFilterable ?? true,
      }),
    },
  );
  return response.data;
}

export async function updateEverpropPropertyFeature(publicId: string, id: number, feature: Partial<PropertyFeatureInput>) {
  return apiFetch<ApiEnvelope<unknown>>(`/api/v1/admin/properties/${encodeURIComponent(publicId)}/features/${id}`, {
    method: "PATCH",
    body: JSON.stringify({
      ...(feature.group !== undefined ? { feature_group: feature.group } : {}),
      ...(feature.code !== undefined ? { feature_code: feature.code } : {}),
      ...(feature.label !== undefined ? { label: feature.label } : {}),
      ...(feature.value !== undefined ? { feature_value: feature.value } : {}),
      ...(feature.isFilterable !== undefined ? { is_filterable: feature.isFilterable } : {}),
    }),
  });
}

export async function deleteEverpropPropertyFeature(publicId: string, id: number) {
  await apiFetch<unknown>(`/api/v1/admin/properties/${encodeURIComponent(publicId)}/features/${id}`, { method: "DELETE" });
}

export async function deleteEverpropProperty(publicId: string): Promise<void> {
  await apiFetch<unknown>(`/api/v1/admin/properties/${encodeURIComponent(publicId)}`, { method: "DELETE" });
}

/** EVP-171: edición de la ficha del proyecto (PUT existente de AdminProjectController). */
export async function updateEverpropProject(publicId: string, payload: Record<string, unknown>) {
  const response = await apiFetch<ApiEnvelope<ApiProject>>(`/api/v1/admin/projects/${encodeURIComponent(publicId)}`, {
    method: "PUT",
    body: JSON.stringify(payload),
  });
  return mapProject(response.data);
}

export type GenerateLotsPayload = {
  projectId: number | string;
  sectorName: string; // Manzana
  lotFrom: number;
  lotTo: number;
  area_m2: number;
  frente_m?: number;
  fondo_m?: number;
  ochava_m2?: number;
  price?: number;
  currency?: "USD" | "ARS";
  cornerLots?: number[];
  cornerPrice?: number;
  cornerArea_m2?: number;
  services?: string[];
  description?: string;
};

export async function generateLotsBatch(payload: GenerateLotsPayload) {
  const response = await apiFetch<{ data: ApiProperty[]; message: string }>("/api/v1/admin/properties/batch-generate", {
    method: "POST",
    body: JSON.stringify({
      project_id: Number(payload.projectId),
      sector_name: payload.sectorName.trim(),
      lot_from: Number(payload.lotFrom),
      lot_to: Number(payload.lotTo),
      area_m2: Number(payload.area_m2),
      frente_m: payload.frente_m ? Number(payload.frente_m) : undefined,
      fondo_m: payload.fondo_m ? Number(payload.fondo_m) : undefined,
      ochava_m2: payload.ochava_m2 ? Number(payload.ochava_m2) : undefined,
      price: payload.price ? Number(payload.price) : null,
      currency_code: payload.price || payload.cornerPrice ? (payload.currency || "USD") : null,
      corner_lots: payload.cornerLots || [],
      corner_price: payload.cornerPrice ? Number(payload.cornerPrice) : null,
      corner_area_m2: payload.cornerArea_m2 ? Number(payload.cornerArea_m2) : null,
      services: normalizeServices(payload.services) || {},
      description: payload.description || undefined,
    }),
  });

  return {
    properties: response.data.map(mapProperty),
    message: response.message,
  };
}

export type ApiNotification = {
  id: string;
  targetUserId: string;
  title: string;
  message: string;
  leadId?: string | null;
  actionUrl?: string | null;
  eventType?: string | null;
  timestamp: string;
  read: boolean;
};

export async function loadEverpropNotifications(): Promise<{
  data: ApiNotification[];
  meta?: { unread_count?: number };
}> {
  const data = await loadAllCrmPages<ApiNotification>("/api/v1/admin/notifications");
  return { data, meta: { unread_count: data.filter((item) => !item.read).length } };
}

export async function markEverpropNotificationRead(id: string): Promise<void> {
  await apiFetch(`/api/v1/admin/notifications/${id}/read`, {
    method: "PATCH",
  });
}

export async function markEverpropNotificationUnread(id: string): Promise<void> {
  await apiFetch(`/api/v1/admin/notifications/${encodeURIComponent(id)}/unread`, { method: "PATCH" });
}

export async function archiveEverpropNotification(id: string): Promise<void> {
  await apiFetch(`/api/v1/admin/notifications/${encodeURIComponent(id)}`, { method: "DELETE" });
}

export async function markAllEverpropNotificationsRead(): Promise<void> {
  await apiFetch("/api/v1/admin/notifications/mark-all-read", {
    method: "POST",
  });
}

export async function clearAllEverpropNotifications(): Promise<void> {
  await apiFetch("/api/v1/admin/notifications", {
    method: "DELETE",
  });
}

export const STAGE_FRONTEND_TO_API: Record<string, string> = {
  new: "NEW",
  contacted: "CONTACTED",
  visiting: "VISIT_SCHEDULED",
  negotiation: "NEGOTIATION",
  closing: "WON",
  discarded: "LOST",
};

export async function updateEverpropLeadStage(leadPublicId: string, stage: string) {
  const apiStage = STAGE_FRONTEND_TO_API[stage] || stage.toUpperCase();
  return apiFetch<{ status: string; data: any }>(`/api/v1/admin/leads/${leadPublicId}`, {
    method: "PATCH",
    body: JSON.stringify({ stage: apiStage }),
  });
}

export async function updateEverpropLeadPropertyStatus(
  leadPublicId: string,
  propertyPublicId: string,
  status: string
) {
  return apiFetch<{ status: string; data: any }>(
    `/api/v1/admin/leads/${leadPublicId}/properties/${propertyPublicId}`,
    {
      method: "PATCH",
      body: JSON.stringify({ status }),
    }
  );
}




export type TodayVisits = {
  data: { id: string; lead: { id: string | null; name: string }; scheduledAt: string; notes?: string; propertyTitle?: string | null }[];
  meta: { total: number; date: string; timezone: string };
};

export function loadEverpropTodayVisits(agentId?: string): Promise<TodayVisits> {
  const query = agentId && agentId !== "all" ? `?agent_id=${encodeURIComponent(agentId)}` : "";
  return apiFetch<TodayVisits>(`/api/v1/admin/visits/today${query}`);
}

export function loadEverpropVisits() {
  return loadAllCrmPages<Visit & { leadName: string; agentName?: string }>("/api/v1/admin/visits");
}
export async function createEverpropVisit(data: { lead_id?: string; property_id?: string; agent_id?: string; guest_name?: string; guest_phone?: string; guest_email?: string; scheduled_at: string; notes?: string }) {
  const result = await apiFetch("/api/v1/admin/visits", { method: "POST", body: JSON.stringify(data) });
  notifyCrmUpdated();
  return result;
}
export async function cancelEverpropVisit(id: string) {
  const result = await apiFetch(`/api/v1/admin/visits/${id}/cancel`, { method: "PATCH" });
  notifyCrmUpdated();
  return result;
}

