"use client";

import { useState } from "react";
import Link from "next/link";
import { LogOut, Settings } from "lucide-react";
import { Avatar, AvatarFallback } from "@/components/ui/avatar";
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover";
import { PanelTextSizeOptions } from "@/components/theme/PanelTextSize";
import { useTheme, type ColorTheme } from "@/components/theme/ThemeProvider";
import { useAuth } from "@/lib/auth-context";
import { cn } from "@/lib/utils";

/** Avatar menu (EVP-216): one-time preferences live here instead of taking toolbar space on phones. */
export function AdminAccountMenu({ soundEnabled, onToggleSound }: { soundEnabled: boolean; onToggleSound: () => void }) {
  const { currentUser, logout } = useAuth();
  const { theme, setTheme } = useTheme();
  const name = currentUser?.name || "Cargando...";
  const role = currentUser?.title || "";
  const [open, setOpen] = useState(false);
  return (
    <Popover open={open} onOpenChange={setOpen}>
      <PopoverTrigger
        aria-label={`Cuenta y preferencias de ${name}`}
        title={`${name}${role ? ` · ${role}` : ""}`}
        className="relative ml-0.5 sm:ml-1 flex size-11 min-h-11 min-w-11 items-center justify-center rounded-xl focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
      >
        <Avatar className="size-9 sm:size-10 rounded-xl border border-slate-200 dark:border-slate-800 shadow-2xs">
          <AvatarFallback className="bg-blue-600 text-xs font-bold text-white rounded-xl">{currentUser?.avatar || "??"}</AvatarFallback>
        </Avatar>
      </PopoverTrigger>
      <PopoverContent align="end" sideOffset={8} className="account-menu w-80 max-w-[calc(100vw-1.5rem)] p-4">
        <div className="flex items-center gap-3">
          <Avatar className="size-11 rounded-full"><AvatarFallback className="bg-blue-600 text-sm font-bold text-white">{currentUser?.avatar || "??"}</AvatarFallback></Avatar>
          <div className="min-w-0"><p className="truncate font-bold">{name}</p>{role && <p className="truncate text-sm text-muted-foreground">{role}</p>}</div>
        </div>
        <fieldset className="mt-4">
          <legend className="text-sm font-bold">Tema</legend>
          <div className="account-menu-segment mt-2">
            {([["light", "Claro"], ["dark", "Oscuro"]] as [ColorTheme, string][]).map(([value, label]) => (
              <button key={value} type="button" aria-pressed={theme === value} onClick={() => setTheme(value)}>{label}</button>
            ))}
          </div>
        </fieldset>
        <div className="mt-4"><PanelTextSizeOptions /></div>
        <label className="mt-3 flex min-h-11 items-center justify-between gap-3 text-sm font-semibold">
          Sonido de avisos
          <input type="checkbox" checked={soundEnabled} onChange={onToggleSound} className="size-5 accent-blue-600" />
        </label>
        <div className="mt-2 border-t border-border pt-2">
          <Link href="/admin/settings" className="account-menu-row" onClick={() => setOpen(false)}><Settings aria-hidden />Configuración</Link>
          <button type="button" onClick={() => void logout()} className={cn("account-menu-row", "text-rose-600 dark:text-rose-300")}><LogOut aria-hidden />Cerrar sesión</button>
        </div>
      </PopoverContent>
    </Popover>
  );
}
