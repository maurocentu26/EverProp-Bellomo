"use client";

import Image from "next/image";
import { useEffect, useId, useRef, useState } from "react";
import { WidgetProjectMap, type WidgetProjectLocation } from "./WidgetProjectMap";
import styles from "./ChatRichContent.module.css";

type ProjectImage = { url: string; alt: string };

export type ChatProjectCard = {
  id: string;
  name: string;
  path: string;
  slogan: string | null;
  description: string | null;
  city: string | null;
  province: string | null;
  area_m2: { from: number; to: number | null } | null;
  covered_area_m2?: number | null;
  delivery_month?: string | null;
  location?: WidgetProjectLocation;
  construction: string | null;
  amenities: string[];
  images: ProjectImage[];
  plans_url: string | null;
};

type Props = {
  projects: readonly ChatProjectCard[];
  hostOrigin?: string;
  onNavigate?: (path: string) => void;
  onAction?: (action: "advisor" | "visit", project: ChatProjectCard) => void;
};

const formatNumber = new Intl.NumberFormat("es-AR");
const formatMonth = new Intl.DateTimeFormat("es-AR", { month: "long", year: "numeric", timeZone: "UTC" });

function areaLabel(area: NonNullable<ChatProjectCard["area_m2"]>): string {
  const from = formatNumber.format(area.from);
  if (area.to === area.from) return from + " m²";
  return area.to === null ? "Desde " + from + " m²" : from + " a " + formatNumber.format(area.to) + " m²";
}

export function ChatRichContent({ projects, hostOrigin, onNavigate, onAction }: Props) {
  const dialog = useRef<HTMLDialogElement>(null);
  const title = useId();
  const [gallery, setGallery] = useState<{ projectId: string; imageUrl: string } | null>(null);
  const project = gallery ? projects.find(({ id }) => id === gallery.projectId) : undefined;
  const images = project?.images;
  const imageIndex = images?.findIndex(({ url }) => url === gallery?.imageUrl) ?? -1;
  const slide = images?.[imageIndex];

  useEffect(() => {
    if (gallery && !slide) dialog.current?.close();
  }, [gallery, slide]);

  if (!projects.length) return null;

  return (
    <section className={styles.rich} aria-label={projects.length > 1 ? "Comparación de proyectos" : "Proyecto"}>
      <div className={projects.length > 1 ? styles.comparison : undefined}>
        {projects.map((project) => (
          <article className={styles.card} key={project.id}>
            {project.images.length > 0 && (
              <ul className={styles.thumbnails} aria-label={"Fotos de " + project.name}>
                {project.images.map((image) => (
                  <li key={image.url}>
                    <button type="button" onClick={() => {
                      setGallery({ projectId: project.id, imageUrl: image.url });
                      dialog.current?.showModal();
                    }}>
                      <Image src={image.url} alt={"Ampliar: " + image.alt} width={160} height={104} sizes="(max-width: 380px) 72px, 105px" />
                    </button>
                  </li>
                ))}
              </ul>
            )}
            <header>
              <h3>{project.name}</h3>
              {project.slogan && <p>{project.slogan}</p>}
            </header>
            {(project.city || project.province || project.area_m2 || project.covered_area_m2 || project.delivery_month || project.construction || project.amenities.length > 0 || project.description) && (
              <div className={styles.info}>
                {(project.city || project.province || project.area_m2 || project.covered_area_m2 || project.delivery_month || project.construction) && (
                  <dl>
                    {(project.city || project.province) && <div><dt>Ubicación</dt><dd>{[project.city, project.province].filter(Boolean).join(", ")}</dd></div>}
                    {project.area_m2 && <div><dt>Superficie del lote</dt><dd>{areaLabel(project.area_m2)}</dd></div>}
                    {project.covered_area_m2 && <div><dt>Superficie cubierta</dt><dd>{formatNumber.format(project.covered_area_m2)} m²</dd></div>}
                    {project.delivery_month && <div><dt>Entrega prevista</dt><dd>{formatMonth.format(new Date(`${project.delivery_month}-01T00:00:00Z`))}</dd></div>}
                    {project.construction && <div><dt>Obra</dt><dd>{project.construction}</dd></div>}
                  </dl>
                )}
                {project.amenities.length > 0 && <p>{project.amenities.join(" · ")}</p>}
                {project.description && <p>{project.description}</p>}
              </div>
            )}
            {project.location && <WidgetProjectMap location={project.location} project={project.name} />}
            {(hostOrigin || project.plans_url || onAction) && (
              <footer className={styles.actions}>
                {hostOrigin && (
                  <a href={hostOrigin + project.path} target="_top" onClick={(event) => {
                    if (!onNavigate || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                    event.preventDefault();
                    onNavigate(project.path);
                  }}>Ver proyecto<span className="sr-only"> {project.name}</span></a>
                )}
                {project.plans_url && <a href={project.plans_url} target="_blank" rel="noopener noreferrer">Ver planos<span className="sr-only"> de {project.name}</span></a>}
                {onAction && <button type="button" onClick={() => onAction("advisor", project)}>Pedir que me contacten por WhatsApp<span className="sr-only"> sobre {project.name}</span></button>}
                {onAction && <button type="button" onClick={() => onAction("visit", project)}>Pedir visita<span className="sr-only"> a {project.name}</span></button>}
              </footer>
            )}
          </article>
        ))}
      </div>
      <dialog ref={dialog} className={styles.gallery} aria-labelledby={title} onClose={() => setGallery(null)}>
        <header>
          <h3 id={title}>{slide ? project?.name : "Galería"}</h3>
          <form method="dialog"><button type="submit">Cerrar</button></form>
        </header>
        {gallery && slide && images && (
          <>
            <Image src={slide.url} alt={slide.alt}
              width={1200} height={900} unoptimized />
            {images.length > 1 && (
              <footer>
                <button type="button" aria-disabled={imageIndex === 0}
                  onClick={() => setGallery({ ...gallery, imageUrl: images[Math.max(0, imageIndex - 1)].url })}>Anterior</button>
                <span aria-live="polite">{imageIndex + 1} de {images.length}</span>
                <button type="button" aria-disabled={imageIndex === images.length - 1}
                  onClick={() => setGallery({ ...gallery, imageUrl: images[Math.min(images.length - 1, imageIndex + 1)].url })}>Siguiente</button>
              </footer>
            )}
          </>
        )}
      </dialog>
    </section>
  );
}
