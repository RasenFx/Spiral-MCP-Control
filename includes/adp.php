<?php
/**
 * Advanced Dynamic Pricing for WooCommerce (Fase 17): reglas de precios y descuentos, y
 * ajustes del plugin. Solo si el plugin (AlgolPlus, 5.0+) y WooCommerce están activos.
 *
 * Dos partes:
 * 1. Reglas (abilities adp/* que registra el propio plugin, grupo "shop"): filtro del core
 *    wp_register_ability_args, como con Elementor y SCF. El plugin exige manage_woocommerce,
 *    que el rol del agente nunca tiene: Spiral exige spiral_mcp_shop y acepta también
 *    edit_others_posts (la nativa de los productos en Spiral). Añade auditoría, un snapshot de
 *    cada regla antes de tocarla (kind "adp_rule": la fila entera de la tabla wdp_rules, también
 *    si está borrada, porque el plugin borra marcando deleted = 1), "confirm" al borrar, kses en
 *    los textos que se muestran en la tienda, purga de caché y el catálogo de Ajustes > Spiral-MCP.
 * 2. Ajustes (abilities propias, grupo "shop"): get-pricing-settings y update-pricing-settings
 *    sobre la opción wdp_settings, con las clases de opción del plugin (validan cada valor) y
 *    snapshot (kind "adp_settings"). El plugin no tiene abilities para sus ajustes.
 *
 * @package Spiral_MCP_Control
 */

defined( 'ABSPATH' ) || exit;

/* -------------------------------------------------------------------------
 * Helpers
 * ---------------------------------------------------------------------- */

/** ¿Advanced Dynamic Pricing está activo con la API que se usa aquí? */
function spiral_mcp_adp_active() {
	return defined( 'WC_ADP_VERSION' ) && function_exists( 'adp_context' ) && class_exists( 'ADP\BaseVersion\Includes\Database\Repository\RuleRepository' );
}

/** Tabla de reglas del plugin. */
function spiral_mcp_adp_table() {
	global $wpdb;
	return $wpdb->prefix . 'wdp_rules';
}

/** Permiso nativo de las reglas: el del plugin (manage_woocommerce) o el de los productos en Spiral. */
function spiral_mcp_adp_can_manage() {
	return current_user_can( 'manage_woocommerce' ) || current_user_can( 'edit_others_posts' );
}

/** ¿El usuario puede escribir HTML sin filtrar? Misma regla que los layouts. */
function spiral_mcp_adp_unfiltered() {
	return current_user_can( 'unfiltered_html' ) || current_user_can( 'spiral_mcp_code' );
}

/**
 * Campos de las abilities adp/rule-* que son textos mostrados en la tienda o en el pedido.
 * Solo estos pasan por kses: en "conditions" hay operadores ("<", ">=") que kses estropearía.
 */
function spiral_mcp_adp_text_fields() {
	return array( 'title', 'table_message', 'sale_badge', 'discount_message', 'cart_item_message', 'long_discount_message', 'cart_notice', 'timer_message', 'offer_message', 'fee_name', 'coupon_name', 'gift_coupon_name', 'auto_add_coupon_name', 'pro_adjustment_name' );
}

/** Fila cruda de una regla (también si está marcada como borrada) o null. */
function spiral_mcp_adp_rule_row( $rule_id ) {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . spiral_mcp_adp_table() . ' WHERE id = %d', (int) $rule_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return $row ? $row : null;
}

/** IDs de regla de una entrada: "rule_id" y/o "rule_ids" (que algunos clientes mandan como texto JSON). */
function spiral_mcp_adp_input_ids( array $input ) {
	$ids  = array();
	$many = $input['rule_ids'] ?? null;
	if ( is_string( $many ) ) {
		$many = json_decode( $many, true );
	}
	if ( is_array( $many ) && $many ) {
		$ids = array_map( 'intval', $many );
	} elseif ( ! empty( $input['rule_id'] ) ) {
		$ids[] = (int) $input['rule_id'];
	}
	return array_slice( array_values( array_unique( array_filter( $ids ) ) ), 0, 100 );
}

