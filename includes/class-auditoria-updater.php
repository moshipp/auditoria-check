<?php
/**
 * Actualizaciones desde GitHub.
 *
 * WordPress solo sabe buscar actualizaciones en wordpress.org. Este plugin no
 * está allí, así que aquí se le enseña a mirar en las "releases" del
 * repositorio: se consulta la última publicada, se compara con la versión
 * instalada y, si hay una más nueva, aparece en Escritorio → Actualizaciones
 * como cualquier otro plugin.
 *
 * Un actualizador es un mecanismo que descarga código y lo ejecuta, así que la
 * procedencia se comprueba en serio: el archivo debe venir de una URL de
 * descarga del repositorio esperado, por HTTPS, y nada más. Si la respuesta no
 * encaja con eso, no se ofrece la actualización.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Updater {

	/**
	 * Repositorio en formato usuario/nombre.
	 */
	const REPO = 'moshipp/auditoria-check';

	/**
	 * Cuánto se recuerda la respuesta de GitHub. WordPress consulta las
	 * actualizaciones a menudo; sin caché se gastaría el límite de peticiones
	 * anónimas de la API (60 por hora) en unas pocas visitas al panel.
	 */
	const CACHE = 6 * HOUR_IN_SECONDS;

	public static function init() {
		add_filter( 'site_transient_update_plugins', array( __CLASS__, 'ofrecer_actualizacion' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'ficha_del_plugin' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'corregir_carpeta' ), 10, 4 );
	}

	/**
	 * Identificador del plugin: "auditoria-check/auditoria-check.php".
	 */
	private static function basename() {
		return plugin_basename( AUDITORIA_CHECK_FILE );
	}

	/**
	 * Última versión publicada en GitHub.
	 *
	 * @return array|false {version, zip, url, fecha, notas} o false si no se
	 *                     pudo obtener o la respuesta no es de fiar.
	 */
	public static function ultima_version( $forzar = false ) {
		if ( ! $forzar ) {
			$cache = get_transient( 'auditoria_check_ultima_version' );
			if ( is_array( $cache ) ) {
				return $cache;
			}
			// El "false" cacheado evita reintentar contra GitHub en cada carga
			// del panel cuando no hay red o el repositorio no responde.
			if ( 'sin-datos' === $cache ) {
				return false;
			}
		}

		$resp = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'auditoria-check/' . AUDITORIA_CHECK_VERSION,
				),
			)
		);

		if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
			set_transient( 'auditoria_check_ultima_version', 'sin-datos', HOUR_IN_SECONDS );
			return false;
		}

		$datos = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $datos ) || empty( $datos['tag_name'] ) ) {
			set_transient( 'auditoria_check_ultima_version', 'sin-datos', HOUR_IN_SECONDS );
			return false;
		}

		// Las etiquetas se publican como "v1.17.2"; la versión es lo que va
		// detrás de la v. Si trae cualquier otra cosa, no se interpreta.
		$version = ltrim( (string) $datos['tag_name'], 'vV' );
		if ( ! preg_match( '/^\d+(\.\d+){1,3}$/', $version ) ) {
			set_transient( 'auditoria_check_ultima_version', 'sin-datos', HOUR_IN_SECONDS );
			return false;
		}

		$zip = self::url_de_descarga( $datos );
		if ( ! $zip ) {
			set_transient( 'auditoria_check_ultima_version', 'sin-datos', HOUR_IN_SECONDS );
			return false;
		}

		$info = array(
			'version' => $version,
			'zip'     => $zip,
			'url'     => 'https://github.com/' . self::REPO . '/releases/tag/' . rawurlencode( (string) $datos['tag_name'] ),
			'fecha'   => isset( $datos['published_at'] ) ? substr( (string) $datos['published_at'], 0, 10 ) : '',
			'notas'   => isset( $datos['body'] ) ? (string) $datos['body'] : '',
		);

		set_transient( 'auditoria_check_ultima_version', $info, self::CACHE );

		return $info;
	}

	/**
	 * Localiza el archivo a descargar y comprueba que venga de donde debe.
	 *
	 * Se exige un adjunto .zip publicado en el propio repositorio. El zipball
	 * automático de GitHub no sirve: nombra la carpeta con el hash del commit,
	 * de modo que al actualizar el plugin cambiaría de directorio y WordPress
	 * lo daría por desaparecido.
	 *
	 * @return string|false URL de descarga, o false si no es de fiar.
	 */
	private static function url_de_descarga( $datos ) {
		if ( empty( $datos['assets'] ) || ! is_array( $datos['assets'] ) ) {
			return false;
		}

		$prefijo = 'https://github.com/' . self::REPO . '/releases/download/';

		foreach ( $datos['assets'] as $asset ) {
			if ( empty( $asset['browser_download_url'] ) ) {
				continue;
			}
			$url = (string) $asset['browser_download_url'];

			// Comparación por prefijo exacto contra el repositorio esperado:
			// sin esto, una respuesta manipulada podría apuntar la descarga a
			// cualquier servidor y el instalador ejecutaría ese código.
			if ( 0 !== strpos( $url, $prefijo ) ) {
				continue;
			}
			if ( '.zip' !== strtolower( substr( $url, -4 ) ) ) {
				continue;
			}

			return $url;
		}

		return false;
	}

	/**
	 * Añade la actualización a la lista que muestra WordPress.
	 */
	public static function ofrecer_actualizacion( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$info = self::ultima_version();
		if ( ! $info ) {
			return $transient;
		}

		$archivo = self::basename();

		if ( version_compare( $info['version'], AUDITORIA_CHECK_VERSION, '<=' ) ) {
			// Al día: se declara explícitamente para que el panel no muestre
			// "actualización disponible" con datos viejos de otra consulta.
			if ( isset( $transient->response[ $archivo ] ) ) {
				unset( $transient->response[ $archivo ] );
			}
			$transient->no_update[ $archivo ] = (object) array(
				'id'          => 'github.com/' . self::REPO,
				'slug'        => dirname( $archivo ),
				'plugin'      => $archivo,
				'new_version' => AUDITORIA_CHECK_VERSION,
				'url'         => 'https://github.com/' . self::REPO,
				'package'     => '',
			);
			return $transient;
		}

		$transient->response[ $archivo ] = (object) array(
			'id'           => 'github.com/' . self::REPO,
			'slug'         => dirname( $archivo ),
			'plugin'       => $archivo,
			'new_version'  => $info['version'],
			'url'          => $info['url'],
			'package'      => $info['zip'],
			'tested'       => '6.7',
			'requires_php' => '7.4',
		);

		return $transient;
	}

	/**
	 * Ficha que se ve al pulsar "Ver detalles de la versión".
	 */
	public static function ficha_del_plugin( $resultado, $accion, $args ) {
		if ( 'plugin_information' !== $accion ) {
			return $resultado;
		}
		if ( empty( $args->slug ) || dirname( self::basename() ) !== $args->slug ) {
			return $resultado;
		}

		$info = self::ultima_version();
		if ( ! $info ) {
			return $resultado;
		}

		return (object) array(
			'name'          => 'Auditoría Check',
			'slug'          => $args->slug,
			'version'       => $info['version'],
			'author'        => '<a href="https://licenciadigital.com.co">Licencia Digital</a>',
			'homepage'      => 'https://github.com/' . self::REPO,
			'requires'      => '5.8',
			'tested'        => '6.7',
			'requires_php'  => '7.4',
			'last_updated'  => $info['fecha'],
			'download_link' => $info['zip'],
			'sections'      => array(
				'description' => 'Registra la actividad administrativa de WordPress y genera reportes del estado del sitio.',
				'changelog'   => $info['notas']
					? wpautop( wp_kses_post( $info['notas'] ) )
					: '<p>Consulta las notas de la versión en GitHub.</p>',
			),
		);
	}

	/**
	 * Asegura que la carpeta descomprimida se llame como el plugin.
	 *
	 * Si el nombre no coincide, WordPress instalaría el plugin en un
	 * directorio nuevo y dejaría el anterior desactivado y huérfano.
	 */
	public static function corregir_carpeta( $source, $remote_source, $upgrader, $extra = array() ) {
		global $wp_filesystem;

		if ( empty( $extra['plugin'] ) || self::basename() !== $extra['plugin'] ) {
			return $source;
		}
		if ( ! $wp_filesystem ) {
			return $source;
		}

		$esperada = trailingslashit( $remote_source ) . dirname( self::basename() );

		if ( untrailingslashit( $source ) === $esperada ) {
			return $source;
		}

		if ( ! $wp_filesystem->move( $source, $esperada, true ) ) {
			return new WP_Error(
				'auditoria_carpeta',
				'No se pudo preparar la carpeta del plugin durante la actualización.'
			);
		}

		return trailingslashit( $esperada );
	}

	/**
	 * Olvida la respuesta cacheada: la siguiente comprobación vuelve a
	 * preguntar a GitHub.
	 */
	public static function limpiar_cache() {
		delete_transient( 'auditoria_check_ultima_version' );
	}
}
