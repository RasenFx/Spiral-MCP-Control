<?php
/**
 * Gutenberg (editor de bloques): catálogo de bloques, lectura y edición por partes de los
 * bloques de un contenido, un patrón o una plantilla, patrones (registrados y propios, wp_block)
 * y, con un tema de bloques, plantillas, partes de plantilla y estilos globales.
 *
 * El árbol es la salida de parse_blocks() sin los huecos en blanco entre bloques de primer nivel:
 * una lista de bloques { blockName, attrs, innerBlocks, innerHTML, innerContent }. Las rutas son
 * JSON Pointer sobre esa lista ("/0/innerBlocks/1/attrs/level") y se editan con los helpers de
 * puntero de includes/layout.php. Al guardar, los bloques de primer nivel se separan con "\n\n",
 * como hace el editor.
 *
 * @package Spiral_MCP_Control
 */

defined( 'ABSPATH' ) || exit;

/* -------------------------------------------------------------------------
 * Helpers: árbol de bloques
 * ---------------------------------------------------------------------- */

/** Ability que da las rutas de los bloques (para los mensajes de error de los punteros). */
function spiral_mcp_blocks_hint() {
	return 'spiral-mcp/get-block-outline';
}

/** Bloques de un contenido: parse_blocks() sin los bloques libres de solo espacios del primer nivel. */
function spiral_mcp_blocks_parse( $content ) {
	return array_values( array_filter( parse_blocks( (string) $content ), function ( $block ) {
		return null !== $block['blockName'] || '' !== trim( (string) $block['innerHTML'] );
	} ) );
}

/** Contenido a partir de los bloques de primer nivel. */
function spiral_mcp_blocks_serialize( array $blocks ) {
	return implode( "\n\n", array_map( 'serialize_block', $blocks ) );
}

/** Extracto legible del texto propio de un bloque (sin el de sus hijos). */
function spiral_mcp_blocks_excerpt( array $block ) {
	$html = implode( ' ', array_filter( (array) ( $block['innerContent'] ?? array( $block['innerHTML'] ?? '' ) ), 'is_string' ) );
	$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $html ) ) );
	if ( '' === $text ) {
		return '';
	}
	return function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $text, 0, 80, '…', 'UTF-8' ) : substr( $text, 0, 80 );
}

/** Una línea por bloque: ruta, nombre, atributos clave y extracto. */
function spiral_mcp_blocks_outline( array $blocks, $prefix = '', $depth = 0, array &$lines = array(), $max = 1000 ) {
	foreach ( $blocks as $i => $block ) {
		if ( count( $lines ) >= $max ) {
			return $lines;
		}
		if ( ! is_array( $block ) ) {
			continue;
		}
		$path = $prefix . '/' . $i;
		$name = $block['blockName'] ?? null;
		$line = str_repeat( '  ', $depth ) . $path . '  ' . ( null === $name ? '(html libre)' : $name );
		$attrs = (array) ( $block['attrs'] ?? array() );
		if ( ! empty( $attrs['metadata']['name'] ) && is_string( $attrs['metadata']['name'] ) ) {
			$line .= ' "' . $attrs['metadata']['name'] . '"';
		}
		$keys = array();
		foreach ( array( 'ref', 'slug', 'theme', 'area', 'tagName', 'level', 'ordered', 'id', 'align', 'textAlign' ) as $key ) {
			if ( isset( $attrs[ $key ] ) && is_scalar( $attrs[ $key ] ) ) {
				$keys[] = $key . '=' . ( is_bool( $attrs[ $key ] ) ? ( $attrs[ $key ] ? 'true' : 'false' ) : $attrs[ $key ] );
			}
		}
		if ( $keys ) {
			$line .= ' {' . implode( ', ', $keys ) . '}';
		}
		if ( 'core/block' === $name && ! empty( $attrs['ref'] ) ) {
			$line .= ' [patrón sincronizado: ' . get_the_title( (int) $attrs['ref'] ) . ']';
		}
		if ( 'core/pattern' === $name ) {
			$line .= ' [patrón del tema: para editar su contenido, reemplaza este bloque por el "content" de spiral-mcp/get-block-pattern {"name": "' . ( $attrs['slug'] ?? '' ) . '"}]';
		}
		$excerpt = spiral_mcp_blocks_excerpt( $block );
		if ( '' !== $excerpt ) {
			$line .= ' — ' . $excerpt;
		}
		$lines[] = $line;
		if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
			spiral_mcp_blocks_outline( $block['innerBlocks'], $path . '/innerBlocks', $depth + 1, $lines, $max );
		}
	}
	return $lines;
}

/** ¿La ruta es una posición de una lista de bloques ("/2", "/0/innerBlocks/-")? */
function spiral_mcp_blocks_is_list_position( $path ) {
	$tokens = spiral_mcp_pointer_parse( $path );
	if ( is_wp_error( $tokens ) || ! $tokens ) {
		return false;
	}
	$last = (string) end( $tokens );
	if ( '-' !== $last && ! ctype_digit( $last ) ) {
		return false;
	}
	return 1 === count( $tokens ) || 'innerBlocks' === $tokens[ count( $tokens ) - 2 ];
}

/**
 * Una operación del agente en operaciones sobre el árbol: el marcado de los "value" de add/replace
 * en posiciones de una lista de bloques se convierte en bloques (parse_blocks; si trae varios, se
 * insertan seguidos), y "replace" de un atributo que no está en el comentario (vale su valor por
 * defecto) lo añade. Devuelve la lista de operaciones o WP_Error.
 */
function spiral_mcp_blocks_expand_op( array $op ) {
	$name = (string) ( $op['op'] ?? '' );
	$path = (string) ( $op['path'] ?? '' );
	if ( 'replace' === $name && preg_match( '#/attrs/[^/]+$#', $path ) ) {
		$op['op'] = 'add';
		return array( $op );
	}
	if ( ! in_array( $name, array( 'add', 'replace' ), true ) || ! isset( $op['value'] ) || ! is_string( $op['value'] ) || ! spiral_mcp_blocks_is_list_position( $path ) ) {
		return array( $op );
	}
	$blocks = spiral_mcp_blocks_parse( $op['value'] );
	if ( ! $blocks ) {
		return new WP_Error( 'spiral_mcp_bad_patch', 'el marcado está vacío.' );
	}
	$cut  = strrpos( $path, '/' );
	$base = substr( $path, 0, $cut + 1 );
	$last = substr( $path, $cut + 1 );
	$out  = array();
	foreach ( $blocks as $k => $block ) {
		$out[] = array(
			'op'    => 0 === $k ? $name : 'add',
			'path'  => ( 0 === $k || '-' === $last ) ? $path : $base . ( (int) $last + $k ),
			'value' => $block,
		);
	}
	return $out;
}

/** Aplica las operaciones del agente a una copia de los bloques. Atómico; el error indica qué operación falló. */
function spiral_mcp_blocks_apply_ops( array $blocks, array $ops ) {
	foreach ( array_values( $ops ) as $i => $op ) {
		$op       = (array) $op;
		$expanded = spiral_mcp_blocks_expand_op( $op );
		if ( ! is_wp_error( $expanded ) ) {
			foreach ( $expanded as $sub ) {
				$res = spiral_mcp_pointer_apply_op( $blocks, $sub, spiral_mcp_blocks_hint() );
				if ( is_wp_error( $res ) ) {
					$expanded = $res;
					break;
				}
			}
		}
		if ( is_wp_error( $expanded ) ) {
			return new WP_Error( $expanded->get_error_code(), sprintf( 'Operación %d (%s): %s No se ha guardado nada.', $i, (string) ( $op['op'] ?? '' ), $expanded->get_error_message() ) );
		}
	}
	return $blocks;
}

/**
 * Ajusta innerContent (la plantilla del bloque: trozos de HTML y un null donde va cada hijo) al
 * número de hijos. Al añadir hijos se insertan detrás del último (con el separador que ya usa el
 * bloque); al quitar, se quitan los últimos huecos.
 */
