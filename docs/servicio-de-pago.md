# Servicio de pago: pasarela MCP alojada para Spiral

**Estado:** planificado (2026-12-01) y ampliado el 2026-12-06 con cuentas para individuales y agencias, varios sitios por cuenta, miembros de equipo y marca blanca. Aprobado. Todavía no se ha implementado nada.

## Contexto
Hoy cada WordPress es su propio servidor MCP. El cliente instala Spiral y MCP Adapter, crea un usuario con el rol del agente, genera una Application Password y configura su IA con `https://su-sitio/wp-json/mcp/mcp-adapter-default-server`. Son demasiados pasos técnicos, y con claude.ai web o móvil no es sencillo.

La idea es ofrecer un **servicio de pago por suscripción**, para personas individuales y para agencias, con un plan base que incluye N sitios y un precio por cada sitio extra:
1. El cliente se registra en el portal de RasenFx y paga.
2. Instala Spiral en su WordPress y pulsa **Conectar con RasenFx**.
3. En su IA (Claude, ChatGPT, Cursor…) añade una sola URL, `https://app.spiralengine.app/mcp`, o elige el conector en el directorio de su IA. Entra con su cuenta mediante OAuth y elige los sitios (uno, varios o todos).

El plugin sigue siendo gratuito (GPL) y se puede seguir usando con conexión directa. Lo que se cobra es la comodidad, la conexión desde cualquier IA y la gestión de varios sitios.

Decisiones tomadas: pasarela alojada y ampliar SPUpdater (en producción en `app.spiralengine.app` desde el 2026-12-07; desde la 1.42.0 el plugin busca ahí también sus actualizaciones). Desde el 2026-12-06: la cuenta (no el usuario) es la dueña de los sitios y de la suscripción, se cobra un plan base más sitios extra, las agencias tienen miembros de equipo y marca blanca, y el primer lanzamiento es solo la pasarela.

## Arquitectura
```
IA del cliente ──(MCP Streamable HTTP + OAuth 2.1)──► Pasarela (SPUpdater, app.spiralengine.app)
                                                         │ comprueba token, suscripción y cupo
                                                         ▼
                              WordPress del cliente: /wp-json/mcp/mcp-adapter-default-server
                              (usuario agente + Application Password creada al vincular)
```
La pasarela es un **proxy de MCP a MCP**. No reimplementa ninguna herramienta: reenvía `initialize`, `tools/list` y `tools/call` al MCP Adapter del sitio. Así cada sitio ofrece sus propias abilities (YOOtheme, Elementor, WooCommerce…) y los permisos, la auditoría y los snapshots siguen funcionando igual que ahora.

## Cuentas, agencias y varios sitios (2026-12-06)
Esta sección manda sobre lo que digan los componentes de más abajo cuando hablen de "usuario" como dueño de los sitios o de `max_sites`.

### 1. La cuenta pasa a ser el dueño (no el usuario)
Los miembros de equipo obligan a separar "quién paga y posee los sitios" de "quién inicia sesión".

- **`Account`** (nuevo): `name`, `type` (`individual` | `agency`), `owner_id`, `branding` (JSON, ver "Marca blanca").
- **`AccountMember`** (nuevo): `account_id`, `user_id`, `role` (`owner`, `admin`, `member`), `all_sites` (bool).
- **`account_member_site`** (pivote): sitios permitidos a un miembro cuando `all_sites` es false.
- **`AccountInvitation`**: correo, rol, token de un solo uso, caducidad de 7 días.
- **`Subscription`** gana `account_id`. `user_id` se conserva para las licencias de plugins que ya existen.
- **`Site`** (el del plan anterior) cuelga de `account_id` en lugar de `user_id`.

Un cliente individual es una cuenta con un solo miembro, creada sola al registrarse. Así hay un único camino de código para individuales y agencias, y un individual puede pasar a agencia cambiando de plan.

Permisos por rol:
| Rol | Sitios | Miembros | Facturación y marca |
|---|---|---|---|
| owner | todos | sí | sí |
| admin | todos | sí | no |
| member | los asignados; conectar su IA y ver el estado | no | no |

