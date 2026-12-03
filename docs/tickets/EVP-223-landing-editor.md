# EVP-223 — Editor del contrato landing v1.1

Rama `ticket/EVP-223-landing-editor` desde `origin/develop` `34fadac` · 2026-12-01

## Alcance implementado

- Tipos y vocabularios del contrato §3.1/§3.3 en `everprop-public/src/lib/project-landing.ts`.
- Componente aislado `LandingV11Fields.tsx` para eslogan, estado comercial, detalle, medidas, servicios, dato clave, Maps y coordenadas; muestra los errores 422 junto al campo y el estado público compuesto.
- Integración mínima en `ProjectWebEditor.tsx`, sin sustituir su diseño. La revisión de publicación ahora marca los tres requisitos nuevos (estado, medidas y servicios de loteos).
- El `landingPayload` existente incluye los campos nuevos sin transformar los datos al guardar. El servidor EVP-222 los valida, normaliza y devuelve para recargar el editor.

## Verificación

- `npx tsc --noEmit`: PASS.
- ESLint de los tres archivos modificados: PASS.
- `npm run build`: PASS.
- `node --test tests/web-projects-redesign.test.mjs tests/project-landing-upload.test.mjs`: 6 PASS; incluye que los campos v1.1 sobreviven en el payload y que el formulario muestra errores junto a Maps.
- En la copia temporal que combina los tres tickets, el panel pasó build, TypeScript, ESLint y ocho pruebas Node; el backend pasó 75 pruebas de Inventario.

## Integración pendiente

- Mauro informó un rediseño sin commitear del mismo editor en su copia. Esta rama está aislada y el cambio en `ProjectWebEditor.tsx` es mínimo; falta incorporar su rediseño cuando esté publicado y repetir la verificación visual.
- La prueba completa de §8 depende de la API EVP-222 y de que la landing admita `schema_version: "1.1"` (EVP-225). La landing `diseno-aprobado` aún exige literalmente `"1.0"`.
- Aún faltan capturas de panel y sitio sobre la misma base con datos reales de Bellomo, y prueba interactiva de guardar, recargar y vaciar. No se tocaron entornos remotos ni datos reales.
