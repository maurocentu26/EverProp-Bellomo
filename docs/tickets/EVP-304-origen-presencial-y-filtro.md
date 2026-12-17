# EVP-304 — Origen «Presencial» y filtro por origen en Estadísticas

Rama `ticket/EVP-304-origen-presencial-y-filtro` · desde `ticket/EVP-208-estadisticas-tabla-cartera` (`6107f51`) · 17/12/2026 · Claude con Ramiro.

> **Depende de [#265](https://github.com/maurocentu26/EverProp-Bellomo/pull/265) (EVP-303) y [#267](https://github.com/maurocentu26/EverProp-Bellomo/pull/267) (EVP-208).** Toca los mismos archivos, así que sale de la rama del #267. Se mergea después de esos dos; al entrar, se cambia la base del PR a `develop`.

## 1. Qué pedía el ticket

Poder cargar un lead con origen «Presencial», distinto de «Carga manual», y filtrar Estadísticas por uno o más orígenes combinados con los demás filtros. [EVP-304](https://eversys.atlassian.net/browse/EVP-304)

## 2. Qué se implementó

- **Origen «Presencial»** (`WALK_IN`) en el alta y la edición de leads, en la [API](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminLeadController.php) y en el panel. «Carga manual» conserva su código. La web pública no puede mandarlo.
- **Filtro en la [API](../../everprop-api/app/Domain/CRM/Http/Controllers/CommercialStatisticsController.php).** `source_channels[]` con lista cerrada: un valor desconocido da 422. Entre orígenes aplica O; con período, asesor, etapa y proyectos aplica Y. Alcanza a todas las métricas, la tabla mensual y las conversaciones, que se atribuyen por un lead del contacto que cumpla todos los filtros.
- **Orígenes reales.** El asistente guarda el tipo de canal (`INSTAGRAM_DM`) y el panel un código corto (`INSTAGRAM`). El filtro los trata como el mismo origen. Lo que no está en la lista cae en «Otro».
- **[Selector](../../everprop-public/src/components/admin/statistics/StatisticsSourceFilter.tsx) en el panel** con grupos («Redes sociales» y «Web»), donde marcar el grupo marca todos sus canales. Solo ofrece orígenes con leads en la empresa. La selección va en la URL, figura en la leyenda y la limpia «Restablecer filtros».

Sin cambios de esquema ni dependencias: `leads.source_channel` es texto libre.

## 3. Cómo se verificó

- MySQL 8.4 y PHP 8.4 en Docker. `CommercialStatisticsTest`, `CommercialStatisticsTableTest` y `ManualLeadContactTest`: **21 pruebas, 374 aserciones**. Cubren un origen, varios, el grupo completo, «Otro», la combinación con proyecto, asesor y etapa, valores inválidos, el 403 y que los leads de otro tenant no cuenten ni aparezcan en las opciones.
- Suite completa contra `develop` en el mismo entorno: 1423 pruebas, **ninguna falla nueva**. Las 150 que fallan en esta máquina fallan igual en `develop`. El CI es el que confirma el total.
- Pint: 396 archivos. PHPStan: sin errores.
- Panel: `test:statistics` **15/15**, lint sin errores (133 avisos previos), build aprobado. La suite web completa da 312 bien y 5 mal, la misma cantidad de fallas que informa EVP-303.
- Navegador en modo demo, 1366 px y 375 px: grupo completo, grupo parcial, combinación con «Presencial», recarga con la URL, vista Tabla, restablecer y selector en alta y edición.
- Revisión independiente con la pauta `tenant-isolation-reviewer`: sin hallazgos de aislamiento ni de roles, y el filtro llega a todos los bloques. Se corrigieron los textos de «Cómo se calculan», que no mencionaban el origen.

## 4. Pendientes y riesgos

- **Editar un lead que entró por chat le cambia el origen.** El formulario de edición no reconoce `INSTAGRAM_DM`, `FACEBOOK_MESSENGER` ni `WEB_CHAT`, muestra «Web» y al guardar los pasa a `WEB_FORM` sin avisar. Ya pasaba antes, pero ahora altera lo que mide este filtro. **Necesita ticket propio, y conviene que salga pronto.**
- El formulario de la web se registra como `WEB_CHAT`, así que suma en «Chat web» y no en «Formulario web» hasta que se resuelva [EVP-139](https://eversys.atlassian.net/browse/EVP-139).
- Un contacto con leads de distintos orígenes cuenta sus conversaciones en cada uno. La suma por origen puede superar el total, igual que ya pasa con proyectos y etapas. Está aclarado en pantalla.
- `PUT` con `source_channel: null` devuelve 500 (la columna no admite nulos). Es anterior y el panel nunca lo manda.
- Falta probarlo en staging después del merge.

**Volver atrás:** revertir el commit. Los leads ya cargados como `WALK_IN` quedan con ese código y se verían como `WALK_IN` en la ficha.
