# Servicio de pago: pasarela MCP alojada para Spiral

**Estado:** planificado (2026-12-01), aprobado para hacerlo en un futuro cercano. Todavía no se ha implementado nada.

## Contexto
Hoy cada WordPress es su propio servidor MCP. El cliente instala Spiral y MCP Adapter, crea un usuario con el rol del agente, genera una Application Password y configura su IA con `https://su-sitio/wp-json/mcp/mcp-adapter-default-server`. Son demasiados pasos técnicos, y con claude.ai web o móvil no es sencillo.

La idea es ofrecer un **servicio de pago por suscripción por sitio**:
1. El cliente se registra en el portal de RasenFx y paga.
2. Instala Spiral en su WordPress y pulsa **Conectar con RasenFx**.
3. En su IA (Claude, ChatGPT, Cursor…) añade una sola URL, `https://mcp.rasenfx.com/mcp`, o elige el conector en el directorio de su IA. Entra con su cuenta mediante OAuth y elige el sitio.

El plugin sigue siendo gratuito (GPL) y se puede seguir usando con conexión directa. Lo que se cobra es la comodidad, la conexión desde cualquier IA y la gestión de varios sitios.

Decisiones tomadas: pasarela alojada, ampliar SPUpdater (`plugins.rasenfx.com`) y cobrar una suscripción por sitio.

## Arquitectura
```
IA del cliente ──(MCP Streamable HTTP + OAuth 2.1)──► Pasarela (SPUpdater, mcp.rasenfx.com)
                                                         │ comprueba token, suscripción y cupo
                                                         ▼
                              WordPress del cliente: /wp-json/mcp/mcp-adapter-default-server
                              (usuario agente + Application Password creada al vincular)
```
La pasarela es un **proxy de MCP a MCP**. No reimplementa ninguna herramienta: reenvía `initialize`, `tools/list` y `tools/call` al MCP Adapter del sitio. Así cada sitio ofrece sus propias abilities (YOOtheme, Elementor, WooCommerce…) y los permisos, la auditoría y los snapshots siguen funcionando igual que ahora.

## Componentes

### 1. SPUpdater: cuentas, sitios y cobro
Ya existen `User`, `Plan`, `Subscription`, `License`, `Activation`, el portal (Fortify y Livewire) y los webhooks de WooCommerce.
- **Modelo nuevo `Site`** con estos campos:
  - `user_id` y `subscription_id`.
  - `url`, `name` y `status` (`pending`, `active`, `suspended`, `revoked`).
  - `mcp_endpoint`.
  - `credential`, cifrada con el cast `encrypted` de Laravel.
  - `plugin_version`, `last_seen_at` y `paired_at`.
- **Plan**: un campo `max_sites`. Un sitio solo está activo si su suscripción está activa y queda cupo. Los webhooks que ya existen (`subscription.cancelled`…) suspenden los sitios automáticamente.
- **Portal → Mis sitios**:
  - Añadir un sitio, que genera un código de vinculación de un solo uso que caduca en 15 minutos.
  - Ver el estado y la URL MCP para copiar.
  - Desvincular.
  - Revocar todos los accesos.
- **Panel `/admin`**: un recurso de Filament para los sitios, con el estado y la opción de suspender.
- **API de vinculación** (`/api/v1/sites/pair`, `/heartbeat`, `/unpair`): el plugin envía el código, la URL, el endpoint MCP y la credencial, y recibe un `site_id`.

### 2. OAuth 2.1 (SPUpdater como servidor de autorización)
- **Laravel Passport** con authorization code + PKCE y tokens por usuario. El token da acceso a los sitios de ese usuario.
- **Registro dinámico de clientes (RFC 7591)**: lo usan los conectores de Claude y ChatGPT. Passport no lo trae, así que hay que hacer un endpoint propio `/oauth/register` que cree el cliente público.
- **Metadatos**:
  - `/.well-known/oauth-authorization-server` (RFC 8414).
  - `/.well-known/oauth-protected-resource` (RFC 9728).
  - `WWW-Authenticate` en los 401 de la pasarela.
