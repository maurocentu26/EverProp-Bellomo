# EVP-237 — Visitas en oficina sin proyecto

Rama `ticket/EVP-237-visitas-oficina` · base `d697f1d` de `origin/develop` · 2026-12-09 · Codex para Álvaro Ruggeri.
Entrega autorizada por Álvaro en el chat el 2026-12-09: commit, push a la rama del ticket y PR borrador contra develop. El commit de código e informe se identifica en el historial de esta rama y en el PR. Sin merge ni despliegue. Fuente: https://eversys.atlassian.net/browse/EVP-237.

## 1. Qué pedía el ticket

Agendar una visita con la opción explícita «En oficina (sin proyecto)», sin exigir inmueble, y mostrar «Oficina» en Agenda, Mi Día, ficha del lead y Solicitudes de visita. Permitir varias fechas para el mismo cliente conservando la idempotencia de la misma cita y el comportamiento de visitas vinculadas a inmuebles.

## 2. Qué se implementó

- `everprop-public/src/components/admin/NewVisitModal.tsx`: opción de oficina y resumen de revisión con lugar explícito; envía el alta sin `property_id` cuando se elige oficina.
- `everprop-api/app/Domain/CRM/Http/Controllers/AdminVisitController.php`: listado y visitas de hoy devuelven `propertyTitle: "Oficina"` para citas sin inmueble. Join compartido a properties con id y tenant; conserva los filtros por asesor y tenant.
- `everprop-public/src/lib/everprop-api.ts`: tipa el lugar en las citas de hoy.
- `everprop-public/src/components/admin/advisor/AdvisorCockpit.tsx`: muestra el lugar en Mi Día.
- `everprop-public/src/components/admin/VisitManager.tsx`: opción de oficina en la ficha, lugar en cada cita y en su revisión de cancelación.
- `everprop-public/src/components/admin/assistant/VisitRequestsBoard.tsx`: incorpora citas manuales de oficina programadas/canceladas sin duplicar solicitudes existentes. Enlaza a Agenda cuando no hay conversación y no inventa fecha de creación ni autor de confirmación. Las realizadas no se convierten a confirmadas.
- Regresiones en `OfficeVisitTest.php`, `agenda-redesign.test.mjs` y `visit-confirmation.test.mjs`.

No cambia esquema, contratos de autenticación, proveedores ni variables de entorno. No se aplicaron migraciones a entornos reales.

## 3. Por qué esta solución

El alta ya admitía inmueble nulo y distinguía citas por fecha. Se reutilizó ese flujo, su autorización y su deduplicación; no se creó un inmueble ficticio ni otro endpoint. El tablero de solicitudes integra las citas de oficina desde el listado autorizado de visitas.

Se aplicaron las pautas de formularios de Modern Web Guidance: selector con etiqueta, opción explícita y revisión antes de confirmar. No se añadió ninguna dependencia.

## 4. Cómo se verificó

Entorno: worktree aislado, PHP 8.4 y MySQL 8.4 en contenedores de QA `ep237-php` y `ep237-mysql`; datos sintéticos en `bellomo_crm_test`. Baseline SHA-256 contrastado con `database-contract.php`. Instalaciones desde lockfiles.

- `php artisan test --env=testing --filter='OfficeVisitTest|TodayVisitsTest|VisitRequestAdminTest'`: **15 aprobadas, 156 assertions**. Incluye alta sin inmueble, replay de la misma fecha, otra fecha independiente y aislamiento en listados generales y de hoy frente a otro asesor/tenant.
- `node --test tests/agenda-redesign.test.mjs tests/visit-confirmation.test.mjs`: **15 aprobadas**. Se observaron fallos antes de corregir la opción de oficina, su incorporación al tablero y el estado completed.
- Pint de los dos archivos PHP: aprobado.
- PHPStan de los dos archivos PHP cambiados, con `--memory-limit=1G`: sin errores.
- `npm run lint`: sin errores, 134 warnings.
- `npm run build`: aprobado tras el último cambio.
- `git diff --check`: aprobado.
- Revisión independiente `tenant-isolation-reviewer`: sin hallazgos bloqueantes/altos introducidos. Se atendió su observación sobre visitas realizadas y se agregó cobertura negativa de `/visits/today`.
- Navegador interno de Codex, modo mock local, perfil asesor: elección de oficina sin proyecto, resumen «Lugar: Oficina», confirmación y cita visible como «Programada Oficina» en el día correspondiente. No se enviaron mensajes ni se operó con datos reales. El visitante sin lead requiere vincular un cliente o unidad en el modo mock existente; se verificó el flujo con lead.

Validación general y límites:

- Frontend completo: 238 aprobadas y 4 fallidas. Los mismos cuatro fallos se reproducen en la base limpia d697f1d: assistant-trace, collections-redesign y dos pruebas de conversation-workspace (mocks useDashboardMode/useTheme incompletos).
- Suite Feature del backend: 539 aprobadas, 65 fallidas, 2 omitidas; 5554 assertions. En la base limpia, mismo entorno: 537 aprobadas, **los mismos 65 nombres de pruebas fallidas**, 2 omitidas; 5535 assertions. Hay fallos por Redis no disponible, contrato de runtime con usuario DB root y autenticación/CSRF, entre otros. La suite general NO queda verde ni se atribuyen todos los fallos a una sola causa.
- PHPStan global detecta un error en `tests/Feature/AgentRuntime/AgentTurnTest.php:1409` por `Queue::clear()`, archivo sin cambios en este ticket.
- La ejecución inicial de la suite combinada terminó con código 143 sin resumen: no se cuenta como aprobada. La suite Feature anterior sí terminó y se contrastó contra la base.

## 5. Pendientes y riesgos

Entrega mediante commit, push a la rama del ticket y PR borrador, autorizados expresamente en el chat. Pendiente revisión humana para merge. No se probó navegador con API autenticada, staging ni producción; la prueba visual usa mock y la persistencia/aislamiento se verifica con MySQL mediante tests.

La suite general conserva fallos de la base/entorno detallados arriba. No se modificaron otros tickets para esconderlos. No hay merge ni despliegue. EVP-157, EVP-233 y EVP-234 siguen siendo trabajo separado y no están implementados en esta rama.
