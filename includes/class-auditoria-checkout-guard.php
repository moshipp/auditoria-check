<?php
/**
 * Límites para pedidos de WooCommerce, independientes del acceso a WordPress.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class Auditoria_Checkout_Guard {
	const OPTION = 'auditoria_check_checkout_guard';
	const PAGE = 'auditoria-check-checkout';
	const CAP = 'manage_options';
	const WINDOW = 120;
	const BAN_TIME = 600;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_auditoria_checkout_guard', array( __CLASS__, 'save' ) );
		add_action( Auditoria_Cron::HOOK_LIMPIEZA, array( __CLASS__, 'cleanup' ) );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'classic' ), 10, 2 );
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'store' ), 10, 4 );
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'auditoria_checkout_guard';
	}

	private static function config() {
		return wp_parse_args( get_option( self::OPTION, array() ), array( 'mode' => 'off', 'limit' => 8, 'verified' => false, 'ready' => false ) );
	}

	private static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			ip varchar(45) NOT NULL,
			kind varchar(8) NOT NULL,
			expires bigint(20) unsigned NOT NULL,
			hits int(10) unsigned NOT NULL DEFAULT 0,
			flagged tinyint(1) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (ip,kind),
			KEY expires (expires)
		) {$charset};" );
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Comparar IPs canónicas; nunca castigar un proxy Cloudflare ni una IP local.
	 */
	public static function public_ip( $raw ) {
		$ip = trim( (string) $raw );
		$packed = filter_var( $ip, FILTER_VALIDATE_IP ) ? inet_pton( $ip ) : false;
		if ( false === $packed ) { return ''; }
		if ( 16 === strlen( $packed ) && substr( $packed, 0, 12 ) === str_repeat( chr( 0 ), 10 ) . chr( 255 ) . chr( 255 ) ) {
			$packed = substr( $packed, 12 );
		}
		$ip = inet_ntop( $packed );
		if ( preg_match( '/^100\\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\\./', $ip ) || ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) || Auditoria_Logger::is_cloudflare_ip( $ip ) ) {
			return '';
		}
		return $ip;
	}

	public static function classic( $data, $errors ) {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { return; }
		$wait = self::decide( 'clásico' );
		if ( $wait > 0 ) {
			// Mantener el formato de error que entiende el checkout clásico.
			$errors->add( 'auditoria_checkout_limit', self::message( $wait ) );
		}
	}

	public static function store( $result, $request, $route, $handler ) {
		if ( null !== $result || 'POST' !== $request->get_method() || ! preg_match( '~^/wc/store/(?:v[0-9]+/)?checkout/?$~D', $request->get_route() ) ) { return $result; }
		$wait = self::decide( 'Store API' );
		if ( $wait < 1 ) { return $result; }
		return new WP_REST_Response(
			array( 'code' => 'auditoria_checkout_limit', 'message' => self::message( $wait ), 'data' => array( 'status' => 429 ) ),
			429,
			array( 'Retry-After' => (string) $wait, 'Cache-Control' => 'no-store' )
		);
	}

	private static function message( $wait ) {
		return sprintf( 'Se enviaron demasiados intentos de pedido. Vuelve a intentarlo en %d minuto(s).', max( 1, (int) ceil( $wait / 60 ) ) );
	}

	private static function log( $action, $ip, $desc, $details = array() ) {
		Auditoria_Logger::log( 'woocommerce', $action, $desc, array_merge( array( 'ip_objetivo' => $ip ), $details ) );
	}

	private static function decide( $channel ) {
		global $wpdb;
		$c = self::config();
		if ( empty( $c['ready'] ) ) { return 0; }
		$ip = self::public_ip( Auditoria_Logger::get_ip() );
		if ( '' === $ip ) { return 0; }
		$now = time();
		$table = self::table();
		$verified = ! empty( $c['verified'] );
		$enforce = $verified && 'enforce' === $c['mode'];
		if ( $verified ) {
			$expiry = $wpdb->get_var( $wpdb->prepare(
				"SELECT MAX(expires) FROM {$table} WHERE ip=%s AND (kind='manual' OR (kind='auto' AND %d=1)) AND expires>%d",
				$ip, $enforce ? 1 : 0, $now
			) );
			if ( (int) $expiry > $now ) { return (int) $expiry - $now; }
		}
		if ( ! in_array( $c['mode'], array( 'observe', 'enforce' ), true ) ) { return 0; }

		// Un solo contador en MySQL para todas las sesiones y procesos PHP.
		$until = $now + self::WINDOW;
		$ok = $wpdb->query( $wpdb->prepare(
			"INSERT INTO {$table} (ip,kind,expires,hits,flagged) VALUES (%s,'count',%d,1,0)
			ON DUPLICATE KEY UPDATE hits=IF(expires<=%d,1,LEAST(hits+1,100000)),
			flagged=IF(expires<=%d,0,flagged), expires=IF(expires<=%d,%d,expires)",
			$ip, $until, $now, $now, $now, $until
		) );
		if ( false === $ok ) { return 0; } // Una falla del contador no puede cerrar la tienda.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT hits, expires FROM {$table} WHERE ip=%s AND kind='count'", $ip ), ARRAY_A );
		$limit = max( 3, min( 100, (int) $c['limit'] ) );
		if ( ! $row || (int) $row['hits'] <= $limit ) { return 0; }

		if ( ! $enforce ) {
			$claimed = $wpdb->query( $wpdb->prepare(
				"UPDATE {$table} SET flagged=1 WHERE ip=%s AND kind='count' AND expires=%d AND flagged=0",
				$ip, (int) $row['expires']
			) );
			if ( 1 === $claimed ) {
				self::log( 'checkout_limite_observado', $ip, 'El límite habría bloqueado el checkout; no se rechazó la solicitud.', array( 'intentos' => (int) $row['hits'], 'umbral' => $limit, 'canal' => $channel ) );
			}
			return 0;
		}

		// Una sola alta por incidente, aunque entren varias solicitudes en paralelo.
		$until = $now + self::BAN_TIME;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE ip=%s AND kind='auto' AND expires<=%d", $ip, $now ) );
		$created = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (ip,kind,expires) VALUES (%s,'auto',%d)", $ip, $until ) );
		if ( 1 === $created ) {
			self::log( 'checkout_bloqueo_automatico', $ip, 'Bloqueo automático de checkout por 10 minutos.', array( 'vencimiento_utc' => gmdate( 'c', $until ), 'intentos' => (int) $row['hits'], 'umbral' => $limit, 'canal' => $channel ) );
			return self::BAN_TIME;
		}
		$expiry = (int) $wpdb->get_var( $wpdb->prepare( "SELECT expires FROM {$table} WHERE ip=%s AND kind='auto'", $ip ) );
		return max( 0, $expiry - $now );
	}

	public static function cleanup() {
		global $wpdb;
		if ( ! self::config()['ready'] ) { return; }
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE expires<=%d", time() ) );
	}

	public static function menu() {
		add_submenu_page( 'auditoria-check', 'Protección de checkout', 'Protección de checkout', self::CAP, self::PAGE, array( __CLASS__, 'view' ) );
	}

	private static function post( $key ) {
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
	}

	public static function save() {
		global $wpdb;
		if ( ! current_user_can( self::CAP ) ) { wp_die( 'Sin permiso.', '', array( 'response' => 403 ) ); }
		check_admin_referer( self::PAGE );
		$action = self::post( 'operation' );
		$c = self::config();
		$error = false;
		$table = self::table();

		if ( 'settings' === $action ) {
			$mode = self::post( 'mode' );
			$verified = '1' === self::post( 'verified' );
			if ( ! in_array( $mode, array( 'off', 'observe', 'enforce' ), true ) || ( 'enforce' === $mode && ! $verified ) ) {
				$error = true;
			} else {
				$c['ready'] = $c['ready'] || self::install();
				$error = ! $c['ready'];
				if ( ! $error ) {
					$limit = max( 3, min( 100, (int) self::post( 'limit' ) ) );
					if ( $mode !== $c['mode'] || $limit !== (int) $c['limit'] || $verified !== (bool) $c['verified'] ) {
						$wpdb->query( "DELETE FROM {$table} WHERE kind IN ('count','auto')" );
					}
					update_option( self::OPTION, array( 'ready' => true, 'mode' => $mode, 'limit' => $limit, 'verified' => $verified ), false );
					self::log( 'checkout_ajustes', '', 'Cambió la configuración de protección del checkout.', array( 'modo' => $mode, 'umbral' => $limit, 'ip_verificada' => $verified ) );
				}
			}
		} elseif ( in_array( $action, array( 'block', 'unblock' ), true ) && $c['ready'] ) {
			$ip = self::public_ip( self::post( 'ip' ) );
			if ( '' === $ip || ( 'block' === $action && empty( $c['verified'] ) ) ) {
				$error = true;
			} elseif ( 'block' === $action ) {
				$expires = time() + 60 * max( 1, min( 1440, (int) self::post( 'minutes' ) ) );
				$error = false === $wpdb->query( $wpdb->prepare(
					"INSERT INTO {$table} (ip,kind,expires) VALUES (%s,'manual',%d) ON DUPLICATE KEY UPDATE expires=%d",
					$ip, $expires, $expires
				) );
				if ( ! $error ) { self::log( 'checkout_bloqueo_manual', $ip, 'Bloqueo manual de checkout.', array( 'vencimiento_utc' => gmdate( 'c', $expires ) ) ); }
			} else {
				$error = false === $wpdb->delete( $table, array( 'ip' => $ip ), array( '%s' ) );
				if ( ! $error ) { self::log( 'checkout_desbloqueo', $ip, 'Desbloqueo manual de checkout; contador reiniciado.' ); }
			}
		} else {
			$error = true;
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'resultado' => $error ? 'error' : 'ok' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function form( $action ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="auditoria_checkout_guard">';
		echo '<input type="hidden" name="operation" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( self::PAGE );
	}

	public static function view() {
		if ( ! current_user_can( self::CAP ) ) { return; }
		global $wpdb;
		$c = self::config();
		$table = self::table();
		$active = $c['ready'] ? $wpdb->get_results( $wpdb->prepare( "SELECT ip, kind, expires FROM {$table} WHERE kind IN ('manual','auto') AND expires>%d ORDER BY expires DESC LIMIT 50", time() ) ) : array();
		$log = Auditoria_DB::log_table();
		$recent = $wpdb->get_results( "SELECT fecha, accion, descripcion, datos FROM {$log} WHERE accion IN ('checkout_limite_observado','checkout_bloqueo_automatico','checkout_bloqueo_manual','checkout_desbloqueo') ORDER BY id DESC LIMIT 50" );
		$status = isset( $_GET['resultado'] ) && is_string( $_GET['resultado'] ) ? sanitize_key( wp_unslash( $_GET['resultado'] ) ) : '';
		echo '<div class="wrap"><h1>Protección de checkout</h1>';
		if ( 'ok' === $status ) { echo '<div class="notice notice-success"><p>Guardado.</p></div>'; }
		if ( 'error' === $status ) { echo '<div class="notice notice-error"><p>No se aplicó el cambio. Comprueba la IP, la verificación del proxy y la base de datos.</p></div>'; }
		echo '<p>Solo limita el envío del checkout clásico y del bloque de WooCommerce. No bloquea el sitio, el acceso al panel ni las notificaciones de pago. Confirma la IP real con la sonda de Seguridad antes de permitir rechazos.</p>';
		self::form( 'settings' );
		echo '<label>Modo automático <select name="mode">';
		foreach ( array( 'off' => 'Apagado', 'observe' => 'Observación (sin rechazos automáticos)', 'enforce' => 'Bloqueo automático' ) as $key => $title ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $key, $c['mode'], false ) . '>' . esc_html( $title ) . '</option>';
		}
		echo '</select></label> <label>Intentos por IP en 2 minutos <input type="number" name="limit" min="3" max="100" value="' . esc_attr( $c['limit'] ) . '" required></label>';
		echo '<p><label><input type="checkbox" name="verified" value="1" ' . checked( ! empty( $c['verified'] ), true, false ) . '> Verifiqué que el servidor identifica la IP real sin aceptar cabeceras falsificadas.</label></p>';
		submit_button( 'Guardar protección' );
		echo '</form><h2>Bloqueo manual temporal</h2>';
		if ( ! $c['ready'] || empty( $c['verified'] ) ) {
			echo '<p>Guarda la configuración con la IP real verificada para habilitar el bloqueo manual.</p>';
		} else {
			self::form( 'block' );
			echo '<label>IP pública <input name="ip" required maxlength="45"></label> <label>Minutos <input type="number" name="minutes" value="60" min="1" max="1440" required></label> ';
			submit_button( 'Bloquear checkout', 'secondary', 'submit', false );
			echo '</form>';
		}
		echo '<h2>Bloqueos vigentes</h2><table class="widefat striped"><thead><tr><th>IP</th><th>Tipo</th><th>Vence</th><th>Acción</th></tr></thead><tbody>';
		if ( empty( $active ) ) { echo '<tr><td colspan="4">No hay bloqueos vigentes.</td></tr>'; }
		foreach ( (array) $active as $b ) {
			echo '<tr><td>' . esc_html( $b->ip ) . '</td><td>' . ( 'manual' === $b->kind ? 'Manual' : 'Automático' ) . '</td><td>' . esc_html( wp_date( 'Y-m-d H:i:s T', (int) $b->expires ) ) . '</td><td>';
			self::form( 'unblock' );
			echo '<input type="hidden" name="ip" value="' . esc_attr( $b->ip ) . '">';
			submit_button( 'Desbloquear', 'secondary', 'submit', false );
			echo '</form></td></tr>';
		}
		echo '</tbody></table><h2>Historial reciente</h2><table class="widefat striped"><thead><tr><th>Fecha local</th><th>IP</th><th>Evento</th><th>Detalle</th></tr></thead><tbody>';
		if ( empty( $recent ) ) { echo '<tr><td colspan="4">Sin eventos registrados.</td></tr>'; }
		foreach ( (array) $recent as $e ) {
			$data = json_decode( (string) $e->datos, true );
			$detail = isset( $data['intentos'] ) ? sprintf( '%d intentos (límite: %d), %s. ', $data['intentos'], $data['umbral'] ?? 0, $data['canal'] ?? '' ) : '';
			if ( isset( $data['vencimiento_utc'] ) && ( $ts = strtotime( $data['vencimiento_utc'] ) ) ) { $detail .= 'Vence: ' . wp_date( 'Y-m-d H:i:s T', $ts ); }
			echo '<tr><td>' . esc_html( $e->fecha ) . '</td><td>' . esc_html( $data['ip_objetivo'] ?? '' ) . '</td><td>' . esc_html( $e->descripcion ) . '</td><td>' . esc_html( $detail ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}
}
