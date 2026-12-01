<?php
/**
 * Configuración guiada cuando falta el MCP Adapter (solo wp-admin).
 *
 * El plugin ya no declara `Requires Plugins: mcp-adapter`: con esa cabecera
 * WordPress no deja activarlo sin el adaptador y muestra una pantalla de error
 * propia que el plugin no puede cambiar (su código no llega a cargarse). Ahora
 * se activa siempre y, mientras falte el adaptador, la página Ajustes > Spiral-MCP
 * muestra los pasos para instalarlo y activarlo con un botón; el resto del
 * wp-admin lleva un aviso que enlaza a ella.
 *
 * @package Spiral_MCP_Control
 */

defined( 'ABSPATH' ) || exit;

const SPIRAL_MCP_ADAPTER_SLUG = 'mcp-adapter';

/** Archivo del MCP Adapter instalado (p. ej. "mcp-adapter/mcp-adapter.php") o '' si no está. */
function spiral_mcp_adapter_file() {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	foreach ( array_keys( get_plugins() ) as $file ) {
		if ( SPIRAL_MCP_ADAPTER_SLUG === dirname( $file ) ) {
			return $file;
		}
	}
	return '';
}

/** Estado del MCP Adapter: "active", "installed" (sin activar) o "missing". */
function spiral_mcp_adapter_status() {
	$file = spiral_mcp_adapter_file();
	// Sin autoload: Elementor trae una copia de las clases del adaptador y su
	// autoloader las cargaría aunque el plugin no esté. WP\MCP\Plugin solo existe
	// ya si alguien arrancó el adaptador (el plugin, un mu-plugin…).
	$active = ( '' !== $file && is_plugin_active( $file ) ) || class_exists( 'WP\MCP\Plugin', false );
	/** Filtro para instalaciones que cargan el adaptador de otra forma. */
	if ( apply_filters( 'spiral_mcp_adapter_active', $active ) ) {
		return 'active';
	}
	return '' === $file ? 'missing' : 'installed';
}

/** URL de la página de configuración (la misma de ajustes). */
function spiral_mcp_setup_url( array $args = array() ) {
	return add_query_arg( array_merge( array( 'page' => 'spiral-mcp' ), $args ), admin_url( 'options-general.php' ) );
}