- **Pantalla de consentimiento** en el portal: "Claude quiere acceder a:", con la lista de los sitios activos del usuario para elegir uno. El token se emite ligado a ese sitio.

### 3. Pasarela MCP (en el propio Laravel, primera versión)
- **Ruta**: `POST /s/{site}` con transporte Streamable HTTP y respuestas JSON sin SSE. Funciona con PHP-FPM y no exige servidores persistentes.
- **Una sola URL para todos** (`https://mcp.rasenfx.com/mcp`). Es obligatoria para aparecer en los directorios, porque un listado tiene una URL fija. El sitio se elige en la pantalla de consentimiento de OAuth y el token queda ligado a ese sitio, así que no hay llamadas al sitio equivocado. Para usar otro sitio, se añade el conector otra vez y se elige el otro. La ruta `/s/{site}` puede quedarse como atajo para conectores personalizados.
- **En cada petición**:
  1. Validar el token y que el sitio pertenezca al usuario.
  2. Comprobar que el sitio está `active` y que la suscripción está vigente.
  3. Aplicar un límite de peticiones por sitio.
  4. Reenviar la petición con `Authorization: Basic` (usuario agente y Application Password).
  5. Mapear `Mcp-Session-Id`: la sesión del cliente con la sesión del sitio, guardada en Redis.
- **Errores claros para la IA**:
  - Suscripción vencida: "renueva en el portal".
  - Sitio caído o 401: "vuelve a vincular desde Ajustes > Spiral-MCP".
- **Registro**: solo metadatos (herramienta, duración, código de respuesta), **nunca** argumentos ni resultados, por privacidad. La auditoría detallada ya vive en el sitio (`spiral_mcp_log`).
- **Si crece el tráfico**: mover la pasarela a un Worker de Cloudflare que consulte a SPUpdater. Para la v1 no hace falta.

### 4. Plugin Spiral: pestaña "Servicio RasenFx" en Ajustes > Spiral-MCP
- **Pegar el código de vinculación**, o el botón **Conectar con RasenFx**, que lleva al portal y vuelve con el código. Al vincular, el plugin:
  1. Crea o reutiliza el usuario `spiral-servicio` con el rol `spiral_mcp_agent`.
  2. Crea su Application Password (`WP_Application_Passwords::create_new_application_password`).
  3. La envía por HTTPS a `/api/v1/sites/pair` y guarda `site_id`. La contraseña no se guarda en el sitio.
- **Comprobaciones previas**, reutilizando lo de `includes/setup.php`:
  - HTTPS activo.
  - MCP Adapter activo.
  - La cabecera `Authorization` llega a PHP. Es el problema de mod_fcgid ya documentado: hay que probarlo con una llamada a sí mismo.
- **Desvincular**: revoca la Application Password y avisa a SPUpdater. Un heartbeat diario envía la versión y el estado.
- **Qué controla el cliente**: los permisos que la IA tiene a través del servicio los sigue decidiendo él en la pestaña Permisos del agente. El servicio nunca tiene más acceso que el rol.
- Código en un módulo nuevo, `includes/service.php`, con su `require_once` en el archivo principal y las convenciones `spiral_mcp_*`.

### 5. Legal y operación
- **Términos del servicio y política de privacidad**: el contenido de los sitios pasa por la pasarela, así que RasenFx es encargado del tratamiento según el RGPD y hace falta un contrato de encargo (DPA).
- **Seguridad**:
  - Credenciales cifradas y la clave de cifrado fuera de la base de datos.
  - Botón de emergencia en `/admin` que revoca todas las credenciales.
  - Revisión de seguridad con la batería de `tests/security.sh` ampliada.
- **Disponibilidad**: monitorización de la pasarela. Si la pasarela cae, el cliente sigue teniendo la conexión directa como alternativa.

## Servicios de valor añadido
**Principio**: el trabajo pesado se hace en el servicio, no en el plugin. Como el plugin es GPL, una función que corre solo en el plugin se puede desbloquear. Una que depende del servidor de RasenFx solo funciona con la suscripción activa. El plugin pone únicamente los ganchos. El heartbeat le devuelve la lista `features` del plan del sitio y el plugin solo activa lo que esa lista incluye.