/** Vacía las cachés del plugin y pone al día la tabla de reglas "solo producto" de una regla. */
function spiral_mcp_adp_after_rule_write( $rule_id, $row ) {
	if ( class_exists( 'ADP\BaseVersion\Includes\Cache\CacheHelper' ) ) {
		\ADP\BaseVersion\Includes\Cache\CacheHelper::flushRulesCache();
	}
	if ( ! class_exists( 'ADP\BaseVersion\Includes\Database\Repository\PersistentRuleRepository' ) ) {
		return;
	}
	try {
		$persistent = new \ADP\BaseVersion\Includes\Database\Repository\PersistentRuleRepository();
		// Lo mismo que ajax_save_rule(): solo una regla persistente activa tiene filas en esa tabla.
		if ( $row && 'persistent' === ( $row['rule_type'] ?? '' ) && empty( $row['deleted'] ) && ! empty( $row['enabled'] ) ) {
			$persistent->addRule( $persistent->getAddRuleData( (int) $rule_id, adp_context() ), (int) $rule_id );
		} else {
			$persistent->removeRule( (int) $rule_id );
		}
	} catch ( Throwable $e ) {
		// El recálculo necesita el carrito de WooCommerce; sin él, el plugin lo rehace al guardar la regla en su editor.
		unset( $e );
	}
}

/* -------------------------------------------------------------------------
 * Snapshots
 * ---------------------------------------------------------------------- */

/** Estado de una regla: su fila entera. ref = ID de la regla. null = no existe. */
function spiral_mcp_adp_rule_capture( $ref ) {
	return spiral_mcp_adp_rule_row( (int) $ref );
}

/** Devuelve una regla a la fila guardada; null = se creó después: se borra como lo hace el plugin. */
function spiral_mcp_adp_rule_restore( $ref, $data ) {
	global $wpdb;
	if ( ! spiral_mcp_adp_active() ) {
		return new WP_Error( 'spiral_mcp_adp_inactive', 'Advanced Dynamic Pricing no está activo: no se pueden restaurar sus reglas.' );
	}
	$id      = (int) $ref;
	$current = spiral_mcp_adp_rule_row( $id );
	if ( null === $data ) {
		if ( $current && empty( $current['deleted'] ) ) {
			( new \ADP\BaseVersion\Includes\Database\Repository\RuleRepository() )->markRuleAsDeleted( $id );
		}
		spiral_mcp_adp_after_rule_write( $id, null );
		return array( 'rule_id' => $id, 'exists' => false );
	}
	$row = (array) $data;
	unset( $row['id'] );
	// phpcs:disable WordPress.DB.DirectDatabaseQuery
	if ( $current ) {
		$ok = $wpdb->update( spiral_mcp_adp_table(), $row, array( 'id' => $id ) );
	} else {
		$ok = $wpdb->insert( spiral_mcp_adp_table(), array( 'id' => $id ) + $row );
	}
	// phpcs:enable
	if ( false === $ok ) {
		return new WP_Error( 'spiral_mcp_adp_restore_failed', 'No se pudo escribir la regla en la tabla del plugin: ' . $wpdb->last_error );
	}
	spiral_mcp_adp_after_rule_write( $id, $row );
	return array( 'rule_id' => $id, 'exists' => empty( $row['deleted'] ), 'enabled' => ! empty( $row['enabled'] ) );
}

add_filter( 'spiral_mcp_snapshot_kinds', function ( $kinds ) {
	if ( ! spiral_mcp_adp_active() ) {
		return $kinds;
	}
	$kinds['adp_rule']     = array(
		'group'   => 'shop',
		'cap'     => 'edit_others_posts',
		'capture' => 'spiral_mcp_adp_rule_capture',
		'restore' => 'spiral_mcp_adp_rule_restore',
	);
	$kinds['adp_settings'] = array(
		'group'   => 'shop',
		'cap'     => 'edit_theme_options',
		'capture' => function () {
			return get_option( 'wdp_settings', null );
		},
		'restore' => function ( $ref, $data ) {
			if ( null === $data || false === $data ) {
				delete_option( 'wdp_settings' );
			} else {
				update_option( 'wdp_settings', $data );
			}
			if ( class_exists( 'ADP\BaseVersion\Includes\Cache\CacheHelper' ) ) {
				\ADP\BaseVersion\Includes\Cache\CacheHelper::flush();
			}
			return array( 'settings' => is_array( $data ) ? count( $data ) : 0 );
		},
	);
	return $kinds;
} );

