# EVP-314 — Editar un lead conserva su origen real

Rama `ticket/EVP-314-origen-del-lead-al-editar` · base `develop` `3e636b9d` · commit `09caa343` · fecha 2026-12-29 · autor Claude Opus 5.6 y Mauro Centurión

## 1. Qué pedía el ticket

Que guardar cualquier cambio en un lead no le cambie el origen. Hasta ahora, editar el teléfono de un lead que entró por Messenger o por el chat web lo pasaba a `WEB_FORM`, y uno de Instagram pasaba de `INSTAGRAM_DM` a `INSTAGRAM`. Eso mueve leads de un origen a otro sin que nadie lo pida.

Criterios de aceptación:

1. Editar el nombre o el teléfono de un lead de Instagram, Messenger o chat web conserva su `source_channel`.
2. El panel muestra el origen real de esos leads.
3. Un `PUT` con `source_channel: null` responde 422, no 500.
4. Revisión de `tenant-isolation-reviewer`, sin cambios de esquema SQL.
5. El editor rápido de la ficha envía el origen si el usuario lo cambia.

Fuera de alcance: corregir los leads que ya perdieron su origen y el filtro de Estadísticas (EVP-304).

## 2. Qué se implementó

**Panel**

- `everprop-public/src/lib/everprop-api.ts`
  - `mapLead` agrega `originLocked`: el origen queda bloqueado cuando la etiqueta que se muestra no vuelve al código guardado. `INSTAGRAM_DM` se lee «Instagram», que al guardarse sería `INSTAGRAM`.
  - `leadOriginCode` ya no convierte una etiqueta desconocida en `WEB_FORM`. Al editar, no se envía nada; el alta conserva `WEB_FORM` por defecto porque la usan las simulaciones.
- `everprop-public/src/components/admin/NewLeadForm.tsx` («Editar ficha»): muestra el origen real, lo deshabilita con la aclaración «Lo registró el canal por el que ingresó.» cuando vino de un canal, y lo envía solo si cambió.
- `everprop-public/src/components/admin/LeadProfileEditor.tsx` y `handleSaveProfile` en `LeadDetailView.tsx` (editor rápido): mismo criterio, y ahora envía el origen si se cambió. Un origen sin tocar sigue al del lead cuando se recarga por un conflicto de versión.
- `everprop-public/src/components/admin/NewLeadDrawer.tsx`: deja de enviar el origen, que ahí nunca se puede editar.

**API**

- `everprop-api/app/Domain/CRM/Http/Controllers/AdminLeadController.php`, `update()`: `source_channel` pasa de `nullable` a `sometimes|required`. Si no viene, se conserva el guardado; nulo o vacío da 422.

Sin cambios de esquema, configuración ni variables.

## 3. Por qué esta solución

- Enviar solo lo que cambió es lo que el formulario ya hacía con la etapa y el asesor.
- Sumar «Messenger» y «Chat web» a la lista de códigos no alcanzaba: «Instagram» sirve para dos códigos y se seguiría pisando.
- El bloqueo se deduce del mapeo, sin otra lista de canales que mantener. Un código manual nuevo, como `WALK_IN` de EVP-304, queda editable con solo sumarlo a los dos mapas.
- Límite conocido: un lead que entró por una conversación de WhatsApp tiene el mismo código (`WHATSAPP`) que uno cargado a mano, así que su origen sigue siendo editable. Distinguirlos requiere que la API exponga `source_kind`.
- Límite conocido: la API sigue aceptando que se cambie un origen de canal por uno manual si alguien lo pide explícitamente. Una pestaña abierta con el panel anterior puede pisar un origen hasta que se recargue.

## 4. Cómo se verificó

Entorno local, 2026-12-29. API con PHP 8.4 y MySQL 8.4 en Docker.

| Comprobación | Resultado |
|---|---|
| Tests del panel (`node --test`) | 364 de 364 |
| Tests de la API, `tests/Feature/CRM` | 161 de 161 |
| Test nuevo con la regla anterior | falla con `1048 Column 'source_channel' cannot be null`, el 500 del ticket |
| PHPStan, Pint (archivos tocados), TypeScript, `next build` | sin errores |
| ESLint (archivos tocados) | 0 errores, 34 advertencias |

En el navegador, panel contra la API y la base reales, con leads ficticios que después se borraron:

| Lead | Cambio | Origen antes | Origen después |
|---|---|---|---|
| Messenger | teléfono | `FACEBOOK_MESSENGER` | `FACEBOOK_MESSENGER` |
| Instagram | nombre | `INSTAGRAM_DM` | `INSTAGRAM_DM` |
| Chat web | notas | `WEB_CHAT` | `WEB_CHAT` |
| Referido | origen a Portal | `REFERRAL` | `PORTAL` |

Un `PUT` con `source_channel: null` respondió 422.

El criterio 5 está cubierto solo por test: hoy ninguna pantalla abre el editor rápido (`setProfileEditorOpen(true)` no se llama en ningún lado).

Revisión con los criterios de `tenant-isolation-reviewer` (solo lectura, por un agente distinto del que escribió el código): aprobado con observaciones, sin hallazgos bloqueantes ni altos. El tenant, la policy y el orden de autorización de `update()` no cambian, y el caso negativo prueba el aislamiento. Sus dos observaciones sobre el código, el bloqueo solo en el panel (media) y WhatsApp editable (menor), son los límites conocidos de la sección 3.

No verificado: staging y la suite completa de la API (se corrió la de CRM).

## 5. Pendientes y riesgos

- **Conflicto con EVP-304.** Esa rama se integró a la de EVP-208 y todavía no está en `develop`. Va a chocar en `AdminLeadController.php` y `everprop-api.ts`: hay que conservar `sometimes|required` y sumar `WALK_IN` a la lista y a los dos mapas. No hay conflictos con los PR abiertos de EVP-362 y EVP-336.
- **Datos ya alterados.** Los leads editados antes de este cambio siguen con el origen equivocado. Recuperarlos necesita otro ticket.
- **Código sin uso.** `LeadProfileEditor` y `NewLeadDrawer` no se abren desde ninguna pantalla. Conviene borrarlos en otro ticket.
- **Visual, anterior a este cambio.** A 1024 px los desplegables «Origen» y «Estado comercial» se superponen en «Editar ficha», por `min-width: max-content` en `admin-design.css`.
