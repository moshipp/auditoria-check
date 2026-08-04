<?php
/**
 * Tareas programadas: reporte automático (semanal/mensual) y limpieza
 * del log según la retención configurada.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Cron {

	const HOOK_REPORTE  = 'auditoria_check_reporte_automatico';
	const HOOK_LIMPIEZA = 'auditoria_check_limpieza_log';

	public static function init() {
		add_action( self::HOOK_REPORTE, array( __CLASS__, 'run_scheduled_report' ) );
		add_action( self::HOOK_LIMPIEZA, array( __CLASS__, 'run_cleanup' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedules' ) );
	}

	/**
	 * Intervalos adicionales: semanal y mensual.
	 */
	public static function add_schedules( $schedules ) {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => 'Una vez por semana',
			);
		}
		if ( ! isset( $schedules['monthly'] ) ) {
			$schedules['monthly'] = array(
				'interval' => 30 * DAY_IN_SECONDS,
				'display'  => 'Una vez al mes',
			);
		}
		return $schedules;
	}

	/**
	 * Programa las tareas según la configuración actual.
	 * Se llama en la activación y cada vez que se guardan los ajustes.
	 */
	public static function schedule_events() {
		// En la activación, plugins_loaded ya pasó y el filtro cron_schedules
		// no está registrado: sin esto, el intervalo "monthly" no existe y
		// wp_schedule_event() falla en silencio.
		if ( ! has_filter( 'cron_schedules', array( __CLASS__, 'add_schedules' ) ) ) {
			add_filter( 'cron_schedules', array( __CLASS__, 'add_schedules' ) );
		}

		self::clear_events();

		$settings = get_option( 'auditoria_check_settings', array() );
		$modo     = isset( $settings['reporte_automatico'] ) ? $settings['reporte_automatico'] : 'manual';

		if ( 'semanal' === $modo ) {
			wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', self::HOOK_REPORTE );
		} elseif ( 'mensual' === $modo ) {
			wp_schedule_event( time() + 30 * DAY_IN_SECONDS, 'monthly', self::HOOK_REPORTE );
		}

		// Limpieza diaria del log (retención).
		wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::HOOK_LIMPIEZA );
	}

	/**
	 * Elimina las tareas programadas del plugin.
	 */
	public static function clear_events() {
		wp_clear_scheduled_hook( self::HOOK_REPORTE );
		wp_clear_scheduled_hook( self::HOOK_LIMPIEZA );
	}

	/**
	 * Ejecuta el reporte automático.
	 */
	public static function run_scheduled_report() {
		$settings = get_option( 'auditoria_check_settings', array() );
		$modo     = isset( $settings['reporte_automatico'] ) ? $settings['reporte_automatico'] : 'manual';

		if ( 'manual' === $modo ) {
			return;
		}

		Auditoria_Reports::generate( $modo, 'automatico' );
	}

	/**
	 * Limpieza del log según retención.
	 */
	public static function run_cleanup() {
		$settings = get_option( 'auditoria_check_settings', array() );
		$dias     = isset( $settings['retencion_dias'] ) ? (int) $settings['retencion_dias'] : 90;

		if ( $dias > 0 ) {
			$eliminados = Auditoria_DB::purge_old_entries( $dias );
			if ( $eliminados > 0 ) {
				Auditoria_Logger::log( 'nucleo', 'log_purgado', sprintf(
					'Limpieza automática por retención: se eliminaron %s registros anteriores a %d días.',
					number_format_i18n( $eliminados ),
					$dias
				) );
			}
		}
	}
}
