<?php
/**
 * Endurecimiento de los comentarios.
 *
 * WordPress se defiende razonablemente solo: limita la frecuencia, retiene el
 * primer comentario de cada autor y manda a moderación lo que trae enlaces.
 * Lo que no hace es cerrar la puerta a los bots ni impedir que la cola de
 * moderación se convierta en un vertedero donde nadie mira, que es como acaba
 * colándose lo que sí importa.
 *
 * Cuidado transversal en todo el archivo: en WooCommerce **las reseñas de
 * producto son comentarios** (comment_type "review"). Cerrar los comentarios
 * sin distinguirlas deja la tienda sin valoraciones, así que cada restricción
 * dice explícitamente si las alcanza o no.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Comments_Security {

	/**
	 * Ventana del límite de frecuencia.
	 */
	const VENTANA = 600; // 10 minutos.

	private static function settings() {
		return wp_parse_args( get_option( 'auditoria_check_settings', array() ), array(
			'comentarios_off'         => 0,
			'comentarios_resenas'     => 1, // 1 = al desactivar, las reseñas siguen abiertas.
			'comentarios_captcha'     => 0,
			'comentarios_limite'      => 0,
			'comentarios_cerrar_dias' => 0,
			'comentarios_pings_off'   => 0,
			'comentarios_sin_web'     => 0,
		) );
	}

	public static function init() {
		$s = self::settings();

		if ( ! empty( $s['comentarios_off'] ) || (int) $s['comentarios_cerrar_dias'] > 0 ) {
			add_filter( 'comments_open', array( __CLASS__, 'filtrar_apertura' ), 20, 2 );
		}

		if ( ! empty( $s['comentarios_off'] ) ) {
			// Los ya publicados también se ocultan: cerrar solo los nuevos
			// dejaría a la vista el spam que motivó el cierre.
			add_filter( 'comments_array', array( __CLASS__, 'ocultar_existentes' ), 20, 2 );
		}

		if ( ! empty( $s['comentarios_pings_off'] ) || ! empty( $s['comentarios_off'] ) ) {
			add_filter( 'pings_open', '__return_false', 20 );
			add_filter( 'xmlrpc_methods', array( __CLASS__, 'quitar_pingback' ), 20 );
			add_filter( 'bloginfo_url', array( __CLASS__, 'ocultar_url_pingback' ), 10, 2 );
			add_action( 'wp_loaded', array( __CLASS__, 'bloquear_trackback' ), 1 );
		}

		if ( ! empty( $s['comentarios_sin_web'] ) ) {
			add_filter( 'comment_form_default_fields', array( __CLASS__, 'quitar_campo_web' ), 20 );
		}

		if ( ! empty( $s['comentarios_captcha'] ) && Auditoria_Security::turnstile_disponible() ) {
			add_action( 'comment_form_after_fields', array( __CLASS__, 'pintar_captcha' ) );
			add_action( 'comment_form_logged_in_after', array( __CLASS__, 'pintar_captcha' ) );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'cargar_script' ) );
		}

		// La verificación se engancha siempre que haya algo que verificar: el
		// captcha y el límite comparten el mismo punto de entrada.
		if ( ( ! empty( $s['comentarios_captcha'] ) && Auditoria_Security::turnstile_disponible() )
			|| (int) $s['comentarios_limite'] > 0 ) {
			add_filter( 'preprocess_comment', array( __CLASS__, 'revisar_envio' ), 5 );
		}
	}

	/**
	 * ¿Este contenido es una reseña de producto?
	 */
	private static function es_producto( $post_id ) {
		return 'product' === get_post_type( $post_id );
	}

	/**
	 * Cierra los comentarios según los ajustes.
	 */
	public static function filtrar_apertura( $abierto, $post_id ) {
		if ( ! $abierto ) {
			return $abierto;
		}

		$s = self::settings();

		// Las reseñas se respetan salvo que se pida explícitamente cerrarlas:
		// una tienda sin valoraciones pierde ventas, y quien desactiva los
		// comentarios del blog casi nunca quiere eso.
		if ( self::es_producto( $post_id ) && ! empty( $s['comentarios_resenas'] ) ) {
			return $abierto;
		}

		if ( ! empty( $s['comentarios_off'] ) ) {
			return false;
		}

		$dias = (int) $s['comentarios_cerrar_dias'];
		if ( $dias > 0 ) {
			$publicado = get_post_time( 'U', true, $post_id );
			if ( $publicado && ( time() - (int) $publicado ) > $dias * DAY_IN_SECONDS ) {
				return false;
			}
		}

		return $abierto;
	}

	/**
	 * Oculta los comentarios ya publicados cuando están desactivados.
	 */
	public static function ocultar_existentes( $comentarios, $post_id ) {
		$s = self::settings();

		if ( self::es_producto( $post_id ) && ! empty( $s['comentarios_resenas'] ) ) {
			return $comentarios;
		}

		return array();
	}

	/**
	 * Quita los métodos de pingback de XML-RPC.
	 */
	public static function quitar_pingback( $metodos ) {
		unset( $metodos['pingback.ping'], $metodos['pingback.extensions.getPingbacks'] );
		return $metodos;
	}

	/**
	 * Deja de anunciar la URL de pingback en la cabecera del sitio.
	 */
	public static function ocultar_url_pingback( $salida, $que ) {
		return ( 'pingback_url' === $que ) ? '' : $salida;
	}

	/**
	 * Cierra wp-trackback.php, que no pasa por XML-RPC y queda abierto aunque
	 * se bloquee aquel.
	 */
	public static function bloquear_trackback() {
		if ( empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}

		$ruta = (string) wp_unslash( $_SERVER['REQUEST_URI'] );
		$ruta = strtok( $ruta, '?' );

		// Comparación por segmentos, como en el ocultamiento del login: basta
		// que algún tramo de la ruta sea el script para considerarlo alcanzado.
		foreach ( explode( '/', (string) $ruta ) as $segmento ) {
			if ( 'wp-trackback.php' === strtolower( rawurldecode( $segmento ) ) ) {
				wp_die(
					'Los trackbacks están desactivados en este sitio.',
					'Trackbacks desactivados',
					array( 'response' => 403 )
				);
			}
		}
	}

	/**
	 * Quita el campo "Web" del formulario: no aporta nada al lector y es el
	 * motivo por el que existe la mayor parte del spam de comentarios.
	 */
	public static function quitar_campo_web( $campos ) {
		unset( $campos['url'] );
		return $campos;
	}

	public static function cargar_script() {
		if ( ! is_singular() || ! comments_open() ) {
			return;
		}
		wp_enqueue_script( 'cf-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
	}

	public static function pintar_captcha() {
		$s = get_option( 'auditoria_check_settings', array() );
		if ( empty( $s['turnstile_site_key'] ) ) {
			return;
		}
		printf(
			'<div class="cf-turnstile" data-sitekey="%s" style="margin:0 0 16px"></div>',
			esc_attr( $s['turnstile_site_key'] )
		);
	}

	/**
	 * Revisa el envío antes de que WordPress cree el comentario.
	 *
	 * @param array $datos Datos del comentario.
	 * @return array
	 */
	public static function revisar_envio( $datos ) {
		// Quien puede moderar no se somete a sus propias defensas: sería fácil
		// quedarse fuera al responder a un lector desde la propia entrada.
		if ( current_user_can( 'moderate_comments' ) ) {
			return $datos;
		}

		// Solo se revisan los envíos del formulario. Las importaciones y lo que
		// crean otros plugins por código no traen POST y no deben bloquearse.
		if ( empty( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return $datos;
		}

		$s = self::settings();

		if ( ! empty( $s['comentarios_captcha'] ) && Auditoria_Security::turnstile_disponible() ) {
			$resultado = Auditoria_Security::verificar_turnstile();
			if ( true !== $resultado ) {
				wp_die(
					wp_kses_post( $resultado ),
					'No se pudo publicar el comentario',
					array( 'response' => 403, 'back_link' => true )
				);
			}
		}

		$limite = (int) $s['comentarios_limite'];
		if ( $limite > 0 && ! self::dentro_del_limite( $limite ) ) {
			wp_die(
				'Has enviado demasiados comentarios en poco tiempo. Espera unos minutos antes de volver a intentarlo.',
				'Demasiados comentarios',
				array( 'response' => 429, 'back_link' => true )
			);
		}

		return $datos;
	}

	/**
	 * Cuenta los envíos recientes de una IP.
	 *
	 * @return bool true si aún puede comentar.
	 */
	private static function dentro_del_limite( $limite ) {
		$ip = Auditoria_Logger::get_ip();
		if ( ! $ip ) {
			return true;
		}

		// La IP no se guarda en claro en el nombre del transient: acaba en la
		// tabla de opciones, que es justo lo que se vuelca en cualquier copia
		// de seguridad compartida.
		$clave  = 'auditoria_cmt_' . md5( $ip );
		$actual = (int) get_transient( $clave );

		if ( $actual >= $limite ) {
			return false;
		}

		// La ventana no se renueva al contar: si se reescribiera la caducidad
		// en cada envío, un flujo constante nunca llegaría a expirar.
		set_transient( $clave, $actual + 1, self::VENTANA );

		return true;
	}

	/**
	 * Chequeos para los reportes, en el mismo formato que el resto.
	 */
	public static function hardening_checks() {
		$s      = self::settings();
		$checks = array();

		$abiertos = 'open' === get_option( 'default_comment_status' );
		$moderar  = '1' === (string) get_option( 'comment_moderation' );
		$previos  = '1' === (string) get_option( 'comment_previously_approved' );

		if ( ! empty( $s['comentarios_off'] ) ) {
			$checks[] = array(
				'chequeo' => 'Comentarios',
				'estado'  => 'ok',
				'detalle' => 'Los comentarios están desactivados en el sitio'
					. ( empty( $s['comentarios_resenas'] ) ? '.' : ', salvo las reseñas de producto.' ),
			);
		} else {
			$protegido = ! empty( $s['comentarios_captcha'] ) || (int) $s['comentarios_limite'] > 0;
			$checks[]  = array(
				'chequeo' => 'Comentarios',
				'estado'  => ( ! $abiertos || $protegido || $moderar || $previos ) ? 'ok' : 'aviso',
				'detalle' => ( ! $abiertos || $protegido || $moderar || $previos )
					? 'La entrada de comentarios tiene alguna restricción activa.'
					: 'Los comentarios están abiertos sin captcha, sin límite por IP y sin moderación previa: la cola se llenará de spam. Actívalo en la pestaña Seguridad.',
			);
		}

		$pendientes = (int) get_comments( array( 'status' => 'hold', 'count' => true ) );
		if ( $pendientes > 200 ) {
			$checks[] = array(
				'chequeo' => 'Cola de moderación',
				'estado'  => 'aviso',
				'detalle' => sprintf(
					'Hay %s comentarios pendientes de moderar. Una cola así de larga deja de revisarse, y es donde acaba pasando desapercibido lo que no debería.',
					number_format_i18n( $pendientes )
				),
			);
		}

		$pings = 'open' === get_option( 'default_ping_status' ) && empty( $s['comentarios_pings_off'] ) && empty( $s['comentarios_off'] );
		$checks[] = array(
			'chequeo' => 'Pingbacks y trackbacks',
			'estado'  => $pings ? 'aviso' : 'ok',
			'detalle' => $pings
				? 'Están abiertos. Además de ser una vía de spam, el pingback permite usar tu servidor para lanzar peticiones a terceros. Si no los usas, desactívalos en la pestaña Seguridad.'
				: 'Desactivados: el sitio no puede usarse para lanzar peticiones a terceros por esta vía.',
		);

		return $checks;
	}
}
