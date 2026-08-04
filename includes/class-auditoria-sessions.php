<?php
/**
 * Gestión de sesiones activas.
 *
 * Convierte las alertas en algo accionable: cuando llega el aviso de que se
 * creó un administrador o de que una cuenta se comportó de forma extraña, se
 * puede ver quién tiene sesión abierta y cerrarla desde aquí, sin tocar la
 * base de datos ni cambiar contraseñas a ciegas.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Sessions {

	/**
	 * Máximo de cuentas con sesión que se procesan de una vez.
	 */
	const LIMITE = 500;

	/**
	 * true si la última consulta alcanzó el límite (hay más sin listar).
	 */
	private static $truncado = false;

	/**
	 * ¿La última llamada a listar() dejó cuentas fuera?
	 */
	public static function hay_mas_de_las_listadas() {
		return self::$truncado;
	}

	/**
	 * Sesiones activas de todos los usuarios.
	 *
	 * @return array Lista de sesiones ordenadas por último acceso.
	 */
	public static function listar() {
		global $wpdb;

		// Solo los usuarios que tienen tokens: evita recorrer toda la tabla.
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT user_id FROM {$wpdb->usermeta}
			 WHERE meta_key = 'session_tokens' AND meta_value != ''
			 ORDER BY umeta_id DESC
			 LIMIT %d",
			self::LIMITE
		) );

		self::$truncado = ( count( $ids ) >= self::LIMITE );

		// Una sola consulta para todos los usuarios en vez de una por cabeza.
		if ( $ids ) {
			cache_users( array_map( 'intval', $ids ) );
		}

		$sesiones = array();
		$actual   = wp_get_session_token();

		foreach ( $ids as $user_id ) {
			// get_col() devuelve cadenas: sin el casteo, la comparación
			// estricta contra get_current_user_id() nunca coincide.
			$user_id = (int) $user_id;
			$user    = get_userdata( $user_id );
			if ( ! $user ) {
				continue;
			}

			$tokens = get_user_meta( $user_id, 'session_tokens', true );
			if ( ! is_array( $tokens ) ) {
				continue;
			}

			foreach ( $tokens as $hash => $datos ) {
				if ( ! is_array( $datos ) || empty( $datos['expiration'] ) || ! is_numeric( $datos['expiration'] ) ) {
					continue;
				}
				// Los caducados no se muestran: WordPress los limpia solo.
				if ( (int) $datos['expiration'] < time() ) {
					continue;
				}

				$sesiones[] = array(
					'hash'       => $hash,
					'user_id'    => (int) $user_id,
					'login'      => $user->user_login,
					'nombre'     => $user->display_name,
					'roles'      => implode( ', ', (array) $user->roles ),
					'es_admin'   => in_array( 'administrator', (array) $user->roles, true ),
					'ip'         => isset( $datos['ip'] ) ? $datos['ip'] : '',
					'navegador'  => isset( $datos['ua'] ) ? self::navegador( $datos['ua'] ) : '',
					'inicio'     => isset( $datos['login'] ) ? (int) $datos['login'] : 0,
					'expira'     => (int) $datos['expiration'],
					'es_actual'  => ( $user_id === get_current_user_id() && $hash === self::hash_token( (string) $actual ) ),
				);
			}
		}

		usort( $sesiones, function ( $a, $b ) {
			// La sesión propia primero; el resto, por inicio más reciente.
			if ( $a['es_actual'] !== $b['es_actual'] ) {
				return $a['es_actual'] ? -1 : 1;
			}
			return $b['inicio'] <=> $a['inicio'];
		} );

		return $sesiones;
	}

	/**
	 * Mismo hash que usa WP_Session_Tokens para indexar los tokens.
	 * (El núcleo lo tiene privado, así que se replica aquí.)
	 */
	private static function hash_token( $token ) {
		return function_exists( 'hash' ) ? hash( 'sha256', $token ) : sha1( $token );
	}

	/**
	 * Resumen legible del navegador y sistema, a partir del user agent.
	 */
	private static function navegador( $ua ) {
		$ua = (string) $ua;

		$navegadores = array(
			'Edg'     => 'Edge',
			'OPR'     => 'Opera',
			'Chrome'  => 'Chrome',
			'Safari'  => 'Safari',
			'Firefox' => 'Firefox',
			'wp-'     => 'App de WordPress',
			'curl'    => 'curl',
		);
		$sistemas = array(
			'Windows' => 'Windows',
			'Mac OS'  => 'macOS',
			'iPhone'  => 'iPhone',
			'iPad'    => 'iPad',
			'Android' => 'Android',
			'Linux'   => 'Linux',
		);

		$nav = '';
		foreach ( $navegadores as $aguja => $nombre ) {
			if ( false !== stripos( $ua, $aguja ) ) {
				$nav = $nombre;
				break;
			}
		}
		$sis = '';
		foreach ( $sistemas as $aguja => $nombre ) {
			if ( false !== stripos( $ua, $aguja ) ) {
				$sis = $nombre;
				break;
			}
		}

		$partes = array_filter( array( $nav, $sis ) );
		return $partes ? implode( ' · ', $partes ) : mb_substr( $ua, 0, 40 );
	}

	/**
	 * Cierra UNA sesión concreta, identificada por su hash.
	 *
	 * Se cierra la sesión, no el usuario: un administrador con sesión en dos
	 * dispositivos podría expulsarse a sí mismo al cerrar la del otro.
	 *
	 * @return bool true si se cerró.
	 */
	public static function cerrar_sesion( $user_id, $hash ) {
		$user = get_userdata( $user_id );
		if ( ! $user || ! $hash ) {
			return false;
		}

		$tokens = get_user_meta( $user_id, 'session_tokens', true );
		if ( ! is_array( $tokens ) || ! isset( $tokens[ $hash ] ) ) {
			return false;
		}

		$es_la_mia = ( (int) $user_id === get_current_user_id() && $hash === self::hash_token( (string) wp_get_session_token() ) );
		if ( $es_la_mia ) {
			// Nunca se cierra la sesión desde la que se está trabajando.
			return false;
		}

		unset( $tokens[ $hash ] );
		if ( empty( $tokens ) ) {
			delete_user_meta( $user_id, 'session_tokens' );
		} else {
			update_user_meta( $user_id, 'session_tokens', $tokens );
		}

		Auditoria_Logger::log( 'sesiones', 'sesiones_cerradas', sprintf(
			'Se cerró por la fuerza una sesión de "%s".',
			$user->user_login
		), array(
			'cambios'          => array(
				'Sesión de ' . $user->user_login => array( 'antes' => 'activa', 'despues' => 'cerrada' ),
			),
			'usuario_afectado' => (int) $user_id,
		) );

		self::alertar( sprintf( 'Se cerró por la fuerza una sesión de "%s".', $user->user_login ) );

		return true;
	}

	/**
	 * Cierra todas las sesiones de un usuario.
	 *
	 * @return int Número de sesiones cerradas.
	 */
	public static function cerrar_usuario( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return 0;
		}

		$almacen = WP_Session_Tokens::get_instance( $user_id );
		$tokens  = get_user_meta( $user_id, 'session_tokens', true );

		// Solo las vivas: contar también las caducadas haría que el log
		// dijera una cifra distinta de la que muestra la pestaña.
		$total = 0;
		if ( is_array( $tokens ) ) {
			foreach ( $tokens as $datos ) {
				if ( is_array( $datos ) && ! empty( $datos['expiration'] ) && is_numeric( $datos['expiration'] )
					&& (int) $datos['expiration'] >= time() ) {
					$total++;
				}
			}
		}

		if ( (int) $user_id === get_current_user_id() ) {
			// La propia sesión se conserva: cerrarla dejaría al responsable
			// fuera del panel en mitad de la respuesta a un incidente.
			$token_actual = wp_get_session_token();
			if ( ! $token_actual ) {
				// Sin token no se puede distinguir la propia: no se toca nada.
				return 0;
			}
			$almacen->destroy_others( $token_actual );
			$total = max( 0, $total - 1 );
		} else {
			$almacen->destroy_all();
		}

		Auditoria_Logger::log( 'sesiones', 'sesiones_cerradas', sprintf(
			'Se cerraron por la fuerza %d sesión(es) de "%s".',
			$total,
			$user->user_login
		), array(
			'cambios' => array(
				'Sesiones de ' . $user->user_login => array(
					'antes'   => $total . ' activa(s)',
					'despues' => 'cerradas',
				),
			),
			'usuario_afectado' => (int) $user_id,
		) );

		if ( $total > 0 ) {
			self::alertar( sprintf( 'Se cerraron por la fuerza %d sesión(es) de "%s".', $total, $user->user_login ) );
		}

		return $total;
	}

	/**
	 * Cierra todas las sesiones del sitio salvo la de quien ejecuta la acción.
	 *
	 * @return int Número de sesiones cerradas.
	 */
	public static function cerrar_todas_menos_la_mia() {
		$actual    = get_current_user_id();
		$sesiones  = self::listar();
		$por_usuario = array();
		$afectados = array();
		$total     = 0;

		// Agrupar por usuario: destroy_all() cierra todas las del usuario,
		// así que llamarlo una vez por sesión sería trabajo repetido.
		foreach ( $sesiones as $sesion ) {
			$por_usuario[ $sesion['user_id'] ][] = $sesion;
		}

		foreach ( $por_usuario as $user_id => $suyas ) {
			$almacen = WP_Session_Tokens::get_instance( $user_id );
			$user    = get_userdata( $user_id );

			if ( $user_id === $actual ) {
				// Del usuario actual se cierran las demás, no la de trabajo.
				$token_actual = wp_get_session_token();
				if ( ! $token_actual ) {
					continue;
				}
				$almacen->destroy_others( $token_actual );
				$otras = max( 0, count( $suyas ) - 1 );
				if ( $otras ) {
					$total += $otras;
					$afectados[] = ( $user ? $user->user_login : '#' . $user_id ) . ' (' . $otras . ', salvo la actual)';
				}
				continue;
			}

			$almacen->destroy_all();
			$total += count( $suyas );
			$afectados[] = ( $user ? $user->user_login : '#' . $user_id ) . ' (' . count( $suyas ) . ')';
		}

		$aviso = self::hay_mas_de_las_listadas() ? ' Puede haber más sesiones sin cerrar: se procesaron las primeras ' . self::LIMITE . ' cuentas.' : '';

		Auditoria_Logger::log( 'sesiones', 'sesiones_cerradas', sprintf(
			'Se cerraron por la fuerza %d sesión(es) de todo el sitio excepto la propia.%s',
			$total,
			$aviso
		), array(
			'cambios' => array(
				'Usuarios afectados' => array(
					'antes'   => $afectados ? implode( ', ', $afectados ) : '(ninguno)',
					'despues' => 'sesiones cerradas',
				),
			),
		) );

		if ( $total > 0 ) {
			self::alertar( sprintf( 'Se cerraron por la fuerza %d sesión(es) de todo el sitio.%s', $total, $aviso ) );
		}

		return $total;
	}

	/**
	 * Alerta en tiempo real: expulsar administradores es una acción que un
	 * atacante con acceso usaría para quedarse solo en el sitio.
	 */
	private static function alertar( $descripcion ) {
		$s      = get_option( 'auditoria_check_settings', array() );
		$reglas = isset( $s['alertas_activas'] ) ? (array) $s['alertas_activas'] : array();

		if ( ! in_array( 'sesiones_cerradas', $reglas, true ) || ! class_exists( 'Auditoria_Alerts' ) ) {
			return;
		}

		$user = wp_get_current_user();
		Auditoria_Alerts::enviar( 'Se cerraron sesiones por la fuerza', $descripcion, array(
			'usuario' => ( $user && $user->ID ) ? $user->user_login : '',
			'ip'      => Auditoria_Logger::get_ip(),
		) );
	}
}
