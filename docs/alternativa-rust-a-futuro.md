# Alternativa Rust a futuro: la pasarela `/mcp` en Laravel Rust

> **Estado: aparcado (2026-12-06).** Es una alternativa para tener en cuenta, no un plan aprobado. No implementar sin pedirlo. Complementa a [servicio-de-pago.md](servicio-de-pago.md). Los datos de Laravel Rust son de su primera beta (0.1); hay que volver a comprobarlos al retomarlo.

## Contexto
Laravel publicó Laravel Rust en beta el 2026-12-01 (crate `laravel-rust` 0.1, MIT, Rust 1.99 o superior, sobre Axum y Tokio). Pasar todo SPUpdater sería reescribir el panel de Filament, el portal de Livewire, Passport y los tests, así que se descartó. Se evalúa sacar **solo la pasarela `/mcp`** a un servicio en Rust y dejar en PHP todo lo demás: emisión de tokens OAuth, consentimiento, portal, `/admin`, licencias.

Motivo: en PHP cada llamada a `/mcp` ocupa un proceso entero mientras espera al WordPress remoto (hasta 120 s). Un runtime asíncrono mantiene miles de esperas con poca memoria. Hoy no hay ningún sitio en producción, así que el beneficio es futuro.

## Qué se encontró

### La pasarela actual es pequeña y está bien aislada
`app/Http/Controllers/Gateway/McpGatewayController.php` más `app/Gateway/{McpProxy,EndpointPolicy,Upstream}.php`. Por petición:
1. Valida el JWT (RS256, `storage/oauth-public.key`, `exp`/`nbf`) y que `oauth_access_tokens` tenga `id = jti` sin revocar; cliente sin revocar en `oauth_clients`.
2. Exige el scope `mcp` y al menos un `site:<uuid>` o `sites:all` (desde el 2026-12-08 el token es multi-sitio; ver la nota al final de esta lista).
3. Busca el sitio y comprueba el acceso del usuario (`account_members`, `account_member_site`).
4. Exige `sites.status = 'active'`.
5. Límite por sitio (120/min) y por cuenta (600/min).
6. Vuelve a comprobar que la URL es pública (`EndpointPolicy`, caché de 5 min).
7. Reenvía con Basic auth (usuario + contraseña de aplicación), `X-Spiral-Actor` y tres cabeceras; sin redirecciones; 10 s de conexión, 120 s en total.
8. Anota la fila en `gateway_requests`.

Nota (2026-12-08): la pasarela dejó de ser un proxy puro. Ahora responde ella misma a `initialize`, reescribe `tools/list` (añade el argumento `site` y la herramienta `spiral-list-sites`), elige el sitio de cada `tools/call` por ese argumento y mantiene una sesión MCP por sitio en la caché (`app/Gateway/{McpRouter,UpstreamSessions,SiteResolver}.php`). Los pasos 3 a 7 se aplican al sitio de cada llamada. Un servicio en Rust tendría que reproducir también eso; detalle en la sección 12 de `spupdater/ARCHITECTURE.md`.

No consulta suscripciones ni planes: el cobro solo llega a través de `sites.status`. Hoy no hay streaming ni SSE (GET responde 405).

Lo que el servicio Rust necesita: lectura de 6 tablas, escritura en `gateway_requests`, la clave pública de OAuth y `APP_KEY` (la contraseña del sitio usa el cast `encrypted`).

### Laravel Rust cubre casi todo, con tres incógnitas
Confirmado en su documentación: cliente HTTP con streaming (reqwest), MySQL, caché y límite de peticiones (memoria, base de datos o Redis), `laravel::crypt` con `APP_KEY` y AES-256-CBC, tests con aplicación en memoria, despliegue como un solo binario bajo systemd.

Sin confirmar:
- **JWT RS256**: la documentación de autenticación no lo menciona. Habría que escribir un guard propio con el crate `jsonwebtoken`.
- **Compatibilidad de `laravel::crypt` con el `Crypt` de PHP**: no lo dicen. Si no es compatible, el formato de PHP es conocido (base64 de JSON `iv`/`value`/`mac`, HMAC-SHA256) y se descifra a mano en unas 50 líneas.
- **Base de datos compartida fuera de Laravel Cloud**: solo lo afirman dentro de su nube. Técnicamente es un MySQL normal.

