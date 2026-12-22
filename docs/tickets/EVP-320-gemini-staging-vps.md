# EVP-320: Gemini en el staging del VPS con identidad de entorno propia

## Problema

Tras la migración al VPS (EVP-300), el staging de `/opt/everprop-staging` corre con `APP_ENV=production` y sin `RAILWAY_ENVIRONMENT_NAME`. `GeminiChatClient::environmentAllowed()` solo permite Gemini en local o con la identidad de Railway `staging`, así que el asistente no podía responder en «Probar asistente». Simular la variable de Railway está desaconsejado en `.env.example`.

## Cambio

- [config/services.php](../../everprop-api/config/services.php): `services.gemini.railway_environment` toma `RAILWAY_ENVIRONMENT_NAME` y, si no existe, `EVERPROP_DEPLOY_ENV`. Si están las dos, gana la de Railway. La compuerta no cambia:
  - solo `staging` junto con `GEMINI_STAGING_ENABLED=true` habilita Gemini;
  - con una identidad declarada, las tarifas tienen que ser mayores a 0;
  - cualquier otro valor lo rechaza.
- [.env.example](../../everprop-api/.env.example): documenta `EVERPROP_DEPLOY_ENV` y que nunca se pone `staging` fuera de staging.
- [GeminiChatClientTest.php](../../everprop-api/tests/Feature/AgentRuntime/GeminiChatClientTest.php): prueba la nueva lectura de la variable y los casos negativos.
  - Toma `EVERPROP_DEPLOY_ENV` cuando falta la variable de Railway, y la de Railway gana si están las dos.
  - Gemini queda bloqueado con `staging` sin opt-in, con `production` y con `Staging`, que difiere en mayúsculas.

## Verificación

Se corrió en un contenedor descartable con la imagen PHP 8.4 del proyecto, porque otra sesión ocupaba el stack local.

| Comprobación | Resultado |
|---|---|
| `phpunit tests/Feature/AgentRuntime/GeminiChatClientTest.php` | OK (14 tests, 110 assertions) |
| Mutación: sin el cambio en `services.php`, el test nuevo falla | FAIL, como se esperaba |
| `pint --test` y `phpstan analyse` de los archivos tocados | OK |
| Suite completa | En el CI del PR |

## Para habilitarlo en staging (después del merge)

1. Desplegar en `/opt/everprop-staging`.
2. Cargar en `api.env`:
   - `EVERPROP_DEPLOY_ENV=staging`
   - `GEMINI_STAGING_ENABLED=true`
   - `AGENT_LLM_PROVIDER=gemini` y `AGENT_LLM_MODEL`
   - las tarifas `GEMINI_INPUT_MICROS_PER_TOKEN` y `GEMINI_OUTPUT_MICROS_PER_TOKEN`
   - `CONVERSATIONS_AI_ENABLED=true`
3. El dueño carga `GEMINI_API_KEY`; nunca va en Git ni en informes.
4. Reiniciar la API y el worker.

Producción no lleva `EVERPROP_DEPLOY_ENV=staging`.