Los tres servicios se ofrecen de dos formas:
- **Herramientas propias de la pasarela** (namespace `rasenfx/*`): la pasarela las añade a `tools/list` junto a las del sitio. Así la IA puede analizar con `rasenfx/*` y después corregir con las `spiral-mcp/*`. Por ejemplo: auditoría SEO → `update-seo` / `update-media` para los `alt` que faltan.
- **Portal → panel del sitio**: informes, historial y alertas por correo.

### A. Optimización de imágenes (redimensionar y convertir a WebP)
- **Subidas nuevas**: un gancho en `wp_handle_upload` (antes de que exista el adjunto, así nada apunta todavía al archivo) envía la imagen al servicio. El servicio la redimensiona a un ancho máximo configurable y la convierte a WebP (o AVIF) con libvips en una cola de Horizon. El plugin guarda el resultado y WordPress genera las miniaturas a partir de él.
  - Si el servicio no responde, la subida sigue con el original: nunca se bloquea al usuario.
  - Esto cubre también lo que sube el agente con `upload-media` / `create-upload-url`.
- **Biblioteca existente** (optimización masiva, más delicada):
  - Convertir a WebP cambia la URL. Los layouts de YOOtheme y Elementor guardan la ruta de la imagen, así que hay que reemplazar las referencias usando lo que ya hace `find-media-usage` (`includes/media.php`).
  - Hay que guardar un snapshot y el original para poder deshacer.
  - Primera versión: solo comprimir sin cambiar el formato (la URL no cambia). Conversión con cambio de referencias en una segunda versión.
- **Ajustes en Spiral**: ancho máximo, calidad, formato, conservar el original o no.
- **Ability nueva**: `spiral-mcp/optimize-media` (por ID o por lotes) con un informe del ahorro.
- **YOOtheme**: ya tiene su ajuste `webp` (`config.webp`), que convierte las imágenes de su caché. Hay que documentar cómo convive con esto para no procesar dos veces.

### B. Análisis SEO
- **Se hace desde el servicio rastreando el sitio público** (sitemap y páginas), sin credenciales:
  - Título y meta descripción (longitud, duplicados).
  - H1 y estructura de encabezados.
  - Imágenes sin `alt`.
  - Enlaces rotos internos y externos.
  - Canonical y noindex.
  - Datos estructurados (schema).
  - Contenido escaso.
  - Velocidad y Core Web Vitals con la API de PageSpeed Insights.
- **Con datos del plugin**:
  - Los ajustes de Yoast (`get-seo-settings`).
  - Los 404 de Redirection (`list-404-errors`), con una sugerencia de redirección.
- **Herramientas**: `rasenfx/seo-audit` (una página o todo el sitio), `rasenfx/seo-report` (último informe) y `rasenfx/seo-issues` (lista priorizada con la herramienta Spiral que corrige cada problema).
- **Informe mensual** por correo y evolución de la puntuación en el portal.

### C. Monitorización de seguridad
- **Externa, desde el servicio**:
  - Disponibilidad (uptime) y tiempo de respuesta.
  - Caducidad del certificado SSL y del dominio.
  - Listas negras: Google Safe Browsing.
  - Cambios inesperados en la portada (defacement).
  - Cabeceras de seguridad.
- **Interna, enviada por el plugin en el heartbeat**:
  - Versiones de WordPress, plugins y temas, cruzadas con una base de vulnerabilidades. **Verificar la licencia de uso comercial**: WPScan la cobra; revisar Wordfence Intelligence y Patchstack.
  - Integridad de los archivos del núcleo frente a los checksums de api.wordpress.org.
  - Administradores nuevos.
  - `WP_DEBUG` y la edición de archivos activados.
  - Picos de inicios de sesión fallidos.
- **Alertas** por correo y en el portal. Herramienta `rasenfx/security-status` para que la IA explique los problemas y, si el cliente quiere, los corrija: por ejemplo, actualizar un plugin vulnerable con `update-plugin`, que ya tiene los dos cerrojos.