function spiral_mcp_blocks_fit_content( array $content, $children ) {
	$content = array_values( array_filter( $content, function ( $chunk ) {
		return null === $chunk || is_string( $chunk );
	} ) );
	$nulls = count( array_filter( $content, 'is_null' ) );
	if ( $nulls === $children ) {
		return $content;
	}
	$sep = "\n\n";
	for ( $k = 0; $k + 2 < count( $content ); $k++ ) {
		if ( null === $content[ $k ] && is_string( $content[ $k + 1 ] ) && null === $content[ $k + 2 ] ) {
			$sep = $content[ $k + 1 ];
			break;
		}
	}
	while ( $nulls > $children ) {
		$last = max( array_keys( $content, null, true ) );
		$from = ( $last > 0 && is_string( $content[ $last - 1 ] ) && '' === trim( $content[ $last - 1 ] ) && $nulls > 1 ) ? $last - 1 : $last;
		array_splice( $content, $from, $last - $from + 1 );
		$nulls--;
	}
	if ( $nulls < $children ) {
		$add = array();
		for ( $k = $nulls; $k < $children; $k++ ) {
			if ( $k > 0 ) {
				$add[] = $sep;
			}
			$add[] = null;
		}
		if ( $nulls > 0 ) {
			$last = max( array_keys( $content, null, true ) );
			array_splice( $content, $last + 1, 0, $add );
		} else {
			// Sin hijos aún: los hijos van antes de la última etiqueta de cierre del envoltorio.
			$html = implode( '', array_filter( $content, 'is_string' ) );
			if ( preg_match( '#</[a-z][a-z0-9-]*>\s*$#i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
				$content = array_merge( array( substr( $html, 0, $m[0][1] ) ), $add, array( substr( $html, $m[0][1] ) ) );
			} else {
				$content = array_merge( array( $html ), $add );
			}
		}
	}
	return $content;
}

/**
 * Normaliza y valida la estructura de una lista de bloques tras editarla. En un bloque sin hijos
 * manda innerHTML (innerContent se rehace); con hijos manda innerContent (innerHTML se rehace).
 */
function spiral_mcp_blocks_normalize( array &$blocks, $prefix, array &$errors ) {
	if ( ! spiral_mcp_is_list( $blocks ) ) {
		$errors[] = sprintf( '"%s" debe ser una lista de bloques.', '' === $prefix ? '/' : $prefix );
		return;
	}
	foreach ( $blocks as $i => &$block ) {
		$path = $prefix . '/' . $i;
		if ( ! is_array( $block ) || ! array_key_exists( 'blockName', $block ) ) {
			$errors[] = sprintf( '%s no es un bloque: debe ser un objeto con "blockName" o marcado de bloques (<!-- wp:paragraph -->…) en una posición de lista.', $path );
			continue;
		}
		$name = $block['blockName'];
		if ( is_string( $name ) && false === strpos( $name, '/' ) ) {
			$name = 'core/' . $name;
		}
		if ( null !== $name && ( ! is_string( $name ) || ! preg_match( '#^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$#', $name ) ) ) {
			$errors[] = sprintf( '%s: "blockName" no válido (forma espacio/nombre, p. ej. core/paragraph).', $path );
			continue;
		}
		$block['blockName']   = $name;
		$block['attrs']       = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$block['innerBlocks'] = is_array( $block['innerBlocks'] ?? null ) ? array_values( $block['innerBlocks'] ) : array();
		$block['innerHTML']   = is_string( $block['innerHTML'] ?? null ) ? $block['innerHTML'] : '';
		$children             = count( $block['innerBlocks'] );
		if ( null === $name && $children ) {
			$errors[] = sprintf( '%s: un bloque de HTML libre (blockName null) no puede tener hijos.', $path );
			continue;
		}
		if ( ! $children ) {
			$block['innerContent'] = '' === $block['innerHTML'] ? array() : array( $block['innerHTML'] );
			continue;
		}
		$content               = spiral_mcp_is_list( $block['innerContent'] ?? null ) ? $block['innerContent'] : array( $block['innerHTML'] );
		$block['innerContent'] = spiral_mcp_blocks_fit_content( $content, $children );
		$block['innerHTML']    = implode( '', array_filter( $block['innerContent'], 'is_string' ) );
		spiral_mcp_blocks_normalize( $block['innerBlocks'], $path . '/innerBlocks', $errors );
	}
	unset( $block );
}

/** Recorre los bloques: $fn( $block, $path, $parent_name ). */
function spiral_mcp_blocks_walk( array $blocks, callable $fn, $prefix = '', $parent = null ) {
	foreach ( $blocks as $i => $block ) {
		if ( ! is_array( $block ) ) {
			continue;
		}
		$fn( $block, $prefix . '/' . $i, $parent );
		if ( ! empty( $block['innerBlocks'] ) ) {
			spiral_mcp_blocks_walk( $block['innerBlocks'], $fn, $prefix . '/' . $i . '/innerBlocks', $block['blockName'] ?? null );
		}
	}
}

/** Textos de un bloque que pasan por kses: los trozos de HTML y los atributos de texto. */
function spiral_mcp_blocks_strings( array $block ) {
	$out = array_values( array_filter( (array) ( $block['innerContent'] ?? array() ), 'is_string' ) );
	array_walk_recursive( $block['attrs'], function ( $value ) use ( &$out ) {
		if ( is_string( $value ) && '' !== $value ) {
			$out[] = $value;
		}
	} );
	return $out;
}

/**
 * Comprueba los bloques antes de guardar. Sin unfiltered_html, WordPress pasa el contenido por kses
 * al guardar y quitaría en silencio script, iframe, atributos on*…: aquí se rechaza (403) lo nuevo
 * que perdería algo. Avisa de bloques no registrados, atributos desconocidos o con valor no válido,
 * y bloques fuera de su padre permitido. Devuelve la lista de avisos o WP_Error.
 */
function spiral_mcp_blocks_check( array $blocks, array $original = array() ) {
	$known = array();
	if ( ! current_user_can( 'unfiltered_html' ) ) {
		spiral_mcp_blocks_walk( $original, function ( $block ) use ( &$known ) {
			foreach ( spiral_mcp_blocks_strings( $block ) as $text ) {
				$known[ spiral_mcp_html_signature( $text ) ] = true;
			}
		} );
	}
	$registry = WP_Block_Type_Registry::get_instance();
	$html     = array();
	$warnings = array();
	$json     = array( 'string', 'number', 'integer', 'boolean', 'array', 'object', 'null' );
	spiral_mcp_blocks_walk( $blocks, function ( $block, $path, $parent ) use ( $registry, &$html, &$warnings, $known, $json ) {
		$name = $block['blockName'];
		$label = null === $name ? 'HTML libre' : $name;
		if ( ! current_user_can( 'unfiltered_html' ) ) {
			foreach ( spiral_mcp_blocks_strings( $block ) as $text ) {
				$sig = spiral_mcp_html_signature( $text );
				if ( ! isset( $known[ $sig ] ) && spiral_mcp_html_signature( wp_kses_post( $text ) ) !== $sig ) {
					$html[] = sprintf( '%s (%s): contiene HTML que WordPress quitaría al guardar (script, iframe, style, atributos on*…) porque no tienes permiso unfiltered_html.', $path, $label );
					break;
				}
			}
		}
		if ( null === $name ) {
			return;
		}
		$type = $registry->get_registered( $name );
		if ( ! $type ) {
			$warnings[] = sprintf( '%s: el bloque %s no está registrado en el servidor. Si no es un bloque solo de JavaScript de un plugin activo, el editor lo mostrará como no admitido (ver spiral-mcp/list-block-types).', $path, $name );
			return;
		}
		if ( ! empty( $type->parent ) && ! in_array( (string) $parent, (array) $type->parent, true ) ) {
			$warnings[] = sprintf( '%s: %s solo puede ir directamente dentro de %s.', $path, $name, implode( ', ', (array) $type->parent ) );
		}
		$defs = (array) $type->attributes;
		foreach ( (array) $block['attrs'] as $attr => $value ) {
			if ( ! isset( $defs[ $attr ] ) ) {
				if ( $defs ) {
					$warnings[] = sprintf( '%s: %s no tiene el atributo "%s" (ver spiral-mcp/get-block-type-schema).', $path, $name, $attr );
				}
				continue;
			}
			$def = (array) $defs[ $attr ];
			if ( ! empty( $def['source'] ) ) {
				$warnings[] = sprintf( '%s: el atributo "%s" de %s se lee del HTML del bloque (source: %s); en el comentario se ignora: cámbialo en innerHTML.', $path, $attr, $name, is_string( $def['source'] ) ? $def['source'] : 'html' );
				continue;
			}
			$types = array_intersect( (array) ( $def['type'] ?? array() ), $json );
			if ( ! $types && empty( $def['enum'] ) ) {
				continue;
			}
			$schema = array_intersect_key( $def, array_flip( array( 'enum', 'items', 'properties' ) ) );
			if ( $types ) {
				$schema['type'] = 1 === count( $types ) ? reset( $types ) : array_values( $types );
			}
			$valid = rest_validate_value_from_schema( $value, $schema, $attr );
			if ( is_wp_error( $valid ) ) {
				$warnings[] = sprintf( '%s: %s', $path, $valid->get_error_message() );
			}
		}
	} );
	if ( $html ) {
		return new WP_Error( 'spiral_mcp_unfiltered_html', 'No se ha guardado nada. ' . implode( ' ', array_slice( $html, 0, 10 ) ), array( 'status' => 403 ) );
	}
	return $warnings;
}

/**
 * Normaliza y comprueba unos bloques que se van a guardar. Devuelve [ contenido serializado,
 * avisos ] o WP_Error.
 */
function spiral_mcp_blocks_prepare( array $blocks, array $original = array() ) {
	$errors = array();
	$blocks = array_values( $blocks );
	spiral_mcp_blocks_normalize( $blocks, '', $errors );
	if ( $errors ) {
		return new WP_Error( 'spiral_mcp_invalid_blocks', 'Los bloques no son válidos; no se ha guardado nada. ' . implode( ' ', array_slice( $errors, 0, 10 ) ) );
	}
	$warnings = spiral_mcp_blocks_check( $blocks, $original );
	if ( is_wp_error( $warnings ) ) {
		return $warnings;
	}
	return array( spiral_mcp_blocks_serialize( $blocks ), $warnings );
}

/** Igual que spiral_mcp_blocks_prepare() a partir de marcado (create/update de patrones y plantillas). */
function spiral_mcp_blocks_prepare_markup( $markup, $original_markup = '' ) {
	return spiral_mcp_blocks_prepare( spiral_mcp_blocks_parse( $markup ), spiral_mcp_blocks_parse( $original_markup ) );
}

/* -------------------------------------------------------------------------
 * Helpers: REST interna, plantillas y estilos globales
 * ---------------------------------------------------------------------- */

/** Tipos de plantilla de un tema de bloques => su ruta en /wp/v2. */
function spiral_mcp_block_template_routes() {
	return array(
		'wp_template'      => 'templates',
		'wp_template_part' => 'template-parts',
	);
}

/**
 * Llamada interna a /wp/v2 como el usuario actual (sus permisos y su kses). Devuelve los datos o
 * WP_Error con el código HTTP de la respuesta.
 */
function spiral_mcp_blocks_rest( $method, $route, array $params = array() ) {
	$request = new WP_REST_Request( $method, '/wp/v2/' . $route );
	if ( in_array( $method, array( 'GET', 'DELETE' ), true ) ) {
		$request->set_query_params( $params );
	} else {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
	}
	$response = rest_do_request( $request );
	if ( $response->is_error() ) {
		$error = $response->as_error();
		return new WP_Error( 'spiral_mcp_rest_error', sprintf( '%s (%s)', $error->get_error_message(), $error->get_error_code() ), array( 'status' => $response->get_status() ) );
	}
	return $response->get_data();
}

/** Plantilla o parte de plantilla por ID ("tema//slug") o WP_Error. */
function spiral_mcp_block_template_get( $id, $type = 'wp_template' ) {
	if ( ! spiral_mcp_block_theme_active() ) {
		return new WP_Error( 'spiral_mcp_no_block_theme', 'El tema activo no es un tema de bloques: no tiene plantillas editables en el editor del sitio.' );
	}
	$routes = spiral_mcp_block_template_routes();
	if ( ! isset( $routes[ $type ] ) ) {
		return new WP_Error( 'spiral_mcp_bad_template_type', '"template_type" debe ser wp_template (plantilla) o wp_template_part (parte de plantilla: cabecera, pie…).' );
	}
	if ( false === strpos( (string) $id, '//' ) ) {
		return new WP_Error( 'spiral_mcp_bad_template', sprintf( 'ID de plantilla "%s" no válido: tiene la forma tema//slug, p. ej. %s//index. Búscalo con spiral-mcp/list-block-templates.', $id, get_stylesheet() ) );
	}
	$template = get_block_template( (string) $id, $type );
	if ( ! $template ) {
		return new WP_Error( 'spiral_mcp_template_not_found', sprintf( 'No existe la %s "%s". Búscala con spiral-mcp/list-block-templates.', 'wp_template' === $type ? 'plantilla' : 'parte de plantilla', $id ) );
	}
	return $template;
}

/** Ficha de una plantilla (sin contenido). */
function spiral_mcp_block_template_summary( WP_Block_Template $template ) {
	return array(
		'id'             => $template->id,
		'template_type'  => $template->type,
		'slug'           => $template->slug,
		'theme'          => $template->theme,
		'title'          => is_string( $template->title ) ? $template->title : '',
		'description'    => (string) $template->description,
		'source'         => $template->source,
		'customized'     => 'custom' === $template->source && $template->has_theme_file,
		'has_theme_file' => (bool) $template->has_theme_file,
		'is_custom'      => (bool) $template->is_custom,
		'area'           => 'wp_template_part' === $template->type ? $template->area : null,
		'wp_id'          => $template->wp_id ? (int) $template->wp_id : null,
		'modified'       => ! empty( $template->modified ) ? mysql_to_rfc3339( $template->modified ) : null,
	);
}

/** Referencia de snapshot de una plantilla: "wp_template:tema//slug". */
function spiral_mcp_block_template_ref( $type, $id ) {
	return $type . ':' . $id;
}

/**
 * Escribe campos de una plantilla (content, title, description, area) por REST, tras guardar un
 * snapshot. La primera escritura de una plantilla del tema crea su copia en la base de datos.
 */
function spiral_mcp_block_template_write( WP_Block_Template $template, array $fields, $note ) {
	global $wpdb;
	$snapshot = spiral_mcp_snapshot_capture( 'block_template', spiral_mcp_block_template_ref( $template->type, $template->id ), $note );
	if ( is_wp_error( $snapshot ) ) {
		return $snapshot;
	}
	$routes = spiral_mcp_block_template_routes();
	$res    = spiral_mcp_blocks_rest( 'POST', $routes[ $template->type ] . '/' . $template->id, $fields );
	if ( is_wp_error( $res ) ) {
		$wpdb->delete( spiral_mcp_table( 'snapshots' ), array( 'id' => (int) $snapshot ), array( '%d' ) );
		return $res;
	}
	$fresh = get_block_template( $template->id, $template->type );
	$out   = spiral_mcp_block_template_summary( $fresh ? $fresh : $template );
	if ( ! empty( $out['wp_id'] ) ) {
		$out += spiral_mcp_revision_info( $out['wp_id'] );
	}
	return $out + array( 'snapshot_id' => $snapshot );
}

/** Estado restaurable de una plantilla: null = no existe; customized false = la del tema sin cambios. */
function spiral_mcp_block_template_state( $ref ) {
	list( $type, $id ) = array_pad( explode( ':', (string) $ref, 2 ), 2, '' );
	$template          = get_block_template( $id, $type );
	if ( ! $template ) {
		return null;
	}
	if ( 'custom' !== $template->source ) {
		return array( 'customized' => false );
	}
	return array(
		'customized'  => true,
		'slug'        => $template->slug,
		'title'       => is_string( $template->title ) ? $template->title : '',
		'description' => (string) $template->description,
		'content'     => $template->content,
		'area'        => 'wp_template_part' === $type ? $template->area : null,
	);
}

/** Restaura una plantilla al estado guardado por spiral_mcp_block_template_state(). */
function spiral_mcp_block_template_restore( $ref, $data ) {
	list( $type, $id ) = array_pad( explode( ':', (string) $ref, 2 ), 2, '' );
	$routes            = spiral_mcp_block_template_routes();
	if ( ! isset( $routes[ $type ] ) ) {
		return new WP_Error( 'spiral_mcp_bad_template_type', 'Snapshot de plantilla con tipo desconocido.' );
	}
	$current = get_block_template( $id, $type );
	if ( empty( $data['customized'] ) ) {
		// No existía o era la del tema sin cambios: se quita la copia de la base de datos.
		if ( $current && 'custom' === $current->source ) {
			$res = spiral_mcp_blocks_rest( 'DELETE', $routes[ $type ] . '/' . $id, array( 'force' => true ) );
			return is_wp_error( $res ) ? $res : true;
		}
		return true;
	}
	$fields = array_filter( array(
		'title'       => $data['title'],
		'description' => $data['description'],
		'content'     => $data['content'],
		'area'        => $data['area'] ?? null,
	), function ( $v ) {
		return null !== $v;
	} );
	if ( $current ) {
		$res = spiral_mcp_blocks_rest( 'POST', $routes[ $type ] . '/' . $id, $fields );
	} else {
		$res = spiral_mcp_blocks_rest( 'POST', $routes[ $type ], $fields + array( 'slug' => $data['slug'] ) );
	}
	return is_wp_error( $res ) ? $res : true;
}

/** ID del post de estilos globales del usuario para el tema activo. */
function spiral_mcp_global_styles_id() {
	return (int) WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
}

/** Ajustes y estilos del usuario (lo cambiado en el editor del sitio sobre el theme.json del tema). */
function spiral_mcp_global_styles_user() {
	$post = get_post( spiral_mcp_global_styles_id() );
	$json = $post ? json_decode( $post->post_content, true ) : array();
	return array(
		'settings' => (array) ( $json['settings'] ?? array() ),
		'styles'   => (array) ( $json['styles'] ?? array() ),
	);
}

/** Escribe ajustes y estilos del usuario por REST (con su validación y su kses). */
function spiral_mcp_global_styles_write( array $settings, array $styles ) {
	$res = spiral_mcp_blocks_rest( 'POST', 'global-styles/' . spiral_mcp_global_styles_id(), array(
		'settings' => $settings ? $settings : new stdClass(),
		'styles'   => $styles ? $styles : new stdClass(),
	) );
	return is_wp_error( $res ) ? $res : true;
}

/** Mezcla recursiva: los objetos se mezclan, las listas y los valores se reemplazan y null borra. */
function spiral_mcp_blocks_merge( array $base, array $changes ) {
	foreach ( $changes as $key => $value ) {
		if ( null === $value ) {
			unset( $base[ $key ] );
		} elseif ( is_array( $value ) && ! spiral_mcp_is_list( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && ! spiral_mcp_is_list( $base[ $key ] ) ) {
			$base[ $key ] = spiral_mcp_blocks_merge( $base[ $key ], $value );
		} else {
			$base[ $key ] = $value;
		}
	}
	return $base;
}

/* -------------------------------------------------------------------------
 * Helpers: destino de la edición (contenido, patrón o plantilla)
 * ---------------------------------------------------------------------- */

/**
 * Carga los bloques de un contenido o patrón ("id") o de una plantilla ("template").
 * Devuelve [ 'target', 'blocks', 'post' | 'template' ] o WP_Error.
 */
function spiral_mcp_blocks_target_load( array $input ) {
	$has_id       = ! empty( $input['id'] );
	$has_template = ! empty( $input['template'] );
	if ( $has_id === $has_template ) {
		return new WP_Error( 'spiral_mcp_bad_target', 'Indica "id" (página, entrada o patrón propio) o "template" (plantilla o parte de plantilla de un tema de bloques, p. ej. "tema//header" con "template_type": "wp_template_part"), uno de los dos.' );
	}
	if ( $has_template ) {
		$template = spiral_mcp_block_template_get( $input['template'], (string) ( $input['template_type'] ?? 'wp_template' ) );
		if ( is_wp_error( $template ) ) {
			return $template;
		}
		return array(
			'target'   => array( 'template' => $template->id, 'template_type' => $template->type ),
			'blocks'   => spiral_mcp_blocks_parse( $template->content ),
			'template' => $template,
		);
	}
	$post = get_post( (int) $input['id'] );
	if ( ! $post || ( 'wp_block' !== $post->post_type && ! in_array( $post->post_type, spiral_mcp_post_types(), true ) ) ) {
		return new WP_Error( 'spiral_mcp_not_found', 'No existe contenido ni patrón editable con ese ID. Búscalo con spiral-mcp/list-content o spiral-mcp/list-block-patterns.' );
	}
	if ( 'wp_block' !== $post->post_type ) {
		$builder = spiral_mcp_builder_of( $post );
		if ( 'elementor' === $builder ) {
			return spiral_mcp_elementor_content_error( $post->ID );
		}
		if ( 'yootheme' === $builder ) {
			return new WP_Error( 'spiral_mcp_not_blocks', sprintf( 'El contenido %d está maquetado con el constructor de YOOtheme: su diseño no son bloques de Gutenberg. Edítalo con spiral-mcp/get-layout-outline y spiral-mcp/patch-layout.', (int) $post->ID ) );
		}
	}
	return array(
		'target' => array( 'id' => (int) $post->ID ),
		'blocks' => spiral_mcp_blocks_parse( $post->post_content ),
		'post'   => $post,
	);
}

/** Permiso según el destino: edit_post para contenidos y patrones, edit_theme_options para plantillas. */
function spiral_mcp_blocks_target_can( $input ) {
	$input = (array) $input;
	if ( ! empty( $input['id'] ) ) {
		return current_user_can( 'edit_post', (int) $input['id'] ) && current_user_can( 'spiral_mcp_content' );
	}
	return current_user_can( 'edit_theme_options' ) && current_user_can( 'spiral_mcp_design' );
}

/** Guarda los bloques editados en su destino. Atómico: si algo falla no se guarda nada. */
function spiral_mcp_blocks_save_target( array $loaded, array $blocks, $note ) {
	$prep = spiral_mcp_blocks_prepare( $blocks, $loaded['blocks'] );
	if ( is_wp_error( $prep ) ) {
		return $prep;
	}
	list( $content, $warnings ) = $prep;
	if ( isset( $loaded['post'] ) ) {
		$res = spiral_mcp_save( array( 'ID' => $loaded['post']->ID, 'post_content' => $content ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$out = array( 'id' => (int) $loaded['post']->ID ) + spiral_mcp_revision_info( $loaded['post']->ID );
	} else {
		$out = spiral_mcp_block_template_write( $loaded['template'], array( 'content' => $content ), $note );
		if ( is_wp_error( $out ) ) {
			return $out;
		}
	}
	return $out + array(
		'updated'  => true,
		'warnings' => $warnings,
	);
}

/** Aplica operaciones JSON Patch (con marcado en las posiciones de lista) y guarda. */
function spiral_mcp_blocks_patch_target( array $input, array $ops, $note ) {
	$loaded = spiral_mcp_blocks_target_load( $input );
	if ( is_wp_error( $loaded ) ) {
		return $loaded;
	}
	$blocks = spiral_mcp_blocks_apply_ops( $loaded['blocks'], $ops );
	if ( is_wp_error( $blocks ) ) {
		return $blocks;
	}
	$out = spiral_mcp_blocks_save_target( $loaded, $blocks, $note );
	return is_wp_error( $out ) ? $out : $loaded['target'] + $out + array( 'operations' => count( $ops ) );
}

/* -------------------------------------------------------------------------
 * Helpers: catálogo de bloques y patrones
 * ---------------------------------------------------------------------- */

/** Marcado de referencia (el que guarda el editor) de los bloques estáticos más comunes del núcleo. */
function spiral_mcp_block_markup_examples() {
	return array(
		'core/paragraph' => "<!-- wp:paragraph -->\n<p>Texto del párrafo.</p>\n<!-- /wp:paragraph -->",
		'core/heading'   => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Título</h2>\n<!-- /wp:heading -->\n\n<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Subtítulo</h3>\n<!-- /wp:heading -->",
		'core/list'      => "<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Uno</li>\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n<li>Dos</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->",
		'core/quote'     => "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph -->\n<p>Texto de la cita.</p>\n<!-- /wp:paragraph --><cite>Autor</cite></blockquote>\n<!-- /wp:quote -->",
		'core/image'     => "<!-- wp:image {\"id\":12,\"sizeSlug\":\"large\",\"linkDestination\":\"none\"} -->\n<figure class=\"wp-block-image size-large\"><img src=\"/wp-content/uploads/2026/01/foto.jpg\" alt=\"Descripción\" class=\"wp-image-12\"/></figure>\n<!-- /wp:image -->",
		'core/buttons'   => "<!-- wp:buttons -->\n<div class=\"wp-block-buttons\"><!-- wp:button -->\n<div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\" href=\"/contacto/\">Contactar</a></div>\n<!-- /wp:button --></div>\n<!-- /wp:buttons -->",
		'core/columns'   => "<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:paragraph -->\n<p>Izquierda</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column -->\n\n<!-- wp:column -->\n<div class=\"wp-block-column\"><!-- wp:paragraph -->\n<p>Derecha</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->",
		'core/group'     => "<!-- wp:group {\"layout\":{\"type\":\"constrained\"}} -->\n<div class=\"wp-block-group\"><!-- wp:paragraph -->\n<p>Contenido del grupo.</p>\n<!-- /wp:paragraph --></div>\n<!-- /wp:group -->",
		'core/separator' => "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->",
		'core/spacer'    => "<!-- wp:spacer {\"height\":\"40px\"} -->\n<div style=\"height:40px\" aria-hidden=\"true\" class=\"wp-block-spacer\"></div>\n<!-- /wp:spacer -->",
	);
}

/** Primer bloque de ese tipo que aparece en el contenido del sitio (su marcado real) o null. */
function spiral_mcp_block_site_example( $name ) {
	global $wpdb;
	$needle = '<!-- wp:' . ( 0 === strpos( $name, 'core/' ) ? substr( $name, 5 ) : $name ) . ' ';
	$needle2 = '<!-- wp:' . ( 0 === strpos( $name, 'core/' ) ? substr( $name, 5 ) : $name ) . '-->';
	$rows    = $wpdb->get_col( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE post_type NOT IN ('revision','customize_changeset','oembed_cache') AND post_status IN ('publish','draft','private','future','pending') AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY ID DESC LIMIT 5", '%' . $wpdb->esc_like( $needle ) . '%', '%' . $wpdb->esc_like( $needle2 ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( $rows as $content ) {
		$found = null;
		spiral_mcp_blocks_walk( parse_blocks( $content ), function ( $block ) use ( $name, &$found ) {
			if ( null === $found && $name === $block['blockName'] ) {
				$found = serialize_block( $block );
			}
		} );
		if ( null !== $found ) {
			return strlen( $found ) > 4000 ? null : $found;
		}
	}
	return null;
}

/** Resumen de un patrón propio (wp_block). */
function spiral_mcp_block_pattern_summary( WP_Post $post, $content = false ) {
	$terms = wp_get_object_terms( $post->ID, 'wp_pattern_category', array( 'fields' => 'names' ) );
	$out   = array(
		'id'         => (int) $post->ID,
		'source'     => 'user',
		'title'      => $post->post_title,
		'status'     => $post->post_status,
		'synced'     => 'unsynced' !== get_post_meta( $post->ID, 'wp_pattern_sync_status', true ),
		'categories' => is_wp_error( $terms ) ? array() : array_values( $terms ),
		'modified'   => mysql_to_rfc3339( $post->post_modified ),
	);
	if ( $content ) {
		$out['content'] = $post->post_content;
	}
	return $out;
}

/** Patrón propio (wp_block) por ID o WP_Error. */
function spiral_mcp_block_pattern_post( $id ) {
	$post = get_post( (int) $id );
	if ( ! $post || 'wp_block' !== $post->post_type ) {
		return new WP_Error( 'spiral_mcp_pattern_not_found', 'No existe un patrón propio con ese ID. Búscalo con spiral-mcp/list-block-patterns.' );
	}
	return $post;
}

/** Asigna categorías de patrón por nombre (las crea si no existen). */
function spiral_mcp_block_pattern_set_categories( $post_id, array $names ) {
	$ids = array();
	foreach ( array_filter( array_map( 'strval', $names ), 'strlen' ) as $name ) {
		$term = term_exists( $name, 'wp_pattern_category' );
		if ( ! $term ) {
			$term = wp_insert_term( $name, 'wp_pattern_category' );
		}
		if ( is_wp_error( $term ) ) {
			return $term;
		}
		$ids[] = (int) ( is_array( $term ) ? $term['term_id'] : $term );
	}
	$res = wp_set_object_terms( $post_id, $ids, 'wp_pattern_category' );
	return is_wp_error( $res ) ? $res : true;
}

/** Contenidos que usan un patrón sincronizado (bloque core/block con ese ref). */
function spiral_mcp_block_pattern_usage( $id ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_title, post_type, post_content FROM {$wpdb->posts} WHERE post_type NOT IN ('revision') AND post_status NOT IN ('trash','auto-draft','inherit') AND post_content LIKE %s LIMIT 200", '%' . $wpdb->esc_like( '"ref":' . (int) $id ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$out  = array();
	foreach ( $rows as $row ) {
		if ( preg_match( '/<!-- wp:block \{[^}]*"ref":' . (int) $id . '[,}]/', $row->post_content ) ) {
			$out[] = array( 'id' => (int) $row->ID, 'type' => $row->post_type, 'title' => $row->post_title );
		}
	}
	return $out;
}

/* -------------------------------------------------------------------------
 * Snapshots
 * ---------------------------------------------------------------------- */

add_filter( 'spiral_mcp_snapshot_kinds', function ( $kinds ) {
	$kinds['block_template'] = array(
		'group'   => 'design',
		'cap'     => 'edit_theme_options',
		'capture' => 'spiral_mcp_block_template_state',
		'restore' => 'spiral_mcp_block_template_restore',
	);
	$kinds['global_styles']  = array(
		'group'   => 'design',
		'cap'     => 'edit_theme_options',
		'capture' => function () {
			return spiral_mcp_global_styles_user();
		},
		'restore' => function ( $ref, $data ) {
			if ( get_stylesheet() !== $ref ) {
				return new WP_Error( 'spiral_mcp_snapshot_theme', sprintf( 'Este snapshot es de los estilos globales del tema "%s" y el activo es "%s".', $ref, get_stylesheet() ) );
			}
			return spiral_mcp_global_styles_write( (array) ( $data['settings'] ?? array() ), (array) ( $data['styles'] ?? array() ) );
		},
	);
	return $kinds;
} );

/* -------------------------------------------------------------------------
 * Categoría
 * ---------------------------------------------------------------------- */

add_action( 'wp_abilities_api_categories_init', function () {
	wp_register_ability_category( 'spiral-mcp-blocks', array(
		'label'       => 'Gutenberg Spiral-MCP',
		'description' => 'Editor de bloques: catálogo de bloques, edición por partes de contenidos, patrones y plantillas, patrones propios y, con un tema de bloques, plantillas y estilos globales.',
	) );
} );

/* -------------------------------------------------------------------------
 * Abilities
 * ---------------------------------------------------------------------- */

add_action( 'wp_abilities_api_init', function () {

	$target_props = array(
		'id'            => array( 'type' => 'integer', 'description' => 'ID de la página, entrada u otro contenido, o de un patrón propio (wp_block).' ),
		'template'      => array( 'type' => 'string', 'description' => 'En lugar de "id", con un tema de bloques: ID de plantilla o parte de plantilla, "tema//slug" (ver spiral-mcp/list-block-templates).' ),
		'template_type' => array( 'type' => 'string', 'enum' => array_keys( spiral_mcp_block_template_routes() ), 'default' => 'wp_template', 'description' => 'Con "template": wp_template (plantilla) o wp_template_part (parte: cabecera, pie…).' ),
	);
	$can_read_types = function () {
		return current_user_can( 'edit_posts' ) || current_user_can( 'edit_theme_options' );
	};

	/* 1. Catálogo de bloques ---------------------------------------------- */
	spiral_mcp_register_ability( 'spiral-mcp/list-block-types', array(
		'label'               => 'Listar tipos de bloque',
		'description'         => 'Lista los bloques de Gutenberg registrados en el sitio (núcleo, plugin Gutenberg y otros plugins): nombre (core/heading), título, categoría, si es dinámico (lo genera el servidor: basta el comentario, sin HTML), "parent"/"ancestor" (dónde puede ir) y "inner_blocks" si se sabe que admite hijos. Filtra con "search" y "category". Para sus atributos y un marcado de ejemplo usa spiral-mcp/get-block-type-schema.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => array( 'content', 'design' ),
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'search'   => array( 'type' => 'string', 'description' => 'Texto en el nombre, título o palabras clave.' ),
				'category' => array( 'type' => 'string', 'description' => 'text, media, design, widgets, theme, embed…' ),
			),
		),
		'permission_callback' => $can_read_types,
		'execute_callback'    => function ( $input = array() ) {
			$input  = (array) $input;
			$search = strtolower( (string) ( $input['search'] ?? '' ) );
			$cat    = (string) ( $input['category'] ?? '' );
			$out    = array();
			foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
				if ( '' !== $cat && $cat !== $type->category ) {
					continue;
				}
				if ( '' !== $search ) {
					$hay = strtolower( $name . ' ' . $type->title . ' ' . implode( ' ', (array) $type->keywords ) );
					if ( false === strpos( $hay, $search ) ) {
						continue;
					}
				}
				$item = array(
					'name'     => $name,
					'title'    => (string) $type->title,
					'category' => (string) $type->category,
					'dynamic'  => $type->is_dynamic(),
				);
				if ( ! empty( $type->parent ) ) {
					$item['parent'] = array_values( (array) $type->parent );
				}
				if ( ! empty( $type->ancestor ) ) {
					$item['ancestor'] = array_values( (array) $type->ancestor );
				}
				if ( ! empty( $type->allowed_blocks ) ) {
					$item['allowed_blocks'] = array_values( (array) $type->allowed_blocks );
				}
				if ( isset( $type->supports['inserter'] ) && false === $type->supports['inserter'] ) {
					$item['inserter'] = false;
				}
				$out[] = $item;
			}
			usort( $out, function ( $a, $b ) {
				return strcmp( $a['name'], $b['name'] );
			} );
			return array( 'total' => count( $out ), 'types' => $out );
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/get-block-type-schema', array(
		'label'               => 'Esquema de un tipo de bloque',
		'description'         => 'Devuelve la definición de un bloque: atributos (tipo, enum, default y "source" si se leen del HTML en vez del comentario), "supports" (color, tipografía, espaciado, align, anchor…), estilos, variaciones, contexto, dónde puede ir y si es dinámico. "markup_example" es un marcado válido de referencia (para los bloques estáticos comunes del núcleo) y "site_example" un bloque real de ese tipo copiado del contenido del sitio: cópialos al escribir bloques estáticos, porque el editor marca como "bloque no válido" el HTML que no coincide exactamente con lo que guardaría él (clases, etiquetas, orden).',
		'category'            => 'spiral-mcp-blocks',
		'group'               => array( 'content', 'design' ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'name' ),
			'properties' => array(
				'name' => array( 'type' => 'string', 'description' => 'Nombre del bloque, p. ej. core/heading.' ),
			),
		),
		'permission_callback' => $can_read_types,
		'execute_callback'    => function ( $input ) {
			$name = (string) ( $input['name'] ?? '' );
			if ( false === strpos( $name, '/' ) ) {
				$name = 'core/' . $name;
			}
			$type = WP_Block_Type_Registry::get_instance()->get_registered( $name );
			if ( ! $type ) {
				return new WP_Error( 'spiral_mcp_block_type_not_found', sprintf( 'El bloque "%s" no está registrado. Búscalo con spiral-mcp/list-block-types.', $name ) );
			}
			$examples = spiral_mcp_block_markup_examples();
			$out      = array(
				'name'             => $name,
				'title'            => (string) $type->title,
				'description'      => (string) $type->description,
				'category'         => (string) $type->category,
				'dynamic'          => $type->is_dynamic(),
				'attributes'       => (array) $type->attributes,
				'supports'         => (array) $type->supports,
				'styles'           => array_values( (array) $type->styles ),
				'variations'       => array_map( function ( $v ) {
					return array_intersect_key( (array) $v, array_flip( array( 'name', 'title', 'description', 'attributes', 'innerBlocks', 'isDefault', 'scope' ) ) );
				}, array_values( (array) $type->get_variations() ) ),
				'parent'           => $type->parent ? array_values( (array) $type->parent ) : null,
				'ancestor'         => $type->ancestor ? array_values( (array) $type->ancestor ) : null,
				'allowed_blocks'   => ! empty( $type->allowed_blocks ) ? array_values( (array) $type->allowed_blocks ) : null,
				'uses_context'     => array_values( (array) $type->uses_context ),
				'provides_context' => (array) $type->provides_context,
				'example'          => $type->example,
				'markup_example'   => $examples[ $name ] ?? ( $type->is_dynamic() ? '<!-- wp:' . preg_replace( '#^core/#', '', $name ) . ' /-->' : null ),
				'site_example'     => spiral_mcp_block_site_example( $name ),
			);
			return $out;
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	/* 2. Resumen, nodo y patch -------------------------------------------- */
	spiral_mcp_register_ability( 'spiral-mcp/get-block-outline', array(
		'label'               => 'Resumen de los bloques',
		'description'         => 'Devuelve los bloques de Gutenberg de un contenido o patrón propio ("id") o de una plantilla de un tema de bloques ("template") resumidos en una línea por bloque: ruta JSON Pointer (p. ej. /2/innerBlocks/0), nombre, atributos clave y un extracto del texto. Es el primer paso para editar: localiza aquí la ruta y usa spiral-mcp/get-block-node y spiral-mcp/patch-blocks, sin reescribir todo el contenido. No sirve para páginas maquetadas con YOOtheme o Elementor (usa sus abilities).',
		'category'            => 'spiral-mcp-blocks',
		'group'               => array( 'content', 'design' ),
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => $target_props,
		),
		'permission_callback' => 'spiral_mcp_blocks_target_can',
		'execute_callback'    => function ( $input = array() ) {
			$loaded = spiral_mcp_blocks_target_load( (array) $input );
			if ( is_wp_error( $loaded ) ) {
				return $loaded;
			}
			$lines = spiral_mcp_blocks_outline( $loaded['blocks'] );
			return $loaded['target'] + array(
				'blocks'  => count( $lines ),
				'outline' => $lines,
			);
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/get-block-node', array(
		'label'               => 'Obtener un bloque',
		'description'         => 'Devuelve el JSON de un bloque (blockName, attrs, innerBlocks, innerHTML, innerContent) por su ruta de spiral-mcp/get-block-outline, y su marcado ("markup"). "path": "" devuelve todos los bloques. En un bloque sin hijos el HTML está en innerHTML; con hijos, en innerContent (trozos de HTML y un null donde va cada hijo).',
		'category'            => 'spiral-mcp-blocks',
		'group'               => array( 'content', 'design' ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'path' ),
			'properties' => $target_props + array(
				'path' => array( 'type' => 'string', 'description' => 'Ruta JSON Pointer, p. ej. /0 o /1/innerBlocks/0.' ),
			),
		),
		'permission_callback' => 'spiral_mcp_blocks_target_can',
		'execute_callback'    => function ( $input ) {
			$loaded = spiral_mcp_blocks_target_load( (array) $input );
			if ( is_wp_error( $loaded ) ) {
				return $loaded;
			}
			$path = (string) ( $input['path'] ?? '' );
			$node = spiral_mcp_pointer_get( $loaded['blocks'], $path, spiral_mcp_blocks_hint() );
			if ( is_wp_error( $node ) ) {
				return $node;
			}
			$out = $loaded['target'] + array( 'path' => $path, 'node' => $node );
			if ( '' === $path ) {
				$out['markup'] = spiral_mcp_blocks_serialize( $loaded['blocks'] );
			} elseif ( is_array( $node ) && array_key_exists( 'blockName', $node ) ) {
				$out['markup'] = serialize_block( $node );
			}
			return $out;
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/patch-blocks', array(
		'label'               => 'Editar bloques por partes',
		'description'         => 'Aplica operaciones JSON Patch (RFC 6902) a los bloques de Gutenberg de un contenido o patrón propio ("id") o de una plantilla ("template"), sin reenviar todo el contenido. Rutas de spiral-mcp/get-block-outline. Operaciones: {"op":"replace","path":"/0/attrs/level","value":3} (en attrs, "replace" también crea el atributo si no estaba: los que valen su valor por defecto no aparecen en el comentario); {"op":"replace","path":"/1/innerHTML","value":"<p>Nuevo texto</p>"} (bloque sin hijos); {"op":"add","path":"/2","value":"<!-- wp:paragraph -->\\n<p>Texto</p>\\n<!-- /wp:paragraph -->"} (en una posición de lista, "value" puede ser marcado de bloques, uno o varios; "-" = al final; para hijos, "/1/innerBlocks/-"); {"op":"replace","path":"/3","value":"<marcado>"} (reemplaza un bloque entero); remove, move, copy y test (falla si el valor cambió). Se aplican en orden y es atómico. Al añadir o quitar hijos se ajusta innerContent solo. El servidor no puede comprobar que el HTML estático de un bloque coincida con sus atributos: copia el marcado de spiral-mcp/get-block-type-schema o de un bloque existente, o el editor lo mostrará como "bloque no válido". Sin permiso unfiltered_html se rechaza (403) el HTML que WordPress quitaría (script, iframe, on*). Contenido: crea una revisión (revision_id / undo_revision_id). Plantilla: guarda un snapshot ("snapshot_id") y, si era la del tema, crea su copia personalizada. Devuelve "warnings" (bloques no registrados, atributos desconocidos o no válidos, padre no permitido).',
		'category'            => 'spiral-mcp-blocks',
		'group'               => array( 'content', 'design' ),
		'log'                 => array(
			'type' => 'layout',
			'id'   => function ( $in ) {
				return ! empty( $in['id'] ) ? 'post:' . $in['id'] : 'template:' . ( $in['template'] ?? '' );
			},
		),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'operations' ),
			'properties' => $target_props + array(
				'operations' => array(
					'type'     => 'array',
					'minItems' => 1,
					'items'    => array(
						'type'       => 'object',
						'required'   => array( 'op' ),
						'properties' => array(
							'op'    => array( 'type' => 'string', 'enum' => array( 'add', 'remove', 'replace', 'move', 'copy', 'test' ) ),
							'path'  => array( 'type' => 'string' ),
							'from'  => array( 'type' => 'string' ),
							'value' => array( 'type' => array( 'string', 'integer', 'number', 'boolean', 'array', 'object', 'null' ) ),
						),
					),
				),
			),
		),
		'permission_callback' => 'spiral_mcp_blocks_target_can',
		'execute_callback'    => function ( $input ) {
			return spiral_mcp_blocks_patch_target( (array) $input, (array) ( $input['operations'] ?? array() ), 'patch-blocks' );
		},
		'meta'                => spiral_mcp_meta( false ),
	) );

	/* 3. Patrones ---------------------------------------------------------- */
	$pattern_type = get_post_type_object( 'wp_block' );

	spiral_mcp_register_ability( 'spiral-mcp/list-block-patterns', array(
		'label'               => 'Listar patrones de bloques',
		'description'         => 'Lista los patrones de bloques: los registrados por el núcleo, el tema y los plugins ("source": "registered", se identifican por "name") y los propios del sitio ("source": "user", posts wp_block identificados por "id"; "synced": true = sincronizado, sus cambios se ven en todos los sitios donde se usa). Sin el contenido: léelo con spiral-mcp/get-block-pattern. Para usar uno, spiral-mcp/insert-block-pattern.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => array( 'content', 'design' ),
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'source'   => array( 'type' => 'string', 'enum' => array( 'all', 'registered', 'user' ), 'default' => 'all' ),
				'search'   => array( 'type' => 'string' ),
				'category' => array( 'type' => 'string', 'description' => 'Slug de categoría (registrados) o nombre de categoría (propios).' ),
				'status'   => array( 'type' => 'string', 'enum' => array( 'any', 'publish', 'draft', 'trash' ), 'default' => 'any', 'description' => 'Estado de los propios ("any" no incluye la papelera).' ),
			),
		),
		'permission_callback' => $can_read_types,
		'execute_callback'    => function ( $input = array() ) {
			$input  = (array) $input;
			$source = (string) ( $input['source'] ?? 'all' );
			$search = strtolower( (string) ( $input['search'] ?? '' ) );
			$cat    = (string) ( $input['category'] ?? '' );
			$out    = array();
			if ( 'user' !== $source ) {
				foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
					$cats = array_values( (array) ( $pattern['categories'] ?? array() ) );
					if ( '' !== $cat && ! in_array( $cat, $cats, true ) ) {
						continue;
					}
					if ( '' !== $search && false === strpos( strtolower( $pattern['name'] . ' ' . $pattern['title'] . ' ' . ( $pattern['description'] ?? '' ) . ' ' . implode( ' ', (array) ( $pattern['keywords'] ?? array() ) ) ), $search ) ) {
						continue;
					}
					$item = array(
						'name'       => $pattern['name'],
						'source'     => 'registered',
						'title'      => $pattern['title'],
						'categories' => $cats,
					);
					foreach ( array( 'description', 'blockTypes', 'templateTypes', 'postTypes' ) as $key ) {
						if ( ! empty( $pattern[ $key ] ) ) {
							$item[ $key ] = $pattern[ $key ];
						}
					}
					if ( isset( $pattern['inserter'] ) && false === $pattern['inserter'] ) {
						$item['inserter'] = false;
					}
					$out[] = $item;
				}
			}
			if ( 'registered' !== $source ) {
				$status = (string) ( $input['status'] ?? 'any' );
				$args   = array(
					'post_type'      => 'wp_block',
					'post_status'    => 'any' === $status ? array( 'publish', 'draft', 'pending', 'private', 'future' ) : $status,
					'posts_per_page' => 200,
					'orderby'        => 'title',
					'order'          => 'ASC',
				);
				if ( '' !== $search ) {
					$args['s'] = $search;
				}
				if ( '' !== $cat ) {
					$args['tax_query'] = array( array( 'taxonomy' => 'wp_pattern_category', 'field' => 'name', 'terms' => $cat ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
				}
				foreach ( get_posts( $args ) as $post ) {
					if ( current_user_can( 'read_post', $post->ID ) ) {
						$out[] = spiral_mcp_block_pattern_summary( $post );
					}
				}
			}
			return array( 'total' => count( $out ), 'patterns' => $out );
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/get-block-pattern', array(
		'label'               => 'Obtener un patrón de bloques',
		'description'         => 'Devuelve un patrón con su contenido (marcado de bloques): uno registrado por "name" o uno propio (wp_block) por "id". Un patrón propio se edita por partes con spiral-mcp/patch-blocks {"id"} o entero con spiral-mcp/update-block-pattern.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => array( 'content', 'design' ),
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'name' => array( 'type' => 'string', 'description' => 'Nombre de un patrón registrado, p. ej. twentytwentyfive/hero.' ),
				'id'   => array( 'type' => 'integer', 'description' => 'ID de un patrón propio (wp_block).' ),
			),
		),
		'permission_callback' => function ( $input = array() ) use ( $can_read_types ) {
			$input = (array) $input;
			return ! empty( $input['id'] ) ? current_user_can( 'read_post', (int) $input['id'] ) : $can_read_types();
		},
		'execute_callback'    => function ( $input = array() ) {
			$input = (array) $input;
			if ( ! empty( $input['id'] ) ) {
				$post = spiral_mcp_block_pattern_post( $input['id'] );
				return is_wp_error( $post ) ? $post : spiral_mcp_block_pattern_summary( $post, true );
			}
			$name = (string) ( $input['name'] ?? '' );
			$pat  = '' !== $name ? WP_Block_Patterns_Registry::get_instance()->get_registered( $name ) : null;
			if ( ! $pat ) {
				return new WP_Error( 'spiral_mcp_pattern_not_found', 'Indica "name" de un patrón registrado o "id" de uno propio (ver spiral-mcp/list-block-patterns).' );
			}
			return array(
				'name'       => $pat['name'],
				'source'     => 'registered',
				'title'      => $pat['title'],
				'categories' => array_values( (array) ( $pat['categories'] ?? array() ) ),
				'content'    => (string) $pat['content'],
			);
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	$pattern_fields = array(
		'title'      => array( 'type' => 'string' ),
		'content'    => array( 'type' => 'string', 'description' => 'Marcado de bloques del patrón.' ),
		'synced'     => array( 'type' => 'boolean', 'description' => 'true = sincronizado (se inserta como referencia y un cambio se ve en todas partes); false = se inserta una copia.' ),
		'categories' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Nombres de categoría de patrón (se crean si no existen).' ),
		'status'     => array( 'type' => 'string', 'enum' => array( 'publish', 'draft' ) ),
	);

	spiral_mcp_register_ability( 'spiral-mcp/create-block-pattern', array(
		'label'               => 'Crear un patrón de bloques',
		'description'         => 'Crea un patrón propio (wp_block) a partir de marcado de bloques, publicado por defecto para que aparezca en el insertador. "synced" (por defecto true) decide si se inserta como referencia (un cambio del patrón se ve en todas partes) o como copia. Para usarlo en una página: spiral-mcp/insert-block-pattern.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => 'content',
		'log'                 => array( 'type' => 'post' ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'title', 'content' ),
			'properties' => $pattern_fields,
		),
		'permission_callback' => function () use ( $pattern_type ) {
			return $pattern_type && current_user_can( $pattern_type->cap->create_posts );
		},
		'execute_callback'    => function ( $input ) {
			$input = (array) $input;
			$prep  = spiral_mcp_blocks_prepare_markup( (string) $input['content'] );
			if ( is_wp_error( $prep ) ) {
				return $prep;
			}
			$status = (string) ( $input['status'] ?? 'publish' );
			if ( 'publish' === $status && ! current_user_can( get_post_type_object( 'wp_block' )->cap->publish_posts ) ) {
				$status = 'draft';
			}
			$id = wp_insert_post( wp_slash( array(
				'post_type'    => 'wp_block',
				'post_status'  => $status,
				'post_title'   => (string) $input['title'],
				'post_content' => $prep[0],
			) ), true );
			if ( is_wp_error( $id ) ) {
				return $id;
			}
			if ( false === ( $input['synced'] ?? true ) ) {
				update_post_meta( $id, 'wp_pattern_sync_status', 'unsynced' );
			}
			if ( isset( $input['categories'] ) ) {
				$res = spiral_mcp_block_pattern_set_categories( $id, (array) $input['categories'] );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
			}
			return spiral_mcp_block_pattern_summary( get_post( $id ) ) + array( 'warnings' => $prep[1] );
		},
		'meta'                => spiral_mcp_meta( false ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/update-block-pattern', array(
		'label'               => 'Editar un patrón de bloques',
		'description'         => 'Cambia los campos enviados de un patrón propio (wp_block): título, contenido entero (para cambios por partes usa spiral-mcp/patch-blocks {"id"}), sincronizado o no, categorías y estado. "untrash": true lo saca de la papelera. Título y contenido crean una revisión. Un cambio en un patrón sincronizado se ve en todos los contenidos que lo usan.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => 'content',
		'log'                 => array( 'type' => 'post' ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'id' ),
			'properties' => array( 'id' => array( 'type' => 'integer' ), 'untrash' => array( 'type' => 'boolean' ) ) + $pattern_fields,
		),
		'permission_callback' => function ( $input = array() ) {
			return current_user_can( 'edit_post', (int) ( ( (array) $input )['id'] ?? 0 ) );
		},
		'execute_callback'    => function ( $input ) {
			$input = (array) $input;
			$post  = spiral_mcp_block_pattern_post( $input['id'] ?? 0 );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			if ( ! empty( $input['untrash'] ) && 'trash' === $post->post_status ) {
				wp_untrash_post( $post->ID );
				$post = get_post( $post->ID );
			}
			$postarr  = array();
			$warnings = array();
			if ( isset( $input['title'] ) ) {
				$postarr['post_title'] = (string) $input['title'];
			}
			if ( isset( $input['content'] ) ) {
				$prep = spiral_mcp_blocks_prepare_markup( (string) $input['content'], $post->post_content );
				if ( is_wp_error( $prep ) ) {
					return $prep;
				}
				$postarr['post_content'] = $prep[0];
				$warnings                = $prep[1];
			}
			if ( isset( $input['status'] ) ) {
				if ( 'publish' === $input['status'] && ! current_user_can( get_post_type_object( 'wp_block' )->cap->publish_posts ) ) {
					return new WP_Error( 'spiral_mcp_forbidden', 'No tienes permiso para publicar patrones.' );
				}
				$postarr['post_status'] = (string) $input['status'];
			}
			if ( $postarr ) {
				$res = spiral_mcp_save( array( 'ID' => $post->ID ) + $postarr );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
			}
			if ( isset( $input['synced'] ) ) {
				if ( $input['synced'] ) {
					delete_post_meta( $post->ID, 'wp_pattern_sync_status' );
				} else {
					update_post_meta( $post->ID, 'wp_pattern_sync_status', 'unsynced' );
				}
			}
			if ( isset( $input['categories'] ) ) {
				$res = spiral_mcp_block_pattern_set_categories( $post->ID, (array) $input['categories'] );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
			}
			clean_post_cache( $post->ID );
			return spiral_mcp_block_pattern_summary( get_post( $post->ID ) ) + spiral_mcp_revision_info( $post->ID ) + array( 'warnings' => $warnings );
		},
		'meta'                => spiral_mcp_meta( false ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/delete-block-pattern', array(
		'label'               => 'Borrar un patrón de bloques',
		'description'         => 'Manda a la papelera un patrón propio (wp_block), o lo borra definitivamente con "force": true (irreversible). Exige "confirm": true. Devuelve "used_in": los contenidos que lo usan como patrón sincronizado; en ellos el bloque quedará roto ("contenido eliminado"): antes cambia esas referencias o conviértelas en copia.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => 'content',
		'log'                 => array( 'type' => 'post' ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'id', 'confirm' ),
			'properties' => array(
				'id'      => array( 'type' => 'integer' ),
				'force'   => array( 'type' => 'boolean', 'default' => false ),
				'confirm' => array( 'type' => 'boolean' ),
			),
		),
		'permission_callback' => function ( $input = array() ) {
			return current_user_can( 'delete_post', (int) ( ( (array) $input )['id'] ?? 0 ) );
		},
		'execute_callback'    => function ( $input ) {
			$input = (array) $input;
			$ok    = spiral_mcp_require_confirm( $input, 'borrar el patrón' );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$post = spiral_mcp_block_pattern_post( $input['id'] ?? 0 );
			if ( is_wp_error( $post ) ) {
				return $post;
			}
			$used  = spiral_mcp_block_pattern_usage( $post->ID );
			$force = ! empty( $input['force'] );
			$res   = $force ? wp_delete_post( $post->ID, true ) : wp_trash_post( $post->ID );
			if ( ! $res ) {
				return new WP_Error( 'spiral_mcp_delete_failed', 'No se pudo borrar el patrón.' );
			}
			return array(
				'id'      => (int) $post->ID,
				'deleted' => $force,
				'trashed' => ! $force,
				'used_in' => $used,
			);
		},
		'meta'                => spiral_mcp_meta( false, true, false ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/insert-block-pattern', array(
		'label'               => 'Insertar un patrón de bloques',
		'description'         => 'Inserta un patrón en un contenido ("id") o una plantilla ("template") en la posición "path" de una lista de bloques (por defecto "/-", al final; "/0" al principio; "/2/innerBlocks/-" dentro de un bloque). Un patrón registrado ("name") o propio no sincronizado se inserta como copia de sus bloques, editable después con spiral-mcp/patch-blocks. Uno propio sincronizado ("pattern_id") se inserta como referencia (bloque core/block) salvo "as_copy": true. Mismo guardado que spiral-mcp/patch-blocks (revisión o snapshot).',
		'category'            => 'spiral-mcp-blocks',
		'group'               => array( 'content', 'design' ),
		'log'                 => array(
			'type' => 'layout',
			'id'   => function ( $in ) {
				return ! empty( $in['id'] ) ? 'post:' . $in['id'] : 'template:' . ( $in['template'] ?? '' );
			},
		),
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => $target_props + array(
				'name'       => array( 'type' => 'string', 'description' => 'Nombre de un patrón registrado.' ),
				'pattern_id' => array( 'type' => 'integer', 'description' => 'ID de un patrón propio (wp_block).' ),
				'path'       => array( 'type' => 'string', 'default' => '/-' ),
				'as_copy'    => array( 'type' => 'boolean', 'default' => false, 'description' => 'Con un patrón sincronizado: insertar una copia en vez de la referencia.' ),
			),
		),
		'permission_callback' => 'spiral_mcp_blocks_target_can',
		'execute_callback'    => function ( $input = array() ) {
			$input = (array) $input;
			if ( ! empty( $input['pattern_id'] ) ) {
				$post = spiral_mcp_block_pattern_post( $input['pattern_id'] );
				if ( is_wp_error( $post ) ) {
					return $post;
				}
				if ( 'publish' !== $post->post_status ) {
					return new WP_Error( 'spiral_mcp_pattern_unpublished', 'El patrón no está publicado: publícalo con spiral-mcp/update-block-pattern {"status": "publish"} antes de insertarlo.' );
				}
				$synced = 'unsynced' !== get_post_meta( $post->ID, 'wp_pattern_sync_status', true );
				$markup = $synced && empty( $input['as_copy'] ) ? '<!-- wp:block {"ref":' . (int) $post->ID . '} /-->' : $post->post_content;
			} else {
				$pat = ! empty( $input['name'] ) ? WP_Block_Patterns_Registry::get_instance()->get_registered( (string) $input['name'] ) : null;
				if ( ! $pat ) {
					return new WP_Error( 'spiral_mcp_pattern_not_found', 'Indica "name" de un patrón registrado o "pattern_id" de uno propio (ver spiral-mcp/list-block-patterns).' );
				}
				$markup = (string) $pat['content'];
			}
			$path = (string) ( $input['path'] ?? '/-' );
			if ( ! spiral_mcp_blocks_is_list_position( $path ) ) {
				return new WP_Error( 'spiral_mcp_bad_path', '"path" debe ser una posición de una lista de bloques: "/-", "/0", "/2/innerBlocks/-"…' );
			}
			return spiral_mcp_blocks_patch_target( $input, array( array( 'op' => 'add', 'path' => $path, 'value' => $markup ) ), 'insert-block-pattern' );
		},
		'meta'                => spiral_mcp_meta( false ),
	) );

	/* 4. Plantillas (tema de bloques) -------------------------------------- */
	$can_theme = function () {
		return current_user_can( 'edit_theme_options' );
	};

	spiral_mcp_register_ability( 'spiral-mcp/list-block-templates', array(
		'requires'            => 'block_theme',
		'label'               => 'Listar plantillas del tema de bloques',
		'description'         => 'Lista las plantillas (wp_template: index, single, page, home, 404, archive…) y las partes de plantilla (wp_template_part: header, footer…, con su "area") del tema de bloques activo. "source": "theme" = el archivo del tema sin cambios; "custom" = guardada en la base de datos ("customized": true si personaliza una del tema, que spiral-mcp/reset-block-template devuelve al original). Lee una con spiral-mcp/get-block-template o spiral-mcp/get-block-outline {"template"}.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => 'design',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'template_type' => array( 'type' => 'string', 'enum' => array( 'all', 'wp_template', 'wp_template_part' ), 'default' => 'all' ),
				'area'          => array( 'type' => 'string', 'description' => 'Solo partes de esa área: header, footer, uncategorized…' ),
			),
		),
		'permission_callback' => $can_theme,
		'execute_callback'    => function ( $input = array() ) {
			$input = (array) $input;
			$type  = (string) ( $input['template_type'] ?? 'all' );
			$out   = array();
			foreach ( array_keys( spiral_mcp_block_template_routes() ) as $t ) {
				if ( 'all' !== $type && $type !== $t ) {
					continue;
				}
				$query = 'wp_template_part' === $t && ! empty( $input['area'] ) ? array( 'area' => (string) $input['area'] ) : array();
				foreach ( get_block_templates( $query, $t ) as $template ) {
					$out[] = spiral_mcp_block_template_summary( $template );
				}
			}
			return array( 'theme' => get_stylesheet(), 'total' => count( $out ), 'templates' => $out );
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/get-block-template', array(
		'requires'            => 'block_theme',
		'label'               => 'Obtener una plantilla',
		'description'         => 'Devuelve una plantilla o parte de plantilla del tema de bloques con su contenido (marcado de bloques). Para editarla por partes usa spiral-mcp/get-block-outline y spiral-mcp/patch-blocks con "template"; entera, spiral-mcp/update-block-template.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => 'design',
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'id' ),
			'properties' => array(
				'id'            => array( 'type' => 'string', 'description' => '"tema//slug", p. ej. twentytwentyfive//index.' ),
				'template_type' => $target_props['template_type'],
			),
		),
		'permission_callback' => $can_theme,
		'execute_callback'    => function ( $input ) {
			$template = spiral_mcp_block_template_get( $input['id'] ?? '', (string) ( $input['template_type'] ?? 'wp_template' ) );
			if ( is_wp_error( $template ) ) {
				return $template;
			}
			return spiral_mcp_block_template_summary( $template ) + array( 'content' => $template->content );
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/create-block-template', array(
		'requires'            => 'block_theme',
		'label'               => 'Crear una plantilla',
		'description'         => 'Crea una plantilla (wp_template) o una parte de plantilla (wp_template_part, con "area": header, footer o uncategorized) en el tema de bloques activo. El "slug" decide dónde se usa una plantilla según la jerarquía de WordPress (p. ej. "page-contacto", "single-producto", "category-noticias"); una plantilla personalizada que se elige a mano en cada página usa cualquier otro slug. Para cambiar una que ya existe, spiral-mcp/update-block-template. Guarda un snapshot (restaurarlo la borra).',
		'category'            => 'spiral-mcp-blocks',
		'group'               => 'design',
		'log'                 => array( 'type' => 'block_template', 'id' => 'slug' ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'slug', 'content' ),
			'properties' => array(
				'template_type' => $target_props['template_type'],
				'slug'          => array( 'type' => 'string' ),
				'title'         => array( 'type' => 'string' ),
				'description'   => array( 'type' => 'string' ),
				'content'       => array( 'type' => 'string', 'description' => 'Marcado de bloques. En una plantilla, las partes se incluyen con <!-- wp:template-part {"slug":"header","area":"header"} /--> y el contenido de la página con <!-- wp:post-content /-->.' ),
				'area'          => array( 'type' => 'string', 'description' => 'Solo partes: header, footer, uncategorized…' ),
			),
		),
		'permission_callback' => $can_theme,
		'execute_callback'    => function ( $input ) {
			$input  = (array) $input;
			$type   = (string) ( $input['template_type'] ?? 'wp_template' );
			$routes = spiral_mcp_block_template_routes();
			if ( ! isset( $routes[ $type ] ) ) {
				return new WP_Error( 'spiral_mcp_bad_template_type', '"template_type" debe ser wp_template o wp_template_part.' );
			}
			$slug = sanitize_title( (string) $input['slug'] );
			if ( '' === $slug ) {
				return new WP_Error( 'spiral_mcp_bad_template', '"slug" no válido.' );
			}
			$id = get_stylesheet() . '//' . $slug;
			if ( get_block_template( $id, $type ) ) {
				return new WP_Error( 'spiral_mcp_template_exists', sprintf( 'Ya existe "%s"; cámbiala con spiral-mcp/update-block-template.', $id ) );
			}
			$prep = spiral_mcp_blocks_prepare_markup( (string) $input['content'] );
			if ( is_wp_error( $prep ) ) {
				return $prep;
			}
			$snapshot = spiral_mcp_snapshot_take( 'block_template', spiral_mcp_block_template_ref( $type, $id ), null, 'create-block-template' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			$fields = array(
				'slug'    => $slug,
				'title'   => (string) ( $input['title'] ?? $slug ),
				'content' => $prep[0],
			);
			if ( isset( $input['description'] ) ) {
				$fields['description'] = (string) $input['description'];
			}
			if ( 'wp_template_part' === $type ) {
				$fields['area'] = (string) ( $input['area'] ?? 'uncategorized' );
			}
			$res = spiral_mcp_blocks_rest( 'POST', $routes[ $type ], $fields );
			if ( is_wp_error( $res ) ) {
				global $wpdb;
				$wpdb->delete( spiral_mcp_table( 'snapshots' ), array( 'id' => (int) $snapshot ), array( '%d' ) );
				return $res;
			}
			$template = get_block_template( $id, $type );
			return ( $template ? spiral_mcp_block_template_summary( $template ) : array( 'id' => $id ) ) + array(
				'snapshot_id' => $snapshot,
				'warnings'    => $prep[1],
			);
		},
		'meta'                => spiral_mcp_meta( false ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/update-block-template', array(
		'requires'            => 'block_theme',
		'label'               => 'Cambiar una plantilla',
		'description'         => 'Cambia los campos enviados de una plantilla o parte de plantilla: título, descripción, "area" (partes) o el contenido entero (lee antes con spiral-mcp/get-block-template; para cambios por partes es mejor spiral-mcp/patch-blocks con "template"). Si es la del tema sin cambios, se crea su copia personalizada (el archivo del tema no se toca y spiral-mcp/reset-block-template vuelve a él). Guarda un snapshot ("snapshot_id") y una revisión. Se ve al momento en todas las páginas que usan la plantilla.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => 'design',
		'log'                 => array( 'type' => 'block_template', 'id' => 'id' ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'id' ),
			'properties' => array(
				'id'            => array( 'type' => 'string' ),
				'template_type' => $target_props['template_type'],
				'title'         => array( 'type' => 'string' ),
				'description'   => array( 'type' => 'string' ),
				'content'       => array( 'type' => 'string' ),
				'area'          => array( 'type' => 'string' ),
			),
		),
		'permission_callback' => $can_theme,
		'execute_callback'    => function ( $input ) {
			$input    = (array) $input;
			$template = spiral_mcp_block_template_get( $input['id'] ?? '', (string) ( $input['template_type'] ?? 'wp_template' ) );
			if ( is_wp_error( $template ) ) {
				return $template;
			}
			$fields   = array();
			$warnings = array();
			foreach ( array( 'title', 'description' ) as $key ) {
				if ( isset( $input[ $key ] ) ) {
					$fields[ $key ] = (string) $input[ $key ];
				}
			}
			if ( isset( $input['area'] ) && 'wp_template_part' === $template->type ) {
				$fields['area'] = (string) $input['area'];
			}
			if ( isset( $input['content'] ) ) {
				$prep = spiral_mcp_blocks_prepare_markup( (string) $input['content'], $template->content );
				if ( is_wp_error( $prep ) ) {
					return $prep;
				}
				$fields['content'] = $prep[0];
				$warnings          = $prep[1];
			}
			if ( ! $fields ) {
				return new WP_Error( 'spiral_mcp_nothing', 'No se envió ningún campo para actualizar.' );
			}
			$out = spiral_mcp_block_template_write( $template, $fields, 'update-block-template' );
			return is_wp_error( $out ) ? $out : $out + array( 'warnings' => $warnings );
		},
		'meta'                => spiral_mcp_meta( false ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/reset-block-template', array(
		'requires'            => 'block_theme',
		'label'               => 'Restablecer o borrar una plantilla',
		'description'         => 'Quita los cambios de una plantilla o parte personalizada ("customized": true) y vuelve a la del tema, o borra una plantilla creada en el sitio (sin archivo en el tema). Exige "confirm": true. Guarda antes un snapshot ("snapshot_id") para deshacerlo con spiral-mcp/restore-snapshot.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => 'design',
		'log'                 => array( 'type' => 'block_template', 'id' => 'id' ),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'id', 'confirm' ),
			'properties' => array(
				'id'            => array( 'type' => 'string' ),
				'template_type' => $target_props['template_type'],
				'confirm'       => array( 'type' => 'boolean' ),
			),
		),
		'permission_callback' => $can_theme,
		'execute_callback'    => function ( $input ) {
			$input = (array) $input;
			$ok    = spiral_mcp_require_confirm( $input, 'restablecer la plantilla' );
			if ( is_wp_error( $ok ) ) {
				return $ok;
			}
			$template = spiral_mcp_block_template_get( $input['id'] ?? '', (string) ( $input['template_type'] ?? 'wp_template' ) );
			if ( is_wp_error( $template ) ) {
				return $template;
			}
			if ( 'custom' !== $template->source ) {
				return new WP_Error( 'spiral_mcp_nothing', 'Esta plantilla es la del tema y no tiene cambios: no hay nada que restablecer.' );
			}
			$had_file = (bool) $template->has_theme_file;
			$snapshot = spiral_mcp_snapshot_capture( 'block_template', spiral_mcp_block_template_ref( $template->type, $template->id ), 'reset-block-template' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			$routes = spiral_mcp_block_template_routes();
			$res    = spiral_mcp_blocks_rest( 'DELETE', $routes[ $template->type ] . '/' . $template->id, array( 'force' => true ) );
			if ( is_wp_error( $res ) ) {
				global $wpdb;
				$wpdb->delete( spiral_mcp_table( 'snapshots' ), array( 'id' => (int) $snapshot ), array( '%d' ) );
				return $res;
			}
			$now = get_block_template( $template->id, $template->type );
			return array(
				'id'          => $template->id,
				'reset'       => $had_file,
				'deleted'     => ! $had_file,
				'now'         => $now ? spiral_mcp_block_template_summary( $now ) : null,
				'snapshot_id' => $snapshot,
			);
		},
		'meta'                => spiral_mcp_meta( false, true, false ),
	) );

	/* 5. Estilos globales (tema de bloques) -------------------------------- */
	spiral_mcp_register_ability( 'spiral-mcp/get-global-styles', array(
		'requires'            => 'block_theme',
		'label'               => 'Leer los estilos globales',
		'description'         => 'Devuelve los estilos globales del tema de bloques (Apariencia > Editor > Estilos): "settings" y "styles" del usuario, es decir, lo cambiado sobre el theme.json del tema (paleta, tipografías, tamaños, espaciado, estilos de elementos y de bloques), y las variaciones de estilo que trae el tema ("variations"). Con "merged": true añade el resultado final (tema + usuario), útil para ver los slugs de la paleta y las fuentes disponibles. Se cambian con spiral-mcp/update-global-styles.',
		'category'            => 'spiral-mcp-blocks',
		'group'               => 'design',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'merged' => array( 'type' => 'boolean', 'default' => false ),
			),
		),
		'permission_callback' => $can_theme,
		'execute_callback'    => function ( $input = array() ) {
			$input = (array) $input;
			$out   = array(
				'theme' => get_stylesheet(),
				'id'    => spiral_mcp_global_styles_id(),
			) + spiral_mcp_global_styles_user();
			$out['variations'] = array_map( function ( $v ) {
				return array(
					'title'       => (string) ( $v['title'] ?? '' ),
					'description' => (string) ( $v['description'] ?? '' ),
				);
			}, array_values( (array) WP_Theme_JSON_Resolver::get_style_variations() ) );
			if ( ! empty( $input['merged'] ) ) {
				$out['merged'] = array(
					'settings' => wp_get_global_settings(),
					'styles'   => wp_get_global_styles(),
				);
			}
			return $out;
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/update-global-styles', array(
		'requires'            => 'block_theme',
		'label'               => 'Cambiar los estilos globales',
		'description'         => 'Cambia los estilos globales del tema de bloques. Por defecto mezcla "settings" y "styles" con los actuales (los objetos se mezclan, las listas como la paleta se reemplazan enteras y null borra una clave); con "mode": "replace" los sustituye. "variation" aplica una variación de estilo del tema por su título (ver spiral-mcp/get-global-styles) y después mezcla lo demás. Ejemplos: {"styles": {"color": {"background": "var:preset|color|base"}}}; {"settings": {"color": {"palette": {"theme": [...]}}}}; {"styles": {"blocks": {"core/button": {"border": {"radius": "8px"}}}}}. Sin unfiltered_html WordPress quita lo inseguro (CSS con etiquetas). Se ve al momento en todo el sitio. Guarda un snapshot ("snapshot_id").',
		'category'            => 'spiral-mcp-blocks',
		'group'               => 'design',
		'log'                 => array( 'type' => 'global_styles' ),
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'settings'  => array( 'type' => 'object' ),
				'styles'    => array( 'type' => 'object' ),
				'mode'      => array( 'type' => 'string', 'enum' => array( 'merge', 'replace' ), 'default' => 'merge' ),
				'variation' => array( 'type' => 'string', 'description' => 'Título de una variación de estilo del tema.' ),
			),
		),
		'permission_callback' => $can_theme,
		'execute_callback'    => function ( $input = array() ) {
			$input = (array) $input;
			if ( ! isset( $input['settings'] ) && ! isset( $input['styles'] ) && empty( $input['variation'] ) ) {
				return new WP_Error( 'spiral_mcp_nothing', 'Envía "settings", "styles" o "variation".' );
			}
			$current = spiral_mcp_global_styles_user();
			$base    = 'replace' === ( $input['mode'] ?? 'merge' ) ? array( 'settings' => array(), 'styles' => array() ) : $current;
			if ( ! empty( $input['variation'] ) ) {
				$found = null;
				foreach ( (array) WP_Theme_JSON_Resolver::get_style_variations() as $variation ) {
					if ( 0 === strcasecmp( (string) ( $variation['title'] ?? '' ), (string) $input['variation'] ) ) {
						$found = $variation;
						break;
					}
				}
				if ( ! $found ) {
					return new WP_Error( 'spiral_mcp_variation_not_found', sprintf( 'El tema no tiene la variación "%s" (ver "variations" en spiral-mcp/get-global-styles).', $input['variation'] ) );
				}
				$base = array(
					'settings' => (array) ( $found['settings'] ?? array() ),
					'styles'   => (array) ( $found['styles'] ?? array() ),
				);
			}
			$settings = spiral_mcp_blocks_merge( $base['settings'], (array) ( $input['settings'] ?? array() ) );
			$styles   = spiral_mcp_blocks_merge( $base['styles'], (array) ( $input['styles'] ?? array() ) );
			$snapshot = spiral_mcp_snapshot_take( 'global_styles', get_stylesheet(), $current, 'update-global-styles' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			$res = spiral_mcp_global_styles_write( $settings, $styles );
			if ( is_wp_error( $res ) ) {
				global $wpdb;
				$wpdb->delete( spiral_mcp_table( 'snapshots' ), array( 'id' => (int) $snapshot ), array( '%d' ) );
				return $res;
			}
			return array( 'theme' => get_stylesheet(), 'updated' => true ) + spiral_mcp_global_styles_user() + array( 'snapshot_id' => $snapshot );
		},
		'meta'                => spiral_mcp_meta( false ),
	) );
} );