### 2. Cupo de sitios: base + extras
- **`Plan`** gana `included_sites`, `max_extra_sites` (null = sin tope), `max_members`, `extra_site_provider_ref` (el producto "sitio extra" de WooCommerce) y `features` (JSON).
- **`Subscription`** gana `extra_sites` (entero).
- **Cupo** = `plan.included_sites + subscription.extra_sites`. Un método `Account::siteQuota()` y otro `Account::canAddSite()` son la única fuente; los usan el portal, la API de vinculación y la pasarela.
- **Cobro en WooCommerce Subscriptions**: la suscripción lleva dos líneas, el plan base y "sitio extra × N". `ProcessWebhookCall` lee la cantidad de la segunda línea y actualiza `extra_sites` en `subscription.updated`.
- **Añadir un sitio extra**: el portal lleva a la tienda para cambiar la cantidad; el cupo sube cuando llega el webhook. No se añaden sitios "a crédito".
- **Bajar el cupo** con sitios de más: no se borra nada. Los sitios sobrantes (los vinculados más tarde) pasan a `suspended` y el dueño elige en el portal cuáles quedan activos.
- **Por comprobar antes de la fase 5**: que el webhook de WooCommerce Subscriptions envía las líneas con su cantidad al cambiarla a mitad de periodo, cómo prorratea, y que la pasarela (PagoPlux) cobra el importe nuevo. Ver "Medios de pago".

### 3. Planes (precios pendientes)
| Plan | Sitios incluidos | Sitios extra | Miembros | Marca blanca |
|---|---|---|---|---|
| Individual | 1 | hasta 2 | 1 | no |
| Profesional | 3 | sí | 1 | no |
| Agencia | 10 | sí, más baratos | hasta 10 | sí |

Las cifras son una propuesta de partida. Cuando lleguen los servicios de valor añadido se reparten con `features`, sin cambiar la estructura.

### 4. OAuth y pasarela con miembros
- El token OAuth se emite para **usuario + sitios elegidos** (uno, varios o «todos mis sitios»; cambiado el 2026-12-08, antes era un sitio por token). La pantalla de consentimiento lista solo los sitios activos que ese miembro puede usar, de todas las cuentas a las que pertenece.
- La pasarela comprueba en cada petición, además de lo ya previsto, que el usuario **sigue siendo miembro** y conserva acceso a ese sitio.
- Quitar a un miembro o retirarle un sitio **revoca sus tokens** que nombran ese sitio de inmediato. Un token de «todos mis sitios» no se revoca: deja de alcanzar ese sitio en la siguiente petición.
- El registro de metadatos de la pasarela guarda `user_id`, para que la agencia vea quién usó qué sitio (pantalla "Actividad" del portal). En el WordPress todas las llamadas siguen saliendo como `spiral-servicio`; la pasarela añade una cabecera `X-Spiral-Actor` con el nombre del miembro y el plugin la anota en `spiral_mcp_log`.
- Límite de peticiones por sitio y, además, por cuenta.

### 5. Marca blanca (plan Agencia)
- `Account.branding`: nombre comercial, logo, color, nombre del remitente y correo de respuesta.
- **En la v1 se aplica a** los correos de invitación y avisos a los miembros, y a la cabecera del portal cuando un miembro entra en la cuenta de la agencia.
- **Más adelante**, con los servicios de valor añadido: informes de SEO y seguridad en PDF y correos con la marca de la agencia.
- **Límite que hay que decir al vender**: el conector en los directorios de Claude y ChatGPT se llama siempre igual (RasenFx o Spiral), y la URL es `app.spiralengine.app`. Un dominio propio por agencia no entra en este plan.

### 6. Portal
- **Mis sitios**: cupo usado ("4 de 10"), añadir (código de vinculación), suspender, desvincular, elegir activos si hay exceso.
- **Equipo** (solo si el plan tiene más de un miembro): invitar, cambiar rol, asignar sitios, quitar.
- **Facturación**: plan, sitios extra, enlace a la tienda.
- **Marca** (plan Agencia) y **Actividad**.
- Selector de cuenta en la cabecera para quien pertenece a varias.
- En `/admin`, recursos de Filament para `Account`, `Site` y miembros.

## Medios de pago (2026-12-06)
El servicio se lanza en **Ecuador cobrando con PagoPlux**. Más adelante se añadirán otros medios de pago para otros países.

