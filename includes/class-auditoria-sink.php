<?php
/**
 * Destinos externos del log (copia fuera del alcance de un atacante).
 *
 * El problema que resuelve: quien consigue una cuenta de administrador puede
 * limpiar la tabla del log —y también la entrada que deja constancia de esa
 * limpieza—. Un registro que el atacante controla no sirve como evidencia.
 *
 * Dos destinos, combinables:
 *  - Archivo de solo añadido en el servidor, en un directorio con nombre
 *    imprevisible y protegido frente a accesos por web.
 *  - Webhook a un sistema externo (otro servidor, un recolector de logs…),
 *    firmado con HMAC para que el receptor pueda verificar el origen.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Sink {

	const OPTION_DIR = 'auditoria_check_sink_dir';

	/**
	 * Eventos acumulados en esta petición, pendientes de enviar al webhook.
	 */
	private static $pendientes = array();

	/**
	 * Ruta del archivo, memoizada por petición (evita stats repetidos).
	 */
	private static $ruta = null;

	/**
	 * true si el webhook ya falló en esta petición.
	 */
	private static $webhook_caido = false;

	/**
	 * Máximo de eventos acumulados antes de vaciar el buffer del webhook.
	 */
	const LOTE = 200;

	private static function settings() {
		return get_option( 'auditoria_check_settings', array() );
	}

	public static function init() {
		add_action( 'shutdown', array( __CLASS__, 'enviar_pendientes' ), 99 );
	}

	/**
	 * Recibe un evento recién registrado y lo replica a los destinos activos.
	 *
	 * @param array $evento Campos del evento (fecha, usuario, ip, categoria…).
	 */
	public static function registrar( $evento ) {
		$s = self::settings();

		if ( ! empty( $s['sink_file'] ) ) {
			self::escribir_archivo( $evento );
		}

		if ( ! empty( $s['sink_webhook'] ) && ! empty( $s['sink_webhook_url'] ) ) {
			self::$pendientes[] = $evento;
			// Cota: sin esto, una importación masiva acumularía decenas de
			// miles de eventos en memoria y los perdería todos si el proceso
			// muere antes del shutdown.
			if ( count( self::$pendientes ) >= self::LOTE ) {
				self::enviar_pendientes();
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Destino: archivo                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Directorio del archivo de registro. Se crea con un nombre imprevisible
	 * y con las protecciones habituales para que no sea descargable.
	 *
	 * @return string|WP_Error Ruta del directorio.
	 */
	public static function directorio() {
		$nombre = get_option( self::OPTION_DIR, '' );
		if ( ! $nombre ) {
			$nombre = 'auditoria-check-' . wp_generate_password( 20, false, false );
			update_option( self::OPTION_DIR, $nombre, false );
		}

		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return new WP_Error( 'uploads', $uploads['error'] );
		}

		$dir = trailingslashit( $uploads['basedir'] ) . $nombre;

		if ( ! is_dir( $dir ) ) {
			if ( ! wp_mkdir_p( $dir ) ) {
				return new WP_Error( 'mkdir', 'No se pudo crear el directorio del registro externo.' );
			}
		}

		// Protecciones: Apache, listado de directorio y servidores que
		// respetan index.php. En Nginx hay que bloquearlo en la configuración.
		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			// Require va dentro de IfModule: en Apache 2.2 sin mod_authz_core
			// la directiva suelta provoca un 500 en todo el subárbol.
			@file_put_contents( $htaccess, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\nOptions -Indexes\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php\n// Silencio.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		return $dir;
	}

	/**
	 * Ruta del archivo de registro actual.
	 */
	public static function archivo() {
		if ( null !== self::$ruta ) {
			return self::$ruta;
		}

		$dir = self::directorio();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		// Extensión .php con guarda: aunque el servidor sirva el directorio
		// (Nginx ignora .htaccess), la respuesta es una página en blanco.
		self::$ruta = $dir . '/registro.log.php';

		self::migrar_heredado( $dir );

		if ( ! file_exists( self::$ruta ) ) {
			@file_put_contents( self::$ruta, "<?php exit; // Registro de auditoría — no editar.\n", LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		return self::$ruta;
	}

	/**
	 * Protege el registro de versiones anteriores a la 1.17.2.
	 *
	 * Hasta entonces el archivo se llamaba "registro.log", sin extensión .php
	 * y sin guarda: en Apache lo tapa el .htaccess del directorio, pero en
	 * Nginx —que no lo lee— quedaba descargable con solo acertar el nombre, y
	 * contiene IPs, nombres de cuenta y descripciones de cada evento.
	 *
	 * No se borra: el registro es evidencia y sobrevive a propósito. Se
	 * convierte en un rotado con el mismo formato que los demás, de modo que
	 * la propia rotación lo acabe reciclando.
	 */
	private static function migrar_heredado( $dir ) {
		$antiguo = $dir . '/registro.log';
		if ( ! file_exists( $antiguo ) || ! is_file( $antiguo ) ) {
			return;
		}

		$contenido = @file_get_contents( $antiguo ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors
		if ( false === $contenido ) {
			return;
		}

		// Mismo patrón que rotar(): sufijo antes del .php para que la guarda
		// siga siendo lo primero que ejecuta el servidor.
		$destino = $dir . '/registro.log-heredado-' . gmdate( 'Y-m-d-His' ) . '-' . wp_generate_password( 5, false, false ) . '.php';

		$ok = @file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors
			$destino,
			"<?php exit; // Registro de auditoría heredado — no editar.\n" . $contenido,
			LOCK_EX
		);

		if ( false === $ok ) {
			return;
		}

		// Solo se borra el original cuando la copia protegida ya está en disco.
		@unlink( $antiguo ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	/**
	 * Añade una línea al archivo. Formato JSON Lines: un evento por línea,
	 * legible por cualquier herramienta y fácil de concatenar.
	 */
	private static function escribir_archivo( $evento ) {
		$archivo = self::archivo();
		if ( is_wp_error( $archivo ) ) {
			return;
		}

		$linea = wp_json_encode( $evento );
		if ( false === $linea ) {
			self::marcar_error( 'No se pudo serializar un evento (JSON).' );
			return;
		}

		// FILE_APPEND + LOCK_EX: nunca se reescribe lo anterior y dos
		// peticiones simultáneas no se pisan. Silenciado a propósito: el
		// warning de PHP incluiría la ruta completa del registro, y esa ruta
		// es justamente lo que no debe acabar en una página de error.
		$escrito = @file_put_contents( $archivo, $linea . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors

		if ( false === $escrito ) {
			self::marcar_error( 'No se pudo escribir en el archivo de registro (permisos o disco lleno).' );
			return;
		}

		self::limpiar_error();
		self::rotar_si_procede( $archivo );
	}

	/**
	 * Registra que la escritura falla, para que la interfaz no muestre
	 * "Activo" mientras en realidad no se está guardando nada.
	 */
	private static function marcar_error( $mensaje, $destino = 'archivo' ) {
		$errores = (array) get_option( 'auditoria_check_sink_error', array() );
		if ( ! is_array( $errores ) ) {
			$errores = array();
		}
		$errores[ $destino ] = $mensaje;
		update_option( 'auditoria_check_sink_error', $errores, false );
	}

	private static function limpiar_error( $destino = 'archivo' ) {
		$errores = get_option( 'auditoria_check_sink_error', array() );
		if ( is_array( $errores ) && isset( $errores[ $destino ] ) ) {
			unset( $errores[ $destino ] );
			if ( $errores ) {
				update_option( 'auditoria_check_sink_error', $errores, false );
			} else {
				delete_option( 'auditoria_check_sink_error' );
			}
		}
	}

	/**
	 * Error registrado para un destino concreto ('' si no hay).
	 */
	private static function error_de( $destino ) {
		$errores = get_option( 'auditoria_check_sink_error', array() );
		return ( is_array( $errores ) && isset( $errores[ $destino ] ) ) ? $errores[ $destino ] : '';
	}

	/**
	 * Rota el archivo al superar 8 MB para que no crezca sin límite.
	 * Los rotados se conservan: son precisamente el histórico que interesa.
	 */
	private static function rotar_si_procede( $archivo ) {
		clearstatcache( true, $archivo );
		if ( ! file_exists( $archivo ) || filesize( $archivo ) < 8 * MB_IN_BYTES ) {
			return;
		}

		// El sufijo va ANTES de .php: si quedara al final, el archivo rotado
		// dejaría de pasar por el intérprete y el histórico completo se
		// serviría en claro en servidores que ignoran .htaccess.
		$destino = preg_replace( '/\.php$/', '', $archivo )
			. '-' . gmdate( 'Y-m-d-His' ) . '-' . wp_generate_password( 6, false, false ) . '.php';
		if ( ! @rename( $archivo, $destino ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			self::marcar_error( 'El archivo de registro superó los 8 MB y no se pudo rotar.' );
			return;
		}
		self::$ruta = null;
	}

	/**
	 * Información del archivo para mostrar en la interfaz.
	 */
	public static function estado_archivo() {
		$archivo = self::archivo();
		if ( is_wp_error( $archivo ) ) {
			return array( 'ok' => false, 'detalle' => $archivo->get_error_message() );
		}

		$dir      = dirname( $archivo );
		// El patrón sigue al de rotar_si_procede(): "registro.log-FECHA-xxx.php".
		// Buscarlos como "$archivo.*" es el esquema viejo, de cuando el archivo
		// no llevaba .php, y no encontraba ninguno por muchos que hubiera.
		$rotados  = glob( preg_replace( '/\.php$/', '', $archivo ) . '-*.php' );
		$error    = self::error_de( 'archivo' );
		// La escritura real del archivo, no solo la del directorio: un
		// archivo creado por otro usuario del sistema haría fallar cada
		// evento mientras el directorio sigue siendo escribible.
		$escrible = wp_is_writable( $dir ) && ( ! file_exists( $archivo ) || wp_is_writable( $archivo ) );

		return array(
			'ok'       => $escrible && ! $error,
			'ruta'     => $archivo,
			'tamano'   => file_exists( $archivo ) ? size_format( filesize( $archivo ) ) : '0 B',
			'lineas'   => file_exists( $archivo ) ? self::contar_lineas( $archivo ) : 0,
			'rotados'  => is_array( $rotados ) ? count( $rotados ) : 0,
			'detalle'  => $error ? $error : ( $escrible ? '' : 'El archivo o su directorio no tienen permisos de escritura.' ),
		);
	}

	private static function contar_lineas( $archivo ) {
		// Se descuenta la línea de la guarda PHP del principio del archivo.
		$total  = -1;
		$puntero = @fopen( $archivo, 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors
		if ( ! $puntero ) {
			return 0;
		}
		while ( ! feof( $puntero ) ) {
			$total += substr_count( (string) fread( $puntero, 65536 ), "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		fclose( $puntero ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return max( 0, $total );
	}

	/* ------------------------------------------------------------------ */
	/* Destino: webhook                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Envía al final de la petición todos los eventos acumulados, en un solo
	 * POST y sin bloquear: el registro nunca debe ralentizar el sitio.
	 */
	public static function enviar_pendientes() {
		if ( empty( self::$pendientes ) ) {
			return;
		}

		// Si el destino ya falló en esta petición, no se vuelve a intentar:
		// con el webhook caído, 500 lotes × 5 s bloquearían la petición
		// durante minutos.
		if ( self::$webhook_caido ) {
			self::$pendientes = array();
			return;
		}

		$s      = self::settings();
		$url    = isset( $s['sink_webhook_url'] ) ? $s['sink_webhook_url'] : '';
		$eventos = self::$pendientes;
		self::$pendientes = array();

		if ( ! self::url_valida( $url ) ) {
			self::marcar_error( 'La URL del webhook no supera la validación de WordPress (puerto no estándar o destino interno): el lote no se envió.', 'webhook' );
			return;
		}

		$cuerpo = wp_json_encode( array(
			'sitio'   => home_url(),
			'enviado' => current_time( 'mysql' ),
			'eventos' => $eventos,
		) );

		if ( false === $cuerpo ) {
			self::marcar_error( 'No se pudo serializar el lote de eventos para el webhook.', 'webhook' );
			return;
		}

		$cabeceras = array( 'Content-Type' => 'application/json' );

		// Firma HMAC: el receptor puede comprobar que el envío viene de este
		// sitio y que nadie lo alteró por el camino.
		$secreto = Auditoria_Secrets::get( 'sink_webhook_secret' );
		if ( '' !== $secreto ) {
			$cabeceras['X-Auditoria-Signature'] = 'sha256=' . hash_hmac( 'sha256', $cuerpo, $secreto );
		}

		$resp = self::post( $url, $cabeceras, $cuerpo, false );

		if ( is_wp_error( $resp ) ) {
			self::$webhook_caido = true;
			self::marcar_error( 'El webhook no respondió; los eventos siguientes de esta petición no se enviaron.', 'webhook' );
		}
	}

	/**
	 * POST al webhook, con los permisos de destino interno si procede.
	 */
	private static function post( $url, $cabeceras, $cuerpo, $bloqueante = true ) {
		$interno = apply_filters( 'auditoria_check_permitir_destino_interno', false );
		if ( $interno ) {
			self::abrir_permisos();
		}

		try {
			return wp_remote_post( $url, array(
				'timeout'  => $bloqueante ? 10 : 5,
				'blocking' => $bloqueante,
				'headers'  => $cabeceras,
				'body'     => $cuerpo,
				// Revalida el destino en cada redirección: sin esto, el
				// receptor podría redirigir a una IP interna y saltarse
				// toda la validación previa.
				'reject_unsafe_urls' => true,
			) );
		} finally {
			if ( $interno ) {
				self::cerrar_permisos();
			}
		}
	}

	/**
	 * Valida la URL del webhook.
	 *
	 * WordPress rechaza por defecto los destinos en redes internas (defensa
	 * frente a SSRF). Para un recolector de logs en la propia red eso es un
	 * destino legítimo, así que puede permitirse de forma explícita:
	 *
	 *   add_filter( 'auditoria_check_permitir_destino_interno', '__return_true' );
	 */
	private static function url_valida( $url ) {
		if ( ! $url ) {
			return false;
		}

		if ( ! apply_filters( 'auditoria_check_permitir_destino_interno', false ) ) {
			return (bool) wp_http_validate_url( $url );
		}

		self::abrir_permisos();
		try {
			return (bool) wp_http_validate_url( $url );
		} finally {
			// finally: si algo lanza en medio, los filtros globales no pueden
			// quedarse activos desactivando la protección SSRF de todo el sitio.
			self::cerrar_permisos();
		}
	}

	/**
	 * Activa temporalmente los permisos para destinos internos. Se usa un
	 * método propio en vez de __return_true: ese identificador lo comparten
	 * todos los plugins y al quitarlo se borraría también el suyo.
	 */
	private static function abrir_permisos() {
		add_filter( 'http_request_host_is_external', array( __CLASS__, 'permitir_externo' ), 99, 3 );
		add_filter( 'http_allowed_safe_ports', array( __CLASS__, 'permitir_puerto' ), 99, 2 );
	}

	private static function cerrar_permisos() {
		remove_filter( 'http_request_host_is_external', array( __CLASS__, 'permitir_externo' ), 99 );
		remove_filter( 'http_allowed_safe_ports', array( __CLASS__, 'permitir_puerto' ), 99 );
	}

	public static function permitir_externo( $es_externo, $host = '', $url = '' ) {
		// Solo para el host del webhook: si no, una redirección a cualquier
		// otro destino interno heredaría el permiso y volvería a abrir la SSRF.
		$s            = self::settings();
		$host_webhook = wp_parse_url( isset( $s['sink_webhook_url'] ) ? $s['sink_webhook_url'] : '', PHP_URL_HOST );

		if ( $host && $host_webhook && strtolower( $host ) === strtolower( $host_webhook ) ) {
			return true;
		}

		return $es_externo;
	}

	/**
	 * Añade el puerto del webhook a los permitidos, y solo para el host del
	 * webhook: de lo contrario una redirección a otro host interno heredaría
	 * el permiso.
	 */
	public static function permitir_puerto( $puertos, $host = '' ) {
		$s   = self::settings();
		$url = isset( $s['sink_webhook_url'] ) ? $s['sink_webhook_url'] : '';

		$host_webhook = wp_parse_url( $url, PHP_URL_HOST );
		if ( $host && $host_webhook && strtolower( $host ) !== strtolower( $host_webhook ) ) {
			return $puertos;
		}

		$p = wp_parse_url( $url, PHP_URL_PORT );
		if ( $p ) {
			$puertos[] = (int) $p;
		}

		return $puertos;
	}

	/**
	 * Envío de prueba, este sí bloqueante para poder informar del resultado.
	 *
	 * @return array {ok: bool, mensaje: string}
	 */
	public static function probar_webhook() {
		$s   = self::settings();
		$url = isset( $s['sink_webhook_url'] ) ? $s['sink_webhook_url'] : '';

		if ( ! $url ) {
			return array( 'ok' => false, 'mensaje' => 'No hay URL de webhook configurada.' );
		}
		if ( ! self::url_valida( $url ) ) {
			return array( 'ok' => false, 'mensaje' => 'La URL del webhook no es válida. WordPress bloquea por seguridad los destinos en redes internas; si el tuyo lo es, permítelo con el filtro auditoria_check_permitir_destino_interno.' );
		}

		$cuerpo = wp_json_encode( array(
			'sitio'   => home_url(),
			'enviado' => current_time( 'mysql' ),
			'prueba'  => true,
			'eventos' => array( array(
				'categoria'   => 'nucleo',
				'accion'      => 'prueba_webhook',
				'descripcion' => 'Envío de prueba desde Auditoría Check.',
			) ),
		) );

		$cabeceras = array( 'Content-Type' => 'application/json' );
		$secreto   = Auditoria_Secrets::get( 'sink_webhook_secret' );
		if ( '' !== $secreto ) {
			$cabeceras['X-Auditoria-Signature'] = 'sha256=' . hash_hmac( 'sha256', $cuerpo, $secreto );
		}

		$resp = self::post( $url, $cabeceras, $cuerpo, true );

		if ( is_wp_error( $resp ) ) {
			return array( 'ok' => false, 'mensaje' => 'El webhook falló: ' . preg_replace( '#https?://\S*#i', '[url]', $resp->get_error_message() ) );
		}

		$codigo = (int) wp_remote_retrieve_response_code( $resp );

		$ok = ( $codigo >= 200 && $codigo < 300 );

		return array(
			'ok'      => $ok,
			'mensaje' => $ok
				? sprintf( 'Webhook respondió correctamente (HTTP %d).', $codigo )
				: sprintf( 'El webhook respondió HTTP %d (se esperaba 2xx).', $codigo ),
		);
	}
}
