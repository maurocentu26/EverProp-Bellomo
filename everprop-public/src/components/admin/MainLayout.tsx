"use client"

import Link from "next/link";
import { useEffect } from "react";
import { usePathname, useRouter } from "next/navigation";
import { toast, Toaster } from "sonner";
import { useAuth } from "@/lib/auth-context";
import { useTheme } from "@/components/theme/ThemeProvider";
import { isMockDataMode } from "@/lib/data-mode";
import { Loader2, ShieldAlert } from "lucide-react";

import { SidebarProvider } from "../ui/sidebar";
import { AppSidebar } from "@/components/sidebar/Sidebar";
import { AdminNavbar } from "@/components/admin/AdminNavbar";
import { PanelTextSizeProvider } from "@/components/theme/PanelTextSize";

type Props = {
    children: React.ReactNode;
};

export default function MainLayout({ children }: Props) {
    const pathname = usePathname();
    const conversationsWorkspace = pathname === "/admin/conversaciones" || pathname === "/admin/probar-asistente";
    const router = useRouter();
    const { currentUser, isLoaded, invalidateSession } = useAuth();
    const { theme } = useTheme();
    const currentUserId = currentUser?.id;

    useEffect(() => {
        if (!isLoaded) return;

        if (!currentUser) {
            router.replace("/login");
            return;
        }

        if (!isMockDataMode && currentUser.source !== "api") {
            invalidateSession();
            router.replace("/login");
        }
    }, [currentUser, invalidateSession, isLoaded, router]);

    const rotatorRouteAllowed = pathname.startsWith("/admin/leads") || pathname.startsWith("/admin/properties") || pathname.startsWith("/admin/projects");

    useEffect(() => {
        if (currentUser?.role === "ROTATOR" && !rotatorRouteAllowed) router.replace("/admin/leads");
    }, [currentUser, rotatorRouteAllowed, router]);

    // EVP-212: the client's QA account only has the test page and its own conversations.
    const testerRouteBlocked = currentUser?.role === "TESTER" && !conversationsWorkspace;

    useEffect(() => {
        if (testerRouteBlocked) router.replace("/admin/probar-asistente");
    }, [testerRouteBlocked, router]);

    useEffect(() => {
        if (!currentUserId) return;

        try {
            const channel = new BroadcastChannel("everprop_events");
            channel.onmessage = (event) => {
                if (event.data?.type === "LEAD_REASSIGNED" && event.data?.targetAgentId === currentUserId) {
                    toast.info(`Nuevo lead asignado: ${event.data.leadName}`, { duration: 5000 });
                }
            };
            return () => channel.close();
        } catch (e) {
            console.error(e);
        }
    }, [currentUserId]);

    // Installable app + offline notice: same script and scope as push, so this reuses that registration.
    useEffect(() => {
        if (!currentUserId || !("serviceWorker" in navigator)) return;
        void navigator.serviceWorker.register("/notifications-sw.js").catch(() => {});
    }, [currentUserId]);

    useEffect(() => {
        const frame = window.requestAnimationFrame(() => {
            document.querySelector<HTMLElement>('[data-admin-scroll-container="true"]')?.scrollTo({ top: 0, behavior: "instant" });
        });
        return () => window.cancelAnimationFrame(frame);
    }, [pathname]);

    useEffect(() => {
        if (!isMockDataMode || pathname !== "/admin") {
            return;
        }

        const scrollContainer = document.querySelector<HTMLElement>('[data-admin-scroll-container="true"]');
        if (!scrollContainer) {
            return;
        }

        const syncScrollTarget = () => {
            const hash = window.location.hash.replace(/^#/, "");

            if (!hash) {
                scrollContainer.scrollTo({ top: 0, behavior: "auto" });
                return;
            }

            if (hash === "settings") {
                scrollContainer.scrollTo({ top: scrollContainer.scrollHeight, behavior: "smooth" });
                return;
            }

            const targetSection = document.getElementById(hash);
            targetSection?.scrollIntoView({ block: "start", behavior: "smooth" });
        };

        const animationFrameId = window.requestAnimationFrame(syncScrollTarget);
        window.addEventListener("hashchange", syncScrollTarget);

        return () => {
            window.cancelAnimationFrame(animationFrameId);
            window.removeEventListener("hashchange", syncScrollTarget);
        };
    }, [pathname]);

    if (!isLoaded || !currentUser || (!isMockDataMode && currentUser.source !== "api")) {
        return (
            <div className="flex min-h-screen items-center justify-center bg-slate-950 text-white" role="status">
                <Loader2 className="mr-3 h-5 w-5 animate-spin text-blue-400" aria-hidden="true" />
                Verificando sesión…
            </div>
        );
    }

    return (
        <PanelTextSizeProvider key={currentUser.id} userId={currentUser.id}>
        <div className={`admin-workspace min-h-screen overflow-x-hidden bg-background text-foreground ${conversationsWorkspace ? "conversations-workspace" : ""} ${currentUser.role === "ADVISOR" || currentUser.role === "ADMIN" ? "advisor-mobile-shell" : ""}`}>
            <SidebarProvider defaultOpen>
                <div className="flex h-dvh w-full overflow-hidden">
                    {!conversationsWorkspace && <AppSidebar />}
                    <div className="flex min-w-0 flex-1 flex-col">
                        {!conversationsWorkspace && <AdminNavbar />}
                        <main id="admin-content" tabIndex={-1} data-admin-scroll-container="true" className={`min-h-0 flex-1 overflow-x-hidden bg-background ${conversationsWorkspace ? "overflow-hidden" : "overflow-y-auto p-4 sm:p-6 lg:p-8"}`}>
                            <div className={conversationsWorkspace ? "flex h-full min-h-0 w-full flex-col" : "admin-page-width mx-auto w-full max-w-[100rem] space-y-6"}>
                                {currentUser.role === "ADVISOR" && !["/admin", "/admin/leads", "/admin/conversaciones"].includes(pathname) && <Link href={pathname.startsWith("/admin/leads/") ? "/admin/leads" : "/admin"} className="advisor-back">‹ Atrás</Link>}
                                {testerRouteBlocked ? <p role="status">Abriendo pruebas del asistente…</p> : currentUser.role === "ROTATOR" && !rotatorRouteAllowed ? <p>Abriendo asignación de leads…</p> : children}
                            </div>
                        </main>
                    </div>
                </div>
            </SidebarProvider>
            {/* The panel's only Toaster (EVP-168): without it every toast() was silent. Inside the shell so the advisor dock can push it up via --toast-offset-bottom. */}
            <Toaster theme={theme} position="bottom-right" richColors closeButton containerAriaLabel="Avisos" toastOptions={{ closeButtonAriaLabel: "Cerrar aviso" }} offset={{ bottom: "var(--toast-offset-bottom, 24px)" }} mobileOffset={{ bottom: "var(--toast-offset-bottom, 16px)" }} />
        </div>
        </PanelTextSizeProvider>
    );
}
