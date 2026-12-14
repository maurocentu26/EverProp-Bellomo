import type { Metadata } from "next";
import { MessengerCallback } from "@/components/admin/MessengerCallback";

export const metadata: Metadata = { title: "Conectar Facebook Messenger | EverProp", robots: { index: false, follow: false }, referrer: "origin" };

export default function MessengerCallbackPage() {
  return <MessengerCallback />;
}
