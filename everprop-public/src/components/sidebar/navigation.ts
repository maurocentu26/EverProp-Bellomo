import { isReleaseRouteVisible } from "@/lib/release-visibility";
import { 
  BarChart3,
  Home, 
  Building2, 
  Users, 
  CalendarDays, 
  Settings, 
  Plus,
  HardHat,
  Map,
  ReceiptText,
  MessagesSquare,
  CalendarCheck,
  BookOpenCheck,
  Bot,
  Globe,
  ShieldCheck,
  Clapperboard,
  type LucideIcon
} from "lucide-react";

export interface NavChild {
  title: string;
  href: string;
  icon?: LucideIcon;
}

export interface NavItem {
  title: string;
  href: string;
  icon: LucideIcon;
  matchPath?: string;
  hash?: string;
  children?: NavChild[];
}

export interface NavGroup {
  label: string;
  items: NavItem[];
}

type NavigationAccess = {
  isEngineer: boolean;
  isMockMode: boolean;
  isAdvisor?: boolean;
  isTenantAdmin?: boolean;
  canTestAssistant?: boolean;
  canViewCommercialStats?: boolean;
};

export const advisorNavigationGroups: NavGroup[] = [
  {
    label: "Mi Gestión",
    items: [
      { title: "Estadísticas", href: "/admin/estadisticas", icon: BarChart3, matchPath: "/admin/estadisticas" },
      { title: "Mi Día", href: "/admin", icon: Home, matchPath: "/admin" },
      { title: "Conversaciones", href: "/admin/conversaciones", icon: MessagesSquare, matchPath: "/admin/conversaciones" },
      { title: "Solicitudes de visita", href: "/admin/solicitudes-visita", icon: CalendarCheck, matchPath: "/admin/solicitudes-visita" },
      { 
        title: "Mis Leads", 
        href: "/admin/leads", 
        icon: Users, 
        matchPath: "/admin/leads",
        children: [{ title: "Nuevo Lead", href: "/admin/leads/new", icon: Plus }]
      },
      { title: "Mi Cartera", href: "/admin/cartera", icon: ShieldCheck, matchPath: "/admin/cartera" },
      { title: "Mi Agenda", href: "/admin/agenda", icon: CalendarDays, matchPath: "/admin/agenda" },
      { title: "Cobranzas & Cuotas", href: "/admin/cobranzas", icon: ReceiptText, matchPath: "/admin/cobranzas" },
    ]
  },
  {
    label: "Catálogo & Disponibilidad",
    items: [
      { 
        title: "Activos & Unidades", 
        href: "/admin/properties", 
        icon: Building2, 
        matchPath: "/admin/properties",
      },
      { title: "Proyectos & Desarrollos", href: "/admin/desarrollos", icon: HardHat, matchPath: "/admin/desarrollos" },
      { title: "Matriz de Lotes", href: "/admin/inventory-matrix", icon: Map, matchPath: "/admin/inventory-matrix" },
    ]
  }
];

export const navigationGroups: NavGroup[] = [
  {
    label: "Desarrollos",
    items: [
      { title: "Dashboard", href: "/admin#dashboard", icon: Home, hash: "#dashboard" },
      { title: "Proyectos", href: "/admin/desarrollos", icon: HardHat, matchPath: "/admin/desarrollos" },
      { title: "Inventario", href: "/admin/inventory-matrix", icon: Map, matchPath: "/admin/inventory-matrix" },
    ]
  },
  {
    label: "Comercializadora",
    items: [
      { title: "Estadísticas", href: "/admin/estadisticas", icon: BarChart3, matchPath: "/admin/estadisticas" },
      { title: "Conversaciones", href: "/admin/conversaciones", icon: MessagesSquare, matchPath: "/admin/conversaciones" },
      { title: "Solicitudes de visita", href: "/admin/solicitudes-visita", icon: CalendarCheck, matchPath: "/admin/solicitudes-visita" },
      { title: "Conocimiento IA", href: "/admin/conocimiento", icon: BookOpenCheck, matchPath: "/admin/conocimiento" },
      { 
        title: "Activos", 
        href: "/admin/properties", 
        icon: Building2, 
        matchPath: "/admin/properties",
        children: [{ title: "Nueva Unidad", href: "/admin/properties/new", icon: Plus }]
      },
      { 
        title: "Leads", 
        href: "/admin/leads", 
        icon: Users, 
        matchPath: "/admin/leads",
        children: [{ title: "Nuevo Lead", href: "/admin/leads/new", icon: Plus }]
      },
      { title: "Cartera", href: "/admin/cartera", icon: ShieldCheck, matchPath: "/admin/cartera" },
    ]
  },
  {
    label: "Gestión",
    items: [
      { title: "Agenda", href: "/admin/agenda", icon: CalendarDays, matchPath: "/admin/agenda" },
      { title: "Cobranzas", href: "/admin/cobranzas", icon: ReceiptText, matchPath: "/admin/cobranzas" },
      { title: "Configuración", href: "/admin/settings", icon: Settings, matchPath: "/admin/settings" },
      {
        title: "Web",
        href: "/admin/web",
        icon: Globe,
        matchPath: "/admin/web",
        children: [{ title: "Promociones", href: "/admin/web/promociones", icon: Clapperboard }]
      },
    ]
  }
];

export const navigationConfig: NavItem[] = navigationGroups.flatMap(g => g.items).filter(item => isReleaseRouteVisible(item.href));

export function getAvailableNavigationGroups({
  isEngineer,
  isAdvisor,
  isTenantAdmin,
  canTestAssistant,
  canViewCommercialStats,
}: NavigationAccess): NavGroup[] {
  if (isAdvisor) {
    return advisorNavigationGroups.map(group => ({...group, items: group.items.filter(item => isReleaseRouteVisible(item.href) && (item.href !== "/admin/estadisticas" || !!canViewCommercialStats))}));
  }

  if (isEngineer) {
    return navigationGroups.map(group => ({...group, items: group.items.filter(item => isReleaseRouteVisible(item.href) && (item.href !== "/admin/estadisticas" || !!canViewCommercialStats))}))
      .map((group) => {
        if (group.label !== "Gestión") return group;
        return {
          ...group,
          items: group.items.filter((item) => !["Agenda", "Cobranzas"].includes(item.title)),
        };
      })
      .filter((group) => group.label !== "Comercializadora");
  }

  return navigationGroups.map(group => {
    if (group.label === "Comercializadora" && (canTestAssistant ?? isTenantAdmin)) {
      return {...group, items: [...group.items, {title: "Probar asistente", href: "/admin/probar-asistente", icon: Bot, matchPath: "/admin/probar-asistente"}]};
    }
    if (group.label === "Gestión" && isTenantAdmin) {
      return {...group, items: [...group.items, {title: "Alta de usuarios", href: "/admin/asesores", icon: Users, matchPath: "/admin/asesores"}]};
    }
    return group;
  }).map(group => ({...group, items: group.items.filter(item => isReleaseRouteVisible(item.href) && (item.href !== "/admin/estadisticas" || !!canViewCommercialStats))})).filter(group => group.items.length > 0);
}