### Dónde se cobra
- **En la tienda WooCommerce** con WooCommerce Subscriptions, como ya estaba previsto. PagoPlux entra como una pasarela más de la tienda, con su plugin.
- **SPUpdater no cobra ni conoce la pasarela.** Sigue recibiendo los webhooks de WooCommerce (`provider = woo`). Por eso añadir un medio de pago no toca SPUpdater ni el plugin Spiral.
- **Un país nuevo = una pasarela nueva activada en la tienda** (Stripe, PayPal, Mercado Pago…). La tienda muestra a cada cliente las pasarelas de su país de facturación, con el filtro `woocommerce_available_payment_gateways`.
- **Moneda: dólares (USD) para todos.** Ecuador usa el dólar, así que hay un solo precio y no hace falta multimoneda. Precios locales por país, solo si algún día compensa.
- Un checkout propio en el portal (SPUpdater hablando con las pasarelas por API) quedó descartado para el lanzamiento.

### Qué guarda SPUpdater
Solo datos informativos, que llegan en el payload de WooCommerce:
- `Subscription.payment_method` (por ejemplo `pagoplux`) y `Subscription.currency`.
- `Subscription.renewal_mode`: `auto` o `manual`.
- `Account.country`.

El portal los muestra en Facturación y sirven para las estadísticas por país y por medio de pago.

### Renovación automática o manual
No está confirmado que el plugin de PagoPlux renueve solo las suscripciones de WooCommerce Subscriptions. PagoPlux anuncia cargos recurrentes y tokenización, pero no hay documentación pública que lo detalle.

- **Si renueva solo**: flujo normal, sin cambios.
- **Si no (plan B)**: renovación manual de WooCommerce Subscriptions. En cada periodo la tienda crea el pedido de renovación y envía al cliente un enlace de pago; la suscripción queda en espera hasta que paga.
  - SPUpdater necesita un **periodo de gracia**: los sitios siguen activos unos días después de `renews_at` (7 de partida) antes de suspenderse, con avisos por correo y en el portal.
  - Hace falta un evento nuevo en los webhooks, `SubscriptionOnHold`, junto a los tres que ya existen (`PurchaseCompleted`, `SubscriptionRenewed`, `SubscriptionCancelled`), en `app/Webhooks/` y `ProcessWebhookCall`.
  - Conviene ofrecer **pago anual** con descuento: una renovación manual al año molesta mucho menos que doce.
- El periodo de gracia se implementa en cualquier caso: también cubre una tarjeta rechazada con renovación automática.

### Comprobar con PagoPlux antes de la fase 5
1. Si su plugin es compatible con WooCommerce Subscriptions y cobra las renovaciones sin intervención del cliente.
2. Si admite cambiar el importe entre renovaciones (los sitios extra cambian la cuota).
3. Qué tarjetas acepta. Un blog de terceros dice que no procesa Diners ni Discover; hay que confirmarlo, porque Diners pesa en Ecuador.
4. Si acepta tarjetas emitidas fuera de Ecuador, y con qué comisión.
5. Si hay entorno de pruebas (sandbox) y si los reembolsos se pueden hacer desde WooCommerce.
6. Comisiones y plazo de liquidación.

### Facturación e impuestos
- Las ventas en Ecuador necesitan **factura electrónica del SRI** con su IVA. Hay que elegir cómo se emite desde los pedidos de WooCommerce (un plugin de facturación electrónica o el sistema contable).
- Las ventas a clientes de otros países pueden tributar distinto. **Consultarlo con el contador** antes de abrir cada país.

## Componentes

### 1. SPUpdater: cuentas, sitios y cobro
Ya existen `User`, `Plan`, `Subscription`, `License`, `Activation`, el portal (Fortify y Livewire) y los webhooks de WooCommerce.
- **Modelo nuevo `Site`** con estos campos:
  - `account_id` y `subscription_id`.
  - `url`, `name` y `status` (`pending`, `active`, `suspended`, `revoked`).
  - `mcp_endpoint`.
  - `credential`, cifrada con el cast `encrypted` de Laravel.
  - `plugin_version`, `last_seen_at` y `paired_at`.