/* -------------------------------------------------------------------------
 * Envoltorio de las abilities adp/* (reglas)
 * ---------------------------------------------------------------------- */

// Texto de la categoría en Ajustes > Spiral-MCP > Abilities.
add_filter( 'spiral_mcp_external_notes', function ( $notes ) {
	$notes['adp-pricing-rules'] = 'Herramientas de Advanced Dynamic Pricing for WooCommerce, que el plugin registra por su cuenta y solo permite con manage_woocommerce. Spiral-MCP las abre al agente con su permiso de tienda (spiral_mcp_shop) y les añade el registro de actividad, un snapshot de cada regla antes de cambiarla, "confirm" al borrar y la purga de caché. Una desactivada aquí deja de publicarse en el MCP y responde 403 si se llama igualmente. adp/rule-create hace lo mismo que las adp/rule-<tipo>: puedes dejar activo solo uno de los dos juegos.';
	return $notes;
} );

add_filter( 'wp_register_ability_args', function ( $args, $name ) {
	if ( ! is_array( $args ) || 0 !== strpos( (string) $name, 'adp/' ) || ! function_exists( 'spiral_mcp_ability_catalog' ) ) {
		return $args;
	}
	$annotations = (array) ( $args['meta']['annotations'] ?? array() );
	$read        = ! empty( $annotations['readonly'] );
	$destructive = ! empty( $annotations['destructive'] );
	$groups      = array( 'shop' );
	$enabled     = ! in_array( $name, spiral_mcp_disabled_abilities(), true );
	$action      = substr( (string) $name, 4 );
	$log         = array(
		'type' => 'adp_rule',
		'id'   => function ( $input, $result ) {
			$ids = spiral_mcp_adp_input_ids( (array) $input );
			if ( ! $ids && is_array( $result ) && ! empty( $result['rule_id'] ) ) {
				$ids = array( (int) $result['rule_id'] );
			}
			return implode( ',', $ids );
		},
	);

	$description = (string) ( $args['description'] ?? '' );
	if ( $destructive ) {
		$description .= ' Spiral: exige "confirm": true. Antes guarda un snapshot de cada regla (snapshot_id / snapshot_ids), restaurable con spiral-mcp/restore-snapshot.';
		if ( is_array( $args['input_schema'] ?? null ) ) {
			$args['input_schema']['properties']['confirm'] = array( 'type' => 'boolean', 'description' => 'Debe ser true.' );
		}
	} elseif ( ! $read ) {
		$description .= ' Spiral: guarda antes un snapshot de la regla (snapshot_id; snapshot_ids con rule_ids) restaurable con spiral-mcp/restore-snapshot; el de una regla recién creada, al restaurarlo, la borra. Sin unfiltered_html, los textos (mensajes, etiquetas, nombres de cupón) pasan por wp_kses_post.';
	} elseif ( 'adp/reference-get' === $name ) {
		$description .= ' Los nombres de productos y categorías los dan spiral-mcp/list-products y spiral-mcp/list-terms; los ajustes generales del plugin, spiral-mcp/get-pricing-settings.';
	}
	$args['description'] = $description;

	spiral_mcp_ability_catalog( $name, array(
		'label'       => (string) ( $args['label'] ?? $name ),
		'description' => $description,
		'category'    => (string) ( $args['category'] ?? 'adp-pricing-rules' ),
		'groups'      => $groups,
		'kind'        => $read ? 'read' : ( $destructive ? 'destructive' : 'write' ),
		'enabled'     => $enabled,
		'available'   => true,
		'requires'    => '',
		'external'    => true,
	) );

	$args['permission_callback'] = function ( $input = null ) use ( $groups, $enabled ) {
		return $enabled && spiral_mcp_user_can_any( $groups ) && spiral_mcp_adp_can_manage();
	};
	if ( ! $enabled ) {
		$args['meta']['show_in_rest']  = false;
		$args['meta']['mcp']['public'] = false;
	}

	if ( isset( $args['execute_callback'] ) ) {
		$execute                  = $args['execute_callback'];
		$args['execute_callback'] = function ( $input = null ) use ( $name, $execute, $log, $read, $destructive, $action ) {
			if ( $read ) {
				$result = call_user_func( $execute, $input );
				return is_wp_error( $result ) ? spiral_mcp_error_status( $result ) : $result;
			}
			$run    = function ( $input ) use ( $execute, $destructive, $action ) {
				global $wpdb;
				$input = (array) $input;
				if ( $destructive ) {
					$confirm = spiral_mcp_require_confirm( $input, 'borrar la regla' );
					if ( is_wp_error( $confirm ) ) {
						return $confirm;
					}
					unset( $input['confirm'] );
				}
				$warnings = array();
				if ( ! spiral_mcp_adp_unfiltered() ) {
					foreach ( spiral_mcp_adp_text_fields() as $key ) {
						if ( isset( $input[ $key ] ) && is_string( $input[ $key ] ) ) {
							$clean = wp_kses_post( $input[ $key ] );
							if ( $clean !== $input[ $key ] ) {
								$warnings[]    = sprintf( '"%s": se ha filtrado HTML no permitido (sin unfiltered_html).', $key );
								$input[ $key ] = $clean;
							}
						}
					}
				}
				// Snapshot de cada regla que existe, antes de tocarla.
				$snapshots = array();
				foreach ( spiral_mcp_adp_input_ids( $input ) as $id ) {
					$row = spiral_mcp_adp_rule_row( $id );
					if ( ! $row || ! empty( $row['deleted'] ) ) {
						continue; // el plugin responde "no existe"
					}
					$snapshot = spiral_mcp_snapshot_capture( 'adp_rule', (string) $id, $action );
					if ( is_wp_error( $snapshot ) ) {
						return $snapshot;
					}
					$snapshots[ $id ] = $snapshot;
				}
				$result = call_user_func( $execute, $input );
				if ( is_wp_error( $result ) ) {
					// No se cambió nada: esas copias sobran y bloquearían restaurar una anterior ("cambios posteriores").
					foreach ( $snapshots as $snapshot ) {
						$wpdb->delete( spiral_mcp_table( 'snapshots' ), array( 'id' => (int) $snapshot ), array( '%d' ) );
					}
					return $result;
				}
				if ( ! is_array( $result ) ) {
					return $result;
				}
				// Regla nueva: snapshot "no existía" (restaurarlo la borra).
				if ( ! $snapshots && 'created' === ( $result['status'] ?? '' ) && ! empty( $result['rule_id'] ) ) {
					$snapshot = spiral_mcp_snapshot_take( 'adp_rule', (string) (int) $result['rule_id'], null, $action );
					if ( ! is_wp_error( $snapshot ) ) {
						$snapshots[ (int) $result['rule_id'] ] = $snapshot;
					}
				}
				if ( 1 === count( $snapshots ) && isset( $result['rule_id'] ) ) {
					$result['snapshot_id'] = reset( $snapshots );
				} elseif ( $snapshots ) {
					$result['snapshot_ids'] = $snapshots;
				} else {
					$result['snapshot_id'] = null;
				}
				if ( $warnings ) {
					$result['warnings'] = $warnings;
				}
				return $result;
			};
			$result = spiral_mcp_log_run( $name, $run, $input, $log );
			// Los precios cambian en toda la tienda: el grupo "shop" no purga por sí solo.
			if ( ! is_wp_error( $result ) && function_exists( 'spiral_mcp_cache_purge' ) && apply_filters( 'spiral_mcp_auto_clear_cache', spiral_mcp_setting( 'auto_purge' ), $name ) ) {
				spiral_mcp_cache_purge( 'all' );
			}
			return is_wp_error( $result ) ? spiral_mcp_error_status( $result ) : $result;
		};
	}
	return $args;
}, 10, 2 );

