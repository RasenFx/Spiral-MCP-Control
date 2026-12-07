<?php
/**
 * Servicio RasenFx (de pago): vincula este WordPress con la pasarela MCP
 * alojada, que es quien recibe a la IA del cliente y reenvía sus peticiones
 * a este sitio con un usuario propio y una contraseña de aplicación.
 *
 * El servicio nunca tiene más acceso que el rol del agente: lo que la IA
 * puede hacer se sigue decidiendo en Ajustes > Spiral-MCP > Permisos.
 *
 * @package Spiral_MCP_Control
 */

defined( 'ABSPATH' ) || exit;

/**
 * Servidor del servicio (portal y pasarela MCP). Va aparte del servidor de
 * actualizaciones (SPIRAL_MCP_UPDATE_SERVER): cada uno puede cambiar de dominio
 * por su cuenta.
 */
const SPIRAL_MCP_SERVICE_SERVER = 'https://app.spiralengine.app';

/** Usuario con el que la pasarela entra en el sitio. */
const SPIRAL_MCP_SERVICE_USER = 'spiral-servicio';

/** Nombre de su contraseña de aplicación (visible en el perfil del usuario). */
const SPIRAL_MCP_SERVICE_APP_NAME = 'Servicio RasenFx';

/** Cabecera con la que la pasarela dice qué persona de la cuenta hizo la petición. */
const SPIRAL_MCP_SERVICE_ACTOR_HEADER = 'HTTP_X_SPIRAL_ACTOR';

/* -------------------------------------------------------------------------
 * Estado
 * ---------------------------------------------------------------------- */

/** URL base del servicio. La constante y el filtro existen para probar contra un SPUpdater local. */
function spiral_mcp_service_url() {
	$url = defined( 'SPIRAL_MCP_SERVICE_URL' ) ? SPIRAL_MCP_SERVICE_URL : SPIRAL_MCP_SERVICE_SERVER;
	return untrailingslashit( (string) apply_filters( 'spiral_mcp_service_url', $url ) );
}

/**
 * Datos de la vinculación, o un array vacío si el sitio no está vinculado.
 * Claves: site_id, site_token, account, status, suspension, features,
 * user_id, app_password_uuid, paired_at, checked_at.
 */
function spiral_mcp_service_state() {
	$state = get_option( 'spiral_mcp_service', array() );
	return is_array( $state ) && ! empty( $state['site_id'] ) && ! empty( $state['site_token'] ) ? $state : array();
}

function spiral_mcp_service_paired() {
	return array() !== spiral_mcp_service_state();
}

/** Endpoint MCP de este sitio, el que la pasarela llamará. */
function spiral_mcp_service_endpoint() {
	return rest_url( 'mcp/mcp-adapter-default-server' );
}

/* -------------------------------------------------------------------------
 * Comprobaciones previas
 * ---------------------------------------------------------------------- */

/**
 * Requisitos para vincular. Cada uno: label, ok y help (cómo arreglarlo).
 * La llegada de la cabecera Authorization se comprueba al vincular, cuando
 * ya hay una contraseña con la que probar.
 */
function spiral_mcp_service_checks() {
	$https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );
	return array(
		'https'     => array(
			'label' => 'El sitio usa HTTPS',
			'ok'    => $https,
			'help'  => 'El servicio solo se conecta a sitios con HTTPS. Activa un certificado SSL y cambia la dirección del sitio a https:// en Ajustes > Generales.',
		),
		'app_pass'  => array(
			'label' => 'Las contraseñas de aplicación están disponibles',
			'ok'    => function_exists( 'wp_is_application_passwords_available' ) && wp_is_application_passwords_available(),
			'help'  => 'WordPress las desactiva sin HTTPS, y algunos plugins de seguridad también. Revisa los ajustes de tu plugin de seguridad.',
		),
		'adapter'   => array(
			'label' => 'MCP Adapter está activo',
			'ok'    => ! function_exists( 'spiral_mcp_adapter_status' ) || 'active' === spiral_mcp_adapter_status(),
			'help'  => 'Instala y activa el plugin MCP Adapter desde esta misma página.',
		),
	);
}

/* -------------------------------------------------------------------------
 * Usuario y contraseña del servicio
 * ---------------------------------------------------------------------- */

