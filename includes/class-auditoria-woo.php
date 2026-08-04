<?php
/**
 * Soporte WooCommerce: audita productos (precios, inventario, SKU),
 * pedidos (creación y cambios de estado), cupones y ajustes de la tienda,
 * con el detalle antes → después. Solo se activa si WooCommerce está activo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Woo {

	/**
	 * Buffer de cambios de meta (precios, stock...) por producto/cupón,
	 * volcado en una sola entrada al final de la petición.
	 */
	private static $meta_buffer = array();

	/**
	 * Pedidos ya registrados en esta petición (evita duplicados cuando
	 * disparan tanto los hooks de WooCommerce como los de posts).
	 */
	private static $pedidos_procesados = array();

	/**
	 * Metadatos vigilados por tipo de contenido.
	 */
	private static $watched_meta = array(
		'product'     => array(
			'_regular_price' => 'Precio normal',
			'_sale_price'    => 'Precio rebajado',
			'_stock'         => 'Inventario',
			'_stock_status'  => 'Estado de inventario',
			'_sku'           => 'SKU',
		),
		'shop_coupon' => array(
			'coupon_amount' => 'Valor del cupón',
			'discount_type' => 'Tipo de descuento',
		),
	);

	/**
	 * Ajustes de la tienda vigilados (escalares).
	 */
	private static $watched_options = array(
		'woocommerce_currency'              => 'Moneda',
		'woocommerce_default_country'       => 'País/región de la tienda',
		'woocommerce_store_address'         => 'Dirección de la tienda',
		'woocommerce_store_city'            => 'Ciudad de la tienda',
		'woocommerce_calc_taxes'            => 'Cálculo de impuestos',
		'woocommerce_prices_include_tax'    => 'Precios incluyen impuestos',
		'woocommerce_enable_guest_checkout' => 'Compra como invitado',
		'woocommerce_enable_coupons'        => 'Cupones habilitados',
	);

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		$settings = get_option( 'auditoria_check_settings', array() );
		$eventos  = isset( $settings['eventos_activos'] ) ? (array) $settings['eventos_activos'] : array();
		if ( ! in_array( 'woocommerce', $eventos, true ) ) {
			return;
		}

		// Pedidos (los hooks de WooCommerce cubren tanto HPOS como el almacenamiento clásico).
		add_action( 'woocommerce_new_order', array( __CLASS__, 'on_new_order' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_order_status' ), 10, 4 );
		add_action( 'woocommerce_trash_order', array( __CLASS__, 'on_order_trash' ), 10, 1 );
		add_action( 'woocommerce_delete_order', array( __CLASS__, 'on_order_delete' ), 10, 1 );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_order_post_trash' ), 10, 1 );

		// Precios, inventario, SKU y cupones (metadatos).
		add_action( 'update_post_meta', array( __CLASS__, 'on_meta_update' ), 10, 4 );
		add_action( 'shutdown', array( __CLASS__, 'flush_meta_changes' ) );

		// Ajustes de la tienda y pasarelas.
		add_action( 'updated_option', array( __CLASS__, 'on_option_updated' ), 10, 3 );
	}

	/* ------------------------------------------------------------------ */
	/* Pedidos                                                             */
	/* ------------------------------------------------------------------ */

	private static function order_label( $order ) {
		$cliente = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		if ( '' === $cliente ) {
			$cliente = $order->get_billing_email() ? $order->get_billing_email() : 'invitado';
		}
		return sprintf( '#%s (total: %s %s, cliente: %s)', $order->get_order_number(), $order->get_total(), get_woocommerce_currency(), $cliente );
	}

	public static function on_new_order( $order_id, $order = null ) {
		$order = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		Auditoria_Logger::log( 'woocommerce', 'pedido_creado', sprintf( 'Se creó el pedido %s.', self::order_label( $order ) ), array( 'pedido_id' => $order_id ) );
	}

	public static function on_order_status( $order_id, $de, $a, $order ) {
		$antes   = wc_get_order_status_name( $de );
		$despues = wc_get_order_status_name( $a );

		Auditoria_Logger::log( 'woocommerce', 'pedido_cambio_estado', sprintf(
			'El pedido #%s cambió de estado: %s → %s.',
			$order instanceof WC_Order ? $order->get_order_number() : $order_id,
			$antes,
			$despues
		), array(
			'cambios'   => array( 'Estado' => array( 'antes' => $antes, 'despues' => $despues ) ),
			'pedido_id' => $order_id,
		) );
	}

	public static function on_order_trash( $order_id ) {
		if ( isset( self::$pedidos_procesados[ $order_id ] ) ) {
			return;
		}
		self::$pedidos_procesados[ $order_id ] = true;
		Auditoria_Logger::log( 'woocommerce', 'pedido_papelera', sprintf( 'Se envió a la papelera el pedido #%s.', $order_id ), array( 'pedido_id' => $order_id ) );
	}

	public static function on_order_delete( $order_id ) {
		Auditoria_Logger::log( 'woocommerce', 'pedido_eliminado', sprintf( 'Se eliminó permanentemente el pedido #%s.', $order_id ), array( 'pedido_id' => $order_id ) );
	}

	/**
	 * En el almacenamiento clásico (pedidos como posts), la papelera puede
	 * entrar por wp_trash_post sin pasar por el hook de WooCommerce.
	 */
	public static function on_order_post_trash( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			self::on_order_trash( $post_id );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Precios, inventario y cupones (metadatos)                           */
	/* ------------------------------------------------------------------ */

	public static function on_meta_update( $meta_id, $post_id, $meta_key, $nuevo_valor ) {
		$tipo = get_post_type( $post_id );
		if ( 'product_variation' === $tipo ) {
			$tipo = 'product';
		}
		if ( ! isset( self::$watched_meta[ $tipo ][ $meta_key ] ) ) {
			return;
		}

		$viejo_valor = get_post_meta( $post_id, $meta_key, true );
		if ( (string) $viejo_valor === (string) $nuevo_valor ) {
			return;
		}

		$etiqueta = self::$watched_meta[ $tipo ][ $meta_key ];

		// Si el mismo campo cambia varias veces en la petición, conservar el
		// "antes" original y actualizar solo el "después".
		if ( ! isset( self::$meta_buffer[ $post_id ][ $etiqueta ] ) ) {
			self::$meta_buffer[ $post_id ][ $etiqueta ] = array(
				'antes' => self::formato_meta( $meta_key, $viejo_valor ),
			);
		}
		self::$meta_buffer[ $post_id ][ $etiqueta ]['despues'] = self::formato_meta( $meta_key, $nuevo_valor );
	}

	private static function formato_meta( $meta_key, $valor ) {
		if ( '_stock_status' === $meta_key ) {
			$mapa = array( 'instock' => 'En inventario', 'outofstock' => 'Agotado', 'onbackorder' => 'Por pedido' );
			return isset( $mapa[ $valor ] ) ? $mapa[ $valor ] : (string) $valor;
		}
		$valor = trim( (string) $valor );
		return ( '' === $valor ) ? '(vacío)' : $valor;
	}

	public static function flush_meta_changes() {
		foreach ( self::$meta_buffer as $post_id => $cambios ) {
			$titulo = get_the_title( $post_id );
			$tipo   = get_post_type( $post_id );

			if ( 'shop_coupon' === $tipo ) {
				$accion      = 'cupon_editado';
				$descripcion = sprintf( 'Se editó el cupón "%s". Campos modificados: %s.', $titulo, strtolower( implode( ', ', array_keys( $cambios ) ) ) );
			} else {
				$accion      = 'producto_editado';
				$descripcion = sprintf( 'Se editó el producto "%s". Campos modificados: %s.', $titulo, strtolower( implode( ', ', array_keys( $cambios ) ) ) );
			}

			Auditoria_Logger::log( 'woocommerce', $accion, $descripcion, array(
				'cambios' => $cambios,
				'post_id' => $post_id,
			) );
		}
		self::$meta_buffer = array();
	}

	/* ------------------------------------------------------------------ */
	/* Ajustes de la tienda                                                */
	/* ------------------------------------------------------------------ */

	public static function on_option_updated( $option, $old_value, $value ) {
		// Ajustes escalares de la tienda.
		if ( isset( self::$watched_options[ $option ] ) ) {
			$etiqueta = self::$watched_options[ $option ];
			Auditoria_Logger::log( 'woocommerce', 'ajuste_tienda', sprintf(
				'Se modificó el ajuste de la tienda "%s".',
				$etiqueta
			), array(
				'cambios' => array(
					$etiqueta => array(
						'antes'   => self::valor_corto( $old_value ),
						'despues' => self::valor_corto( $value ),
					),
				),
				'opcion'  => $option,
			) );
			return;
		}

		// Configuración de pasarelas de pago, envíos y correos
		// (woocommerce_*_settings): se registran las claves que cambiaron,
		// enmascarando credenciales.
		if ( preg_match( '/^woocommerce_[a-z0-9_]+_settings$/', $option ) && is_array( $old_value ) && is_array( $value ) ) {
			$claves  = array_unique( array_merge( array_keys( $old_value ), array_keys( $value ) ) );
			$cambios = array();

			foreach ( $claves as $clave ) {
				$antes   = isset( $old_value[ $clave ] ) ? $old_value[ $clave ] : null;
				$despues = isset( $value[ $clave ] ) ? $value[ $clave ] : null;
				if ( $antes === $despues ) {
					continue;
				}
				$cambios[ $clave ] = array(
					'antes'   => self::valor_meta_seguro( $clave, $antes ),
					'despues' => self::valor_meta_seguro( $clave, $despues ),
				);
			}

			if ( $cambios ) {
				$modulo = preg_replace( '/^woocommerce_|_settings$/', '', $option );
				Auditoria_Logger::log( 'woocommerce', 'config_tienda_modificada', sprintf(
					'Se modificó la configuración "%s" de WooCommerce (%s).',
					$modulo,
					strtolower( implode( ', ', array_keys( $cambios ) ) )
				), array(
					'cambios' => $cambios,
					'opcion'  => $option,
				) );
			}
		}
	}

	/**
	 * Claves de configuración que SÍ es seguro registrar en claro.
	 * Todo lo demás se enmascara: es una lista blanca precisamente porque
	 * cada pasarela nombra sus credenciales de forma distinta y una lista
	 * negra siempre deja fuera alguna (passphrase, signature, cert…).
	 */
	private static $claves_publicas = array(
		'enabled', 'title', 'order_button_text',
		'testmode', 'sandbox', 'debug', 'logging', 'method_title',
		'checkout_label', 'placement', 'button_type', 'capture', 'sort',
	);
	// 'description' e 'instructions' quedan FUERA a propósito: en las
	// pasarelas de transferencia y cheque del núcleo de WooCommerce los
	// comercios pegan ahí su número de cuenta bancaria.

	/**
	 * Devuelve el valor solo si la clave está en la lista blanca; en caso
	 * contrario lo enmascara. Recorre los arrays anidados, para que una
	 * credencial escondida en un subarray tampoco acabe en el log.
	 */
	private static function valor_meta_seguro( $clave, $valor, $profundidad = 0 ) {
		if ( null === $valor ) {
			return '(no existía)';
		}

		if ( is_array( $valor ) ) {
			if ( $profundidad >= 4 ) {
				return '{…}';
			}
			$partes = array();
			foreach ( $valor as $sub_clave => $sub_valor ) {
				$partes[] = $sub_clave . ': ' . self::valor_meta_seguro( $sub_clave, $sub_valor, $profundidad + 1 );
			}
			return self::valor_corto( '{' . implode( ', ', $partes ) . '}' );
		}

		if ( ! in_array( strtolower( (string) $clave ), self::$claves_publicas, true ) ) {
			return ( '' === trim( (string) $valor ) ) ? '(vacío)' : '••••••••';
		}

		return self::valor_corto( $valor );
	}

	private static function valor_corto( $valor ) {
		if ( ! is_scalar( $valor ) ) {
			$valor = wp_json_encode( $valor );
		}
		$valor = trim( (string) $valor );
		if ( '' === $valor ) {
			return '(vacío)';
		}
		return ( mb_strlen( $valor ) > 120 ) ? mb_substr( $valor, 0, 120 ) . '…' : $valor;
	}
}
