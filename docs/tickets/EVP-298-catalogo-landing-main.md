# EVP-298 — Release parcial a main: catálogo de la landing (EVP-55 + EVP-222 + EVP-223)

Rama `release/evp-298-catalogo-landing`, desde `main` en `71338bb` · origen del port: `develop` en `2e1fa0f` · 2026-12-17

## 1. Qué pedía el ticket
Que producción sirva el catálogo de la web (`GET /api/v1/public/landing/projects`, hoy 404) y que el panel tenga "Proyectos web". Es un port, sin IA ni conversaciones.

## 2. Qué entra
- **API:** `ProjectLandingController`, servicio `ProjectLanding`, rutas de la landing, `channel=landing` en proyectos y propiedades públicas, e integración con el alta guiada.
- **Comandos:** `everprop:landing-assets` y `everprop:landing-sync-media`.
- **Almacenamiento:** disco `r2`. El paquete `league/flysystem-aws-s3-v3` ya estaba en `main`.
- **Base:** forward `2026-10-22.001_project_landing.sql`, idéntico al de `develop`. Suma 2 tablas y 4 claves foráneas. `production-check --connections` falla si falta.
- **Panel:** sección "Web" y pasos 3 a 5 del alta guiada.
- **Contrato:** rutas y esquema de la landing en `openapi.yaml`.

## 3. Diferencias con develop
- Sin `PublicInventory` (asistente): se quitaron sus aserciones de `ProjectLandingTest` y `ProjectIntakeTest`.
- `PropertyIndexRequest` y `Property` reciben solo lo de `channel=landing`. Los campos residenciales dependen de `2026-11-25.001` y quedan afuera.
- El control de producción también exige la fila de `schema_versions`, no solo las tablas.
- "Ver Landing en Vivo" abría `http://localhost:3001`; ahora abre la web pública. **`develop` tiene el mismo error:** se corrige al mergear `main`.
- No entra `everprop:landing-content`: solo admite la base local.

## 4. Verificación
- MySQL 8.4 aislado, desde cero: baseline y 21 forwards; `everprop:schema:verify` OK en desarrollo y testing.
- 267 pruebas de la API pasan, con los casos entre clientes de `ProjectLandingTest`. Pint y PHPStan sin errores.
- Panel: 162 pruebas pasan; `lint`, `tsc` y `build` sin errores.
- Recorrido local con los 31 proyectos publicados en staging: la respuesta es igual a la de staging, más el campo `videos` (vacío), que staging todavía no tiene. Ninguno dice "Pre-venta".
- Web compilada en modo producción contra esta API: las 38 direcciones del sitemap responden 200. Una consulta enviada dos veces con la misma clave se registra una sola vez.
- Panel local como administrador: listado, editor y alta guiada abren sin errores.

Sin probar: la subida de fotos a R2 (necesita credenciales) y producción.

## 5. Antes de desplegar
1. Backup y prueba de restauración.
2. Comparar `schema_versions` con los forwards de `main` y aplicar los que falten, con autorización expresa. **La API nueva consulta `project_landing` en los listados públicos: el forward va antes que el código.**
3. `everprop:schema:verify` y `everprop:production-check --connections`.
4. Revisar dominios, CORS (también el de R2), Sanctum y cookies de producción.
5. Para subir fotos: cargar las variables `CLOUDFLARE_R2_*`.

## 6. Al cargar el contenido
- Registrar primero los archivos de cada proyecto (`everprop:landing-assets`). Sin eso la web los muestra, pero el panel no deja guardar cambios.
- Un proyecto con presentación en borrador deja de aparecer, con sus unidades, en los listados públicos. Los que no tienen presentación siguen igual.
- El estado del inventario no frena la publicación en la web: depende solo de "Mostrar en la landing".

## 7. Vuelta atrás
Volver a la versión anterior de la API y del panel. Las tablas pueden quedar: el código anterior no las usa.