/** ¿Puede el sitio instalar plugins sin pedir credenciales FTP? */
function spiral_mcp_setup_can_install_directly() {
	if ( ! wp_is_file_mod_allowed( 'install_plugins' ) ) {
		return false;
	}
	if ( ! function_exists( 'get_filesystem_method' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	return 'direct' === get_filesystem_method( array(), WP_PLUGIN_DIR );
}

/* -------------------------------------------------------------------------
 * Al activar: llevar al usuario a la página de configuración
 * ---------------------------------------------------------------------- */

/** Se llama desde el hook de activación. */
function spiral_mcp_setup_on_activation() {
	if ( 'active' !== spiral_mcp_adapter_status() ) {
		update_option( 'spiral_mcp_setup_redirect', get_current_user_id(), false );
	}
}

add_action( 'admin_init', function () {
	$user = (int) get_option( 'spiral_mcp_setup_redirect', 0 );
	if ( ! $user ) {
		return;
	}
	if ( wp_doing_ajax() || wp_doing_cron() || is_network_admin() || isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		delete_option( 'spiral_mcp_setup_redirect' ); // Activación en lote: el aviso basta.
		return;
	}
	if ( get_current_user_id() !== $user ) {
		return;
	}
	delete_option( 'spiral_mcp_setup_redirect' );
	if ( 'active' !== spiral_mcp_adapter_status() && current_user_can( 'manage_options' ) ) {
		wp_safe_redirect( spiral_mcp_setup_url() );
		exit;
	}
} );

/* -------------------------------------------------------------------------
 * Aviso en el resto del wp-admin
 * ---------------------------------------------------------------------- */

add_action( 'admin_notices', function () {
	if ( ! current_user_can( 'manage_options' ) || 'active' === spiral_mcp_adapter_status() ) {
		return;
	}
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( $screen && 'settings_page_spiral-mcp' === $screen->id ) {
		return; // La página ya muestra los pasos.
	}
	?>
	<div class="notice notice-info spiral-mcp-setup-notice" style="display:flex;align-items:center;gap:14px;padding:12px 14px;border-left-color:#2271b1;">
		<span class="dashicons dashicons-admin-plugins" style="font-size:28px;width:28px;height:28px;color:#2271b1;" aria-hidden="true"></span>
		<div style="flex:1;">
			<p style="margin:0 0 2px;"><strong>Spiral-MCP-Control está casi listo.</strong></p>
			<p style="margin:0;">Falta un paso: instalar el complemento gratuito <em>MCP Adapter</em>, que conecta tu asistente de IA con WordPress. Se hace con un clic.</p>
		</div>
		<a class="button button-primary" href="<?php echo esc_url( spiral_mcp_setup_url() ); ?>">Completar la configuración</a>
	</div>
	<?php
} );

/* -------------------------------------------------------------------------
 * Instalar y activar con un clic
 * ---------------------------------------------------------------------- */

/** Vuelve a la página de configuración con un mensaje de error. */
function spiral_mcp_setup_fail( $message ) {
	set_transient( 'spiral_mcp_setup_error_' . get_current_user_id(), (string) $message, 5 * MINUTE_IN_SECONDS );
	wp_safe_redirect( spiral_mcp_setup_url() );
	exit;
}

add_action( 'admin_post_spiral_mcp_setup_adapter', function () {
	check_admin_referer( 'spiral_mcp_setup_adapter' );
	if ( ! current_user_can( 'activate_plugins' ) ) {
		wp_die( 'No tienes permiso para activar plugins.', 403 );
	}

	$status = spiral_mcp_adapter_status();
	if ( 'missing' === $status ) {
		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_die( 'No tienes permiso para instalar plugins.', 403 );
		}
		if ( ! spiral_mcp_setup_can_install_directly() ) {
			// Hacen falta credenciales FTP o el sitio no permite instalar: el instalador de WordPress lo resuelve.
			wp_safe_redirect( wp_nonce_url( self_admin_url( 'update.php?action=install-plugin&plugin=' . SPIRAL_MCP_ADAPTER_SLUG ), 'install-plugin_' . SPIRAL_MCP_ADAPTER_SLUG ) );
			exit;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$api = plugins_api( 'plugin_information', array(
			'slug'   => SPIRAL_MCP_ADAPTER_SLUG,
			'fields' => array( 'sections' => false ),
		) );
		if ( is_wp_error( $api ) || empty( $api->download_link ) ) {
			spiral_mcp_setup_fail( 'No se ha podido contactar con WordPress.org para descargar MCP Adapter. Comprueba la conexión del servidor o instálalo desde Plugins > Añadir nuevo.' );
		}
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $api->download_link );
		if ( is_wp_error( $result ) ) {
			spiral_mcp_setup_fail( 'No se ha podido instalar MCP Adapter: ' . $result->get_error_message() );
		}
		if ( $skin->get_errors()->has_errors() ) {
			spiral_mcp_setup_fail( 'No se ha podido instalar MCP Adapter: ' . $skin->get_error_messages() );
		}
		if ( ! $result ) {
			spiral_mcp_setup_fail( 'No se ha podido instalar MCP Adapter. Prueba desde Plugins > Añadir nuevo.' );
		}
		wp_clean_plugins_cache();
	}

	if ( 'active' !== spiral_mcp_adapter_status() ) {
		$file = spiral_mcp_adapter_file();
		if ( '' === $file ) {
			spiral_mcp_setup_fail( 'MCP Adapter se ha descargado pero no aparece en la lista de plugins. Revísalo en Plugins.' );
		}
		$result = activate_plugin( $file );
		if ( is_wp_error( $result ) ) {
			spiral_mcp_setup_fail( 'MCP Adapter está instalado pero no se ha podido activar: ' . $result->get_error_message() );
		}
	}

	wp_safe_redirect( spiral_mcp_setup_url( array( 'setup' => 'done' ) ) );
	exit;
} );

/* -------------------------------------------------------------------------
 * Pantalla de configuración
 * ---------------------------------------------------------------------- */

/** Aviso de éxito al volver de instalar (se muestra sobre las pestañas). */
function spiral_mcp_setup_render_done() {
	?>
	<div class="notice notice-success" style="padding:12px 14px;">
		<p style="margin:0 0 4px;font-size:14px;"><strong>¡Listo! MCP Adapter está instalado y activado.</strong></p>
		<p style="margin:0;">Spiral-MCP-Control ya puede publicar sus herramientas para tu asistente de IA. Desde esta página decides qué puede hacer el agente; para conectarlo, crea un usuario con el rol <em>Agente Spiral-MCP</em> y genérale una contraseña de aplicación en su perfil.</p>
	</div>
	<?php
}

/** Pantalla con los pasos, en lugar de las pestañas, mientras falte el adaptador. */
function spiral_mcp_setup_render() {
	$status      = spiral_mcp_adapter_status();
	$can_install = current_user_can( 'install_plugins' );
	$can_act     = current_user_can( 'activate_plugins' );
	$allowed     = 'installed' === $status ? $can_act : ( $can_install && $can_act );
	$error       = get_transient( 'spiral_mcp_setup_error_' . get_current_user_id() );
	if ( false !== $error ) {
		delete_transient( 'spiral_mcp_setup_error_' . get_current_user_id() );
	}

	$steps = array(
		array( 'Spiral-MCP-Control', 'Instalado y activado.', 'done' ),
		array(
			'installed' === $status ? 'Activar MCP Adapter' : 'Instalar MCP Adapter',
			'installed' === $status
				? 'Ya está descargado; solo falta activarlo.'
				: 'Complemento gratuito y oficial de WordPress.org. Es el puente entre tu asistente de IA y WordPress.',
			'current',
		),
		array( 'Conectar tu asistente', 'Eliges qué puede hacer el agente y le das acceso con una contraseña de aplicación.', 'todo' ),
	);
	$button = 'installed' === $status ? 'Activar MCP Adapter' : 'Instalar y activar MCP Adapter';
	?>
	<style>
		.spiral-mcp-setup { max-width: 640px; margin: 40px auto 0; font-size: 14px; color: #1d2327; }
		.spiral-mcp-setup .sms-card { background: #fff; border: 1px solid #dcdcde; border-radius: 12px; box-shadow: 0 1px 3px rgba(0,0,0,.04), 0 8px 24px rgba(0,0,0,.04); overflow: hidden; }
		.spiral-mcp-setup .sms-head { padding: 32px 36px 24px; background: linear-gradient(135deg, #f0f6fc 0%, #fff 70%); border-bottom: 1px solid #f0f0f1; }
		.spiral-mcp-setup .sms-badge { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 99px; background: #dbe9f6; color: #135e96; font-size: 12px; font-weight: 600; }
		.spiral-mcp-setup h1 { margin: 14px 0 8px; padding: 0; font-size: 24px; line-height: 1.3; font-weight: 600; }
		.spiral-mcp-setup .sms-lead { margin: 0; color: #50575e; font-size: 15px; line-height: 1.55; max-width: 52ch; }
		.spiral-mcp-setup .sms-body { padding: 28px 36px 32px; }
		.spiral-mcp-setup ol.sms-steps { list-style: none; margin: 0 0 28px; padding: 0; }
		.spiral-mcp-setup .sms-step { display: flex; gap: 14px; position: relative; padding-bottom: 22px; }
		.spiral-mcp-setup .sms-step:last-child { padding-bottom: 0; }
		.spiral-mcp-setup .sms-step:not(:last-child)::after { content: ""; position: absolute; left: 13px; top: 30px; bottom: 2px; width: 2px; background: #e0e0e0; }
		.spiral-mcp-setup .sms-step.is-done::after { background: #00a32a; }
		.spiral-mcp-setup .sms-dot { flex: 0 0 28px; height: 28px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 600; background: #f0f0f1; color: #787c82; border: 2px solid #dcdcde; box-sizing: border-box; }
		.spiral-mcp-setup .is-done .sms-dot { background: #00a32a; border-color: #00a32a; color: #fff; }
		.spiral-mcp-setup .is-current .sms-dot { background: #fff; border-color: #2271b1; color: #2271b1; box-shadow: 0 0 0 4px #dbe9f6; }
		.spiral-mcp-setup .sms-step strong { display: block; font-size: 14px; margin: 3px 0 2px; }
		.spiral-mcp-setup .sms-step span.sms-text { color: #646970; line-height: 1.5; }
		.spiral-mcp-setup .is-todo strong { color: #787c82; }
		.spiral-mcp-setup .sms-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 12px 18px; }
		.spiral-mcp-setup .sms-actions .button-hero { display: inline-flex; align-items: center; gap: 6px; }
		.spiral-mcp-setup .sms-actions .button-hero .dashicons { margin-top: 0; }
		.spiral-mcp-setup .sms-busy { display: none; color: #50575e; }
		.spiral-mcp-setup form.is-busy .sms-busy { display: inline-flex; align-items: center; gap: 6px; }
		.spiral-mcp-setup form.is-busy .spinner { visibility: visible; float: none; margin: 0; }
		.spiral-mcp-setup .sms-error { margin: 0 0 20px; padding: 12px 14px; border-radius: 8px; background: #fcf0f1; color: #8a2424; border: 1px solid #f0c5c7; line-height: 1.5; }
		.spiral-mcp-setup .sms-help { margin: 0 0 20px; padding: 12px 14px; border-radius: 8px; background: #fcf9e8; border: 1px solid #f0e2a8; line-height: 1.5; }
		.spiral-mcp-setup details { margin-top: 24px; padding-top: 20px; border-top: 1px solid #f0f0f1; color: #50575e; }
		.spiral-mcp-setup summary { cursor: pointer; color: #2271b1; font-weight: 500; }
		.spiral-mcp-setup details p { margin: 10px 0 0; line-height: 1.55; }
		.spiral-mcp-setup .sms-foot { text-align: center; color: #787c82; margin-top: 16px; font-size: 13px; }
	</style>
	<div class="spiral-mcp-setup">
		<div class="sms-card">
			<div class="sms-head">
				<span class="sms-badge"><span class="dashicons dashicons-yes-alt" style="font-size:14px;width:14px;height:14px;" aria-hidden="true"></span> Spiral-MCP-Control activado</span>
				<h1>Ya casi está: falta un paso</h1>
				<p class="sms-lead">Para que tu asistente de IA pueda trabajar en este sitio, Spiral necesita un complemento gratuito de WordPress llamado <strong>MCP Adapter</strong>. Nada de tu web ha cambiado ni se ha roto.</p>
			</div>
			<div class="sms-body">
				<?php if ( $error ) : ?>
					<p class="sms-error" role="alert"><?php echo esc_html( $error ); ?></p>
				<?php endif; ?>

				<ol class="sms-steps">
					<?php foreach ( $steps as $i => $step ) : ?>
						<li class="sms-step is-<?php echo esc_attr( $step[2] ); ?>"<?php echo 'current' === $step[2] ? ' aria-current="step"' : ''; ?>>
							<span class="sms-dot" aria-hidden="true"><?php echo 'done' === $step[2] ? '&#10003;' : (int) ( $i + 1 ); ?></span>
							<div>
								<strong><?php echo esc_html( $step[0] ); ?></strong>
								<span class="sms-text"><?php echo esc_html( $step[1] ); ?></span>
							</div>
						</li>
					<?php endforeach; ?>
				</ol>

				<?php if ( $allowed ) : ?>
					<form class="sms-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="this.classList.add('is-busy');this.querySelector('button').disabled=true;">
						<input type="hidden" name="action" value="spiral_mcp_setup_adapter">
						<?php wp_nonce_field( 'spiral_mcp_setup_adapter' ); ?>
						<button type="submit" class="button button-primary button-hero">
							<span class="dashicons dashicons-download" aria-hidden="true"></span><?php echo esc_html( $button ); ?>
						</button>
						<span class="sms-busy"><span class="spinner"></span> Instalando, tarda unos segundos…</span>
						<?php if ( 'missing' === $status ) : ?>
							<a href="<?php echo esc_url( self_admin_url( 'plugin-install.php?s=' . SPIRAL_MCP_ADAPTER_SLUG . '&tab=search&type=term' ) ); ?>">Prefiero instalarlo a mano</a>
						<?php else : ?>
							<a href="<?php echo esc_url( self_admin_url( 'plugins.php' ) ); ?>">Ir a Plugins</a>
						<?php endif; ?>
					</form>
				<?php else : ?>
					<p class="sms-help"><strong>Necesitas ayuda del administrador del sitio.</strong> Tu usuario no puede instalar ni activar plugins. Pide a quien administra la web que instale y active <em>MCP Adapter</em> desde Plugins &gt; Añadir nuevo; después esta página mostrará los ajustes de Spiral.</p>
				<?php endif; ?>

				<details>
					<summary>¿Qué es MCP Adapter y por qué hace falta?</summary>
					<p>Es un plugin oficial publicado por WordPress.org. Convierte las funciones de Spiral en herramientas que un asistente de IA (como Claude) entiende, siguiendo el estándar MCP (Model Context Protocol).</p>
					<p>Spiral decide <em>qué</em> puede hacer el asistente y lo registra todo; MCP Adapter es la <em>vía</em> por la que se conecta. Sin él, Spiral está instalado pero el asistente no puede verlo.</p>
				</details>
			</div>
		</div>
		<p class="sms-foot">Spiral-MCP-Control <?php echo esc_html( SPIRAL_MCP_VERSION ); ?></p>
	</div>
	<?php
}