/**
 * Crea o reutiliza el usuario del servicio. Solo se acepta una cuenta que
 * tenga el rol del agente y ningún otro: si el nombre ya lo usa alguien con
 * más permisos, el servicio heredaría ese acceso.
 *
 * @return WP_User|WP_Error
 */
function spiral_mcp_service_user() {
	$user = get_user_by( 'login', SPIRAL_MCP_SERVICE_USER );
	if ( $user ) {
		if ( array( 'spiral_mcp_agent' ) !== array_values( (array) $user->roles ) ) {
			return new WP_Error( 'spiral_mcp_service_user_taken', sprintf( 'Ya existe un usuario "%s" con un rol distinto de Agente Spiral-MCP. Cámbiale el rol o bórralo y vuelve a intentarlo.', SPIRAL_MCP_SERVICE_USER ) );
		}
		return $user;
	}
	if ( ! get_role( 'spiral_mcp_agent' ) ) {
		spiral_mcp_install_caps();
	}
	$id = wp_insert_user( array(
		'user_login'   => SPIRAL_MCP_SERVICE_USER,
		'user_pass'    => wp_generate_password( 48, true, true ),
		'display_name' => 'Servicio RasenFx',
		'description'  => 'Usuario de la pasarela MCP del servicio RasenFx. Lo crea y lo gestiona Spiral-MCP: no le cambies el rol.',
		'role'         => 'spiral_mcp_agent',
	) );
	return is_wp_error( $id ) ? $id : get_user_by( 'id', $id );
}

/** Borra las contraseñas de aplicación del servicio de ese usuario. */
function spiral_mcp_service_revoke_passwords( $user_id ) {
	foreach ( (array) WP_Application_Passwords::get_user_application_passwords( $user_id ) as $item ) {
		if ( SPIRAL_MCP_SERVICE_APP_NAME === ( $item['name'] ?? '' ) ) {
			WP_Application_Passwords::delete_application_password( $user_id, $item['uuid'] );
		}
	}
}

/**
 * Llama al endpoint MCP de este mismo sitio con la contraseña nueva. Sirve
 * para distinguir el fallo más habitual (el servidor no pasa la cabecera
 * Authorization a PHP) antes de que lo intente la pasarela.
 *
 * @return true|WP_Error true también si el servidor no puede llamarse a sí mismo: decidirá la pasarela.
 */
