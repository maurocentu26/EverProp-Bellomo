# EVP-234 — Reconsulta de contactos descartados por ronda

Rama `ticket/EVP-234-reconsulta-ronda` · base `origin/develop` a37fcb3 · 2026-12-09 · Codex para Álvaro Ruggeri.
Fuente: https://eversys.atlassian.net/browse/EVP-234. El agente coordinador verificó la asignación y movió el ticket a En curso antes de los cambios. Usuario autorizó trabajo paralelo, commits, push y PR borrador; no merge ni despliegue.

## 1. Qué pedía el ticket

Cuando un contacto cuyo último lead fue descartado vuelve a consultar, asignar el nuevo lead mediante la ronda `NEW_LEADS`, en lugar de devolverlo automáticamente a quien lo descartó. Conservar el asesor del lead abierto, la carga manual por teléfono, capacidades de la ronda y los avisos cuando no hay asesores disponibles (EVP-136).

Interpretación: el cambio ocurre ante la **nueva consulta**, no al descartar. No se redistribuyen leads existentes ni se reasigna todo el historial.

## 2. Qué se implementó

- Nuevo forward `everprop-api/database/schema/forward/2026-12-09.002_discarded_lead_round_robin.sql`: reemplaza `sp_create_or_get_open_lead` conservando firma, `SQL SECURITY INVOKER`, transacción, serialización por contacto, asignación de capacidad, historial y outbox.
- La selección histórica mira el último lead no borrado del contacto (`created_at DESC, id DESC`). Evalúa su categoría y su asesor dentro del resultado, sin saltar al dueño de un lead más viejo porque el último está descartado, sin asignar o tiene un asesor inactivo.
- Categoría `LOST` usa la ronda; no depende de que el código de etapa se llame literalmente LOST. Los joins de etapa y usuario incluyen tenant e id.
- La rama que reutiliza el lead abierto permanece intacta. Un cierre no descartado conserva el comportamiento histórico de asignación, fuera del alcance de este ticket.
- Registro de versión `2026-12-09.002`, verificación de arranque en `ProductionCheck.php` y prueba que rechaza la ausencia del marcador en `ProductionEnvironmentTest.php`.
- Nuevo `ReturningLeadRoutingTest.php`: reconsulta en cuatro canales, etapa personalizada descartada, cupo diario, lead abierto, último lead sin asesor, asesor inactivo, empate de fecha, ausencia de elegibles, carga manual y tenant ajeno.

No se editó el baseline ni un forward antiguo. No cambian tablas, claves ni conteos del contrato. No se introduce dependencia del esquema de EVP-157: su regla de descarte saca de cartera y el lead abierto sigue conservando al titular.

## 3. Por qué esta solución

Los formularios públicos, la creación desde conversación y las herramientas comerciales convergen en el mismo procedimiento mediante `CreateOrGetOpenLeadProcedure`. Corregir la selección en ese punto evita reglas distintas por canal. El alta manual usa otro flujo y sigue asignando al asesor que la carga.

No se excluye al asesor histórico de la ronda: puede recibir el lead si le toca por turno y tiene capacidad. Lo que desaparece es la asignación automática por historial; la prueba distingue `ROUND_ROBIN` de `MANUAL` incluso cuando el resultado es la misma persona.

## 4. Cómo se verificó

Entorno aislado: PHP 8.4 en `ep237-php`, MySQL 8.4 en el único stack QA compartido. Base sintética propia `bellomo_crm_evp234_test`; aplicación copiada en `/tmp/ep234-api`, vendor propio y autoload regenerado para ejecutar las clases de esta rama. No datos reales ni llamadas a proveedores.

- Baseline SHA-256 comprobado contra `4C8B170BC6F8B6827E9B85E756ACB2254CCF392B0FF4C11459C775366BAE472D`; importado más los forwards anteriores en la base propia.
- Regresión roja contra el procedimiento anterior: la consulta descartada conservaba al titular viejo; también ignoraba el último lead sin asesor/inactivo y asignaba al histórico con la ronda pausada. Se corrigieron antes los errores de fixture/expectativa que impedían demostrar el fallo real.
- Forward importado y **reimportado** en MySQL: ambas ejecuciones aprobadas. Después hay **2 procedimientos** y una única fila de versión `2026-12-09.002`.
- `php artisan test --env=testing --filter='ReturningLeadRoutingTest|discarded_lead_routing_forward'`: **14 aprobadas, 57 assertions**.
- Regresiones incluyendo `RegistrarContactoTest`, `PublicLeadEndpointTest`, `UnassignedLeadNotificationTest`, `ManualLeadContactTest`, `DeletedLeadReentryTest` y `PublicLeadRecontactNotificationTest`: **40 aprobadas, 281 assertions**.
- Pint de los tres archivos PHP modificados: aprobado tras ordenar imports.
- PHPStan de esos tres archivos, `--memory-limit=1G --no-progress`: sin errores.
- `git diff --check`: aprobado.
- Revisión independiente previa `schema-migration-guardian`: propuesta aprobable; exigió ordenar por fecha+id y evaluar LOST/usuario dentro de CASE, además de negativos tenant y capacidad, cubiertos arriba. Revisión final independiente del SQL concreto y del diff de aislamiento: sin hallazgos bloqueantes/altos; confirmó que firma, transacción, locks, ronda, historial y outbox permanecen sin cambios. No repitió las pruebas ejecutadas por el implementador.

## 5. Pendientes y riesgos

Pendiente revisión humana del PR. No se ejecutaron pruebas de navegador, staging ni producción ni una prueba de concurrencia con procesos simultáneos. No se cambiaron las secciones de bloqueo/transacción; se validó el resultado persistido y el aislamiento con MySQL.

Para desplegar, hay que autorizar y aplicar el forward nuevo en orden y comprobar `schema_versions`, `everprop:schema:verify` y `everprop:production-check --connections`. La sustitución de un procedimiento usa DDL y puede esperar un metadata lock: probar en el entorno destino antes de promover. No hay cambios de credenciales/proveedores ni autorización de merge/deploy en este PR.
