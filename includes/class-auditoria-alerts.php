<?php
/**
 * Alertas en tiempo real por Telegram y correo para eventos críticos.
 * Cada evento registrado en el log pasa por evaluate(); si coincide con una
 * regla activa, se envía por los canales configurados.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Alerts {

	/**
	 * Reglas disponibles (clave => etiqueta para los ajustes).
	 */
	public static function rules() {
		return array(
			'sesiones_fallidas'   => 'Ráfaga de intentos de sesión fallidos desde una misma IP',
			'administradores'     => 'Creación de un administrador o elevación de rol a administrador',
			'usuarios_eliminados' => 'Eliminación de usuarios',
			'plugins_temas'       => 'Instalación, activación, desactivación o eliminación de plugins y temas',
			'ajustes_criticos'    => 'Cambios en ajustes críticos (URL del sitio, email admin, registro, rol por defecto)',
			'woo_exfiltracion'    => 'WooCommerce: creación de webhooks o claves de la API REST (vías de exfiltración de pedidos y clientes)',
			'woo_card_testing'    => 'WooCommerce: ráfaga de pagos fallidos desde un mismo comprador (prueba de tarjetas robadas)',
			'sesiones_cerradas'   => 'Cierre forzado de sesiones (un atacante lo usaría para quedarse solo en el sitio)',
		);
	}

	/**
	 * Ajustes de WordPress considerados críticos para la regla ajustes_criticos.
	 */
	private static $critical_options = array(
		'siteurl', 'home', 'admin_email', 'users_can_register', 'default_role',
	);

	/**
	 * Acciones de plugins/temas que disparan la regla plugins_temas.
	 */
	private static $plugin_theme_actions = array(
		'plugin_instalado', 'plugin_activado', 'plugin_desactivado', 'plugin_eliminado',
		'tema_instalado', 'cambio_tema',
	);

	/**
	 * Evalúa un evento recién registrado y envía alertas si corresponde.
	 *
	 * @param string $categoria Categoría del evento.
	 * @param string $accion    Acción del evento.
	 * @param string $descripcion Descripción legible.
	 * @param array  $datos     Datos adicionales del evento.
	 * @param array  $contexto  {usuario, ip}
	 */
	public static function evaluate( $categoria, $accion, $descripcion, $datos, $contexto ) {
		$settings = get_option( 'auditoria_check_settings', array() );
		$reglas   = isset( $settings['alertas_activas'] ) ? (array) $settings['alertas_activas'] : array();

		if ( empty( $reglas ) ) {
			return;
		}
		if ( empty( $settings['alerta_email'] ) && empty( $settings['alerta_telegram'] ) ) {
			return;
		}

		// --- Ráfaga de intentos fallidos ---
		if ( 'intento_fallido' === $accion && in_array( 'sesiones_fallidas', $reglas, true ) ) {
			self::check_failed_burst( $settings, $contexto );
			return;
		}

		// --- Nuevo administrador o rol elevado ---
		if ( in_array( 'administradores', $reglas, true ) ) {
			if ( 'usuario_creado' === $accion && ! empty( $datos['nuevo_usuario_id'] ) && self::is_admin_user( $datos['nuevo_usuario_id'] ) ) {
				self::dispatch( 'Se creó un usuario administrador', $descripcion, $contexto );
				return;
			}
			if ( 'cambio_rol' === $accion && ! empty( $datos['usuario_afectado'] ) && self::is_admin_user( $datos['usuario_afectado'] ) ) {
				self::dispatch( 'Un usuario fue elevado a administrador', $descripcion, $contexto );
				return;
			}
		}

		// --- Eliminación de usuarios ---
		if ( 'usuario_eliminado' === $accion && in_array( 'usuarios_eliminados', $reglas, true ) ) {
			self::dispatch( 'Se eliminó un usuario', $descripcion, $contexto );
			return;
		}

		// --- Plugins y temas ---
		if ( in_array( $accion, self::$plugin_theme_actions, true ) && in_array( 'plugins_temas', $reglas, true ) ) {
			self::dispatch( 'Cambio en plugins o temas', $descripcion, $contexto );
			return;
		}

		// --- Ajustes críticos ---
		if ( 'ajuste_modificado' === $accion && in_array( 'ajustes_criticos', $reglas, true )
			&& ! empty( $datos['opcion'] ) && in_array( $datos['opcion'], self::$critical_options, true ) ) {
			self::dispatch( 'Se modificó un ajuste crítico', $descripcion, $contexto );
			return;
		}
	}

	/**
	 * ¿El usuario tiene rol de administrador?
	 */
	private static function is_admin_user( $user_id ) {
		$user = get_userdata( $user_id );
		return $user && in_array( 'administrator', (array) $user->roles, true );
	}

	/**
	 * Ráfaga de intentos fallidos: al llegar al umbral desde una misma IP
	 * en 15 minutos se alerta una vez, con enfriamiento de 30 minutos.
	 */
	private static function check_failed_burst( $settings, $contexto ) {
		$umbral = isset( $settings['umbral_fallidos'] ) ? max( 2, (int) $settings['umbral_fallidos'] ) : 5;
		$ip     = ! empty( $contexto['ip'] ) ? $contexto['ip'] : '';
		if ( '' === $ip ) {
			return;
		}

		$total = Auditoria_DB::count_failed_logins( $ip, 15 );
		if ( $total < $umbral ) {
			return;
		}

		$cooldown_key = 'auditoria_alert_cd_fallidos_' . md5( $ip );
		if ( get_transient( $cooldown_key ) ) {
			return;
		}
		set_transient( $cooldown_key, 1, 30 * MINUTE_IN_SECONDS );

		self::dispatch(
			'Ráfaga de intentos de sesión fallidos',
			sprintf( 'Se detectaron %d intentos de inicio de sesión fallidos desde la IP %s en los últimos 15 minutos.', $total, $ip ),
			$contexto
		);
	}

	/**
	 * Envía una alerta desde otro módulo del plugin (p. ej. la seguridad de
	 * WooCommerce), con los mismos canales y el mismo registro.
	 */
	public static function enviar( $titulo, $descripcion, $contexto = array() ) {
		self::dispatch( $titulo, $descripcion, wp_parse_args( $contexto, array( 'usuario' => '', 'ip' => '' ) ) );
	}

	/**
	 * Envía una alerta por los canales configurados y deja constancia en el log.
	 */
	private static function dispatch( $titulo, $descripcion, $contexto ) {
		$settings   = get_option( 'auditoria_check_settings', array() );
		$resultados = array();

		if ( ! empty( $settings['alerta_email'] ) && ! empty( $settings['alerta_email_dest'] ) ) {
			$ok = self::send_email( $settings['alerta_email_dest'], $titulo, $descripcion, $contexto );
			$resultados[] = 'correo: ' . ( $ok ? 'enviado' : 'falló' );
		}

		$token   = Auditoria_Secrets::get( 'telegram_token' );
		$chat_id = isset( $settings['telegram_chat_id'] ) ? trim( (string) $settings['telegram_chat_id'] ) : '';
		if ( ! empty( $settings['alerta_telegram'] ) && '' !== $token && '' !== $chat_id ) {
			$res = self::send_telegram( $token, $chat_id, $titulo, $descripcion, $contexto );
			$resultados[] = 'Telegram: ' . ( true === $res ? 'enviado' : 'falló (' . self::error_seguro( $res ) . ')' );
		}

		if ( $resultados ) {
			Auditoria_Logger::log( 'nucleo', 'alerta_enviada', sprintf(
				'Alerta crítica "%s" — %s.',
				$titulo,
				implode( ', ', $resultados )
			) );
		}
	}

	/**
	 * Limpia un mensaje de error antes de registrarlo o mostrarlo: la URL de
	 * la API de Telegram contiene el token en la ruta y no debe acabar en el
	 * log ni en pantalla.
	 */
	private static function error_seguro( $mensaje ) {
		$mensaje = (string) $mensaje;
		$mensaje = preg_replace( '#https?://\S*#i', '[url omitida]', $mensaje );
		$token   = Auditoria_Secrets::get( 'telegram_token' );
		if ( '' !== $token ) {
			$mensaje = str_replace( $token, '[token]', $mensaje );
		}
		return mb_substr( $mensaje, 0, 200 );
	}

	/**
	 * Correo de alerta.
	 */
	private static function send_email( $destino, $titulo, $descripcion, $contexto ) {
		$sitio  = get_bloginfo( 'name' );
		$asunto = sprintf( '[%s] 🚨 Alerta crítica: %s', $sitio, $titulo );

		$html  = '<div style="font-family:-apple-system,Segoe UI,Roboto,sans-serif;color:#101828;max-width:560px">';
		$html .= '<h2 style="color:#b42318;margin:0 0 8px">🚨 ' . esc_html( $titulo ) . '</h2>';
		$html .= '<p style="font-size:14px">' . esc_html( $descripcion ) . '</p>';
		$html .= '<p style="font-size:13px;color:#667085">';
		$html .= 'Sitio: ' . esc_html( $sitio ) . ' (' . esc_html( home_url() ) . ')<br>';
		if ( ! empty( $contexto['usuario'] ) ) {
			$html .= 'Usuario: ' . esc_html( $contexto['usuario'] ) . '<br>';
		}
		if ( ! empty( $contexto['ip'] ) ) {
			$html .= 'IP: ' . esc_html( $contexto['ip'] ) . '<br>';
		}
		$html .= 'Fecha: ' . esc_html( current_time( 'd/m/Y H:i:s' ) );
		$html .= '</p>';
		$html .= '<p style="font-size:12px;color:#98a2b3">Enviado por Auditoría Check. Revisa el log de auditoría para más detalle.</p>';
		$html .= '</div>';

		return wp_mail( $destino, $asunto, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/**
	 * Mensaje de alerta por Telegram (Bot API).
	 *
	 * @return true|string true si se envió; texto del error si falló.
	 */
	private static function send_telegram( $token, $chat_id, $titulo, $descripcion, $contexto ) {
		$sitio = get_bloginfo( 'name' );

		$texto  = '🚨 <b>' . esc_html( $sitio ) . '</b>' . "\n";
		$texto .= '<b>' . esc_html( $titulo ) . '</b>' . "\n";
		$texto .= esc_html( $descripcion ) . "\n";

		$detalle = array();
		if ( ! empty( $contexto['usuario'] ) ) {
			$detalle[] = 'Usuario: ' . $contexto['usuario'];
		}
		if ( ! empty( $contexto['ip'] ) ) {
			$detalle[] = 'IP: ' . $contexto['ip'];
		}
		$detalle[] = current_time( 'd/m/Y H:i:s' );
		$texto    .= esc_html( implode( ' · ', $detalle ) );

		$resp = wp_remote_post( 'https://api.telegram.org/bot' . rawurlencode( $token ) . '/sendMessage', array(
			'timeout' => 10,
			'body'    => array(
				'chat_id'                  => $chat_id,
				'text'                     => $texto,
				'parse_mode'               => 'HTML',
				'disable_web_page_preview' => 'true',
			),
		) );

		if ( is_wp_error( $resp ) ) {
			return $resp->get_error_message();
		}

		$codigo = (int) wp_remote_retrieve_response_code( $resp );
		if ( 200 === $codigo ) {
			return true;
		}

		$cuerpo = json_decode( wp_remote_retrieve_body( $resp ), true );
		return isset( $cuerpo['description'] ) ? $cuerpo['description'] : 'HTTP ' . $codigo;
	}

	/**
	 * Envía un mensaje de prueba por los canales configurados.
	 *
	 * @return array Lista de resultados legibles por canal.
	 */
	public static function send_test() {
		$settings   = get_option( 'auditoria_check_settings', array() );
		$resultados = array();
		$contexto   = array( 'usuario' => wp_get_current_user()->user_login, 'ip' => '' );
		$titulo     = 'Mensaje de prueba';
		$texto      = 'La configuración de alertas de Auditoría Check funciona correctamente.';

		if ( ! empty( $settings['alerta_email'] ) && ! empty( $settings['alerta_email_dest'] ) ) {
			$ok = self::send_email( $settings['alerta_email_dest'], $titulo, $texto, $contexto );
			$resultados[] = $ok
				? 'Correo enviado a ' . $settings['alerta_email_dest'] . '.'
				: 'El correo no se pudo enviar (revisa la configuración de correo del servidor).';
		}

		$token   = Auditoria_Secrets::get( 'telegram_token' );
		$chat_id = isset( $settings['telegram_chat_id'] ) ? trim( (string) $settings['telegram_chat_id'] ) : '';
		if ( ! empty( $settings['alerta_telegram'] ) && '' !== $token && '' !== $chat_id ) {
			$res = self::send_telegram( $token, $chat_id, $titulo, $texto, $contexto );
			$resultados[] = ( true === $res )
				? 'Mensaje de Telegram enviado.'
				: 'Telegram falló: ' . self::error_seguro( $res );
		}

		if ( ! empty( $settings['alerta_telegram'] ) && ( '' === $token || '' === $chat_id ) ) {
			$resultados[] = 'Telegram está activado pero falta ' . ( '' === $token ? 'el token del bot' : 'el chat ID' ) . '.';
		}

		if ( empty( $resultados ) ) {
			$resultados[] = 'No hay ningún canal de alertas activado; activa correo o Telegram y guarda.';
		}

		return $resultados;
	}
}
