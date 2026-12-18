"use client";

import { useState, type ReactElement } from "react";
import Link from "next/link";
import { BarChart3, CalendarPlus, ChevronDown, ClipboardCheck, Plus, UserPlus } from "lucide-react";
import { Sheet, SheetContent, SheetDescription, SheetTitle, SheetTrigger } from "@/components/ui/sheet";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";

/** Opens the month balance on Mi Día from anywhere (EVP-216): an event when already there, the hash otherwise. */
export const MONTH_BALANCE_EVENT = "everprop:month-balance";

const ACTIONS = [
  { href: "/admin/leads/new", label: "Nuevo lead", hint: "Cargar un cliente que llamó o escribió", Icon: UserPlus },
  { href: "/admin/leads", label: "Registrar resultado", hint: "Elegí el cliente y anotá qué pasó", Icon: ClipboardCheck },
  { href: "/admin/agenda", label: "Agendar visita", hint: "Abrí tu agenda para elegir día y hora", Icon: CalendarPlus },
] as const;

/** Mobile "+" menu: the creation shortcuts that used to crowd the Mi Día heading. */
export function QuickActionsSheet({ trigger, onBalance, showStats = false }: { trigger: ReactElement; onBalance: () => void; showStats?: boolean }) {
  const [open, setOpen] = useState(false);
  const close = () => setOpen(false);
  return (
    <Sheet open={open} onOpenChange={setOpen}>
      <SheetTrigger render={trigger} />
      <SheetContent side="bottom" className="quick-actions-sheet">
        <SheetTitle className="quick-actions-title">¿Qué querés hacer?</SheetTitle>
        <SheetDescription className="sr-only">Accesos rápidos para crear y registrar</SheetDescription>
        <nav aria-label="Acciones rápidas" className="quick-actions-list">
          {ACTIONS.map(({ href, label, hint, Icon }) => (
            <Link key={href} href={href} onClick={close}>
              <span className="quick-actions-icon" aria-hidden><Icon /></span>
              <span><strong>{label}</strong><small>{hint}</small></span>
            </Link>
          ))}
          {showStats ? (
            <Link href="/admin/estadisticas" className="quick-actions-secondary" onClick={close}>
              <BarChart3 aria-hidden />Ver estadísticas
            </Link>
          ) : (
            <button type="button" className="quick-actions-secondary" onClick={() => { close(); onBalance(); }}>
              <BarChart3 aria-hidden />Balance del mes
            </button>
          )}
        </nav>
      </SheetContent>
    </Sheet>
  );
}

/** Desktop "+ Crear" (EVP-220): the same shortcuts as the phone sheet, as a dropdown under the button. */
export function QuickActionsMenu({ showStats }: { showStats: boolean }) {
  return (
    <DropdownMenu>
      <DropdownMenuTrigger className="mi-day-primary quick-actions-menu-trigger"><Plus aria-hidden />Crear<ChevronDown aria-hidden /></DropdownMenuTrigger>
      <DropdownMenuContent align="end" sideOffset={8} className="quick-actions-menu">
        {ACTIONS.map(({ href, label, hint, Icon }) => (
          <DropdownMenuItem key={href} render={<Link href={href} />}>
            <span className="quick-actions-icon" aria-hidden><Icon /></span>
            <span><strong>{label}</strong><small>{hint}</small></span>
          </DropdownMenuItem>
        ))}
        {showStats && <>
          <DropdownMenuSeparator />
          <DropdownMenuItem render={<Link href="/admin/estadisticas" />}><BarChart3 aria-hidden />Ver estadísticas</DropdownMenuItem>
        </>}
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
