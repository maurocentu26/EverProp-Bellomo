# EVP-157 — Cartera de clientes: reglas y contrato API

Rama `ticket/EVP-157-cartera-clientes` desde `origin/develop` a37fcb3 · 2026-12-09 · Codex para Álvaro Ruggeri. Usuario autorizó ejecución paralela y entrega mediante commit, push y PR borrador; sin merge ni despliegue.

## 1. Qué pedía el ticket

Cartera de protección con elegibilidad N seguimientos/D días hábiles, vencimiento P días hábiles desde el último seguimiento, titular comercial, historial y configuración por tenant. Fuentes: [EVP-157](https://eversys.atlassian.net/browse/EVP-157), comentario10390 de Mauro (contrato API vigente del09/12). La relectura del conector durante esta implementación falló por transporte; se utilizó el comentario completo leído previamente en este chat y el ticket confirmado En curso/asignado a Álvaro.

El contrato del comentario permite GET de configuración al asesor y READ_ONLY, aunque la descripción previa decía403 para asesor: se sigue el contrato vigente que usa el frontend EVP-232. No hay bypass de elegibilidad para admin/gerente.

## 2. Qué se implementó

- `LeadPortfolio.php`: cálculo por lunes a viernes en timezone del tenant, ventana incluyendo hoy, exclusión de seguimientos futuros, estados ACTIVE/EXPIRING/EXPIRED y vencimiento al fin del día hábil P posterior al último seguimiento. Se preservan milisegundos UTC en almacenamiento y respuesta.
- Tabla operativa `lead_portfolios`: una fila por lead y tenant, titular, ciclo/versión, alta, seguimiento, vencimiento, baja y marca de auditoría de caída. Estado calculado, no depende de scheduler. FK compuestas a leads/users y FK al tenant; índices por titular/vencimiento.
- Historial en `audit_logs`: ADDED, RENEWED, TRANSFERRED, REMOVED, EXPIRED y WON. Snapshots de titular y su identidad al ganar; atribución comercial, no cálculo/liquidación financiera. EXPIRED se registra una vez cuando se observa el vencimiento, con fecha efectiva y fecha de procesamiento; el estado es correcto aunque todavía no se haya registrado el evento.
- `AdminPortfolioController.php`: GET listado paginado50, GET/POST/DELETE cartera del lead y GET/PUT configuración. Tenant resuelto en servidor, roles explícitos y política de acceso al lead. Asesor forzado a su cartera; parámetros advisor se ignoran para él. READ_ONLY solo lectura; ROTATOR sin endpoints de cartera. Rechaza tenant_id recibido.
- Totales y desglose por asesor se agregan en SQL sobre el mismo conjunto autorizado; filas ordenadas por vencimiento. Caídas visibles durante30 días.
- `AdminLeadFollowUpController.php`: un seguimiento nuevo renueva solo cartera aún vigente. Una caída no revive automáticamente; reingreso explícito exige elegibilidad.
- `LeadAssignments.php`: traspaso de titular con vencimiento conservado; desasignación da de baja.
- `AdminLeadController.php`: filtro in_portfolio y badge en lista/detalle/respuesta de lead existente. Descarte por categoríaLOST da de baja y transición real a categoríaWON registra snapshot, incluyendo etapas con códigos personalizados.
- Configuración crm.portfolio se mezcla sin borrar otras opciones del tenant y audita cambios. No recalcula vencimientos guardados.
- Forward nuevo `2026-12-09.001_lead_portfolios.sql`, registrado en ProductionCheck, ProductionEnvironmentTest y database-contract (70tablas,64tenant,156FK). Baseline y forwards anteriores intactos.

## 3. Por qué esta solución

Una tabla actual evita duplicar la asignación CRM; el historial reutiliza audit_logs. Los cambios comerciales ocurren dentro de las transacciones y locks existentes de lead; las mutaciones de cartera bloquean su fila. Idempotency-Key usa cache por tenant/actor/lead durante10min como el alta de leads; repetir un alta vigente también devuelve200 sin crear otro ciclo. No es un ledger duradero de comisiones.

Se reutilizaron Carbon, Query Builder, roles y LeadAccessPolicy; no hay dependencias nuevas. Feriados cuentan como hábiles por alcance de EVP-157, documentado con comentario shortcut.

## 4. Cómo se verificó

PHP8.4 y MySQL8.4 en stack QA compartido ep237-php/mysql, base sintética bellomo_crm_test. Fuente copiada a /tmp/evp157-api dentro del contenedor, vendor independiente con autoload propio; no se usó vendor symlink para afirmar resultados.

- PortfolioTest:8 pruebas,120 assertions aprobadas. Elegibilidad/ventana/futuros, roles y aislamiento, settings/audit, alta repetida, renovación, transferencia, snapshotWON, descarte con códigos de etapas personalizados, vencimiento/reingreso/baja repetida, retención y estados/filtros, FK compuesta rechaza titular de otro tenant.
- Regresión CRM/LeadController/LeadInterests/LeadAccess/ManualLead:80 aprobadas,1 fallo en StatisticsDemoTest::simulation_requires_local_environment_explicit_tenant_and_real_catalog (configuración de entorno de simulación). No se declara suite general verde. La misma prueba ya fallaba en la QA previa de la base, y este ticket no la modifica.
- PHPStan de nueve archivos PHP modificados y tests nuevos: sin errores.
- Pint: aplicado a los archivos PHP modificados; comprobación final en log de ejecución/PR.
- Importación y reimportación del nuevo forward en MySQL QA: aprobadas. schema:verify confirmó baselineSHA,70tablas,64tenant,156FK,procedures/views/globaltables; falla únicamente runtime_not_root porque QA usa usuarioDB root. No representa configuración apta para producción.
- Revisión independiente schema-migration-guardian + tenant-isolation-reviewer: diseño inicial revisado por review_evp237; revisión final por review_prs sin hallazgos bloqueantes/altos pendientes. Se corrigió su hallazgo de hooks por codeLOST/WON a category, y se amplió regresión a CUSTOM_LOST/CUSTOM_WON. Revisor inspeccionó fuentes, no ejecutó los tests ni concurrencia de procesos independientemente.

## 5. Pendientes y riesgos

Revisión humana del PR; aplicar forward en cada entorno solo con autorización explícita antes de servir este código. No migraciones en datos reales, merge ni despliegue. API de frontend EVP-232 se coordina mediante comentario10390; no se implementaron sus pantallas.

EVP-233 agrega avisos; EVP-158/159 consumen los campos. No se calculan comisiones ni se resuelve si una reapertura y segundo Ganado genera obligación financiera: cada transición real conserva atribución auditable, sin ledger financiero. No se verificó carrera con procesos simultáneos ni navegador/API de staging/producción. Los hooks de cartera atienden categorías personalizadas; otras reglas preexistentes del lead que dependan de códigos de etapas no forman parte de este cambio.
