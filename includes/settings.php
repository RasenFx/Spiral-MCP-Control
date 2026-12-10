<?php
/**
 * Ajustes del sitio: identidad (nombre, descripción corta, icono), portada, zona horaria
 * y enlaces permanentes. Grupo de permisos "settings".
 *
 * @package Spiral_MCP_Control
 */

defined( 'ABSPATH' ) || exit;

/** Opciones que se pueden leer y cambiar. */
function spiral_mcp_site_settings_keys() {
	return array( 'blogname', 'blogdescription', 'show_on_front', 'page_on_front', 'page_for_posts', 'site_icon', 'timezone_string', 'blog_public' );
}

/** Ajustes actuales, con datos de ayuda (títulos de las páginas, URL del icono). */
function spiral_mcp_site_settings_out() {
	$out = array();
	foreach ( spiral_mcp_site_settings_keys() as $key ) {
		$out[ $key ] = get_option( $key );
	}
	$out['page_on_front']  = (int) $out['page_on_front'];
	$out['page_for_posts'] = (int) $out['page_for_posts'];
	$out['site_icon']      = (int) $out['site_icon'];
	$out['pages']          = array(
		'page_on_front'  => $out['page_on_front'] ? get_the_title( $out['page_on_front'] ) : null,
		'page_for_posts' => $out['page_for_posts'] ? get_the_title( $out['page_for_posts'] ) : null,
	);
	$out['site_icon_url']  = $out['site_icon'] ? get_site_icon_url() : null;
	// La opción guarda "1" o "0": false = el sitio pide a los buscadores que no lo indexen.
	$out['blog_public'] = (bool) $out['blog_public'];
	// Solo lectura: zona efectiva (también si se fijó con un desfase UTC) y hora local.
	$out['timezone']    = wp_timezone_string();
	$out['local_time']  = current_time( 'Y-m-d\TH:i:sP' );
	return $out;
}

/* -------------------------------------------------------------------------
 * Enlaces permanentes
 *
 * WP_Rewrite::set_permalink_structure() llama a init(), que vacía las reglas
 * que los plugins añadieron en esta petición (entre ellas las de /wp-json/).
 * Por eso wp-admin guarda, redirige y regenera en la petición siguiente. Aquí
 * se hace igual: tras un cambio se escribe el .htaccess, se borran las reglas
 * guardadas y se deja la opción spiral_mcp_flush_rewrite para regenerarlas,
 * ya completas, en la siguiente petición.
 * ---------------------------------------------------------------------- */

/** Etiquetas que admite una estructura de enlaces permanentes. */
function spiral_mcp_permalink_tags() {
	return array( '%year%', '%monthnum%', '%day%', '%hour%', '%minute%', '%second%', '%post_id%', '%postname%', '%category%', '%author%' );
}

/** Carga las funciones de wp-admin que escriben el .htaccess (flush_rewrite_rules solo lo escribe si existen). */
function spiral_mcp_permalink_admin_includes() {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	require_once ABSPATH . 'wp-admin/includes/misc.php';
}

/** Prefijo "/blog" de la estructura en el sitio principal de un multisitio por subdirectorios. */
function spiral_mcp_permalink_blog_prefix() {
	return is_multisite() && ! is_subdomain_install() && is_main_site() && 0 === strpos( (string) get_option( 'permalink_structure' ), '/blog/' ) ? '/blog' : '';
}

