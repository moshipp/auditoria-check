<?php
/**
 * Endurecimiento de acceso: ruta de login personalizada (oculta wp-login.php),
 * captcha de Cloudflare Turnstile en el formulario de acceso y bloqueo
 * opcional de la autenticación por XML-RPC.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Security {

	/**
	 * Slugs que no se pueden usar como ruta de acceso.
	 */
	public static $reserved_slugs = array(
		'wp-admin', 'admin', 'login', 'wp-login', 'wp-login.php', 'dashboard',
		'wp-content', 'wp-includes', 'wp-json', 'feed', 'rss', 'sitemap.xml',
	);

	/**
	 * true mientras servimos wp-login.php desde la ruta personalizada,
	 * para distinguirlo de un acceso directo (que se bloquea).
	 */
	private static $sirviendo_login = false;

	private static function settings() {
		return get_option( 'auditoria_check_settings', array() );
	}

	/**
	 * Slug de la ruta de acceso personalizada ('' = desactivada).
	 */
	public static function login_slug() {
		$s = self::settings();
		return isset( $s['login_slug'] ) ? sanitize_title( $s['login_slug'] ) : '';
	}

	/**
	 * ¿Turnstile activo y con claves?
	 */
	private static function turnstile_enabled() {
		$s = self::settings();
		return ! empty( $s['turnstile_on'] ) && ! empty( $s['turnstile_site_key'] ) && Auditoria_Secrets::has( 'turnstile_secret' );
	}

	/**
	 * ¿Hay claves de Turnstile configuradas? (independiente de si el captcha
	 * está activo en el login del panel: WooCommerce puede usarlo por su cuenta).
	 */
	public static function turnstile_disponible() {
		$s = self::settings();
		return ! empty( $s['turnstile_site_key'] ) && Auditoria_Secrets::has( 'turnstile_secret' );
	}

	/**
	 * Claves de demostración que publica Cloudflare en su documentación.
	 * La primera pareja acepta cualquier token: quien la deja puesta ve el
	 * widget del captcha y cree estar protegido, pero no lo está.
	 *
	 * @return string '' si las claves son reales, o el motivo si son de prueba.
	 */
	public static function turnstile_claves_de_prueba() {
		$s      = self::settings();
		$site   = isset( $s['turnstile_site_key'] ) ? (string) $s['turnstile_site_key'] : '';
		$secret = (string) Auditoria_Secrets::get( 'turnstile_secret' );

		$sitios = array(
			'1x00000000000000000000AA' => 'acepta a cualquiera sin mostrar reto',
			'1x00000000000000000000BB' => 'acepta a cualquiera de forma invisible',
			'2x00000000000000000000AB' => 'rechaza siempre',
			'2x00000000000000000000BB' => 'rechaza siempre de forma invisible',
			'3x00000000000000000000FF' => 'fuerza un reto interactivo',
		);
		$secretos = array(
			'1x0000000000000000000000000000000AA' => 'da por válido cualquier token',
			'2x0000000000000000000000000000000AA' => 'rechaza cualquier token',
			'3x0000000000000000000000000000000AA' => 'simula un token ya usado',
		);

		if ( isset( $secretos[ $secret ] ) ) {
			return 'la clave secreta es una de prueba de Cloudflare y ' . $secretos[ $secret ];
		}
		if ( isset( $sitios[ $site ] ) ) {
			return 'la clave de sitio es una de prueba de Cloudflare y ' . $sitios[ $site ];
		}

		return '';
	}

	/**
	 * Registro de hooks. Se llama al cargar el plugin (antes de plugins_loaded).
	 */
	public static function init() {
		$s = self::settings();

		if ( self::login_slug() ) {
			add_filter( 'site_url', array( __CLASS__, 'rewrite_login_url' ), 10, 2 );
			add_filter( 'network_site_url', array( __CLASS__, 'rewrite_login_url' ), 10, 2 );
			add_filter( 'wp_redirect', array( __CLASS__, 'rewrite_login_url' ), 10, 1 );
			add_action( 'wp_loaded', array( __CLASS__, 'handle_request' ), 1 );
			add_action( 'template_redirect', array( __CLASS__, 'hide_public_login_links' ) );
			// wp_redirect_admin_locations() del núcleo redirige /login, /admin
			// y /dashboard a wp_login_url(), publicando el slug a cualquiera.
			remove_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
		}

		if ( ! empty( $s['xmlrpc_off'] ) ) {
			add_filter( 'xmlrpc_enabled', '__return_false' );
		}

		// --- Endurecimiento (requisitos básicos) ---

		// Bloquear el listado público de usuarios por la API REST.
		if ( ! empty( $s['rest_users_off'] ) ) {
			add_filter( 'rest_endpoints', array( __CLASS__, 'restrict_rest_users' ) );
		}

		// Bloquear la enumeración de autores (?author=N).
		if ( ! empty( $s['author_enum_off'] ) ) {
			// En template_redirect: la consulta ya está resuelta y la
			// plantilla 404 puede renderizarse con seguridad. En init se
			// pintaba a medio arranque y rompía las peticiones REST.
			// Prioridad 0: redirect_canonical() del núcleo corre en
			// template_redirect/10 y redirige ?author=N al archivo del autor
			// con un exit, lo que dejaría el bloqueo sin efecto.
			add_action( 'template_redirect', array( __CLASS__, 'block_author_enum' ), 0 );
			self::block_extra_enum();
		}

		// Ocultar la versión de WordPress (meta generator y feeds).
		if ( ! empty( $s['hide_wp_version'] ) ) {
			remove_action( 'wp_head', 'wp_generator' );
			add_filter( 'the_generator', '__return_empty_string' );
		}

		// Cabeceras de seguridad en el frontend.
		if ( ! empty( $s['security_headers'] ) ) {
			add_action( 'send_headers', array( __CLASS__, 'send_security_headers' ) );
		}

		if ( self::turnstile_enabled() ) {
			add_action( 'login_enqueue_scripts', array( __CLASS__, 'turnstile_script' ) );
			add_action( 'login_form', array( __CLASS__, 'turnstile_widget' ) );
			add_filter( 'authenticate', array( __CLASS__, 'turnstile_verify' ), 21, 1 );

			// El captcha solo puede resolverse en un navegador: las vías de
			// autenticación que no pasan por el formulario (XML-RPC y
			// contraseñas de aplicación) quedarían sin ninguna protección
			// anti-fuerza-bruta, así que se cierran mientras esté activo.
			add_filter( 'xmlrpc_enabled', '__return_false' );
			add_filter( 'wp_is_application_passwords_available', '__return_false' );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Ruta de acceso personalizada                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Reescribe las URLs que apuntan a wp-login.php hacia la ruta nueva
	 * (enlaces de acceso, salir, olvidé mi contraseña, redirecciones...).
	 *
	 * Se reescribe SIEMPRE: flujos legítimos como el correo de alta de un
	 * usuario nuevo o el de restablecer contraseña se generan en peticiones
	 * anónimas, y dejarlos apuntando a wp-login.php produciría enlaces que
	 * el propio plugin responde con 404. Para que el slug no se publique en
	 * el sitio, los enlaces públicos al login se ocultan (ver hide_public_login_links).
	 */
	public static function rewrite_login_url( $url, $path = '' ) {
		if ( ! is_string( $url ) || false === strpos( $url, 'wp-login.php' ) ) {
			return $url;
		}

		return str_replace( 'wp-login.php', self::login_slug(), $url );
	}

	/**
	 * Oculta los enlaces al acceso en la salida pública (widget Meta,
	 * wp_loginout, enlace de registro) para visitantes sin sesión: son la
	 * vía por la que el slug acabaría publicado en el HTML del sitio.
	 */
	public static function hide_public_login_links() {
		if ( is_user_logged_in() ) {
			return;
		}
		add_filter( 'loginout', '__return_empty_string' );
		add_filter( 'register', '__return_empty_string' );
	}

	/**
	 * Ruta de la petición actual, relativa a la raíz del sitio y normalizada.
	 *
	 * La normalización es crítica: wp_parse_url() interpreta "//algo" como
	 * host y devuelve una ruta vacía, y basename() sobre PATH_INFO
	 * ("/wp-login.php/x") devuelve el segmento sobrante. Ambas cosas
	 * permitían saltarse el bloqueo. Aquí se trabaja sobre la URI cruda,
	 * colapsando barras repetidas y resolviendo segmentos relativos.
	 */
	private static function request_path() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';

		// Quitar la query string sin pasar por wp_parse_url().
		$uri = strtok( (string) $uri, '?' );
		$uri = strtok( (string) $uri, '#' );
		$uri = rawurldecode( (string) $uri );

		// Colapsar barras repetidas y normalizar separadores de Windows.
		$path = preg_replace( '#[\\\\/]+#', '/', $uri );

		// Resolver "." y ".." sin tocar el sistema de archivos.
		$segmentos = array();
		foreach ( explode( '/', (string) $path ) as $segmento ) {
			if ( '' === $segmento || '.' === $segmento ) {
				continue;
			}
			if ( '..' === $segmento ) {
				array_pop( $segmentos );
				continue;
			}
			$segmentos[] = $segmento;
		}
		$path = implode( '/', $segmentos );

		// Instalaciones en subdirectorio.
		$home_path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '' !== $home_path && ( $path === $home_path || 0 === strpos( $path, $home_path . '/' ) ) ) {
			$path = trim( substr( $path, strlen( $home_path ) ), '/' );
		}

		return $path;
	}

	/**
	 * ¿La ruta apunta al script indicado, en cualquiera de sus variantes?
	 *
	 * Cubre el nombre exacto, PATH_INFO ("wp-login.php/x"), diferencias de
	 * mayúsculas (sistemas de archivos insensibles) y el punto final que
	 * acepta IIS.
	 */
	private static function apunta_a_script( $path, $script ) {
		if ( '' === $path ) {
			return false;
		}

		// Comparar cada segmento: cubre "wp-login.php/x" y "carpeta/wp-login.php".
		foreach ( explode( '/', $path ) as $segmento ) {
			$normalizado = strtolower( rtrim( $segmento, ". \t\n\r\0\x0B" ) );
			if ( $normalizado === $script ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Enrutado: sirve la ruta nueva, bloquea wp-login.php directo y
	 * wp-admin para visitantes no identificados.
	 */
	public static function handle_request() {
		$slug = self::login_slug();
		$path = self::request_path();

		// 1) La ruta personalizada sirve la pantalla de acceso real.
		if ( $path === $slug ) {
			self::render_login();
		}

		// 2) wp-login.php y wp-signup.php directos → 404, en cualquiera de sus
		//    variantes (barras dobles, PATH_INFO, mayúsculas, punto final).
		if ( ! self::$sirviendo_login ) {
			$scripts = array( 'wp-login.php' );
			if ( ! is_multisite() ) {
				// En multisitio wp-signup.php es la pantalla de alta legítima.
				$scripts[] = 'wp-signup.php';
			}
			foreach ( $scripts as $script ) {
				if ( self::apunta_a_script( $path, $script ) ) {
					self::not_found();
				}
			}
		}

		// 3) /wp-admin para anónimos → 404. AJAX y admin-post siguen abiertos
		//    porque los usan plugins y formularios públicos, pero se comprueban
		//    por segmento exacto para que "edit.php/admin-post.php" no cuele.
		if ( is_admin() && ! is_user_logged_in() && ! self::es_endpoint_publico( $path ) ) {
			self::not_found();
		}
	}

	/**
	 * Endpoints dentro de /wp-admin que deben seguir accesibles sin sesión.
	 * Se exige que sean el ÚLTIMO segmento real de la ruta, no cualquier
	 * segmento intermedio.
	 */
	private static function es_endpoint_publico( $path ) {
		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			return true;
		}

		// El script que realmente ejecuta el servidor es el PRIMER segmento
		// terminado en .php; lo que venga después es PATH_INFO. Comparar el
		// último segmento permitiría "users.php/admin-post.php".
		$script = '';
		foreach ( explode( '/', $path ) as $segmento ) {
			$normalizado = strtolower( rtrim( $segmento, ". \t\n\r\0\x0B" ) );
			if ( '.php' === substr( $normalizado, -4 ) ) {
				$script = $normalizado;
				break;
			}
		}

		return in_array( $script, array( 'admin-ajax.php', 'admin-post.php' ), true );
	}

	/**
	 * Sirve wp-login.php bajo la ruta personalizada.
	 */
	private static function render_login() {
		self::$sirviendo_login = true;

		// wp-login.php espera estas globales.
		global $pagenow, $error, $interim_login, $action, $user_login;
		$pagenow = 'wp-login.php';

		require_once ABSPATH . 'wp-login.php';
		exit;
	}

	/**
	 * Respuesta 404 indistinguible de la de cualquier URL inexistente:
	 * se sirve la plantilla 404 del tema. Si no hay tema disponible se
	 * recurre a wp_die() como último recurso.
	 */
	private static function not_found() {
		global $wp_query;

		status_header( 404 );
		nocache_headers();

		// Se sirve el 404 real del tema para que la respuesta sea
		// indistinguible de la de cualquier URL inexistente. Cuando el
		// bloqueo ocurre en wp_loaded (antes de que exista la consulta
		// principal), se completa el arranque mínimo necesario.
		if ( ! headers_sent() && isset( $wp_query ) && $wp_query instanceof WP_Query ) {
			// El tema ya está cargado en wp_loaded (after_setup_theme e init
			// han corrido), así que basta con preparar la consulta como 404.
			// No se re-disparan acciones del arranque: hacerlo desde dentro
			// de wp_loaded provoca recursión.
			$wp_query->init();
			$wp_query->is_404 = true;
			$GLOBALS['wp_query'] = $wp_query;

			$plantilla = get_404_template();
			if ( $plantilla && file_exists( $plantilla ) ) {
				// La plantilla del tema espera ámbito global.
				include $plantilla;
				exit;
			}
		}

		wp_die( 'Página no encontrada.', 'Error 404', array( 'response' => 404 ) );
	}

	/* ------------------------------------------------------------------ */
	/* Endurecimiento (requisitos básicos)                                 */
	/* ------------------------------------------------------------------ */

	/**
	 * Quita las rutas /wp/v2/users de la API REST para visitantes sin sesión.
	 * El resto de la API sigue funcionando (formularios, oEmbed, bloques...).
	 */
	public static function restrict_rest_users( $endpoints ) {
		// Se exime por CAPACIDAD, no por tener sesión: de lo contrario
		// cualquier suscriptor registrado podría listar todos los usuarios.
		if ( current_user_can( 'list_users' ) ) {
			return $endpoints;
		}
		foreach ( array_keys( $endpoints ) as $ruta ) {
			if ( 0 === strpos( $ruta, '/wp/v2/users' ) ) {
				unset( $endpoints[ $ruta ] );
			}
		}
		return $endpoints;
	}

	/**
	 * Bloquea ?author=N en el frontend para visitantes: WordPress redirige
	 * esa consulta al archivo del autor revelando su nombre de usuario.
	 */
	public static function block_author_enum() {
		if ( is_admin() || current_user_can( 'list_users' ) ) {
			return;
		}
		// Las peticiones REST y AJAX deben seguir respondiendo su formato.
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() ) {
			return;
		}
		// Solo se bloquea ?author=N (enumeración por ID); los archivos de
		// autor por slug y las consultas REST legítimas siguen funcionando.
		if ( ! isset( $_GET['author'] ) ) {
			return;
		}

		$autor = wp_unslash( $_GET['author'] );
		if ( ! is_scalar( $autor ) ) {
			// ?author[]=1 — un array haría fallar a trim() con un error fatal.
			self::not_found();
		}

		// (int) captura también "1a" o "1,2", que WordPress resuelve al autor 1.
		if ( (int) trim( (string) $autor ) > 0 ) {
			self::not_found();
		}
	}

	/**
	 * Cierra el resto de vías de enumeración que no cubre ?author=N:
	 * el sitemap de autores del núcleo y el nicename en oEmbed y feeds.
	 */
	public static function block_extra_enum() {
		add_filter( 'wp_sitemaps_add_provider', function ( $provider, $nombre ) {
			return ( 'users' === $nombre ) ? false : $provider;
		}, 10, 2 );

		add_filter( 'oembed_response_data', function ( $data ) {
			unset( $data['author_name'], $data['author_url'] );
			return $data;
		} );

		add_filter( 'the_author', array( __CLASS__, 'ocultar_autor_en_feed' ) );
	}

	public static function ocultar_autor_en_feed( $autor ) {
		return is_feed() ? get_bloginfo( 'name' ) : $autor;
	}

	/**
	 * Cabeceras de seguridad básicas para el frontend.
	 */
	public static function send_security_headers() {
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );
	}

	/* ------------------------------------------------------------------ */
	/* Captcha Cloudflare Turnstile                                        */
	/* ------------------------------------------------------------------ */

	public static function turnstile_script() {
		wp_enqueue_script( 'cf-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, true ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
	}

	public static function turnstile_widget() {
		$s = self::settings();
		printf(
			'<div class="cf-turnstile" data-sitekey="%s" style="margin:0 0 16px"></div>',
			esc_attr( $s['turnstile_site_key'] )
		);
	}

	/**
	 * Verifica el token de Turnstile al enviar el formulario de acceso.
	 * Si Cloudflare no responde (caída/red), se permite el acceso para no
	 * dejar el sitio bloqueado, y el incidente queda en el log.
	 */
	public static function turnstile_verify( $user ) {
		// Solo aplica al envío del formulario de acceso.
		if ( empty( $_POST['log'] ) && empty( $_POST['pwd'] ) ) {
			return $user;
		}

		$resultado = self::verificar_turnstile();

		return ( true === $resultado ) ? $user : new WP_Error( 'turnstile_failed', $resultado );
	}

	/**
	 * Verifica el token de Turnstile del POST actual.
	 * Lo usan tanto el login del panel como los formularios de WooCommerce.
	 *
	 * @return true|string true si pasa; el mensaje de error si no.
	 */
	public static function verificar_turnstile() {
		$token = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
		if ( '' === $token ) {
			return '<strong>Error:</strong> Completa la verificación de seguridad para continuar.';
		}

		// Un token real ronda los 2 KB: descartar los desmesurados evita que
		// un atacante use el sitio para amplificar tráfico hacia Cloudflare.
		if ( strlen( $token ) > 8192 ) {
			return '<strong>Error:</strong> La verificación de seguridad falló. Recarga la página e intenta de nuevo.';
		}

		$resp = wp_remote_post( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', array(
			'timeout' => 10,
			'body'    => array(
				'secret'   => Auditoria_Secrets::get( 'turnstile_secret' ),
				'response' => $token,
				'remoteip' => Auditoria_Logger::get_ip(),
			),
		) );

		if ( is_wp_error( $resp ) ) {
			$motivo = preg_replace( '#https?://\S*#i', '[url omitida]', $resp->get_error_message() );
			Auditoria_Logger::log( 'sesiones', 'turnstile_sin_respuesta', 'No se pudo verificar el captcha con Cloudflare (' . mb_substr( $motivo, 0, 150 ) . '); se permitió el intento para no bloquear el acceso.' );
			return true;
		}

		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( empty( $body['success'] ) ) {
			return '<strong>Error:</strong> La verificación de seguridad falló. Recarga la página e intenta de nuevo.';
		}

		return true;
	}
}
