<?php
/**
 * Desinstalación: elimina el rol spiral_mcp_agent, las capacidades
 * spiral_mcp_* y las opciones del plugin. Las tablas de auditoría y
 * snapshots solo se borran si se marcó en Ajustes > Spiral-MCP >
 * Comportamiento o si el filtro spiral_mcp_uninstall_drop_tables devuelve true.
 *
 * @package Spiral_MCP_Control
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$spiral_mcp_caps = array( 'spiral_mcp_content', 'spiral_mcp_design', 'spiral_mcp_media', 'spiral_mcp_settings', 'spiral_mcp_code', 'spiral_mcp_cache', 'spiral_mcp_plugins' );

remove_role( 'spiral_mcp_agent' );
foreach ( wp_roles()->role_objects as $spiral_mcp_role ) {
	foreach ( $spiral_mcp_caps as $spiral_mcp_cap ) {
		$spiral_mcp_role->remove_cap( $spiral_mcp_cap );
	}
}

wp_clear_scheduled_hook( 'spiral_mcp_daily_cleanup' );

// Servicio RasenFx: se revoca la contraseña de aplicación que tenía la pasarela.
$spiral_mcp_service = get_option( 'spiral_mcp_service', array() );
if ( is_array( $spiral_mcp_service ) && ! empty( $spiral_mcp_service['user_id'] ) && ! empty( $spiral_mcp_service['app_password_uuid'] ) && class_exists( 'WP_Application_Passwords' ) ) {
	WP_Application_Passwords::delete_application_password( (int) $spiral_mcp_service['user_id'], (string) $spiral_mcp_service['app_password_uuid'] );
}
delete_option( 'spiral_mcp_service' );
delete_option( 'spiral_mcp_db_version' );
delete_option( 'spiral_mcp_style_dirty' );
delete_option( 'spiral_mcp_style_error' );
delete_option( 'spiral_mcp_flush_rewrite' );
delete_option( 'spiral_mcp_disabled_abilities' );
delete_option( 'spiral_mcp_agent_caps' );
$spiral_mcp_settings = (array) get_option( 'spiral_mcp_settings', array() );
delete_option( 'spiral_mcp_settings' );

if ( apply_filters( 'spiral_mcp_uninstall_drop_tables', ! empty( $spiral_mcp_settings['drop_tables_on_uninstall'] ) ) ) {
	global $wpdb;
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}spiral_mcp_log, {$wpdb->prefix}spiral_mcp_snapshots" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
}
