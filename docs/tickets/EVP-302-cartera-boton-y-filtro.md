# EVP-302 — Cartera: botón «Agregar a cartera» en las acciones del lead y filtro por proyecto

Rama `ticket/EVP-302-cartera-boton-y-filtro` · desde `develop` (`e138a5d`, ya incluye EVP-301) · 17/12/2026 · Claude con Ramiro.

## 1. Qué pedía el ticket

Que un cliente entre a la cartera solo por decisión del asesor, con un botón visible en las acciones del lead cuando cumple los requisitos, sin ninguna alta automática, y que la vista Cartera se pueda filtrar por proyecto de interés. [EVP-302](https://eversys.atlassian.net/browse/EVP-302)

## 2. Qué se implementó

- **Botón.** «Agregar a cartera» pasa del panel lateral a las acciones de la [ficha](../../everprop-public/src/components/admin/LeadDetailView.tsx). Se ve solo si la API dice que el lead cumple los requisitos y la persona puede agregarlo. En escritorio es el primer botón de la cabecera; en celular está en «Más acciones», porque la barra fija no tiene lugar. Al agregar, la ficha se actualiza sin recargar. Los requisitos y la clave de idempotencia son los que ya existían.
- **Sin altas automáticas.** No había ninguna en el código. Se agregó una prueba que cambia de etapa, reasigna, registra seguimiento y corre las tareas programadas sobre un lead que cumple los requisitos, y comprueba que no entra solo.
- **Filtro por proyecto.** El [listado](../../everprop-api/app/Domain/CRM/Http/Controllers/AdminPortfolioController.php) acepta `project_id[]` (hasta 50 UUID) y `without_project`. Entre proyectos aplica O; con el asesor aplica Y. Totales y desglose por asesor siguen al filtro. Un proyecto ajeno, borrado o inexistente devuelve una lista vacía, sin revelar si existe. En el [panel](../../everprop-public/src/app/admin/cartera/page.tsx) es un selector múltiple con «Sin proyecto».
- **Una sola definición de «proyecto del cliente».** [`LeadPortfolio::leadProjects`](../../everprop-api/app/Domain/CRM/Services/LeadPortfolio.php) la usan la columna, el filtro y las opciones: intereses vigentes con proyecto más el proyecto de los inmuebles vinculados, sin los descartados. Es la misma regla que usa Estadísticas en EVP-303.

Sin cambios de esquema ni dependencias.

## 3. Qué cambia a la vista

La columna «Proyectos» de Cartera ahora suma los proyectos de los inmuebles vinculados y deja de mostrar los descartados. Antes leía solo los intereses: un lead creado con una unidad, sin ficha de interés, aparecía sin proyecto.

## 4. Cómo se verificó

- MySQL 8.4 y PHP 8.4 en Docker. `PortfolioTest`: **11 pruebas, 195 aserciones**, incluidas las negativas entre tenants y por rol.
- Suite completa contra `develop` en el mismo entorno: 1420 pruebas, **ninguna falla nueva**. Las 150 que fallan en esta máquina fallan igual en `develop` (conversaciones, agente y Meta). El CI es el que confirma el total.
- Pint: 394 archivos. PHPStan: sin errores.
- Panel: `test:portfolio` **12/12**, lint sin errores (133 avisos previos), build aprobado.
- Navegador en modo demo, 1366 px y 375 px: filtro con uno, varios y «Sin proyecto», totales, botón en escritorio y en celular, y alta sin recargar. Ahí apareció y se corrigió que el botón rompía la barra fija en celular.
- Revisión independiente con la pauta `tenant-isolation-reviewer`: sin hallazgos de aislamiento ni de roles, y 25 variantes de parámetros inválidos sin ningún 500. De sus observaciones se corrigieron dos del panel: el filtro elegido que quedaba activo sin casilla al salir su último cliente, y «Reintentar», que mostraba el botón con datos viejos.

## 5. Pendientes y riesgos

- **Un proyecto quitado puede seguir en Cartera.** Si el inmueble se vinculó por fuera de la ficha de interés (web, alta con unidad o asistente), borrar o cambiar el interés no descarta ese vínculo, y el proyecto sigue contando en la columna y en el filtro. Viene de cómo `LeadInterests::syncUnitLink` trata esos vínculos desde EVP-178; cambiarlo afecta visitas, estadísticas y cobranzas, por eso no se toca acá. **A decidir en un ticket aparte.**
- En modo demo el administrador no puede agregar, pero en la API gerencia y administración sí. Es una diferencia anterior a este ticket.
- Falta probarlo en staging después del merge.

**Volver atrás:** revertir el commit. No hay SQL ni datos que deshacer.