/* -------------------------------------------------------------------------
 * Ajustes del plugin
 * ---------------------------------------------------------------------- */

/** Ajustes que no se leen ni se cambian desde aquí. */
function spiral_mcp_adp_settings_hidden() {
	return array(
		'uninstall_remove_data',   // borrar todas las reglas al desinstalar: decisión del administrador
		'admin_footer_text_rated', // estado interno de wp-admin
	);
}

/** Tipo de un ajuste según su clase: boolean, integer, number, enum o string. */
function spiral_mcp_adp_option_type( $option ) {
	$class = strtolower( ( new ReflectionClass( $option ) )->getShortName() );
	if ( false !== strpos( $class, 'boolean' ) ) {
		return 'boolean';
	}
	if ( false !== strpos( $class, 'integer' ) ) {
		return 'integer';
	}
	if ( false !== strpos( $class, 'float' ) ) {
		return 'number';
	}
	if ( false !== strpos( $class, 'selective' ) ) {
		return 'enum';
	}
	return 'string';
}

/** Valores que admite un ajuste de lista (la clase del plugin no los expone: se leen por reflexión). */
function spiral_mcp_adp_option_choices( $option ) {
	$out = array();
	try {
		$prop = new ReflectionProperty( $option, 'selections' );
		$prop->setAccessible( true );
		foreach ( (array) $prop->getValue( $option ) as $selection ) {
			$out[] = $selection->getValue();
		}
	} catch ( Throwable $e ) {
		unset( $e );
	}
	return $out;
}

