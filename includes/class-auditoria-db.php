<?php
/**
 * Capa de base de datos: tabla de log de auditoría y tabla de reportes generados.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_DB {

	const TABLE_LOG      = 'auditoria_check_log';
	const TABLE_REPORTES = 'auditoria_check_reportes';

	/**
	 * Nombre completo de la tabla de log (con prefijo).
	 */
	public static function log_table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_LOG;
	}

	/**
	 * Nombre completo de la tabla de reportes (con prefijo).
	 */
	public static function reports_table() {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_REPORTES;
	}

	/**
	 * Crea las tablas del plugin.
	 */
	public static function create_tables() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$log     = self::log_table();
		$rep     = self::reports_table();

		dbDelta( "CREATE TABLE {$log} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			fecha DATETIME NOT NULL,
			usuario_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			usuario_login VARCHAR(60) NOT NULL DEFAULT '',
			rol VARCHAR(50) NOT NULL DEFAULT '',
			ip VARCHAR(45) NOT NULL DEFAULT '',
			categoria VARCHAR(30) NOT NULL DEFAULT '',
			accion VARCHAR(60) NOT NULL DEFAULT '',
			descripcion TEXT NOT NULL,
			datos LONGTEXT NULL,
			PRIMARY KEY  (id),
			KEY fecha (fecha),
			KEY categoria (categoria),
			KEY accion (accion),
			KEY usuario_id (usuario_id),
			KEY accion_ip_fecha (accion, ip, fecha)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$rep} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			fecha DATETIME NOT NULL,
			tipo VARCHAR(20) NOT NULL DEFAULT 'manual',
			periodo VARCHAR(20) NOT NULL DEFAULT 'semanal',
			desde DATETIME NOT NULL,
			hasta DATETIME NOT NULL,
			contenido LONGTEXT NOT NULL,
			PRIMARY KEY  (id),
			KEY fecha (fecha)
		) {$charset};" );
	}

	/**
	 * Inserta una entrada en el log.
	 *
	 * @param array $data Campos de la entrada.
	 */
	public static function insert_log( $data ) {
		global $wpdb;

		self::ensure_tables();

		$wpdb->insert(
			self::log_table(),
			array(
				'fecha'         => current_time( 'mysql' ),
				'usuario_id'    => $data['usuario_id'],
				'usuario_login' => $data['usuario_login'],
				'rol'           => $data['rol'],
				'ip'            => $data['ip'],
				'categoria'     => $data['categoria'],
				'accion'        => $data['accion'],
				'descripcion'   => $data['descripcion'],
				'datos'         => $data['datos'],
			),
			array( '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Garantiza que las tablas existen en el sitio actual. En multisitio la
	 * activación solo crea las del sitio donde se activó, y sin esto los
	 * eventos de los demás sitios se perderían en silencio.
	 * La comprobación se cachea un día para no costar nada en cada petición.
	 */
	private static function ensure_tables() {
		global $wpdb;

		if ( get_transient( 'auditoria_check_tablas_ok' ) ) {
			return;
		}

		$log    = self::log_table();
		$existe = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $log ) );

		if ( $existe !== $log ) {
			self::create_tables();
		}

		set_transient( 'auditoria_check_tablas_ok', 1, DAY_IN_SECONDS );
	}

	/**
	 * Consulta entradas del log con filtros y paginación.
	 *
	 * @param array $args {categoria, accion, usuario_id, desde, hasta, buscar, pagina, por_pagina}
	 * @return array {items, total}
	 */
	public static function query_log( $args = array() ) {
		global $wpdb;

		$defaults = array(
			'categoria'  => '',
			'usuario_id' => 0,
			'desde'      => '',
			'hasta'      => '',
			'buscar'     => '',
			'pagina'     => 1,
			'por_pagina' => 25,
		);
		$args = wp_parse_args( $args, $defaults );

		$where  = array( '1=1' );
		$params = array();

		if ( $args['categoria'] ) {
			$where[]  = 'categoria = %s';
			$params[] = $args['categoria'];
		}
		if ( $args['usuario_id'] ) {
			$where[]  = 'usuario_id = %d';
			$params[] = $args['usuario_id'];
		}
		if ( $args['desde'] ) {
			$where[]  = 'fecha >= %s';
			$params[] = $args['desde'] . ' 00:00:00';
		}
		if ( $args['hasta'] ) {
			$where[]  = 'fecha <= %s';
			$params[] = $args['hasta'] . ' 23:59:59';
		}
		if ( $args['buscar'] ) {
			$like     = '%' . $wpdb->esc_like( $args['buscar'] ) . '%';
			$where[]  = '(descripcion LIKE %s OR accion LIKE %s OR usuario_login LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$table     = self::log_table();
		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );

		$offset = ( max( 1, (int) $args['pagina'] ) - 1 ) * (int) $args['por_pagina'];
		$list_sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY fecha DESC, id DESC LIMIT %d OFFSET %d";
		$list_params = array_merge( $params, array( (int) $args['por_pagina'], $offset ) );
		$items = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_params ) );

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Estadísticas rápidas para la cabecera del log:
	 * total, últimas 24 horas e intentos fallidos de los últimos 7 días.
	 */
	public static function quick_stats() {
		global $wpdb;
		$table = self::log_table();
		$ahora = current_time( 'mysql' );

		return array(
			'total'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ),
			'ultimas24h' => (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE fecha >= DATE_SUB(%s, INTERVAL 1 DAY)", $ahora
			) ),
			'fallidos7d' => (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE accion = 'intento_fallido' AND fecha >= DATE_SUB(%s, INTERVAL 7 DAY)", $ahora
			) ),
		);
	}

	/**
	 * Intentos de sesión fallidos desde una IP en los últimos N minutos
	 * (para la alerta de ráfaga).
	 */
	public static function count_failed_logins( $ip, $minutos ) {
		global $wpdb;
		$table = self::log_table();

		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table}
			 WHERE accion = 'intento_fallido' AND ip = %s
			 AND fecha >= DATE_SUB(%s, INTERVAL %d MINUTE)",
			$ip,
			current_time( 'mysql' ),
			(int) $minutos
		) );
	}

	/**
	 * Cuenta entradas de una acción concreta desde una IP en los últimos
	 * N minutos (alertas de ráfaga: login fallido, pagos rechazados…).
	 */
	public static function count_pagos_fallidos_ip( $ip, $minutos ) {
		global $wpdb;
		$table = self::log_table();

		// La IP del comprador va en la columna `datos`, no en `ip` (el evento
		// puede llegar por IPN desde el servidor de la pasarela).
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table}
			 WHERE accion = 'pago_fallido'
			 AND datos LIKE %s
			 AND fecha >= DATE_SUB(%s, INTERVAL %d MINUTE)",
			'%' . $wpdb->esc_like( '"ip_comprador":"' . $ip . '"' ) . '%',
			current_time( 'mysql' ),
			(int) $minutos
		) );
	}

	public static function count_by_accion_ip( $accion, $ip, $minutos ) {
		global $wpdb;
		$table = self::log_table();

		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table}
			 WHERE accion = %s AND ip = %s
			 AND fecha >= DATE_SUB(%s, INTERVAL %d MINUTE)",
			$accion,
			$ip,
			current_time( 'mysql' ),
			(int) $minutos
		) );
	}

	/**
	 * Resumen de actividad por categoría en un rango de fechas (para reportes).
	 */
	public static function activity_summary( $desde, $hasta ) {
		global $wpdb;
		$table = self::log_table();

		return $wpdb->get_results( $wpdb->prepare(
			"SELECT categoria, accion, COUNT(*) AS total
			 FROM {$table}
			 WHERE fecha BETWEEN %s AND %s
			 GROUP BY categoria, accion
			 ORDER BY categoria, total DESC",
			$desde,
			$hasta
		) );
	}

	/**
	 * Entradas del log de una acción concreta en un rango de fechas
	 * (para el detalle de ediciones en los reportes).
	 */
	public static function entries_by_accion( $acciones, $desde, $hasta, $limit = 20 ) {
		global $wpdb;
		$table    = self::log_table();
		$acciones = (array) $acciones;
		$marcas   = implode( ', ', array_fill( 0, count( $acciones ), '%s' ) );

		return $wpdb->get_results( $wpdb->prepare(
			"SELECT fecha, usuario_login, descripcion, datos
			 FROM {$table}
			 WHERE accion IN ( {$marcas} ) AND fecha BETWEEN %s AND %s
			 ORDER BY fecha DESC
			 LIMIT %d",
			array_merge( $acciones, array( $desde, $hasta, $limit ) )
		) );
	}

	/**
	 * Usuarios más activos en un rango de fechas.
	 */
	public static function top_users( $desde, $hasta, $limit = 5 ) {
		global $wpdb;
		$table = self::log_table();

		return $wpdb->get_results( $wpdb->prepare(
			"SELECT usuario_login, COUNT(*) AS total
			 FROM {$table}
			 WHERE fecha BETWEEN %s AND %s AND usuario_login <> ''
			 GROUP BY usuario_login
			 ORDER BY total DESC
			 LIMIT %d",
			$desde,
			$hasta,
			$limit
		) );
	}

	/**
	 * Elimina entradas más antiguas que N días (retención).
	 */
	public static function purge_old_entries( $dias ) {
		global $wpdb;
		$table = self::log_table();
		$dias  = max( 1, (int) $dias );

		return $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$table} WHERE fecha < DATE_SUB(%s, INTERVAL %d DAY)",
			current_time( 'mysql' ),
			$dias
		) );
	}

	/**
	 * Elimina entradas del log según los mismos filtros que query_log.
	 * Sin filtros, vacía la tabla completa.
	 *
	 * @param array $args {categoria, usuario_id, desde, hasta, buscar}
	 * @return int Número de entradas eliminadas.
	 */
	public static function delete_log( $args = array() ) {
		global $wpdb;

		$defaults = array(
			'categoria'  => '',
			'usuario_id' => 0,
			'desde'      => '',
			'hasta'      => '',
			'buscar'     => '',
		);
		$args  = wp_parse_args( $args, $defaults );
		$table = self::log_table();

		$where  = array();
		$params = array();

		if ( $args['categoria'] ) {
			$where[]  = 'categoria = %s';
			$params[] = $args['categoria'];
		}
		if ( $args['usuario_id'] ) {
			$where[]  = 'usuario_id = %d';
			$params[] = (int) $args['usuario_id'];
		}
		if ( $args['desde'] ) {
			$where[]  = 'fecha >= %s';
			$params[] = $args['desde'] . ' 00:00:00';
		}
		if ( $args['hasta'] ) {
			$where[]  = 'fecha <= %s';
			$params[] = $args['hasta'] . ' 23:59:59';
		}
		if ( $args['buscar'] ) {
			$like     = '%' . $wpdb->esc_like( $args['buscar'] ) . '%';
			$where[]  = '(descripcion LIKE %s OR accion LIKE %s OR usuario_login LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		if ( empty( $where ) ) {
			// Sin filtros: vaciado completo.
			$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
			$wpdb->query( "TRUNCATE TABLE {$table}" );
			return $total;
		}

		$sql = "DELETE FROM {$table} WHERE " . implode( ' AND ', $where );
		return (int) $wpdb->query( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * Cuenta las entradas anteriores a N días (previsualización de la limpieza).
	 */
	public static function count_older_than( $dias ) {
		global $wpdb;
		$table = self::log_table();

		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE fecha < DATE_SUB(%s, INTERVAL %d DAY)",
			current_time( 'mysql' ),
			max( 0, (int) $dias )
		) );
	}

	/**
	 * Cuántos registros hay por tramo de antigüedad, para que el panel de
	 * limpieza pueda decir de antemano cuántos se borrarían.
	 *
	 * @return array dias => cantidad
	 */
	public static function contar_accion( $accion ) {
		global $wpdb;
		$table = self::log_table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE accion = %s", $accion ) );
	}

	public static function delete_por_accion( $accion ) {
		global $wpdb;
		$table = self::log_table();
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE accion = %s", $accion ) );
	}

	public static function resumen_antiguedad( $tramos = array( 1, 7, 30, 90, 180 ) ) {
		$resumen = array();
		foreach ( $tramos as $dias ) {
			$resumen[ (int) $dias ] = self::count_older_than( $dias );
		}
		return $resumen;
	}

	/**
	 * Elimina todos los reportes guardados.
	 *
	 * @return int Número de reportes eliminados.
	 */
	public static function delete_reports() {
		global $wpdb;
		$table = self::reports_table();

		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
		$wpdb->query( "TRUNCATE TABLE {$table}" );
		return $total;
	}

	/**
	 * Guarda un reporte generado.
	 */
	public static function save_report( $tipo, $periodo, $desde, $hasta, $contenido ) {
		global $wpdb;

		$wpdb->insert(
			self::reports_table(),
			array(
				'fecha'     => current_time( 'mysql' ),
				'tipo'      => $tipo,
				'periodo'   => $periodo,
				'desde'     => $desde,
				'hasta'     => $hasta,
				'contenido' => wp_json_encode( $contenido ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return $wpdb->insert_id;
	}

	/**
	 * Lista de reportes guardados (más recientes primero).
	 */
	public static function get_reports( $limit = 20 ) {
		global $wpdb;
		$table = self::reports_table();

		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} ORDER BY fecha DESC LIMIT %d",
			$limit
		) );
	}

	/**
	 * Obtiene un reporte por ID.
	 */
	public static function get_report( $id ) {
		global $wpdb;
		$table = self::reports_table();

		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) );
	}
}
