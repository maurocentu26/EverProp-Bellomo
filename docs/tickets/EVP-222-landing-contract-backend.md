# EVP-222 — Contrato landing v1.1, prioridad 1

Rama `ticket/EVP-222-landing-contract` · fecha 2026-12-01 · Álvaro Ruggeri / Codex

## 1. Qué pedía el ticket

Publicar los ocho datos nuevos por proyecto en el snapshot y editarlos por el endpoint administrativo, sin quitar campos v1.0. Validar el estado al publicar, las medidas y servicios de loteos, Maps y coordenadas. No incluye el editor del panel ni los campos de prioridad 2.

## 2. Qué se implementó

- `everprop-api/app/Domain/Inventory/Services/ProjectLanding.php`: valores por defecto, validación, normalización de tipos y composición del estado público. El JSON existente de `project_landing` conserva los campos de v1.0. No hay cambio de esquema SQL.
- `everprop-api/app/Domain/Inventory/Http/Controllers/ProjectLandingController.php`: snapshot `1.1` con todos los campos nuevos. Los proyectos anteriores reciben `null`/`[]`; un estado anterior que comenzaba con `Pre-venta` se presenta como `En obra`.
- `everprop-api/openapi.yaml`: contrato del snapshot y del endpoint administrativo.
- `everprop-api/tests/Feature/Inventory/ProjectLandingTest.php` y `ProjectIntakeTest.php`: persistencia, vaciado, validaciones 422, retrocompatibilidad y publicación desde intake.

## 3. Por qué esta solución

Se amplía `content` de `project_landing` y el validador existente. Esto evita una migración para datos que ya pertenecen a la presentación web. El snapshot sigue limitado a 1000 proyectos, aislado por tenant y con `Cache-Control: no-store`.

## 4. Cómo se verificó

- Rama creada desde `origin/develop` `34fadac`.
- Base `bellomo_crm_test` aislada en MySQL 8.4: hash del baseline verificado; baseline y 33 forwards aplicados; `everprop:schema:verify --env=testing` PASS.
- `ProjectLandingTest` y `ProjectIntakeTest`: 29 PASS, 274 aserciones.
- Suite `tests/Feature/Inventory`: 72 PASS, 634 aserciones.
- Pint de los cuatro archivos PHP: PASS; PHPStan de servicio y controlador: PASS; OpenAPI parsea como JSON y `git diff --check` pasa.
- En la copia temporal que combina EVP-222, EVP-223 y EVP-226, la suite `Feature/Inventory` terminó con 75 PASS, 657 aserciones, y el panel pasó build, TypeScript y ESLint.
- La suite general se repitió después de la corrección: 1139 PASS, 98 FAIL, 2 skipped (7111 aserciones). Ninguna falla está en `Inventory`: se concentran en `AgentRuntime`, `Conversations`, `Integrations`, `Evals` y una prueba de backup. No se atribuyen al cambio de este ticket sin reproducirlas contra `origin/develop`.

## 5. Pendientes y riesgos

- **No integrar aún:** la landing en `diseno-aprobado` (commit `df2288e`) tiene `src/lib/landing-contract.ts` con `schema_version: z.literal("1.0")`. Rechaza el nuevo snapshot `1.1`. EVP-225 debe permitir ambos valores antes de desplegar la API, o se necesita un acuerdo de despliegue compatible.
- Falta la prueba de §8 con panel, API y landing juntos sobre la misma base con catálogo Bellomo, incluyendo capturas por campo y reversión.
- Falta comparar las 98 fallas de la suite general con `origin/develop` usando el mismo entorno aislado y resolver cualquier regresión demostrada. Las pruebas del área modificada pasan.
- No se tocaron producción, staging ni datos reales.
