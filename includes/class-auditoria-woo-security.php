<?php
/**
 * Seguridad específica de WooCommerce.
 *
 * Una tienda abre superficies de ataque que no existen en un WordPress normal
 * y que las protecciones generales del plugin NO cubren:
 *
 *  - El formulario de "Mi cuenta" autentica sin pasar por wp-login.php, así
 *    que la ruta de acceso oculta y el captcha del panel no lo protegen.
 *  - Los webhooks y las claves de la API REST permiten exfiltrar el catálogo
 *    de pedidos y clientes sin volver a tocar el sitio.
 *  - El checkout es el objetivo del "card testing": ráfagas de pagos fallidos
 *    para validar tarjetas robadas.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Woo_Security {

	private static function settings() {
		return get_option( 'auditoria_check_settings', array() );
	}

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		$s = self::settings();

		// --- Captcha en los formularios de Mi cuenta ---
		if ( ! empty( $s['woo_captcha'] ) && Auditoria_Security::turnstile_disponible() ) {
			add_action( 'woocommerce_login_form', array( __CLASS__, 'captcha_widget' ) );
			add_action( 'woocommerce_register_form', array( __CLASS__, 'captcha_widget' ) );
			add_action( 'woocommerce_lostpassword_form', array( __CLASS__, 'captcha_widget' ) );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'captcha_script' ) );

			// IMPORTANTE: 'woocommerce_process_registration_errors' solo corre en
			// el POST del formulario de Mi cuenta. 'woocommerce_registration_errors'
			// vive dentro de wc_create_new_customer(), que también llama el
			// CHECKOUT y la API: engancharlo ahí rompe la compra de clientes
			// nuevos y cualquier alta programática.
			add_filter( 'woocommerce_process_login_errors', array( __CLASS__, 'validar_login' ), 10, 1 );
			add_filter( 'woocommerce_process_registration_errors', array( __CLASS__, 'validar_registro' ), 10, 1 );
		}

		// --- Ocultar la versión de WooCommerce ---
		if ( ! empty( $s['woo_hide_version'] ) ) {
			// wc_generator_tag es un FILTRO de get_the_generator_*, no una
			// acción de wp_head: hay que quitarlo de donde está de verdad.
			add_action( 'init', array( __CLASS__, 'quitar_generator' ) );
			// La versión la añade WP_Scripts al imprimir, no la URL del asset.
			add_filter( 'script_loader_src', array( __CLASS__, 'quitar_version_assets' ), 10, 2 );
			add_filter( 'style_loader_src', array( __CLASS__, 'quitar_version_assets' ), 10, 2 );
		}

		// --- Restringir la API REST de WooCommerce ---
		if ( ! empty( $s['woo_rest_off'] ) ) {
			add_filter( 'woocommerce_rest_check_permissions', array( __CLASS__, 'restringir_rest' ), 10, 4 );
		}

		// --- Detección de card testing (ráfaga de pagos fallidos) ---
		if ( ! empty( $s['woo_card_testing'] ) ) {
			add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'on_pago_fallido' ), 10, 1 );
		}

		// --- Auditoría de webhooks y claves de API ---
		// Se registra si la categoría WooCommerce está activa o si el usuario
		// pidió expresamente la alerta de exfiltración: no se audita algo que
		// se ha desactivado en ambos sitios.
		$eventos = isset( $s['eventos_activos'] ) ? (array) $s['eventos_activos'] : array();
		$reglas  = isset( $s['alertas_activas'] ) ? (array) $s['alertas_activas'] : array();
		if ( ! in_array( 'woocommerce', $eventos, true ) && ! in_array( 'woo_exfiltracion', $reglas, true ) ) {
			return;
		}

		add_action( 'woocommerce_new_webhook', array( __CLASS__, 'on_webhook_creado' ), 10, 1 );
		add_action( 'woocommerce_webhook_updated', array( __CLASS__, 'on_webhook_actualizado' ), 10, 1 );
		add_action( 'woocommerce_webhook_deleted', array( __CLASS__, 'on_webhook_eliminado' ), 10, 2 );
		// WooCommerce NO dispara ninguna acción al crear o revocar claves de
		// la API REST (se gestionan por AJAX sin do_action), así que se
		// detectan comparando una instantánea al final de las peticiones
		// del panel.
		if ( is_admin() ) {
			add_action( 'shutdown', array( __CLASS__, 'revisar_api_keys' ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Captcha en Mi cuenta                                                */
	/* ------------------------------------------------------------------ */

	public static function captcha_script() {
		if ( is_user_logged_in() || ! function_exists( 'is_account_page' ) ) {
			return;
		}
		// También en el checkout: ahí se pinta el formulario de acceso del
		// cliente recurrente, y sin el script el widget queda vacío y el
		// acceso resulta imposible.
		if ( ! is_account_page() && ! is_checkout() ) {
			return;
		}
		wp_enqueue_script( 'cf-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
	}

	public static function captcha_widget() {
		$s = self::settings();
		printf(
			'<div class="cf-turnstile" data-sitekey="%s" style="margin:0 0 16px"></div>',
			esc_attr( isset( $s['turnstile_site_key'] ) ? $s['turnstile_site_key'] : '' )
		);
	}

	/**
	 * Valida el captcha en el inicio de sesión de Mi cuenta.
	 *
	 * @param WP_Error $errores Errores acumulados por WooCommerce.
	 * @return WP_Error
	 */
	public static function validar_login( $errores ) {
		$resultado = Auditoria_Security::verificar_turnstile();
		if ( true !== $resultado ) {
			// WooCommerce ya antepone su propio "Error:".
			$errores->add( 'turnstile', wp_strip_all_tags( str_replace( 'Error:', '', $resultado ) ) );
		}
		return $errores;
	}

	/**
	 * Valida el captcha en el registro de clientes.
	 */
	public static function validar_registro( $errores ) {
		$resultado = Auditoria_Security::verificar_turnstile();
		if ( true !== $resultado ) {
			$errores->add( 'turnstile', wp_strip_all_tags( str_replace( 'Error:', '', $resultado ) ) );
		}
		return $errores;
	}

	/* ------------------------------------------------------------------ */
	/* Ocultar versión                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Quita el número de versión de los CSS y JS de WooCommerce.
	 */
	public static function quitar_version_assets( $src, $handle = '' ) {
		if ( ! is_string( $src ) || false === strpos( $src, '/woocommerce/' ) ) {
			return $src;
		}
		return remove_query_arg( 'ver', $src );
	}

	public static function quitar_generator() {
		remove_filter( 'get_the_generator_html', 'wc_generator_tag', 10 );
		remove_filter( 'get_the_generator_xhtml', 'wc_generator_tag', 10 );
	}

	/* ------------------------------------------------------------------ */
	/* API REST de WooCommerce                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Exige una capacidad real de la tienda para las rutas de la API REST
	 * de WooCommerce. Sin esto, cualquier integración con una clave filtrada
	 * (o un rol mal configurado) puede leer pedidos y clientes completos.
	 *
	 * No afecta a la Store API pública (/wc/store/), que necesita el carrito
	 * y el checkout del propio sitio.
	 */
	public static function restringir_rest( $permitido, $contexto, $objeto_id, $tipo ) {
		if ( ! $permitido ) {
			return $permitido;
		}

		// Nombres reales que pasa WooCommerce (wc-rest-functions.php):
		// shop_order, user, reports, settings, system_status, webhooks…
		// 'reports' se deja fuera a propósito: cortarlo rompe WooCommerce
		// Analytics para roles con view_woocommerce_reports.
		$sensibles = array( 'shop_order', 'settings', 'system_status', 'webhooks' );

		if ( in_array( $tipo, $sensibles, true ) ) {
			return current_user_can( 'manage_woocommerce' );
		}

		// Los datos de cliente: cada cual puede leer los suyos (WooCommerce
		// lo permite por diseño); el resto exige administrar la tienda.
		if ( 'user' === $tipo ) {
			if ( $objeto_id && (int) $objeto_id === get_current_user_id() ) {
				return $permitido;
			}
			return current_user_can( 'manage_woocommerce' );
		}

		return $permitido;
	}

	/* ------------------------------------------------------------------ */
	/* Card testing                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Ráfaga de pagos fallidos desde una misma IP: patrón típico de
	 * validación de tarjetas robadas contra el checkout.
	 */
	public static function on_pago_fallido( $order_id ) {
		$order = wc_get_order( $order_id );

		// La IP del comprador guardada en el pedido, NO la de la petición: las
		// pasarelas confirman por IPN desde sus propios servidores y el cron
		// corre sin IP, así que get_ip() agruparía a todos los clientes bajo
		// una sola dirección o perdería el evento.
		$ip = $order ? $order->get_customer_ip_address() : '';

		Auditoria_Logger::log( 'woocommerce', 'pago_fallido', sprintf(
			'El pago del pedido #%s falló%s.',
			$order ? $order->get_order_number() : $order_id,
			$ip ? ' (IP del comprador: ' . $ip . ')' : ''
		), array( 'pedido_id' => $order_id, 'ip_comprador' => $ip ) );

		if ( '' === $ip ) {
			return;
		}

		$s      = self::settings();
		$umbral = isset( $s['woo_umbral_pagos'] ) ? max( 2, (int) $s['woo_umbral_pagos'] ) : 4;
		$total  = Auditoria_DB::count_pagos_fallidos_ip( $ip, 60 );

		if ( $total < $umbral ) {
			return;
		}

		$reglas = isset( $s['alertas_activas'] ) ? (array) $s['alertas_activas'] : array();
		if ( ! in_array( 'woo_card_testing', $reglas, true ) ) {
			return;
		}

		$cooldown = 'auditoria_alert_cd_carding_' . md5( $ip );
		if ( get_transient( $cooldown ) ) {
			return;
		}
		set_transient( $cooldown, 1, HOUR_IN_SECONDS );

		Auditoria_Alerts::enviar(
			'Posible prueba de tarjetas robadas (card testing)',
			sprintf(
				'Se registraron %d pagos fallidos desde la IP %s en la última hora. Es el patrón habitual para validar tarjetas robadas contra el checkout.',
				$total,
				$ip
			),
			array( 'usuario' => '', 'ip' => $ip )
		);
	}

	/* ------------------------------------------------------------------ */
	/* Webhooks y claves de API (exfiltración)                             */
	/* ------------------------------------------------------------------ */

	private static function datos_webhook( $webhook ) {
		if ( ! $webhook instanceof WC_Webhook ) {
			$webhook = new WC_Webhook( $webhook );
		}
		return array(
			'nombre'  => $webhook->get_name(),
			'tema'    => $webhook->get_topic(),
			'destino' => $webhook->get_delivery_url(),
			'estado'  => $webhook->get_status(),
		);
	}

	public static function on_webhook_creado( $webhook_id ) {
		$d = self::datos_webhook( $webhook_id );

		Auditoria_Logger::log( 'woocommerce', 'webhook_creado', sprintf(
			'Se creó el webhook "%s" (%s) que envía datos a %s.',
			$d['nombre'],
			$d['tema'],
			$d['destino']
		), array(
			'cambios'    => array(
				'Destino' => array( 'antes' => '(nuevo)', 'despues' => $d['destino'] ),
				'Tema'    => array( 'antes' => '(nuevo)', 'despues' => $d['tema'] ),
				'Estado'  => array( 'antes' => '(nuevo)', 'despues' => $d['estado'] ),
			),
			'webhook_id' => $webhook_id,
		) );

		self::alertar_exfiltracion(
			'Se creó un webhook de WooCommerce',
			sprintf( 'El webhook "%s" (%s) enviará datos de la tienda a %s. Un webhook creado sin tu conocimiento permite exfiltrar pedidos y clientes de forma continua.', $d['nombre'], $d['tema'], $d['destino'] )
		);
	}

	public static function on_webhook_actualizado( $webhook_id ) {
		$d = self::datos_webhook( $webhook_id );
		Auditoria_Logger::log( 'woocommerce', 'webhook_actualizado', sprintf(
			'Se modificó el webhook "%s" (%s → %s).',
			$d['nombre'],
			$d['tema'],
			$d['destino']
		), array( 'webhook_id' => $webhook_id ) );
	}

	public static function on_webhook_eliminado( $webhook_id, $webhook = null ) {
		Auditoria_Logger::log( 'woocommerce', 'webhook_eliminado', sprintf(
			'Se eliminó el webhook #%s.',
			$webhook_id
		), array( 'webhook_id' => $webhook_id ) );
	}

	/**
	 * Detecta altas y bajas de claves de la API REST comparando una
	 * instantánea, porque WooCommerce no dispara ninguna acción al
	 * gestionarlas (van por AJAX, sin do_action).
	 */
	public static function revisar_api_keys() {
		global $wpdb;

		$tabla = $wpdb->prefix . 'woocommerce_api_keys';
		$filas = $wpdb->get_results( "SELECT key_id, description, permissions, user_id FROM {$tabla}" );
		if ( null === $filas ) {
			return;
		}

		$actual = array();
		foreach ( $filas as $f ) {
			$actual[ (int) $f->key_id ] = array(
				'descripcion' => $f->description,
				'permisos'    => $f->permissions,
				'usuario'     => (int) $f->user_id,
			);
		}

		$previo = get_option( 'auditoria_check_api_keys', null );
		update_option( 'auditoria_check_api_keys', $actual, false );

		// Primera ejecución: solo se guarda la línea base.
		if ( ! is_array( $previo ) ) {
			return;
		}

		foreach ( array_diff_key( $actual, $previo ) as $id => $datos ) {
			$usuario = get_userdata( $datos['usuario'] );
			Auditoria_Logger::log( 'woocommerce', 'api_key_creada', sprintf(
				'Se creó una clave de la API REST: "%s" (permisos: %s, usuario: %s).',
				$datos['descripcion'],
				$datos['permisos'],
				$usuario ? $usuario->user_login : '#' . $datos['usuario']
			), array(
				'cambios' => array(
					'Clave'    => array( 'antes' => '(no existía)', 'despues' => $datos['descripcion'] ),
					'Permisos' => array( 'antes' => '—', 'despues' => $datos['permisos'] ),
				),
				'key_id'  => $id,
			) );

			self::alertar_exfiltracion(
				'Se creó una clave de la API REST de WooCommerce',
				sprintf( 'Clave "%s" con permisos de %s. Una clave de lectura da acceso completo al historial de pedidos y a los datos de los clientes.', $datos['descripcion'], $datos['permisos'] )
			);
		}

		foreach ( array_diff_key( $previo, $actual ) as $id => $datos ) {
			Auditoria_Logger::log( 'woocommerce', 'api_key_eliminada', sprintf(
				'Se revocó la clave de la API REST "%s".',
				isset( $datos['descripcion'] ) ? $datos['descripcion'] : '#' . $id
			), array( 'key_id' => $id ) );
		}
	}

	/**
	 * Alerta de exfiltración, si la regla está activa.
	 */
	private static function alertar_exfiltracion( $titulo, $descripcion ) {
		$s      = self::settings();
		$reglas = isset( $s['alertas_activas'] ) ? (array) $s['alertas_activas'] : array();

		if ( ! in_array( 'woo_exfiltracion', $reglas, true ) ) {
			return;
		}

		$user = wp_get_current_user();
		Auditoria_Alerts::enviar( $titulo, $descripcion, array(
			'usuario' => ( $user && $user->ID ) ? $user->user_login : '',
			'ip'      => Auditoria_Logger::get_ip(),
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Chequeos para el reporte                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Chequeos de endurecimiento propios de la tienda.
	 * Mismo formato que los del núcleo: {chequeo, estado, detalle}.
	 */
	public static function hardening_checks() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return array();
		}

		global $wpdb;
		$checks = array();
		$s      = self::settings();

		// 1. Captcha en Mi cuenta.
		$activo = ! empty( $s['woo_captcha'] ) && Auditoria_Security::turnstile_disponible();
		$checks[] = array(
			'chequeo' => 'WooCommerce: captcha en Mi cuenta',
			'estado'  => $activo ? 'ok' : 'aviso',
			'detalle' => $activo
				? 'Los formularios de acceso y registro de la tienda están protegidos con captcha.'
				: 'El formulario de "Mi cuenta" autentica sin pasar por wp-login.php: ni la ruta de acceso personalizada ni el captcha del panel lo protegen. Actívalo en la pestaña Seguridad.',
		);

		// 2. Claves de la API REST vivas.
		$claves = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_api_keys" );
		$checks[] = array(
			'chequeo' => 'WooCommerce: claves de la API REST',
			'estado'  => $claves > 0 ? 'aviso' : 'ok',
			'detalle' => $claves > 0
				? sprintf( 'Hay %d clave(s) de API activas. Cada una da acceso programático a pedidos y clientes: revisa que todas correspondan a integraciones que sigues usando.', $claves )
				: 'No hay claves de la API REST creadas.',
		);

		// 3. Webhooks activos (vía de exfiltración continua).
		$webhooks = array();
		if ( class_exists( 'WC_Data_Store' ) ) {
			try {
				$almacen  = WC_Data_Store::load( 'webhook' );
				$webhooks = $almacen->search_webhooks( array( 'status' => 'active', 'limit' => 50 ) );
			} catch ( Throwable $e ) {
				$webhooks = array();
			}
		}
		$destinos = array();
		foreach ( (array) $webhooks as $wid ) {
			$wh = new WC_Webhook( $wid );
			$host = wp_parse_url( $wh->get_delivery_url(), PHP_URL_HOST );
			if ( $host && $host !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
				$destinos[] = $host;
			}
		}
		$destinos = array_unique( $destinos );
		$checks[] = array(
			'chequeo' => 'WooCommerce: webhooks a dominios externos',
			'estado'  => $destinos ? 'aviso' : 'ok',
			'detalle' => $destinos
				? sprintf( 'Hay webhooks activos enviando datos de la tienda a: %s. Confirma que cada destino es una integración legítima.', implode( ', ', $destinos ) )
				: 'No hay webhooks activos enviando datos fuera del sitio.',
		);

		// 4. Registro de clientes.
		$registro = ( 'yes' === get_option( 'woocommerce_enable_myaccount_registration' ) );
		$checks[] = array(
			'chequeo' => 'WooCommerce: registro de clientes',
			'estado'  => $registro ? 'aviso' : 'ok',
			'detalle' => $registro
				? 'El registro desde "Mi cuenta" está abierto. Es legítimo en una tienda, pero conviene protegerlo con captcha para evitar cuentas automatizadas.'
				: 'El registro de clientes desde "Mi cuenta" está cerrado.',
		);

		return $checks;
	}
}
