# EVP-321 — Refactorizar Configuración a estilo SaaS con secciones separadas, íconos y buscador

Rama `ticket/EVP-321-configuracion-saas` · base `origin/develop` · fecha 2026-12-20 · autor (agente Antigravity + Mauro Centurión)

## 1. Qué pedía el ticket
Adaptar el módulo de Configuración (`/admin/settings`) a un estilo SaaS más claro y ordenado:
- Separar las distintas secciones de configuración en categorías navegables.
- Agregar íconos y logos de marca (Instagram, WhatsApp, Messenger, IA, Horarios, Cartera, Notificaciones, Cuenta, Apariencia).
- Incorporar un buscador de configuraciones en tiempo real.
- Mantener compatibilidad con modos Chica/Grande, temas Light/Dark y las pruebas existentes (`settings-redesign.test.mjs`).

Fuera de alcance: cambios de API/backend o modificaciones a la lógica de confirmación/permisos de los conectores.

## 2. Qué se implementó
- `everprop-public/src/app/admin/settings/page.tsx`:
  - Estructura SaaS con cabecera dedicada + buscador en tiempo real (`type="search"`, normalizado sin tildes, botón de limpiar y estado vacío claro).
  - Navegación por categorías (`Todas`, `General`, `Canales`, `Operación e IA`) con íconos y contador de configuraciones (sidebar sticky en desktop y tira horizontal deslizable en mobile).
  - Separación de los 9 bloques en grupos temáticos:
    - **General:** Tu cuenta (`UserRound`), Apariencia y lectura (`Palette`), Notificaciones y avisos (`Bell`, integrando `PushPreferences` y enlace a `/admin/notifications`).
    - **Canales:** WhatsApp Business (`WhatsAppLogo`), Instagram (`InstagramLogo`), Facebook Messenger (`MessengerLogo`).
    - **Operación e IA:** Inteligencia artificial (`Bot`), Horarios de atención (`Clock3`), Cartera de protección (`ShieldCheck`).
  - Logos SVG propios para Instagram, WhatsApp y Messenger y badges de íconos con tonos semánticos en Light y Dark.
- `everprop-public/src/app/admin-catalog.css`:
  - Reglas `.settings-saas-*` gobernadas por tokens `--panel-*`, integrando los subcomponentes (`AiSettings`, `BusinessHoursSettings`, `WhatsAppConnect`, `InstagramConnect`, `MessengerConnect`, `PortfolioSettings`, `PushPreferences`) sin dobles bordes ni padding duplicado.
- `everprop-public/tests/settings-redesign.test.mjs`:
  - Nuevo test `EVP-321` verificando buscador, navegación por secciones, logos de canales y categorías separadas.

## 3. Por qué esta solución
- Envolver los componentes de configuración existentes dentro de tarjetas SaaS homogéneas evita duplicar o alterar la lógica crítica de confirmaciones, solo-lectura y seguridad ya probada en `EVP-78`.
- Los logos SVG inline no agregan dependencias ni requests externos y se adaptan automáticamente al tema Light/Dark.

## 4. Cómo se verificó
- `node --test tests/settings-redesign.test.mjs tests/panel-design-system.test.mjs tests/qa-ux-ui-regression.test.mjs`: **18/18 tests pasados**.
- `npx eslint src/app/admin/settings/page.tsx`: **0 errores, 0 warnings**.
- `npm run build`: **compilación exitosa** (TypeScript limpio, 40/40 rutas).
- Pendiente: QA visual interactivo en navegador (Chica/Grande × Light/Dark, desktop y mobile).

## 5. Pendientes y riesgos
- Push de la rama y apertura de PR hacia `develop` sujetos a autorización expresa del usuario.
