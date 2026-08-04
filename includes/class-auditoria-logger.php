<?php
/**
 * Logger de auditoría: engancha los eventos administrativos de WordPress
 * y los registra en la tabla de log.
 *
 * Categorías: sesiones, usuarios, plugins, temas, contenido, medios,
 * ajustes, nucleo, menus_widgets.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Logger {

	/**
	 * Tipos de contenido internos de WordPress que no se auditan
	 * (revisiones, plantillas del editor de bloques, menús, etc.).
	 */
	private static $ignored_post_types = array(
		'revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache',
		'auto-draft', 'wp_navigation', 'wp_template', 'wp_template_part',
		'wp_global_styles', 'wp_font_family', 'wp_font_face', 'user_request',
		// Los pedidos de WooCommerce los audita Auditoria_Woo con sus propios hooks.
		'shop_order', 'shop_order_refund', 'shop_order_placehold',
	);

	/**
	 * Ajustes de opciones que se vigilan en la categoría "ajustes".
	 */
	private static $watched_options = array(
		'blogname', 'blogdescription', 'siteurl', 'home', 'admin_email',
		'users_can_register', 'default_role', 'timezone_string', 'date_format',
		'posts_per_page', 'blog_public', 'permalink_structure',
		'default_comment_status', 'comment_moderation',
	);

	/**
	 * Registra todos los hooks.
	 */
	public static function init() {
		$eventos = self::active_events();

		// --- Sesiones ---
		if ( in_array( 'sesiones', $eventos, true ) ) {
			add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 2 );
			add_action( 'wp_logout', array( __CLASS__, 'on_logout' ), 10, 1 );
			add_action( 'wp_login_failed', array( __CLASS__, 'on_login_failed' ), 10, 1 );
		}

		// --- Usuarios ---
		if ( in_array( 'usuarios', $eventos, true ) ) {
			add_action( 'user_register', array( __CLASS__, 'on_user_register' ), 10, 1 );
			add_action( 'update_user_meta', array( __CLASS__, 'on_user_meta_update' ), 10, 4 );
			add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 2 );
			add_action( 'delete_user', array( __CLASS__, 'on_user_delete' ), 10, 2 );
			add_action( 'set_user_role', array( __CLASS__, 'on_user_role_change' ), 10, 3 );
			add_action( 'retrieve_password', array( __CLASS__, 'on_password_reset_request' ), 10, 1 );
			// Los cambios de meta que no pasan por el guardado de perfil
			// (importadores, WP-CLI, otros plugins) se vuelcan al final.
			add_action( 'shutdown', array( __CLASS__, 'flush_perfil_meta' ) );
		}

		// --- Plugins ---
		if ( in_array( 'plugins', $eventos, true ) ) {
			add_action( 'activated_plugin', array( __CLASS__, 'on_plugin_activated' ), 10, 1 );
			add_action( 'deactivated_plugin', array( __CLASS__, 'on_plugin_deactivated' ), 10, 1 );
			add_action( 'deleted_plugin', array( __CLASS__, 'on_plugin_deleted' ), 10, 2 );
		}

		// --- Temas ---
		if ( in_array( 'temas', $eventos, true ) ) {
			add_action( 'switch_theme', array( __CLASS__, 'on_theme_switch' ), 10, 3 );
		}

		// --- Plugins/temas/núcleo: instalaciones y actualizaciones ---
		if ( in_array( 'nucleo', $eventos, true ) || in_array( 'plugins', $eventos, true ) || in_array( 'temas', $eventos, true ) ) {
			add_action( 'upgrader_process_complete', array( __CLASS__, 'on_upgrader_complete' ), 10, 2 );
		}
		if ( in_array( 'nucleo', $eventos, true ) ) {
			add_action( '_core_updated_successfully', array( __CLASS__, 'on_core_updated' ), 10, 1 );
		}

		// --- Contenido (entradas y páginas) ---
		if ( in_array( 'contenido', $eventos, true ) ) {
			add_action( 'transition_post_status', array( __CLASS__, 'on_post_status_change' ), 10, 3 );
			add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );
			add_action( 'before_delete_post', array( __CLASS__, 'on_post_delete' ), 10, 2 );
			add_action( 'wp_trash_post', array( __CLASS__, 'on_post_trash' ), 10, 1 );
			add_action( 'untrash_post', array( __CLASS__, 'on_post_untrash' ), 10, 1 );
		}

		// --- Medios ---
		if ( in_array( 'medios', $eventos, true ) ) {
			add_action( 'add_attachment', array( __CLASS__, 'on_media_upload' ), 10, 1 );
			add_action( 'delete_attachment', array( __CLASS__, 'on_media_delete' ), 10, 2 );
		}

		// --- Ajustes ---
		if ( in_array( 'ajustes', $eventos, true ) ) {
			add_action( 'updated_option', array( __CLASS__, 'on_option_updated' ), 10, 3 );
		}

		// --- Menús y widgets ---
		if ( in_array( 'menus_widgets', $eventos, true ) ) {
			// Los menús se editan en varias operaciones sueltas (cada elemento
			// por separado); se marcan como "sucios" y el diff completo se hace
			// una sola vez al final de la petición contra la instantánea guardada.
			add_action( 'wp_create_nav_menu', array( __CLASS__, 'mark_menu_dirty' ), 10, 1 );
			add_action( 'wp_update_nav_menu', array( __CLASS__, 'mark_menu_dirty' ), 10, 1 );
			add_action( 'wp_update_nav_menu_item', array( __CLASS__, 'on_menu_item_updated' ), 10, 2 );
			add_action( 'before_delete_post', array( __CLASS__, 'on_menu_item_deleted' ), 9, 1 );
			add_action( 'wp_delete_nav_menu', array( __CLASS__, 'on_menu_deleted' ), 10, 1 );
			add_action( 'shutdown', array( __CLASS__, 'flush_menu_changes' ) );

			add_action( 'update_option_sidebars_widgets', array( __CLASS__, 'on_widgets_updated' ), 10, 2 );
			add_action( 'updated_option', array( __CLASS__, 'on_widget_instance_updated' ), 10, 3 );
		}
	}

	/**
	 * Categorías de eventos activas según los ajustes.
	 */
	private static function active_events() {
		$settings = get_option( 'auditoria_check_settings', array() );
		return isset( $settings['eventos_activos'] ) && is_array( $settings['eventos_activos'] )
			? $settings['eventos_activos']
			: array( 'usuarios', 'sesiones', 'plugins', 'temas', 'contenido', 'medios', 'ajustes', 'nucleo', 'menus_widgets' );
	}

	/**
	 * Registra una entrada en el log.
	 *
	 * @param string $categoria   Categoría del evento.
	 * @param string $accion      Identificador corto de la acción.
	 * @param string $descripcion Descripción legible.
	 * @param array  $datos       Datos adicionales (se guardan como JSON).
	 * @param int    $usuario_id  Forzar ID de usuario (opcional).
	 */
	public static function log( $categoria, $accion, $descripcion, $datos = array(), $usuario_id = null ) {
		$user  = null;
		$login = '';
		$rol   = '';

		if ( null !== $usuario_id ) {
			$user = get_userdata( $usuario_id );
		} elseif ( function_exists( 'wp_get_current_user' ) ) {
			$current = wp_get_current_user();
			if ( $current && $current->ID ) {
				$user = $current;
			}
		}

		if ( $user ) {
			$usuario_id = $user->ID;
			$login      = $user->user_login;
			$rol        = implode( ', ', (array) $user->roles );
		} else {
			$usuario_id = 0;
		}

		$ip     = self::get_ip();
		$evento = array(
			'fecha'         => current_time( 'mysql' ),
			'usuario_id'    => (int) $usuario_id,
			'usuario_login' => $login,
			'rol'           => $rol,
			'ip'            => $ip,
			'categoria'     => $categoria,
			'accion'        => $accion,
			'descripcion'   => $descripcion,
			'datos'         => $datos ? wp_json_encode( $datos ) : null,
		);

		Auditoria_DB::insert_log( $evento );

		// Copia a los destinos externos: la tabla la puede borrar quien
		// controle el sitio, el archivo y el webhook no.
		if ( class_exists( 'Auditoria_Sink' ) ) {
			try {
				Auditoria_Sink::registrar( $evento );
			} catch ( Throwable $e ) {
				// El destino externo es best-effort: si falla, no debe
				// impedir que se evalúen las alertas críticas.
				unset( $e );
			}
		}

		// Evaluar alertas de eventos críticos (la propia entrada de alerta
		// también pasa por aquí, pero ninguna regla la vuelve a disparar).
		if ( 'alerta_enviada' !== $accion && class_exists( 'Auditoria_Alerts' ) ) {
			Auditoria_Alerts::evaluate( $categoria, $accion, $descripcion, (array) $datos, array(
				'usuario' => $login,
				'ip'      => $ip,
			) );
		}
	}

	/**
	 * Rangos oficiales de IPs de Cloudflare (cloudflare.com/ips).
	 * Cambian muy rara vez; se usan para validar que CF-Connecting-IP
	 * venga de verdad de Cloudflare y no sea una cabecera falsificada.
	 */
	private static $cloudflare_ranges = array(
		// IPv4
		'173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
		'141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
		'197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
		'104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
		// IPv6
		'2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
		'2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
	);

	/**
	 * IP real del visitante.
	 *
	 * Por defecto se usa REMOTE_ADDR. Si el sitio está detrás de Cloudflare,
	 * REMOTE_ADDR es un servidor de Cloudflare y la IP real del visitante
	 * viene en la cabecera CF-Connecting-IP — que solo se acepta cuando la
	 * conexión proviene de un rango oficial de Cloudflare, para que nadie
	 * pueda falsificarla llegando directo al servidor.
	 *
	 * REMOTE_ADDR no es falsificable desde el cliente, pero sí puede venir ya
	 * reescrito por el propio servidor: mod_remoteip y mod_rpaf lo sustituyen
	 * por lo que diga X-Forwarded-For, y si no están limitados a los proxies
	 * propios, quien visita el sitio elige qué IP se registra. Eso no se puede
	 * arreglar desde PHP; Auditoria_Health::fiabilidad_ip() lo detecta y lo
	 * avisa en la pestaña Seguridad.
	 */
	public static function get_ip() {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$remote = self::normalizar_ip( $remote );
		if ( ! filter_var( $remote, FILTER_VALIDATE_IP ) ) {
			return '';
		}

		if ( isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
			$cf = self::normalizar_ip( sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) );
			if ( filter_var( $cf, FILTER_VALIDATE_IP ) && self::is_cloudflare_ip( $remote ) ) {
				return $cf;
			}
		}

		return $remote;
	}

	/**
	 * Convierte una IPv4 mapeada en IPv6 (::ffff:1.2.3.4) a IPv4 pura.
	 * Sin esto, los servidores dual-stack registran la IP del proxy porque
	 * la comparación CIDR falla por diferencia de longitud.
	 */
	private static function normalizar_ip( $ip ) {
		$ip = trim( (string) $ip );
		if ( 0 === stripos( $ip, '::ffff:' ) ) {
			$candidata = substr( $ip, 7 );
			if ( filter_var( $candidata, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				return $candidata;
			}
		}
		return $ip;
	}

	/**
	 * ¿La IP pertenece a un rango oficial de Cloudflare?
	 */
	private static function is_cloudflare_ip( $ip ) {
		foreach ( self::$cloudflare_ranges as $cidr ) {
			if ( self::ip_in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Comprueba si una IP (v4 o v6) cae dentro de un rango CIDR.
	 */
	private static function ip_in_cidr( $ip, $cidr ) {
		list( $subred, $bits ) = explode( '/', $cidr, 2 );

		$ip_bin     = inet_pton( $ip );
		$subred_bin = inet_pton( $subred );
		if ( false === $ip_bin || false === $subred_bin || strlen( $ip_bin ) !== strlen( $subred_bin ) ) {
			return false; // Familias distintas (v4 vs v6) o direcciones inválidas.
		}

		$bits   = (int) $bits;
		$bytes  = intdiv( $bits, 8 );
		$resto  = $bits % 8;

		if ( $bytes > 0 && substr( $ip_bin, 0, $bytes ) !== substr( $subred_bin, 0, $bytes ) ) {
			return false;
		}
		if ( $resto > 0 ) {
			$mascara = ( 0xFF << ( 8 - $resto ) ) & 0xFF;
			if ( ( ord( $ip_bin[ $bytes ] ) & $mascara ) !== ( ord( $subred_bin[ $bytes ] ) & $mascara ) ) {
				return false;
			}
		}

		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Sesiones                                                            */
	/* ------------------------------------------------------------------ */

	public static function on_login( $user_login, $user ) {
		self::log( 'sesiones', 'inicio_sesion', sprintf( 'El usuario "%s" inició sesión.', $user_login ), array(), $user->ID );
	}

	public static function on_logout( $user_id ) {
		$user = get_userdata( $user_id );
		self::log( 'sesiones', 'cierre_sesion', sprintf( 'El usuario "%s" cerró sesión.', $user ? $user->user_login : $user_id ), array(), $user_id );
	}

	public static function on_login_failed( $username ) {
		self::log( 'sesiones', 'intento_fallido', sprintf( 'Intento de inicio de sesión fallido para "%s".', sanitize_user( $username ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Usuarios                                                            */
	/* ------------------------------------------------------------------ */

	public static function on_user_register( $user_id ) {
		$user = get_userdata( $user_id );
		if ( $user ) {
			self::$usuarios_recien_creados[] = strtolower( $user->user_login );
			if ( $user->user_email ) {
				self::$usuarios_recien_creados[] = strtolower( $user->user_email );
			}
		}
		self::log( 'usuarios', 'usuario_creado', sprintf(
			'Se creó el usuario "%s" (rol: %s).',
			$user ? $user->user_login : '#' . $user_id,
			$user ? implode( ', ', (array) $user->roles ) : 'desconocido'
		), array( 'nuevo_usuario_id' => $user_id ) );
	}

	/**
	 * Campos de perfil que WordPress guarda como meta, con su etiqueta.
	 */
	private static $perfil_meta_watched = array(
		'first_name'  => 'Nombre',
		'last_name'   => 'Apellidos',
		'nickname'    => 'Alias',
		'description' => 'Información biográfica',
	);

	/**
	 * Logins de usuarios creados en la petición actual. Al dar de alta una
	 * cuenta, WordPress y WooCommerce envían un correo con enlace para
	 * establecer la contraseña, y eso dispara `retrieve_password`: registrarlo
	 * duplicaría el alta con una "solicitud de restablecimiento" que el
	 * usuario nunca hizo (una línea por cliente en una tienda con volumen).
	 */
	private static $usuarios_recien_creados = array();

	/**
	 * Buffer temporal de cambios de meta de perfil, por usuario. Los meta se
	 * actualizan ANTES de que dispare profile_update, así que aquí se captura
	 * el valor viejo y luego on_profile_update lo vuelca en una sola entrada.
	 */
	private static $perfil_meta_buffer = array();

	/**
	 * Captura el antes → después de los meta de perfil (nombre, apellidos, etc.).
	 * El hook update_user_meta dispara ANTES de escribir el valor nuevo.
	 */
	public static function on_user_meta_update( $meta_id, $user_id, $meta_key, $nuevo_valor ) {
		if ( ! isset( self::$perfil_meta_watched[ $meta_key ] ) ) {
			return;
		}

		$viejo_valor = get_user_meta( $user_id, $meta_key, true );
		if ( (string) $viejo_valor === (string) $nuevo_valor ) {
			return;
		}

		$etiqueta = self::$perfil_meta_watched[ $meta_key ];
		self::$perfil_meta_buffer[ $user_id ][ $etiqueta ] = array(
			'antes'   => self::valor_corto( $viejo_valor ),
			'despues' => self::valor_corto( $nuevo_valor ),
		);
	}

	/**
	 * Vuelca los cambios de meta de perfil que quedaron sin un profile_update
	 * asociado, para que no se pierdan ni se atribuyan a otra operación.
	 */
	public static function flush_perfil_meta() {
		foreach ( self::$perfil_meta_buffer as $user_id => $cambios ) {
			$user = get_userdata( $user_id );
			self::log( 'usuarios', 'perfil_actualizado', sprintf(
				'Se modificaron datos de perfil de "%s" fuera del formulario habitual. Campos: %s.',
				$user ? $user->user_login : '#' . $user_id,
				strtolower( implode( ', ', array_keys( $cambios ) ) )
			), array( 'cambios' => $cambios, 'usuario_afectado' => $user_id ) );
		}
		self::$perfil_meta_buffer = array();
	}

	public static function on_profile_update( $user_id, $old_user_data ) {
		$user    = get_userdata( $user_id );
		$cambios = array();

		if ( $old_user_data->user_email !== $user->user_email ) {
			$cambios['Email'] = array(
				'antes'   => $old_user_data->user_email,
				'despues' => $user->user_email,
			);
		}

		if ( $old_user_data->display_name !== $user->display_name ) {
			$cambios['Nombre visible'] = array(
				'antes'   => self::valor_corto( $old_user_data->display_name ),
				'despues' => self::valor_corto( $user->display_name ),
			);
		}

		if ( $old_user_data->user_url !== $user->user_url ) {
			$cambios['Sitio web'] = array(
				'antes'   => self::valor_corto( $old_user_data->user_url ),
				'despues' => self::valor_corto( $user->user_url ),
			);
		}

		// Nunca se guardan contraseñas (ni siquiera sus hashes), solo el hecho del cambio.
		if ( $old_user_data->user_pass !== $user->user_pass ) {
			$cambios['Contraseña'] = array(
				'antes'   => '••••••••',
				'despues' => '•••••••• (cambiada)',
			);
		}

		// Volcar los cambios de meta capturados en esta misma petición.
		if ( ! empty( self::$perfil_meta_buffer[ $user_id ] ) ) {
			$cambios = array_merge( $cambios, self::$perfil_meta_buffer[ $user_id ] );
			unset( self::$perfil_meta_buffer[ $user_id ] );
		}

		if ( empty( $cambios ) ) {
			// Guardado sin cambios relevantes (p. ej. solo opciones de pantalla): no ensuciar el log.
			return;
		}

		self::log( 'usuarios', 'perfil_actualizado', sprintf(
			'Se actualizó el perfil de "%s". Campos modificados: %s.',
			$user->user_login,
			strtolower( implode( ', ', array_keys( $cambios ) ) )
		), array(
			'cambios'          => $cambios,
			'usuario_afectado' => $user_id,
		) );
	}

	public static function on_user_delete( $user_id, $reassign ) {
		$user = get_userdata( $user_id );
		self::log( 'usuarios', 'usuario_eliminado', sprintf( 'Se eliminó el usuario "%s".', $user ? $user->user_login : $user_id ), array(
			'usuario_eliminado' => $user_id,
			'contenido_reasignado_a' => $reassign,
		) );
	}

	public static function on_user_role_change( $user_id, $role, $old_roles ) {
		$user      = get_userdata( $user_id );
		$old_roles = (array) $old_roles;

		// En la creación de un usuario el rol se asigna por primera vez; eso ya
		// queda registrado en "usuario_creado".
		if ( empty( $old_roles ) ) {
			return;
		}

		$wp_roles  = wp_roles();
		$etiqueta  = function ( $rol ) use ( $wp_roles ) {
			return isset( $wp_roles->role_names[ $rol ] ) ? translate_user_role( $wp_roles->role_names[ $rol ] ) : $rol;
		};
		$antes   = implode( ', ', array_map( $etiqueta, $old_roles ) );
		$despues = $etiqueta( $role );

		self::log( 'usuarios', 'cambio_rol', sprintf(
			'El rol de "%s" cambió de "%s" a "%s".',
			$user ? $user->user_login : $user_id,
			$antes,
			$despues
		), array(
			'cambios'          => array(
				'Rol' => array(
					'antes'   => $antes,
					'despues' => $despues,
				),
			),
			'usuario_afectado' => $user_id,
		) );
	}

	public static function on_password_reset_request( $user_login ) {
		// Si la cuenta se acaba de crear en esta misma petición, el enlace
		// forma parte del correo de bienvenida, no de una solicitud real.
		if ( in_array( strtolower( (string) $user_login ), self::$usuarios_recien_creados, true ) ) {
			return;
		}

		self::log( 'usuarios', 'solicitud_reset_password', sprintf( 'Se solicitó restablecer la contraseña de "%s".', sanitize_user( $user_login ) ) );
	}

	/* ------------------------------------------------------------------ */
	/* Plugins                                                             */
	/* ------------------------------------------------------------------ */

	private static function plugin_name( $plugin_file ) {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$path = WP_PLUGIN_DIR . '/' . $plugin_file;
		if ( file_exists( $path ) ) {
			$data = get_plugin_data( $path, false, false );
			if ( ! empty( $data['Name'] ) ) {
				return $data['Name'];
			}
		}
		return $plugin_file;
	}

	public static function on_plugin_activated( $plugin ) {
		self::log( 'plugins', 'plugin_activado', sprintf( 'Se activó el plugin "%s".', self::plugin_name( $plugin ) ), array( 'archivo' => $plugin ) );
	}

	public static function on_plugin_deactivated( $plugin ) {
		self::log( 'plugins', 'plugin_desactivado', sprintf( 'Se desactivó el plugin "%s".', self::plugin_name( $plugin ) ), array( 'archivo' => $plugin ) );
	}

	public static function on_plugin_deleted( $plugin_file, $deleted ) {
		if ( $deleted ) {
			self::log( 'plugins', 'plugin_eliminado', sprintf( 'Se eliminó el plugin "%s".', $plugin_file ), array( 'archivo' => $plugin_file ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Temas                                                               */
	/* ------------------------------------------------------------------ */

	public static function on_theme_switch( $new_name, $new_theme, $old_theme ) {
		self::log( 'temas', 'cambio_tema', sprintf(
			'Se cambió el tema de "%s" a "%s".',
			$old_theme instanceof WP_Theme ? $old_theme->get( 'Name' ) : '',
			$new_name
		) );
	}

	/* ------------------------------------------------------------------ */
	/* Instalaciones y actualizaciones (plugins, temas, núcleo)            */
	/* ------------------------------------------------------------------ */

	public static function on_upgrader_complete( $upgrader, $hook_extra ) {
		if ( empty( $hook_extra['type'] ) || empty( $hook_extra['action'] ) ) {
			return;
		}

		$accion_es = ( 'install' === $hook_extra['action'] ) ? 'instalado' : 'actualizado';

		switch ( $hook_extra['type'] ) {
			case 'plugin':
				$items = array();
				if ( ! empty( $hook_extra['plugins'] ) && is_array( $hook_extra['plugins'] ) ) {
					$items = array_map( array( __CLASS__, 'plugin_name' ), $hook_extra['plugins'] );
				} elseif ( ! empty( $hook_extra['plugin'] ) ) {
					$items = array( self::plugin_name( $hook_extra['plugin'] ) );
				}
				if ( $items ) {
					self::log( 'plugins', "plugin_{$accion_es}", sprintf( 'Plugin %s: %s.', $accion_es, implode( ', ', $items ) ) );
				}
				break;

			case 'theme':
				$items = array();
				if ( ! empty( $hook_extra['themes'] ) && is_array( $hook_extra['themes'] ) ) {
					$items = $hook_extra['themes'];
				} elseif ( ! empty( $hook_extra['theme'] ) ) {
					$items = array( $hook_extra['theme'] );
				}
				if ( $items ) {
					self::log( 'temas', "tema_{$accion_es}", sprintf( 'Tema %s: %s.', $accion_es, implode( ', ', $items ) ) );
				}
				break;

			case 'core':
				self::log( 'nucleo', 'nucleo_actualizado', 'Se actualizó el núcleo de WordPress.' );
				break;

			case 'translation':
				self::log( 'nucleo', 'traducciones_actualizadas', 'Se actualizaron las traducciones.' );
				break;
		}
	}

	public static function on_core_updated( $wp_version ) {
		self::log( 'nucleo', 'nucleo_actualizado', sprintf( 'WordPress se actualizó a la versión %s.', $wp_version ) );
	}

	/* ------------------------------------------------------------------ */
	/* Contenido                                                           */
	/* ------------------------------------------------------------------ */

	public static function on_post_status_change( $new_status, $old_status, $post ) {
		// Ignorar autoguardados, revisiones y tipos internos.
		if ( wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		if ( in_array( $post->post_type, self::$ignored_post_types, true ) ) {
			return;
		}
		if ( 'auto-draft' === $new_status || $new_status === $old_status ) {
			// Las ediciones sin cambio de estado las registra on_post_updated con su detalle.
			return;
		}

		$titulo = $post->post_title ? $post->post_title : '(sin título)';
		$tipo   = self::post_type_label( $post );

		if ( 'publish' === $new_status && 'publish' !== $old_status ) {
			self::log( 'contenido', 'contenido_publicado', sprintf( 'Se publicó %s: "%s".', $tipo, $titulo ), array( 'post_id' => $post->ID, 'tipo' => $post->post_type ) );
		} elseif ( in_array( $old_status, array( 'new', 'auto-draft' ), true ) ) {
			self::log( 'contenido', 'contenido_creado', sprintf(
				'Se creó %s: "%s" (estado: %s).', $tipo, $titulo, self::estado_label( $new_status )
			), array( 'post_id' => $post->ID, 'tipo' => $post->post_type ) );
		}
		// Otros cambios de estado quedan registrados por on_post_updated
		// como campo "Estado" con su antes → después.
	}

	/**
	 * Edición de contenido: compara la versión anterior con la nueva y
	 * registra el antes → después de cada campo modificado.
	 */
	public static function on_post_updated( $post_id, $post_after, $post_before ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( in_array( $post_after->post_type, self::$ignored_post_types, true ) ) {
			return;
		}
		// La creación, la papelera y la restauración tienen sus propios eventos.
		if ( in_array( $post_before->post_status, array( 'auto-draft', 'new', 'trash' ), true ) ) {
			return;
		}
		if ( 'trash' === $post_after->post_status ) {
			return;
		}

		$cambios = array();

		if ( $post_before->post_title !== $post_after->post_title ) {
			$cambios['Título'] = array(
				'antes'   => self::valor_corto( $post_before->post_title ),
				'despues' => self::valor_corto( $post_after->post_title ),
			);
		}

		if ( $post_before->post_content !== $post_after->post_content ) {
			$antes   = mb_strlen( $post_before->post_content );
			$despues = mb_strlen( $post_after->post_content );
			$delta   = $despues - $antes;
			$signo   = ( $delta >= 0 ) ? '+' : '−';
			$cambios['Contenido'] = array(
				'antes'   => sprintf( '%s caracteres', number_format_i18n( $antes ) ),
				'despues' => sprintf( '%s caracteres (%s%s)', number_format_i18n( $despues ), $signo, number_format_i18n( abs( $delta ) ) ),
			);
		}

		if ( $post_before->post_excerpt !== $post_after->post_excerpt ) {
			$cambios['Extracto'] = array(
				'antes'   => self::valor_corto( $post_before->post_excerpt ),
				'despues' => self::valor_corto( $post_after->post_excerpt ),
			);
		}

		if ( $post_before->post_name !== $post_after->post_name ) {
			$cambios['URL (slug)'] = array(
				'antes'   => self::valor_corto( $post_before->post_name ),
				'despues' => self::valor_corto( $post_after->post_name ),
			);
		}

		if ( (int) $post_before->post_author !== (int) $post_after->post_author ) {
			$a = get_userdata( $post_before->post_author );
			$d = get_userdata( $post_after->post_author );
			$cambios['Autor'] = array(
				'antes'   => $a ? $a->display_name : '#' . $post_before->post_author,
				'despues' => $d ? $d->display_name : '#' . $post_after->post_author,
			);
		}

		if ( $post_before->post_status !== $post_after->post_status ) {
			// La primera publicación ya queda registrada como "contenido_publicado".
			$es_publicacion = ( 'publish' === $post_after->post_status && 'publish' !== $post_before->post_status );
			if ( ! $es_publicacion ) {
				$cambios['Estado'] = array(
					'antes'   => self::estado_label( $post_before->post_status ),
					'despues' => self::estado_label( $post_after->post_status ),
				);
			}
		}

		if ( $post_before->post_date !== $post_after->post_date ) {
			$cambios['Fecha de publicación'] = array(
				'antes'   => mysql2date( 'd/m/Y H:i', $post_before->post_date ),
				'despues' => mysql2date( 'd/m/Y H:i', $post_after->post_date ),
			);
		}

		if ( empty( $cambios ) ) {
			return;
		}

		$titulo = $post_after->post_title ? $post_after->post_title : '(sin título)';
		self::log( 'contenido', 'contenido_editado', sprintf(
			'Se editó %s "%s". Campos modificados: %s.',
			self::post_type_label( $post_after ),
			$titulo,
			strtolower( implode( ', ', array_keys( $cambios ) ) )
		), array(
			'cambios' => $cambios,
			'post_id' => $post_id,
			'tipo'    => $post_after->post_type,
		) );
	}

	private static function post_type_label( $post ) {
		$obj = get_post_type_object( $post->post_type );
		return $obj ? strtolower( $obj->labels->singular_name ) : $post->post_type;
	}

	/**
	 * Etiqueta legible de un estado de contenido.
	 */
	private static function estado_label( $status ) {
		$obj = get_post_status_object( $status );
		return ( $obj && $obj->label ) ? $obj->label : $status;
	}

	/**
	 * Recorta un valor para guardarlo en el detalle antes → después.
	 */
	private static function valor_corto( $valor, $max = 120 ) {
		$valor = trim( (string) $valor );
		if ( '' === $valor ) {
			return '(vacío)';
		}
		return ( mb_strlen( $valor ) > $max ) ? mb_substr( $valor, 0, $max ) . '…' : $valor;
	}

	public static function on_post_trash( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || in_array( $post->post_type, self::$ignored_post_types, true ) ) {
			return;
		}
		self::log( 'contenido', 'contenido_papelera', sprintf( 'Se envió a la papelera %s: "%s".', self::post_type_label( $post ), $post->post_title ), array( 'post_id' => $post_id ) );
	}

	public static function on_post_untrash( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		self::log( 'contenido', 'contenido_restaurado', sprintf( 'Se restauró de la papelera %s: "%s".', self::post_type_label( $post ), $post->post_title ), array( 'post_id' => $post_id ) );
	}

	public static function on_post_delete( $post_id, $post = null ) {
		$post = $post ? $post : get_post( $post_id );
		if ( ! $post || in_array( $post->post_type, self::$ignored_post_types, true ) ) {
			return;
		}
		self::log( 'contenido', 'contenido_eliminado', sprintf( 'Se eliminó permanentemente %s: "%s".', self::post_type_label( $post ), $post->post_title ), array( 'post_id' => $post_id ) );
	}

	/* ------------------------------------------------------------------ */
	/* Medios                                                              */
	/* ------------------------------------------------------------------ */

	public static function on_media_upload( $post_id ) {
		$file = get_attached_file( $post_id );
		self::log( 'medios', 'medio_subido', sprintf( 'Se subió el archivo "%s".', $file ? wp_basename( $file ) : $post_id ), array( 'attachment_id' => $post_id ) );
	}

	public static function on_media_delete( $post_id, $post = null ) {
		$post = $post ? $post : get_post( $post_id );
		self::log( 'medios', 'medio_eliminado', sprintf( 'Se eliminó el archivo de medios "%s".', $post ? $post->post_title : $post_id ), array( 'attachment_id' => $post_id ) );
	}

	/* ------------------------------------------------------------------ */
	/* Ajustes                                                             */
	/* ------------------------------------------------------------------ */

	public static function on_option_updated( $option, $old_value, $value ) {
		if ( ! in_array( $option, self::$watched_options, true ) ) {
			return;
		}

		$old = is_scalar( $old_value ) ? (string) $old_value : wp_json_encode( $old_value );
		$new = is_scalar( $value ) ? (string) $value : wp_json_encode( $value );

		self::log( 'ajustes', 'ajuste_modificado', sprintf(
			'Se modificó el ajuste "%s": "%s" → "%s".',
			$option,
			mb_substr( $old, 0, 100 ),
			mb_substr( $new, 0, 100 )
		), array( 'opcion' => $option ) );
	}

	/* ------------------------------------------------------------------ */
	/* Menús y widgets                                                     */
	/* ------------------------------------------------------------------ */

	const MENU_SNAPSHOTS_OPTION = 'auditoria_check_menu_snapshots';

	/**
	 * Menús tocados durante la petición actual, pendientes de diff.
	 */
	private static $menus_dirty = array();

	public static function mark_menu_dirty( $menu_id ) {
		if ( $menu_id > 0 ) {
			self::$menus_dirty[ (int) $menu_id ] = true;
		}
	}

	public static function on_menu_item_updated( $menu_id, $menu_item_db_id ) {
		self::mark_menu_dirty( $menu_id );
	}

	/**
	 * Al eliminar un elemento de menú, marcar sus menús como sucios
	 * (la eliminación de un elemento no dispara wp_update_nav_menu_item).
	 */
	public static function on_menu_item_deleted( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'nav_menu_item' !== $post->post_type ) {
			return;
		}
		$terms = wp_get_object_terms( $post_id, 'nav_menu', array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $term_id ) {
				self::mark_menu_dirty( $term_id );
			}
		}
	}

	/**
	 * Instantánea actual de un menú: nombre y títulos de sus elementos en orden.
	 */
	private static function menu_snapshot( $menu_id ) {
		$menu = wp_get_nav_menu_object( $menu_id );
		if ( ! $menu ) {
			return null;
		}

		$items   = wp_get_nav_menu_items( $menu->term_id, array( 'update_post_term_cache' => false ) );
		$titulos = array();
		if ( is_array( $items ) ) {
			foreach ( $items as $item ) {
				$titulos[] = $item->title ? $item->title : '(sin título)';
			}
		}

		return array(
			'nombre' => $menu->name,
			'items'  => $titulos,
		);
	}

	/**
	 * Lista legible de elementos de menú o widgets.
	 */
	private static function lista_legible( $items ) {
		if ( empty( $items ) ) {
			return '(sin elementos)';
		}
		return self::valor_corto( implode( ' · ', $items ), 300 );
	}

	/**
	 * Al final de la petición: comparar cada menú tocado contra su
	 * instantánea guardada, registrar el diff y actualizar la instantánea.
	 */
	public static function flush_menu_changes() {
		if ( empty( self::$menus_dirty ) ) {
			return;
		}

		$snapshots = get_option( self::MENU_SNAPSHOTS_OPTION, array() );
		$cambiado  = false;

		foreach ( array_keys( self::$menus_dirty ) as $menu_id ) {
			$actual = self::menu_snapshot( $menu_id );
			if ( null === $actual ) {
				continue; // Eliminado: lo registró on_menu_deleted.
			}

			$previo = isset( $snapshots[ $menu_id ] ) ? $snapshots[ $menu_id ] : null;

			if ( null === $previo ) {
				self::log( 'menus_widgets', 'menu_creado', sprintf( 'Se creó el menú "%s".', $actual['nombre'] ), array(
					'cambios' => array(
						'Elementos' => array(
							'antes'   => '(menú nuevo)',
							'despues' => self::lista_legible( $actual['items'] ),
						),
					),
					'menu_id' => $menu_id,
				) );
			} else {
				$cambios = array();

				if ( $previo['nombre'] !== $actual['nombre'] ) {
					$cambios['Nombre'] = array(
						'antes'   => $previo['nombre'],
						'despues' => $actual['nombre'],
					);
				}

				if ( $previo['items'] !== $actual['items'] ) {
					$cambios['Elementos'] = array(
						'antes'   => self::lista_legible( $previo['items'] ),
						'despues' => self::lista_legible( $actual['items'] ),
					);

					$anadidos = array_diff( $actual['items'], $previo['items'] );
					if ( $anadidos ) {
						$cambios['Elementos añadidos'] = array(
							'antes'   => '—',
							'despues' => self::lista_legible( array_values( $anadidos ) ),
						);
					}
					$quitados = array_diff( $previo['items'], $actual['items'] );
					if ( $quitados ) {
						$cambios['Elementos eliminados'] = array(
							'antes'   => self::lista_legible( array_values( $quitados ) ),
							'despues' => '—',
						);
					}
				}

				if ( $cambios ) {
					self::log( 'menus_widgets', 'menu_actualizado', sprintf(
						'Se actualizó el menú "%s". Campos modificados: %s.',
						$actual['nombre'],
						strtolower( implode( ', ', array_keys( $cambios ) ) )
					), array(
						'cambios' => $cambios,
						'menu_id' => $menu_id,
					) );
				}
			}

			$snapshots[ $menu_id ] = $actual;
			$cambiado = true;
		}

		self::$menus_dirty = array();
		if ( $cambiado ) {
			update_option( self::MENU_SNAPSHOTS_OPTION, $snapshots, false );
		}
	}

	/**
	 * Eliminación de un menú completo: el "antes" sale de la instantánea.
	 */
	public static function on_menu_deleted( $term_id ) {
		$snapshots = get_option( self::MENU_SNAPSHOTS_OPTION, array() );
		$previo    = isset( $snapshots[ $term_id ] ) ? $snapshots[ $term_id ] : null;
		$nombre    = $previo ? $previo['nombre'] : '#' . $term_id;

		self::log( 'menus_widgets', 'menu_eliminado', sprintf( 'Se eliminó el menú "%s".', $nombre ), array(
			'cambios' => array(
				'Menú' => array(
					'antes'   => $previo ? $nombre . ': ' . self::lista_legible( $previo['items'] ) : $nombre,
					'despues' => '(eliminado)',
				),
			),
			'menu_id' => $term_id,
		) );

		unset( $snapshots[ $term_id ], self::$menus_dirty[ $term_id ] );
		update_option( self::MENU_SNAPSHOTS_OPTION, $snapshots, false );
	}

	/**
	 * Cambio en la distribución de widgets: qué widgets hay en cada área,
	 * antes y después. WordPress entrega ambos valores en el hook.
	 */
	public static function on_widgets_updated( $old_value, $value ) {
		$old = is_array( $old_value ) ? $old_value : array();
		$new = is_array( $value ) ? $value : array();
		unset( $old['array_version'], $new['array_version'] );

		$areas   = array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) );
		$cambios = array();

		foreach ( $areas as $area ) {
			$antes   = isset( $old[ $area ] ) ? (array) $old[ $area ] : array();
			$despues = isset( $new[ $area ] ) ? (array) $new[ $area ] : array();
			if ( $antes === $despues ) {
				continue;
			}
			$cambios[ self::sidebar_label( $area ) ] = array(
				'antes'   => self::lista_legible( array_map( array( __CLASS__, 'widget_label' ), $antes ) ),
				'despues' => self::lista_legible( array_map( array( __CLASS__, 'widget_label' ), $despues ) ),
			);
		}

		if ( empty( $cambios ) ) {
			return;
		}

		self::log( 'menus_widgets', 'widgets_actualizados', sprintf(
			'Se modificó la distribución de widgets. Áreas afectadas: %s.',
			implode( ', ', array_keys( $cambios ) )
		), array( 'cambios' => $cambios ) );
	}

	private static function sidebar_label( $sidebar_id ) {
		if ( 'wp_inactive_widgets' === $sidebar_id ) {
			return 'Widgets inactivos';
		}
		global $wp_registered_sidebars;
		return isset( $wp_registered_sidebars[ $sidebar_id ]['name'] ) ? $wp_registered_sidebars[ $sidebar_id ]['name'] : $sidebar_id;
	}

	private static function widget_label( $widget_id ) {
		global $wp_registered_widgets;
		return isset( $wp_registered_widgets[ $widget_id ]['name'] ) ? $wp_registered_widgets[ $widget_id ]['name'] : $widget_id;
	}

	/**
	 * Edición del contenido de un widget (las instancias se guardan en
	 * opciones widget_{tipo}): antes → después por instancia modificada.
	 */
	public static function on_widget_instance_updated( $option, $old_value, $value ) {
		if ( 0 !== strpos( $option, 'widget_' ) ) {
			return;
		}

		$tipo    = substr( $option, 7 );
		$old     = is_array( $old_value ) ? $old_value : array();
		$new     = is_array( $value ) ? $value : array();
		$indices = array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) );
		$cambios = array();

		foreach ( $indices as $idx ) {
			if ( '_multiwidget' === $idx ) {
				continue;
			}
			$antes   = isset( $old[ $idx ] ) ? $old[ $idx ] : null;
			$despues = isset( $new[ $idx ] ) ? $new[ $idx ] : null;
			if ( $antes === $despues ) {
				continue;
			}

			$etiqueta = sprintf( 'Widget %s #%s', $tipo, $idx );
			$cambios[ $etiqueta ] = array(
				'antes'   => ( null === $antes ) ? '(no existía)' : self::widget_resumen( $antes ),
				'despues' => ( null === $despues ) ? '(eliminado)' : self::widget_resumen( $despues ),
			);
		}

		if ( empty( $cambios ) ) {
			return;
		}

		self::log( 'menus_widgets', 'widget_editado', sprintf(
			'Se editó el contenido de widgets de tipo "%s" (%d instancia(s)).',
			$tipo,
			count( $cambios )
		), array( 'cambios' => $cambios ) );
	}

	/**
	 * Resumen legible de la configuración de una instancia de widget.
	 */
	private static function widget_resumen( $instancia ) {
		if ( ! is_array( $instancia ) ) {
			return self::valor_corto( (string) $instancia, 160 );
		}

		$partes = array();
		if ( ! empty( $instancia['title'] ) ) {
			$partes[] = 'título: ' . $instancia['title'];
		}
		foreach ( array( 'content', 'text' ) as $clave ) {
			if ( ! empty( $instancia[ $clave ] ) && is_string( $instancia[ $clave ] ) ) {
				$partes[] = trim( wp_strip_all_tags( $instancia[ $clave ] ) );
				break;
			}
		}
		// Sin título ni texto reconocibles no se vuelca el contenido: la
		// instancia de un widget de terceros puede llevar su propia API key.
		if ( empty( $partes ) ) {
			$partes[] = sprintf( '%d ajuste(s) modificado(s)', count( $instancia ) );
		}

		return self::valor_corto( implode( ' — ', $partes ), 160 );
	}
}
