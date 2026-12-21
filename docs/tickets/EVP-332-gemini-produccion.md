# EVP-332 — Habilitar Gemini en producción con una variable explícita

Rama `ticket/EVP-332-gemini-produccion` desde `develop` (`f9b7ddd`). 21 de diciembre de 2026.

## 1. Qué pedía el ticket

Bellomito se probó con `gemini-3.1-flash-lite` en staging (EVP-318, EVP-320). En producción `GeminiChatClient::environmentAllowed()` lo rechazaba siempre. El equipo decidió conectar Bellomito a los activos de Bellomo antes de las fiestas, con el mismo modelo que se probó. [EVP-332](https://eversys.atlassian.net/browse/EVP-332)

## 2. Qué se cambió

- `config/services.php`: `services.gemini.production_enabled` desde `GEMINI_PRODUCTION_ENABLED` (por defecto `false`).
- `GeminiChatClient::environmentAllowed()`: con identidad de despliegue, `staging` exige `GEMINI_STAGING_ENABLED` y `production` exige `GEMINI_PRODUCTION_ENABLED`. Cualquier otro valor, incluidas mayúsculas distintas, sigue rechazando. Sin identidad, solo `APP_ENV=local`.
- Sin cambios en el resto de las exigencias: clave, modelo, tarifas mayores a 0 con identidad de despliegue y presupuesto (ledger, D14).
- `.env.example` y `docs/eversys-conversations/go-live.md` (Fase 2, paso 4): variables de producción y requisito de facturación activa en Google AI.

## 3. Por qué esta solución

Se repite el patrón de EVP-320: la identidad del VPS más un opt-in propio por entorno. Una bandera no abre el otro entorno: `GEMINI_STAGING_ENABLED` no habilita producción y `GEMINI_PRODUCTION_ENABLED` no habilita staging.

## 4. Cómo se verificó

- `GeminiChatClientTest` en PHP 8.4: 15 tests y 118 aserciones aprobados. El test nuevo cubre producción sin opt-in, el opt-in de staging en producción, el de producción en staging, mayúsculas, otro entorno, el caso permitido y tarifa 0 con identidad.
- `ProductionEnvironmentTest` sigue tratando `production` sin opt-in como configuración inválida. Necesita MySQL: corre en CI.
- Pint y PHPStan sin errores en los archivos tocados.

## 5. Pendientes

- Requisito de operación: la clave de producción tiene que ser de un proyecto de Google AI con facturación activa. En el plan gratuito, Google puede usar el contenido de los mensajes de clientes reales.
- Variables en `/opt/everprop/api.env` (las secretas las carga Mauro): `CONVERSATIONS_AI_ENABLED=true`, `AGENT_LLM_PROVIDER=gemini`, `AGENT_LLM_MODEL=gemini-3.1-flash-lite`, `EVERPROP_DEPLOY_ENV=production`, `GEMINI_PRODUCTION_ENABLED=true`, tarifas `0.075`/`0.30`, `GEMINI_API_KEY` y `DB_QUEUE_RETRY_AFTER=240`.
- Release de `develop` a `main`, deploy en el VPS con backup previo, configuración de Meta para `everprop.app` y prueba con una cuenta del equipo, cada paso con autorización expresa.
- Antes de producción falta verificar los accesos de producción: forwards (`schema_versions` está en `2026-12-13.001`; no hay pendientes sin #289), dominios, CORS/R2, `tenant_domains`, credenciales de Meta y del proveedor.
