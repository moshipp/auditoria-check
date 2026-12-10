<?php
/**
 * Plugin Name:       Auditoría Check
 * Plugin URI:        https://licenciadigital.com.co
 * Description:       Registra todos los movimientos de la gestión administrativa de WordPress (log de auditoría) y genera reportes semanales o mensuales, automáticos o manuales, con el estado general del sitio.
 * Version:           1.19.0
 * Author:            Licencia Digital
 * Author URI:        https://licenciadigital.com.co
 * License:           GPL-2.0+
 * Text Domain:       auditoria-check
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Update URI:        https://github.com/moshipp/auditoria-check
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'AUDITORIA_CHECK_VERSION', '1.19.0' );
define( 'AUDITORIA_CHECK_FILE', __FILE__ );
define( 'AUDITORIA_CHECK_PATH', plugin_dir_path( __FILE__ ) );
define( 'AUDITORIA_CHECK_URL', plugin_dir_url( __FILE__ ) );

require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-secrets.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-sink.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-sessions.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-db.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-logger.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-health.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-alerts.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-vulns.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-security.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-htaccess.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-woo.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-woo-security.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-checkout-guard.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-comments.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-comments-security.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-updater.php';

// La seguridad de acceso se registra de inmediato (necesita enganchar
// wp_loaded y los filtros de URL antes de que WordPress enrute la petición).
Auditoria_Security::init();
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-reports.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-cron.php';
require_once AUDITORIA_CHECK_PATH . 'includes/class-auditoria-admin.php';

/**
 * Activación: crear tablas y programar tareas.
 */
function auditoria_check_activate() {
	Auditoria_DB::create_tables();
	Auditoria_Cron::schedule_events();

	// Opciones por defecto.
	update_option( 'auditoria_check_db_version', AUDITORIA_CHECK_VERSION, false );

	add_option( 'auditoria_check_settings', array(
		'retencion_dias'     => 90,
		'reporte_automatico' => 'manual', // manual | semanal | mensual
		'email_reporte'      => get_option( 'admin_email' ),
		'enviar_email'       => 0,
		'eventos_activos'    => array(
			'usuarios', 'sesiones', 'plugins', 'temas', 'contenido',
			'medios', 'ajustes', 'nucleo', 'menus_widgets', 'woocommerce',
			'comentarios',
		),
	) );

	Auditoria_Logger::log( 'nucleo', 'plugin_activado', 'El plugin Auditoría Check fue activado.' );
}
register_activation_hook( __FILE__, 'auditoria_check_activate' );

/**
 * Desactivación: limpiar tareas programadas.
 */
function auditoria_check_deactivate() {
	Auditoria_Logger::log( 'nucleo', 'plugin_desactivado', 'El plugin Auditoría Check fue desactivado.' );
	Auditoria_Cron::clear_events();
}
register_deactivation_hook( __FILE__, 'auditoria_check_deactivate' );

/**
 * Arranque del plugin.
 */
function auditoria_check_init() {
	// Migración de esquema al actualizar. Solo en el panel o en cron: dbDelta
	// carga toda la API de administración y no debe correr en el frontend.
	// El marcador se escribe ANTES de trabajar para que varias peticiones
	// simultáneas no lancen ALTER TABLE en paralelo.
	if ( ( is_admin() || wp_doing_cron() )
		&& get_option( 'auditoria_check_db_version' ) !== AUDITORIA_CHECK_VERSION ) {
		update_option( 'auditoria_check_db_version', AUDITORIA_CHECK_VERSION, false );
		Auditoria_DB::create_tables();
	}

	Auditoria_Logger::init();
	Auditoria_Sink::init();

	// Sonda de fiabilidad de la IP. Prioridad 1: debe contestar antes de que
	// otra cosa redirija la petición. Solo responde durante el minuto en que
	// existe su token, así que fuera de un chequeo la URL no existe.
	add_action( 'init', array( 'Auditoria_Health', 'atender_sonda_ip' ), 1 );

	Auditoria_Comments::init();
	Auditoria_Comments_Security::init();
	Auditoria_Woo::init();
	Auditoria_Woo_Security::init();
	Auditoria_Checkout_Guard::init();
	Auditoria_Cron::init();

	// Actualizaciones desde GitHub. Solo hace falta donde WordPress busca
	// actualizaciones: el panel y el cron. En el frontend sería una consulta
	// a la API por cada visita sin ningún beneficio.
	if ( is_admin() || wp_doing_cron() ) {
		Auditoria_Updater::init();
	}

	if ( is_admin() ) {
		Auditoria_Admin::init();
	}
}
add_action( 'plugins_loaded', 'auditoria_check_init' );