/** Valida y normaliza una estructura como la pantalla Ajustes > Enlaces permanentes. Devuelve el texto o WP_Error. */
function spiral_mcp_permalink_normalize( $structure ) {
	$structure = trim( (string) $structure );
	if ( '' === $structure ) {
		return '';
	}
	if ( preg_match( '/[\s<>"\'?&\\\\]/', $structure ) ) {
		return new WP_Error( 'spiral_mcp_bad_permalink', '"structure" solo admite barras, texto fijo y etiquetas, p. ej. "/%postname%/".' );
	}
	preg_match_all( '/%[^\/%]*%/', $structure, $m );
	$unknown = array_diff( $m[0], spiral_mcp_permalink_tags() );
	if ( $unknown || substr_count( $structure, '%' ) !== 2 * count( $m[0] ) ) {
		return new WP_Error( 'spiral_mcp_bad_permalink', sprintf( 'Etiqueta no válida en "structure"%s. Las que existen: %s.', $unknown ? ' (' . implode( ', ', $unknown ) . ')' : '', implode( ', ', spiral_mcp_permalink_tags() ) ) );
	}
	if ( ! array_intersect( array( '%postname%', '%post_id%' ), $m[0] ) ) {
		return new WP_Error( 'spiral_mcp_bad_permalink', '"structure" debe incluir %postname% o %post_id%: sin una de las dos, dos entradas podrían compartir URL.' );
	}
	spiral_mcp_permalink_admin_includes();
	$prefix      = got_url_rewrite() ? '' : '/index.php';
	$blog_prefix = spiral_mcp_permalink_blog_prefix();
	$structure   = preg_replace( '#/+#', '/', '/' . str_replace( '#', '', $structure ) );
	if ( $blog_prefix && 0 === strpos( $structure, '/blog/' ) ) {
		$structure = substr( $structure, 5 );
	}
	if ( $prefix && $blog_prefix ) {
		$structure = $prefix . preg_replace( '#^/?index\.php#', '', $structure );
	} elseif ( $prefix && 0 !== strpos( $structure, '/index.php/' ) ) {
		$structure = $prefix . $structure;
	} else {
		$structure = $blog_prefix . $structure;
	}
	return (string) sanitize_option( 'permalink_structure', $structure );
}

/** Normaliza una base de categorías o etiquetas ("" = la de WordPress). Devuelve el texto o WP_Error. */
function spiral_mcp_permalink_base( $key, $value ) {
	$value = trim( (string) $value );
	if ( '' === $value ) {
		return '';
	}
	if ( ! preg_match( '#^/?[\p{L}\p{N}_\-]+(/[\p{L}\p{N}_\-]+)*/?$#u', $value ) ) {
		return new WP_Error( 'spiral_mcp_bad_permalink', sprintf( '"%s" debe ser un texto de URL sin espacios ni símbolos, p. ej. "temas".', $key ) );
	}
	$value = spiral_mcp_permalink_blog_prefix() . preg_replace( '#/+#', '/', '/' . $value );
	return untrailingslashit( (string) sanitize_option( $key, $value ) );
}

/** Estado de los enlaces permanentes y del servidor. */
function spiral_mcp_permalinks_out() {
	global $wp_rewrite, $is_apache, $is_nginx, $is_IIS, $is_caddy;
	spiral_mcp_permalink_admin_includes();
	$structure = (string) get_option( 'permalink_structure' );
	$server    = $is_nginx ? 'nginx' : ( $is_apache ? 'apache' : ( $is_IIS ? 'iis' : ( ! empty( $is_caddy ) ? 'caddy' : 'other' ) ) );
	$home      = get_home_path();
	$htaccess  = 'apache' !== $server ? null : ( is_writable( $home . '.htaccess' ) || ( ! file_exists( $home . '.htaccess' ) && is_writable( $home ) ) );
	$latest    = get_posts( array( 'numberposts' => 1, 'post_status' => 'publish', 'suppress_filters' => true ) );
	$rules     = get_option( 'rewrite_rules' );
	return array(
		'structure'         => $structure,
		'pretty'            => '' !== $structure,
		'uses_index_php'    => (bool) $wp_rewrite->using_index_permalinks(),
		'category_base'     => (string) get_option( 'category_base' ),
		'tag_base'          => (string) get_option( 'tag_base' ),
		'tags'              => spiral_mcp_permalink_tags(),
		'server'            => $server,
		'htaccess_writable' => $htaccess,
		'rules'             => is_array( $rules ) ? count( $rules ) : 0,
		'pending_flush'     => (bool) get_option( 'spiral_mcp_flush_rewrite' ),
		'example'           => $latest ? wp_make_link_relative( (string) get_permalink( $latest[0] ) ) : null,
		'rest_url'          => wp_make_link_relative( rest_url() ),
	);
}

/** Guarda estructura y bases (null = no tocar). Devuelve true si algo cambió. */
function spiral_mcp_permalinks_write( $structure, $category_base, $tag_base ) {
	global $wp_rewrite;
	$changed = false;
	if ( null !== $structure && (string) get_option( 'permalink_structure' ) !== $structure ) {
		$wp_rewrite->set_permalink_structure( $structure );
		$changed = true;
	}
	if ( null !== $category_base && (string) get_option( 'category_base' ) !== $category_base ) {
		$wp_rewrite->set_category_base( $category_base );
		$changed = true;
	}
	if ( null !== $tag_base && (string) get_option( 'tag_base' ) !== $tag_base ) {
		$wp_rewrite->set_tag_base( $tag_base );
		$changed = true;
	}
	return $changed;
}

