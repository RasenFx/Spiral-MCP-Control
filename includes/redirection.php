<?php
/**
 * Redirection (John Godley, 5.x) (Fase 19): redirecciones 301/302…, grupos, registro de 404 y de
 * redirecciones, y ajustes del plugin. Solo si el plugin está activo.
 *
 * El plugin no registra abilities y su API REST (redirection/v1) exige manage_options (filtro
 * redirection_role), que el rol del agente nunca tiene. Spiral usa sus modelos (Red_Item,
 * Red_Group, Red_404_Log, Red_Redirect_Log, Red_Options), que sanean y validan igual que su
 * pantalla, con grupo "settings" y la nativa edit_theme_options, como los ajustes del sitio.
 *
 * Además de lo que hace el plugin: snapshot antes de cada cambio (kinds "redirect", fila de
 * {prefix}redirection_items; "redirect_group", grupo + sus redirecciones; "redirection_settings",
 * la opción redirection_options), "confirm" al borrar y en los ajustes que afectan a todo el
 * sitio, rutas protegidas (wp-admin, wp-login.php, wp-json…) que ninguna redirección puede
 * capturar, solo grupos del módulo WordPress (los de Apache/Nginx escriben .htaccess o un archivo
 * del servidor), "pass" a una URL externa solo con spiral_mcp_code (el plugin haría de proxy) y
 * purga de caché de página.
 *
 * @package Spiral_MCP_Control
 */

defined( 'ABSPATH' ) || exit;

/* -------------------------------------------------------------------------
 * Helpers
 * ---------------------------------------------------------------------- */

/** ¿Redirection está activo con los modelos que se usan aquí? */
function spiral_mcp_redirection_active() {
	return defined( 'REDIRECTION_VERSION' ) && class_exists( 'Red_Item' ) && class_exists( 'Red_Group' ) && class_exists( 'Red_Options' );
}

/** Tabla del plugin: items, groups, logs o 404. */
function spiral_mcp_redirection_table( $name ) {
	global $wpdb;
	return $wpdb->prefix . 'redirection_' . $name;
}

/**
 * Estado de la base de datos del plugin: installed, needs_install o needs_upgrade (+ versiones).
 * El asistente de wp-admin crea las tablas; hasta entonces no hay redirecciones.
 */