/** Valor de un ajuste tal como se muestra y se escribe (el plugin guarda los textos con entidades HTML). */
function spiral_mcp_adp_option_value( $value, $type ) {
	switch ( $type ) {
		case 'boolean':
			return (bool) $value;
		case 'integer':
			return is_numeric( $value ) ? (int) $value : $value;
		case 'number':
			return is_numeric( $value ) ? (float) $value : $value;
		case 'string':
			return html_entity_decode( (string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
	return is_int( $value ) ? (string) $value : $value;
}

/** Ajustes visibles: clave => [ option, type ]. */
function spiral_mcp_adp_settings_options() {
	$settings = adp_context()->getSettings();
	$out      = array();
	foreach ( array_keys( (array) $settings->getOptions() ) as $key ) {
		$option = $settings->tryGetOption( (string) $key );
		if ( $option && ! in_array( $key, spiral_mcp_adp_settings_hidden(), true ) ) {
			$out[ $key ] = array( $option, spiral_mcp_adp_option_type( $option ) );
		}
	}
	return $out;
}

/** Normaliza un valor entrante al tipo del ajuste o devuelve WP_Error. */
function spiral_mcp_adp_option_normalize( $key, $value, $option, $type ) {
	if ( ! is_scalar( $value ) ) {
		return new WP_Error( 'spiral_mcp_bad_value', sprintf( '"%s" debe ser un valor simple (%s), no una lista ni un objeto.', $key, $type ) );
	}
	switch ( $type ) {
		case 'boolean':
			if ( is_bool( $value ) ) {
				return $value;
			}
			$text = strtolower( trim( (string) $value ) );
			if ( in_array( $text, array( 'true', '1', 'yes', 'on' ), true ) ) {
				return true;
			}
			if ( in_array( $text, array( 'false', '0', 'no', 'off', '' ), true ) ) {
				return false;
			}
			return new WP_Error( 'spiral_mcp_bad_value', sprintf( '"%s" debe ser true o false.', $key ) );
		case 'integer':
			if ( ! is_numeric( $value ) || (float) $value !== (float) (int) $value || (int) $value < 0 ) {
				return new WP_Error( 'spiral_mcp_bad_value', sprintf( '"%s" debe ser un número entero (0 o más).', $key ) );
			}
			return (int) $value;
		case 'number':
			if ( ! is_numeric( $value ) ) {
				return new WP_Error( 'spiral_mcp_bad_value', sprintf( '"%s" debe ser un número.', $key ) );
			}
			return (float) $value;
		case 'enum':
			$choices = spiral_mcp_adp_option_choices( $option );
			foreach ( $choices as $choice ) {
				if ( (string) $choice === (string) $value ) {
					return $choice; // con su tipo original: el plugin compara con ===
				}
			}
			return new WP_Error( 'spiral_mcp_bad_value', sprintf( '"%s" debe ser uno de: %s.', $key, implode( ', ', array_map( 'strval', $choices ) ) ) );
	}
	$value = (string) $value;
	if ( 'initial_price_context' === $key && ! in_array( $value, array( 'nofilter', 'view' ), true ) ) {
		return new WP_Error( 'spiral_mcp_bad_value', '"initial_price_context" debe ser "nofilter" (precio del producto tal cual) o "view" (precio ya modificado por otros plugins con el hook get_price).' );
	}
	return spiral_mcp_adp_unfiltered() ? $value : wp_kses_post( $value );
}

add_action( 'wp_abilities_api_init', function () {
	if ( ! spiral_mcp_adp_active() || ! function_exists( 'spiral_mcp_wc_active' ) || ! spiral_mcp_wc_active() ) {
		return;
	}

	$can = function () {
		return current_user_can( 'edit_theme_options' );
	};

	spiral_mcp_register_ability( 'spiral-mcp/get-pricing-settings', array(
		'label'               => 'Leer los ajustes de precios dinámicos',
		'description'         => 'Ajustes generales de Advanced Dynamic Pricing for WooCommerce (su pestaña Settings): cómo se muestran los precios rebajados, la tabla de precios por cantidad, los cupones y recargos por defecto, qué pasa con los productos que ya están en oferta ("discount_for_onsale"), los cupones de WooCommerce frente a las reglas, etc. Devuelve "plugin" (versión, si es la versión Pro y cuántas reglas hay) y "settings": [{key, label, type (boolean, integer, number, string o enum), value, default, choices (solo enum)}]. "search" filtra por texto en la clave o la etiqueta. Las reglas de precios no están aquí: se leen con adp/rules-list y adp/rule-get.',
		'category'            => 'spiral-mcp-shop',
		'group'               => 'shop',
		'input_schema'        => array(
			'type'       => 'object',
			'properties' => array(
				'search' => array( 'type' => 'string', 'description' => 'Texto que debe aparecer en la clave o en la etiqueta (p. ej. "bulk", "coupon").' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input = array() ) {
			global $wpdb;
			$search = strtolower( trim( (string) ( ( (array) $input )['search'] ?? '' ) ) );
			$rows   = array();
			foreach ( spiral_mcp_adp_settings_options() as $key => $pair ) {
				list( $option, $type ) = $pair;
				$label                 = (string) $option->getTitle();
				if ( '' !== $search && false === strpos( strtolower( $key . ' ' . $label ), $search ) ) {
					continue;
				}
				$row = array(
					'key'     => $key,
					'label'   => $label,
					'type'    => $type,
					'value'   => spiral_mcp_adp_option_value( $option->get(), $type ),
					'default' => spiral_mcp_adp_option_value( $option->getDefault(), $type ),
				);
				if ( 'enum' === $type ) {
					$row['choices'] = array_map( 'strval', spiral_mcp_adp_option_choices( $option ) );
				}
				$rows[] = $row;
			}
			$counts = $wpdb->get_row( 'SELECT COUNT(*) AS total, COALESCE(SUM(enabled), 0) AS enabled FROM ' . spiral_mcp_adp_table() . ' WHERE deleted = 0', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			return array(
				'plugin'   => array(
					'name'          => 'advanced-dynamic-pricing-for-woocommerce',
					'version'       => (string) WC_ADP_VERSION,
					'pro_active'    => ! adp_context()->isBaseVersion(),
					'rules'         => (int) ( $counts['total'] ?? 0 ),
					'rules_enabled' => (int) ( $counts['enabled'] ?? 0 ),
				),
				'settings' => $rows,
			);
		},
		'meta'                => spiral_mcp_meta( true, false, true ),
	) );

	spiral_mcp_register_ability( 'spiral-mcp/update-pricing-settings', array(
		'label'               => 'Cambiar los ajustes de precios dinámicos',
		'description'         => 'Cambia ajustes generales de Advanced Dynamic Pricing for WooCommerce. Primero lee con spiral-mcp/get-pricing-settings: "values" es {clave: valor} con las claves de "settings" y un valor de su tipo (los enum, uno de "choices"). Solo cambia lo que envíes; si un valor no es válido no se guarda nada y el error dice cuál. Afecta a los precios y al carrito de toda la tienda al momento. Antes guarda un snapshot (snapshot_id, kind adp_settings) restaurable con spiral-mcp/restore-snapshot. Devuelve "changed": {clave: {from, to}}.',
		'category'            => 'spiral-mcp-shop',
		'group'               => 'shop',
		'log'                 => array(
			'type' => 'adp_settings',
			'id'   => function () {
				return 'settings';
			},
		),
		'input_schema'        => array(
			'type'       => 'object',
			'required'   => array( 'values' ),
			'properties' => array(
				'values' => array( 'type' => 'object', 'additionalProperties' => true, 'description' => '{clave: valor}, p. ej. {"show_matched_bulk_table": true, "discount_for_onsale": "discount_regular"}.' ),
			),
		),
		'permission_callback' => $can,
		'execute_callback'    => function ( $input ) {
			$values = (array) ( ( (array) $input )['values'] ?? array() );
			if ( ! $values ) {
				return new WP_Error( 'spiral_mcp_nothing', 'Envía en "values" al menos un ajuste: {clave: valor}.' );
			}
			$options = spiral_mcp_adp_settings_options();
			$unknown = array_diff( array_map( 'strval', array_keys( $values ) ), array_keys( $options ) );
			if ( $unknown ) {
				return new WP_Error( 'spiral_mcp_bad_key', sprintf( 'Ajustes que no existen o no se pueden cambiar desde aquí: %s. Lee las claves con spiral-mcp/get-pricing-settings.', implode( ', ', $unknown ) ) );
			}
			// Todo se valida antes de tocar nada (en una copia de cada opción: set() la modifica).
			$clean = array();
			foreach ( $values as $key => $value ) {
				list( $option, $type ) = $options[ $key ];
				$value                 = spiral_mcp_adp_option_normalize( $key, $value, $option, $type );
				if ( is_wp_error( $value ) ) {
					return $value;
				}
				$probe = clone $option;
				if ( ! $probe->set( $value ) ) {
					return new WP_Error( 'spiral_mcp_bad_value', sprintf( 'El plugin no acepta ese valor para "%s" (%s).', $key, $type ) );
				}
				$clean[ $key ] = $value;
			}
			$snapshot = spiral_mcp_snapshot_capture( 'adp_settings', 'settings', 'update-pricing-settings' );
			if ( is_wp_error( $snapshot ) ) {
				return $snapshot;
			}
			$changed = array();
			foreach ( $clean as $key => $value ) {
				list( $option, $type ) = $options[ $key ];
				$from                  = spiral_mcp_adp_option_value( $option->get(), $type );
				$option->set( $value );
				$to = spiral_mcp_adp_option_value( $option->get(), $type );
				if ( $from !== $to ) {
					$changed[ $key ] = array( 'from' => $from, 'to' => $to );
				}
			}
			// Como su pestaña Settings: guarda la opción entera y vacía las cachés del plugin.
			adp_context()->getSettings()->save();
			if ( $changed && function_exists( 'spiral_mcp_cache_purge' ) && apply_filters( 'spiral_mcp_auto_clear_cache', spiral_mcp_setting( 'auto_purge' ), 'spiral-mcp/update-pricing-settings' ) ) {
				spiral_mcp_cache_purge( 'all' );
			}
			return array(
				'changed'     => (object) $changed,
				'unchanged'   => array_values( array_diff( array_keys( $clean ), array_keys( $changed ) ) ),
				'snapshot_id' => $snapshot,
			);
		},
		'meta'                => spiral_mcp_meta( false, false, true ),
	) );
}, 20 );