- **Plan**: `included_sites` más los `extra_sites` de la suscripción (ver "Cupo de sitios"). Un sitio solo está activo si su suscripción está activa y queda cupo. Los webhooks que ya existen (`subscription.cancelled`…) suspenden los sitios automáticamente.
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
- **Pantalla de consentimiento** en el portal: "Claude quiere acceder a:", con la lista de los sitios activos del usuario para marcar uno o varios, o «todos mis sitios» (incluye los futuros). El token lleva los sitios marcados.

### 3. Pasarela MCP (en el propio Laravel, primera versión)
- **Ruta**: `POST /s/{site}` con transporte Streamable HTTP y respuestas JSON sin SSE. Funciona con PHP-FPM y no exige servidores persistentes.
- **Una sola URL para todos** (`https://app.spiralengine.app/mcp`). Es obligatoria para aparecer en los directorios, porque un listado tiene una URL fija. Los sitios se eligen en la pantalla de consentimiento de OAuth y un solo conector los cubre todos (decidido el 2026-12-08; antes el token quedaba ligado a un sitio y había que añadir el conector una vez por sitio). Cada herramienta lleva un parámetro `site` y la pasarela ofrece `spiral-list-sites`; no hay «sitio activo» que recordar, así que no hay llamadas al sitio equivocado. Con un solo sitio, `site` es opcional. La ruta `/s/{site}` no se ha hecho.
- **En cada petición**:
  1. Validar el token y que el sitio pertenezca al usuario.
  2. Comprobar que el sitio está `active` y que la suscripción está vigente.
  3. Aplicar un límite de peticiones por sitio.
  4. Reenviar la petición con `Authorization: Basic` (usuario agente y Application Password).
  5. Sesiones: la pasarela no da sesión al cliente y mantiene una sesión MCP por sitio, compartida y guardada en la caché (sin Redis).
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

### Planes
Ver "Planes (precios pendientes)" en la sección de cuentas. Los servicios de valor añadido se repartirán entre esos planes con el campo `features` (JSON) de `Plan`, que la pasarela y el heartbeat consultan.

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
1. **Prueba de concepto local** ✅ (2026-12-06): proxy con token fijo hacia `wordpress-dev.test`, en SPUpdater (`app/Gateway/McpProxy.php`, ruta `/gateway/poc`). `tools/list` devuelve lo mismo que la conexión directa y `tools/call` funciona. Falta probarlo con un cliente MCP real (Claude Code).
2. **Cuentas y sitios en SPUpdater** ✅ (2026-12-06): `Account`, `AccountMember`, `Site`, cupo, migración que crea una cuenta individual por cada usuario existente, portal Mis sitios y API de vinculación. Detalle en la sección 12 de `spupdater/ARCHITECTURE.md`. Cambios respecto a lo planeado: el sitio no tiene estado `pending` ni `revoked` (el código de vinculación vive en su propia tabla y desvincular borra el sitio), no lleva `subscription_id` (el cupo es de la cuenta), y al vincular la pasarela comprueba de verdad que el sitio responde. Falta probar la vinculación de extremo a extremo, que llega con el plugin en la fase 3.
3. **Plugin** ✅ (2026-12-06, Spiral 1.42.0 sin publicar): `includes/service.php` y la pestaña de vinculación; `X-Spiral-Actor` anotado en el log. Probado de extremo a extremo en local contra el SPUpdater local: código falso rechazado, vinculación, latido, una escritura por la pasarela con su actor en `spiral_mcp_log`, y desvincular revoca la contraseña. Falta el botón "Conectar con RasenFx" que va al portal y vuelve con el código (hoy se pega a mano), y verlo en el navegador.
4. **OAuth** ✅ (2026-12-06): Passport 13 en SPUpdater, registro dinámico de clientes, metadatos de descubrimiento, consentimiento con los sitios activos del miembro y la ruta definitiva `/mcp`. El token lleva el scope `site:<uuid>` del sitio elegido y la pasarela lo comprueba todo en cada petición (membresía, sitio activo, límites, dirección del sitio). Registro de llamadas solo con metadatos. Probado en local de extremo a extremo con un cliente simulado por HTTP contra `wordpress-dev.test` (registro, inicio de sesión, consentimiento en navegador, token, `initialize`, `tools/list`, `tools/call`, renovación). Falta probarlo con un cliente MCP real (Claude Code o MCP Inspector). Detalle en la sección 12 de `spupdater/ARCHITECTURE.md`.
5. **Cobro**: planes con base + extras en WooCommerce con PagoPlux, webhook con cantidad, periodo de gracia, renovación manual si PagoPlux no renueva solo, factura electrónica y suspensión por exceso o impago. Antes de empezarla, las comprobaciones con PagoPlux.
6. **Equipo** ✅ (2026-12-06): invitaciones por correo con enlace de un solo uso, roles (propietario, administrador, miembro), sitios por miembro, plazas según `Plan.max_members`, revocación de tokens al quitar a alguien, retirarle un sitio o desvincular un sitio, selector de cuenta, y las pantallas Equipo, Actividad y Aplicaciones conectadas del portal. Revisado en navegador con datos de prueba. Falta la gestión de miembros desde `/admin` y el traspaso de propiedad. Detalle en la sección 12 de `spupdater/ARCHITECTURE.md`.
7. **Marca blanca** (v1: correos y portal).
8. **Beta cerrada**: revisión de seguridad, textos legales (términos, privacidad, DPA) y documentación.
9. **Lanzamiento y directorios** de las IAs.
10. **Valor añadido, de menor a mayor riesgo**: análisis SEO (solo lectura), seguridad (primero la externa, después el heartbeat) e imágenes (primero las subidas nuevas, después la biblioteca). Y el complemento Pro, si se aprueba.