function spiral_mcp_redirection_db_state() {
	$state = array( 'state' => 'installed', 'version' => '', 'latest' => defined( 'REDIRECTION_DB_VERSION' ) ? REDIRECTION_DB_VERSION : '' );
	if ( class_exists( 'Redirection\Database\Status' ) ) {
		$status           = new \Redirection\Database\Status();
		$state['version'] = $status->get_current_version();
		if ( $status->needs_installing() ) {
			$state['state'] = 'needs_install';
		} elseif ( $status->needs_updating() ) {
			$state['state'] = 'needs_upgrade';
		}
	}
	if ( 'installed' === $state['state'] ) {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( spiral_mcp_redirection_table( 'items' ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $found ) {
			$state['state'] = 'needs_install';
		}
	}
	return $state;
}

/** WP_Error si las tablas no están listas; true si sí. */
function spiral_mcp_redirection_ready() {
	$state = spiral_mcp_redirection_db_state();
	if ( 'needs_install' === $state['state'] ) {
		return new WP_Error( 'spiral_mcp_redirection_not_installed', 'Redirection está activo pero sus tablas no están creadas (falta el asistente de instalación). Llama a spiral-mcp/setup-redirection y repite la llamada.' );
	}
	if ( 'needs_upgrade' === $state['state'] ) {
		return new WP_Error( 'spiral_mcp_redirection_needs_upgrade', sprintf( 'Las tablas de Redirection están en la versión %s y el plugin necesita la %s. Llama a spiral-mcp/setup-redirection para actualizarlas.', $state['version'], $state['latest'] ) );
	}
	return true;
}

/** Fecha MySQL (UTC) a ISO 8601, o null si nunca. */
function spiral_mcp_redirection_date( $mysql ) {
	$mysql = (string) $mysql;
	if ( '' === $mysql || 0 === strpos( $mysql, '1970-01-01' ) || 0 === strpos( $mysql, '0000-00-00' ) ) {
		return null;
	}
	return spiral_mcp_utc_date( $mysql );
}

/** Fila cruda de una redirección o null. */
function spiral_mcp_redirection_row( $id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . spiral_mcp_redirection_table( 'items' ) . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	return $row ? $row : null;
}

/** Fila cruda de un grupo o null. */
function spiral_mcp_redirection_group_row( $id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . spiral_mcp_redirection_table( 'groups' ) . ' WHERE id = %d', (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	return $row ? $row : null;
}

/** Nombre de los módulos del plugin (dónde se aplican las redirecciones de un grupo). */
function spiral_mcp_redirection_modules() {
	return array(
		1 => 'wordpress', // las aplica WordPress (PHP)
		2 => 'apache',    // las escribe en .htaccess
		3 => 'nginx',     // genera un archivo para el servidor
	);
}

/** Nombre de un grupo por ID (con caché por petición). */
function spiral_mcp_redirection_group_name( $id ) {
	static $names = null;
	if ( null === $names ) {
		global $wpdb;
		$names = array();
		foreach ( (array) $wpdb->get_results( 'SELECT id, name FROM ' . spiral_mcp_redirection_table( 'groups' ), ARRAY_A ) as $g ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$names[ (int) $g['id'] ] = (string) $g['name'];
		}
	}
	if ( 'reset' === $id ) {
		$names = null;
		return '';
	}
	return $names[ (int) $id ] ?? '';
}

/** Redirección tal como la ve el agente (a partir de la fila de la tabla). */
function spiral_mcp_redirection_item( array $row ) {
	$item  = new Red_Item( (object) $row );
	$json  = $item->to_json();
	$data  = is_array( $json['action_data'] ) ? $json['action_data'] : array();
	$flags = (array) ( $json['match_data']['source'] ?? array() );
	return array(
		'id'               => (int) $json['id'],
		'source'           => (string) $json['url'],
		'target'           => isset( $data['url'] ) ? (string) $data['url'] : null,
		'code'             => (int) $json['action_code'],
		'action'           => (string) $json['action_type'],
		'match'            => (string) $json['match_type'],
		'action_data'      => $data ? $data : null,
		'regex'            => (bool) $json['regex'],
		'query'            => (string) ( $flags['flag_query'] ?? 'exact' ),
		'ignore_case'      => (bool) ( $flags['flag_case'] ?? false ),
		'ignore_trailing'  => (bool) ( $flags['flag_trailing'] ?? false ),
		'exclude_from_log' => ! empty( $json['match_data']['options']['log_exclude'] ),
		'title'            => (string) $json['title'],
		'group_id'         => (int) $json['group_id'],
		'group'            => spiral_mcp_redirection_group_name( (int) $json['group_id'] ),
		'position'         => (int) $json['position'],
		'enabled'          => (bool) $json['enabled'],
		'hits'             => (int) $json['hits'],
		'last_hit'         => spiral_mcp_redirection_date( $row['last_access'] ?? '' ),
	);
}

/** Grupo tal como lo ve el agente. */
function spiral_mcp_redirection_group( array $row ) {
	global $wpdb;
	$counts  = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS total, COALESCE(SUM(status = %s), 0) AS enabled, COALESCE(SUM(last_count), 0) AS hits FROM ' . spiral_mcp_redirection_table( 'items' ) . ' WHERE group_id = %d', 'enabled', (int) $row['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	$modules = spiral_mcp_redirection_modules();
	return array(
		'id'                => (int) $row['id'],
		'name'              => (string) $row['name'],
		'module'            => $modules[ (int) $row['module_id'] ] ?? (string) $row['module_id'],
		'enabled'           => 'enabled' === ( $row['status'] ?? 'enabled' ),
		'position'          => (int) ( $row['position'] ?? 0 ),
		'redirects'         => (int) ( $counts['total'] ?? 0 ),
		'redirects_enabled' => (int) ( $counts['enabled'] ?? 0 ),
		'hits'              => (int) ( $counts['hits'] ?? 0 ),
	);
}

/** Vacía la caché de redirecciones del plugin (cache_key, como hace su pantalla) y del grupo. */
function spiral_mcp_redirection_flush( array $group_ids = array() ) {
	foreach ( array_unique( array_filter( array_map( 'intval', $group_ids ) ) ) as $gid ) {
		Red_Group::get( $gid, true );
		if ( class_exists( 'Red_Module' ) ) {
			Red_Module::flush( $gid );
		}
	}
	$options = Red_Options::get();
	if ( (int) ( $options['cache_key'] ?? 0 ) > 0 ) {
		red_set_options( array( 'cache_key' => time() ) );
	}
	spiral_mcp_redirection_group_name( 'reset' );
}

/**
 * Purga la caché de página tras cambiar redirecciones: una página en caché se serviría antes de
 * que PHP llegue a redirigir. Origen simple: esa URL; regex, grupos o ajustes: todo.
 */
function spiral_mcp_redirection_purge( array $sources = array(), $ability = '' ) {
	if ( ! function_exists( 'spiral_mcp_cache_purge' ) || ! apply_filters( 'spiral_mcp_auto_clear_cache', spiral_mcp_setting( 'auto_purge' ), $ability ) ) {
		return;
	}
	if ( ! $sources || count( $sources ) > 20 || in_array( null, $sources, true ) ) {
		spiral_mcp_cache_purge( 'all' );
		return;
	}
	foreach ( $sources as $path ) {
		spiral_mcp_cache_purge( 'url', home_url( (string) $path ) );
	}
}

/** IDs de una entrada: "id" y/o "ids" (que algunos clientes mandan como texto JSON). Máximo 100. */
function spiral_mcp_redirection_input_ids( array $input ) {
	$ids  = array();
	$many = $input['ids'] ?? null;
	if ( is_string( $many ) ) {
		$decoded = json_decode( $many, true );
		$many    = is_array( $decoded ) ? $decoded : wp_parse_id_list( $many );
	}
	if ( is_array( $many ) && $many ) {
		$ids = array_map( 'intval', $many );
	}
	if ( ! empty( $input['id'] ) ) {
		$ids[] = (int) $input['id'];
	}
	return array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, 100 );
}

/** Rutas que ninguna redirección puede capturar: dejarían fuera al administrador o al propio agente. */
function spiral_mcp_redirection_protected_paths() {
	return (array) apply_filters( 'spiral_mcp_redirection_protected_paths', array( '/wp-admin/', '/wp-login.php', '/wp-json/', '/xmlrpc.php', '/wp-cron.php' ) );
}

/**
 * Comprueba el origen de una redirección: no puede capturar una ruta protegida, y una regex que
 * capture la portada exige "confirm" (redirigiría todo el sitio).
 */
function spiral_mcp_redirection_check_source( $source, $regex, array $input ) {
	$source = (string) $source;
	$tests  = spiral_mcp_redirection_protected_paths();
	// Redirection guarda el origen saneado y decodificado ("/%77p-admin/" -> "/wp-admin/"): se comprueba también así.
	$variants = array( rawurldecode( $source ) );
	if ( class_exists( 'Red_Item_Sanitize' ) && method_exists( 'Red_Item_Sanitize', 'sanitize_url' ) ) {
		$variants[] = ( new Red_Item_Sanitize() )->sanitize_url( $source, (bool) $regex );
	}
	foreach ( array_unique( $variants ) as $variant ) {
		if ( '' !== $variant && $variant !== $source ) {
			$check = spiral_mcp_redirection_check_source( $variant, $regex, $input );
			if ( is_wp_error( $check ) && 'spiral_mcp_redirect_bad_regex' !== $check->get_error_code() ) {
				return $check;
			}
		}
	}
	if ( $regex ) {
		if ( false === @preg_match( '@' . str_replace( '@', '\\@', $source ) . '@', '' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error( 'spiral_mcp_redirect_bad_regex', sprintf( 'La expresión regular "%s" no es válida (se evalúa sin delimitadores, p. ej. "^/blog/(.*)$").', $source ) );
		}
		foreach ( $tests as $path ) {
			$regex_obj = class_exists( 'Red_Regex' ) ? new Red_Regex( $source, true ) : null;
			$hit       = $regex_obj ? $regex_obj->is_match( $path ) : preg_match( '@' . str_replace( '@', '\\@', $source ) . '@i', $path );
			if ( $hit ) {
				return new WP_Error( 'spiral_mcp_redirect_protected', sprintf( 'La expresión regular "%s" también coincide con %s: dejaría sin acceso al panel, al inicio de sesión o a la API. Ancla la expresión (p. ej. "^/blog/(.*)$").', $source, $path ) );
			}
		}
		$regex_obj = class_exists( 'Red_Regex' ) ? new Red_Regex( $source, true ) : null;
		$home_hit  = $regex_obj ? ( $regex_obj->is_match( '/' ) || $regex_obj->is_match( '/cualquier-pagina/' ) ) : false;
		if ( $home_hit && true !== ( $input['confirm'] ?? false ) ) {
			return new WP_Error( 'spiral_mcp_confirm', sprintf( 'La expresión regular "%s" coincide con la portada o con cualquier página: redirigiría todo el sitio. Si es lo que quieres, envía "confirm": true.', $source ) );
		}
		return true;
	}
	$path = strtolower( (string) wp_parse_url( $source, PHP_URL_PATH ) );
	foreach ( $tests as $protected ) {
		$bare = rtrim( $protected, '/' );
		if ( $path === $bare || 0 === strpos( $path, $bare . '/' ) || ( '/' !== substr( $protected, -1 ) && 0 === strpos( $path, $protected ) ) ) {
			return new WP_Error( 'spiral_mcp_redirect_protected', sprintf( 'No se puede redirigir %s: es una ruta de WordPress protegida (%s).', $source, implode( ', ', $tests ) ) );
		}
	}
	if ( '/' === $path && true !== ( $input['confirm'] ?? false ) ) {
		return new WP_Error( 'spiral_mcp_confirm', 'El origen "/" es la portada del sitio: redirigirla afecta a todas las visitas. Si es lo que quieres, envía "confirm": true.' );
	}
	return true;
}

/** ¿La URL es de otro dominio? */
function spiral_mcp_redirection_external( $url ) {
	$host = wp_parse_url( (string) $url, PHP_URL_HOST );
	return is_string( $host ) && '' !== $host && strtolower( $host ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
}

/** ID del grupo por defecto para redirecciones nuevas: el último usado en el plugin o el primero del módulo WordPress. */
function spiral_mcp_redirection_default_group() {
	global $wpdb;
	$options = Red_Options::get();
	$last    = (int) ( $options['last_group_id'] ?? 0 );
	if ( $last ) {
		$row = spiral_mcp_redirection_group_row( $last );
		if ( $row && 1 === (int) $row['module_id'] ) {
			return $last;
		}
	}
	return (int) $wpdb->get_var( 'SELECT id FROM ' . spiral_mcp_redirection_table( 'groups' ) . ' WHERE module_id = 1 ORDER BY position ASC, id ASC LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
}

/** Comprueba que el grupo existe y es del módulo WordPress. */
function spiral_mcp_redirection_check_group( $group_id ) {
	$row = spiral_mcp_redirection_group_row( (int) $group_id );
	if ( ! $row ) {
		return new WP_Error( 'spiral_mcp_redirect_group_not_found', sprintf( 'No existe el grupo %d. Lista los grupos con spiral-mcp/list-redirect-groups.', (int) $group_id ) );
	}
	if ( 1 !== (int) $row['module_id'] ) {
		return new WP_Error( 'spiral_mcp_redirect_module_locked', sprintf( 'El grupo "%s" es del módulo %s: sus redirecciones se escriben en un archivo del servidor (.htaccess o configuración de Nginx). Desde aquí solo se escribe en grupos del módulo WordPress.', $row['name'], spiral_mcp_redirection_modules()[ (int) $row['module_id'] ] ?? $row['module_id'] ) );
	}
	return true;
}

/**
 * Pasa la entrada del agente (source, target, code…) a los "details" que entiende
 * Red_Item_Sanitize, mezclada sobre $base (los de una redirección existente, si se edita).
 * Devuelve [ details, warnings ] o WP_Error.
 */
function spiral_mcp_redirection_details( array $in, array $base = array() ) {
	$warnings = array();
	$d        = $base;
	if ( array_key_exists( 'source', $in ) ) {
		$d['url'] = trim( (string) $in['source'] );
	}
	if ( array_key_exists( 'match', $in ) ) {
		$d['match_type'] = (string) $in['match'];
	}
	if ( array_key_exists( 'action', $in ) ) {
		$d['action_type'] = (string) $in['action'];
	}
	$d['match_type']  = $d['match_type'] ?? 'url';
	$d['action_type'] = $d['action_type'] ?? 'url';
	if ( ! class_exists( 'Red_Match' ) || ! array_key_exists( $d['match_type'], Red_Match::available() ) ) {
		return new WP_Error( 'spiral_mcp_redirect_bad_match', sprintf( '"match" debe ser uno de: %s.', implode( ', ', array_keys( Red_Match::available() ) ) ) );
	}
	if ( ! class_exists( 'Red_Action' ) || ! array_key_exists( $d['action_type'], Red_Action::available() ) ) {
		return new WP_Error( 'spiral_mcp_redirect_bad_action', sprintf( '"action" debe ser uno de: %s.', implode( ', ', array_keys( Red_Action::available() ) ) ) );
	}
	if ( array_key_exists( 'code', $in ) ) {
		$d['action_code'] = (int) $in['code'];
	}
	// Datos de la coincidencia: "action_data" completo, o "target" para el caso normal (match = url).
	$data = (array) ( $d['action_data'] ?? array() );
	if ( isset( $in['action_data'] ) ) {
		$extra = is_string( $in['action_data'] ) ? json_decode( $in['action_data'], true ) : $in['action_data'];
		if ( ! is_array( $extra ) ) {
			return new WP_Error( 'spiral_mcp_redirect_bad_data', '"action_data" debe ser un objeto, p. ej. {"logged_in": "/zona-socios/", "logged_out": "/acceso/"} con match = login.' );
		}
		$data = array_merge( $data, $extra );
	}
	if ( array_key_exists( 'target', $in ) ) {
		$data['url'] = trim( (string) $in['target'] );
	}
	$d['action_data'] = $data;
	if ( in_array( $d['action_type'], array( 'url', 'pass' ), true ) && 'url' === $d['match_type'] && '' === (string) ( $data['url'] ?? '' ) ) {
		return new WP_Error( 'spiral_mcp_redirect_no_target', 'Falta "target": la URL a la que se redirige (ruta relativa como "/nueva-pagina/" o una URL completa).' );
	}
	// Opciones del origen (flags). Sin enviarlas se conservan las de la redirección o los valores por defecto del plugin.
	$flags = (array) ( $d['match_data']['source'] ?? array() );
	$opts  = Red_Options::get();
	foreach ( array( 'flag_query', 'flag_case', 'flag_trailing', 'flag_regex' ) as $flag ) {
		if ( ! array_key_exists( $flag, $flags ) ) {
			$flags[ $flag ] = $opts[ $flag ] ?? null;
		}
	}
	if ( array_key_exists( 'regex', $in ) ) {
		$flags['flag_regex'] = (bool) $in['regex'];
	}
	if ( array_key_exists( 'ignore_case', $in ) ) {
		$flags['flag_case'] = (bool) $in['ignore_case'];
	}
	if ( array_key_exists( 'ignore_trailing', $in ) ) {
		$flags['flag_trailing'] = (bool) $in['ignore_trailing'];
	}
	if ( array_key_exists( 'query', $in ) ) {
		if ( ! in_array( $in['query'], array( 'exact', 'ignore', 'pass', 'exactorder' ), true ) ) {
			return new WP_Error( 'spiral_mcp_redirect_bad_query', '"query" debe ser exact (los parámetros deben coincidir), exactorder (y en el mismo orden), ignore (se ignoran) o pass (se ignoran y se pasan al destino).' );
		}
		$flags['flag_query'] = $in['query'];
	}
	foreach ( array( 'flag_case', 'flag_trailing', 'flag_regex' ) as $flag ) {
		$flags[ $flag ] = (bool) $flags[ $flag ]; // el plugin solo acepta booleanos
	}
	$d['match_data']['source'] = $flags;
	$d['regex']                = $flags['flag_regex'] ? 1 : 0;
	if ( array_key_exists( 'exclude_from_log', $in ) ) {
		$d['match_data']['options'] = array( 'log_exclude' => (bool) $in['exclude_from_log'] );
	}
	foreach ( array( 'title', 'position' ) as $key ) {
		if ( array_key_exists( $key, $in ) ) {
			$d[ $key ] = $in[ $key ];
		}
	}
	if ( array_key_exists( 'group_id', $in ) ) {
		$d['group_id'] = (int) $in['group_id'];
	}
	if ( empty( $d['group_id'] ) ) {
		$d['group_id'] = spiral_mcp_redirection_default_group();
	}
	$group = spiral_mcp_redirection_check_group( (int) $d['group_id'] );
	if ( is_wp_error( $group ) ) {
		return $group;
	}
	if ( '' === (string) ( $d['url'] ?? '' ) ) {
		return new WP_Error( 'spiral_mcp_redirect_no_source', 'Falta "source": la ruta que se redirige, relativa (p. ej. "/pagina-antigua/") o una expresión regular con "regex": true.' );
	}
	$check = spiral_mcp_redirection_check_source( $d['url'], ! empty( $flags['flag_regex'] ), $in );
	if ( is_wp_error( $check ) ) {
		return $check;
	}
	$target = (string) ( $data['url'] ?? '' );
	if ( 'pass' === $d['action_type'] && spiral_mcp_redirection_external( $target ) && ! current_user_can( 'spiral_mcp_code' ) ) {
		return new WP_Error( 'spiral_mcp_redirect_pass_forbidden', 'Una acción "pass" con un destino externo hace que el servidor descargue esa URL y la sirva como si fuera del sitio (proxy). Exige la capacidad spiral_mcp_code; usa "action": "url" para redirigir.' );
	}
	if ( $target && spiral_mcp_redirection_external( $target ) ) {
		$warnings[] = sprintf( 'El destino %s está fuera del sitio.', $target );
	}
	if ( $target && 'url' === $d['match_type'] && empty( $flags['flag_regex'] ) && untrailingslashit( strtolower( $target ) ) === untrailingslashit( strtolower( $d['url'] ) ) ) {
		return new WP_Error( 'spiral_mcp_redirect_loop', 'El origen y el destino son la misma URL: sería un bucle de redirecciones.' );
	}
	return array( $d, $warnings );
}

/** Details de Red_Item_Sanitize a partir de la fila de una redirección existente. */
function spiral_mcp_redirection_base_details( array $row ) {
	$item = new Red_Item( (object) $row );
	$json = $item->to_json();
	return array(
		'url'         => (string) $json['url'],
		'match_type'  => (string) $json['match_type'],
		'action_type' => (string) $json['action_type'],
		'action_code' => (int) $json['action_code'],
		'action_data' => is_array( $json['action_data'] ) ? $json['action_data'] : array(),
		'match_data'  => is_array( $json['match_data'] ) ? $json['match_data'] : array(),
		'title'       => (string) $json['title'],
		'group_id'    => (int) $json['group_id'],
		'position'    => (int) $json['position'],
		'regex'       => $json['regex'] ? 1 : 0,
	);
}

/** Borra un snapshot recién tomado (el cambio no se hizo; si no, bloquearía restaurar uno anterior). */
function spiral_mcp_redirection_drop_snapshot( $snapshot ) {
	global $wpdb;
	if ( is_numeric( $snapshot ) ) {
		$wpdb->delete( spiral_mcp_table( 'snapshots' ), array( 'id' => (int) $snapshot ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}

/* -------------------------------------------------------------------------
 * Snapshots
 * ---------------------------------------------------------------------- */

/** Escribe (o borra con null) la fila de una redirección y vacía las cachés. */
function spiral_mcp_redirection_write_row( $id, $row ) {
	global $wpdb;
	$id      = (int) $id;
	$current = spiral_mcp_redirection_row( $id );
	$groups  = array( $current['group_id'] ?? 0 );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	if ( null === $row ) {
		if ( $current ) {
			$wpdb->delete( spiral_mcp_redirection_table( 'items' ), array( 'id' => $id ), array( '%d' ) );
		}
	} else {
		$row       = (array) $row;
		$row['id'] = $id;
		$groups[]  = $row['group_id'] ?? 0;
		if ( false === $wpdb->replace( spiral_mcp_redirection_table( 'items' ), $row ) ) {
			return new WP_Error( 'spiral_mcp_redirect_restore_failed', 'No se pudo escribir la redirección en la tabla del plugin: ' . $wpdb->last_error );
		}
	}
	// phpcs:enable
	spiral_mcp_redirection_flush( $groups );
	return true;
}

add_filter( 'spiral_mcp_snapshot_kinds', function ( $kinds ) {
	if ( ! spiral_mcp_redirection_active() ) {
		return $kinds;
	}
	$kinds['redirect']             = array(
		'group'   => 'settings',
		'cap'     => 'edit_theme_options',
		'capture' => 'spiral_mcp_redirection_row',
		'restore' => function ( $ref, $data ) {
			$ok = spiral_mcp_redirection_write_row( (int) $ref, $data );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			spiral_mcp_redirection_purge( array( null ), 'spiral-mcp/restore-snapshot' );
			return array( 'id' => (int) $ref, 'exists' => null !== $data );
		},
	);
	$kinds['redirect_group']       = array(
		'group'   => 'settings',
		'cap'     => 'edit_theme_options',
		'capture' => function ( $ref ) {
			global $wpdb;
			$group = spiral_mcp_redirection_group_row( (int) $ref );
			if ( ! $group ) {
				return null;
			}
			return array(
				'group' => $group,
				'items' => (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . spiral_mcp_redirection_table( 'items' ) . ' WHERE group_id = %d', (int) $ref ), ARRAY_A ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			);
		},
		'restore' => function ( $ref, $data ) {
			global $wpdb;
			$id = (int) $ref;
			// phpcs:disable WordPress.DB.DirectDatabaseQuery
			if ( null === $data ) {
				// El grupo se creó después: se borra (con lo que tenga), como el plugin.
				$group = Red_Group::get( $id, true );
				if ( $group ) {
					$group->delete();
				}
				spiral_mcp_redirection_flush( array( $id ) );
				spiral_mcp_redirection_purge( array( null ), 'spiral-mcp/restore-snapshot' );
				return array( 'group_id' => $id, 'exists' => false );
			}
			$data = (array) $data;
			if ( false === $wpdb->replace( spiral_mcp_redirection_table( 'groups' ), (array) $data['group'] ) ) {
				return new WP_Error( 'spiral_mcp_redirect_restore_failed', 'No se pudo escribir el grupo: ' . $wpdb->last_error );
			}
			// Las redirecciones vuelven a ser las del snapshot: se quitan las que se añadieron después.
			$keep = array_map( 'intval', wp_list_pluck( (array) $data['items'], 'id' ) );
			$now  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . spiral_mcp_redirection_table( 'items' ) . ' WHERE group_id = %d', $id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( array_diff( $now, $keep ) as $extra ) {
				$wpdb->delete( spiral_mcp_redirection_table( 'items' ), array( 'id' => $extra ), array( '%d' ) );
			}
			foreach ( (array) $data['items'] as $row ) {
				$wpdb->replace( spiral_mcp_redirection_table( 'items' ), (array) $row );
			}
			// phpcs:enable
			spiral_mcp_redirection_flush( array( $id ) );
			spiral_mcp_redirection_purge( array( null ), 'spiral-mcp/restore-snapshot' );
			return array( 'group_id' => $id, 'exists' => true, 'redirects' => count( (array) $data['items'] ) );
		},
	);
	$kinds['redirection_settings'] = array(
		'group'   => 'settings',
		'cap'     => 'edit_theme_options',
		'capture' => function () {
			return get_option( 'redirection_options', null );
		},
		'restore' => function ( $ref, $data ) {
			if ( null === $data || false === $data ) {
				delete_option( 'redirection_options' );
			} else {
				update_option( 'redirection_options', $data );
			}
			Red_Options::reset();
			spiral_mcp_redirection_purge( array( null ), 'spiral-mcp/restore-snapshot' );
			return array( 'settings' => is_array( $data ) ? count( $data ) : 0 );
		},
	);
	return $kinds;
} );

/* -------------------------------------------------------------------------
 * Ajustes
 * ---------------------------------------------------------------------- */

/**
 * Ajustes que se leen y se cambian desde aquí: clave => [ tipo, descripción, confirm ].
 * Fuera quedan el token del RSS, la API REST, la base de datos, los módulos (escriben .htaccess),
 * las cabeceras HTTP del sitio, las IPs de proxy y avisos internos.
 */
function spiral_mcp_redirection_settings_schema() {
	return array(
		'monitor_types'       => array( 'array', 'Tipos de contenido vigilados: al cambiar la URL de uno publicado (slug, padre) o mandarlo a la papelera, el plugin crea solo una redirección de la URL antigua a la nueva. [] = no vigila nada.', false ),
		'monitor_post'        => array( 'integer', 'Grupo donde se guardan esas redirecciones automáticas (ID; el plugin crea "Modified Posts").', false ),
		'associated_redirect' => array( 'string', 'Sufijo que también se redirige en las automáticas (p. ej. "/amp/"). Vacío = ninguno.', false ),
		'auto_target'         => array( 'string', 'Origen generado cuando se crea una redirección sin origen ($dec$ o $hex$ = marca de tiempo). Vacío = obligatorio.', false ),
		'expire_redirect'     => array( 'integer', 'Días que se guarda el registro de redirecciones: -1 = no registrar, 0 = para siempre, 1 a 60.', false ),
		'expire_404'          => array( 'integer', 'Días que se guarda el registro de 404: -1 = no registrar, 0 = para siempre, 1 a 60.', false ),
		'log_external'        => array( 'boolean', 'Registrar también las redirecciones que hacen WordPress y otros plugins (wp_redirect).', false ),
		'log_header'          => array( 'boolean', 'Guardar las cabeceras HTTP de cada petición en el registro.', false ),
		'track_hits'          => array( 'boolean', 'Contar las visitas (hits) y la fecha del último acceso de cada redirección.', false ),
		'ip_logging'          => array( 'integer', 'IP en los registros: 0 = no guardar, 1 = completa, 2 = anonimizada (último bloque a 0). Ojo con el RGPD.', false ),
		'redirect_cache'      => array( 'integer', 'Horas que el navegador puede guardar una redirección 301: -1 = sin cabecera de caché, 0 = no guardar, 1, 24 o 168.', false ),
		'flag_query'          => array( 'enum', 'Parámetros de la URL por defecto en las redirecciones nuevas: exact, exactorder, ignore o pass.', false ),
		'flag_case'           => array( 'boolean', 'Por defecto, ignorar mayúsculas y minúsculas al comparar el origen.', false ),
		'flag_trailing'       => array( 'boolean', 'Por defecto, ignorar la barra final al comparar el origen.', false ),
		'flag_regex'          => array( 'boolean', 'Por defecto, tratar el origen como expresión regular.', false ),
		'https'               => array( 'boolean', 'Forzar HTTPS en todo el sitio (redirige http:// a https://). Exige "confirm".', true ),
		'preferred_domain'    => array( 'enum', 'Dominio canónico: "" = no tocar, "www" = forzar www, "nowww" = quitar www. Exige "confirm".', true ),
		'aliases'             => array( 'array', 'Otros dominios que se redirigen a este sitio (máx. 20). Exige "confirm".', true ),
		'relocate'            => array( 'string', 'Trasladar TODO el sitio a otro dominio (redirige todas las URLs; quita https, alias y dominio canónico). Vacío = no. Exige "confirm".', true ),
	);
}

/** Valores admitidos de los ajustes de tipo enum. */
function spiral_mcp_redirection_setting_choices( $key ) {
	$choices = array(
		'flag_query'       => array( 'exact', 'exactorder', 'ignore', 'pass' ),
		'preferred_domain' => array( '', 'www', 'nowww' ),
	);
	return $choices[ $key ] ?? array();
}

/** Ajustes visibles con su valor actual. */
function spiral_mcp_redirection_settings_values() {
	$options = Red_Options::get();
	$out     = array();
	foreach ( spiral_mcp_redirection_settings_schema() as $key => $def ) {
		$value = $options[ $key ] ?? null;
		switch ( $def[0] ) {
			case 'boolean':
				$value = (bool) $value;
				break;
			case 'integer':
				$value = (int) $value;
				break;
			case 'array':
				$value = array_values( (array) $value );
				break;
			default:
				$value = (string) $value;
		}
		$out[ $key ] = $value;
	}
	return $out;
}

/* -------------------------------------------------------------------------
 * Abilities
 * ---------------------------------------------------------------------- */

add_action( 'wp_abilities_api_categories_init', function () {
	if ( ! spiral_mcp_redirection_active() ) {
		return;
	}
	wp_register_ability_category( 'spiral-mcp-redirects', array(
		'label'       => 'Redirecciones Spiral-MCP',
		'description' => 'Redirecciones 301/302, grupos, errores 404 y ajustes del plugin Redirection.',
	) );
} );

add_action( 'wp_abilities_api_init', function () {
	if ( ! spiral_mcp_redirection_active() ) {
		return;
	}

	$can = function () {
		return current_user_can( 'edit_theme_options' );
	};

	$redirect_props = array(
		'source'           => array( 'type' => 'string', 'description' => 'Ruta que se redirige, relativa: "/pagina-antigua/" (con su query si importa: "/buscar?q=1"). Con "regex": true, una expresión regular sin delimitadores, anclada: "^/blog/(.*)$". Una URL completa de otro dominio se convierte en ruta + coincidencia por servidor.' ),
		'target'           => array( 'type' => 'string', 'description' => 'Destino: ruta relativa ("/pagina-nueva/") o URL completa. Con regex puede usar $1, $2… de los grupos capturados. No hace falta con action = error o nothing.' ),
		'code'             => array( 'type' => 'integer', 'description' => 'Código HTTP. action = url o random: 301 (permanente, por defecto; el navegador la guarda), 302 o 307 (temporal), 308. action = error: 404, 410 (contenido eliminado), 403…' ),
		'action'           => array( 'type' => 'string', 'enum' => array( 'url', 'error', 'nothing', 'random', 'pass' ), 'description' => 'Qué hacer: url = redirigir (por defecto), error = responder con un código de error, nothing = no hacer nada (útil para excluir una URL de una regex), random = a una entrada al azar, pass = servir el destino sin cambiar la URL.' ),
		'match'            => array( 'type' => 'string', 'enum' => array( 'url', 'login', 'role', 'referrer', 'agent', 'cookie', 'header', 'ip', 'server', 'language', 'page', 'custom' ), 'description' => 'Condición además del origen (por defecto url = solo el origen). Las otras usan "action_data": login {logged_in, logged_out}; role {role, url_from, url_notfrom}; referrer {referrer, regex, url_from, url_notfrom}; agent {agent, regex, url_from, url_notfrom}; cookie/header {name, value, regex, url_from, url_notfrom}; ip {ip: [..], url_from, url_notfrom}; server {server, url_from, url_notfrom}; language {language: "es,en", url_from, url_notfrom}; page {page: "404", url}.' ),
		'action_data'      => array( 'type' => 'object', 'additionalProperties' => true, 'description' => 'Datos de la condición (ver "match"). Con match = url basta "target".' ),
		'regex'            => array( 'type' => 'boolean', 'description' => 'El origen es una expresión regular.' ),
		'query'            => array( 'type' => 'string', 'enum' => array( 'exact', 'exactorder', 'ignore', 'pass' ), 'description' => 'Parámetros de la URL: exact (deben coincidir), exactorder (y en el mismo orden), ignore (se ignoran), pass (se ignoran y se añaden al destino). Por defecto, el ajuste del plugin.' ),
		'ignore_case'      => array( 'type' => 'boolean', 'description' => 'Ignorar mayúsculas y minúsculas. Por defecto, el ajuste del plugin.' ),
		'ignore_trailing'  => array( 'type' => 'boolean', 'description' => 'Ignorar la barra final. Por defecto, el ajuste del plugin.' ),
		'exclude_from_log' => array( 'type' => 'boolean', 'description' => 'No anotar esta redirección en el registro.' ),
		'title'            => array( 'type' => 'string', 'description' => 'Nota interna (texto plano).' ),
		'group_id'         => array( 'type' => 'integer', 'description' => 'Grupo (spiral-mcp/list-redirect-groups). Por defecto, el último usado o el primero.' ),
		'position'         => array( 'type' => 'integer', 'description' => 'Orden dentro del grupo (0 = al final). Si varias coinciden, gana la primera.' ),
		'enabled'          => array( 'type' => 'boolean', 'description' => 'Activa (por defecto true).' ),
		'confirm'          => array( 'type' => 'boolean', 'description' => 'true para un origen que captura la portada o todo el sitio ("/" o una regex amplia).' ),
	);

	/* --- Estado, instalación y ajustes --------------------------------- */

	spiral_mcp_register_ability( 'spiral-mcp/get-redirect-settings', array(
		'label'               => 'Leer los ajustes de Redirection',
		'description'         => 'Estado del plugin Redirection y sus ajustes. Devuelve "plugin" (versión, estado de sus tablas: installed, needs_install —falta el asistente: llama a spiral-mcp/setup-redirection— o needs_upgrade, y cuántas redirecciones, grupos y 404 hay), "settings" ({clave: valor}) y "schema" ({clave: {type, description, choices, confirm}}): qué significa cada ajuste y cuáles exigen "confirm" al cambiarlos con spiral-mcp/update-redirect-settings. Lee siempre esto antes de crear redirecciones en un sitio nuevo.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'input_schema'        => array( 'type' => 'object', 'properties' => new stdClass() ),
		'permission_callback' => $can,
		'execute_callback'    => function () {
			global $wpdb;
			$state  = spiral_mcp_redirection_db_state();
			$plugin = array(
				'name'       => 'redirection',
				'version'    => (string) REDIRECTION_VERSION,
				'database'   => $state['state'],
				'db_version' => $state['version'],
				'db_latest'  => $state['latest'],
			);
			if ( 'installed' === $state['state'] ) {
				// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
				$plugin['redirects']         = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . spiral_mcp_redirection_table( 'items' ) );
				$plugin['redirects_enabled'] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . spiral_mcp_redirection_table( 'items' ) . " WHERE status = 'enabled'" );
				$plugin['groups']            = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . spiral_mcp_redirection_table( 'groups' ) );
				$plugin['errors_404']        = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . spiral_mcp_redirection_table( '404' ) );
				$plugin['log_entries']       = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . spiral_mcp_redirection_table( 'logs' ) );
				// phpcs:enable
			}
			$schema = array();
			foreach ( spiral_mcp_redirection_settings_schema() as $key => $def ) {
				$schema[ $key ] = array( 'type' => $def[0], 'description' => $def[1], 'confirm' => $def[2] );
				if ( 'enum' === $def[0] ) {
					$schema[ $key ]['choices'] = spiral_mcp_redirection_setting_choices( $key );
				}
			}
			$schema['monitor_types']['choices'] = array_values( function_exists( 'red_get_post_types' ) ? red_get_post_types( false ) : array() );
			return array(
				'plugin'   => $plugin,
				'settings' => spiral_mcp_redirection_settings_values(),
				'schema'   => $schema,
			);
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/setup-redirection', array(
		'label'               => 'Instalar o actualizar las tablas de Redirection',
		'description'         => 'Hace lo que el asistente de Redirection en wp-admin: crea sus tablas (redirecciones, grupos, registros) con los grupos "Redirections" y "Modified Posts", o las actualiza a la versión que pide el plugin. Solo hace falta si spiral-mcp/get-redirect-settings dice database = needs_install o needs_upgrade (las demás abilities de redirecciones lo avisan). Opcional: "monitor_types" (p. ej. ["post", "page"]) para que el plugin cree solo una redirección cuando cambia la URL de un contenido, como la casilla del asistente; "log": false para no registrar 404 ni redirecciones. Si ya está al día, no hace nada. Devuelve el estado final.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'log'                 => array(
			'type'  => 'redirection_settings',
			'id'    => function () {
				return 'database';
			},
			'purge' => false,
		),
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'monitor_types' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Tipos de contenido a vigilar (solo en la instalación).' ),
				'log'           => array( 'type' => 'boolean', 'description' => 'false = no registrar 404 ni redirecciones (solo en la instalación; por defecto se guardan 7 días).' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input = array() ) {
			$input  = (array) $input;
			$before = spiral_mcp_redirection_db_state();
			if ( 'installed' === $before['state'] ) {
				return array( 'database' => 'installed', 'changed' => false, 'db_version' => $before['version'] );
			}
			if ( ! class_exists( 'Redirection\Database\Database' ) || ! class_exists( 'Redirection\Database\Status' ) ) {
				return new WP_Error( 'spiral_mcp_redirection_unsupported', 'Esta versión de Redirection no trae el instalador que usa Spiral (Redirection\Database). Completa la instalación en Herramientas > Redirection.' );
			}
			$snapshot = spiral_mcp_snapshot_capture( 'redirection_settings', 'settings', 'setup-redirection' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			global $wpdb;
			$wpdb->hide_errors();
			if ( 'needs_install' === $before['state'] ) {
				$result = \Redirection\Database\Database::get_latest_database()->install();
				if ( is_wp_error( $result ) ) {
					return new WP_Error( 'spiral_mcp_redirection_install_failed', 'No se pudieron crear las tablas de Redirection: ' . $result->get_error_message() );
				}
				$settings = array();
				if ( isset( $input['monitor_types'] ) && is_array( $input['monitor_types'] ) ) {
					$groups                    = Red_Group::get_all();
					$settings['monitor_types'] = array_values( array_map( 'strval', $input['monitor_types'] ) );
					foreach ( $groups as $g ) {
						if ( 'Modified Posts' === $g['name'] || __( 'Modified Posts', 'redirection' ) === $g['name'] ) {
							$settings['monitor_post'] = (int) $g['id'];
						}
					}
					if ( empty( $settings['monitor_post'] ) && $groups ) {
						$settings['monitor_post'] = (int) $groups[0]['id'];
					}
				}
				if ( array_key_exists( 'log', $input ) && false === $input['log'] ) {
					$settings['expire_redirect'] = -1;
					$settings['expire_404']      = -1;
				}
				if ( $settings ) {
					red_set_options( $settings );
				}
			} else {
				$database = new \Redirection\Database\Database();
				$status   = new \Redirection\Database\Status();
				for ( $i = 0; $i < 50 && $status->needs_updating(); $i++ ) {
					$database->apply_upgrade( $status );
					$info = $status->get_json();
					if ( ! empty( $info['status'] ) && 'error' === $info['status'] ) {
						return new WP_Error( 'spiral_mcp_redirection_upgrade_failed', 'Falló la actualización de las tablas de Redirection: ' . wp_strip_all_tags( (string) ( $info['reason'] ?? $info['debug'][0] ?? 'error desconocido' ) ) . '. Termínala en Herramientas > Redirection.' );
					}
					if ( empty( $info['inProgress'] ) ) {
						break;
					}
				}
				$status->finish();
			}
			Red_Options::reset();
			$after = spiral_mcp_redirection_db_state();
			return array(
				'database'    => $after['state'],
				'changed'     => true,
				'db_version'  => $after['version'],
				'groups'      => 'installed' === $after['state'] ? array_map( 'spiral_mcp_redirection_group', (array) $wpdb->get_results( 'SELECT * FROM ' . spiral_mcp_redirection_table( 'groups' ), ARRAY_A ) ) : array(), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
				'snapshot_id' => $snapshot,
			);
		},
		'meta'                => spiral_mcp_meta( false, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/update-redirect-settings', array(
		'label'               => 'Cambiar los ajustes de Redirection',
		'description'         => 'Cambia ajustes de Redirection. Primero lee con spiral-mcp/get-redirect-settings: "values" es {clave: valor} con las claves de "schema". Solo cambia lo que envíes; el plugin sanea cada valor y la respuesta dice cómo quedó ("changed": {clave: {from, to}}). https, preferred_domain, aliases y relocate afectan a todas las URLs del sitio (relocate lo traslada entero a otro dominio): exigen "confirm": true. Antes guarda un snapshot (snapshot_id, kind redirection_settings) restaurable con spiral-mcp/restore-snapshot.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'log'                 => array(
			'type' => 'redirection_settings',
			'id'   => function () {
				return 'settings';
			},
		),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'values' ),
			'properties' => array(
				'values'  => array( 'type' => 'object', 'additionalProperties' => true, 'description' => '{clave: valor}, p. ej. {"monitor_types": ["post", "page"], "expire_404": 30}.' ),
				'confirm' => array( 'type' => 'boolean', 'description' => 'true para cambiar https, preferred_domain, aliases o relocate.' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input ) {
			$input  = (array) $input;
			$values = $input['values'] ?? array();
			if ( is_string( $values ) ) {
				$values = json_decode( $values, true );
			}
			$values = (array) $values;
			if ( ! $values ) {
				return new WP_Error( 'spiral_mcp_nothing', 'Envía en "values" al menos un ajuste: {clave: valor}.' );
			}
			$schema  = spiral_mcp_redirection_settings_schema();
			$unknown = array_diff( array_map( 'strval', array_keys( $values ) ), array_keys( $schema ) );
			if ( $unknown ) {
				return new WP_Error( 'spiral_mcp_bad_key', sprintf( 'Ajustes que no existen o no se pueden cambiar desde aquí: %s. Lee las claves con spiral-mcp/get-redirect-settings.', implode( ', ', $unknown ) ) );
			}
			$before = spiral_mcp_redirection_settings_values();
			$clean  = array();
			$risky  = array();
			foreach ( $values as $key => $value ) {
				list( $type, , $confirm ) = $schema[ $key ];
				switch ( $type ) {
					case 'boolean':
						if ( ! is_bool( $value ) && ! in_array( strtolower( (string) $value ), array( 'true', 'false', '1', '0' ), true ) ) {
							return new WP_Error( 'spiral_mcp_bad_value', sprintf( '"%s" debe ser true o false.', $key ) );
						}
						$value = is_bool( $value ) ? $value : in_array( strtolower( (string) $value ), array( 'true', '1' ), true );
						break;
					case 'integer':
						if ( ! is_numeric( $value ) ) {
							return new WP_Error( 'spiral_mcp_bad_value', sprintf( '"%s" debe ser un número entero.', $key ) );
						}
						$value = (int) $value;
						break;
					case 'array':
						$value = is_string( $value ) ? wp_parse_list( $value ) : (array) $value;
						$value = array_values( array_map( 'strval', $value ) );
						break;
					case 'enum':
						if ( ! in_array( (string) $value, spiral_mcp_redirection_setting_choices( $key ), true ) ) {
							return new WP_Error( 'spiral_mcp_bad_value', sprintf( '"%s" debe ser uno de: %s.', $key, implode( ', ', array_map( function ( $c ) {
								return '' === $c ? '""' : $c;
							}, spiral_mcp_redirection_setting_choices( $key ) ) ) ) );
						}
						$value = (string) $value;
						break;
					default:
						$value = sanitize_text_field( (string) $value );
				}
				if ( 'redirect_cache' === $key && ! in_array( $value, array( -1, 0, 1, 24, 168 ), true ) ) {
					return new WP_Error( 'spiral_mcp_bad_value', '"redirect_cache" debe ser -1, 0, 1, 24 o 168.' );
				}
				if ( 'monitor_post' === $key && $value && is_wp_error( spiral_mcp_redirection_check_group( $value ) ) ) {
					return spiral_mcp_redirection_check_group( $value );
				}
				if ( $confirm && $value !== $before[ $key ] ) {
					$risky[] = $key;
				}
				$clean[ $key ] = $value;
			}
			if ( $risky ) {
				$ok = spiral_mcp_require_confirm( $input, sprintf( 'cambiar %s (afecta a todas las URLs del sitio)', implode( ', ', $risky ) ) );
				if ( is_wp_error( $ok ) ) {
					return $ok;
				}
			}
			if ( isset( $clean['monitor_types'] ) && $clean['monitor_types'] && empty( $clean['monitor_post'] ) && empty( $before['monitor_post'] ) ) {
				// Sin grupo, el plugin vaciaría monitor_types: el de las automáticas por defecto.
				$clean['monitor_post'] = spiral_mcp_redirection_default_group();
			}
			$snapshot = spiral_mcp_snapshot_capture( 'redirection_settings', 'settings', 'update-redirect-settings' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			red_set_options( $clean );
			Red_Options::reset();
			$after   = spiral_mcp_redirection_settings_values();
			$changed = array();
			foreach ( $after as $key => $value ) {
				if ( $value !== $before[ $key ] ) {
					$changed[ $key ] = array( 'from' => $before[ $key ], 'to' => $value );
				}
			}
			$ignored = array();
			foreach ( $clean as $key => $value ) {
				if ( $after[ $key ] !== $value ) {
					$ignored[ $key ] = $after[ $key ];
				}
			}
			if ( ! $changed ) {
				spiral_mcp_redirection_drop_snapshot( $snapshot );
				$snapshot = null;
			} elseif ( array_intersect( array_keys( $changed ), array( 'https', 'preferred_domain', 'aliases', 'relocate' ) ) ) {
				spiral_mcp_redirection_purge( array( null ), 'spiral-mcp/update-redirect-settings' );
			}
			$out = array(
				'changed'     => (object) $changed,
				'snapshot_id' => $snapshot,
			);
			if ( $ignored ) {
				$out['adjusted'] = $ignored; // el plugin los guardó de otra forma (p. ej. tipos no válidos, límites)
			}
			return $out;
		},
		'meta'                => spiral_mcp_meta( false, false, true ),
	) );

	/* --- Redirecciones -------------------------------------------------- */

	spiral_mcp_register_ability( 'spiral-mcp/list-redirects', array(
		'label'               => 'Listar redirecciones',
		'description'         => 'Lista las redirecciones del plugin Redirection, 25 por página por defecto. Filtros: "search" (texto en el origen), "target" (texto en el destino), "title", "group_id", "enabled", "action" (url, error, nothing, random, pass), "match", "code" (301, 410…), "regex" y "unused" (sin visitas: "never", o sin visitas en "month" / "year"). Orden: "orderby" = id (por defecto, las más nuevas primero), source, hits, last_hit o position. Cada redirección trae id, source, target, code, action, match, action_data, regex, query, ignore_case, ignore_trailing, title, group_id, group, enabled, hits y last_hit. Para saber qué redirección se aplica a una URL concreta usa spiral-mcp/test-redirect.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'search'    => array( 'type' => 'string', 'description' => 'Texto en el origen.' ),
				'target'    => array( 'type' => 'string', 'description' => 'Texto en el destino.' ),
				'title'     => array( 'type' => 'string' ),
				'group_id'  => array( 'type' => 'integer' ),
				'enabled'   => array( 'type' => 'boolean' ),
				'action'    => array( 'type' => 'string', 'enum' => array( 'url', 'error', 'nothing', 'random', 'pass' ) ),
				'match'     => array( 'type' => 'string' ),
				'code'      => array( 'type' => 'integer' ),
				'regex'     => array( 'type' => 'boolean' ),
				'unused'    => array( 'type' => 'string', 'enum' => array( 'never', 'month', 'year' ) ),
				'orderby'   => array( 'type' => 'string', 'enum' => array( 'id', 'source', 'hits', 'last_hit', 'position' ) ),
				'order'     => array( 'type' => 'string', 'enum' => array( 'asc', 'desc' ) ),
				'page'      => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
				'per_page'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 200, 'default' => 25 ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input = array() ) {
			global $wpdb;
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$in    = (array) $input;
			$where = array( '1=1' );
			$like  = function ( $value ) use ( $wpdb ) {
				return '%' . $wpdb->esc_like( trim( (string) $value ) ) . '%';
			};
			if ( isset( $in['search'] ) && '' !== trim( (string) $in['search'] ) ) {
				$where[] = $wpdb->prepare( 'url LIKE %s', $like( $in['search'] ) );
			}
			if ( isset( $in['target'] ) && '' !== trim( (string) $in['target'] ) ) {
				$where[] = $wpdb->prepare( 'action_data LIKE %s', $like( $in['target'] ) );
			}
			if ( isset( $in['title'] ) && '' !== trim( (string) $in['title'] ) ) {
				$where[] = $wpdb->prepare( 'title LIKE %s', $like( $in['title'] ) );
			}
			if ( ! empty( $in['group_id'] ) ) {
				$where[] = $wpdb->prepare( 'group_id = %d', (int) $in['group_id'] );
			}
			if ( isset( $in['enabled'] ) ) {
				$where[] = $wpdb->prepare( 'status = %s', $in['enabled'] ? 'enabled' : 'disabled' );
			}
			if ( ! empty( $in['action'] ) ) {
				$where[] = $wpdb->prepare( 'action_type = %s', (string) $in['action'] );
			}
			if ( ! empty( $in['match'] ) ) {
				$where[] = $wpdb->prepare( 'match_type = %s', (string) $in['match'] );
			}
			if ( ! empty( $in['code'] ) ) {
				$where[] = $wpdb->prepare( 'action_code = %d', (int) $in['code'] );
			}
			if ( isset( $in['regex'] ) ) {
				$where[] = $in['regex'] ? 'regex = 1' : 'regex = 0';
			}
			if ( ! empty( $in['unused'] ) ) {
				$where[] = 'never' === $in['unused'] ? "last_access < '1970-01-01 00:00:01'" : ( 'month' === $in['unused'] ? 'last_access < DATE_SUB(NOW(), INTERVAL 1 MONTH)' : 'last_access < DATE_SUB(NOW(), INTERVAL 1 YEAR)' );
			}
			$columns  = array( 'id' => 'id', 'source' => 'url', 'hits' => 'last_count', 'last_hit' => 'last_access', 'position' => 'position' );
			$orderby  = $columns[ $in['orderby'] ?? 'id' ] ?? 'id';
			$order    = 'asc' === strtolower( (string) ( $in['order'] ?? ( 'id' === $orderby ? 'desc' : 'asc' ) ) ) ? 'ASC' : 'DESC';
			$per_page = max( 1, min( 200, (int) ( $in['per_page'] ?? 25 ) ) );
			$page     = max( 1, (int) ( $in['page'] ?? 1 ) );
			$sql      = implode( ' AND ', $where );
			$table    = spiral_mcp_redirection_table( 'items' );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$sql}" );
			$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$sql} ORDER BY {$orderby} {$order}, id DESC LIMIT %d, %d", ( $page - 1 ) * $per_page, $per_page ), ARRAY_A );
			// phpcs:enable
			return array(
				'total'       => $total,
				'page'        => $page,
				'total_pages' => (int) ceil( $total / $per_page ),
				'items'       => array_map( 'spiral_mcp_redirection_item', $rows ),
			);
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/get-redirect', array(
		'label'               => 'Leer una redirección',
		'description'         => 'Lee una redirección por su ID (de spiral-mcp/list-redirects): origen, destino, código, condición, opciones, grupo, estado, visitas y última visita.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'id' ),
			'properties' => array( 'id' => array( 'type' => 'integer' ) ),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input ) {
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$row = spiral_mcp_redirection_row( (int) ( (array) $input )['id'] );
			if ( ! $row ) {
				return new WP_Error( 'spiral_mcp_redirect_not_found', 'No existe esa redirección. Búscala con spiral-mcp/list-redirects.' );
			}
			return spiral_mcp_redirection_item( $row );
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/create-redirect', array(
		'label'               => 'Crear redirecciones',
		'description'         => 'Crea una redirección con el plugin Redirection (o hasta 100 con "items": [{source, target, …}], p. ej. al migrar URLs antiguas). Lo normal: {"source": "/pagina-antigua/", "target": "/pagina-nueva/"} = 301 permanente. Usa 302 mientras pruebas (el navegador guarda las 301) y 410 con "action": "error" para algo eliminado a propósito. Antes de crear mira si ya existe con spiral-mcp/list-redirects {"search"} (dos redirecciones del mismo origen: gana la de menor posición) y, tras crearla, si había 404 de esa URL, puedes borrarlos con spiral-mcp/clear-redirect-logs. No se puede redirigir /wp-admin/, /wp-login.php, /wp-json/ ni otras rutas de WordPress, y un origen que captura la portada o todo el sitio exige "confirm". Cada una guarda un snapshot "no existía" (restaurarlo la borra). Devuelve "created" (las redirecciones), "snapshot_id(s)" y "warnings" (p. ej. destino fuera del sitio). El lote se valida entero antes de crear nada: si una no vale, no se crea ninguna y el error dice cuál.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'log'                 => array(
			'type' => 'redirect',
			'id'   => function ( $input, $result ) {
				return is_array( $result ) ? implode( ',', wp_list_pluck( (array) ( $result['created'] ?? array() ), 'id' ) ) : '';
			},
			'purge' => false,
		),
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => $redirect_props + array(
				'items' => array( 'type' => 'array', 'maxItems' => 100, 'items' => array( 'type' => 'object', 'additionalProperties' => true ), 'description' => 'Varias redirecciones, cada una con los mismos campos (source, target, code…). Los campos de fuera de "items" valen para todas (p. ej. group_id o code).' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input = array() ) {
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$input  = (array) $input;
			$common = $input;
			unset( $common['items'] );
			$list = $input['items'] ?? null;
			if ( is_string( $list ) ) {
				$list = json_decode( $list, true );
			}
			$list = is_array( $list ) && $list ? array_slice( array_values( $list ), 0, 100 ) : array( array() );
			$created   = array();
			$snapshots = array();
			$warnings  = array();
			$sources   = array();
			$groups    = array();
			// Primero se valida todo el lote: si alguna no vale (ruta protegida, falta confirm…), no se crea ninguna.
			foreach ( $list as $n => $one ) {
				$check = spiral_mcp_redirection_details( array_merge( $common, (array) $one ) );
				if ( is_wp_error( $check ) ) {
					return new WP_Error( $check->get_error_code(), ( count( $list ) > 1 ? sprintf( 'items[%d]: ', $n ) : '' ) . $check->get_error_message() . ( count( $list ) > 1 ? ' No se ha creado ninguna.' : '' ) );
				}
			}
			foreach ( $list as $n => $one ) {
				$one     = array_merge( $common, (array) $one );
				$details = spiral_mcp_redirection_details( $one );
				$label   = count( $list ) > 1 ? sprintf( 'items[%d]: ', $n ) : '';
				if ( ! is_wp_error( $details ) ) {
					list( $details, $warn ) = $details;
					$details['enabled']     = ! array_key_exists( 'enabled', $one ) || (bool) $one['enabled'];
					$item                   = Red_Item::create( $details );
					if ( is_wp_error( $item ) ) {
						$details = new WP_Error( 'spiral_mcp_redirect_invalid', 'Redirection no acepta la redirección: ' . $item->get_error_message() . '. Revisa source, target, code y match.' );
					}
				}
				if ( is_wp_error( $details ) ) {
					if ( ! $created ) {
						return new WP_Error( $details->get_error_code(), $label . $details->get_error_message() );
					}
					$warnings[] = $label . $details->get_error_message() . ' (no se creó; las anteriores sí)';
					break;
				}
				$id       = $item->get_id();
				$snapshot = spiral_mcp_snapshot_take( 'redirect', (string) $id, null, 'create-redirect' );
				if ( ! is_wp_error( $snapshot ) ) {
					$snapshots[ $id ] = $snapshot;
				}
				foreach ( $warn as $w ) {
					$warnings[] = $label . $w;
				}
				$row       = spiral_mcp_redirection_row( $id );
				$created[] = spiral_mcp_redirection_item( (array) $row );
				$sources[] = ! empty( $row['regex'] ) ? null : $row['url'];
				$groups[]  = (int) $row['group_id'];
			}
			spiral_mcp_redirection_flush( $groups );
			spiral_mcp_redirection_purge( $sources, 'spiral-mcp/create-redirect' );
			$out = array( 'created' => $created );
			if ( 1 === count( $snapshots ) ) {
				$out['snapshot_id'] = reset( $snapshots );
			} else {
				$out['snapshot_ids'] = $snapshots;
			}
			if ( $warnings ) {
				$out['warnings'] = $warnings;
			}
			return $out;
		},
		'meta'                => spiral_mcp_meta( false, false, false ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/update-redirect', array(
		'label'               => 'Editar una redirección',
		'description'         => 'Cambia una redirección del plugin Redirection. Primero lee con spiral-mcp/get-redirect: envía "id" y solo los campos que cambian (los demás se conservan). "enabled" la activa o desactiva y "reset_hits": true pone a cero sus visitas. Mismas reglas que spiral-mcp/create-redirect (rutas protegidas, "confirm" para orígenes que capturan todo el sitio). Antes guarda un snapshot (snapshot_id, kind redirect) restaurable con spiral-mcp/restore-snapshot. Devuelve la redirección como queda.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'log'                 => array( 'type' => 'redirect', 'id' => 'id', 'purge' => false ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'id' ),
			'properties' => array( 'id' => array( 'type' => 'integer' ) ) + $redirect_props + array(
				'reset_hits' => array( 'type' => 'boolean', 'description' => 'true = poner a cero las visitas y la última visita.' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input ) {
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$in  = (array) $input;
			$id  = (int) $in['id'];
			$row = spiral_mcp_redirection_row( $id );
			if ( ! $row ) {
				return new WP_Error( 'spiral_mcp_redirect_not_found', 'No existe esa redirección. Búscala con spiral-mcp/list-redirects.' );
			}
			// También para enabled/reset_hits: en un grupo de Apache/Nginx el plugin reescribiría el archivo del servidor.
			$group = spiral_mcp_redirection_check_group( (int) $row['group_id'] );
			if ( is_wp_error( $group ) ) {
				return $group;
			}
			$fields =array_diff( array_keys( $in ), array( 'id', 'confirm', 'enabled', 'reset_hits' ) );
			if ( ! $fields && ! array_key_exists( 'enabled', $in ) && empty( $in['reset_hits'] ) ) {
				return new WP_Error( 'spiral_mcp_nothing', 'No hay nada que cambiar: envía algún campo (source, target, code, enabled…).' );
			}
			$warnings = array();
			$details  = null;
			if ( $fields ) {
				// Los cambios que no tocan el origen no vuelven a pedir confirm por un origen ya existente.
				$check_in = $in;
				if ( ! array_key_exists( 'source', $in ) && ! array_key_exists( 'regex', $in ) ) {
					$check_in['confirm'] = true;
				}
				$details = spiral_mcp_redirection_details( $check_in, spiral_mcp_redirection_base_details( $row ) );
				if ( is_wp_error( $details ) ) {
					return $details;
				}
				list( $details, $warnings ) = $details;
			}
			$snapshot = spiral_mcp_snapshot_capture( 'redirect', (string) $id, 'update-redirect' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			$item = Red_Item::get_by_id( $id );
			if ( $details ) {
				$details['hits']        = (int) $row['last_count'];
				$details['last_access'] = (string) $row['last_access'];
				$ok                     = $item->update( $details );
				if ( is_wp_error( $ok ) ) {
					spiral_mcp_redirection_drop_snapshot( $snapshot );
					return new WP_Error( 'spiral_mcp_redirect_invalid', 'Redirection no acepta el cambio: ' . $ok->get_error_message() . '.' );
				}
			}
			if ( array_key_exists( 'enabled', $in ) ) {
				$in['enabled'] ? $item->enable() : $item->disable();
			}
			if ( ! empty( $in['reset_hits'] ) ) {
				$item->reset();
			}
			$after = spiral_mcp_redirection_row( $id );
			spiral_mcp_redirection_flush( array( (int) $row['group_id'], (int) $after['group_id'] ) );
			spiral_mcp_redirection_purge( array( ! empty( $row['regex'] ) ? null : $row['url'], ! empty( $after['regex'] ) ? null : $after['url'] ), 'spiral-mcp/update-redirect' );
			$out = spiral_mcp_redirection_item( $after ) + array( 'snapshot_id' => $snapshot );
			if ( $warnings ) {
				$out['warnings'] = $warnings;
			}
			return $out;
		},
		'meta'                => spiral_mcp_meta( false, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/delete-redirect', array(
		'label'               => 'Borrar redirecciones',
		'description'         => 'Borra redirecciones del plugin Redirection por ID ("id" o "ids", hasta 100). La URL antigua vuelve a dar lo que dé WordPress (normalmente un 404). Para dejarla de aplicar sin perderla, mejor spiral-mcp/update-redirect {"enabled": false}. Exige "confirm": true. Antes guarda un snapshot de cada una (snapshot_id / snapshot_ids) restaurable con spiral-mcp/restore-snapshot.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'log'                 => array(
			'type'  => 'redirect',
			'id'    => function ( $input ) {
				return implode( ',', spiral_mcp_redirection_input_ids( (array) $input ) );
			},
			'purge' => false,
		),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'confirm' ),
			'properties' => array(
				'id'      => array( 'type' => 'integer' ),
				'ids'     => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'maxItems' => 100 ),
				'confirm' => array( 'type' => 'boolean', 'description' => 'Debe ser true.' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input ) {
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$confirm = spiral_mcp_require_confirm( $input, 'borrar redirecciones' );
			if ( is_wp_error( $confirm ) ) {
				return $confirm;
			}
			$ids = spiral_mcp_redirection_input_ids( (array) $input );
			if ( ! $ids ) {
				return new WP_Error( 'spiral_mcp_nothing', 'Envía "id" o "ids" con las redirecciones a borrar.' );
			}
			$rows = array();
			foreach ( $ids as $id ) {
				$row = spiral_mcp_redirection_row( $id );
				if ( ! $row ) {
					return new WP_Error( 'spiral_mcp_redirect_not_found', sprintf( 'No existe la redirección %d; no se ha borrado ninguna.', $id ) );
				}
				$group = spiral_mcp_redirection_check_group( (int) $row['group_id'] );
				if ( is_wp_error( $group ) ) {
					return $group;
				}
				$rows[ $id ] = $row;
			}
			$snapshots = array();
			$sources   = array();
			foreach ( $rows as $id => $row ) {
				$snapshot = spiral_mcp_snapshot_capture( 'redirect', (string) $id, 'delete-redirect' );
				if ( is_wp_error( $snapshot ) ) {
					return $snapshot;
				}
				$snapshots[ $id ] = $snapshot;
				$item             = Red_Item::get_by_id( $id );
				if ( $item ) {
					$item->delete();
				}
				$sources[] = ! empty( $row['regex'] ) ? null : $row['url'];
			}
			spiral_mcp_redirection_flush( wp_list_pluck( $rows, 'group_id' ) );
			spiral_mcp_redirection_purge( $sources, 'spiral-mcp/delete-redirect' );
			$out = array( 'deleted' => array_keys( $rows ) );
			if ( 1 === count( $snapshots ) ) {
				$out['snapshot_id'] = reset( $snapshots );
			} else {
				$out['snapshot_ids'] = $snapshots;
			}
			return $out;
		},
		'meta'                => spiral_mcp_meta( false, true, false ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/test-redirect', array(
		'label'               => 'Probar qué redirección se aplica a una URL',
		'description'         => 'Dice qué haría el plugin Redirection con una URL del sitio, sin visitarla ni contar visitas: qué redirecciones activas coinciden (en el orden en que se evalúan), cuál se aplica, con qué código y a qué destino (con los $1… de una regex ya sustituidos). Úsalo tras crear o cambiar redirecciones y para entender un bucle o una redirección inesperada. Las condiciones que dependen de quien visita (login, rol, cookie, IP, idioma, referrer, agente) se evalúan como si visitara el agente: lo indica "depends_on_visitor". No ve las redirecciones de WordPress ni de otros plugins: para eso, spiral-mcp/inspect-page.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'url' ),
			'properties' => array(
				'url' => array( 'type' => 'string', 'description' => 'Ruta relativa ("/pagina-antigua/?a=1") o URL completa del sitio.' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input ) {
			global $wp_filter;
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$url  = trim( (string) ( (array) $input )['url'] );
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( is_string( $host ) && spiral_mcp_redirection_external( $url ) ) {
				return new WP_Error( 'spiral_mcp_redirect_bad_url', 'La URL no es de este sitio: pasa una ruta relativa como "/pagina-antigua/".' );
			}
			if ( $host ) {
				$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
				$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
				$url   = ( '' === $path ? '/' : $path ) . ( '' !== $query ? '?' . $query : '' );
			}
			if ( '/' !== substr( $url, 0, 1 ) ) {
				$url = '/' . $url;
			}
			$decoded = rawurldecode( $url );
			// get_match() dispara redirection_visit (registro y contador): se silencia durante la prueba.
			$saved = $wp_filter['redirection_visit'] ?? null;
			unset( $wp_filter['redirection_visit'] );
			$matches = array();
			$applied = null;
			try {
				foreach ( Red_Item::get_for_url( $decoded ) as $item ) {
					$row = spiral_mcp_redirection_row( $item->get_id() );
					if ( ! $row ) {
						continue;
					}
					$group = spiral_mcp_redirection_group_row( (int) $row['group_id'] );
					if ( $group && 'enabled' !== ( $group['status'] ?? 'enabled' ) ) {
						continue;
					}
					$action = $item->get_match( $decoded, $url );
					if ( false === $action ) {
						continue;
					}
					$entry = array(
						'redirect'           => spiral_mcp_redirection_item( $row ),
						'code'               => (int) $action->get_code(),
						'target'             => method_exists( $action, 'get_target' ) ? $action->get_target() : null,
						'depends_on_visitor' => 'url' !== $item->get_match_type(),
					);
					// Como el plugin: se aplica la primera que coincide ("nothing" también corta la búsqueda).
					$applied = $entry;
					break;
				}
				$kinds = array( 'url' => 'redirect', 'random' => 'redirect', 'pass' => 'pass', 'error' => 'error', 'nothing' => 'nothing' );
				$out   = array(
					'url'      => $url,
					'result'   => $applied ? ( $kinds[ $applied['redirect']['action'] ] ?? $applied['redirect']['action'] ) : 'none',
					'applied'  => $applied,
					'warnings' => array(),
				);
				if ( $applied && is_string( $applied['target'] ) && '' !== $applied['target'] && ! spiral_mcp_redirection_external( $applied['target'] ) ) {
					// ¿El destino vuelve a redirigir? (cadena o bucle)
					$next_path = rawurldecode( (string) wp_parse_url( $applied['target'], PHP_URL_PATH ) );
					foreach ( Red_Item::get_for_url( '' === $next_path ? '/' : $next_path ) as $n ) {
						if ( $n->get_id() === $applied['redirect']['id'] && ! $n->is_regex() ) {
							continue;
						}
						if ( 'url' === $n->get_action_type() && false !== $n->get_match( '' === $next_path ? '/' : $next_path ) ) {
							$loop                = $n->get_id() === $applied['redirect']['id'];
							$out['warnings'][] = $loop
								? sprintf( 'Bucle: el destino %s vuelve a coincidir con la misma redirección %d.', $applied['target'], $n->get_id() )
								: sprintf( 'Cadena: el destino %s vuelve a redirigir (redirección %d). Mejor que el origen apunte directamente al destino final.', $applied['target'], $n->get_id() );
							break;
						}
					}
				}
			} finally {
				if ( null !== $saved ) {
					$wp_filter['redirection_visit'] = $saved; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				}
			}
			if ( ! $out['warnings'] ) {
				unset( $out['warnings'] );
			}
			return $out;
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	/* --- Grupos -------------------------------------------------------- */

	spiral_mcp_register_ability( 'spiral-mcp/list-redirect-groups', array(
		'label'               => 'Listar los grupos de redirecciones',
		'description'         => 'Grupos del plugin Redirection, con cuántas redirecciones tienen (activas), sus visitas, si están activos y su módulo (wordpress = las aplica WordPress; apache / nginx = se escriben en un archivo del servidor y Spiral no las edita). Un grupo desactivado desactiva todas sus redirecciones.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'input_schema'        => array( 'type' => 'object', 'properties' => new stdClass() ),
		'permission_callback' => $can,
		'execute_callback'    => function () {
			global $wpdb;
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$rows = (array) $wpdb->get_results( 'SELECT * FROM ' . spiral_mcp_redirection_table( 'groups' ) . ' ORDER BY module_id, position, id', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$opts = Red_Options::get();
			return array(
				'groups'         => array_map( 'spiral_mcp_redirection_group', $rows ),
				'default_group'  => spiral_mcp_redirection_default_group(),
				'monitor_group'  => (int) ( $opts['monitor_post'] ?? 0 ),
			);
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/create-redirect-group', array(
		'label'               => 'Crear un grupo de redirecciones',
		'description'         => 'Crea un grupo de redirecciones (módulo WordPress) para ordenarlas, p. ej. "Migración 2026". Nombre de 50 caracteres como máximo. Guarda un snapshot "no existía" (restaurarlo borra el grupo y lo que tenga). Devuelve el grupo.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'log'                 => array(
			'type'  => 'redirect_group',
			'id'    => function ( $input, $result ) {
				return is_array( $result ) ? (string) ( $result['id'] ?? '' ) : '';
			},
			'purge' => false,
		),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'name' ),
			'properties' => array(
				'name'    => array( 'type' => 'string', 'maxLength' => 50 ),
				'enabled' => array( 'type' => 'boolean', 'default' => true ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input ) {
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$in    = (array) $input;
			$group = Red_Group::create( (string) $in['name'], 1, ! array_key_exists( 'enabled', $in ) || (bool) $in['enabled'] );
			if ( ! $group ) {
				return new WP_Error( 'spiral_mcp_redirect_group_invalid', 'No se pudo crear el grupo: el nombre está vacío o no es válido.' );
			}
			$snapshot = spiral_mcp_snapshot_take( 'redirect_group', (string) $group->get_id(), null, 'create-redirect-group' );
			spiral_mcp_redirection_group_name( 'reset' );
			return spiral_mcp_redirection_group( spiral_mcp_redirection_group_row( $group->get_id() ) ) + array( 'snapshot_id' => is_wp_error( $snapshot ) ? null : $snapshot );
		},
		'meta'                => spiral_mcp_meta( false, false, false ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/update-redirect-group', array(
		'label'               => 'Editar un grupo de redirecciones',
		'description'         => 'Renombra un grupo (módulo WordPress) o lo activa / desactiva con "enabled". Ojo: como en el plugin, activar o desactivar el grupo activa o desactiva TODAS sus redirecciones (se pierde qué estaban desactivadas a mano; el snapshot lo conserva). Antes guarda un snapshot del grupo con sus redirecciones (snapshot_id, kind redirect_group) restaurable con spiral-mcp/restore-snapshot.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'log'                 => array( 'type' => 'redirect_group', 'id' => 'id', 'purge' => false ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'id' ),
			'properties' => array(
				'id'      => array( 'type' => 'integer' ),
				'name'    => array( 'type' => 'string', 'maxLength' => 50 ),
				'enabled' => array( 'type' => 'boolean' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input ) {
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$in    = (array) $input;
			$id    = (int) $in['id'];
			$check = spiral_mcp_redirection_check_group( $id );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			if ( ! isset( $in['name'] ) && ! array_key_exists( 'enabled', $in ) ) {
				return new WP_Error( 'spiral_mcp_nothing', 'Envía "name" o "enabled".' );
			}
			$snapshot = spiral_mcp_snapshot_capture( 'redirect_group', (string) $id, 'update-redirect-group' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			$group = Red_Group::get( $id, true );
			if ( isset( $in['name'] ) ) {
				if ( '' === trim( wp_strip_all_tags( (string) $in['name'] ) ) ) {
					spiral_mcp_redirection_drop_snapshot( $snapshot );
					return new WP_Error( 'spiral_mcp_redirect_group_invalid', 'El nombre del grupo no puede quedar vacío.' );
				}
				$group->update( array( 'name' => (string) $in['name'], 'moduleId' => 1 ) );
			}
			if ( array_key_exists( 'enabled', $in ) ) {
				$in['enabled'] ? $group->enable() : $group->disable();
				spiral_mcp_redirection_purge( array( null ), 'spiral-mcp/update-redirect-group' );
			}
			spiral_mcp_redirection_flush( array( $id ) );
			return spiral_mcp_redirection_group( spiral_mcp_redirection_group_row( $id ) ) + array( 'snapshot_id' => $snapshot );
		},
		'meta'                => spiral_mcp_meta( false, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/delete-redirect-group', array(
		'label'               => 'Borrar un grupo de redirecciones',
		'description'         => 'Borra un grupo del plugin Redirection Y TODAS SUS REDIRECCIONES (como el plugin; si era el último grupo, el plugin crea uno vacío "Redirections"). Para conservar las redirecciones, muévelas antes a otro grupo con spiral-mcp/update-redirect {"group_id"}. No se puede borrar el grupo de las redirecciones automáticas (ajuste monitor_post) sin cambiar antes ese ajuste. Exige "confirm": true. Antes guarda un snapshot del grupo con sus redirecciones (snapshot_id) restaurable con spiral-mcp/restore-snapshot.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'log'                 => array( 'type' => 'redirect_group', 'id' => 'id', 'purge' => false ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'id', 'confirm' ),
			'properties' => array(
				'id'      => array( 'type' => 'integer' ),
				'confirm' => array( 'type' => 'boolean', 'description' => 'Debe ser true.' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input ) {
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$in = (array) $input;
			$id = (int) $in['id'];
			$check = spiral_mcp_redirection_check_group( $id );
			if ( is_wp_error( $check ) ) {
				return $check;
			}
			$opts = Red_Options::get();
			if ( ! empty( $opts['monitor_types'] ) && (int) $opts['monitor_post'] === $id ) {
				return new WP_Error( 'spiral_mcp_redirect_group_locked', 'Es el grupo donde el plugin guarda las redirecciones automáticas (ajuste monitor_post). Cambia antes ese ajuste con spiral-mcp/update-redirect-settings.' );
			}
			$group = spiral_mcp_redirection_group( spiral_mcp_redirection_group_row( $id ) );
			$confirm = spiral_mcp_require_confirm( $in, sprintf( 'borrar el grupo "%s" y sus %d redirecciones', $group['name'], $group['redirects'] ) );
			if ( is_wp_error( $confirm ) ) {
				return $confirm;
			}
			$snapshot = spiral_mcp_snapshot_capture( 'redirect_group', (string) $id, 'delete-redirect-group' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			Red_Group::get( $id, true )->delete();
			spiral_mcp_redirection_flush( array() );
			spiral_mcp_redirection_purge( array( null ), 'spiral-mcp/delete-redirect-group' );
			return array( 'deleted' => $id, 'redirects_deleted' => $group['redirects'], 'snapshot_id' => $snapshot );
		},
		'meta'                => spiral_mcp_meta( false, true, true ),
	) );

	/* --- Registros (404 y redirecciones) -------------------------------- */

	$log_props = array(
		'search'   => array( 'type' => 'string', 'description' => 'Texto en la URL pedida.' ),
		'ip'       => array( 'type' => 'string' ),
		'referrer' => array( 'type' => 'string', 'description' => 'Texto en la página de procedencia.' ),
		'agent'    => array( 'type' => 'string', 'description' => 'Texto en el navegador (user agent).' ),
		'group_by' => array( 'type' => 'string', 'enum' => array( 'url', 'ip', 'agent' ), 'description' => 'Agrupa y cuenta (las más repetidas primero): {count, url|ip|agent}.' ),
		'page'     => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
		'per_page' => array( 'type' => 'integer', 'minimum' => 5, 'maximum' => 200, 'default' => 25 ),
	);
	$log_query = function ( array $in, $class ) {
		$filter = array();
		foreach ( array( 'search' => 'url', 'ip' => 'ip', 'referrer' => 'referrer', 'agent' => 'agent', 'target' => 'target' ) as $from => $to ) {
			if ( isset( $in[ $from ] ) && '' !== trim( (string) $in[ $from ] ) ) {
				$filter[ $to ] = (string) $in[ $from ];
			}
		}
		$params = array(
			'filterBy'  => $filter,
			'page'      => max( 0, (int) ( $in['page'] ?? 1 ) - 1 ),
			'per_page'  => max( 5, min( 200, (int) ( $in['per_page'] ?? 25 ) ) ),
			'direction' => 'desc',
		);
		$result = ! empty( $in['group_by'] ) ? $class::get_grouped( (string) $in['group_by'], $params ) : $class::get_filtered( $params );
		$items  = array();
		$dates  = array();
		if ( empty( $in['group_by'] ) && $result['items'] ) {
			// La fecha del modelo viene sin hora y en el formato del sitio: se lee la columna (hora local) y se pasa a UTC.
			global $wpdb;
			$table = $wpdb->prefix . ( 'Red_404_Log' === $class ? 'redirection_404' : 'redirection_logs' );
			$ids   = implode( ',', array_map( 'intval', wp_list_pluck( (array) $result['items'], 'id' ) ) );
			$dates = (array) $wpdb->get_results( "SELECT id, created FROM {$table} WHERE id IN ({$ids})", OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		}
		foreach ( (array) $result['items'] as $row ) {
			$row = (array) $row;
			if ( ! empty( $in['group_by'] ) ) {
				$items[] = array( 'count' => (int) $row['count'], $in['group_by'] => (string) ( $row[ $in['group_by'] ] ?? '' ) );
				continue;
			}
			unset( $row['created_time'] );
			if ( isset( $dates[ $row['id'] ] ) ) {
				$row['created'] = spiral_mcp_utc_date( get_gmt_from_date( $dates[ $row['id'] ]->created ) );
			}
			$items[] = $row;
		}
		return array(
			'total'       => (int) $result['total'],
			'page'        => $params['page'] + 1,
			'total_pages' => (int) ceil( (int) $result['total'] / $params['per_page'] ),
			'items'       => $items,
		);
	};

	spiral_mcp_register_ability( 'spiral-mcp/list-404-errors', array(
		'label'               => 'Listar los errores 404',
		'description'         => 'Registro de errores 404 del plugin Redirection (URLs que alguien pidió y no existen), las más recientes primero; con "group_by": "url" agrupa por URL y cuenta las veces (lo útil para decidir qué redirigir). Cada entrada: id, created, url, referrer, agent, ip, domain, http_code, request_method. Para arreglar una: spiral-mcp/create-redirect {"source": <url>, "target": …} y luego spiral-mcp/clear-redirect-logs {"log": "404", "url": <url>}. Si sale vacío, mira expire_404 en spiral-mcp/get-redirect-settings (-1 = no se registra).',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'input_schema'        => array( 'type' => 'object', 'properties' => $log_props ),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input = array() ) use ( $log_query ) {
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			return $log_query( (array) $input, 'Red_404_Log' );
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/list-redirect-log', array(
		'label'               => 'Listar el registro de redirecciones',
		'description'         => 'Registro de redirecciones hechas (por el plugin Redirection y, con el ajuste log_external, por WordPress y otros plugins), las más recientes primero. Cada entrada: id, created, url (pedida), sent_to (destino), http_code, redirection_id (la redirección del plugin; 0 = otra), redirect_by, referrer, agent, ip. "target" filtra por destino; "group_by" agrupa por url, ip o agent.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => $log_props + array( 'target' => array( 'type' => 'string', 'description' => 'Texto en el destino.' ) ),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input = array() ) use ( $log_query ) {
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			return $log_query( (array) $input, 'Red_Redirect_Log' );
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/clear-redirect-logs', array(
		'label'               => 'Borrar entradas de los registros',
		'description'         => 'Borra entradas del registro de 404 ("log": "404") o de redirecciones ("log": "redirect") del plugin Redirection: por "ids", todas las de una URL exacta ("url", lo normal tras crear la redirección que la arregla) o todas ("all": true). Los registros no tienen snapshot: es irreversible. Exige "confirm": true. Devuelve cuántas se borraron.',
		'category'            => 'spiral-mcp-redirects',
		'group'               => 'settings',
		'log'                 => array(
			'type'  => 'redirection_log',
			'id'    => function ( $input ) {
				$in = (array) $input;
				return ( $in['log'] ?? '' ) . ':' . ( ! empty( $in['all'] ) ? 'all' : ( $in['url'] ?? implode( ',', spiral_mcp_redirection_input_ids( $in ) ) ) );
			},
			'purge' => false,
		),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'log', 'confirm' ),
			'properties' => array(
				'log'     => array( 'type' => 'string', 'enum' => array( '404', 'redirect' ) ),
				'ids'     => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ), 'maxItems' => 100 ),
				'url'     => array( 'type' => 'string', 'description' => 'URL exacta tal como sale en el registro ("/pagina-antigua/").' ),
				'all'     => array( 'type' => 'boolean', 'description' => 'true = vaciar el registro entero.' ),
				'confirm' => array( 'type' => 'boolean', 'description' => 'Debe ser true.' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input ) {
			global $wpdb;
			$ready = spiral_mcp_redirection_ready();
			if ( is_wp_error( $ready ) ) {
				return $ready;
			}
			$in      = (array) $input;
			$confirm = spiral_mcp_require_confirm( $in, 'borrar entradas del registro' );
			if ( is_wp_error( $confirm ) ) {
				return $confirm;
			}
			$table = spiral_mcp_redirection_table( '404' === (string) $in['log'] ? '404' : 'logs' );
			$ids   = spiral_mcp_redirection_input_ids( $in );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			if ( ! empty( $in['all'] ) ) {
				$deleted = $wpdb->query( "DELETE FROM {$table}" );
			} elseif ( isset( $in['url'] ) && '' !== (string) $in['url'] ) {
				$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE url = %s", (string) $in['url'] ) );
			} elseif ( $ids ) {
				$deleted = $wpdb->query( "DELETE FROM {$table} WHERE id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')' );
			} else {
				return new WP_Error( 'spiral_mcp_nothing', 'Indica qué borrar: "ids", "url" o "all": true.' );
			}
			// phpcs:enable
			return array( 'log' => (string) $in['log'], 'deleted' => (int) $deleted );
		},
		'meta'                => spiral_mcp_meta( false, true, false ),
	) );
}, 20 );
