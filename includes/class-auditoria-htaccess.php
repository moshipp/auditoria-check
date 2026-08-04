<?php
/**
 * Diagnóstico y reparación del .htaccess.
 *
 * Cubre los dos problemas que más se ven en un sitio en producción:
 *
 *  - **404 en todas las URLs salvo la portada**: faltan o están corruptas las
 *    reglas de reescritura de WordPress. Es también la causa de que la ruta
 *    de acceso personalizada de este plugin no funcione.
 *  - **Límites de PHP demasiado bajos**: subidas que fallan, importaciones
 *    que se cortan, formularios grandes que pierden campos.
 *
 * Escribir en .htaccess puede dejar el sitio inaccesible con un error 500,
 * así que TODA escritura hace copia de seguridad previa, comprueba el sitio
 * con una petición real y revierte sola si algo se rompe.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Htaccess {

	const MARCA_INICIO = '# BEGIN Auditoría Check';
	const MARCA_FIN    = '# END Auditoría Check';

	/**
	 * Valores recomendados. Son deliberadamente moderados: subirlos más
	 * suele chocar con el límite real del hosting y no aporta nada.
	 */
	public static function recomendados() {
		return array(
			'memory_limit'        => array( 'valor' => '256M', 'bytes' => 256 * MB_IN_BYTES, 'etiqueta' => 'Memoria de PHP' ),
			'upload_max_filesize' => array( 'valor' => '64M',  'bytes' => 64 * MB_IN_BYTES,  'etiqueta' => 'Tamaño máximo de subida' ),
			'post_max_size'       => array( 'valor' => '64M',  'bytes' => 64 * MB_IN_BYTES,  'etiqueta' => 'Tamaño máximo de envío' ),
			'max_execution_time'  => array( 'valor' => '300',  'bytes' => 300,               'etiqueta' => 'Tiempo máximo de ejecución' ),
			'max_input_time'      => array( 'valor' => '300',  'bytes' => 300,               'etiqueta' => 'Tiempo máximo de lectura' ),
			'max_input_vars'      => array( 'valor' => '3000', 'bytes' => 3000,              'etiqueta' => 'Número máximo de campos' ),
		);
	}

	/**
	 * Ruta del .htaccess de la raíz de WordPress.
	 */
	public static function ruta() {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return get_home_path() . '.htaccess';
	}

	/**
	 * ¿El servidor usa .htaccess? Nginx y otros lo ignoran por completo.
	 */
	public static function servidor_soporta() {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';

		foreach ( array( 'apache', 'litespeed', 'lighttpd' ) as $compatible ) {
			if ( false !== strpos( $software, $compatible ) ) {
				return true;
			}
		}

		// Sin cabecera identificable: si el archivo existe, se asume que sirve.
		if ( '' === $software ) {
			return file_exists( self::ruta() );
		}

		return false;
	}

	/**
	 * ¿Se pueden fijar valores de PHP desde .htaccess? Solo con mod_php:
	 * bajo PHP-FPM o CGI, php_value provoca un error 500.
	 */
	public static function admite_php_value() {
		$sapi = strtolower( (string) php_sapi_name() );

		// LiteSpeed honra php_value en .htaccess igual que mod_php.
		return in_array( $sapi, array( 'apache2handler', 'apache', 'litespeed' ), true );
	}

	/**
	 * Diagnóstico completo, para la interfaz y para los reportes.
	 */
	public static function diagnostico() {
		$ruta      = self::ruta();
		$existe    = file_exists( $ruta );
		$contenido = $existe ? (string) @file_get_contents( $ruta ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors

		$d = array(
			'soporta'        => self::servidor_soporta(),
			'servidor'       => isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'desconocido',
			'ruta'           => $ruta,
			'existe'         => $existe,
			'escribible'     => $existe ? wp_is_writable( $ruta ) : wp_is_writable( dirname( $ruta ) ),
			'permalinks'     => (string) get_option( 'permalink_structure' ),
			'reglas_wp'      => ( false !== strpos( $contenido, '# BEGIN WordPress' ) ),
			'bloque_propio'  => ( false !== strpos( $contenido, self::MARCA_INICIO ) ),
			'admite_valores' => self::admite_php_value(),
			// El número de copias no se incluye aquí: consultarlo crearía el
			// directorio del registro externo aunque nadie lo esté usando.
			// Quien lo necesite llama a copias() directamente.
			'limites'        => array(),
		);

		// Comparación de límites actuales frente a los recomendados.
		$reales = function_exists( 'ini_get_all' ) ? ini_get_all( null, true ) : array();

		foreach ( self::recomendados() as $clave => $info ) {
			// wp-admin eleva memory_limit en cada carga del panel, así que
			// ini_get() devolvería el valor elevado y nunca marcaría "bajo".
			// El valor real del servidor está en global_value.
			$actual = ( 'memory_limit' === $clave && isset( $reales[ $clave ]['global_value'] ) )
				? $reales[ $clave ]['global_value']
				: ini_get( $clave );
			$bytes  = self::a_numero( $clave, $actual );

			// Valores que NO son un límite bajo:
			//  -1  = sin límite (memory_limit, max_input_time)
			//   0  = sin límite (max_execution_time en CLI y en algunos SAPI)
			$sin_limite = ( -1 === $bytes )
				|| ( 0 === $bytes && in_array( $clave, array( 'max_execution_time', 'max_input_time', 'post_max_size' ), true ) );

			$bajo = $sin_limite ? false : ( $bytes < $info['bytes'] );

			$d['limites'][ $clave ] = array(
				'etiqueta'    => $info['etiqueta'],
				'actual'      => ( '' === $actual || false === $actual ) ? '(sin definir)' : ( $sin_limite ? $actual . ' (sin límite)' : $actual ),
				'recomendado' => $info['valor'],
				'bajo'        => $bajo,
			);
		}

		$d['reescritura_ok'] = self::comprobar_reescritura();

		return $d;
	}

	/**
	 * ¿Resuelven las URLs bonitas? Se cachea 10 minutos: es una petición
	 * HTTP y el diagnóstico se pinta en cada carga de la pestaña y en cada
	 * reporte.
	 *
	 * @return bool|null null si no se pudo comprobar.
	 */
	public static function comprobar_reescritura() {
		$estructura = (string) get_option( 'permalink_structure' );
		if ( '' === $estructura ) {
			return null;
		}

		$clave    = 'auditoria_check_reescritura';
		$cacheado = get_transient( $clave );
		if ( false !== $cacheado ) {
			return ( 'si' === $cacheado ) ? true : ( ( 'no' === $cacheado ) ? false : null );
		}

		$resp = Auditoria_Health::self_request( home_url( '/ac-sonda-404/' ), array(
			'timeout'     => 8,
			// Con 0 redirecciones, un sitio que fuerza HTTPS devuelve un 301
			// con cuerpo vacío y el diagnóstico daría un falso "no resuelve".
			'redirection' => 3,
		) );

		$resultado = null;
		if ( ! is_wp_error( $resp ) ) {
			$codigo = (int) wp_remote_retrieve_response_code( $resp );
			$cuerpo = wp_remote_retrieve_body( $resp );
			// Si WordPress atendió la petición, responde 404 con su propio
			// HTML. Un 404 del servidor no pasa por WordPress.
			$de_wordpress = ( false !== stripos( $cuerpo, 'wp-content' ) )
				|| ( false !== stripos( $cuerpo, 'wp-includes' ) )
				|| ( false !== stripos( $cuerpo, 'wp-json' ) )
				|| ( false !== stripos( $cuerpo, 'generator" content="WordPress' ) );
			$resultado = ( 404 === $codigo && $de_wordpress ) || ( $codigo >= 200 && $codigo < 300 && $de_wordpress );
		}

		set_transient( $clave, ( null === $resultado ) ? 'nd' : ( $resultado ? 'si' : 'no' ), 10 * MINUTE_IN_SECONDS );

		return $resultado;
	}

	/**
	 * Convierte un valor de php.ini a número comparable.
	 */
	private static function a_numero( $clave, $valor ) {
		if ( in_array( $clave, array( 'max_execution_time', 'max_input_time', 'max_input_vars' ), true ) ) {
			return (int) $valor;
		}
		return wp_convert_hr_to_bytes( (string) $valor );
	}

	/* ------------------------------------------------------------------ */
	/* Copias de seguridad                                                 */
	/* ------------------------------------------------------------------ */

	private static function dir_copias() {
		$dir = Auditoria_Sink::directorio();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		return $dir;
	}

	/**
	 * Copias existentes, de la más reciente a la más antigua.
	 */
	public static function copias() {
		$dir = self::dir_copias();
		if ( is_wp_error( $dir ) ) {
			return array();
		}
		$archivos = glob( $dir . '/htaccess-*.bak.php' );
		if ( ! is_array( $archivos ) ) {
			return array();
		}
		rsort( $archivos );
		return $archivos;
	}

	/**
	 * Guarda una copia del .htaccess actual.
	 *
	 * @return string|WP_Error Ruta de la copia.
	 */
	public static function copiar() {
		$ruta = self::ruta();
		$dir  = self::dir_copias();

		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		if ( ! file_exists( $ruta ) ) {
			return new WP_Error( 'sin_archivo', 'No hay .htaccess que copiar.' );
		}

		$destino  = $dir . '/htaccess-' . gmdate( 'Y-m-d-His' ) . '-' . wp_generate_password( 5, false, false ) . '.bak.php';
		$original = @file_get_contents( $ruta ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors

		if ( false === $original ) {
			return new WP_Error( 'lectura', 'No se pudo leer el .htaccess para copiarlo.' );
		}

		// Guarda PHP: la copia vive en uploads y no debe ser descargable.
		$ok = @file_put_contents( $destino, "<?php exit; // Copia de .htaccess — Auditoría Check\n" . $original, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors

		if ( false === $ok ) {
			return new WP_Error( 'copia', 'No se pudo escribir la copia de seguridad.' );
		}

		// Se conservan las 20 más recientes: sin poda crecerían sin límite.
		$copias = self::copias();
		foreach ( array_slice( $copias, 20 ) as $vieja ) {
			@unlink( $vieja ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}

		return $destino;
	}

	/**
	 * Restaura una copia sobre el .htaccess.
	 */
	public static function restaurar( $copia ) {
		$copias = self::copias();
		if ( ! in_array( $copia, $copias, true ) ) {
			return new WP_Error( 'copia', 'La copia indicada no existe.' );
		}

		$bruto = @file_get_contents( $copia ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors
		if ( false === $bruto ) {
			return new WP_Error( 'lectura', 'No se pudo leer la copia de seguridad.' );
		}

		// Quitar la guarda PHP de la primera línea.
		$contenido = preg_replace( '/^<\?php exit;[^\n]*\n/', '', $bruto, 1 );

		// Si la guarda sigue ahí, la copia no tiene el formato esperado:
		// escribirla dejaría "<?php" como primera directiva y Apache
		// devolvería un 500 en todo el sitio.
		if ( 0 === strpos( ltrim( $contenido ), '<?php' ) ) {
			return new WP_Error( 'formato', 'La copia de seguridad no tiene el formato esperado y no se ha restaurado.' );
		}
		if ( '' === trim( $contenido ) ) {
			return new WP_Error( 'vacia', 'La copia de seguridad está vacía: restaurarla borraría las reglas actuales.' );
		}

		// Misma red de seguridad que el resto de escrituras: copia previa,
		// prueba de vida y reversión automática.
		$r = self::escribir_verificando( $contenido );
		if ( is_wp_error( $r ) ) {
			return $r;
		}

		Auditoria_Logger::log( 'ajustes', 'htaccess_restaurado', sprintf(
			'Se restauró una copia de seguridad del .htaccess (%s).',
			basename( $copia )
		) );

		return true;
	}

	/* ------------------------------------------------------------------ */
	/* Escritura segura                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Escribe el .htaccess, comprueba que el sitio sigue en pie y revierte
	 * automáticamente si no lo está.
	 *
	 * @param string $contenido Contenido completo del archivo.
	 * @return true|WP_Error
	 */
	private static function escribir_verificando( $contenido ) {
		$ruta = self::ruta();

		if ( file_exists( $ruta ) && ! wp_is_writable( $ruta ) ) {
			return new WP_Error( 'permisos', 'El archivo .htaccess no tiene permisos de escritura.' );
		}
		if ( ! file_exists( $ruta ) && ! wp_is_writable( dirname( $ruta ) ) ) {
			return new WP_Error( 'permisos', 'El directorio raíz no tiene permisos de escritura.' );
		}

		$previo = null;
		if ( file_exists( $ruta ) ) {
			$previo = @file_get_contents( $ruta ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors
			if ( false === $previo ) {
				// Sin poder leer el original no hay marcha atrás posible.
				return new WP_Error( 'lectura', 'No se pudo leer el .htaccess actual, así que no se ha modificado nada.' );
			}
		}

		if ( null !== $previo ) {
			$copia = self::copiar();
			if ( is_wp_error( $copia ) ) {
				return $copia;
			}
		}

		// ignore_user_abort: si el navegador corta la conexión a mitad, el
		// proceso debe seguir hasta poder revertir; si no, el archivo roto
		// se quedaría escrito para siempre.
		@ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		$escritos = @file_put_contents( $ruta, $contenido, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors
		if ( false === $escritos || strlen( $contenido ) !== $escritos ) {
			// Escritura parcial (disco lleno, cuota): el archivo queda
			// truncado, así que se restaura de inmediato.
			if ( null !== $previo ) {
				@file_put_contents( $ruta, $previo, LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors
			} else {
				@unlink( $ruta ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
			return new WP_Error( 'escritura', 'No se pudo escribir el .htaccess completo (¿disco lleno o sin permisos?). Se restauró el estado anterior.' );
		}

		// Prueba de vida: si el sitio devuelve 500, el .htaccess es inválido
		// para este servidor y hay que deshacer el cambio de inmediato.
		$estado = self::comprobar_sitio();

		if ( true !== $estado ) {
			$revertido = ( null === $previo )
				? @unlink( $ruta ) // phpcs:ignore WordPress.PHP.NoSilencedErrors
				: ( strlen( $previo ) === @file_put_contents( $ruta, $previo, LOCK_EX ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors

			Auditoria_Logger::log( 'ajustes', 'htaccess_revertido', sprintf(
				'Se revirtió automáticamente un cambio en el .htaccess (%s). Reversión %s.',
				$estado,
				$revertido ? 'correcta' : 'FALLIDA'
			) );

			if ( ! $revertido ) {
				return new WP_Error( 'revertido_fallo', sprintf(
					'El sitio dejó de responder (%s) y ADEMÁS no se pudo restaurar el archivo anterior. Restaura el .htaccess por FTP cuanto antes; hay una copia en %s',
					$estado,
					dirname( self::ruta() )
				) );
			}

			return new WP_Error( 'revertido', sprintf(
				'El cambio se revirtió automáticamente porque el sitio dejó de responder correctamente (%s). No se ha modificado nada.',
				$estado
			) );
		}

		return true;
	}

	/**
	 * Petición real a la portada.
	 *
	 * @return true|string true si responde bien; el motivo si no.
	 */
	private static function comprobar_sitio() {
		// 1) La portada: detecta un .htaccess inválido (Apache devuelve 500).
		//    Se añade un parámetro único para saltarse cachés y proxies, que
		//    si no podrían devolver un 200 antiguo con el origen caído.
		$portada = self::pedir( add_query_arg( 'ac-probe', wp_generate_password( 8, false, false ), home_url( '/' ) ) );
		if ( true !== $portada ) {
			return $portada;
		}

		// 2) Una URL profunda: con las reglas de reescritura rotas la portada
		//    sigue respondiendo, así que comprobar solo eso sería ciego
		//    precisamente al fallo que este módulo existe para arreglar.
		if ( get_option( 'permalink_structure' ) ) {
			$profunda = self::pedir( home_url( '/ac-probe-' . wp_generate_password( 8, false, false ) . '/' ) );
			if ( true !== $profunda ) {
				return 'las URLs internas dejaron de resolver (' . $profunda . ')';
			}
		}

		return true;
	}

	/**
	 * Petición de comprobación. Un 404 es una respuesta válida (la URL de
	 * sonda no existe); lo que descarta el cambio es un error de servidor.
	 *
	 * @return true|string
	 */
	private static function pedir( $url ) {
		// self_request incluye el reintento por 127.0.0.1 con cabecera Host:
		// muchos servidores no se alcanzan a sí mismos por su URL pública
		// (contenedores, proxies, DNS interno distinto), y sin ese reintento
		// la comprobación fallaría siempre y revertiría hasta los cambios
		// correctos.
		$resp = Auditoria_Health::self_request( $url, array(
			'timeout'     => 10,
			'redirection' => 2,
			'headers'     => array( 'Cache-Control' => 'no-cache' ),
		) );

		if ( is_wp_error( $resp ) ) {
			return 'no se pudo conectar para comprobarlo';
		}

		$codigo = (int) wp_remote_retrieve_response_code( $resp );

		// 5xx = el servidor no digiere el archivo. El resto (incluidos 401,
		// 403 y 503 de sitios en mantenimiento o tras autenticación) no
		// significa que el .htaccess esté mal.
		return ( $codigo >= 500 ) ? sprintf( 'HTTP %d', $codigo ) : true;
	}

	/* ------------------------------------------------------------------ */
	/* Acciones                                                            */
	/* ------------------------------------------------------------------ */

    /**
     * Repone las reglas de reescritura de WordPress (soluciona los 404 en
     * todas las URLs salvo la portada).
     */
	public static function reparar_reglas() {
		// WordPress nunca escribe el .htaccess en multisitio a propósito: las
		// reglas de red no las genera mod_rewrite_rules() y sobrescribirlas
		// dejaría sin panel ni recursos a todos los subsitios.
		if ( is_multisite() ) {
			return new WP_Error( 'multisitio', 'En una instalación multisitio las reglas del .htaccess las gestiona la red y no deben regenerarse desde aquí. Consulta Mis sitios → Red → Configuración.' );
		}

		$ruta      = self::ruta();
		$contenido = file_exists( $ruta ) ? (string) @file_get_contents( $ruta ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors

		// Se generan con la propia función del núcleo, para que coincidan
		// exactamente con lo que WordPress espera en esta instalación.
		global $wp_rewrite;
		if ( ! $wp_rewrite instanceof WP_Rewrite ) {
			return new WP_Error( 'sin_rewrite', 'El sistema de enlaces permanentes no está disponible en este momento.' );
		}

		$texto = (string) $wp_rewrite->mod_rewrite_rules();
		if ( '' === trim( $texto ) ) {
			// Sin reglas que escribir: continuar dejaría un bloque vacío y
			// borraría las reglas existentes.
			return new WP_Error( 'sin_reglas', 'WordPress no generó reglas de reescritura (¿enlaces permanentes simples?). No se ha modificado nada.' );
		}

		$reglas = explode( "\n", $texto );

		$nuevo = self::reemplazar_bloque( $contenido, '# BEGIN WordPress', '# END WordPress', $reglas );
		if ( is_wp_error( $nuevo ) ) {
			return $nuevo;
		}

		$r = self::escribir_verificando( $nuevo );
		if ( is_wp_error( $r ) ) {
			return $r;
		}

		Auditoria_Logger::log( 'ajustes', 'htaccess_reglas', 'Se repusieron las reglas de reescritura de WordPress en el .htaccess.' );

		return true;
	}

	/**
	 * Aplica los límites de PHP recomendados.
	 */
	public static function aplicar_limites() {
		if ( ! self::admite_php_value() ) {
			return new WP_Error( 'no_soportado', 'Este servidor no permite fijar valores de PHP desde .htaccess (usa PHP-FPM o CGI). Pídeselos a tu proveedor de alojamiento o edita php.ini.' );
		}

		$ruta      = self::ruta();
		$contenido = file_exists( $ruta ) ? (string) @file_get_contents( $ruta ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors

		$lineas = array( '<IfModule mod_php.c>' );
		foreach ( self::recomendados() as $clave => $info ) {
			$lineas[] = "\tphp_value {$clave} {$info['valor']}";
		}
		$lineas[] = '</IfModule>';

		// El módulo se expone con distinto nombre según la versión de PHP;
		// los IfModule que no casan simplemente se ignoran.
		foreach ( array( 'mod_php7.c', 'mod_php5.c' ) as $modulo ) {
			$lineas[] = '<IfModule ' . $modulo . '>';
			foreach ( self::recomendados() as $clave => $info ) {
				$lineas[] = "\tphp_value {$clave} {$info['valor']}";
			}
			$lineas[] = '</IfModule>';
		}

		$nuevo = self::reemplazar_bloque( $contenido, self::MARCA_INICIO, self::MARCA_FIN, $lineas );
		if ( is_wp_error( $nuevo ) ) {
			return $nuevo;
		}

		$r = self::escribir_verificando( $nuevo );
		if ( is_wp_error( $r ) ) {
			return $r;
		}

		Auditoria_Logger::log( 'ajustes', 'htaccess_limites', 'Se aplicaron los límites de PHP recomendados en el .htaccess.', array(
			'cambios' => array(
				'Límites de PHP' => array( 'antes' => 'los del servidor', 'despues' => 'los recomendados por el plugin' ),
			),
		) );

		return true;
	}

	/**
	 * Quita el bloque del plugin, dejando el resto intacto.
	 */
	public static function quitar_limites() {
		$ruta      = self::ruta();
		$contenido = file_exists( $ruta ) ? (string) @file_get_contents( $ruta ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors

		$nuevo = self::reemplazar_bloque( $contenido, self::MARCA_INICIO, self::MARCA_FIN, array() );
		if ( is_wp_error( $nuevo ) ) {
			return $nuevo;
		}

		$r = self::escribir_verificando( $nuevo );
		if ( is_wp_error( $r ) ) {
			return $r;
		}

		Auditoria_Logger::log( 'ajustes', 'htaccess_limites', 'Se retiraron del .htaccess los límites de PHP del plugin.' );

		return true;
	}

	/**
	 * Sustituye (o añade, o elimina) un bloque delimitado por marcas,
	 * conservando todo lo demás del archivo.
	 */
	private static function reemplazar_bloque( $contenido, $inicio, $fin, $lineas ) {
		$actual = explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $contenido ) );

		$antes   = array();
		$despues = array();
		$estado  = 'antes';

		foreach ( $actual as $linea ) {
			$limpia = trim( $linea );

			// Comparación por línea COMPLETA: con "empieza por" una marca
			// ajena como "# BEGIN WordPress Firewall" casaría con
			// "# BEGIN WordPress" y borraría el bloque de otro plugin.
			if ( 'antes' === $estado && $limpia === $inicio ) {
				$estado = 'dentro';
				continue;
			}
			if ( 'dentro' === $estado ) {
				if ( $limpia === $fin ) {
					$estado = 'despues';
				}
				continue;
			}
			if ( 'antes' === $estado ) {
				$antes[] = $linea;
			} else {
				$despues[] = $linea;
			}
		}

		// Marca de inicio sin cierre: el archivo está corrupto y continuar
		// descartaría todo lo que venga después (reglas de otros plugins,
		// cortafuegos, cabeceras). Es más seguro no tocarlo.
		if ( 'dentro' === $estado ) {
			return new WP_Error( 'bloque_abierto', sprintf(
				'El .htaccess contiene "%s" sin su "%s" correspondiente. No se ha modificado nada: revisa el archivo a mano para no perder las directivas que haya después.',
				$inicio,
				$fin
			) );
		}

		// Un segundo bloque con la misma marca haría que Apache obedeciera al
		// último y el cambio pareciera no surtir efecto.
		foreach ( $despues as $linea ) {
			if ( trim( $linea ) === $inicio ) {
				return new WP_Error( 'bloque_duplicado', sprintf(
					'El .htaccess contiene el bloque "%s" más de una vez. No se ha modificado nada: elimina el duplicado a mano.',
					$inicio
				) );
			}
		}

		$bloque = array();
		if ( $lineas ) {
			$bloque   = array_merge( array( $inicio ), $lineas, array( $fin ) );
		}

		$resultado = array_merge(
			array_filter( $antes, 'strlen' ) ? $antes : array(),
			$bloque,
			$despues
		);

		// Normalizar: sin líneas en blanco repetidas al final.
		$texto = implode( "\n", $resultado );
		$texto = preg_replace( "/\n{3,}/", "\n\n", $texto );

		return rtrim( $texto ) . "\n";
	}

	/* ------------------------------------------------------------------ */
	/* Chequeos para el reporte                                            */
	/* ------------------------------------------------------------------ */

	public static function hardening_checks() {
		$d      = self::diagnostico();
		$checks = array();

		if ( $d['permalinks'] ) {
			if ( false === $d['reescritura_ok'] ) {
				$checks[] = array(
					'chequeo' => 'Reglas de reescritura',
					'estado'  => 'aviso',
					'detalle' => 'Las URLs bonitas no están resolviendo: es la causa habitual de que todo el sitio devuelva 404 salvo la portada. Repáralo en la pestaña Seguridad.',
				);
			} elseif ( true === $d['reescritura_ok'] ) {
				$checks[] = array(
					'chequeo' => 'Reglas de reescritura',
					'estado'  => 'ok',
					'detalle' => 'Las URLs internas resuelven correctamente.',
				);
			}
		}

		$bajos = array();
		foreach ( $d['limites'] as $info ) {
			if ( $info['bajo'] ) {
				$bajos[] = sprintf( '%s (%s, recomendado %s)', $info['etiqueta'], $info['actual'], $info['recomendado'] );
			}
		}
		$checks[] = array(
			'chequeo' => 'Límites de PHP',
			'estado'  => $bajos ? 'aviso' : 'ok',
			'detalle' => $bajos
				? 'Por debajo de lo recomendado: ' . implode( '; ', $bajos ) . '.'
				: 'Memoria, subidas y tiempos de ejecución están en valores adecuados.',
		);

		return $checks;
	}
}