function spiral_mcp_service_self_test( $login, $password ) {
	$response = wp_remote_post( spiral_mcp_service_endpoint(), array(
		'timeout'   => 20,
		'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
		'headers'   => array(
			'Authorization' => 'Basic ' . base64_encode( $login . ':' . $password ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json, text/event-stream',
		),
		'body'      => wp_json_encode( array(
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'initialize',
			'params'  => array(
				'protocolVersion' => '2025-06-18',
				'capabilities'    => new stdClass(),
				'clientInfo'      => array( 'name' => 'spiral-mcp-self-test', 'version' => SPIRAL_MCP_VERSION ),
			),
		) ),
	) );
	if ( is_wp_error( $response ) ) {
		return true;
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( 401 === $code || 403 === $code ) {
		return new WP_Error( 'spiral_mcp_service_auth_header', 'El sitio no acepta su propia contraseña de aplicación. Lo más habitual es que el servidor no pase la cabecera Authorization a PHP (ocurre con Apache y mod_fcgid o CGI). Añade esta línea al .htaccess, fuera del bloque de WordPress, y vuelve a intentarlo: SetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=$1. Si usas un plugin de seguridad, comprueba también que no bloquea las contraseñas de aplicación ni la API REST.' );
	}
	if ( 404 === $code ) {
		return new WP_Error( 'spiral_mcp_service_no_endpoint', 'El sitio no publica su servidor MCP. Comprueba que MCP Adapter está activo y que los enlaces permanentes funcionan (Ajustes > Enlaces permanentes > Guardar).' );
	}
	return true;
}

/* -------------------------------------------------------------------------
 * Llamadas al servicio
 * ---------------------------------------------------------------------- */

/** Mensaje para el administrador según el código de error del servicio. */
function spiral_mcp_service_error_message( $slug ) {
	$messages = array(
		'invalid_code'              => 'El código no es válido o ha caducado. Genera uno nuevo en el portal (Mis sitios > Añadir sitio): cada código sirve una sola vez durante 15 minutos.',
		'invalid_endpoint'          => 'El servicio no puede conectarse a este sitio: tiene que ser público y usar HTTPS.',
		'site_limit_reached'        => 'Tu plan no tiene sitios libres. Añade un sitio extra o suspende otro en el portal.',
		'site_already_paired'       => 'Este sitio ya está vinculado a otra cuenta del servicio. Desvincúlalo allí primero.',
		'site_unreachable'          => 'El servicio no ha podido llegar a este sitio. Comprueba que es accesible desde internet y que ningún cortafuegos bloquea las peticiones a /wp-json/.',
		'site_rejected_credentials' => 'El sitio rechazó al servicio. Suele ser un plugin de seguridad o un cortafuegos que bloquea las contraseñas de aplicación o la API REST para visitantes externos.',
		'site_not_mcp'              => 'El servicio llegó al sitio, pero no encontró su servidor MCP. Comprueba que MCP Adapter está activo y que nada redirige las peticiones a /wp-json/.',
		'invalid_site'              => 'El servicio ya no reconoce este sitio. Puede que se haya desvinculado desde el portal.',
		'too_many_requests'         => 'Demasiados intentos seguidos. Espera un minuto y vuelve a probar.',
	);
	return $messages[ $slug ] ?? 'El servicio respondió con un error (' . $slug . ').';
}

/**
 * POST a la API del servicio.
 *
 * @return array|WP_Error Los datos de la respuesta, o un error con mensaje para el administrador.
 */
function spiral_mcp_service_request( $path, array $body ) {
	$response = wp_remote_post( spiral_mcp_service_url() . '/api/v1/' . ltrim( $path, '/' ), array(
		// Al vincular, el servicio llama de vuelta a este sitio antes de responder.
		'timeout' => 45,
		'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
		'body'    => wp_json_encode( $body ),
	) );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'spiral_mcp_service_unreachable', 'No se ha podido contactar con el servicio RasenFx: ' . $response->get_error_message() );
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( is_array( $json ) && ! empty( $json['ok'] ) ) {
		return (array) ( $json['data'] ?? array() );
	}
	$slug = is_array( $json ) && isset( $json['error'] ) && is_string( $json['error'] ) ? $json['error'] : 'http_' . $code;
	return new WP_Error( 'spiral_mcp_service_' . $slug, spiral_mcp_service_error_message( $slug ), array( 'slug' => $slug ) );
}

/* -------------------------------------------------------------------------
 * Vincular, comprobar y desvincular
 * ---------------------------------------------------------------------- */

/**
 * Vincula el sitio con el código generado en el portal.
 *
 * @return array|WP_Error El estado guardado.
 */
function spiral_mcp_service_pair( $code ) {
	$code = trim( (string) $code );
	if ( '' === $code ) {
		return new WP_Error( 'spiral_mcp_service_no_code', 'Pega el código de vinculación que te da el portal.' );
	}
	foreach ( spiral_mcp_service_checks() as $check ) {
		if ( ! $check['ok'] ) {
			return new WP_Error( 'spiral_mcp_service_requirement', $check['label'] . ': no se cumple. ' . $check['help'] );
		}
	}
	$user = spiral_mcp_service_user();
	if ( is_wp_error( $user ) ) {
		return $user;
	}

	spiral_mcp_service_revoke_passwords( $user->ID );
	$created = WP_Application_Passwords::create_new_application_password( $user->ID, array( 'name' => SPIRAL_MCP_SERVICE_APP_NAME ) );
	if ( is_wp_error( $created ) ) {
		return $created;
	}
	list( $password, $item ) = $created;

	$test = spiral_mcp_service_self_test( $user->user_login, $password );
	$data = is_wp_error( $test ) ? $test : spiral_mcp_service_request( 'sites/pair', array(
		'code'                 => $code,
		'url'                  => home_url(),
		'name'                 => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		'mcp_endpoint'         => spiral_mcp_service_endpoint(),
		'username'             => $user->user_login,
		'application_password' => $password,
		'plugin_version'       => SPIRAL_MCP_VERSION,
		'wp_version'           => get_bloginfo( 'version' ),
	) );
	if ( is_wp_error( $data ) || empty( $data['site_id'] ) || empty( $data['site_token'] ) ) {
		// Sin vinculación la contraseña no sirve para nada: no se deja atrás.
		WP_Application_Passwords::delete_application_password( $user->ID, $item['uuid'] );
		return is_wp_error( $data ) ? $data : new WP_Error( 'spiral_mcp_service_bad_response', 'El servicio respondió algo inesperado. Vuelve a intentarlo.' );
	}

	// La contraseña no se guarda aquí: solo la tiene el servicio.
	$state = array(
		'site_id'           => (string) $data['site_id'],
		'site_token'        => (string) $data['site_token'],
		'account'           => (string) ( $data['account'] ?? '' ),
		'status'            => (string) ( $data['status'] ?? 'active' ),
		'suspension'        => isset( $data['suspension'] ) ? (string) $data['suspension'] : '',
		'features'          => array_values( array_filter( (array) ( $data['features'] ?? array() ), 'is_string' ) ),
		'user_id'           => (int) $user->ID,
		'app_password_uuid' => (string) $item['uuid'],
		'paired_at'         => time(),
		'checked_at'        => time(),
	);
	update_option( 'spiral_mcp_service', $state, false );
	return $state;
}

/**
 * Avisa al servicio de que el sitio sigue ahí y actualiza su estado. Si el
 * servicio ya no lo reconoce (se desvinculó desde el portal), limpia la
 * vinculación local.
 *
 * @return array|WP_Error El estado actualizado (vacío si se limpió).
 */
function spiral_mcp_service_heartbeat() {
	$state = spiral_mcp_service_state();
	if ( ! $state ) {
		return array();
	}
	$data = spiral_mcp_service_request( 'sites/heartbeat', array(
		'site_id'        => $state['site_id'],
		'site_token'     => $state['site_token'],
		'plugin_version' => SPIRAL_MCP_VERSION,
		'wp_version'     => get_bloginfo( 'version' ),
	) );
	if ( is_wp_error( $data ) ) {
		if ( 'invalid_site' === ( $data->get_error_data()['slug'] ?? '' ) ) {
			spiral_mcp_service_forget( $state );
			return array();
		}
		return $data;
	}
	$state['status']     = (string) ( $data['status'] ?? $state['status'] );
	$state['suspension'] = isset( $data['suspension'] ) ? (string) $data['suspension'] : '';
	$state['features']   = array_values( array_filter( (array) ( $data['features'] ?? array() ), 'is_string' ) );
	$state['checked_at'] = time();
	update_option( 'spiral_mcp_service', $state, false );
	return $state;
}

/** Borra la vinculación local: la contraseña de aplicación y los datos guardados. */
function spiral_mcp_service_forget( array $state ) {
	if ( ! empty( $state['user_id'] ) ) {
		spiral_mcp_service_revoke_passwords( (int) $state['user_id'] );
	}
	delete_option( 'spiral_mcp_service' );
}

/**
 * Desvincula el sitio. La contraseña se revoca siempre, aunque el servicio
 * no responda: lo que el cliente pide es cortar el acceso.
 *
 * @return true|WP_Error true si el servicio lo confirmó; un error (ya desvinculado aquí) si no se le pudo avisar.
 */
function spiral_mcp_service_unpair() {
	$state = spiral_mcp_service_state();
	if ( ! $state ) {
		return true;
	}
	spiral_mcp_service_forget( $state );
	$data = spiral_mcp_service_request( 'sites/unpair', array(
		'site_id'    => $state['site_id'],
		'site_token' => $state['site_token'],
	) );
	if ( is_wp_error( $data ) && 'invalid_site' !== ( $data->get_error_data()['slug'] ?? '' ) ) {
		return $data;
	}
	return true;
}

// El latido va con la tarea diaria que ya existe.
add_action( 'spiral_mcp_daily_cleanup', 'spiral_mcp_service_heartbeat' );

/* -------------------------------------------------------------------------
 * Quién usó el sitio a través del servicio
 * ---------------------------------------------------------------------- */

/**
 * Persona de la cuenta que hizo la petición, según la pasarela. Solo se
 * cree cuando la petición entra con el usuario del servicio: cualquier otro
 * cliente podría inventarse la cabecera.
 */
function spiral_mcp_service_actor() {
	$state = spiral_mcp_service_state();
	if ( ! $state || empty( $_SERVER[ SPIRAL_MCP_SERVICE_ACTOR_HEADER ] ) || get_current_user_id() !== (int) $state['user_id'] ) {
		return '';
	}
	return substr( sanitize_text_field( wp_unslash( $_SERVER[ SPIRAL_MCP_SERVICE_ACTOR_HEADER ] ) ), 0, 100 );
}

/* -------------------------------------------------------------------------
 * Ajustes > Spiral-MCP > Servicio RasenFx
 * ---------------------------------------------------------------------- */

/** Comprueba permiso y nonce de un formulario de la pestaña. */
function spiral_mcp_service_admin_guard( $action ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'No tienes permiso para cambiar esto.', 403 );
	}
	check_admin_referer( $action );
}