Se puede lanzar para individuales al terminar la fase 5 y abrir el plan Agencia tras la 7.

## Publicación en los directorios de las IAs
Cada directorio tiene su propio envío. El registro oficial de MCP no te pone en Claude ni en ChatGPT: son listados separados.

| Directorio | Dónde se envía | Qué piden |
|---|---|---|
| **Claude (Connectors Directory)** | claude.ai/directory/manage, con un plan de pago de Claude | Servidor remoto con OAuth. Cada herramienta con `title` y `readOnlyHint` o `destructiveHint`. Probado antes como conector personalizado y con MCP Inspector. Cumplir la Software Directory Policy. Por defecto se lista como "Community". |
| **ChatGPT** (las apps se publican ahora como *plugins*) | Portal de envío de plugins de OpenAI | URL de MCP real y en marcha para la revisión. Identidad de editor verificada. Metadatos del directorio y países. Una sola versión publicada y una en revisión a la vez. |
| **Registro oficial de MCP** (registry.modelcontextprotocol.io) | CLI `mcp-publisher` con un `server.json` que declara `remotes` (streamable-http, `https://app.spiralengine.app/mcp`) | Namespace `app.spiralengine/…` verificado con un registro TXT de DNS en spiralengine.app. Alimenta a clientes como VS Code o GitHub, no a Claude. |
| Directorios comunitarios (Smithery, Glama, PulseMCP, mcp.so, Cursor…) | Formulario o PR de cada uno | Opcionales, para dar visibilidad. Revisar sus condiciones en el momento. |

**Preparación común:**
- **Cuenta y sitio de demostración para revisores**: un WordPress público de pruebas con YOOtheme y WooCommerce y una cuenta del portal con una suscripción gratuita. Los revisores tienen que poder completar el OAuth y llamar herramientas. No puede ser un sitio de cliente ni NK.
- **Anotaciones**: comprobar que MCP Adapter traduce `spiral_mcp_meta( readonly, destructive, idempotent )` a `readOnlyHint`, `destructiveHint` e `idempotentHint`, y que cada herramienta lleva `title`. Si falta algo, la pasarela puede completarlo en `tools/list` desde el catálogo de Spiral.
- **Herramientas de terceros** (`elementor/*`, `scf/*`, `adp/*`): revisar sus anotaciones, porque el directorio de Claude las exige en todas.
- **Textos públicos**: URL de la política de privacidad, términos, contacto de soporte, logo, descripción corta y larga, ejemplos de uso y la documentación del cliente.
- **Mantenimiento**: cada cambio importante de herramientas puede requerir actualizar el listado o pasar otra revisión, sobre todo en ChatGPT.

