<?php
/**
 * Almacén de secretos del plugin (tokens y claves de API).
 *
 * Se guardan en una opción PROPIA con autoload desactivado: la opción
 * general del plugin se carga en cada petición del sitio, incluidas las
 * anónimas del frontend, y los secretos no tienen por qué estar ahí.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Secrets {

	const OPTION = 'auditoria_check_secrets';

	/**
	 * Claves gestionadas por este almacén.
	 */
	public static function keys() {
		return array( 'telegram_token', 'wpscan_token', 'turnstile_secret', 'sink_webhook_secret' );
	}

	/**
	 * Todos los secretos (con migración desde la opción antigua).
	 */
	public static function all() {
		$secretos = get_option( self::OPTION, null );

		// Se migra si la opción aún no existe o si quedan secretos en la
		// opción antigua (rollback a una versión previa, restauración de
		// una copia de seguridad parcial…).
		$settings = (array) get_option( 'auditoria_check_settings', array() );
		$pendiente = (bool) array_intersect( self::keys(), array_keys( $settings ) );

		if ( ! is_array( $secretos ) || $pendiente ) {
			$secretos = self::migrate( is_array( $secretos ) ? $secretos : array() );
		}

		return wp_parse_args( $secretos, array_fill_keys( self::keys(), '' ) );
	}

	/**
	 * Un secreto concreto.
	 */
	public static function get( $clave ) {
		$secretos = self::all();
		return isset( $secretos[ $clave ] ) ? $secretos[ $clave ] : '';
	}

	/**
	 * Guarda los secretos indicados. Un valor vacío conserva el anterior, de
	 * modo que la interfaz puede mostrar campos enmascarados sin borrarlos.
	 *
	 * @param array $nuevos  clave => valor nuevo ('' conserva el anterior).
	 * @param array $borrar  claves a vaciar. Si además llega un valor nuevo
	 *                       para esa clave, el valor nuevo tiene prioridad
	 *                       (rotar una credencial es lo más habitual).
	 */
	public static function save( $nuevos, $borrar = array() ) {
		$actuales = self::all();

		foreach ( self::keys() as $clave ) {
			$valor = array_key_exists( $clave, $nuevos ) ? trim( (string) $nuevos[ $clave ] ) : '';

			if ( '' !== $valor ) {
				$actuales[ $clave ] = $valor;
			} elseif ( in_array( $clave, (array) $borrar, true ) ) {
				$actuales[ $clave ] = '';
			}
		}

		update_option( self::OPTION, $actuales, false );
	}

	/**
	 * ¿Hay un valor guardado para esta clave?
	 */
	public static function has( $clave ) {
		return '' !== self::get( $clave );
	}

	/**
	 * Versión enmascarada para mostrar en la interfaz, sin revelar el valor.
	 */
	public static function masked( $clave ) {
		$valor = self::get( $clave );
		if ( '' === $valor ) {
			return '';
		}
		$cola = ( strlen( $valor ) > 8 ) ? substr( $valor, -4 ) : '';
		return '•••••••••••• ' . $cola;
	}

	/**
	 * Traslada los secretos que vivían en auditoria_check_settings
	 * (opción con autoload) a la opción propia, y los borra del origen.
	 */
	private static function migrate( $existentes = array() ) {
		$settings = (array) get_option( 'auditoria_check_settings', array() );
		$secretos = wp_parse_args( $existentes, array_fill_keys( self::keys(), '' ) );
		$tocado   = false;

		foreach ( self::keys() as $clave ) {
			if ( ! array_key_exists( $clave, $settings ) ) {
				continue;
			}
			// Solo se traslada si hay valor: un valor vacío en el origen no
			// debe pisar un secreto ya migrado (evita que dos peticiones
			// concurrentes se borren mutuamente el secreto).
			if ( '' !== (string) $settings[ $clave ] ) {
				$secretos[ $clave ] = $settings[ $clave ];
			}
			unset( $settings[ $clave ] );
			$tocado = true;
		}

		// Crear la opción solo si no existía; nunca sobrescribirla con vacíos.
		if ( ! is_array( get_option( self::OPTION, null ) ) ) {
			add_option( self::OPTION, $secretos, '', false );
		} elseif ( $tocado ) {
			update_option( self::OPTION, $secretos, false );
		}

		if ( $tocado ) {
			update_option( 'auditoria_check_settings', $settings );
		}

		return $secretos;
	}
}