/** Vuelve a la pestaña con un aviso. */
function spiral_mcp_service_admin_back( $type, $message ) {
	spiral_mcp_admin_notice( $type, $message );
	wp_safe_redirect( spiral_mcp_admin_url( 'service' ) );
	exit;
}

add_action( 'admin_post_spiral_mcp_service_pair', function () {
	spiral_mcp_service_admin_guard( 'spiral_mcp_service_pair' );
	$code  = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
	$state = spiral_mcp_service_pair( $code );
	spiral_mcp_admin_log( 'service-pair', array( 'result' => is_wp_error( $state ) ? $state->get_error_code() : 'ok' ) );
	if ( is_wp_error( $state ) ) {
		spiral_mcp_service_admin_back( 'error', $state->get_error_message() );
	}
	spiral_mcp_service_admin_back( 'success', 'Sitio vinculado con el servicio RasenFx. Ya puedes conectarlo desde tu IA.' );
} );

add_action( 'admin_post_spiral_mcp_service_check', function () {
	spiral_mcp_service_admin_guard( 'spiral_mcp_service_check' );
	$state = spiral_mcp_service_heartbeat();
	if ( is_wp_error( $state ) ) {
		spiral_mcp_service_admin_back( 'error', $state->get_error_message() );
	}
	if ( ! $state ) {
		spiral_mcp_service_admin_back( 'warning', 'El servicio ya no reconoce este sitio (se desvinculó desde el portal). Se ha borrado la vinculación y revocado su contraseña.' );
	}
	spiral_mcp_service_admin_back( 'success', 'Estado actualizado.' );
} );