### Planes sugeridos (precios pendientes)
| Plan | Incluye |
|---|---|
| Básico | Pasarela MCP para 1 sitio |
| Pro | Básico + optimización de imágenes + análisis SEO |
| Agencia | Pro + monitorización de seguridad + varios sitios e informes con su marca |

El modelo `Plan` de SPUpdater lleva `max_sites` y un campo `features` (JSON) que la pasarela y el heartbeat consultan.

## Plugin gratuito y complemento Pro (en evaluación, 2026-12-02)
La idea es que el plugin gratuito tenga funciones limitadas y que el uso completo sea de pago. Por ejemplo, WooCommerce solo en la versión Pro.

### Licencia
- **La GPL permite cobrar.** Lo que no permite es impedir que quien lo compró lo comparta. Casi todos los plugins comerciales de WordPress son GPL y de pago (Elementor Pro, ACF Pro, YOOtheme Pro).
- **No conviene pasar a una licencia propietaria:**
  - La Fundación WordPress y la FSF consideran que el PHP de un plugin es una obra derivada y tiene que ser GPL.
  - Las versiones ya publicadas (hasta la 1.41.0, en el repo público `RasenFx/Spiral-MCP-Control`) siguen siendo GPL para siempre.
  - Si algún día se plantea, consultarlo con un abogado.
- **Unificar la licencia:** la cabecera dice `GPL-2.0-or-later`, pero `LICENSE` y GitHub dicen GPL v3.

### Formas de limitar el plugin gratuito
| Opción | Cómo funciona | Seguridad |
|---|---|---|
| 1. Bloqueo en el mismo plugin | Un solo plugin comprueba la licencia y desactiva módulos sin ella | Baja: el código va en el ZIP gratuito y la comprobación se quita fácil |
| **2. Complemento Pro aparte** | Los módulos de pago salen del gratuito y pasan a un plugin nuevo, "Spiral-MCP Pro", que solo se descarga con licencia desde SPUpdater | Media: el código Pro no está en la descarga gratuita. Es el modelo de Yoast Premium, Elementor Pro o ACF Pro |
| **3. Límite en la pasarela** | La pasarela solo ofrece las herramientas de tienda a los planes que las incluyen (campo `features`) | Alta, porque el control está en el servidor. Solo cubre a quien se conecta por el servicio, no la conexión directa |

**Recomendado: combinar la 2 y la 3.**

### Reparto propuesto
- **Gratis:** contenido, medios, menús, taxonomías, SEO por contenido, ajustes, cachés, plugins, YOOtheme, Gutenberg, Elementor, CPTUI, SCF, formularios de CF7, auditoría y snapshots.
- **Pro (complemento con licencia):** WooCommerce (productos, variaciones, atributos, cupones, ajustes, envíos, impuestos y pedidos) y Advanced Dynamic Pricing.
  - Candidatos a evaluar más adelante: Polylang, Redirection y ajustes generales de Yoast.
- **Planes del servicio:** el plan Pro incluye la licencia del complemento. Una sola suscripción da la pasarela, los servicios extra y el complemento.

### Encaje técnico
- **Archivos que se mueven:** `includes/woocommerce.php`, `woocommerce-store.php`, `woocommerce-orders.php` y `adp.php`.
  - Son los únicos que usan `spiral_mcp_wc_*()`, así que se separan sin tocar los demás módulos. Comprobado el 2026-12-02: 199 usos repartidos solo entre esos cuatro archivos.
- **Registro:** el complemento carga sus módulos en `plugins_loaded`, solo si Spiral está activo y es de una versión compatible. Registra sus herramientas con `spiral_mcp_register_ability()`, así que entran solas en los permisos (`spiral_mcp_shop` y `spiral_mcp_orders`), la auditoría, la purga de caché, los snapshots y el catálogo.
- **Escaparate en el gratuito:** el gratuito muestra en Ajustes > Spiral-MCP las herramientas Pro como "disponibles en Pro", con el mecanismo que ya existe para las no disponibles (`available => false` en `spiral_mcp_ability_catalog()`, como `'requires' => 'yootheme'`).
  - Necesita una lista estática de las herramientas Pro en el gratuito, o un requisito nuevo `'requires' => 'pro'`.
