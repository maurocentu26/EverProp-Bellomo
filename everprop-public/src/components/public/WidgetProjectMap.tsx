"use client";

import { useEffect, useRef, useState } from "react";
import "leaflet/dist/leaflet.css";
import styles from "./ChatRichContent.module.css";

type Coordinates = { lat: number; lng: number };
type NearbyPlace = Coordinates & { name: string; category: "SCHOOL" | "HEALTHCARE" | "ACCESS" };

export type WidgetProjectLocation = {
  map: Coordinates | null;
  link: string | null;
  nearby: NearbyPlace[];
};

const categories = { SCHOOL: "Educación", HEALTHCARE: "Salud", ACCESS: "Acceso" };

function MapCanvas({ center, nearby, project }: { center: Coordinates; nearby: NearbyPlace[]; project: string }) {
  const container = useRef<HTMLDivElement>(null);
  const [tileState, setTileState] = useState<"loading" | "ready" | "unavailable">("loading");
  // A fresh catalogue poll may return the same points in a new object. Keep the visitor's zoom in that case.
  const geometry = JSON.stringify({ center, nearby });

  useEffect(() => {
    const element = container.current;
    if (!element) return;
    let cancelled = false;
    let dispose: (() => void) | undefined;
    const data = JSON.parse(geometry) as { center: Coordinates; nearby: NearbyPlace[] };

    void import("leaflet").then((L) => {
      if (cancelled) return;
      const map = L.map(element, { scrollWheelZoom: false, zoomAnimation: false, inertia: false });
      dispose = () => map.remove();
      const tiles = L.tileLayer("https://tile.openstreetmap.org/{z}/{x}/{y}.png", {
        maxZoom: 19,
        attribution: '© <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a>',
      });
      tiles.on("tileload", () => setTileState("ready"));
      tiles.on("tileerror", () => setTileState((current) => current === "ready" ? current : "unavailable"));
      tiles.addTo(map);

      const pin = L.latLng(data.center.lat, data.center.lng);
      const bounds = L.latLngBounds([pin]);
      for (const { lat, lng, name, category } of data.nearby) {
        const point = { lat, lng };
        const label = document.createElement("span");
        label.textContent = name + " · " + categories[category];
        L.circleMarker(point, { radius: 5, color: "#446aa7", fillOpacity: .8 }).bindTooltip(label).addTo(map);
        bounds.extend(point);
      }
      const title = document.createElement("span");
      title.textContent = project;
      L.circleMarker(pin, { radius: 9, color: "#00375c", fillOpacity: 1 }).bindTooltip(title).addTo(map);
      map.fitBounds(bounds, { maxZoom: 16, padding: [18, 18], animate: false });
    }).catch(() => {
      if (!cancelled) setTileState("unavailable");
    });

    return () => { cancelled = true; dispose?.(); };
  }, [geometry, project]);

  return <>
    <div className={styles.mapCanvas} ref={container} role="region" aria-label={"Mapa de " + project} />
    {tileState === "unavailable" && <p role="status">El mapa no pudo cargar.</p>}
  </>;
}

export function WidgetProjectMap({ location, project }: { location: WidgetProjectLocation; project: string }) {
  const [open, setOpen] = useState(false);
  const { map, link, nearby } = location;

  if (!map && !link && nearby.length === 0) return null;

  return <section className={styles.mapSection} aria-label={"Ubicación de " + project}>
    {map && <button className={styles.mapAction} type="button" aria-expanded={open} onClick={() => setOpen(!open)}>
      {open ? "Ocultar mapa" : "Ver mapa"}
    </button>}
    {map && open && <MapCanvas center={map} nearby={nearby} project={project} />}
    {link && <a className={styles.mapAction} href={link} target="_blank" rel="noopener noreferrer">Abrir en Google Maps</a>}
    {nearby.length > 0 && <ul aria-label="Lugares cercanos" className={styles.mapPlaces}>
      {nearby.map(({ category, name, lat, lng }, index) => <li key={`${category}:${name}:${lat}:${lng}:${index}`}>
        {name} <span>· {categories[category]}</span>
      </li>)}
    </ul>}
  </section>;
}
