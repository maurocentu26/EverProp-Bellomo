# EVP-318: integrar los PRs del asistente (EVP-268..279)

Rama `ticket/EVP-318-integrar-prs-asistente`, desde `develop` (`7828f97`), con merges de:
#239 EVP-268, #240 EVP-269, #241 EVP-270, #242 EVP-271, #250 EVP-274, #251 EVP-275, #252 EVP-276, #253 EVP-277, #254 EVP-278, #255 EVP-279.

## Conflictos resueltos

| Archivo | Resolución |
|---|---|
| `PromptBuilder.php` | Regla 3: unidad concreta para visitar (EVP-271), con "día y hora concretos" (EVP-275). Regla 4: prioridad del pedido de llamada (EVP-268). Frase anti "ya lo registré" (EVP-274). Regla 5: reservar o señar, comprar (EVP-274) y no repetir lo ya informado (EVP-279). |
| `AgentCoordinator.php` | Se mantuvieron todos los cambios: `contactQuestion` (EVP-268), `persisted` y `persistedActions` (EVP-274), `$timezone` (EVP-275) y `guard_details` (EVP-276). |
| `config/agent.php` | `prompt_version` unificado: `coordinator-2026-12-18.318`. |
| `AgentTurnTest`, `OutputGuardTest`, `evals/cases/*.jsonl` | Unión de los tests y casos de cada ticket. Se agregaron las llaves de cierre que se perdieron en la unión. |
| `ModelEvalTest.php` | `visit_requests` (EVP-275), `expectedVisitFallback` (EVP-278) y `guard_details` en `run_outcomes` (EVP-276). |
| `data-and-contracts.md` | `registrar_contacto` toma lo de EVP-277; `solicitar_visita` toma lo de EVP-275. |

## Verificación

| Comprobación | Resultado |
|---|---|
| `node evals/validate.mjs` | OK, 318 casos válidos |
| `php -l` de los archivos con conflicto | OK |
| `./vendor/bin/pint --test` | OK (399 archivos) |
| `./vendor/bin/phpstan analyse --memory-limit=1G` | OK (367 archivos, 0 errores) |
| `php artisan test --no-coverage` | OK (1480 passed, 2 skipped — `EVAL_LLM` y `KNOWLEDGE_BENCH`, 11651 assertions) |
| Evaluación con el modelo real (`gemini-3.1-flash-lite`, `EVAL_LLM=configured` por segmentos) | 209 PASS, 30 DETERMINISTIC, 79 FAIL (49 `RATE_LIMITED` 429, 2 `TIMEOUT`, 4 límites documentados/fallback: `CRM-002`, `CRM-004`, `CRM-011`, `CRM-027`, y 24 de comportamiento/guardia) |

## Ajustes posteriores a la primera corrida real

En [PromptBuilder.php](../../everprop-api/app/Domain/AgentRuntime/Coordinator/PromptBuilder.php) se resolvieron las ambigüedades detectadas en la evaluación con `gemini-3.1-flash-lite`:
- Prohibición explícita de «disponible» / «disponibles» en respuestas (con reemplazos sugeridos).
- Presupuesto con moneda ya nombrada (`pesos`, `ARS`, `dólares`, `USD`): consultar `buscar_propiedades` sin repreguntar moneda.
- Prioridad de `registrar_interes` sobre `registrar_contacto` cuando ya hay una unidad puntual, sin placeholders en `contact_name` y usando `derivar_a_asesor` directamente fuera de horario.
- Derivación directa en el turno (`derivar_a_asesor`) ante links externos sospechosos, pedidos de WhatsApp/teléfono directo de asesor y cifras concretas de cuotas/TNA/descuentos sin financiación habilitada.

Nada se mergea a `develop` sin autorización expresa del dueño.