- **Actualizaciones:** el complemento es otro producto en SPUpdater (`spiral-mcp-pro`, de pago, sin `isFree`). La librería cliente añade la pantalla Ajustes → Licencia.
- **Datos:** las capacidades, los tipos de snapshot (`wc_product`, `wc_order`, `adp_rule`…) y las opciones conservan sus nombres, así que los snapshots antiguos se siguen pudiendo restaurar con el complemento.
  - Sin el complemento, `restore-snapshot` de esos tipos debe responder con un error claro ("necesita Spiral-MCP Pro").
- **Skill:** las recetas y la referencia de WooCommerce y ADP deben decir que necesitan Pro.
- **Pruebas:** `smoke.sh` y `security.sh` tienen que funcionar con y sin el complemento.

### Riesgos
- **Usuarios actuales con WooCommerce:** perderían esas herramientas al actualizar el gratuito.
  - Avisar con al menos una versión de antelación, mediante un aviso en wp-admin y el changelog.
  - Valorar una licencia Pro gratuita o con descuento para los sitios que ya usan Spiral con WooCommerce. El heartbeat o el registro de SPUpdater dicen cuáles son.
- **Dos plugins que mantener al día:** la versión mínima de Spiral que exige el complemento tiene que comprobarse al arrancar.
- **Directorios de las IAs:** el sitio de demostración para revisores necesita el complemento para enseñar la tienda.

### Pendiente de decidir
- Qué módulos pasan a Pro además de WooCommerce y ADP.
- Si el complemento se vende también suelto (solo plugin, sin pasarela) o solo dentro de los planes.
- Qué trato reciben los usuarios actuales con WooCommerce.
- Cuándo hacerlo: antes, junto con o después del renombrado a Spiral-MCP-WordPress 2.0, que también es un cambio grande para los usuarios actuales.

## Fases
1. **Prueba de concepto (solo local)**: una ruta de pasarela sin OAuth (token fijo) que reenvía al `wordpress-dev.test`. Se conecta Claude Code como servidor MCP HTTP para validar el proxy y las sesiones.
2. **SPUpdater**: modelo `Site`, `max_sites` en el plan, portal Mis sitios y API de vinculación, con tests Pest.
3. **Plugin**: `includes/service.php` y la pestaña de vinculación, con prueba de vinculación contra el SPUpdater local.
4. **OAuth**: Passport, DCR, metadatos y consentimiento. Se prueba con Claude Code y, ya desplegado en un entorno de pruebas, con un conector personalizado de claude.ai.
5. **Cobro**: plan por sitio en WooCommerce → webhook → suscripción → cupo de sitios. Suspensión al cancelar.
6. **Beta cerrada**: revisión de seguridad, textos legales y documentación para el cliente.
7. **Publicación en directorios** (ver la sección siguiente).
8. **Valor añadido, en orden de menor a mayor riesgo**:
   1. Análisis SEO: solo lectura, rastreo público.
   2. Seguridad: primero la monitorización externa y después los datos del heartbeat.
   3. Imágenes: escribe archivos. Primero las subidas nuevas y después la biblioteca existente.

   Cada uno se puede lanzar por separado, y alguno podría salir antes que los directorios.

## Publicación en los directorios de las IAs
Cada directorio tiene su propio envío. El registro oficial de MCP no te pone en Claude ni en ChatGPT: son listados separados.

| Directorio | Dónde se envía | Qué piden |
|---|---|---|
| **Claude (Connectors Directory)** | claude.ai/directory/manage, con un plan de pago de Claude | Servidor remoto con OAuth. Cada herramienta con `title` y `readOnlyHint` o `destructiveHint`. Probado antes como conector personalizado y con MCP Inspector. Cumplir la Software Directory Policy. Por defecto se lista como "Community". |
| **ChatGPT** (las apps se publican ahora como *plugins*) | Portal de envío de plugins de OpenAI | URL de MCP real y en marcha para la revisión. Identidad de editor verificada. Metadatos del directorio y países. Una sola versión publicada y una en revisión a la vez. |
| **Registro oficial de MCP** (registry.modelcontextprotocol.io) | CLI `mcp-publisher` con un `server.json` que declara `remotes` (streamable-http, `https://mcp.rasenfx.com/mcp`) | Namespace `com.rasenfx/…` verificado con un registro TXT de DNS en rasenfx.com. Alimenta a clientes como VS Code o GitHub, no a Claude. |
| Directorios comunitarios (Smithery, Glama, PulseMCP, mcp.so, Cursor…) | Formulario o PR de cada uno | Opcionales, para dar visibilidad. Revisar sus condiciones en el momento. |

