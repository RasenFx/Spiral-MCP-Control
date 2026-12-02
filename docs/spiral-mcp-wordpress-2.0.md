# Spiral-MCP-Wordpress 2.0

**Estado:** plan aparcado (2026-12-01). Por ahora no se va a hacer. Se guarda como referencia para cuando se decida hacer el cambio.

## Contexto

El plugin pasaría a llamarse **Spiral-MCP-WordPress**, con un renombrado completo: carpeta, archivo principal, text domain, producto de SPUpdater, ZIP y repo de GitHub. El skill ya se llama `spiral-mcp-wordpress`, así que con el cambio los dos nombres coinciden. Versión de partida: Spiral-MCP-Control 1.41.0.

## Qué NO se toca (para que los datos sigan funcionando)

Ninguno de estos identificadores lleva la palabra "control". Si se mantienen, el plugin nuevo encuentra los datos del viejo sin migrarlos:

- Prefijos `spiral_mcp_*`: opciones, capacidades, el rol `spiral_mcp_agent`, las tablas `{prefix}spiral_mcp_log` y `spiral_mcp_snapshots`, filtros, códigos de error y el cron.
- Constantes `SPIRAL_MCP_*`, las abilities `spiral-mcp/*`, la página `options-general.php?page=spiral-mcp` y el namespace `SpiralMcp\SPUpdater\WpClient`.
- Las entradas antiguas de `CHANGELOG.md` y `docs/informe-yt-builder-mcp.md` (en el repo principal), porque son históricas.

## Riesgos del renombrado completo

1. **SPUpdater no puede migrar el plugin.** WordPress actualiza dentro de la carpeta que ya existe. Una carpeta nueva es otro plugin, así que en cada sitio hay que hacer la migración a mano.
2. **No pueden estar activos los dos a la vez.** Declaran las mismas funciones y constantes, y eso da un error fatal. El plugin nuevo tiene que comprobarlo al arrancar.
3. **Borrar el plugin viejo borra los datos.** Su `uninstall.php` elimina el rol del agente, las capacidades y `spiral_mcp_settings`, que son los mismos que usa el nuevo. El agente perdería el acceso. Por eso hace falta una versión puente del plugin viejo.

## Pasos

### 1. Versión puente del plugin viejo: Spiral-MCP-Control 1.41.1, producto `spiral-mcp-control`

- `uninstall.php`: si existe `WP_PLUGIN_DIR/spiral-mcp-wordpress/spiral-mcp-wordpress.php`, sale sin borrar nada.
- Un aviso en wp-admin: "Este plugin ahora se llama Spiral-MCP-WordPress", con los pasos de la migración.
- Commit, ZIP `spiral-mcp-control-1.41.1.zip` y publicación en SPUpdater con el producto antiguo, para que todos los sitios la reciban antes de migrar.

### 2. Renombrado en este repo: Spiral-MCP-WordPress 2.0.0

Se propone la 2.0.0 porque cambia la identidad del plugin, aunque las abilities sigan siendo compatibles.

- `git mv spiral-mcp-control.php spiral-mcp-wordpress.php`. En la cabecera cambian `Plugin Name: Spiral-MCP-WordPress`, `Text Domain: spiral-mcp-wordpress` y la versión 2.0.0. También el aviso de `admin_notices` de la línea 27.
- **Protección al arrancar**, al principio del archivo principal: si `SPIRAL_MCP_VERSION` ya está definida (el plugin viejo está cargado), se muestra un aviso y el plugin no sigue cargando. Así se evita el error fatal.
- `includes/updates.php`: `productSlug: 'spiral-mcp-wordpress'`. `pluginFile` sale de `plugin_basename()`, así que se ajusta solo.
- Textos visibles con "Spiral-MCP-Control":
  - `includes/setup.php`: 5 apariciones.
  - `includes/admin.php:461`.
  - Las descripciones de abilities en `includes/plugins.php`, líneas 259, 560, 611 y 726.
- `includes/plugins.php`: la lista de plugins protegidos usa `plugin_basename( SPIRAL_MCP_FILE )`, así que sigue funcionando sin cambios.
- `@package Spiral_MCP_Control` → `Spiral_MCP_WordPress`. Es un cambio cosmético en unos 50 archivos: `includes/*`, `uninstall.php`, `tests/fixtures/*` y `tests/gen-skill-abilities.php`.
- Tests:
  - `tests/smoke.sh`, líneas 448, 456 y 466-467.
  - `tests/security.sh`, líneas 159, 168 y 362-370: la ruta protegida pasa a `Spiral-MCP-WordPress/spiral-mcp-wordpress.php`.
  - `tests/security-setup.php:26`.