add_action( 'admin_post_spiral_mcp_service_unpair', function () {
	spiral_mcp_service_admin_guard( 'spiral_mcp_service_unpair' );
	$result = spiral_mcp_service_unpair();
	spiral_mcp_admin_log( 'service-unpair', array( 'result' => is_wp_error( $result ) ? $result->get_error_code() : 'ok' ) );
	if ( is_wp_error( $result ) ) {
		spiral_mcp_service_admin_back( 'warning', 'El sitio está desvinculado y su contraseña revocada, pero no se pudo avisar al servicio. Desvincúlalo también en el portal (Mis sitios). ' . $result->get_error_message() );
	}
	spiral_mcp_service_admin_back( 'success', 'Sitio desvinculado. Se ha revocado la contraseña del servicio.' );
} );

/** Botón con su formulario hacia admin-post. */
function spiral_mcp_service_admin_button( $action, $label, $class = 'button', $confirm = '' ) {
	printf(
		'<form method="post" action="%s" style="display:inline-block;margin-right:8px;"%s><input type="hidden" name="action" value="%s">%s<button type="submit" class="%s">%s</button></form>',
		esc_url( admin_url( 'admin-post.php' ) ),
		$confirm ? ' onsubmit="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ');"' : '', // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		esc_attr( $action ),
		wp_nonce_field( $action, '_wpnonce', true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		esc_attr( $class ),
		esc_html( $label )
	);
}

