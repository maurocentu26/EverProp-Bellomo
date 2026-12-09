# EVP-223 — Editor del contrato landing v1.1

Rama `ticket/EVP-223-landing-editor` · implementación inicial `02b2bf8` (2026-12-01), actualización 2026-12-09 · Codex para Álvaro.
Fuente: https://eversys.atlassian.net/browse/EVP-223. Ticket verificado En curso y asignado a Álvaro en esta conversación; la relectura del 09/12 falló por transporte del conector. Usuario autorizó integrar editor, tests, commit, push y PR en el chat.

## 1. Qué pedía el ticket

Editar campos de prioridad 1 del contrato landing v1.1 desde Proyectos web, con errores 422 junto a los campos, vista previa del estado y posibilidad de guardar, recargar y vaciar. Coordinar con el rediseño de ProjectWebEditor que Mauro conservaba en su computadora, según contrato del 01/12.

## 2. Qué se implementó

- Tipos y vocabularios §3.1/§3.3 en `everprop-public/src/lib/project-landing.ts`.
- `LandingV11Fields.tsx`: eslogan, seis estados comerciales, detalle, medidas, servicios, dato clave, Maps y coordenadas. Errores por campo y vista previa del estado compuesto.
- Integración en el editor compartido `ProjectWebEditor.tsx`, manteniendo su catálogo, formulario y flujo de guardado. Revisión de publicación incluye estado, medidas y servicios de loteos.
- `landingPayload` conserva los campos nuevos al guardar; el servidor EVP-222 valida y normaliza la respuesta.
- Actualización con `origin/develop` a37fcb3, incluyendo el backend EVP-222 ya integrado mediante PR198. Solo se hizo merge hacia la rama del ticket; no hacia develop/main.
- Nuevas pruebas de campos, serialización y limpieza; asociación accesible de errores de grupo e individuales para medidas/coordenadas.

## 3. Por qué esta solución

Se amplió el formulario existente mediante un componente de campos, reutilizando los endpoints, permisos y payload. No se cambió el esquema ni se agregaron dependencias. Modern Web Guidance orientó el vínculo entre errores visibles y controles mediante aria-invalid/aria-describedby.

El rediseño local de Mauro NO se pudo localizar: el archivo compartido en origin/develop no cambió respecto de la base de EVP-223. Se compararon las copias locales del editor en Bellomo/Panel y los worktrees del proyecto; las variantes encontradas pertenecen a versiones históricas o a las implementaciones locales EVP-223/226/221. La memoria indexada del 03/12 también informa que no había rama compartida. Esto no prueba que el rediseño no exista en la computadora de Mauro. Se solicitó al usuario su rama, PR o carpeta. No se inventó un reemplazo ni se declara integrado.

## 4. Cómo se verificó

Resultados actuales del 09/12, sobre la rama actualizada:

- `node --test tests/landing-v11-fields.test.mjs tests/web-projects-redesign.test.mjs tests/project-landing-upload.test.mjs`: 9 aprobadas. Incluye texto, coordenada cero, medidas, serialización/recarga del objeto, limpieza a null, vocabulario de seis estados, errores anidados y flujo de subida existente.
- La nueva prueba de errores anidados falló antes de corregir las referencias accesibles y pasó después.
- ESLint de componentes/lib/test modificados: aprobado.
- `npm run build`: aprobado.
- `npm run lint`: aprobado sin errores; warnings existentes detallados en el log de verificación.
- `git diff --check`: aprobado.

Evidencia histórica del 01/12 (no reemplaza verificación actual): TypeScript, lint focalizado y build aprobados; 6 pruebas Node aprobadas; copia temporal combinada con EVP-222/226 pasó 8 pruebas Node y backend75 pruebas de Inventario.

## 5. Pendientes y riesgos

PR BORRADOR: falta incorporar el rediseño real de Mauro cuando se facilite su fuente. El PR no cumple aún ese requerimiento del usuario y no debe integrarse como entrega completa del editor nuevo.

Falta prueba interactiva de guardar, recargar y vaciar contra API y misma base, con capturas de panel3001 y landing3000 o JSON. La serialización del objeto en tests no acredita persistencia real. No se ejecutaron estas pruebas ni se declara que la landing de la computadora de Mauro esté actualizada. No se tocaron datos reales, staging ni producción. No hay merge a develop/main ni despliegue manual.