- Skill:
  - `skills/spiral-mcp-wordpress/SKILL.md:3`.
  - `references/errors.md:26`.
  - `references/recipes.md:382`.
  - Después, regenerar `dist/spiral-mcp-wordpress.skill`.
- Documentación:
  - `README.md` y `CLAUDE.md`, que incluyen el comando del ZIP: `git archive --format=zip --prefix=spiral-mcp-wordpress/ -o dist/spiral-mcp-wordpress-X.Y.Z.zip HEAD -- spiral-mcp-wordpress.php uninstall.php includes LICENSE CHANGELOG.md`, el nombre del producto y la URL del skill `https://plugins.rasenfx.com/download/spiral-mcp-wordpress/skill`.
  - `docs/ROADMAP.md` y `docs/pruebas-seguridad.md`.
- `CHANGELOG.md`: una entrada 2.0.0 que explique el cambio de nombre y la migración. El changelog de la release en `dist/` también lleva el nombre nuevo (`spiral-mcp-wordpress-2.0.0-changelog.txt`, con el título `## Spiral-MCP-WordPress 2.0.0`).

> Los números de línea corresponden a la 1.41.0. Antes de empezar, vuelve a buscar con `git grep -n -i "spiral-mcp-control"`.

### 3. SPUpdater (https://plugins.rasenfx.com/admin)

- Crear el producto `spiral-mcp-wordpress` (gratuito) y subir el ZIP 2.0.0 junto con el skill (clave `skill`).
- El producto `spiral-mcp-control` se queda en la 1.41.1 y no recibe más versiones.

### 4. GitHub y carpetas locales

- Renombrar el repo `RasenFx/Spiral-MCP-Control` → `RasenFx/Spiral-MCP-WordPress`. GitHub redirige la URL antigua. Después, `git remote set-url origin https://github.com/RasenFx/Spiral-MCP-WordPress.git`.
- Renombrar la carpeta `D:\WP-Plugin-Develop\Spiral-MCP-Control` → `Spiral-MCP-WordPress`.
- En el sitio local (`wordpress-dev.test`), borrar la junction `wp-content\plugins\Spiral-MCP-Control` y crear `Spiral-MCP-WordPress`. WordPress lo verá desactivado, porque cambió la ruta. Se reactiva y los datos siguen ahí.

### 5. Repo principal (D:\WP-Plugin-Develop)

- `.gitignore`: `/Spiral-MCP-WordPress/`.
- `README.md`, `docs/entorno-local.md`, `docs/flujo-de-trabajo.md` y `docs/spupdater.md`: nombre, carpeta, junction, comando del ZIP, producto y URL del repo.
- Commit en el repo principal.

### 6. Memoria de Claude Code

Actualizar `MEMORY.md` y los archivos de memoria que nombran Spiral-MCP-Control o `spiral-mcp-control` (ZIP, producto, carpeta).

### 7. Migración en cada sitio instalado (a mano en wp-admin; Claude no se conecta a producción)

1. Actualizar a la 1.41.1 por SPUpdater.
2. Desactivar Spiral-MCP-Control.
3. Subir `spiral-mcp-wordpress-2.0.0.zip` y activarlo.
4. Comprobar que el agente sigue teniendo su rol y sus herramientas.
5. Borrar Spiral-MCP-Control. La protección de la 1.41.1 conserva los datos.

## Verificación (solo en local)

- `php -l` en los archivos tocados y `git grep -i "spiral-mcp-control"`. Solo deben quedar el CHANGELOG histórico y el código de la versión puente.
- `tests/smoke.sh` y `tests/security.sh` contra `wordpress-dev.test`, con la nueva ruta protegida.
- Simular la migración en local:
  1. Instalar `spiral-mcp-control-1.41.1.zip` como plugin aparte.
  2. Comprobar que, con el viejo activo, el nuevo muestra el aviso y no da error fatal.
  3. Desactivar el viejo y activar el nuevo.
  4. Borrar el viejo y confirmar que siguen existiendo el rol `spiral_mcp_agent`, la opción `spiral_mcp_settings` y las tablas.
- Comprobar que SPUpdater ofrece la actualización con el producto nuevo. Por ejemplo, publicar una 2.0.1 de prueba o revisar el registro del chequeo en el servidor.