## Pendiente de decidir (no bloquea las fases 1 a 4)
- Precios del plan base y del sitio extra, y si hay pago anual.
- Cifras finales de sitios incluidos y miembros por plan.
- Las respuestas de PagoPlux (ver "Medios de pago"): de ellas depende si la renovación es automática o manual.
- Si se ofrece pago anual y con qué descuento.
- Cómo se emite la factura electrónica del SRI y el trato fiscal de las ventas al exterior.
- Qué pasarela se añade primero para fuera de Ecuador.
- Si hay prueba gratuita o un plan gratuito limitado.
- Si se hace antes el renombrado a Spiral-MCP-WordPress 2.0. (El dominio de la pasarela quedó decidido el 2026-12-07: `https://app.spiralengine.app/mcp`, sin subdominio `mcp.`. Esa URL queda fija en cuanto alguien conecta su IA o se publica en un directorio.)
- Cuándo se mudan las actualizaciones (ver "Mudanza de las actualizaciones").
- El modelo gratuito y Pro (ver "Plugin gratuito y complemento Pro").
- Si más adelante la pasarela `/mcp` se saca a un servicio en Laravel Rust. Alternativa aparcada, ver [alternativa-rust-a-futuro.md](alternativa-rust-a-futuro.md).

## Mudanza de las actualizaciones a app.spiralengine.app (en curso)
El objetivo es que todo viva en `app.spiralengine.app`. Desde la 1.42.0 (2026-12-08) el plugin busca sus actualizaciones ahí (`SPIRAL_MCP_UPDATE_SERVER` en `includes/updates.php`); hasta la 1.41.0 las buscaba en `https://plugins.rasenfx.com`.

- Los sitios ya instalados solo conocen el dominio viejo. Tiene que seguir respondiendo hasta que todos tengan una versión que apunte al nuevo.
- Orden: crear el producto en el dominio nuevo, publicar la 1.42.0 en los dos servidores y, a partir de la siguiente, solo en el nuevo. El viejo se mantiene con la 1.42.0 como última release hasta que no queden sitios con una versión anterior.
- `app.spiralengine.app` es una instalación nueva con base de datos propia (2026-12-07): no tiene el producto `spiral-mcp-control` ni sus releases. Falta crear allí el producto (slug `spiral-mcp-control`, gratuito) y subir la release 1.42.0: hasta entonces, un sitio con la 1.42.0 no encuentra actualizaciones. El plugin es gratuito, así que no hay licencias que migrar; el registro de dominios activos empieza de cero.
- nktools no entra: tiene su propia instancia en `plugins.nkcore.com`. Sí hay que cambiar el enlace público del skill y la documentación del repositorio raíz.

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
- **Cupo** (tests Pest): con 1 incluido + 2 extras se vinculan 3 sitios y el cuarto se rechaza; bajar a 1 extra suspende el último vinculado y no borra nada; elegir otro activo funciona.
- **Miembros** (Pest): un `member` solo ve sus sitios en el consentimiento; al quitarle un sitio, su token deja de alcanzarlo en la siguiente petición; una invitación caducada o reutilizada falla.
- **Gracia**: una suscripción en espera mantiene los sitios activos hasta que vence el periodo de gracia y después los suspende; al llegar el pago se reactivan solos.
- **Webhook**: un `subscription.updated` con cantidad 3 en la línea de sitio extra deja `extra_sites = 3`; cancelar suspende todos los sitios.
- **Extremo a extremo en local**: dos usuarios de una cuenta de agencia conectan Claude Code por la pasarela y cada uno maneja sus sitios desde un solo conector; `spiral_mcp_log` muestra el actor correcto y la pantalla Actividad, quién llamó a qué.
- **Imágenes**: subir JPG y PNG grandes en `wordpress-dev.test` y comprobar el WebP, el ancho máximo, las miniaturas y que, con el servicio apagado, la subida sigue funcionando. En la versión masiva, que las páginas de YOOtheme y Elementor sigan mostrando las imágenes y que el snapshot lo deshaga.
- **SEO**: auditar `wordpress-dev.test` (con el servicio local) y comprobar que los problemas detectados coinciden con los reales, por ejemplo una imagen sin `alt` preparada a propósito.
- **Seguridad**: simular un plugin con una versión vulnerable conocida, un archivo del núcleo modificado y un administrador nuevo, y comprobar que llegan las alertas.
- Todo en local o en un entorno de pruebas, nunca contra producción (NK/nkcore.com).