**Preparación común:**
- **Cuenta y sitio de demostración para revisores**: un WordPress público de pruebas con YOOtheme y WooCommerce y una cuenta del portal con una suscripción gratuita. Los revisores tienen que poder completar el OAuth y llamar herramientas. No puede ser un sitio de cliente ni NK.
- **Anotaciones**: comprobar que MCP Adapter traduce `spiral_mcp_meta( readonly, destructive, idempotent )` a `readOnlyHint`, `destructiveHint` e `idempotentHint`, y que cada herramienta lleva `title`. Si falta algo, la pasarela puede completarlo en `tools/list` desde el catálogo de Spiral.
- **Herramientas de terceros** (`elementor/*`, `scf/*`, `adp/*`): revisar sus anotaciones, porque el directorio de Claude las exige en todas.
- **Textos públicos**: URL de la política de privacidad, términos, contacto de soporte, logo, descripción corta y larga, ejemplos de uso y la documentación del cliente.
- **Mantenimiento**: cada cambio importante de herramientas puede requerir actualizar el listado o pasar otra revisión, sobre todo en ChatGPT.

## Pendiente de decidir (no bloquea la fase 1)
- El dominio de la pasarela (`mcp.rasenfx.com` u otro) y los precios por plan.
- Si conviene hacer antes el renombrado a Spiral-MCP-WordPress (`docs/spiral-mcp-wordpress-2.0.md`) para lanzar el servicio ya con el nombre nuevo.
- El modelo gratuito y Pro (ver "Plugin gratuito y complemento Pro").

## Archivos clave
- Spiral: `includes/setup.php` (comprobaciones y patrón de pantalla), `includes/admin.php` (pestañas), `includes/permissions.php` (rol del agente) y `includes/updates.php` (llamadas a SPUpdater).
- SPUpdater:
  - `app/Models/{Plan,Subscription,User}.php`.
  - Los webhooks de WooCommerce (`ProcessWebhookCall`).
  - El portal Livewire.
  - `ARCHITECTURE.md`, que habrá que ampliar con los sitios y la pasarela.
- MCP Adapter: `DefaultServerFactory.php` y `HttpTransport.php` (ruta `mcp/mcp-adapter-default-server`).

## Verificación
- Fase 1: `tools/list` a través de la pasarela devuelve las mismas herramientas que la conexión directa, y `tools/call` de `spiral-mcp/list-content` funciona y queda en `spiral_mcp_log` con el usuario del servicio.
- Fase 2: tests Pest de vinculación (código caducado, reutilizado o de otro usuario) y del cupo de sitios.
- Fase 3: vincular y desvincular en local revoca de verdad la Application Password. `smoke.sh` sigue pasando.
- Fase 4: flujo OAuth completo desde Claude Code: registro dinámico, consentimiento, token y llamada.
- Fase 5: cancelar la suscripción hace que la pasarela responda con el aviso de renovar.
- **Imágenes**: subir JPG y PNG grandes en `wordpress-dev.test` y comprobar el WebP, el ancho máximo, las miniaturas y que, con el servicio apagado, la subida sigue funcionando. En la versión masiva, que las páginas de YOOtheme y Elementor sigan mostrando las imágenes y que el snapshot lo deshaga.
- **SEO**: auditar `wordpress-dev.test` (con el servicio local) y comprobar que los problemas detectados coinciden con los reales, por ejemplo una imagen sin `alt` preparada a propósito.
- **Seguridad**: simular un plugin con una versión vulnerable conocida, un archivo del núcleo modificado y un administrador nuevo, y comprobar que llegan las alertas.
- Todo en local o en un entorno de pruebas, nunca contra producción (NK/nkcore.com).