/** Pinta la pestaña. */
function spiral_mcp_service_admin_render() {
	$state = spiral_mcp_service_state();
	echo '<h2>Servicio RasenFx</h2>';

	if ( $state ) {
		$suspensions = array(
			'quota' => 'Tu plan no tiene cupo para este sitio. Añade un sitio extra o suspende otro en el portal.',
			'owner' => 'Lo suspendió tu cuenta desde el portal. Actívalo allí cuando quieras.',
			'admin' => 'Lo suspendió el servicio. Escríbenos para reactivarlo.',
		);
		$active      = 'active' === $state['status'];
		$user        = get_userdata( (int) $state['user_id'] );
		?>
		<p>Este sitio está vinculado con el servicio. Tu IA se conecta al servicio y este reenvía sus peticiones aquí con el usuario <code><?php echo esc_html( $user ? $user->user_login : SPIRAL_MCP_SERVICE_USER ); ?></code>, que tiene el rol <em>Agente Spiral-MCP</em>: lo que puede hacer lo decides en la pestaña <a href="<?php echo esc_url( spiral_mcp_admin_url( 'permissions' ) ); ?>">Permisos del agente</a>.</p>
		<table class="widefat striped" style="max-width:760px;">
			<tbody>
				<tr><th style="width:200px;">Estado</th><td>
					<strong style="color:<?php echo $active ? '#007017' : '#996800'; ?>;"><?php echo $active ? 'Activo' : 'Suspendido'; ?></strong>
					<?php if ( ! $active ) : ?>
						<br><?php echo esc_html( $suspensions[ $state['suspension'] ] ?? 'Revisa el portal para ver el motivo.' ); ?>
					<?php endif; ?>
				</td></tr>
				<tr><th>Cuenta</th><td><?php echo esc_html( $state['account'] ); ?></td></tr>
				<tr><th>Identificador del sitio</th><td><code><?php echo esc_html( $state['site_id'] ); ?></code></td></tr>
				<tr><th>Vinculado</th><td><?php echo esc_html( wp_date( 'j M Y, H:i', (int) $state['paired_at'] ) ); ?></td></tr>
				<tr><th>Última comprobación</th><td><?php echo esc_html( wp_date( 'j M Y, H:i', (int) $state['checked_at'] ) ); ?> (se repite sola una vez al día)</td></tr>
			</tbody>
		</table>
		<p style="margin-top:16px;">
			<?php
			spiral_mcp_service_admin_button( 'spiral_mcp_service_check', 'Comprobar estado' );
			spiral_mcp_service_admin_button( 'spiral_mcp_service_unpair', 'Desvincular', 'button button-link-delete', 'Se revocará la contraseña del servicio y tu IA dejará de poder usar este sitio a través de él. ¿Seguir?' );
			?>
		</p>
		<?php
		return;
	}

	$checks = spiral_mcp_service_checks();
	$ready  = ! in_array( false, wp_list_pluck( $checks, 'ok' ), true );
	?>
	<p>El servicio RasenFx (de pago) te deja conectar este sitio desde cualquier IA con una sola dirección, sin crear usuarios ni contraseñas a mano. El plugin sigue funcionando igual sin él, con la conexión directa.</p>
	<h3>Requisitos</h3>
	<ul style="margin-left:4px;">
		<?php foreach ( $checks as $check ) : ?>
			<li>
				<span class="dashicons dashicons-<?php echo $check['ok'] ? 'yes-alt' : 'warning'; ?>" style="color:<?php echo $check['ok'] ? '#007017' : '#b32d2e'; ?>;" aria-hidden="true"></span>
				<?php echo esc_html( $check['label'] ); ?>
				<?php if ( ! $check['ok'] ) : ?>
					<br><span class="description" style="margin-left:24px;"><?php echo esc_html( $check['help'] ); ?></span>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
	<h3>Vincular este sitio</h3>
	<ol>
		<li>En el portal del servicio, abre <strong>Mis sitios</strong> y pulsa <strong>Añadir sitio</strong>.</li>
		<li>Copia el código que aparece. Sirve una sola vez y caduca en 15 minutos.</li>
		<li>Pégalo aquí y pulsa <strong>Vincular</strong>.</li>
	</ol>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="spiral_mcp_service_pair">
		<?php wp_nonce_field( 'spiral_mcp_service_pair' ); ?>
		<p>
			<label for="spiral-mcp-service-code" class="screen-reader-text">Código de vinculación</label>
			<input type="text" id="spiral-mcp-service-code" name="code" class="regular-text code" placeholder="XXXX-XXXX-XXXX" autocomplete="off" maxlength="32" required <?php disabled( ! $ready ); ?>>
			<button type="submit" class="button button-primary" <?php disabled( ! $ready ); ?>>Vincular</button>
		</p>
	</form>
	<p class="description">Al vincular se crea el usuario <code><?php echo esc_html( SPIRAL_MCP_SERVICE_USER ); ?></code> con el rol <em>Agente Spiral-MCP</em> y una contraseña de aplicación que solo conoce el servicio. Puedes revocarla en cualquier momento desvinculando el sitio.</p>
	<?php
}