/**
 * Regenera las reglas. Tras un cambio ($changed) solo se escribe el .htaccess y se deja el resto
 * para la petición siguiente (ver la cabecera de esta sección); sin cambios, se regenera aquí.
 */
function spiral_mcp_permalinks_flush( $changed ) {
	spiral_mcp_permalink_admin_includes();
	if ( ! $changed ) {
		flush_rewrite_rules();
		return;
	}
	if ( apply_filters( 'flush_rewrite_rules_hard', true ) ) {
		save_mod_rewrite_rules();
		if ( function_exists( 'iis7_save_url_rewrite_rules' ) ) {
			iis7_save_url_rewrite_rules();
		}
	}
	delete_option( 'rewrite_rules' );
	update_option( 'spiral_mcp_flush_rewrite', 1, true );
}

// Regeneración pendiente de un cambio hecho en la petición anterior, ya con todas las reglas registradas.
add_action( 'wp_loaded', function () {
	if ( ! get_option( 'spiral_mcp_flush_rewrite' ) ) {
		return;
	}
	delete_option( 'spiral_mcp_flush_rewrite' );
	spiral_mcp_permalink_admin_includes();
	flush_rewrite_rules();
}, 99 );

/** Avisos sobre el servidor tras guardar. */
function spiral_mcp_permalinks_warnings( array $out ) {
	$warnings = array();
	if ( $out['pretty'] && 'apache' === $out['server'] && false === $out['htaccess_writable'] && ! $out['uses_index_php'] ) {
		$warnings[] = 'WordPress no puede escribir el .htaccess: las URLs nuevas darán 404 hasta que alguien con acceso al servidor añada las reglas de WordPress (Ajustes > Enlaces permanentes las muestra).';
	}
	if ( $out['pretty'] && 'nginx' === $out['server'] ) {
		$warnings[] = 'El servidor es nginx: las URLs solo funcionan si su configuración tiene try_files $uri $uri/ /index.php?$args; (no se puede comprobar ni cambiar desde WordPress).';
	}
	if ( $out['uses_index_php'] ) {
		$warnings[] = 'El servidor no reescribe URLs: los enlaces llevan /index.php/ delante.';
	}
	return $warnings;
}


/* -------------------------------------------------------------------------
 * Snapshots: opciones (ref = nombres separados por comas)
 * ---------------------------------------------------------------------- */

add_filter( 'spiral_mcp_snapshot_kinds', function ( $kinds ) {
	$kinds['option'] = array(
		'group'   => 'settings',
		'cap'     => 'edit_theme_options',
		'capture' => function ( $ref ) {
			$out = array();
			foreach ( array_filter( explode( ',', (string) $ref ) ) as $name ) {
				$out[ $name ] = get_option( $name, null );
			}
			return $out;
		},
		'restore' => function ( $ref, $data ) {
			foreach ( (array) $data as $name => $value ) {
				// Solo se restauran las opciones de la lista blanca.
				if ( ! in_array( $name, spiral_mcp_site_settings_keys(), true ) ) {
					continue;
				}
				if ( null === $value ) {
					delete_option( $name );
				} else {
					update_option( $name, $value );
				}
			}
			return true;
		},
	);
	$kinds['permalinks'] = array(
		'group'   => 'settings',
		'cap'     => 'edit_theme_options',
		'capture' => function () {
			return array(
				'permalink_structure' => (string) get_option( 'permalink_structure' ),
				'category_base'       => (string) get_option( 'category_base' ),
				'tag_base'            => (string) get_option( 'tag_base' ),
			);
		},
		'restore' => function ( $ref, $data ) {
			$data = (array) $data;
			spiral_mcp_permalinks_flush( spiral_mcp_permalinks_write( (string) ( $data['permalink_structure'] ?? '' ), (string) ( $data['category_base'] ?? '' ), (string) ( $data['tag_base'] ?? '' ) ) );
			return true;
		},
	);
	return $kinds;
} );

/* -------------------------------------------------------------------------
 * Categoría
 * ---------------------------------------------------------------------- */

