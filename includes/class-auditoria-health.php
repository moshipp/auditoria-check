<?php
/**
 * Recolector del estado general del sitio: versiones, actualizaciones
 * pendientes, plugins, temas, usuarios y chequeos básicos de seguridad.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Health {

	/**
	 * Instantánea completa del estado del sitio (usada en los reportes).
	 */
	public static function snapshot() {
		return array(
			'general'     => self::general_info(),
			'nucleo'      => self::core_status(),
			'plugins'     => self::plugins_status(),
			'temas'       => self::themes_status(),
			'usuarios'    => self::users_status(),
			'seguridad'   => array_merge( self::security_checks(), self::hardening_checks() ),
			'rendimiento' => self::performance_status(),
			'integridad'  => self::integrity_status(),
			'vulnerabilidades' => Auditoria_Vulns::scan(),
			'woocommerce' => self::woocommerce_status(),
			'servidor'    => self::server_info(),
		);
	}

	/**
	 * Información general del sitio.
	 */
	public static function general_info() {
		global $wpdb;

		return array(
			'sitio'        => get_bloginfo( 'name' ),
			'url'          => home_url(),
			'wp_version'   => get_bloginfo( 'version' ),
			'idioma'       => get_locale(),
			'multisitio'   => is_multisite() ? 'Sí' : 'No',
			'zona_horaria' => wp_timezone_string(),
			'php_version'  => PHP_VERSION,
			'db_version'   => $wpdb->db_version(),
		);
	}

	/**
	 * Estado del núcleo de WordPress (¿hay actualización disponible?).
	 */
	public static function core_status() {
		if ( ! function_exists( 'get_core_updates' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}

		wp_version_check();
		$updates    = get_core_updates();
		$actual     = get_bloginfo( 'version' );
		$disponible = '';

		if ( is_array( $updates ) && ! empty( $updates ) && 'upgrade' === $updates[0]->response ) {
			$disponible = $updates[0]->current;
		}

		return array(
			'version_actual'         => $actual,
			'actualizacion_pendiente' => $disponible ? 'Sí' : 'No',
			'version_disponible'     => $disponible ? $disponible : $actual,
		);
	}

	/**
	 * Estado de plugins: instalados, activos, desactualizados.
	 */
	public static function plugins_status() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		wp_update_plugins();
		$all      = get_plugins();
		$activos  = (array) get_option( 'active_plugins', array() );
		$updates  = get_site_transient( 'update_plugins' );
		$pendientes = ( $updates && ! empty( $updates->response ) ) ? $updates->response : array();

		$desactualizados = array();
		foreach ( $pendientes as $file => $info ) {
			$nombre = isset( $all[ $file ]['Name'] ) ? $all[ $file ]['Name'] : $file;
			$desactualizados[] = array(
				'nombre'            => $nombre,
				'version_actual'    => isset( $all[ $file ]['Version'] ) ? $all[ $file ]['Version'] : '',
				'version_disponible' => isset( $info->new_version ) ? $info->new_version : '',
				'activo'            => in_array( $file, $activos, true ) ? 'Sí' : 'No',
			);
		}

		$lista = array();
		foreach ( $all as $file => $data ) {
			$lista[] = array(
				'nombre'  => $data['Name'],
				'version' => $data['Version'],
				'activo'  => in_array( $file, $activos, true ) ? 'Sí' : 'No',
			);
		}

		return array(
			'total'            => count( $all ),
			'activos'          => count( $activos ),
			'inactivos'        => count( $all ) - count( $activos ),
			'desactualizados'  => count( $desactualizados ),
			'lista'            => $lista,
			'lista_desactualizados' => $desactualizados,
		);
	}

	/**
	 * Estado de temas: instalados y desactualizados.
	 */
	public static function themes_status() {
		wp_update_themes();
		$themes  = wp_get_themes();
		$updates = get_site_transient( 'update_themes' );
		$pendientes = ( $updates && ! empty( $updates->response ) ) ? $updates->response : array();

		$desactualizados = array();
		foreach ( $pendientes as $slug => $info ) {
			$theme = isset( $themes[ $slug ] ) ? $themes[ $slug ] : null;
			$desactualizados[] = array(
				'nombre'             => $theme ? $theme->get( 'Name' ) : $slug,
				'version_actual'     => $theme ? $theme->get( 'Version' ) : '',
				'version_disponible' => isset( $info['new_version'] ) ? $info['new_version'] : '',
			);
		}

		$activo = wp_get_theme();

		return array(
			'total'                 => count( $themes ),
			'tema_activo'           => $activo->get( 'Name' ) . ' ' . $activo->get( 'Version' ),
			'desactualizados'       => count( $desactualizados ),
			'lista_desactualizados' => $desactualizados,
		);
	}

	/**
	 * Resumen de usuarios por rol.
	 */
	public static function users_status() {
		$counts = count_users();
		$roles  = array();

		if ( ! empty( $counts['avail_roles'] ) ) {
			$wp_roles = wp_roles();
			foreach ( $counts['avail_roles'] as $rol => $total ) {
				if ( 'none' === $rol || ! $total ) {
					continue;
				}
				$nombre = isset( $wp_roles->role_names[ $rol ] ) ? translate_user_role( $wp_roles->role_names[ $rol ] ) : $rol;
				$roles[ $nombre ] = $total;
			}
		}

		return array(
			'total'    => $counts['total_users'],
			'por_rol'  => $roles,
		);
	}

	/**
	 * Chequeos básicos de seguridad. Cada chequeo: etiqueta, estado (ok|aviso), detalle.
	 */
	public static function security_checks() {
		$checks = array();

		$checks[] = array(
			'chequeo' => 'SSL (HTTPS)',
			'estado'  => is_ssl() || 0 === strpos( home_url(), 'https://' ) ? 'ok' : 'aviso',
			'detalle' => 0 === strpos( home_url(), 'https://' ) ? 'El sitio usa HTTPS.' : 'El sitio NO usa HTTPS.',
		);

		$debug = defined( 'WP_DEBUG' ) && WP_DEBUG;
		$checks[] = array(
			'chequeo' => 'Modo depuración (WP_DEBUG)',
			'estado'  => $debug ? 'aviso' : 'ok',
			'detalle' => $debug ? 'WP_DEBUG está ACTIVADO; desactívalo en producción.' : 'WP_DEBUG está desactivado.',
		);

		$editor = defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT;
		$checks[] = array(
			'chequeo' => 'Editor de archivos en el panel',
			'estado'  => $editor ? 'ok' : 'aviso',
			'detalle' => $editor ? 'El editor de archivos está deshabilitado.' : 'El editor de archivos está habilitado; considera definir DISALLOW_FILE_EDIT.',
		);

		$admin_user = get_user_by( 'login', 'admin' );
		$checks[] = array(
			'chequeo' => 'Usuario "admin"',
			'estado'  => $admin_user ? 'aviso' : 'ok',
			'detalle' => $admin_user ? 'Existe un usuario con login "admin"; es objetivo común de ataques.' : 'No existe usuario con login "admin".',
		);

		$registro = (bool) get_option( 'users_can_register' );
		$checks[] = array(
			'chequeo' => 'Registro abierto de usuarios',
			'estado'  => $registro ? 'aviso' : 'ok',
			'detalle' => $registro ? 'El registro de usuarios está ABIERTO (revisa el rol por defecto).' : 'El registro de usuarios está cerrado.',
		);

		$indexacion = (bool) get_option( 'blog_public' );
		$checks[] = array(
			'chequeo' => 'Visibilidad en buscadores',
			'estado'  => $indexacion ? 'ok' : 'aviso',
			'detalle' => $indexacion ? 'El sitio permite indexación en buscadores.' : 'El sitio está bloqueando a los buscadores (¿intencional?).',
		);

		$auto_updates = defined( 'WP_AUTO_UPDATE_CORE' ) ? WP_AUTO_UPDATE_CORE : 'minor';
		$checks[] = array(
			'chequeo' => 'Actualizaciones automáticas del núcleo',
			'estado'  => ( false === $auto_updates ) ? 'aviso' : 'ok',
			'detalle' => ( false === $auto_updates ) ? 'Las actualizaciones automáticas del núcleo están deshabilitadas.' : 'Actualizaciones automáticas del núcleo: ' . ( true === $auto_updates ? 'todas' : (string) $auto_updates ) . '.',
		);

		return $checks;
	}

	/**
	 * Petición del servidor a sí mismo, con fallback vía 127.0.0.1 + cabecera
	 * Host para entornos donde la URL pública no se alcanza (Docker, proxies).
	 */
	public static function self_request( $url, $args = array() ) {
		$args = wp_parse_args( $args, array(
			'timeout'             => 10,
			'sslverify'           => false,
			'redirection'         => 0,
			// Los chequeos solo inspeccionan el principio del cuerpo: sin
			// este tope, un debug.log de cientos de MB agota la memoria
			// justo en el escenario que se pretende diagnosticar.
			'limit_response_size' => 262144,
		) );

		$resp = wp_remote_get( $url, $args );

		if ( is_wp_error( $resp ) ) {
			$partes = wp_parse_url( $url );
			$host   = $partes['host'] . ( isset( $partes['port'] ) ? ':' . $partes['port'] : '' );
			$ruta   = ( isset( $partes['path'] ) ? $partes['path'] : '/' ) . ( isset( $partes['query'] ) ? '?' . $partes['query'] : '' );

			$args['headers'] = array_merge(
				isset( $args['headers'] ) ? (array) $args['headers'] : array(),
				array( 'Host' => $host )
			);
			$resp = wp_remote_get( 'http://127.0.0.1' . $ruta, $args );
		}

		return $resp;
	}

	/**
	 * Nombre del parámetro con el que se pide la sonda de IP.
	 */
	const PARAM_SONDA_IP = 'ac-ip-probe';

	/**
	 * Responde a la sonda de fiabilidad de IP y termina.
	 *
	 * Solo contesta mientras existe el token en el transient, que se crea
	 * justo antes de lanzar la sonda y se borra al terminar: fuera de esa
	 * ventana de un minuto la URL no existe. Devuelve únicamente la IP que ve
	 * el servidor, que es un dato que quien hace la petición ya conoce.
	 */
	public static function atender_sonda_ip() {
		if ( ! isset( $_GET[ self::PARAM_SONDA_IP ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		$token = get_transient( 'auditoria_check_token_sonda_ip' );
		$dado  = sanitize_text_field( wp_unslash( $_GET[ self::PARAM_SONDA_IP ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $token || ! hash_equals( (string) $token, $dado ) ) {
			return;
		}

		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo isset( $_SERVER['REMOTE_ADDR'] ) ? esc_html( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) ) : '';
		exit;
	}

	/**
	 * ¿El servidor reescribe REMOTE_ADDR a partir de cabeceras del cliente?
	 *
	 * Importa más de lo que parece: si lo hace sin restringirlo a los proxies
	 * propios, cualquiera puede elegir con qué IP aparece en el registro, y un
	 * log de auditoría con IPs a elección de quien lo visita no sirve como
	 * prueba de nada. El plugin no puede corregir la configuración del
	 * servidor, pero sí decir que esto pasa.
	 *
	 * Se manda una petición al propio sitio con una IP del rango reservado
	 * para documentación (RFC 5737) en X-Forwarded-For y se mira si vuelve
	 * como IP de origen.
	 *
	 * Importante sobre el resultado: la sonda sale del propio servidor, así
	 * que llega desde 127.0.0.1 — una dirección que toda configuración normal
	 * de mod_remoteip incluye entre sus proxies de confianza. Detectar la
	 * reescritura NO demuestra, por tanto, que un visitante de internet pueda
	 * falsificar su IP; solo que el mecanismo está activo. Por eso este
	 * chequeo informa y nunca marca "aviso": contarlo como riesgo llenaría de
	 * falsas alarmas los reportes de cualquier sitio detrás de un proxy.
	 *
	 * @return array {estado: ok|desconocido, detalle: string}
	 */
	public static function fiabilidad_ip() {
		$cache = get_transient( 'auditoria_check_fiabilidad_ip' );
		if ( is_array( $cache ) ) {
			return $cache;
		}

		$marcador = '198.51.100.77'; // TEST-NET-2: no existe en internet.
		$token    = wp_generate_password( 24, false, false );
		set_transient( 'auditoria_check_token_sonda_ip', $token, MINUTE_IN_SECONDS );

		$resp = self::self_request(
			add_query_arg( self::PARAM_SONDA_IP, $token, home_url( '/' ) ),
			array( 'headers' => array( 'X-Forwarded-For' => $marcador ) )
		);

		delete_transient( 'auditoria_check_token_sonda_ip' );

		if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
			$r = array(
				'estado'  => 'desconocido',
				'detalle' => 'No se pudo comprobar (el sitio no respondió a la petición interna).',
			);
			set_transient( 'auditoria_check_fiabilidad_ip', $r, 10 * MINUTE_IN_SECONDS );
			return $r;
		}

		$vista = trim( wp_remote_retrieve_body( $resp ) );

		if ( $vista === $marcador ) {
			$r = array(
				'estado'  => 'ok',
				'detalle' => 'El servidor obtiene la IP del visitante de la cabecera X-Forwarded-For (mod_remoteip o similar), como es habitual detrás de un proxy o una CDN. '
					. 'Esta comprobación se hace desde el propio servidor, así que no puede confirmar si un visitante externo también podría enviarla: '
					. 'si el sitio NO está detrás de un proxy, conviene pedir al proveedor que confirme qué direcciones figuran como proxies de confianza, '
					. 'porque de esa lista depende que las IPs del registro sean fiables.',
			);
		} else {
			$r = array(
				'estado'  => 'ok',
				'detalle' => 'La IP de origen no se puede falsificar con cabeceras: el registro refleja la dirección real de la conexión.',
			);
		}

		set_transient( 'auditoria_check_fiabilidad_ip', $r, HOUR_IN_SECONDS );
		return $r;
	}

	/**
	 * Requisitos de endurecimiento: chequeos activos (peticiones reales al
	 * propio sitio como visitante anónimo) de exposiciones típicas.
	 * Mismo formato que security_checks(): {chequeo, estado, detalle}.
	 */
	public static function hardening_checks() {
		$checks   = array();
		$settings = get_option( 'auditoria_check_settings', array() );

		// Comprobación de conectividad: si el servidor no puede hacerse
		// peticiones a sí mismo, se avisa una sola vez en lugar de omitir
		// los chequeos en silencio.
		$sonda = self::self_request( home_url( '/' ), array( 'redirection' => 3 ) );
		if ( is_wp_error( $sonda ) ) {
			$checks[] = array(
				'chequeo' => 'Chequeos activos de exposición',
				'estado'  => 'aviso',
				'detalle' => 'No se pudieron ejecutar las comprobaciones remotas (API REST, enumeración de autores, readme.html, debug.log, listado de directorios, cabeceras): el servidor no puede hacerse peticiones a sí mismo desde este contexto. Genera el reporte desde el panel de administración.',
			);
			return array_merge( $checks, self::hardening_static_checks( $settings ), Auditoria_Woo_Security::hardening_checks(), Auditoria_Comments_Security::hardening_checks(), Auditoria_Htaccess::hardening_checks() );
		}

		// --- 0. Fiabilidad de la IP registrada ---
		// Va el primero a propósito: si las IPs del registro son falsificables,
		// afecta a la lectura de todo lo demás que hay en el log.
		$ip = self::fiabilidad_ip();
		$checks[] = array(
			'chequeo' => 'Fiabilidad de la IP registrada',
			'estado'  => $ip['estado'],
			'detalle' => $ip['detalle'],
		);

		// --- 1. API REST: listado público de usuarios ---
		$resp = self::self_request( rest_url( 'wp/v2/users' ) );
		if ( is_wp_error( $resp ) ) {
			$checks[] = array(
				'chequeo' => 'API REST: listado de usuarios',
				'estado'  => 'aviso',
				'detalle' => 'No se pudo comprobar (' . $resp->get_error_message() . ').',
			);
		} else {
			$codigo  = (int) wp_remote_retrieve_response_code( $resp );
			$abierto = ( 200 === $codigo );
			$checks[] = array(
				'chequeo' => 'API REST: listado de usuarios',
				'estado'  => $abierto ? 'aviso' : 'ok',
				'detalle' => $abierto
					? 'Cualquiera puede listar los usuarios del sitio en /wp-json/wp/v2/users — les regala a los bots la mitad de la credencial. Bloquéalo en la pestaña Seguridad.'
					: sprintf( 'El listado público de usuarios por la API REST está bloqueado (HTTP %d).', $codigo ),
			);
		}

		// --- 2. Enumeración de autores (?author=1) ---
		$resp = self::self_request( home_url( '/?author=1' ) );
		if ( ! is_wp_error( $resp ) ) {
			$codigo    = (int) wp_remote_retrieve_response_code( $resp );
			$expuesto  = in_array( $codigo, array( 200, 301, 302 ), true );
			$ubicacion = wp_remote_retrieve_header( $resp, 'location' );
			$detalle   = $expuesto
				? 'La consulta ?author=1 responde' . ( $ubicacion ? ' redirigiendo a ' . $ubicacion : '' ) . ', lo que permite descubrir nombres de usuario. Bloquéala en la pestaña Seguridad.'
				: sprintf( 'La enumeración de autores está bloqueada (HTTP %d).', $codigo );
			$checks[] = array(
				'chequeo' => 'Enumeración de autores',
				'estado'  => $expuesto ? 'aviso' : 'ok',
				'detalle' => $detalle,
			);
		}

		// --- 3. readme.html (revela la versión de WordPress) ---
		$resp = self::self_request( home_url( '/readme.html' ) );
		if ( ! is_wp_error( $resp ) ) {
			$expuesto = ( 200 === (int) wp_remote_retrieve_response_code( $resp ) );
			$checks[] = array(
				'chequeo' => 'Archivo readme.html',
				'estado'  => $expuesto ? 'aviso' : 'ok',
				'detalle' => $expuesto
					? 'readme.html es público y revela la versión de WordPress. Elimínalo o bloquéalo en el servidor web.'
					: 'readme.html no es accesible públicamente.',
			);
		}

		// --- 4. debug.log accesible ---
		$resp = self::self_request( content_url( 'debug.log' ) );
		if ( ! is_wp_error( $resp ) ) {
			$cuerpo   = wp_remote_retrieve_body( $resp );
			$expuesto = ( 200 === (int) wp_remote_retrieve_response_code( $resp ) && '' !== trim( $cuerpo ) );
			$checks[] = array(
				'chequeo' => 'Archivo debug.log',
				'estado'  => $expuesto ? 'aviso' : 'ok',
				'detalle' => $expuesto
					? 'wp-content/debug.log es público: puede filtrar rutas, errores y datos internos. Elimínalo y desactiva WP_DEBUG_LOG en producción.'
					: 'No hay un debug.log accesible públicamente.',
			);
		}

		// --- 5. Listado de directorios en uploads ---
		$uploads = wp_upload_dir();
		$resp    = self::self_request( trailingslashit( $uploads['baseurl'] ) );
		if ( ! is_wp_error( $resp ) ) {
			$cuerpo   = wp_remote_retrieve_body( $resp );
			$expuesto = ( 200 === (int) wp_remote_retrieve_response_code( $resp ) && false !== stripos( $cuerpo, 'Index of' ) );
			$checks[] = array(
				'chequeo' => 'Listado de directorios',
				'estado'  => $expuesto ? 'aviso' : 'ok',
				'detalle' => $expuesto
					? 'El servidor muestra el índice de archivos de wp-content/uploads. Desactiva el autoindex (Options -Indexes) en el servidor web.'
					: 'El servidor no lista el contenido de los directorios.',
			);
		}

		// --- 6 y 7. Portada: versión visible y cabeceras de seguridad ---
		$home = $sonda;
		if ( ! is_wp_error( $home ) ) {
			$cuerpo = wp_remote_retrieve_body( $home );

			$version_visible = (bool) preg_match( '/<meta[^>]+name=["\']generator["\'][^>]+WordPress/i', $cuerpo );
			$checks[] = array(
				'chequeo' => 'Versión de WordPress visible',
				'estado'  => $version_visible ? 'aviso' : 'ok',
				'detalle' => $version_visible
					? 'El HTML de la portada anuncia la versión de WordPress (meta generator). Ocúltala en la pestaña Seguridad.'
					: 'La versión de WordPress no se anuncia en el HTML.',
			);

			$esperadas = array(
				'x-frame-options'        => 'X-Frame-Options',
				'x-content-type-options' => 'X-Content-Type-Options',
				'referrer-policy'        => 'Referrer-Policy',
			);
			if ( 0 === strpos( home_url(), 'https://' ) ) {
				$esperadas['strict-transport-security'] = 'Strict-Transport-Security';
			}
			$faltantes = array();
			foreach ( $esperadas as $clave => $nombre ) {
				if ( ! wp_remote_retrieve_header( $home, $clave ) ) {
					$faltantes[] = $nombre;
				}
			}
			$checks[] = array(
				'chequeo' => 'Cabeceras de seguridad',
				'estado'  => $faltantes ? 'aviso' : 'ok',
				'detalle' => $faltantes
					? 'Faltan cabeceras: ' . implode( ', ', $faltantes ) . '. Puedes activarlas en la pestaña Seguridad (HSTS se configura en el servidor o Cloudflare).'
					: 'La portada envía las cabeceras de seguridad básicas.',
			);
		}

		return array_merge( $checks, self::hardening_static_checks( $settings ), Auditoria_Woo_Security::hardening_checks(), Auditoria_Comments_Security::hardening_checks(), Auditoria_Htaccess::hardening_checks() );
	}

	/**
	 * Chequeos de endurecimiento que no requieren peticiones remotas
	 * (estado de los ajustes del propio plugin).
	 */
	private static function hardening_static_checks( $settings ) {
		$checks = array();

		// Las claves de demostración de Cloudflare dejan pasar cualquier token:
		// el widget aparece y todo parece funcionar, pero no filtra nada. Es un
		// despiste fácil, porque son las que salen en la documentación.
		if ( ! empty( $settings['turnstile_on'] ) || ! empty( $settings['woo_captcha'] ) ) {
			$prueba = Auditoria_Security::turnstile_claves_de_prueba();
			$checks[] = array(
				'chequeo' => 'Claves del captcha',
				'estado'  => $prueba ? 'aviso' : 'ok',
				'detalle' => $prueba
					? 'El captcha está activo, pero ' . $prueba . '. No está protegiendo el acceso: sustitúyelas por las claves reales de tu panel de Cloudflare.'
					: 'Las claves de Turnstile son de producción.',
			);
		}

		return array_merge( $checks, array(
			array(
				'chequeo' => 'XML-RPC',
				'estado'  => ! empty( $settings['xmlrpc_off'] ) ? 'ok' : 'aviso',
				'detalle' => ! empty( $settings['xmlrpc_off'] )
					? 'La autenticación por XML-RPC está bloqueada por Auditoría Check.'
					: 'XML-RPC está habilitado: los bots lo usan para probar contraseñas saltándose el captcha. Bloquéalo en la pestaña Seguridad si no lo usas.',
			),
			array(
				'chequeo' => 'Ruta de acceso al panel',
				'estado'  => ! empty( $settings['login_slug'] ) ? 'ok' : 'aviso',
				'detalle' => ! empty( $settings['login_slug'] )
					? 'El login usa una ruta personalizada; wp-login.php responde 404.'
					: 'El login está en la ruta estándar wp-login.php, blanco fácil de bots. Configura una ruta propia en la pestaña Seguridad.',
			),
		) );
	}

	/**
	 * Rendimiento: velocidad de respuesta del sitio, base de datos,
	 * carga del servidor y métricas de "peso" de la instalación.
	 *
	 * @return array {respuesta_ms, metricas: [{metrica, valor, estado, detalle}]}
	 */
	public static function performance_status() {
		global $wpdb;
		$metricas = array();

		// 1. Velocidad de respuesta del sitio (petición real a la portada).
		$respuesta_ms = null;
		$inicio = microtime( true );
		$resp   = wp_remote_get( home_url( '/' ), array( 'timeout' => 15, 'sslverify' => false ) );

		// Fallback para entornos donde el servidor no se alcanza a sí mismo
		// por la URL pública (proxies, Docker con mapeo de puertos, etc.).
		if ( is_wp_error( $resp ) || (int) wp_remote_retrieve_response_code( $resp ) >= 500 ) {
			$host   = wp_parse_url( home_url(), PHP_URL_HOST );
			$puerto = wp_parse_url( home_url(), PHP_URL_PORT );
			$inicio = microtime( true );
			$resp   = wp_remote_get( 'http://127.0.0.1/', array(
				'timeout'   => 15,
				'sslverify' => false,
				'headers'   => array( 'Host' => $host . ( $puerto ? ':' . $puerto : '' ) ),
			) );
		}

		if ( is_wp_error( $resp ) ) {
			$metricas[] = array(
				'metrica' => 'Velocidad de respuesta del sitio',
				'valor'   => 'sin medición',
				'estado'  => 'aviso',
				'detalle' => 'No se pudo hacer la petición de prueba: ' . $resp->get_error_message(),
			);
		} else {
			$respuesta_ms = (int) round( ( microtime( true ) - $inicio ) * 1000 );
			$codigo       = (int) wp_remote_retrieve_response_code( $resp );
			$tamano       = strlen( wp_remote_retrieve_body( $resp ) );
			$metricas[] = array(
				'metrica' => 'Velocidad de respuesta del sitio',
				'valor'   => $respuesta_ms . ' ms',
				'estado'  => ( $respuesta_ms < 800 ) ? 'ok' : 'aviso',
				'detalle' => sprintf( 'Portada completa generada en el servidor: HTTP %d, %s. Referencia: < 800 ms bien, > 1500 ms lento.', $codigo, size_format( $tamano ) ),
			);
		}

		// 1b. Tiempo de carga en visita repetida (muestra el efecto de la caché).
		$resp2 = null;
		if ( ! is_wp_error( $resp ) ) {
			$inicio = microtime( true );
			$resp2  = self::self_request( home_url( '/' ), array( 'redirection' => 3 ) );
			if ( ! is_wp_error( $resp2 ) ) {
				$repetida_ms = (int) round( ( microtime( true ) - $inicio ) * 1000 );
				$metricas[]  = array(
					'metrica' => 'Tiempo de carga (visita repetida)',
					'valor'   => $repetida_ms . ' ms',
					'estado'  => ( $repetida_ms < 800 ) ? 'ok' : 'aviso',
					'detalle' => sprintf(
						'Segunda petición consecutiva a la portada (la primera tardó %s). Con una buena caché de página, la visita repetida debe ser claramente más rápida.',
						( null !== $respuesta_ms ) ? $respuesta_ms . ' ms' : 'sin medición'
					),
				);
			}
		}

		// 1c. Caché de página: señales en cabeceras, HTML y plugins activos.
		$firma      = self::detect_page_cache( ( $resp2 && ! is_wp_error( $resp2 ) ) ? $resp2 : $resp );
		$metricas[] = array(
			'metrica' => 'Caché de página',
			'valor'   => $firma ? $firma : 'No detectada',
			'estado'  => $firma ? 'ok' : 'aviso',
			'detalle' => $firma
				? sprintf( 'Se detectó caché de página (%s): las visitas repetidas se sirven sin regenerar la página.', $firma )
				: 'No se detectó caché de página. Un plugin de caché (LiteSpeed Cache, WP Super Cache, W3 Total Cache, WP Rocket…) o la caché de Cloudflare reduciría bastante el tiempo de carga.',
		);

		// 1d. Compresión del HTML (gzip/brotli).
		$resp_comp = self::self_request( home_url( '/' ), array(
			'decompress' => false,
			'headers'    => array( 'Accept-Encoding' => 'gzip, deflate, br' ),
		) );
		if ( ! is_wp_error( $resp_comp ) ) {
			$codificacion = (string) wp_remote_retrieve_header( $resp_comp, 'content-encoding' );
			$metricas[]   = array(
				'metrica' => 'Compresión (gzip/brotli)',
				'valor'   => $codificacion ? strtoupper( $codificacion ) : 'Sin compresión',
				'estado'  => $codificacion ? 'ok' : 'aviso',
				'detalle' => $codificacion
					? sprintf( 'El HTML viaja comprimido (%s), lo que reduce el tiempo de descarga.', $codificacion )
					: 'El servidor no comprime las respuestas. Habilitar gzip o brotli reduce el peso de la página hasta un 70%.',
			);
		}

		// 1e. Caché del navegador en archivos estáticos (CSS/JS).
		$resp_css = self::self_request( includes_url( 'css/dist/block-library/style.min.css' ) );
		if ( ! is_wp_error( $resp_css ) && 200 === (int) wp_remote_retrieve_response_code( $resp_css ) ) {
			$cache_control = (string) wp_remote_retrieve_header( $resp_css, 'cache-control' );
			$expires       = (string) wp_remote_retrieve_header( $resp_css, 'expires' );
			$max_age       = 0;
			if ( preg_match( '/max-age=(\d+)/', $cache_control, $m ) ) {
				$max_age = (int) $m[1];
			}
			$bien = ( $max_age >= DAY_IN_SECONDS || '' !== $expires );

			if ( $max_age > 0 ) {
				$valor = 'max-age: ' . human_time_diff( 0, $max_age );
			} elseif ( '' !== $expires ) {
				$valor = 'Expires';
			} else {
				$valor = 'Sin cabeceras';
			}

			$metricas[] = array(
				'metrica' => 'Caché del navegador (estáticos)',
				'valor'   => $valor,
				'estado'  => $bien ? 'ok' : 'aviso',
				'detalle' => $bien
					? 'Los archivos estáticos (CSS/JS) se guardan en el navegador del visitante y no se vuelven a descargar en cada visita.'
					: 'Los CSS/JS no envían cabeceras de caché (Cache-Control/Expires): cada visita los descarga de nuevo. Se configura en el servidor web o con un plugin de caché.',
			);
		}

		// 2. Velocidad de la base de datos (promedio de 20 consultas).
		$inicio = microtime( true );
		for ( $i = 0; $i < 20; $i++ ) {
			$wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options}" );
		}
		$db_ms = round( ( microtime( true ) - $inicio ) * 1000 / 20, 2 );
		$metricas[] = array(
			'metrica' => 'Velocidad de la base de datos',
			'valor'   => $db_ms . ' ms/consulta',
			'estado'  => ( $db_ms < 5 ) ? 'ok' : 'aviso',
			'detalle' => 'Promedio de 20 consultas de prueba sobre la tabla de opciones.',
		);

		// 3. Carga del servidor (promedio 1 min, si el sistema lo expone).
		if ( function_exists( 'sys_getloadavg' ) ) {
			$load = sys_getloadavg();
			if ( is_array( $load ) ) {
				$metricas[] = array(
					'metrica' => 'Carga del servidor',
					'valor'   => sprintf( '%.2f / %.2f / %.2f', $load[0], $load[1], $load[2] ),
					'estado'  => 'ok',
					'detalle' => 'Promedio de carga del sistema en 1, 5 y 15 minutos.',
				);
			}
		}

		// 4. Uso de memoria de PHP en esta petición (contra el límite real de PHP).
		$pico       = memory_get_peak_usage( true );
		$limite_php = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		$metricas[] = array(
			'metrica' => 'Memoria PHP',
			'valor'   => size_format( $pico ) . ( $limite_php > 0 ? ' de ' . size_format( $limite_php ) : '' ),
			'estado'  => ( $limite_php > 0 && $pico > 0.8 * $limite_php ) ? 'aviso' : 'ok',
			'detalle' => 'Pico de memoria usado al generar este reporte frente al límite de PHP (memory_limit).',
		);

		// 5. Tamaño de la base de datos.
		$db_size = (float) $wpdb->get_var( $wpdb->prepare(
			'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s',
			DB_NAME
		) );
		$metricas[] = array(
			'metrica' => 'Tamaño de la base de datos',
			'valor'   => size_format( $db_size ),
			'estado'  => 'ok',
			'detalle' => 'Base de datos completa del sitio (datos + índices).',
		);

		// 6. Opciones con autoload (se cargan en TODAS las páginas).
		$autoload = (float) $wpdb->get_var(
			"SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes', 'on', 'auto', 'auto-on')"
		);
		$metricas[] = array(
			'metrica' => 'Opciones autoload',
			'valor'   => size_format( $autoload ),
			'estado'  => ( $autoload < 900 * 1024 ) ? 'ok' : 'aviso',
			'detalle' => 'Datos que WordPress carga en cada página. Más de ~900 KB empieza a frenar el sitio.',
		);

		// 7. Revisiones de contenido acumuladas.
		$revisiones = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
		$metricas[] = array(
			'metrica' => 'Revisiones acumuladas',
			'valor'   => number_format_i18n( $revisiones ),
			'estado'  => ( $revisiones < 200 ) ? 'ok' : 'aviso',
			'detalle' => 'Copias antiguas de entradas y páginas guardadas en la base de datos.',
		);

		// 8. Transients expirados sin limpiar.
		$transients = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->options}
			 WHERE option_name LIKE '\_transient\_timeout\_%' AND option_value < UNIX_TIMESTAMP()"
		);
		$metricas[] = array(
			'metrica' => 'Transients expirados',
			'valor'   => number_format_i18n( $transients ),
			'estado'  => ( $transients < 100 ) ? 'ok' : 'aviso',
			'detalle' => 'Datos temporales vencidos que siguen ocupando espacio en la base de datos.',
		);

		// 9. Caché de objetos persistente.
		$cache = wp_using_ext_object_cache();
		$metricas[] = array(
			'metrica' => 'Caché de objetos',
			'valor'   => $cache ? 'Activa' : 'No disponible',
			'estado'  => $cache ? 'ok' : 'aviso',
			'detalle' => $cache ? 'Hay una caché de objetos persistente (Redis/Memcached).' : 'Sin caché de objetos persistente; Redis o Memcached mejorarían la velocidad.',
		);

		return array(
			'respuesta_ms' => $respuesta_ms,
			'metricas'     => $metricas,
		);
	}

	/**
	 * Detecta caché de página por tres vías: cabeceras de respuesta,
	 * huellas en el HTML y plugins de caché activos.
	 *
	 * @param array|WP_Error $resp Respuesta HTTP de la portada.
	 * @return string Nombre de la caché detectada, o '' si ninguna.
	 */
	private static function detect_page_cache( $resp ) {
		// Vías 1 y 2: solo si hubo respuesta HTTP.
		if ( ! is_wp_error( $resp ) ) {
			// 1. Cabeceras de caché/CDN.
			$cf = strtoupper( (string) wp_remote_retrieve_header( $resp, 'cf-cache-status' ) );
			if ( in_array( $cf, array( 'HIT', 'STALE', 'REVALIDATED', 'EXPIRED' ), true ) ) {
				return 'Cloudflare';
			}
			if ( wp_remote_retrieve_header( $resp, 'x-litespeed-cache' ) ) {
				return 'LiteSpeed Cache';
			}
			if ( wp_remote_retrieve_header( $resp, 'x-cache-enabled' ) || wp_remote_retrieve_header( $resp, 'x-fastcgi-cache' ) ) {
				return 'Caché de Nginx';
			}
			$x_cache = strtoupper( (string) wp_remote_retrieve_header( $resp, 'x-cache' ) );
			if ( false !== strpos( $x_cache, 'HIT' ) ) {
				return 'Proxy/CDN';
			}
			if ( (int) wp_remote_retrieve_header( $resp, 'age' ) > 0 ) {
				return 'Proxy/CDN';
			}

			// 2. Huellas de plugins de caché en el HTML.
			$cuerpo  = wp_remote_retrieve_body( $resp );
			$huellas = array(
				'WP-Super-Cache'                => 'WP Super Cache',
				'W3 Total Cache'                => 'W3 Total Cache',
				'This website is like a Rocket' => 'WP Rocket',
				'Page generated by LiteSpeed'   => 'LiteSpeed Cache',
				'WP Fastest Cache'              => 'WP Fastest Cache',
				'Cache Enabler by KeyCDN'       => 'Cache Enabler',
			);
			foreach ( $huellas as $huella => $nombre ) {
				if ( false !== stripos( $cuerpo, $huella ) ) {
					return $nombre;
				}
			}
		}

		// 3. Plugins de caché activos (no depende de la red).
		$conocidos = array(
			'litespeed-cache'       => 'LiteSpeed Cache',
			'wp-super-cache'        => 'WP Super Cache',
			'w3-total-cache'        => 'W3 Total Cache',
			'wp-rocket'             => 'WP Rocket',
			'wp-fastest-cache'      => 'WP Fastest Cache',
			'cache-enabler'         => 'Cache Enabler',
			'sg-cachepress'         => 'SiteGround Optimizer',
			'breeze'                => 'Breeze',
			'hummingbird-performance' => 'Hummingbird',
			'wp-optimize'           => 'WP-Optimize',
		);
		foreach ( (array) get_option( 'active_plugins', array() ) as $archivo ) {
			foreach ( $conocidos as $slug => $nombre ) {
				if ( 0 === strpos( $archivo, $slug . '/' ) ) {
					return $nombre . ' (plugin activo)';
				}
			}
		}

		return '';
	}

	/**
	 * Integridad del núcleo: compara los archivos de WordPress con los
	 * checksums oficiales de WordPress.org.
	 *
	 * @return array {estado, verificados, modificados: [], faltantes: [], error}
	 */
	public static function integrity_status() {
		if ( ! function_exists( 'get_core_checksums' ) ) {
			require_once ABSPATH . 'wp-admin/includes/update.php';
		}

		$version   = get_bloginfo( 'version' );
		$checksums = get_core_checksums( $version, get_locale() );
		if ( ! $checksums ) {
			$checksums = get_core_checksums( $version, 'en_US' );
		}

		if ( ! $checksums || ! is_array( $checksums ) ) {
			return array(
				'estado'      => 'aviso',
				'verificados' => 0,
				'modificados' => array(),
				'faltantes'   => array(),
				'error'       => 'No se pudieron obtener los checksums oficiales de WordPress.org para la versión ' . $version . '.',
			);
		}

		$modificados = array();
		$faltantes   = array();
		$verificados = 0;

		foreach ( $checksums as $archivo => $md5 ) {
			// wp-content es del sitio (temas, plugins, subidas): no se verifica.
			if ( 0 === strpos( $archivo, 'wp-content/' ) ) {
				continue;
			}

			// Defensa ante una respuesta manipulada de la API de checksums.
			if ( false !== strpos( $archivo, '..' ) || 0 === strpos( $archivo, '/' ) ) {
				continue;
			}

			$ruta = ABSPATH . $archivo;
			if ( ! file_exists( $ruta ) ) {
				$faltantes[] = $archivo;
				continue;
			}

			$verificados++;
			if ( md5_file( $ruta ) !== $md5 ) {
				$modificados[] = $archivo;
			}
		}

		// Falso positivo conocido: al instalar un idioma, WordPress escribe
		// $wp_local_package en wp-includes/version.php. Se verifica contra el
		// original oficial ignorando SOLO esa línea; si difiere en algo más,
		// se mantiene marcado.
		$nota = null;
		$idx  = array_search( 'wp-includes/version.php', $modificados, true );
		if ( false !== $idx && self::version_php_solo_cambia_idioma( $version ) ) {
			unset( $modificados[ $idx ] );
			$modificados = array_values( $modificados );
			$nota = sprintf(
				'wp-includes/version.php difiere únicamente por el paquete de idioma (%s); es lo esperado en instalaciones traducidas y no se cuenta como modificación.',
				get_locale()
			);
		}

		return array(
			'estado'      => ( empty( $modificados ) && empty( $faltantes ) ) ? 'ok' : 'aviso',
			'verificados' => $verificados,
			'modificados' => $modificados,
			'faltantes'   => $faltantes,
			'nota'        => $nota,
			'error'       => null,
		);
	}

	/**
	 * Comprueba si el version.php local es idéntico al original oficial de
	 * esa versión salvo por la línea $wp_local_package (paquete de idioma).
	 * Si no se puede descargar el original, devuelve false (se deja marcado).
	 */
	private static function version_php_solo_cambia_idioma( $version ) {
		$resp = wp_remote_get(
			'https://core.svn.wordpress.org/tags/' . rawurlencode( $version ) . '/wp-includes/version.php',
			array( 'timeout' => 10 )
		);

		if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
			return false;
		}

		$original = wp_remote_retrieve_body( $resp );
		$local    = file_get_contents( ABSPATH . 'wp-includes/version.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( false === $local || '' === $original ) {
			return false;
		}

		$sin_idioma = function ( $codigo ) {
			$codigo = preg_replace( '/^\s*\$wp_local_package\s*=\s*[^;]*;\s*$/m', '', $codigo );
			// Normalizar fin de línea y espacios finales para comparar.
			$codigo = str_replace( "\r\n", "\n", $codigo );
			return trim( $codigo );
		};

		return $sin_idioma( $local ) === $sin_idioma( $original );
	}

	/**
	 * Estado de WooCommerce (null si no está activo).
	 */
	public static function woocommerce_status() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return null;
		}

		$productos = wp_count_posts( 'product' );
		$pedidos   = wc_get_orders( array(
			'limit'        => -1,
			'return'       => 'ids',
			'date_created' => '>' . ( time() - 30 * DAY_IN_SECONDS ),
		) );

		return array(
			'version'              => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'moneda'               => get_woocommerce_currency(),
			'productos_publicados' => isset( $productos->publish ) ? (int) $productos->publish : 0,
			'pedidos_30_dias'      => is_array( $pedidos ) ? count( $pedidos ) : 0,
		);
	}

	/**
	 * Información del servidor.
	 */
	public static function server_info() {
		global $wpdb;

		$uploads = wp_upload_dir();

		return array(
			'servidor_web'    => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'desconocido',
			'php_version'     => PHP_VERSION,
			'mysql_version'   => $wpdb->db_version(),
			'memoria_wp'      => WP_MEMORY_LIMIT,
			'max_upload'      => size_format( wp_max_upload_size() ),
			'directorio_subidas_escribible' => wp_is_writable( $uploads['basedir'] ) ? 'Sí' : 'No',
		);
	}
}