Riesgos: las versiones 0.x pueden romper la API (dicen que será estable en "seis a ocho semanas"); el benchmark de 18× es del fabricante, sobre una lectura trivial y sin decir cómo configuraron PHP.

## Recomendación
No migrar todavía. Hacer primero una **prueba corta (fase 0)** que despeje las tres incógnitas y mida la pasarela actual. Construir el servicio solo si esa medición o la carga real lo justifican, y preferiblemente con Laravel Rust ya en 1.0.

## Fases

### Fase 0. Prueba y medición (2 a 3 días)
- Instalar Rust 1.99 y crear el proyecto en `spupdater/gateway-rs/` (carpeta nueva dentro del mismo repositorio, para versionar el contrato junto a la parte PHP).
- Una sola ruta `POST /mcp` que haga: validar un JWT real emitido por el Passport local, leer el sitio de la base de datos local, descifrar `credential`, y reenviar a `wordpress-dev.test`.
- Medir con k6 la pasarela PHP actual y la prueba en Rust contra el mismo WordPress local: peticiones simultáneas sostenidas, memoria y latencia añadida. Medir también PHP con Octane y FrankenPHP, que es la alternativa barata.
- Resultado: una tabla con las tres medidas y un sí o no razonado.

### Fase 1. Servicio completo (1 a 2 semanas, solo si la fase 0 sale bien)
- Reimplementar los 8 pasos de arriba con las mismas respuestas de error (401 con `WWW-Authenticate` y `resource_metadata`, JSON-RPC `-32000` con 403, 429 y 502).
- `EndpointPolicy` mejorada: conectar a la IP que se validó, lo que cierra el hueco de DNS rebinding que hoy queda anotado como pendiente.
- Límite de peticiones propio del servicio Rust (PHP deja de atender `/mcp`, así que no hay que compartir contadores).
- Pasar a Rust los 16 tests de `tests/Feature/Gateway/McpGatewayTest.php` y `EndpointPolicyTest.php`, que son el contrato.
- Un script de extremo a extremo que ejecute el mismo guion contra PHP y contra Rust y compare respuestas.

### Fase 2. Puesta en producción
- El servidor web (nginx o Caddy) envía `/mcp` al binario en `127.0.0.1:8100` y el resto a PHP. `/oauth/*` y `/.well-known/*` siguen en PHP.
- Volver atrás es cambiar esa regla: el controlador PHP se conserva hasta que Rust lleve un tiempo estable.
- Servicio de systemd, las mismas variables `GATEWAY_*`, `APP_KEY` y la clave pública de OAuth.

### Fase 3. Lo que Rust permite después
- Respuestas en streaming y SSE (GET `/mcp`), que en PHP saldrían caras.

## Qué no cambia
Emisión y revocación de tokens (`TokenRevoker`), consentimiento, portal, Actividad (lee `gateway_requests`), `/admin` y el plugin de WordPress.

## Verificación
- Fase 0: el token obtenido con el flujo OAuth local funciona contra la ruta en Rust; un token revocado desde "Aplicaciones conectadas" deja de funcionar en la siguiente petición; la contraseña descifrada autentica en `wordpress-dev.test`.
- Fase 1: tests de Rust en verde; el script comparativo da las mismas respuestas en PHP y en Rust; los 340 tests de SPUpdater siguen pasando.
- Todo en local. Nunca contra producción.

## Pendiente de saber
- Si el servidor de `app.spiralengine.app` permite un proceso permanente (systemd o contenedor). En alojamiento compartido no se puede y habría que mover la pasarela a un VPS.
- Si conviene esperar a Laravel Rust 1.0 antes de la fase 1.

## Fuentes (consultadas el 2026-12-06)
- [Introducing Laravel for Rust](https://laravel.com/blog/introducing-laravel-for-rust)
- [Laravel Rust and Laravel Cloud for every framework](https://laravel.com/blog/laravel-rust-and-laravel-cloud-for-every-framework)
- [Benchmark de Laravel Rust](https://laravel.com/blog/laravel-rust-benchmark)
- [Laravel Rust (Laravel News)](https://laravel-news.com/laravel-rust)
- [The complete guide to Laravel Rust (Flavio Copes)](https://flaviocopes.com/laravel-rust/)
- [Repositorio laravel/rust](https://github.com/laravel/rust)
