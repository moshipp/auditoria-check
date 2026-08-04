<?php
/**
 * Chequeo de vulnerabilidades conocidas contra la API de WPScan
 * (núcleo, plugins y temas). Requiere token de wpscan.com; los resultados
 * se cachean 12 horas para respetar el límite del plan gratuito.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Vulns {

	const API       = 'https://wpscan.com/api/v3/';
	const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Escanea núcleo, plugins y temas.
	 *
	 * @return array {estado: ok|aviso|error|sin_token, total, items, consultados, error}
	 */
	public static function scan() {
		$token = trim( Auditoria_Secrets::get( 'wpscan_token' ) );

		if ( '' === $token ) {
			return array( 'estado' => 'sin_token', 'total' => 0, 'items' => array(), 'consultados' => 0, 'error' => null );
		}

		$items       = array();
		$consultados = 0;
		$error       = null;

		// --- Núcleo ---
		$wp_version = get_bloginfo( 'version' );
		$resp       = self::api_get( 'wordpresses/' . str_replace( '.', '', $wp_version ), $token );

		if ( 401 === $resp['code'] || 403 === $resp['code'] ) {
			return array( 'estado' => 'error', 'total' => 0, 'items' => array(), 'consultados' => 0, 'error' => 'El token de WPScan no es válido o no está autorizado (HTTP ' . $resp['code'] . ').' );
		}
		if ( 429 === $resp['code'] ) {
			return array( 'estado' => 'error', 'total' => 0, 'items' => array(), 'consultados' => 0, 'error' => 'Se alcanzó el límite diario de consultas de la API de WPScan; el chequeo se completará en el próximo reporte.' );
		}

		$consultados++;
		if ( 200 === $resp['code'] && is_array( $resp['body'] ) ) {
			$data = reset( $resp['body'] );
			if ( is_array( $data ) && ! empty( $data['vulnerabilities'] ) ) {
				foreach ( $data['vulnerabilities'] as $v ) {
					$items[] = self::item( 'WordPress', 'núcleo', $wp_version, $v );
				}
			}
		}

		// --- Plugins ---
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( get_plugins() as $file => $plugin ) {
			$slug = ( false !== strpos( $file, '/' ) ) ? dirname( $file ) : basename( $file, '.php' );
			$resp = self::api_get( 'plugins/' . $slug, $token );

			if ( 429 === $resp['code'] ) {
				$error = 'Se alcanzó el límite diario de la API de WPScan; el chequeo quedó incompleto.';
				break;
			}
			$consultados++;

			if ( 200 === $resp['code'] && isset( $resp['body'][ $slug ]['vulnerabilities'] ) ) {
				foreach ( $resp['body'][ $slug ]['vulnerabilities'] as $v ) {
					if ( self::afecta( $plugin['Version'], $v ) ) {
						$items[] = self::item( $plugin['Name'], 'plugin', $plugin['Version'], $v );
					}
				}
			}
		}

		// --- Temas ---
		if ( null === $error ) {
			foreach ( wp_get_themes() as $slug => $theme ) {
				$resp = self::api_get( 'themes/' . $slug, $token );

				if ( 429 === $resp['code'] ) {
					$error = 'Se alcanzó el límite diario de la API de WPScan; el chequeo quedó incompleto.';
					break;
				}
				$consultados++;

				$version = $theme->get( 'Version' );
				if ( 200 === $resp['code'] && isset( $resp['body'][ $slug ]['vulnerabilities'] ) ) {
					foreach ( $resp['body'][ $slug ]['vulnerabilities'] as $v ) {
						if ( self::afecta( $version, $v ) ) {
							$items[] = self::item( $theme->get( 'Name' ), 'tema', $version, $v );
						}
					}
				}
			}
		}

		$estado = 'ok';
		if ( ! empty( $items ) ) {
			$estado = 'aviso';
		} elseif ( null !== $error ) {
			$estado = 'error';
		}

		return array(
			'estado'      => $estado,
			'total'       => count( $items ),
			'items'       => $items,
			'consultados' => $consultados,
			'error'       => $error,
		);
	}

	/**
	 * ¿La vulnerabilidad afecta a la versión instalada?
	 * Afecta si no tiene corrección conocida o si la instalada es anterior al fix.
	 */
	private static function afecta( $version_instalada, $v ) {
		if ( empty( $v['fixed_in'] ) ) {
			return true;
		}
		if ( '' === (string) $version_instalada ) {
			return true;
		}
		return version_compare( $version_instalada, $v['fixed_in'], '<' );
	}

	/**
	 * Normaliza una vulnerabilidad para el reporte.
	 */
	private static function item( $componente, $tipo, $version, $v ) {
		return array(
			'componente'   => $componente,
			'tipo'         => $tipo,
			'version'      => $version,
			'titulo'       => ! empty( $v['title'] ) ? $v['title'] : 'Vulnerabilidad sin título',
			'corregida_en' => ! empty( $v['fixed_in'] ) ? $v['fixed_in'] : 'sin corrección conocida',
		);
	}

	/**
	 * Petición a la API con caché de 12 horas (200 y 404 se cachean;
	 * los errores no, para reintentarlos).
	 *
	 * @return array {code, body}
	 */
	private static function api_get( $endpoint, $token ) {
		$cache_key = 'auditoria_wpscan_' . md5( $endpoint . '|' . $token );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$resp = wp_remote_get( self::API . $endpoint, array(
			'timeout' => 10,
			'headers' => array( 'Authorization' => 'Token token=' . $token ),
		) );

		if ( is_wp_error( $resp ) ) {
			return array( 'code' => 0, 'body' => null );
		}

		$body = json_decode( wp_remote_retrieve_body( $resp ), true );
		$out  = array(
			'code' => (int) wp_remote_retrieve_response_code( $resp ),
			'body' => is_array( $body ) ? $body : null,
		);

		if ( in_array( $out['code'], array( 200, 404 ), true ) ) {
			set_transient( $cache_key, $out, self::CACHE_TTL );
		}

		return $out;
	}
}
