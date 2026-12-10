<?php
/**
 * Limpieza al desinstalar: elimina tablas y opciones del plugin.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// Se lee antes de borrar las opciones: más abajo hace falta para localizar
// las copias del .htaccess, y si se leyera después ya no existiría.
$dir_sink = get_option( 'auditoria_check_sink_dir' );

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}auditoria_check_log" );
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}auditoria_check_reportes" );

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}auditoria_checkout_guard" );
delete_option( 'auditoria_check_checkout_guard' );
delete_option( 'auditoria_check_settings' );
delete_option( 'auditoria_check_secrets' );
delete_option( 'auditoria_check_db_version' );
delete_option( 'auditoria_check_menu_snapshots' );
delete_option( 'auditoria_check_api_keys' );
// El directorio del registro externo NO se borra: es la evidencia que
// sobrevive al propio plugin. Su ruta queda documentada en el readme.
delete_option( 'auditoria_check_sink_dir' );
delete_option( 'auditoria_check_sink_error' );

// Transients de caché de WPScan y enfriamiento de alertas.
$wpdb->query(
	"DELETE FROM {$wpdb->options}
	 WHERE option_name LIKE '\_transient\_auditoria\_%'
	    OR option_name LIKE '\_transient\_timeout\_auditoria\_%'"
);

// Las copias del .htaccess no son evidencia de auditoría: se borran. El
// registro y sus rotados sí se conservan a propósito (ver comentario arriba).
if ( $dir_sink ) {
	$uploads = wp_upload_dir();
	if ( empty( $uploads['error'] ) ) {
		foreach ( (array) glob( trailingslashit( $uploads['basedir'] ) . $dir_sink . '/htaccess-*.bak.php' ) as $copia ) {
			@unlink( $copia ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
	}
}

wp_clear_scheduled_hook( 'auditoria_check_reporte_automatico' );
wp_clear_scheduled_hook( 'auditoria_check_limpieza_log' );
