# EVP-233 — Avisos de cartera por vencer y caída

Rama `ticket/EVP-233-avisos-cartera` · 2026-12-09 · Codex multiagente para Álvaro.
Fuente: https://eversys.atlassian.net/browse/EVP-233. Autorizado implementar/verificar/publicar PR por Álvaro en este chat. Integra EVP-157 (PR208, commit c87a798) en esta rama mediante merge2219d21; PR apilado con base ticket/EVP-157-cartera-clientes para mostrar solo233; retarget a develop después de su integración humana. Requiere EVP-157 (PR208); revisión humana primero de157, después233. No merge automático a develop/main.

## 1. Qué pedía el ticket

Notificar al titular cuando quedan hasta3 días hábiles de protección y cuando vence; avisar al nuevo titular tras un traspaso; agregar «Cartera por vencer» al semáforo de Mi Día. Bandeja y push existentes, sin correo/WhatsApp. Una notificación por titular/ciclo/vencimiento/tipo, scheduler único y aislamiento tenant.

## 2. Qué se implementó

- `SendPortfolioAlerts`: recorre tenants activos; bloquea lead y cartera en el mismo orden que157; relee titular, ciclo, vencimiento y baja. Omite leads cerrados/borrados y titulares inactivos/borrados o inconsistentes con el responsable. Reutiliza cálculo de días hábiles de LeadPortfolio.
- Recibo durable en `lead_portfolio_alerts`, único por tenant/lead/titular/ciclo/vencimiento/tipo. Claim y notificación database en una transacción. El push existente se despacha después del commit. Borrar la notificación de la bandeja no borra el recibo ni vuelve a avisar.
- `SendWebPush`: admite eventos PORTFOLIO con texto genérico y enlace interno seguro, sin nombre del cliente en la pantalla bloqueada.
- Scheduler horario con `withoutOverlapping` y `onOneServer`.
- Forward nuevo `.003`, FKs compuestas, CHECKs y registro en ProductionCheck/ProductionEnvironmentTest y contrato de esquema.
- `portfolio-alerts.ts`: consulta paginada de EXPIRING al endpoint autorizado de157; rechaza ciclos de paginación y conserva fallos como fallo, sin inventar éxito vacío.
- Mi Día: quinta luz «Cartera», se actualiza después de registrar seguimiento, tarjeta «Cartera por vencer» con acceso al cliente, filtrado por asesor de Administración, filtrado de leads cerrados y estado de carga/error. Usa la actualización periódica existente. CSS de cinco luces, conservando áreas táctiles y carrusel.

## 3. Por qué esta solución

Reutiliza notificaciones, push y calendario de157. No usa notifications como recibo porque el usuario puede borrarlas; no reutiliza recibos de seguimientos, que representan otro ciclo. Índice único y transacción evitan duplicación y pérdida del recibo si falla la persistencia.

No se configura un límite arbitrario de antigüedad para caídas: procesa toda protección vigente en almacenamiento que no tenga recibo, incluso si venció. Antes de una importación histórica corresponde revisar volumen;157 no carga carteras antiguas automáticamente. El umbral es fijo en3días hábiles.

## 4. Cómo se verificó

QA sintética PHP8.4/MySQL8.4, un solo stack compartido y bases separadas. DB `bellomo_crm_evp233_test`, copia temporal con vendor propio/autoload regenerado. Baseline SHA-256 contrastado antes de importar.

- Backend233:23pruebas/128assertions aprobadas (PortfolioAlerts, regresionespush/seguimientos y marcador deesquema). Incluye rollback antes/después depersistir, idempotencia por titular/ciclo/expiry, renovación después de lectura, FKs cross-tenant, tenants/usuarios inactivos y leads/bajas, cierreWON/LOST y privacidadpush.
- Prueba combinada final157+233+push+seguimientos+marcador:31aprobadas/248assertions, vendor propio instalado desde lockfile.
- Pint y PHPStan focalizados aprobados.
- Frontend focalizado:13pruebas aprobadas (semáforo/cliente/enlace, cierre y paginación/errores). TypeScript, lint0errores133warnings y build aprobados.
- Suite frontend amplia:251pruebas,247aprobadas y4fallos ajenos al ticket (assistant-trace, collections-redesign, dos conversation-workspace), reproducidos en la base157 sin233. No se afirma que la suite general quede verde.
- Revisión independiente schema-migration-guardian y tenant-isolation-reviewer sobre SQL/queries/transacciones/push; observaciones sobre inactivos y FKs negativas atendidas. Conteo conjunto con157 configurado en71tablas/65tenant/159FK.
- `git diff --check` aprobado.

No se pudo completar prueba visual en navegador interno: kernel reiniciado y timeout; no se atribuye validación visual a un intento. Los tests de componente no reemplazan una prueba humana en navegador.

## 5. Pendientes y riesgos

Dependencia real157 antes de integrar233. PR dependiente debe revisarse después dePR208; no desplegar233 por separado. Aplicar forwards sólo con autorización de despliegue/migraciones real. No se tocaron datos reales, ni se hizo merge a develop/main o despliegue manual.

Sin concurrencia multiproceso ni entrega push real a dispositivos verificada; sí unicidadDB, relectura y rollback. `onOneServer` requiere el caché compartido del entorno. QA con usuarioDBroot conserva limitación `runtime_not_root`; no valida producción. Vista visual/responsiva en navegador sigue pendiente por fallo de herramienta.
