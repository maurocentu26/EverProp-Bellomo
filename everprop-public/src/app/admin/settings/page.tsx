"use client";

import Link from "next/link";
import { useMemo, useState, type ReactNode } from "react";
import {
  Bell,
  Bot,
  Clock3,
  LayoutGrid,
  Palette,
  Plug,
  Search,
  ShieldCheck,
  SlidersHorizontal,
  Sparkles,
  UserRound,
  X,
} from "lucide-react";
import { useCurrentSession } from "@/hooks/use-current-session";
import { ThemeToggle } from "@/components/theme/ThemeToggle";
import { PanelTextSizeControl } from "@/components/theme/PanelTextSize";
import { PushPreferences } from "@/components/admin/PushPreferences";
import { WhatsAppConnect } from "@/components/admin/WhatsAppConnect";
import { InstagramConnect } from "@/components/admin/InstagramConnect";
import { MessengerConnect } from "@/components/admin/MessengerConnect";
import { AiSettings } from "@/components/admin/AiSettings";
import { BusinessHoursSettings } from "@/components/admin/BusinessHoursSettings";
import { PortfolioSettings } from "@/components/admin/PortfolioSettings";

type SettingsCategoryId = "all" | "general" | "channels" | "operations";

type SettingsEntry = {
  id: string;
  category: Exclude<SettingsCategoryId, "all">;
  title: string;
  subtitle: string;
  keywords: string;
  icon: ReactNode;
  iconTone: string;
  content: ReactNode;
};

function normalizeSearch(value: string): string {
  return value
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .trim();
}

function InstagramLogo() {
  return (
    <svg viewBox="0 0 24 24" className="size-5" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="1.9" strokeLinecap="round" strokeLinejoin="round">
      <rect x="2.5" y="2.5" width="19" height="19" rx="5.5" />
      <circle cx="12" cy="12" r="4.2" />
      <circle cx="17.6" cy="6.4" r="1.1" fill="currentColor" stroke="none" />
    </svg>
  );
}

function WhatsAppLogo() {
  return (
    <svg viewBox="0 0 24 24" className="size-5" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
      <path d="M20.5 11.7a8.5 8.5 0 0 1-12.5 7.5L3.5 20.5l1.4-4.3a8.5 8.5 0 1 1 15.6-4.5Z" />
      <path d="M9.3 8.8c.2-.4.4-.4.7-.4h.5c.2 0 .4.1.5.4l.7 1.7c.1.2.1.5-.1.7l-.5.6c-.1.1-.2.3-.1.5.4.8 1.2 1.6 2 2 .2.1.4 0 .5-.1l.6-.5c.2-.2.5-.2.7-.1l1.7.7c.3.1.4.3.4.5v.5c0 .3 0 .5-.4.7-.5.3-1.4.5-2.6.1-1.6-.5-3.4-2.1-4.2-3.7-.7-1.4-.5-2.5-.1-3.1Z" fill="currentColor" stroke="none" />
    </svg>
  );
}

function MessengerLogo() {
  return (
    <svg viewBox="0 0 24 24" className="size-5" aria-hidden="true" fill="none" stroke="currentColor" strokeWidth="1.8" strokeLinecap="round" strokeLinejoin="round">
      <path d="M12 3C6.8 3 2.8 6.8 2.8 11.6c0 2.7 1.3 5.1 3.4 6.7V21l2.8-1.5c.9.3 2 .4 3 .4 5.2 0 9.2-3.8 9.2-8.3C21.2 6.8 17.2 3 12 3Z" />
      <path d="m7.8 13.7 3-3.2 2.1 1.7 3.2-2.2-3 3.3-2.1-1.7-3.2 2.1Z" fill="currentColor" stroke="none" />
    </svg>
  );
}

const CATEGORIES: Array<{
  id: SettingsCategoryId;
  label: string;
  description: string;
  icon: typeof LayoutGrid;
}> = [
  { id: "all", label: "Todas", description: "Vista completa de tu espacio de trabajo", icon: LayoutGrid },
  { id: "general", label: "General", description: "Cuenta, apariencia, lectura y avisos", icon: SlidersHorizontal },
  { id: "channels", label: "Canales", description: "WhatsApp, Instagram y Messenger", icon: Plug },
  { id: "operations", label: "Operación e IA", description: "Asistente, horarios y cartera", icon: Sparkles },
];

