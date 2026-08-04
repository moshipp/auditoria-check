<?php
/**
 * Interfaz de administración: menú, pestañas (Log, Reportes, Ajustes)
 * y manejo de acciones (generar reporte, descargas, guardar ajustes).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Admin {

	const CAPABILITY = 'manage_options';
	const SLUG       = 'auditoria-check';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );
	}

	public static function register_menu() {
		add_menu_page(
			'Auditoría Check',
			'Auditoría Check',
			self::CAPABILITY,
			self::SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-clipboard',
			80
		);
	}

	public static function enqueue_assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'auditoria-check-admin', AUDITORIA_CHECK_URL . 'assets/css/admin.css', array(), AUDITORIA_CHECK_VERSION );
		wp_enqueue_script( 'auditoria-check-admin', AUDITORIA_CHECK_URL . 'assets/js/admin.js', array(), AUDITORIA_CHECK_VERSION, true );
	}

	/**
	 * Acciones POST/GET: generar reporte, descargas, guardar ajustes.
	 */
	public static function handle_actions() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// Generar reporte manual.
		if ( isset( $_POST['auditoria_generar_reporte'] ) && check_admin_referer( 'auditoria_generar_reporte' ) ) {
			$periodo = ( isset( $_POST['periodo'] ) && 'mensual' === $_POST['periodo'] ) ? 'mensual' : 'semanal';
			$id      = Auditoria_Reports::generate( $periodo, 'manual' );
			wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'reportes', 'ver' => $id, 'generado' => 1 ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Descargar un reporte como archivo HTML.
		if ( isset( $_GET['auditoria_descargar'] ) && check_admin_referer( 'auditoria_descargar_reporte' ) ) {
			Auditoria_Reports::download_html( (int) $_GET['auditoria_descargar'] );
		}

		// Exportar CSV del log.
		if ( isset( $_GET['auditoria_exportar'] ) && check_admin_referer( 'auditoria_exportar_csv' ) ) {
			Auditoria_Reports::export_csv( self::current_filters() );
		}

		// Limpiar el log.
		if ( isset( $_POST['auditoria_limpiar_log'] ) && check_admin_referer( 'auditoria_limpiar_log' ) ) {
			$modo = isset( $_POST['modo_limpieza'] ) ? sanitize_key( $_POST['modo_limpieza'] ) : '';
			if ( ! in_array( $modo, array( 'antiguedad', 'filtro', 'todo', 'fallidos' ), true ) ) {
				wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'log' ), admin_url( 'admin.php' ) ) );
				exit;
			}

			$eliminados = 0;
			$detalle    = '';
			$criterio   = array();

			if ( 'antiguedad' === $modo ) {
				$dias = isset( $_POST['limpiar_dias'] ) ? max( 1, (int) $_POST['limpiar_dias'] ) : 30;
				$eliminados = Auditoria_DB::purge_old_entries( $dias );
				$detalle    = sprintf( 'entradas anteriores a %d días', $dias );
				$criterio   = array( 'Antigüedad' => array( 'antes' => 'todo el historial', 'despues' => 'solo los últimos ' . $dias . ' días' ) );

			} elseif ( 'fallidos' === $modo ) {
				$eliminados = Auditoria_DB::delete_por_accion( 'intento_fallido' );
				$detalle    = 'intentos de sesión fallidos';
				$criterio   = array( 'Acción' => array( 'antes' => 'intento_fallido', 'despues' => 'eliminados' ) );

			} elseif ( 'filtro' === $modo ) {
				$filtros = self::current_filters();
				unset( $filtros['pagina'] );
				if ( ! array_filter( $filtros ) ) {
					// Sin filtros activos equivaldría a borrar todo: se exige el modo explícito.
					wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'log', 'sin_filtros' => 1 ), admin_url( 'admin.php' ) ) );
					exit;
				}
				$eliminados = Auditoria_DB::delete_log( $filtros );
				$detalle    = 'entradas que coinciden con los filtros aplicados';
				// Se guarda el criterio exacto: sin esto no habría forma de
				// saber si se borró ruido o el rastro de una cuenta concreta.
				foreach ( array_filter( $filtros ) as $clave => $valor ) {
					$criterio[ ucfirst( $clave ) ] = array( 'antes' => (string) $valor, 'despues' => 'eliminado' );
				}

			} elseif ( 'todo' === $modo ) {
				$confirmacion = isset( $_POST['confirmacion'] ) ? strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['confirmacion'] ) ) ) ) : '';
				if ( 'BORRAR' !== $confirmacion ) {
					wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'log', 'sin_confirmar' => 1 ), admin_url( 'admin.php' ) ) );
					exit;
				}
				$eliminados = Auditoria_DB::delete_log();
				$detalle    = 'todas las entradas';
				$criterio   = array( 'Alcance' => array( 'antes' => 'log completo', 'despues' => 'vaciado' ) );

				if ( ! empty( $_POST['borrar_reportes'] ) ) {
					$reportes = Auditoria_DB::delete_reports();
					$detalle .= sprintf( ' y %d reporte(s) guardado(s)', $reportes );
				}
			}

			// Dejar constancia de la limpieza (primera entrada del log nuevo).
			Auditoria_Logger::log( 'nucleo', 'log_limpiado', sprintf(
				'Se limpió el log de auditoría: %s (%s registros eliminados).',
				$detalle,
				number_format_i18n( $eliminados )
			), array( 'cambios' => $criterio ) );

			wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'log', 'limpiado' => (int) $eliminados ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Guardar ajustes. La alerta de prueba vive en la pestaña Seguridad:
		// capturarla aquí la validaría contra el nonce equivocado.
		if ( isset( $_POST['auditoria_guardar_ajustes'] ) && check_admin_referer( 'auditoria_guardar_ajustes' ) ) {
			$eventos_validos = array( 'usuarios', 'sesiones', 'plugins', 'temas', 'contenido', 'comentarios', 'medios', 'ajustes', 'nucleo', 'menus_widgets', 'woocommerce' );
			$eventos_post = isset( $_POST['eventos_activos'] ) ? array_filter( (array) $_POST['eventos_activos'], 'is_scalar' ) : array();
			$eventos      = array_intersect( array_map( 'sanitize_key', $eventos_post ), $eventos_validos );

			$modo = isset( $_POST['reporte_automatico'] ) ? sanitize_text_field( wp_unslash( $_POST['reporte_automatico'] ) ) : 'manual';
			if ( ! in_array( $modo, array( 'manual', 'semanal', 'mensual' ), true ) ) {
				$modo = 'manual';
			}

			$previos_ajustes = (array) get_option( 'auditoria_check_settings', array() );

			$settings = array(
				'retencion_dias'     => isset( $_POST['retencion_dias'] ) ? max( 0, (int) $_POST['retencion_dias'] ) : 90,
				'reporte_automatico' => $modo,
				'email_reporte'      => isset( $_POST['email_reporte'] ) ? sanitize_email( wp_unslash( $_POST['email_reporte'] ) ) : '',
				'enviar_email'       => isset( $_POST['enviar_email'] ) ? 1 : 0,
				'eventos_activos'    => array_values( $eventos ),
			);

			// Merge para preservar las claves de la pestaña Seguridad.
			update_option( 'auditoria_check_settings', array_merge( (array) get_option( 'auditoria_check_settings', array() ), $settings ) );
			Auditoria_Cron::schedule_events();

			// Detalle de lo que cambió: apagar el registro de eventos, las
			// alertas o la retención son acciones que deben quedar trazadas.
			$cambios_ajustes = array();
			$comparables = array(
				'eventos_activos'    => 'Eventos registrados',
				'retencion_dias'     => 'Retención (días)',
				'reporte_automatico' => 'Reporte automático',
			);
			foreach ( $comparables as $clave => $etiqueta ) {
				$antes   = isset( $previos_ajustes[ $clave ] ) ? $previos_ajustes[ $clave ] : '';
				$despues = $settings[ $clave ];
				if ( is_array( $antes ) ) {
					$antes = implode( ', ', $antes );
				}
				if ( is_array( $despues ) ) {
					$despues = implode( ', ', $despues );
				}
				if ( (string) $antes !== (string) $despues ) {
					$cambios_ajustes[ $etiqueta ] = array(
						'antes'   => ( '' === (string) $antes ) ? '(ninguno)' : (string) $antes,
						'despues' => ( '' === (string) $despues ) ? '(ninguno)' : (string) $despues,
					);
				}
			}

			Auditoria_Logger::log(
				'ajustes',
				'ajustes_auditoria',
				$cambios_ajustes
					? 'Se modificaron los ajustes de Auditoría Check: ' . strtolower( implode( ', ', array_keys( $cambios_ajustes ) ) ) . '.'
					: 'Se guardaron los ajustes de Auditoría Check (sin cambios).',
				$cambios_ajustes ? array( 'cambios' => $cambios_ajustes ) : array()
			);

			wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'ajustes', 'guardado' => 1 ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Cerrar sesiones.
		if ( isset( $_POST['auditoria_cerrar_sesion'] ) && check_admin_referer( 'auditoria_sesiones' ) ) {
			$valor = wp_unslash( $_POST['auditoria_cerrar_sesion'] );
			$n     = 0;
			// Formato "idUsuario:hashDeSesión": se cierra esa sesión, no todas
			// las del usuario (evita autoexpulsarse con varios dispositivos).
			if ( is_scalar( $valor ) && false !== strpos( (string) $valor, ':' ) ) {
				list( $uid, $hash ) = explode( ':', (string) $valor, 2 );
				$hash = strtolower( trim( $hash ) );
				if ( ! preg_match( '/^[a-f0-9]{40,64}$/', $hash ) ) {
					$hash = '';
				}
				$n    = Auditoria_Sessions::cerrar_sesion( (int) $uid, $hash ) ? 1 : 0;
			}
			wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'sesiones', 'cerradas' => $n ), admin_url( 'admin.php' ) ) );
			exit;
		}
		if ( isset( $_POST['auditoria_cerrar_usuario'] ) && check_admin_referer( 'auditoria_sesiones' ) ) {
			$valor = wp_unslash( $_POST['auditoria_cerrar_usuario'] );
			$n     = is_scalar( $valor ) ? Auditoria_Sessions::cerrar_usuario( (int) $valor ) : 0;
			wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'sesiones', 'cerradas' => $n ), admin_url( 'admin.php' ) ) );
			exit;
		}
		if ( isset( $_POST['auditoria_cerrar_todas'] ) && check_admin_referer( 'auditoria_sesiones' ) ) {
			$n = Auditoria_Sessions::cerrar_todas_menos_la_mia();
			wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'sesiones', 'cerradas' => $n ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Acciones sobre el .htaccess.
		if ( isset( $_POST['auditoria_htaccess'] ) && check_admin_referer( 'auditoria_htaccess' ) ) {
			$valor  = wp_unslash( $_POST['auditoria_htaccess'] );
			$accion = is_scalar( $valor ) ? sanitize_key( $valor ) : '';
			$r      = null;

			if ( 'reglas' === $accion ) {
				$r = Auditoria_Htaccess::reparar_reglas();
			} elseif ( 'limites' === $accion ) {
				$r = Auditoria_Htaccess::aplicar_limites();
			} elseif ( 'quitar' === $accion ) {
				$r = Auditoria_Htaccess::quitar_limites();
			} elseif ( 'restaurar' === $accion && ! empty( $_POST['copia'] ) ) {
				$copia = sanitize_text_field( wp_unslash( $_POST['copia'] ) );
				$r     = Auditoria_Htaccess::restaurar( $copia );
			}

			$args = array( 'page' => self::SLUG, 'tab' => 'seguridad' );
			if ( null === $r ) {
				// Acción desconocida o restauración sin copia seleccionada.
				set_transient( 'auditoria_check_htaccess_resultado', array( 'ok' => false, 'mensaje' => 'No se indicó ninguna acción válida sobre el .htaccess.' ), MINUTE_IN_SECONDS );
			} elseif ( is_wp_error( $r ) ) {
				set_transient( 'auditoria_check_htaccess_resultado', array( 'ok' => false, 'mensaje' => $r->get_error_message() ), MINUTE_IN_SECONDS );
			} elseif ( true === $r ) {
				set_transient( 'auditoria_check_htaccess_resultado', array( 'ok' => true, 'mensaje' => 'Se aplicó el cambio en el .htaccess y el sitio sigue respondiendo correctamente.' ), MINUTE_IN_SECONDS );
			}
			$args['htaccess'] = 1;

			wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
			exit;
		}

		// Guardar ajustes de seguridad (con o sin envío de alerta de prueba).
		$guardar_seg   = isset( $_POST['auditoria_guardar_seguridad'] );
		$probar        = isset( $_POST['auditoria_probar_alertas'] );
		$probar_webhook = isset( $_POST['auditoria_probar_webhook'] );
		if ( ( $guardar_seg || $probar || $probar_webhook ) && check_admin_referer( 'auditoria_guardar_seguridad' ) ) {
			$previos = (array) get_option( 'auditoria_check_settings', array() );

			$slug          = isset( $_POST['login_slug'] ) ? sanitize_title( wp_unslash( $_POST['login_slug'] ) ) : '';
			$slug_invalido = ( '' !== $slug && in_array( $slug, Auditoria_Security::$reserved_slugs, true ) );

			// Sin reglas de reescritura la ruta nueva no resolvería y el bloqueo
			// de wp-login.php dejaría el sitio sin acceso: se descarta SOLO la
			// ruta, no el resto del formulario (tokens, alertas, ajustes de la
			// tienda), que el usuario puede haber rellenado en el mismo envío.
			$sin_permalinks = ( '' !== $slug && ! get_option( 'permalink_structure' ) );
			if ( $sin_permalinks ) {
				$slug = isset( $previos['login_slug'] ) ? $previos['login_slug'] : '';
			}
			if ( $slug_invalido ) {
				$slug = isset( $previos['login_slug'] ) ? $previos['login_slug'] : '';
			}

			$reglas_validas = array_keys( Auditoria_Alerts::rules() );
			$reglas_post    = isset( $_POST['alertas_activas'] ) ? array_filter( (array) $_POST['alertas_activas'], 'is_scalar' ) : array();
			$reglas         = array_intersect( array_map( 'sanitize_key', $reglas_post ), $reglas_validas );

			$nuevos = array(
				'login_slug'         => $slug,
				'turnstile_on'       => isset( $_POST['turnstile_on'] ) ? 1 : 0,
				'turnstile_site_key' => isset( $_POST['turnstile_site_key'] ) ? sanitize_text_field( wp_unslash( $_POST['turnstile_site_key'] ) ) : '',
				'xmlrpc_off'         => isset( $_POST['xmlrpc_off'] ) ? 1 : 0,
				// Endurecimiento (requisitos básicos).
				'rest_users_off'     => isset( $_POST['rest_users_off'] ) ? 1 : 0,
				'author_enum_off'    => isset( $_POST['author_enum_off'] ) ? 1 : 0,
				'hide_wp_version'    => isset( $_POST['hide_wp_version'] ) ? 1 : 0,
				'security_headers'   => isset( $_POST['security_headers'] ) ? 1 : 0,
				// Vigilancia: alertas de eventos críticos.
				'alertas_activas'    => array_values( $reglas ),
				'umbral_fallidos'    => isset( $_POST['umbral_fallidos'] ) ? max( 2, (int) $_POST['umbral_fallidos'] ) : 5,
				'alerta_email'       => isset( $_POST['alerta_email'] ) ? 1 : 0,
				'alerta_email_dest'  => isset( $_POST['alerta_email_dest'] ) ? sanitize_email( wp_unslash( $_POST['alerta_email_dest'] ) ) : '',
				'alerta_telegram'    => isset( $_POST['alerta_telegram'] ) ? 1 : 0,
				'telegram_chat_id'   => isset( $_POST['telegram_chat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['telegram_chat_id'] ) ) : '',
			);

			$nuevos['sink_file']        = isset( $_POST['sink_file'] ) ? 1 : 0;
			$nuevos['sink_webhook']     = isset( $_POST['sink_webhook'] ) ? 1 : 0;
			$nuevos['sink_webhook_url'] = isset( $_POST['sink_webhook_url'] ) ? esc_url_raw( wp_unslash( $_POST['sink_webhook_url'] ) ) : '';

			// La tarjeta de la tienda solo se pinta si WooCommerce está activo.
			// Sin esta guarda, guardar con el plugin desactivado pondría los
			// cinco ajustes a 0 y la tienda quedaría desprotegida en silencio
			// al reactivarlo.
			if ( class_exists( 'WooCommerce' ) ) {
				$nuevos['woo_captcha']      = isset( $_POST['woo_captcha'] ) ? 1 : 0;
				$nuevos['woo_rest_off']     = isset( $_POST['woo_rest_off'] ) ? 1 : 0;
				$nuevos['woo_hide_version'] = isset( $_POST['woo_hide_version'] ) ? 1 : 0;
				$nuevos['woo_card_testing'] = isset( $_POST['woo_card_testing'] ) ? 1 : 0;
				$nuevos['woo_umbral_pagos'] = isset( $_POST['woo_umbral_pagos'] ) ? max( 2, (int) $_POST['woo_umbral_pagos'] ) : 4;
				// Igual que arriba: la casilla de conservar reseñas solo se
				// pinta con la tienda activa, y su ausencia no debe leerse
				// como "cerrar también las reseñas".
				$nuevos['comentarios_resenas'] = isset( $_POST['comentarios_resenas'] ) ? 1 : 0;
			}

			// --- Comentarios ---
			$nuevos['comentarios_off']       = isset( $_POST['comentarios_off'] ) ? 1 : 0;
			$nuevos['comentarios_captcha']   = isset( $_POST['comentarios_captcha'] ) ? 1 : 0;
			$nuevos['comentarios_pings_off'] = isset( $_POST['comentarios_pings_off'] ) ? 1 : 0;
			$nuevos['comentarios_sin_web']   = isset( $_POST['comentarios_sin_web'] ) ? 1 : 0;

			// La cifra solo cuenta si su casilla está marcada: así se conserva
			// el número escrito al desactivar la opción y volver a activarla.
			$nuevos['comentarios_limite'] = isset( $_POST['comentarios_limite_on'] )
				? min( 100, max( 1, (int) ( $_POST['comentarios_limite'] ?? 5 ) ) )
				: 0;
			$nuevos['comentarios_cerrar_dias'] = isset( $_POST['comentarios_cerrar_on'] )
				? max( 1, (int) ( $_POST['comentarios_cerrar_dias'] ?? 60 ) )
				: 0;

			update_option( 'auditoria_check_settings', array_merge( $previos, $nuevos ) );

			// Los secretos van a su propia opción (sin autoload). Un campo
			// vacío conserva el valor anterior; la casilla lo vacía.
			$borrar = array();
			foreach ( array( 'turnstile_secret', 'telegram_token', 'wpscan_token', 'sink_webhook_secret' ) as $clave ) {
				if ( ! empty( $_POST[ 'borrar_' . $clave ] ) ) {
					$borrar[] = $clave;
				}
			}
			Auditoria_Secrets::save( array(
				'turnstile_secret' => sanitize_text_field( wp_unslash( $_POST['turnstile_secret'] ?? '' ) ),
				'telegram_token'   => sanitize_text_field( wp_unslash( $_POST['telegram_token'] ?? '' ) ),
				'wpscan_token'     => sanitize_text_field( wp_unslash( $_POST['wpscan_token'] ?? '' ) ),
				'sink_webhook_secret' => sanitize_text_field( wp_unslash( $_POST['sink_webhook_secret'] ?? '' ) ),
			), $borrar );

			// Registrar el antes → después de lo que cambió.
			$cambios = array();
			$slug_previo = isset( $previos['login_slug'] ) ? $previos['login_slug'] : '';
			if ( $slug_previo !== $nuevos['login_slug'] ) {
				$cambios['Ruta de acceso'] = array(
					'antes'   => $slug_previo ? '/' . $slug_previo : 'wp-login.php (por defecto)',
					'despues' => $nuevos['login_slug'] ? '/' . $nuevos['login_slug'] : 'wp-login.php (por defecto)',
				);
			}
			if ( (int) ( isset( $previos['turnstile_on'] ) ? $previos['turnstile_on'] : 0 ) !== $nuevos['turnstile_on'] ) {
				$cambios['Captcha Turnstile'] = array(
					'antes'   => empty( $previos['turnstile_on'] ) ? 'desactivado' : 'activado',
					'despues' => $nuevos['turnstile_on'] ? 'activado' : 'desactivado',
				);
			}
			if ( (int) ( isset( $previos['xmlrpc_off'] ) ? $previos['xmlrpc_off'] : 0 ) !== $nuevos['xmlrpc_off'] ) {
				$cambios['XML-RPC'] = array(
					'antes'   => empty( $previos['xmlrpc_off'] ) ? 'activo' : 'bloqueado',
					'despues' => $nuevos['xmlrpc_off'] ? 'bloqueado' : 'activo',
				);
			}
			$toggles = array(
				'sink_file'        => array( 'Copia del log en archivo', 'activa', 'inactiva' ),
				'sink_webhook'     => array( 'Copia del log a webhook', 'activa', 'inactiva' ),
				'alerta_email'     => array( 'Alertas por correo', 'activadas', 'desactivadas' ),
				'alerta_telegram'  => array( 'Alertas por Telegram', 'activadas', 'desactivadas' ),
				'woo_captcha'      => array( 'WooCommerce: captcha en Mi cuenta', 'activo', 'inactivo' ),
				'woo_rest_off'     => array( 'WooCommerce: API REST restringida', 'sí', 'no' ),
				'woo_hide_version' => array( 'WooCommerce: versión oculta', 'sí', 'no' ),
				'woo_card_testing' => array( 'WooCommerce: detección de card testing', 'activa', 'inactiva' ),
				'rest_users_off'   => array( 'Listado de usuarios por API REST', 'bloqueado', 'público' ),
				'author_enum_off'  => array( 'Enumeración de autores', 'bloqueada', 'permitida' ),
				'hide_wp_version'  => array( 'Versión de WordPress', 'oculta', 'visible' ),
				'security_headers' => array( 'Cabeceras de seguridad', 'activadas', 'desactivadas' ),
			);
			foreach ( $toggles as $clave => $info ) {
				if ( ! array_key_exists( $clave, $nuevos ) ) {
					continue;
				}
				$antes = (int) ( isset( $previos[ $clave ] ) ? $previos[ $clave ] : 0 );
				if ( $antes !== $nuevos[ $clave ] ) {
					$cambios[ $info[0] ] = array(
						'antes'   => $antes ? $info[1] : $info[2],
						'despues' => $nuevos[ $clave ] ? $info[1] : $info[2],
					);
				}
			}
			$url_antes = isset( $previos['sink_webhook_url'] ) ? $previos['sink_webhook_url'] : '';
			if ( $url_antes !== $nuevos['sink_webhook_url'] ) {
				$cambios['Destino del registro externo'] = array(
					'antes'   => $url_antes ? $url_antes : '(ninguno)',
					'despues' => $nuevos['sink_webhook_url'] ? $nuevos['sink_webhook_url'] : '(ninguno)',
				);
			}

			$umbral_antes = (int) ( isset( $previos['umbral_fallidos'] ) ? $previos['umbral_fallidos'] : 5 );
			if ( $umbral_antes !== $nuevos['umbral_fallidos'] ) {
				$cambios['Umbral de intentos fallidos'] = array(
					'antes'   => (string) $umbral_antes,
					'despues' => (string) $nuevos['umbral_fallidos'],
				);
			}

			// Apagar las alertas críticas debe quedar trazado igual que el resto.
			$alertas_antes   = isset( $previos['alertas_activas'] ) ? (array) $previos['alertas_activas'] : array();
			$alertas_despues = $nuevos['alertas_activas'];
			if ( implode( ',', $alertas_antes ) !== implode( ',', $alertas_despues ) ) {
				$cambios['Alertas activas'] = array(
					'antes'   => $alertas_antes ? implode( ', ', $alertas_antes ) : '(ninguna)',
					'despues' => $alertas_despues ? implode( ', ', $alertas_despues ) : '(ninguna)',
				);
			}

			if ( $cambios ) {
				Auditoria_Logger::log( 'ajustes', 'ajustes_seguridad', sprintf(
					'Se modificaron los ajustes de seguridad: %s.',
					strtolower( implode( ', ', array_keys( $cambios ) ) )
				), array( 'cambios' => $cambios ) );
			}

			$args = array( 'page' => self::SLUG, 'tab' => 'seguridad', 'guardado' => 1 );
			if ( $slug_invalido ) {
				$args['slug_invalido'] = 1;
			}
			if ( $sin_permalinks ) {
				$args['sin_permalinks'] = 1;
			}
			if ( $probar ) {
				set_transient( 'auditoria_check_prueba_resultado', Auditoria_Alerts::send_test(), MINUTE_IN_SECONDS );
				$args['prueba'] = 1;
			}
			// La prueba corre DESPUÉS de guardar, para que se pruebe la URL
			// que el usuario acaba de escribir y no la anterior.
			if ( $probar_webhook ) {
				set_transient( 'auditoria_check_prueba_resultado', array( Auditoria_Sink::probar_webhook() ), MINUTE_IN_SECONDS );
				$args['prueba'] = 1;
			}
			wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	/**
	 * Filtros actuales del log leídos de la URL.
	 */
	private static function current_filters() {
		return array(
			'categoria'  => isset( $_GET['categoria'] ) ? sanitize_text_field( wp_unslash( $_GET['categoria'] ) ) : '',
			'usuario_id' => isset( $_GET['usuario_id'] ) ? (int) $_GET['usuario_id'] : 0,
			'desde'      => isset( $_GET['desde'] ) ? sanitize_text_field( wp_unslash( $_GET['desde'] ) ) : '',
			'hasta'      => isset( $_GET['hasta'] ) ? sanitize_text_field( wp_unslash( $_GET['hasta'] ) ) : '',
			'buscar'     => isset( $_GET['buscar'] ) ? sanitize_text_field( wp_unslash( $_GET['buscar'] ) ) : '',
			'pagina'     => isset( $_GET['pagina'] ) ? max( 1, (int) $_GET['pagina'] ) : 1,
		);
	}

	/**
	 * URL de descarga de un reporte (con nonce).
	 */
	private static function download_url( $report_id ) {
		return wp_nonce_url(
			add_query_arg( array( 'page' => self::SLUG, 'tab' => 'reportes', 'auditoria_descargar' => (int) $report_id ), admin_url( 'admin.php' ) ),
			'auditoria_descargar_reporte'
		);
	}

	/**
	 * Aviso de éxito.
	 */
	private static function notice( $texto ) {
		echo '<div class="ac-notice"><span class="dashicons dashicons-yes-alt"></span> ' . esc_html( $texto ) . '</div>';
	}

	/**
	 * Página principal con pestañas.
	 */
	public static function render_page() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'log';
		if ( ! in_array( $tab, array( 'log', 'reportes', 'sesiones', 'seguridad', 'ajustes' ), true ) ) {
			$tab = 'log';
		}

		$base = admin_url( 'admin.php?page=' . self::SLUG );

		// [etiqueta, dashicon, sufijo que se oculta en móvil]
		$tabs = array(
			'log'       => array( 'Log', 'list-view', ' de auditoría' ),
			'reportes'  => array( 'Reportes', 'analytics', '' ),
			'sesiones'  => array( 'Sesiones', 'admin-users', '' ),
			'seguridad' => array( 'Seguridad', 'shield', '' ),
			'ajustes'   => array( 'Ajustes', 'admin-generic', '' ),
		);
		?>
		<div class="wrap ac-wrap">
			<div class="ac-header">
				<div class="ac-header-icon"><span class="dashicons dashicons-clipboard"></span></div>
				<div>
					<h1>Auditoría Check</h1>
					<p class="ac-subtitle">Registro de actividad administrativa y reportes de estado del sitio</p>
				</div>
			</div>

			<nav class="ac-tabs">
				<?php foreach ( $tabs as $clave => $info ) : ?>
					<a href="<?php echo esc_url( $base . '&tab=' . $clave ); ?>" class="ac-tab <?php echo $tab === $clave ? 'is-active' : ''; ?>">
						<span class="dashicons dashicons-<?php echo esc_attr( $info[1] ); ?>"></span>
						<span><?php echo esc_html( $info[0] ); ?><?php if ( $info[2] ) : ?><span class="ac-tab-largo"><?php echo esc_html( $info[2] ); ?></span><?php endif; ?></span>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php
			switch ( $tab ) {
				case 'reportes':
					self::render_tab_reportes();
					break;
				case 'sesiones':
					self::render_tab_sesiones();
					break;
				case 'seguridad':
					self::render_tab_seguridad();
					break;
				case 'ajustes':
					self::render_tab_ajustes();
					break;
				default:
					self::render_tab_log();
			}
			?>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Pestaña: Log                                                        */
	/* ------------------------------------------------------------------ */

	private static function render_tab_log() {
		$filters = self::current_filters();
		$filters['por_pagina'] = 25;
		$result = Auditoria_DB::query_log( $filters );
		$stats  = Auditoria_DB::quick_stats();

		$categorias = array(
			''              => 'Todas las categorías',
			'sesiones'      => 'Sesiones',
			'usuarios'      => 'Usuarios',
			'plugins'       => 'Plugins',
			'temas'         => 'Temas',
			'contenido'     => 'Contenido',
			'comentarios'   => 'Comentarios',
			'medios'        => 'Medios',
			'ajustes'       => 'Ajustes',
			'nucleo'        => 'Núcleo',
			'menus_widgets' => 'Menús y widgets',
			'woocommerce'   => 'WooCommerce',
		);

		if ( isset( $_GET['limpiado'] ) ) {
			self::notice( sprintf(
				'Se eliminaron %s registros del log.',
				number_format_i18n( (int) $_GET['limpiado'] )
			) );
		}
		if ( isset( $_GET['sin_filtros'] ) ) {
			echo '<div class="ac-notice ac-notice-error"><span class="dashicons dashicons-warning"></span> No hay filtros aplicados: para borrar todo usa la opción "Vaciar el log completo".</div>';
		}
		if ( isset( $_GET['sin_confirmar'] ) ) {
			echo '<div class="ac-notice ac-notice-error"><span class="dashicons dashicons-warning"></span> No se borró nada: debes escribir BORRAR para confirmar el vaciado completo.</div>';
		}

		$total_paginas = max( 1, (int) ceil( $result['total'] / 25 ) );
		$export_url = wp_nonce_url(
			add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => 'log', 'auditoria_exportar' => 1 ), array_filter( $filters ) ), admin_url( 'admin.php' ) ),
			'auditoria_exportar_csv'
		);
		?>
		<div class="ac-stats ac-stats-log">
			<div class="ac-stat">
				<div class="ac-stat-value"><?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?></div>
				<div class="ac-stat-label">Registros en total</div>
			</div>
			<div class="ac-stat">
				<div class="ac-stat-value"><?php echo esc_html( number_format_i18n( $stats['ultimas24h'] ) ); ?></div>
				<div class="ac-stat-label">Últimas 24 horas</div>
			</div>
			<div class="ac-stat">
				<div class="ac-stat-value <?php echo $stats['fallidos7d'] > 0 ? 'is-warn' : 'is-ok'; ?>"><?php echo esc_html( number_format_i18n( $stats['fallidos7d'] ) ); ?></div>
				<div class="ac-stat-label">Intentos fallidos (7 días)</div>
			</div>
		</div>

		<div class="ac-card">
			<form method="get" class="ac-filtros">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<input type="hidden" name="tab" value="log">

				<div class="ac-filtros-campos">
					<select name="categoria" aria-label="Filtrar por categoría">
						<?php foreach ( $categorias as $valor => $etiqueta ) : ?>
							<option value="<?php echo esc_attr( $valor ); ?>" <?php selected( $filters['categoria'], $valor ); ?>><?php echo esc_html( $etiqueta ); ?></option>
						<?php endforeach; ?>
					</select>
					<label class="ac-filtro-fecha">Desde <input type="date" name="desde" value="<?php echo esc_attr( $filters['desde'] ); ?>"></label>
					<label class="ac-filtro-fecha">Hasta <input type="date" name="hasta" value="<?php echo esc_attr( $filters['hasta'] ); ?>"></label>
					<input type="search" name="buscar" placeholder="Buscar…" aria-label="Buscar en el log" value="<?php echo esc_attr( $filters['buscar'] ); ?>">
				</div>

				<div class="ac-filtros-acciones">
					<button type="submit" class="ac-btn ac-btn-primary"><span class="dashicons dashicons-filter"></span> Filtrar</button>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=log' ) ); ?>" class="ac-btn ac-btn-ghost">Quitar filtros</a>
				</div>
			</form>

			<div class="ac-filtros-datos">
				<a href="<?php echo esc_url( $export_url ); ?>" class="ac-btn ac-btn-outline"><span class="dashicons dashicons-download"></span> Exportar CSV</a>
				<button type="button" class="ac-btn ac-btn-outline ac-btn-peligro" id="ac-toggle-limpieza"><span class="dashicons dashicons-trash"></span> Limpiar log</button>
			</div>
		</div>

		<?php
		$filtros_activos = array_filter( array(
			'categoria' => $filters['categoria'],
			'desde'     => $filters['desde'],
			'hasta'     => $filters['hasta'],
			'buscar'    => $filters['buscar'],
		) );
		$antiguos  = Auditoria_DB::count_older_than( 30 );
		$por_tramo = Auditoria_DB::resumen_antiguedad();
		?>
		<div class="ac-card ac-limpieza" id="ac-panel-limpieza" hidden>
			<h2 class="ac-card-title">🗑️ Limpiar el log de auditoría</h2>
			<p class="ac-ajuste-desc" style="margin-top:-6px">
				Esta acción no se puede deshacer. Considera <a href="<?php echo esc_url( $export_url ); ?>">exportar a CSV</a> antes de borrar.
				La limpieza queda registrada como primera entrada del log nuevo.
			</p>

			<form method="post" id="ac-form-limpieza">
				<?php wp_nonce_field( 'auditoria_limpiar_log' ); ?>
				<?php foreach ( $filtros_activos as $clave => $valor ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $clave ); ?>" value="<?php echo esc_attr( $valor ); ?>">
				<?php endforeach; ?>

				<label class="ac-evento-check">
					<input type="radio" name="modo_limpieza" value="antiguedad" checked>
					<span>
						Borrar entradas anteriores a
						<input type="number" name="limpiar_dias" id="ac-limpiar-dias" min="1" value="30" class="ac-input-corto"
							data-tramos="<?php echo esc_attr( wp_json_encode( $por_tramo ) ); ?>"> días
						<span class="ac-hint" id="ac-hint-antiguedad">
							<?php if ( $antiguos > 0 ) : ?>
								(se borrarían <?php echo esc_html( number_format_i18n( $antiguos ) ); ?> registros)
							<?php else : ?>
								<strong>(ninguno: no hay registros de más de 30 días)</strong>
							<?php endif; ?>
						</span>
						<?php if ( ! $antiguos && $stats['total'] > 0 ) : ?>
							<p class="ac-ajuste-desc" style="margin:6px 0 0">
								Tu log es reciente: no hay nada con más de 30 días. Baja la cifra de días, filtra por categoría, o usa una de las opciones de abajo.
							</p>
						<?php endif; ?>
					</span>
				</label>

				<label class="ac-evento-check">
					<input type="radio" name="modo_limpieza" value="filtro" <?php disabled( empty( $filtros_activos ) ); ?>>
					Borrar solo lo que coincide con los filtros aplicados
					<span class="ac-hint">
						<?php if ( $filtros_activos ) : ?>
							(<?php echo esc_html( number_format_i18n( $result['total'] ) ); ?> registros)
						<?php else : ?>
							(aplica un filtro para usar esta opción)
						<?php endif; ?>
					</span>
				</label>

				<?php if ( $stats['fallidos7d'] > 50 ) : ?>
					<label class="ac-evento-check">
						<input type="radio" name="modo_limpieza" value="fallidos">
						<span>
							Borrar solo los intentos de sesión fallidos
							<span class="ac-hint">(<?php echo esc_html( number_format_i18n( Auditoria_DB::contar_accion( 'intento_fallido' ) ) ); ?> registros)</span>
							<p class="ac-ajuste-desc" style="margin:6px 0 0">Es el ruido que genera un ataque de fuerza bruta. Conserva el resto del historial.</p>
						</span>
					</label>
				<?php endif; ?>

				<label class="ac-evento-check">
					<input type="radio" name="modo_limpieza" value="todo" id="ac-modo-todo">
					Vaciar el log completo
					<span class="ac-hint">(<?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?> registros)</span>
				</label>

				<div id="ac-confirmar-todo" hidden style="margin:10px 0 0 26px">
					<label class="ac-evento-check" style="padding-top:0">
						<input type="checkbox" name="borrar_reportes" value="1">
						Borrar también los reportes guardados
					</label>
					<p style="margin:8px 0 0">
						Escribe <strong>BORRAR</strong> para confirmar:
						<input type="text" name="confirmacion" placeholder="BORRAR" style="width:140px;margin-left:6px" autocomplete="off">
					</p>
				</div>

				<p style="display:flex;gap:10px;margin:16px 0 0">
					<button type="submit" name="auditoria_limpiar_log" value="1" class="ac-btn ac-btn-peligro-solido">
						<span class="dashicons dashicons-trash"></span> Eliminar registros
					</button>
					<button type="button" class="ac-btn ac-btn-ghost" id="ac-cancelar-limpieza">Cancelar</button>
				</p>
			</form>
		</div>

		<div class="ac-card ac-table-card">
			<p class="ac-total"><?php echo esc_html( number_format_i18n( $result['total'] ) ); ?> registros encontrados.</p>
			<div class="ac-table-scroll">
			<table class="ac-table">
				<thead>
					<tr>
						<th style="width:130px">Fecha</th>
						<th style="width:130px">Usuario</th>
						<th style="width:110px">IP</th>
						<th style="width:120px">Categoría</th>
						<th>Descripción</th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $result['items'] ) ) : ?>
						<tr><td colspan="5" class="ac-empty">No hay registros para los filtros seleccionados.</td></tr>
					<?php else : ?>
						<?php foreach ( $result['items'] as $row ) : ?>
							<?php
							$cambios = array();
							if ( $row->datos ) {
								$datos = json_decode( $row->datos, true );
								if ( $datos && ! empty( $datos['cambios'] ) && is_array( $datos['cambios'] ) ) {
									$cambios = $datos['cambios'];
								}
							}
							?>
							<tr>
								<td class="ac-fecha ac-col-fecha" data-col="Fecha">
									<?php echo esc_html( mysql2date( 'd/m/Y', $row->fecha ) ); ?>
									<small><?php echo esc_html( mysql2date( 'H:i:s', $row->fecha ) ); ?></small>
								</td>
								<td class="ac-col-user" data-col="Usuario">
									<?php if ( $row->usuario_login ) : ?>
										<span class="ac-user-login"><?php echo esc_html( $row->usuario_login ); ?></span>
										<?php if ( $row->rol ) : ?><span class="ac-user-rol"><?php echo esc_html( $row->rol ); ?></span><?php endif; ?>
									<?php else : ?>
										<em>sistema</em>
									<?php endif; ?>
								</td>
								<td class="ac-ip ac-col-ip" data-col="IP"><?php echo esc_html( $row->ip ); ?></td>
								<td class="ac-col-cat"><span class="ac-cat ac-cat-<?php echo esc_attr( $row->categoria ); ?>"><?php echo esc_html( isset( $categorias[ $row->categoria ] ) ? $categorias[ $row->categoria ] : $row->categoria ); ?></span></td>
								<td class="ac-col-desc">
									<?php echo esc_html( $row->descripcion ); ?>
									<?php if ( $cambios ) : ?>
										<button type="button" class="ac-toggle-cambios" aria-expanded="false">Ver cambios</button>
									<?php endif; ?>
								</td>
							</tr>
							<?php if ( $cambios ) : ?>
								<tr class="ac-cambios-row" hidden>
									<td colspan="5">
										<table class="ac-cambios-tabla">
											<thead><tr><th>Campo</th><th>Antes</th><th>Después</th></tr></thead>
											<tbody>
												<?php foreach ( $cambios as $campo => $valores ) : ?>
													<tr>
														<td><strong><?php echo esc_html( $campo ); ?></strong></td>
														<td><?php echo esc_html( isset( $valores['antes'] ) ? $valores['antes'] : '' ); ?></td>
														<td><?php echo esc_html( isset( $valores['despues'] ) ? $valores['despues'] : '' ); ?></td>
													</tr>
												<?php endforeach; ?>
											</tbody>
										</table>
									</td>
								</tr>
							<?php endif; ?>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			</div>
		</div>

		<?php if ( $total_paginas > 1 ) : ?>
			<div class="ac-paginacion">
				<?php
				echo paginate_links( array(
					'base'      => add_query_arg( 'pagina', '%#%' ),
					'format'    => '',
					'current'   => $filters['pagina'],
					'total'     => $total_paginas,
					'prev_text' => '&laquo;',
					'next_text' => '&raquo;',
				) );
				?>
			</div>
		<?php endif;
	}

	/* ------------------------------------------------------------------ */
	/* Pestaña: Reportes                                                   */
	/* ------------------------------------------------------------------ */

	private static function render_tab_reportes() {
		$settings = get_option( 'auditoria_check_settings', array() );
		$modo     = isset( $settings['reporte_automatico'] ) ? $settings['reporte_automatico'] : 'manual';
		$ver_id   = isset( $_GET['ver'] ) ? (int) $_GET['ver'] : 0;

		if ( isset( $_GET['generado'] ) ) {
			self::notice( 'Reporte generado correctamente.' );
		}
		?>
		<div class="ac-card ac-reportes-header">
			<form method="post" class="ac-generar">
				<?php wp_nonce_field( 'auditoria_generar_reporte' ); ?>
				<span class="ac-generar-label">Generar reporte:</span>
				<select name="periodo">
					<option value="semanal">Semanal (últimos 7 días)</option>
					<option value="mensual">Mensual (últimos 30 días)</option>
				</select>
				<button type="submit" name="auditoria_generar_reporte" value="1" class="ac-btn ac-btn-primary">
					<span class="dashicons dashicons-update"></span> Generar ahora
				</button>
			</form>

			<p class="ac-modo-info">
				<strong>Automático:</strong>
				<?php if ( 'manual' === $modo ) : ?>
					desactivado — actívalo en <em>Ajustes</em>.
				<?php else : ?>
					<?php echo esc_html( $modo ); ?>
					<?php
					$next = wp_next_scheduled( Auditoria_Cron::HOOK_REPORTE );
					if ( $next ) {
						echo ' · próxima ejecución: ' . esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'd/m/Y H:i' ) );
					}
					?>
				<?php endif; ?>
			</p>
		</div>

		<?php
		// Vista de un reporte concreto.
		if ( $ver_id ) {
			$report = Auditoria_DB::get_report( $ver_id );
			if ( $report ) {
				?>
				<div class="ac-report-actions">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&tab=reportes' ) ); ?>" class="ac-btn ac-btn-ghost">
						<span class="dashicons dashicons-arrow-left-alt"></span> Volver a reportes
					</a>
					<a href="<?php echo esc_url( self::download_url( $report->id ) ); ?>" class="ac-btn ac-btn-primary">
						<span class="dashicons dashicons-download"></span> Descargar reporte
					</a>
					<button type="button" class="ac-btn ac-btn-outline" id="ac-imprimir">
						<span class="dashicons dashicons-printer"></span> Imprimir / PDF
					</button>
				</div>
				<div class="ac-card">
					<?php echo Auditoria_Reports::render_html( $report ); // phpcs:ignore WordPress.Security.EscapeOutput -- HTML generado internamente y escapado en origen. ?>
				</div>
				<?php
				return;
			}
		}

		// Listado de reportes guardados.
		$reports = Auditoria_DB::get_reports( 30 );
		?>
		<div class="ac-card ac-table-card">
			<div class="ac-table-scroll">
			<table class="ac-table">
				<thead>
					<tr><th>Fecha</th><th>Período</th><th>Tipo</th><th>Rango</th><th style="text-align:right">Acciones</th></tr>
				</thead>
				<tbody>
					<?php if ( empty( $reports ) ) : ?>
						<tr><td colspan="5" class="ac-empty">Aún no se han generado reportes. Usa el botón "Generar ahora".</td></tr>
					<?php else : ?>
						<?php foreach ( $reports as $r ) : ?>
							<tr>
								<td class="ac-fecha ac-col-desc"><?php echo esc_html( mysql2date( 'd/m/Y H:i', $r->fecha ) ); ?></td>
								<td data-col="Período"><?php echo esc_html( ucfirst( $r->periodo ) ); ?></td>
								<td data-col="Tipo"><?php echo 'automatico' === $r->tipo ? 'Automático' : 'Manual'; ?></td>
								<td data-col="Rango"><?php echo esc_html( mysql2date( 'd/m/Y', $r->desde ) . ' — ' . mysql2date( 'd/m/Y', $r->hasta ) ); ?></td>
								<td class="ac-acciones-col ac-col-acciones">
									<a class="ac-btn ac-btn-outline" href="<?php echo esc_url( add_query_arg( array( 'page' => self::SLUG, 'tab' => 'reportes', 'ver' => $r->id ), admin_url( 'admin.php' ) ) ); ?>">
										<span class="dashicons dashicons-visibility"></span> Ver
									</a>
									<a class="ac-btn ac-btn-outline" href="<?php echo esc_url( self::download_url( $r->id ) ); ?>">
										<span class="dashicons dashicons-download"></span> Descargar
									</a>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Pestaña: Sesiones                                                   */
	/* ------------------------------------------------------------------ */

	private static function render_tab_sesiones() {
		$sesiones = Auditoria_Sessions::listar();
		$admins   = 0;
		foreach ( $sesiones as $ses ) {
			if ( $ses['es_admin'] ) {
				$admins++;
			}
		}

		if ( isset( $_GET['cerradas'] ) ) {
			$n = (int) $_GET['cerradas'];
			if ( $n > 0 ) {
				self::notice( sprintf( 'Se cerraron %s sesión(es).', number_format_i18n( $n ) ) );
			} else {
				echo '<div class="ac-notice ac-notice-error"><span class="dashicons dashicons-warning"></span> No se cerró ninguna sesión: puede que ya hubiera caducado o que se recargara la página.</div>';
			}
		}
		if ( Auditoria_Sessions::hay_mas_de_las_listadas() ) {
			echo '<div class="ac-notice ac-notice-alerta"><span class="dashicons dashicons-info"></span> '
				. esc_html( sprintf( 'Se muestran las %d cuentas con sesión más recientes; puede haber más.', Auditoria_Sessions::LIMITE ) )
				. '</div>';
		}
		?>
		<div class="ac-stats ac-stats-log">
			<div class="ac-stat">
				<div class="ac-stat-value"><?php echo esc_html( count( $sesiones ) ); ?></div>
				<div class="ac-stat-label">Sesiones activas</div>
			</div>
			<div class="ac-stat">
				<div class="ac-stat-value <?php echo $admins > 1 ? 'is-warn' : ''; ?>"><?php echo esc_html( $admins ); ?></div>
				<div class="ac-stat-label">De administradores</div>
			</div>
		</div>

		<form method="post">
			<?php wp_nonce_field( 'auditoria_sesiones' ); ?>

			<div class="ac-card ac-table-card">
				<p class="ac-total">Quién tiene la sesión abierta ahora mismo. Cerrarla obliga a volver a autenticarse — pero no invalida la contraseña: si la cuenta está comprometida, cambia también la contraseña.</p>
				<div class="ac-table-scroll">
				<table class="ac-table">
					<thead>
						<tr>
							<th>Usuario</th>
							<th style="width:110px">IP</th>
							<th style="width:150px">Dispositivo</th>
							<th style="width:130px">Inicio</th>
							<th style="width:130px">Caduca</th>
							<th style="text-align:right">Acción</th>
						</tr>
					</thead>
					<tbody>
						<?php if ( empty( $sesiones ) ) : ?>
							<tr><td colspan="6" class="ac-empty">No hay sesiones activas registradas.</td></tr>
						<?php else : ?>
							<?php foreach ( $sesiones as $ses ) : ?>
								<tr>
									<td class="ac-col-desc">
										<span class="ac-user-login"><?php echo esc_html( $ses['login'] ); ?></span>
										<?php if ( $ses['es_actual'] ) : ?>
											<span class="ac-cat ac-cat-sesiones">tu sesión</span>
										<?php endif; ?>
										<span class="ac-user-rol"><?php echo esc_html( $ses['roles'] ); ?></span>
									</td>
									<td class="ac-ip ac-col-ip" data-col="IP"><?php echo esc_html( $ses['ip'] ? $ses['ip'] : '—' ); ?></td>
									<td data-col="Dispositivo"><?php echo esc_html( $ses['navegador'] ? $ses['navegador'] : '—' ); ?></td>
									<td class="ac-fecha" data-col="Inicio"><?php echo $ses['inicio'] ? esc_html( wp_date( 'd/m/Y H:i', $ses['inicio'] ) ) : '—'; ?></td>
									<td class="ac-fecha" data-col="Caduca"><?php echo esc_html( wp_date( 'd/m/Y H:i', $ses['expira'] ) ); ?></td>
									<td class="ac-acciones-col ac-col-acciones">
										<?php if ( $ses['es_actual'] ) : ?>
											<span class="ac-hint">—</span>
										<?php else : ?>
											<button type="submit" name="auditoria_cerrar_sesion" value="<?php echo esc_attr( $ses['user_id'] . ':' . $ses['hash'] ); ?>" class="ac-btn ac-btn-outline ac-btn-peligro">
												<span class="dashicons dashicons-no"></span> Cerrar
											</button>
											<button type="submit" name="auditoria_cerrar_usuario" value="<?php echo esc_attr( $ses['user_id'] ); ?>" class="ac-btn ac-btn-ghost ac-btn-peligro" title="Cerrar todas las sesiones de este usuario">
												Todas
											</button>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						<?php endif; ?>
					</tbody>
				</table>
				</div>
			</div>

			<?php if ( count( $sesiones ) > 1 ) : ?>
				<button type="submit" name="auditoria_cerrar_todas" value="1" class="ac-btn ac-btn-peligro-solido"
					onclick="return confirm('¿Cerrar todas las sesiones del sitio excepto la tuya? Los demás usuarios tendrán que volver a acceder.');">
					<span class="dashicons dashicons-dismiss"></span> Cerrar todas menos la mía
				</button>
			<?php endif; ?>
		</form>
		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Pestaña: Seguridad                                                  */
	/* ------------------------------------------------------------------ */

	private static function render_tab_seguridad() {
		$settings = wp_parse_args( get_option( 'auditoria_check_settings', array() ), array(
			'login_slug'         => '',
			'turnstile_on'       => 0,
			'turnstile_site_key' => '',
			'xmlrpc_off'         => 0,
			'rest_users_off'     => 0,
			'author_enum_off'    => 0,
			'hide_wp_version'    => 0,
			'security_headers'   => 0,
			// Vigilancia (movido desde Ajustes en 1.14.0).
			'alertas_activas'    => array(),
			'umbral_fallidos'    => 5,
			'alerta_email'       => 0,
			'alerta_email_dest'  => get_option( 'admin_email' ),
			'alerta_telegram'    => 0,
			'telegram_chat_id'   => '',
			'woo_captcha'        => 0,
			'woo_rest_off'       => 0,
			'woo_hide_version'   => 0,
			'woo_card_testing'   => 0,
			'woo_umbral_pagos'   => 4,
			'sink_file'          => 0,
			'sink_webhook'       => 0,
			'sink_webhook_url'   => '',
			// Comentarios (1.18.0).
			'comentarios_off'         => 0,
			'comentarios_resenas'     => 1,
			'comentarios_captcha'     => 0,
			'comentarios_limite'      => 0,
			'comentarios_cerrar_dias' => 0,
			'comentarios_pings_off'   => 0,
			'comentarios_sin_web'     => 0,
		) );

		// Intentos fallidos de los últimos 7 días, para dar contexto.
		$stats = Auditoria_DB::quick_stats();

		if ( isset( $_GET['guardado'] ) ) {
			self::notice( 'Ajustes de seguridad guardados.' );
		}
		if ( isset( $_GET['prueba'] ) ) {
			$resultados = get_transient( 'auditoria_check_prueba_resultado' );
			delete_transient( 'auditoria_check_prueba_resultado' );
			if ( is_array( $resultados ) ) {
				foreach ( $resultados as $r ) {
					// Marcadores explícitos en vez de adivinar por el texto:
					// mensajes como "respondió HTTP 500" salían en verde.
					$es_error = true;
					$texto    = $r;
					if ( is_array( $r ) ) {
						$es_error = empty( $r['ok'] );
						$texto    = isset( $r['mensaje'] ) ? $r['mensaje'] : '';
					} else {
						$es_error = ( false !== stripos( $r, 'falló' ) || false !== stripos( $r, 'no se pudo' )
							|| false !== stripos( $r, 'No hay ningún' ) || false !== stripos( $r, 'no es válida' )
							|| false !== stripos( $r, 'se esperaba' ) || false !== stripos( $r, 'falta ' ) );
					}
					echo '<div class="ac-notice' . ( $es_error ? ' ac-notice-error' : '' ) . '"><span class="dashicons dashicons-' . ( $es_error ? 'warning' : 'yes-alt' ) . '"></span> ' . esc_html( $texto ) . '</div>';
				}
			}
		}
		if ( isset( $_GET['htaccess'] ) ) {
			$r = get_transient( 'auditoria_check_htaccess_resultado' );
			delete_transient( 'auditoria_check_htaccess_resultado' );
			if ( is_array( $r ) ) {
				echo '<div class="ac-notice' . ( empty( $r['ok'] ) ? ' ac-notice-error' : '' ) . '"><span class="dashicons dashicons-' . ( empty( $r['ok'] ) ? 'warning' : 'yes-alt' ) . '"></span> ' . esc_html( $r['mensaje'] ) . '</div>';
			}
		}
		if ( isset( $_GET['sin_permalinks'] ) ) {
			echo '<div class="ac-notice ac-notice-error"><span class="dashicons dashicons-warning"></span> '
				. 'No se activó la ruta personalizada: primero debes configurar enlaces permanentes en Ajustes → Enlaces permanentes. Sin ellos, la ruta nueva no funcionaría y quedarías sin acceso al panel. El resto de los ajustes sí se guardaron.'
				. '</div>';
		}
		if ( isset( $_GET['slug_invalido'] ) ) {
			echo '<div class="ac-notice ac-notice-error"><span class="dashicons dashicons-warning"></span> Esa ruta está reservada por WordPress; elige otra. Se mantuvo la configuración anterior.</div>';
		}
		if ( ! get_option( 'permalink_structure' ) ) {
			echo '<div class="ac-notice ac-notice-error"><span class="dashicons dashicons-warning"></span> '
				. 'Este sitio usa enlaces permanentes simples. La ruta de acceso personalizada necesita enlaces permanentes "bonitos" para funcionar: actívalos en Ajustes → Enlaces permanentes antes de usarla.'
				. '</div>';
		}
		if ( $stats['fallidos7d'] > 0 ) {
			echo '<div class="ac-notice ac-notice-alerta"><span class="dashicons dashicons-shield"></span> ' . esc_html( sprintf(
				'Se registraron %s intentos de inicio de sesión fallidos en los últimos 7 días. Las opciones de esta pestaña reducen drásticamente ese ruido.',
				number_format_i18n( $stats['fallidos7d'] )
			) ) . '</div>';
		}
		?>

		<?php
		// Formulario aparte: las acciones sobre el .htaccess no guardan ajustes.
		// Va antes que sus botones —que se le asocian con form="…"— porque el
		// envío implícito (Enter) usa el primer submit en orden del documento:
		// si el botón neutro fuera después, Enter regeneraría el .htaccess.
		?>
		<form method="post" id="ac-form-htaccess">
			<?php wp_nonce_field( 'auditoria_htaccess' ); ?>
			<button type="submit" name="auditoria_htaccess" value="" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap" tabindex="-1" aria-hidden="true">Sin acción</button>
		</form>

		<form method="post">
			<?php wp_nonce_field( 'auditoria_guardar_seguridad' ); ?>
			<?php // Primer submit del formulario: así Enter guarda en vez de disparar una prueba. ?>
			<button type="submit" name="auditoria_guardar_seguridad" value="1" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap" tabindex="-1" aria-hidden="true">Guardar</button>

			<p class="ac-seccion">Acceso</p>

			<div class="ac-card">
				<h2 class="ac-card-title">🔒 Ruta de acceso personalizada</h2>
				<div class="ac-ajustes-grid">
					<div class="ac-ajuste-label">Nueva ruta de login</div>
					<div class="ac-ajuste-campo">
						<span class="ac-input-group">
							<code><?php echo esc_html( home_url( '/' ) ); ?></code><input type="text" name="login_slug" value="<?php echo esc_attr( $settings['login_slug'] ); ?>" placeholder="mi-acceso" aria-label="Ruta de acceso personalizada">
						</span>
						<?php if ( $settings['login_slug'] ) : ?>
							<p style="margin:10px 0 0">
								<span class="ac-badge ok">Activa</span>
								Tu pantalla de acceso ahora es: <strong><a href="<?php echo esc_url( home_url( '/' . $settings['login_slug'] ) ); ?>" target="_blank"><?php echo esc_html( home_url( '/' . $settings['login_slug'] ) ); ?></a></strong>
							</p>
						<?php endif; ?>
						<p class="ac-ajuste-desc">
							Al activarla, <code>wp-login.php</code> responde <strong>404</strong> (los bots no encuentran el formulario) y <code>/wp-admin</code> también da 404 para visitantes sin sesión.
							Deja el campo vacío para volver al login normal.
						</p>
						<div class="ac-callout">
							<span class="dashicons dashicons-warning"></span>
							<div>
								<strong>Guarda la nueva dirección en un lugar seguro.</strong> Si la olvidas, puedes recuperar el acceso por WP-CLI
								(<code>wp option patch delete auditoria_check_settings login_slug</code>) o renombrando la carpeta del plugin por FTP.
							</div>
						</div>
					</div>
				</div>
			</div>

			<div class="ac-card">
				<h2 class="ac-card-title">🤖 Captcha de Cloudflare (Turnstile)</h2>
				<div class="ac-ajustes-grid">
					<div class="ac-ajuste-label">Captcha en el login</div>
					<div class="ac-ajuste-campo">
						<label class="ac-evento-check" style="padding-top:0">
							<input type="checkbox" name="turnstile_on" value="1" <?php checked( $settings['turnstile_on'], 1 ); ?>>
							Mostrar el captcha de Turnstile en el formulario de inicio de sesión
						</label>
						<p style="margin:6px 0">
							<input type="text" name="turnstile_site_key" value="<?php echo esc_attr( $settings['turnstile_site_key'] ); ?>" placeholder="Site key (0x…)" class="ac-input-ancho" autocomplete="off">
						</p>
						<p style="margin:6px 0">
							<input type="password" name="turnstile_secret" value="" placeholder="<?php echo Auditoria_Secrets::has( 'turnstile_secret' ) ? esc_attr( 'Guardado: ' . Auditoria_Secrets::masked( 'turnstile_secret' ) ) : 'Secret key (0x…)'; ?>" class="ac-input-ancho" autocomplete="new-password">
							<?php if ( Auditoria_Secrets::has( 'turnstile_secret' ) ) : ?>
								<label class="ac-hint" style="margin-left:8px"><input type="checkbox" name="borrar_turnstile_secret" value="1"> borrar</label>
							<?php endif; ?>
						</p>
						<p class="ac-ajuste-desc">
							Gratuito: en <strong>dash.cloudflare.com → Turnstile</strong> crea un widget (tipo "Managed"), agrega tu dominio y copia el site key y el secret key.
							Sin ambas claves el captcha no se activa. Si Cloudflare no responde, el acceso se permite (y queda registrado) para no dejarte por fuera del sitio.
						</p>
					</div>
				</div>
			</div>

			<p class="ac-seccion">Exposición</p>

			<div class="ac-card">
				<h2 class="ac-card-title">🧱 Endurecimiento (requisitos básicos)</h2>
				<p class="ac-ajuste-desc" style="margin-top:-6px;margin-bottom:14px">Cierra las exposiciones típicas que los reportes detectan en "Chequeos de seguridad". Cada opción es reversible y no afecta el funcionamiento normal del sitio.</p>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-rest-users" name="rest_users_off" value="1" <?php checked( $settings['rest_users_off'], 1 ); ?>>
					<div>
						<label for="ac-rest-users">Bloquear el listado público de usuarios por la API REST (<code>/wp-json/wp/v2/users</code>)</label>
						<p class="ac-ajuste-desc">Esa ruta entrega los nombres de usuario a cualquiera — la mitad de la credencial para un ataque de fuerza bruta. El resto de la API sigue funcionando.</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-author-enum" name="author_enum_off" value="1" <?php checked( $settings['author_enum_off'], 1 ); ?>>
					<div>
						<label for="ac-author-enum">Bloquear la enumeración de autores (<code>?author=N</code>)</label>
						<p class="ac-ajuste-desc">WordPress redirige esa consulta al archivo del autor revelando su nombre de usuario. Con esto responde 404 a visitantes.</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-hide-version" name="hide_wp_version" value="1" <?php checked( $settings['hide_wp_version'], 1 ); ?>>
					<div>
						<label for="ac-hide-version">Ocultar la versión de WordPress (meta generator y feeds)</label>
						<p class="ac-ajuste-desc">Evita anunciar la versión exacta a los escáneres de vulnerabilidades.</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-headers" name="security_headers" value="1" <?php checked( $settings['security_headers'], 1 ); ?>>
					<div>
						<label for="ac-headers">Enviar cabeceras de seguridad en el frontend</label>
						<p class="ac-ajuste-desc"><code>X-Frame-Options: SAMEORIGIN</code> (anti-clickjacking), <code>X-Content-Type-Options: nosniff</code> y <code>Referrer-Policy</code>. HSTS se configura en el servidor o en Cloudflare.</p>
					</div>
				</div>
			</div>

			<div class="ac-card">
				<h2 class="ac-card-title">🚪 XML-RPC</h2>
				<div class="ac-ajustes-grid">
					<div class="ac-ajuste-label">Bloquear XML-RPC</div>
					<div class="ac-ajuste-campo">
						<label class="ac-evento-check" style="padding-top:0">
							<input type="checkbox" name="xmlrpc_off" value="1" <?php checked( $settings['xmlrpc_off'], 1 ); ?>>
							Bloquear la autenticación por <code>xmlrpc.php</code>
						</label>
						<p class="ac-ajuste-desc">
							Los bots suelen usar XML-RPC para probar contraseñas en masa <strong>saltándose el formulario y el captcha</strong>.
							Actívalo salvo que uses Jetpack, la app móvil de WordPress u otra herramienta que lo necesite.
						</p>
					</div>
				</div>
			</div>

			<?php if ( class_exists( 'WooCommerce' ) ) : ?>
			<p class="ac-seccion">Comentarios</p>

			<div class="ac-card">
				<h2 class="ac-card-title">💬 Entrada de comentarios</h2>
				<p class="ac-ajuste-desc" style="margin-top:-6px;margin-bottom:14px">
					WordPress ya limita la frecuencia y retiene el primer comentario de cada autor, pero no impide que los bots sigan enviando: la cola de moderación se llena, deja de revisarse, y ahí es donde pasa desapercibido lo que no debería.
					<?php if ( class_exists( 'WooCommerce' ) ) : ?>
						<br><strong>En esta tienda, las reseñas de producto son comentarios</strong>, así que cada opción indica si les afecta.
					<?php endif; ?>
				</p>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-cmt-captcha" name="comentarios_captcha" value="1" <?php checked( $settings['comentarios_captcha'], 1 ); ?>>
					<div>
						<label for="ac-cmt-captcha">Captcha en el formulario de comentarios</label>
						<p class="ac-ajuste-desc">
							Usa las mismas claves de Turnstile del acceso. Quien pueda moderar comentarios queda exento, para no bloquearte al responder desde la propia entrada.
							<?php if ( ! Auditoria_Security::turnstile_disponible() ) : ?>
								<br><em>Requiere configurar las claves de Turnstile más arriba.</em>
							<?php endif; ?>
						</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-cmt-limite-on" name="comentarios_limite_on" value="1" <?php checked( (int) $settings['comentarios_limite'] > 0, true ); ?>>
					<div>
						<label for="ac-cmt-limite-on">Limitar comentarios por IP</label>
						<p class="ac-ajuste-desc">
							Máximo
							<input type="number" name="comentarios_limite" min="1" max="100" value="<?php echo esc_attr( $settings['comentarios_limite'] ? $settings['comentarios_limite'] : 5 ); ?>" class="ac-input-corto">
							comentarios desde la misma dirección cada diez minutos. Es más estricto que el límite propio de WordPress, que solo mira el envío anterior.
						</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-cmt-cerrar-on" name="comentarios_cerrar_on" value="1" <?php checked( (int) $settings['comentarios_cerrar_dias'] > 0, true ); ?>>
					<div>
						<label for="ac-cmt-cerrar-on">Cerrar comentarios en entradas antiguas</label>
						<p class="ac-ajuste-desc">
							Pasados
							<input type="number" name="comentarios_cerrar_dias" min="1" value="<?php echo esc_attr( $settings['comentarios_cerrar_dias'] ? $settings['comentarios_cerrar_dias'] : 60 ); ?>" class="ac-input-corto">
							días desde la publicación. El spam automático se ceba con las entradas viejas, que ya nadie vigila.
							<?php if ( class_exists( 'WooCommerce' ) ) : ?>
								No afecta a las reseñas de producto.
							<?php endif; ?>
						</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-cmt-sin-web" name="comentarios_sin_web" value="1" <?php checked( $settings['comentarios_sin_web'], 1 ); ?>>
					<div>
						<label for="ac-cmt-sin-web">Quitar el campo "Web" del formulario</label>
						<p class="ac-ajuste-desc">Ese campo no le sirve al lector y es el motivo por el que existe la mayor parte del spam de comentarios: el enlace es el objetivo.</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-cmt-pings" name="comentarios_pings_off" value="1" <?php checked( $settings['comentarios_pings_off'], 1 ); ?>>
					<div>
						<label for="ac-cmt-pings">Desactivar pingbacks y trackbacks</label>
						<p class="ac-ajuste-desc">Cierra también <code>wp-trackback.php</code>, que sigue abierto aunque bloquees XML-RPC. El pingback permite además usar tu servidor para lanzar peticiones a terceros.</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-cmt-off" name="comentarios_off" value="1" <?php checked( $settings['comentarios_off'], 1 ); ?>>
					<div>
						<label for="ac-cmt-off">Desactivar los comentarios por completo</label>
						<p class="ac-ajuste-desc">Cierra la entrada de comentarios nuevos y oculta los existentes. Si no usas los comentarios, es la única medida que elimina el problema en vez de contenerlo.</p>
					</div>
				</div>

				<?php if ( class_exists( 'WooCommerce' ) ) : ?>
					<div class="ac-opcion" style="margin-left:26px">
						<input type="checkbox" id="ac-cmt-resenas" name="comentarios_resenas" value="1" <?php checked( $settings['comentarios_resenas'], 1 ); ?>>
						<div>
							<label for="ac-cmt-resenas">Conservar las reseñas de producto</label>
							<p class="ac-ajuste-desc">Al desactivar los comentarios, las valoraciones de la tienda siguen funcionando. Desmárcalo solo si quieres cerrar también las reseñas.</p>
						</div>
					</div>
				<?php endif; ?>
			</div>

			<p class="ac-seccion">Tienda</p>

			<div class="ac-card">
				<h2 class="ac-card-title">🛒 Seguridad de WooCommerce</h2>
				<p class="ac-ajuste-desc" style="margin-top:-6px;margin-bottom:14px">Una tienda abre superficies que no existen en un WordPress normal y que las opciones de arriba no cubren.</p>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-woo-captcha" name="woo_captcha" value="1" <?php checked( $settings['woo_captcha'], 1 ); ?>>
					<div>
						<label for="ac-woo-captcha">Captcha en los formularios de "Mi cuenta"</label>
						<p class="ac-ajuste-desc">
							El acceso y el registro de clientes <strong>no pasan por <code>wp-login.php</code></strong>: ni la ruta personalizada ni el captcha del panel los protegen, así que los bots atacan ahí.
							<?php if ( ! Auditoria_Security::turnstile_disponible() ) : ?>
								<br><em>Requiere configurar las claves de Turnstile más arriba.</em>
							<?php endif; ?>
						</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-woo-cards" name="woo_card_testing" value="1" <?php checked( $settings['woo_card_testing'], 1 ); ?>>
					<div>
						<label for="ac-woo-cards">Detectar prueba de tarjetas robadas (card testing)</label>
						<p class="ac-ajuste-desc">
							Alerta cuando se acumulan
							<input type="number" name="woo_umbral_pagos" min="2" value="<?php echo esc_attr( $settings['woo_umbral_pagos'] ); ?>" class="ac-input-corto">
							pagos fallidos desde la misma IP en una hora. Es el patrón con el que se validan tarjetas robadas contra el checkout.
						</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-woo-rest" name="woo_rest_off" value="1" <?php checked( $settings['woo_rest_off'], 1 ); ?>>
					<div>
						<label for="ac-woo-rest">Restringir la API REST de la tienda a administradores</label>
						<p class="ac-ajuste-desc">Exige la capacidad <code>manage_woocommerce</code> para leer pedidos, clientes, informes y ajustes por la API. No afecta al carrito ni al checkout.</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-woo-version" name="woo_hide_version" value="1" <?php checked( $settings['woo_hide_version'], 1 ); ?>>
					<div>
						<label for="ac-woo-version">Ocultar la versión de WooCommerce</label>
						<p class="ac-ajuste-desc">Quita la etiqueta generator y el número de versión de los archivos CSS y JS de la tienda.</p>
					</div>
				</div>
			</div>
			<?php endif; ?>

			<?php $ht = Auditoria_Htaccess::diagnostico(); ?>
			<p class="ac-seccion">Servidor</p>

			<div class="ac-card">
				<h2 class="ac-card-title">⚙️ Archivo .htaccess</h2>

				<?php if ( ! $ht['soporta'] ) : ?>
					<p class="ac-ajuste-desc" style="margin-top:-6px">
						Este servidor (<?php echo esc_html( $ht['servidor'] ); ?>) no usa <code>.htaccess</code>, así que estas opciones no aplican.
						Los límites de PHP y las reglas de reescritura se configuran en el servidor o desde el panel de tu proveedor.
					</p>
				<?php else : ?>

					<table class="ac-table" style="margin-bottom:16px">
						<tbody>
							<tr><td style="width:220px">Servidor</td><td><?php echo esc_html( $ht['servidor'] ); ?></td></tr>
							<tr>
								<td>Archivo</td>
								<td>
									<?php if ( $ht['existe'] ) : ?>
										<span class="ac-badge ok">Existe</span>
										<?php echo $ht['escribible'] ? '<span class="ac-badge ok">Escribible</span>' : '<span class="ac-badge aviso">Sin permisos de escritura</span>'; ?>
									<?php else : ?>
										<span class="ac-badge aviso">No existe</span>
									<?php endif; ?>
									<br><code style="font-size:11px"><?php echo esc_html( $ht['ruta'] ); ?></code>
								</td>
							</tr>
							<tr>
								<td>Reglas de WordPress</td>
								<td>
									<?php if ( ! $ht['permalinks'] ) : ?>
										<span class="ac-badge">Enlaces permanentes simples: no hacen falta</span>
									<?php elseif ( false === $ht['reescritura_ok'] ) : ?>
										<span class="ac-badge aviso">Las URLs bonitas NO resuelven</span>
									<?php elseif ( true === $ht['reescritura_ok'] ) : ?>
										<span class="ac-badge ok">Funcionando</span>
									<?php else : ?>
										<span class="ac-badge">No se pudo comprobar</span>
									<?php endif; ?>
								</td>
							</tr>
						</tbody>
					</table>

					<?php if ( $ht['permalinks'] && false === $ht['reescritura_ok'] ) : ?>
						<div class="ac-callout" style="margin-bottom:14px">
							<span class="dashicons dashicons-warning"></span>
							<div>
								<strong>Esta es la causa típica de que todo el sitio devuelva 404 menos la portada.</strong>
								Faltan o están corruptas las reglas de reescritura. También impide que funcione la ruta de acceso personalizada.
							</div>
						</div>
					<?php endif; ?>

					<h3 style="font-size:14px;margin:18px 0 8px">Límites de PHP</h3>
					<div class="ac-table-scroll">
					<table class="ac-table">
						<thead><tr><th>Límite</th><th>Actual</th><th>Recomendado</th><th>Estado</th></tr></thead>
						<tbody>
							<?php foreach ( $ht['limites'] as $info ) : ?>
								<tr>
									<td><?php echo esc_html( $info['etiqueta'] ); ?></td>
									<td><strong><?php echo esc_html( $info['actual'] ); ?></strong></td>
									<td><?php echo esc_html( $info['recomendado'] ); ?></td>
									<td><?php echo $info['bajo'] ? '<span class="ac-badge aviso">Bajo</span>' : '<span class="ac-badge ok">Correcto</span>'; ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>

					<?php if ( ! $ht['admite_valores'] ) : ?>
						<p class="ac-ajuste-desc">
							Este servidor usa <?php echo esc_html( php_sapi_name() ); ?>, donde <code>.htaccess</code> <strong>no</strong> puede fijar valores de PHP
							(intentarlo provoca un error 500). Estos límites hay que cambiarlos en <code>php.ini</code> o pedírselos a tu proveedor.
						</p>
					<?php endif; ?>

					<div class="ac-report-actions" style="margin:16px 0 0">
						<?php if ( $ht['permalinks'] ) : ?>
							<button type="submit" form="ac-form-htaccess" name="auditoria_htaccess" value="reglas" onclick="return confirm('¿Regenerar las reglas de reescritura del .htaccess? Se guardará una copia y, si el sitio deja de responder, el cambio se deshará solo.');" class="ac-btn ac-btn-primary">
								<span class="dashicons dashicons-update"></span> Reparar reglas de reescritura
							</button>
						<?php endif; ?>
						<?php if ( $ht['admite_valores'] ) : ?>
							<?php if ( $ht['bloque_propio'] ) : ?>
								<button type="submit" form="ac-form-htaccess" name="auditoria_htaccess" value="limites" class="ac-btn ac-btn-outline">
									<span class="dashicons dashicons-controls-repeat"></span> Reaplicar límites
								</button>
								<button type="submit" form="ac-form-htaccess" name="auditoria_htaccess" value="quitar" onclick="return confirm('¿Quitar del .htaccess los límites de PHP aplicados por el plugin?');" class="ac-btn ac-btn-ghost ac-btn-peligro">
									Quitar los límites del plugin
								</button>
							<?php else : ?>
								<button type="submit" form="ac-form-htaccess" name="auditoria_htaccess" value="limites" class="ac-btn ac-btn-outline">
									<span class="dashicons dashicons-performance"></span> Aplicar límites recomendados
								</button>
							<?php endif; ?>
						<?php endif; ?>
					</div>

					<?php
					// El conteo se toma de aquí y no de diagnostico(): ese no
					// consulta el directorio para no crearlo si aún no existe.
					$copias = Auditoria_Htaccess::copias();
					?>
					<p class="ac-ajuste-desc" style="margin-top:10px">
						Antes de cada cambio se guarda una copia del archivo y, después de escribirlo, se comprueba el sitio con una petición real:
						<strong>si deja de responder, el cambio se deshace solo</strong>.
						<?php if ( $copias ) : ?>
							Hay <?php echo esc_html( count( $copias ) ); ?> copia(s) guardada(s).
						<?php endif; ?>
					</p>

					<?php if ( $copias ) : ?>
						<p style="margin:10px 0 0">
							<label class="ac-hint" for="ac-copia-htaccess">Restaurar una copia:</label><br>
							<select name="copia" id="ac-copia-htaccess" form="ac-form-htaccess" class="ac-input-medio">
								<?php foreach ( array_slice( $copias, 0, 10 ) as $c ) : ?>
									<option value="<?php echo esc_attr( $c ); ?>"><?php echo esc_html( basename( $c ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<button type="submit" form="ac-form-htaccess" name="auditoria_htaccess" value="restaurar" onclick="return confirm('¿Restaurar la copia seleccionada sobre el .htaccess actual?');" class="ac-btn ac-btn-outline">Restaurar</button>
						</p>
					<?php endif; ?>

				<?php endif; ?>
			</div>

			<p class="ac-seccion">Vigilancia</p>

			<div class="ac-card">
				<h2 class="ac-card-title">📤 Copia del registro fuera del sitio</h2>
				<p class="ac-ajuste-desc" style="margin-top:-6px;margin-bottom:14px">
					Quien logre una cuenta de administrador puede vaciar la tabla del log — y también la entrada que deja constancia de ello.
					Una copia fuera de su alcance es lo que convierte el registro en evidencia utilizable.
				</p>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-sink-file" name="sink_file" value="1" <?php checked( $settings['sink_file'], 1 ); ?>>
					<div>
						<label for="ac-sink-file">Guardar una copia en un archivo del servidor</label>
						<p class="ac-ajuste-desc">
							Archivo de solo añadido, en un directorio con nombre imprevisible y protegido frente a accesos por web. No se reescribe nunca: solo crece y rota cada 8&nbsp;MB.
							<?php
							// Solo se consulta si está activo: estado_archivo()
							// crea el directorio y lee el archivo entero.
							if ( ! empty( $settings['sink_file'] ) ) :
								$estado_archivo = Auditoria_Sink::estado_archivo();
								if ( $estado_archivo['ok'] ) :
									?>
									<br><span class="ac-badge ok">Activo</span>
									<?php echo esc_html( sprintf( '%s registros · %s%s', number_format_i18n( $estado_archivo['lineas'] ), $estado_archivo['tamano'], $estado_archivo['rotados'] ? ' · ' . $estado_archivo['rotados'] . ' archivo(s) rotado(s)' : '' ) ); ?>
									<br><code style="font-size:11px"><?php echo esc_html( $estado_archivo['ruta'] ); ?></code>
								<?php else : ?>
									<br><span class="ac-badge aviso">Error</span> <?php echo esc_html( $estado_archivo['detalle'] ); ?>
								<?php endif; ?>
							<?php endif; ?>
						</p>
					</div>
				</div>

				<div class="ac-opcion">
					<input type="checkbox" id="ac-sink-webhook" name="sink_webhook" value="1" <?php checked( $settings['sink_webhook'], 1 ); ?>>
					<div>
						<label for="ac-sink-webhook">Enviar cada evento a un sistema externo (webhook)</label>
						<p style="margin:6px 0">
							<input type="url" name="sink_webhook_url" value="<?php echo esc_attr( $settings['sink_webhook_url'] ); ?>" placeholder="https://tu-servidor/recibe-log" class="ac-input-ancho">
						</p>
						<p style="margin:6px 0">
							<input type="password" name="sink_webhook_secret" value="" placeholder="<?php echo Auditoria_Secrets::has( 'sink_webhook_secret' ) ? esc_attr( 'Guardado: ' . Auditoria_Secrets::masked( 'sink_webhook_secret' ) ) : 'Secreto para firmar los envíos (opcional)'; ?>" class="ac-input-ancho" autocomplete="new-password">
							<?php if ( Auditoria_Secrets::has( 'sink_webhook_secret' ) ) : ?>
								<label class="ac-hint" style="margin-left:8px"><input type="checkbox" name="borrar_sink_webhook_secret" value="1"> borrar</label>
							<?php endif; ?>
						</p>
						<p class="ac-ajuste-desc">
							Los eventos se envían agrupados al final de cada petición, sin bloquear el sitio. Con un secreto configurado se firma cada envío con HMAC-SHA256 en la cabecera <code>X-Auditoria-Signature</code>, para que el receptor pueda verificar el origen.
						</p>
						<p style="margin:8px 0 0">
							<button type="submit" name="auditoria_probar_webhook" value="1" class="ac-btn ac-btn-outline" formnovalidate>
								<span class="dashicons dashicons-share-alt"></span> Guardar y enviar prueba al webhook
							</button>
						</p>
					</div>
				</div>
			</div>

			<div class="ac-card">
				<h2 class="ac-card-title">🚨 Alertas de eventos críticos</h2>
				<p class="ac-ajuste-desc" style="margin-top:-6px;margin-bottom:14px">Aviso inmediato por correo o Telegram cuando ocurre algo crítico, independiente de los reportes programados.</p>

				<div class="ac-ajustes-grid">
					<div class="ac-ajuste-label">Eventos que alertan</div>
					<div class="ac-ajuste-campo">
						<?php foreach ( Auditoria_Alerts::rules() as $clave => $etiqueta ) : ?>
							<label class="ac-evento-check">
								<input type="checkbox" name="alertas_activas[]" value="<?php echo esc_attr( $clave ); ?>" <?php checked( in_array( $clave, $settings['alertas_activas'], true ) ); ?>>
								<?php echo esc_html( $etiqueta ); ?>
							</label>
						<?php endforeach; ?>
					</div>

					<div class="ac-ajuste-label">Umbral de intentos fallidos</div>
					<div class="ac-ajuste-campo">
						<input type="number" name="umbral_fallidos" min="2" value="<?php echo esc_attr( $settings['umbral_fallidos'] ); ?>" class="ac-input-corto"> intentos desde la misma IP en 15 minutos
						<p class="ac-ajuste-desc">Al alcanzarse, se envía una sola alerta y se espera 30 minutos antes de poder alertar de nuevo por esa IP.</p>
					</div>

					<div class="ac-ajuste-label">Canal: correo</div>
					<div class="ac-ajuste-campo">
						<label class="ac-evento-check" style="padding-top:0">
							<input type="checkbox" name="alerta_email" value="1" <?php checked( $settings['alerta_email'], 1 ); ?>>
							Enviar alertas por correo
						</label>
						<input type="email" name="alerta_email_dest" value="<?php echo esc_attr( $settings['alerta_email_dest'] ); ?>" placeholder="correo@dominio.com" class="ac-input-medio">
					</div>

					<div class="ac-ajuste-label">Canal: Telegram</div>
					<div class="ac-ajuste-campo">
						<label class="ac-evento-check" style="padding-top:0">
							<input type="checkbox" name="alerta_telegram" value="1" <?php checked( $settings['alerta_telegram'], 1 ); ?>>
							Enviar alertas por Telegram
						</label>
						<p style="margin:6px 0">
							<input type="password" name="telegram_token" value="" placeholder="<?php echo Auditoria_Secrets::has( 'telegram_token' ) ? esc_attr( 'Guardado: ' . Auditoria_Secrets::masked( 'telegram_token' ) ) : 'Token del bot (123456:ABC-DEF…)'; ?>" class="ac-input-ancho" autocomplete="new-password">
							<?php if ( Auditoria_Secrets::has( 'telegram_token' ) ) : ?>
								<label class="ac-hint" style="margin-left:8px"><input type="checkbox" name="borrar_telegram_token" value="1"> borrar</label>
							<?php endif; ?>
						</p>
						<p style="margin:6px 0">
							<input type="text" name="telegram_chat_id" value="<?php echo esc_attr( $settings['telegram_chat_id'] ); ?>" placeholder="Chat ID (p. ej. 123456789 o -100123456789)" class="ac-input-ancho" autocomplete="off">
						</p>
						<p class="ac-ajuste-desc">Crea un bot con <strong>@BotFather</strong> en Telegram (te da el token), escríbele un mensaje a tu bot y obtén tu chat ID con <strong>@userinfobot</strong>. Para un grupo, agrega el bot al grupo y usa el ID del grupo (empieza con −100).</p>
					</div>
				</div>
			</div>

			<div class="ac-card">
				<h2 class="ac-card-title">🛡️ Vulnerabilidades (WPScan)</h2>
				<div class="ac-ajustes-grid">
					<div class="ac-ajuste-label">Token de la API</div>
					<div class="ac-ajuste-campo">
						<input type="password" name="wpscan_token" value="" placeholder="<?php echo Auditoria_Secrets::has( 'wpscan_token' ) ? esc_attr( 'Guardado: ' . Auditoria_Secrets::masked( 'wpscan_token' ) ) : 'Token de wpscan.com'; ?>" class="ac-input-ancho" autocomplete="new-password">
						<?php if ( Auditoria_Secrets::has( 'wpscan_token' ) ) : ?>
							<label class="ac-hint" style="margin-left:8px"><input type="checkbox" name="borrar_wpscan_token" value="1"> borrar</label>
						<?php endif; ?>
						<p class="ac-ajuste-desc">
							Con el token, cada reporte compara el núcleo, los plugins y los temas instalados contra la base de datos de vulnerabilidades de WPScan.
							Obtén un token gratuito en <strong>wpscan.com</strong> (plan gratuito: 25 consultas/día; los resultados se guardan en caché 12 horas para no agotarlo).
							Déjalo vacío para desactivar el chequeo.
						</p>
					</div>
				</div>
			</div>

			<p style="display:flex;gap:10px;flex-wrap:wrap">
				<button type="submit" name="auditoria_guardar_seguridad" value="1" class="ac-btn ac-btn-primary">
					<span class="dashicons dashicons-saved"></span> Guardar seguridad
				</button>
				<button type="submit" name="auditoria_probar_alertas" value="1" class="ac-btn ac-btn-outline">
					<span class="dashicons dashicons-megaphone"></span> Guardar y enviar alerta de prueba
				</button>
			</p>
		</form>

		<?php
	}

	/* ------------------------------------------------------------------ */
	/* Pestaña: Ajustes                                                    */
	/* ------------------------------------------------------------------ */

	private static function render_tab_ajustes() {
		$settings = wp_parse_args( get_option( 'auditoria_check_settings', array() ), array(
			'retencion_dias'     => 90,
			'reporte_automatico' => 'manual',
			'email_reporte'      => get_option( 'admin_email' ),
			'enviar_email'       => 0,
			'eventos_activos'    => array(),
		) );

		$eventos = array(
			'sesiones'      => 'Sesiones (inicios, cierres e intentos fallidos)',
			'usuarios'      => 'Usuarios (creación, edición, roles, eliminación)',
			'plugins'       => 'Plugins (instalar, activar, actualizar, eliminar)',
			'temas'         => 'Temas (cambio, instalación, actualización)',
			'contenido'     => 'Contenido (entradas y páginas)',
			'comentarios'   => 'Comentarios (moderación, edición, borrado y reseñas)',
			'medios'        => 'Medios (subida y eliminación de archivos)',
			'ajustes'       => 'Ajustes de WordPress',
			'nucleo'        => 'Núcleo (actualizaciones de WordPress)',
			'menus_widgets' => 'Menús y widgets',
			'woocommerce'   => 'WooCommerce',
		);

		if ( isset( $_GET['guardado'] ) ) {
			self::notice( 'Ajustes guardados.' );
		}

		?>
		<form method="post">
			<?php wp_nonce_field( 'auditoria_guardar_ajustes' ); ?>

			<p class="ac-seccion">Registro</p>

			<div class="ac-card">
				<h2 class="ac-card-title">Eventos a registrar</h2>
				<?php foreach ( $eventos as $clave => $etiqueta ) : ?>
					<label class="ac-evento-check">
						<input type="checkbox" name="eventos_activos[]" value="<?php echo esc_attr( $clave ); ?>" <?php checked( in_array( $clave, $settings['eventos_activos'], true ) ); ?>>
						<?php echo esc_html( $etiqueta ); ?>
					</label>
				<?php endforeach; ?>
			</div>

			<p class="ac-seccion">Reportes</p>

			<div class="ac-card">
				<h2 class="ac-card-title">Reportes y retención</h2>
				<div class="ac-ajustes-grid">
					<div class="ac-ajuste-label">Reporte automático</div>
					<div class="ac-ajuste-campo">
						<select name="reporte_automatico">
							<option value="manual" <?php selected( $settings['reporte_automatico'], 'manual' ); ?>>Desactivado (solo manual)</option>
							<option value="semanal" <?php selected( $settings['reporte_automatico'], 'semanal' ); ?>>Semanal</option>
							<option value="mensual" <?php selected( $settings['reporte_automatico'], 'mensual' ); ?>>Mensual</option>
						</select>
						<p class="ac-ajuste-desc">El reporte se genera con WP-Cron y queda guardado en la pestaña Reportes.</p>
					</div>

					<div class="ac-ajuste-label">Retención del log</div>
					<div class="ac-ajuste-campo">
						<input type="number" name="retencion_dias" min="0" value="<?php echo esc_attr( $settings['retencion_dias'] ); ?>" class="ac-input-corto"> días
						<p class="ac-ajuste-desc">Las entradas más antiguas se eliminan automáticamente cada día. Usa 0 para conservar todo (no recomendado en sitios con mucha actividad).</p>
					</div>

					<div class="ac-ajuste-label">Envío por correo</div>
					<div class="ac-ajuste-campo">
						<label class="ac-evento-check" style="padding-top:0">
							<input type="checkbox" name="enviar_email" value="1" <?php checked( $settings['enviar_email'], 1 ); ?>>
							Enviar cada reporte generado por correo
						</label>
						<input type="email" name="email_reporte" value="<?php echo esc_attr( $settings['email_reporte'] ); ?>" placeholder="correo@dominio.com" class="ac-input-medio">
					</div>
				</div>
			</div>


			<button type="submit" name="auditoria_guardar_ajustes" value="1" class="ac-btn ac-btn-primary">
				<span class="dashicons dashicons-saved"></span> Guardar ajustes
			</button>
		</form>
		<?php
	}
}