add_action( 'wp_abilities_api_categories_init', function () {
	wp_register_ability_category( 'spiral-mcp-settings', array(
		'label'       => 'Ajustes Spiral-MCP',
		'description' => 'Ajustes generales del sitio: identidad, portada, zona horaria y enlaces permanentes.',
	) );
} );

/* -------------------------------------------------------------------------
 * Abilities
 * ---------------------------------------------------------------------- */

add_action( 'wp_abilities_api_init', function () {

	// Son los ajustes de "Identidad del sitio" y "Ajustes de la página de inicio" del Personalizador.
	$can = function () {
		return current_user_can( 'edit_theme_options' );
	};

	spiral_mcp_register_ability( 'spiral-mcp/get-site-settings', array(
		'label'               => 'Leer los ajustes del sitio',
		'description'         => 'Devuelve el nombre del sitio (blogname), la descripción corta (blogdescription), qué muestra la portada (show_on_front: "posts" = últimas entradas, "page" = una página), la página de inicio (page_on_front) y la de entradas (page_for_posts), con sus títulos, el icono del sitio (site_icon, ID de imagen, con su URL) y la zona horaria (timezone_string; "timezone" es la zona efectiva y "local_time", la hora local actual). Las fechas sin zona de las respuestas (date, modified) están en esa hora local. "blog_public": false significa que el sitio pide a los buscadores no indexarlo (casilla «Disuadir a los motores de búsqueda» de Ajustes > Lectura): avisa al usuario si el sitio ya está en marcha; se cambia con spiral-mcp/update-site-settings.',
		'category'            => 'spiral-mcp-settings',
		'group'               => 'settings',
		'input_schema'        => array( 'type' => 'object', 'properties' => new stdClass() ),
		'permission_callback' => $can,
		'execute_callback'    => function () {
			return spiral_mcp_site_settings_out();
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/update-site-settings', array(
		'label'               => 'Cambiar los ajustes del sitio',
		'description'         => 'Cambia los ajustes enviados: blogname, blogdescription, show_on_front ("posts" o "page"), page_on_front y page_for_posts (IDs de páginas publicadas; 0 = ninguna), site_icon (ID de una imagen cuadrada de al menos 512×512 px; 0 = quitar) y timezone_string (zona IANA, p. ej. "Europe/Madrid"; cambia la hora con la que se muestran y programan las fechas, así que confírmalo con el usuario) y blog_public (true = los buscadores pueden indexar el sitio; false = se les pide que no lo hagan, con noindex en todas las páginas: ponlo en true al lanzar el sitio y en false mientras está en construcción; cambia la visibilidad de todo el sitio en Google, así que confírmalo con el usuario y envía "confirm": true; después purga la caché entera). Para usar una página como portada envía "show_on_front": "page" y "page_on_front". Antes guarda un snapshot ("snapshot_id").',
		'category'            => 'spiral-mcp-settings',
		'group'               => 'settings',
		'log'                 => array( 'type' => 'option', 'id' => function ( $in ) {
			return implode( ',', array_keys( array_intersect_key( (array) $in, array_flip( spiral_mcp_site_settings_keys() ) ) ) );
		} ),
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'blogname'        => array( 'type' => 'string' ),
				'blogdescription' => array( 'type' => 'string' ),
				'show_on_front'   => array( 'type' => 'string', 'enum' => array( 'posts', 'page' ) ),
				'page_on_front'   => array( 'type' => 'integer', 'minimum' => 0 ),
				'page_for_posts'  => array( 'type' => 'integer', 'minimum' => 0 ),
				'site_icon'       => array( 'type' => 'integer', 'minimum' => 0 ),
				'timezone_string' => array( 'type' => 'string', 'description' => 'Zona IANA, p. ej. Europe/Madrid, o UTC.' ),
				'blog_public'     => array( 'type' => 'boolean', 'description' => 'true = indexable por los buscadores; false = disuadirlos. Cambiarlo exige "confirm": true.' ),
				'confirm'         => array( 'type' => 'boolean', 'default' => false, 'description' => 'Solo hace falta para cambiar blog_public.' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input = array() ) {
			$input  = (array) $input;
			$values = array_intersect_key( $input, array_flip( spiral_mcp_site_settings_keys() ) );
			if ( ! $values ) {
				return new WP_Error( 'spiral_mcp_nothing', 'Envía al menos uno de: ' . implode( ', ', spiral_mcp_site_settings_keys() ) . '.' );
			}
			$warnings = array();
			foreach ( array( 'page_on_front', 'page_for_posts' ) as $key ) {
				if ( ! empty( $values[ $key ] ) ) {
					$page = get_post( (int) $values[ $key ] );
					if ( ! $page || 'page' !== $page->post_type || 'publish' !== $page->post_status ) {
						return new WP_Error( 'spiral_mcp_bad_page', sprintf( '"%s" debe ser el ID de una página publicada.', $key ) );
					}
				}
			}
			$front = (int) ( $values['page_on_front'] ?? get_option( 'page_on_front' ) );
			$posts = (int) ( $values['page_for_posts'] ?? get_option( 'page_for_posts' ) );
			if ( $front && $front === $posts ) {
				return new WP_Error( 'spiral_mcp_bad_page', 'La página de inicio y la de entradas no pueden ser la misma.' );
			}
			if ( 'page' === ( $values['show_on_front'] ?? get_option( 'show_on_front' ) ) && ! $front ) {
				return new WP_Error( 'spiral_mcp_bad_page', 'Con "show_on_front": "page" indica también "page_on_front".' );
			}
			if ( ! empty( $values['site_icon'] ) ) {
				if ( ! wp_attachment_is_image( (int) $values['site_icon'] ) ) {
					return new WP_Error( 'spiral_mcp_not_image', '"site_icon" debe ser el ID de una imagen (ver spiral-mcp/list-media).' );
				}
				$meta = wp_get_attachment_metadata( (int) $values['site_icon'] );
				if ( ( $meta['width'] ?? 0 ) < 512 || ( $meta['height'] ?? 0 ) < 512 || ( $meta['width'] ?? 0 ) !== ( $meta['height'] ?? 0 ) ) {
					$warnings[] = 'El icono del sitio debería ser cuadrado y de al menos 512×512 px.';
				}
			}
			if ( isset( $values['timezone_string'] ) && ! in_array( $values['timezone_string'], timezone_identifiers_list(), true ) ) {
				return new WP_Error( 'spiral_mcp_bad_timezone', '"timezone_string" debe ser una zona IANA, p. ej. Europe/Madrid, America/Mexico_City o UTC.' );
			}
			foreach ( array( 'blogname', 'blogdescription' ) as $key ) {
				if ( isset( $values[ $key ] ) ) {
					$values[ $key ] = sanitize_text_field( $values[ $key ] );
				}
			}
			// Visibilidad para buscadores: la opción guarda "1" / "0". Cambiarla afecta a todo el sitio.
			$visibility = false;
			if ( isset( $values['blog_public'] ) ) {
				$visibility = (bool) $values['blog_public'] !== (bool) get_option( 'blog_public' );
				if ( $visibility ) {
					$ok = spiral_mcp_require_confirm( $input, $values['blog_public'] ? 'permitir que los buscadores indexen el sitio' : 'pedir a los buscadores que no indexen el sitio' );
					if ( is_wp_error( $ok ) ) {
						return $ok;
					}
				}
				$values['blog_public'] = $values['blog_public'] ? '1' : '0';
			}

			$snapshot = spiral_mcp_snapshot_capture( 'option', implode( ',', array_keys( $values ) ), 'update-site-settings' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			foreach ( $values as $key => $value ) {
				update_option( $key, $value );
			}
			// El noindex va en todas las páginas: sin purgar, la caché seguiría sirviendo el anterior.
			if ( $visibility && function_exists( 'spiral_mcp_cache_purge' ) && spiral_mcp_setting( 'auto_purge' ) ) {
				spiral_mcp_cache_purge( 'all' );
			}
			return spiral_mcp_site_settings_out() + array( 'snapshot_id' => $snapshot, 'warnings' => $warnings );
		},
		'meta'                => spiral_mcp_meta( false, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/get-permalinks', array(
		'label'               => 'Leer los enlaces permanentes',
		'description'         => 'Devuelve la estructura de enlaces permanentes ("structure"; vacía = enlaces simples "?p=123", con los que /wp-json/ no existe), las bases de categorías y etiquetas, las etiquetas admitidas ("tags"), el servidor web, si WordPress puede escribir el .htaccess (solo Apache), cuántas reglas de reescritura hay guardadas ("rules") y la URL de la última entrada publicada como ejemplo.',
		'category'            => 'spiral-mcp-settings',
		'group'               => 'settings',
		'input_schema'        => array( 'type' => 'object', 'properties' => new stdClass() ),
		'permission_callback' => $can,
		'execute_callback'    => function () {
			return spiral_mcp_permalinks_out();
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/update-permalinks', array(
		'label'               => 'Cambiar los enlaces permanentes o regenerar sus reglas',
		'description'         => 'Sin argumentos, regenera las reglas de reescritura (lo mismo que abrir Ajustes > Enlaces permanentes y guardar): úsalo cuando una URL que debería existir da 404, p. ej. tras registrar un tipo de contenido. Con "structure" cambia la estructura de las URLs de las entradas, p. ej. "/%postname%/" (recomendada), "/blog/%postname%/" o "/%year%/%monthnum%/%postname%/"; debe incluir %postname% o %post_id%, y "" vuelve a los enlaces simples (no lo hagas: deja sin /wp-json/ y puede cortar esta conexión). "category_base" y "tag_base" cambian el prefijo de los archivos de categorías y etiquetas ("" = el de WordPress). Cambiar la estructura o las bases cambia las URLs públicas de todo el sitio (WordPress redirige muchas de las antiguas, pero no todas): confírmalo con el usuario y envía "confirm": true. Escribe el .htaccess en Apache; lee "warnings" (nginx o un .htaccess sin permisos necesitan a alguien con acceso al servidor). Tras un cambio, las reglas se terminan de regenerar en la siguiente petición al sitio ("pending_flush"). Antes guarda un snapshot ("snapshot_id").',
		'category'            => 'spiral-mcp-settings',
		'group'               => 'settings',
		'log'                 => array( 'type' => 'permalinks', 'id' => function () {
			return 'permalinks';
		} ),
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'structure'     => array( 'type' => 'string', 'description' => 'P. ej. /%postname%/.' ),
				'category_base' => array( 'type' => 'string' ),
				'tag_base'      => array( 'type' => 'string' ),
				'confirm'       => array( 'type' => 'boolean', 'default' => false ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input = array() ) {
			$input  = (array) $input;
			$values = array( 'structure' => null, 'category_base' => null, 'tag_base' => null );
			if ( isset( $input['structure'] ) ) {
				$values['structure'] = spiral_mcp_permalink_normalize( $input['structure'] );
			}
			foreach ( array( 'category_base', 'tag_base' ) as $key ) {
				if ( isset( $input[ $key ] ) ) {
					$values[ $key ] = spiral_mcp_permalink_base( $key, $input[ $key ] );
				}
			}
			foreach ( $values as $value ) {
				if ( is_wp_error( $value ) ) {
					return $value;
				}
			}
			$current = array( 'structure' => (string) get_option( 'permalink_structure' ), 'category_base' => (string) get_option( 'category_base' ), 'tag_base' => (string) get_option( 'tag_base' ) );
			$changes = array_diff_assoc( array_filter( $values, 'is_string' ), $current );
			if ( ! $changes ) {
				spiral_mcp_permalinks_flush( false );
				$out = spiral_mcp_permalinks_out();
				return $out + array( 'changed' => false, 'flushed' => true, 'warnings' => spiral_mcp_permalinks_warnings( $out ) );
			}
			$ok = spiral_mcp_require_confirm( $input, 'cambiar las URLs del sitio (' . implode( ', ', array_keys( $changes ) ) . ')' );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$snapshot = spiral_mcp_snapshot_capture( 'permalinks', 'permalinks', 'update-permalinks' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			spiral_mcp_permalinks_flush( spiral_mcp_permalinks_write( $values['structure'], $values['category_base'], $values['tag_base'] ) );
			if ( function_exists( 'spiral_mcp_cache_purge' ) && spiral_mcp_setting( 'auto_purge' ) ) {
				spiral_mcp_cache_purge( 'all' );
			}
			$out = spiral_mcp_permalinks_out();
			return $out + array( 'changed' => true, 'flushed' => true, 'snapshot_id' => $snapshot, 'warnings' => spiral_mcp_permalinks_warnings( $out ) );
		},
		'meta'                => spiral_mcp_meta( false, false, true ),
	) );
} );
