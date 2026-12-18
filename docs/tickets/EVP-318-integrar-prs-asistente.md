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
| Suite de backend, Pint y PHPStan | En el CI del PR (no hay stack local libre) |
| Evaluación con el modelo real | Pendiente: requiere autorización (costo del proveedor) |

Nada se mergea a `develop` sin autorización expresa del dueño.