export default function SettingsPage() {
  const { user, isAdvisor } = useCurrentSession();
  const [activeCategory, setActiveCategory] = useState<SettingsCategoryId>("all");
  const [query, setQuery] = useState("");

  const entries: SettingsEntry[] = useMemo(
    () => [
      {
        id: "account",
        category: "general",
        title: "Tu cuenta",
        subtitle: "Identidad y correo con los que ingresás al panel.",
        keywords: "cuenta perfil usuario nombre correo email sesion",
        icon: <UserRound className="size-5" aria-hidden="true" />,
        iconTone: "settings-icon-slate",
        content: (
          <dl className="grid gap-4 text-sm sm:grid-cols-2">
            <div>
              <dt className="text-muted-foreground">Nombre</dt>
              <dd className="mt-1 break-words font-medium">{user?.name || "Sin datos"}</dd>
            </div>
            <div>
              <dt className="text-muted-foreground">Correo</dt>
              <dd className="mt-1">{user?.email || "Sin datos"}</dd>
            </div>
          </dl>
        ),
      },
      {
        id: "appearance",
        category: "general",
        title: "Apariencia y lectura",
        subtitle: "Tema visual y escala de texto del panel.",
        keywords: "apariencia lectura tema claro oscuro dark light tamano texto chica grande contraste",
        icon: <Palette className="size-5" aria-hidden="true" />,
        iconTone: "settings-icon-indigo",
        content: (
          <div>
            <div className="flex flex-wrap items-center justify-between gap-4 border-b border-border pb-4">
              <div>
                <h3 className="text-sm font-medium">Modo claro u oscuro</h3>
                <p className="mt-1 text-sm text-muted-foreground">Elegí el contraste que te resulte más cómodo.</p>
              </div>
              <ThemeToggle showLabel />
            </div>
            <div className="flex flex-wrap items-center justify-between gap-4 pt-4">
              <div>
                <h3 className="text-sm font-medium">Tamaño del texto</h3>
                <p className="mt-1 text-sm text-muted-foreground">Chica o Grande, un 20 % mayor.</p>
              </div>
              <PanelTextSizeControl showLabel />
            </div>
          </div>
        ),
      },
      {
        id: "notifications",
        category: "general",
        title: "Notificaciones y avisos",
        subtitle: "Alertas push en este dispositivo e historial de avisos.",
        keywords: "notificaciones avisos push alertas dispositivo campana mensajes",
        icon: <Bell className="size-5" aria-hidden="true" />,
        iconTone: "settings-icon-amber",
        content: (
          <div className="space-y-4">
            <PushPreferences />
            <div className="border-t border-border pt-3">
              <Link
                href="/admin/notifications"
                className="inline-flex min-h-11 items-center gap-2 rounded-xl border border-border px-4 text-sm font-semibold hover:bg-muted"
              >
                <Bell className="size-4" aria-hidden="true" />
                Ver mis notificaciones
              </Link>
            </div>
          </div>
        ),
      },
      {
        id: "whatsapp",
        category: "channels",
        title: "WhatsApp Business",
        subtitle: "Conexión del número oficial de WhatsApp con Meta.",
        keywords: "whatsapp waba meta canal mensajes telefono conectar desconectar",
        icon: <WhatsAppLogo />,
        iconTone: "settings-icon-whatsapp",
        content: <WhatsAppConnect />,
      },
      {
        id: "instagram",
        category: "channels",
        title: "Instagram",
        subtitle: "Vinculación de mensajes directos de Instagram.",
        keywords: "instagram ig dm meta redes sociales mensajes conectar",
        icon: <InstagramLogo />,
        iconTone: "settings-icon-instagram",
        content: <InstagramConnect />,
      },
      {
        id: "messenger",
        category: "channels",
        title: "Facebook Messenger",
        subtitle: "Conexión de tu página de Facebook para recibir consultas.",
        keywords: "messenger facebook fb meta pagina chat mensajes conectar",
        icon: <MessengerLogo />,
        iconTone: "settings-icon-messenger",
        content: <MessengerConnect />,
      },
      {
        id: "ai",
        category: "operations",
        title: "Inteligencia artificial",
        subtitle: "Modo de respuesta del asistente y copiloto por canal.",
        keywords: "ia inteligencia artificial asistente copiloto autonomo sugerencias bot respuestas automaticas",
        icon: <Bot className="size-5" aria-hidden="true" />,
        iconTone: "settings-icon-violet",
        content: <AiSettings />,
      },
      {
        id: "hours",
        category: "operations",
        title: "Horarios de atención",
        subtitle: "Días hábiles, feriados y mensaje fuera de horario.",
        keywords: "horarios atencion feriados mensaje ausencia dias abierto cerrado agenda",
        icon: <Clock3 className="size-5" aria-hidden="true" />,
        iconTone: "settings-icon-blue",
        content: <BusinessHoursSettings />,
      },
      {
        id: "portfolio",
        category: "operations",
        title: "Cartera de protección",
        subtitle: "Reglas de protección y renovación de leads por asesor.",
        keywords: "cartera proteccion leads renovacion dias seguimientos vencimiento",
        icon: <ShieldCheck className="size-5" aria-hidden="true" />,
        iconTone: "settings-icon-emerald",
        content: <PortfolioSettings />,
      },
    ],
    [user?.email, user?.name],
  );

  const normalizedQuery = normalizeSearch(query);

  const filteredEntries = useMemo(() => {
    return entries.filter((entry) => {
      if (normalizedQuery) {
        const haystack = normalizeSearch(`${entry.title} ${entry.subtitle} ${entry.keywords}`);
        return haystack.includes(normalizedQuery);
      }
      return activeCategory === "all" || entry.category === activeCategory;
    });
  }, [activeCategory, entries, normalizedQuery]);

  const groupedCategories = useMemo(() => {
    const visibleCategories = CATEGORIES.filter((cat) => cat.id !== "all") as Array<
      (typeof CATEGORIES)[number] & { id: Exclude<SettingsCategoryId, "all"> }
    >;
    return visibleCategories
      .map((cat) => ({
        ...cat,
        items: filteredEntries.filter((entry) => entry.category === cat.id),
      }))
      .filter((group) => group.items.length > 0);
  }, [filteredEntries]);

  return (
    <div className="settings-view settings-saas mx-auto w-full max-w-6xl space-y-6 pb-8">
      <header className="settings-saas-header">
        <div className="settings-saas-title-row">
          {!isAdvisor && <Link href="/admin" className="settings-back">Atrás</Link>}
          <div>
            <h1 className="text-2xl font-bold tracking-tight">Configuración</h1>
            <p className="mt-1 text-sm text-muted-foreground">
              Preferencias, canales conectados y reglas operativas de tu panel.
            </p>
          </div>
        </div>
        <div className="settings-saas-search" role="search">
          <Search className="settings-saas-search-icon size-4" aria-hidden="true" />
          <input
            type="search"
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            aria-label="Buscar configuraciones"
            placeholder="Buscar configuración (Instagram, IA, horarios, tema…)"
            className="settings-saas-search-input"
          />
          {query && (
            <button
              type="button"
              onClick={() => setQuery("")}
              aria-label="Limpiar búsqueda"
              title="Limpiar búsqueda"
              className="settings-saas-search-clear"
            >
              <X className="size-4" aria-hidden="true" />
            </button>
          )}
        </div>
      </header>

      <div className="settings-saas-layout">
        <nav aria-label="Secciones de configuración" className="settings-saas-nav">
          {CATEGORIES.map((category) => {
            const Icon = category.icon;
            const isActive = !normalizedQuery && activeCategory === category.id;
            const count = category.id === "all"
              ? entries.length
              : entries.filter((item) => item.category === category.id).length;
            return (
              <button
                key={category.id}
                type="button"
                aria-current={isActive ? "page" : undefined}
                onClick={() => {
                  setQuery("");
                  setActiveCategory(category.id);
                }}
                className="settings-saas-nav-item"
              >
                <Icon className="size-4 shrink-0" aria-hidden="true" />
                <span className="settings-saas-nav-label">{category.label}</span>
                <span className="settings-saas-nav-count">{count}</span>
              </button>
            );
          })}
        </nav>

        <div className="settings-saas-content">
          {groupedCategories.length === 0 ? (
            <section className="settings-saas-empty" role="status">
              <Search className="size-7 text-muted-foreground" aria-hidden="true" />
              <h2>No encontramos configuraciones para «{query.trim()}»</h2>
              <p className="text-muted-foreground">
                Probá buscando por canal (WhatsApp, Instagram, Messenger), IA, horarios, cartera o apariencia.
              </p>
              <button type="button" onClick={() => setQuery("")} className="mt-2">
                Limpiar búsqueda
              </button>
            </section>
          ) : (
            groupedCategories.map((group) => {
              const GroupIcon = group.icon;
              return (
                <section key={group.id} aria-labelledby={`settings-group-${group.id}`} className="settings-saas-group">
                  <div className="settings-saas-group-head">
                    <span className="settings-saas-group-icon" aria-hidden="true">
                      <GroupIcon className="size-4" />
                    </span>
                    <div>
                      <h2 id={`settings-group-${group.id}`}>{group.label}</h2>
                      <p className="text-muted-foreground">{group.description}</p>
                    </div>
                  </div>

                  <div className="settings-saas-cards">
                    {group.items.map((item) => (
                      <article key={item.id} className="settings-saas-card">
                        <div className="settings-saas-card-head">
                          <span className={`settings-saas-icon ${item.iconTone}`} aria-hidden="true">
                            {item.icon}
                          </span>
                          <div className="min-w-0">
                            <h3 className="font-semibold">{item.title}</h3>
                            <p className="text-muted-foreground">{item.subtitle}</p>
                          </div>
                        </div>
                        <div className="settings-saas-card-body">{item.content}</div>
                      </article>
                    ))}
                  </div>
                </section>
              );
            })
          )}
        </div>
      </div>
    </div>
  );
}
