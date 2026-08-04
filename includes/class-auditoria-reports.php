<?php
/**
 * Generación de reportes: combina la instantánea de estado del sitio
 * con el resumen de actividad del log en el período elegido.
 * Incluye render HTML, descarga como archivo autónomo, correo y CSV.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Reports {

	/**
	 * Genera un reporte y lo guarda.
	 *
	 * @param string $periodo 'semanal' o 'mensual'.
	 * @param string $tipo    'manual' o 'automatico'.
	 * @return int ID del reporte guardado.
	 */
	public static function generate( $periodo = 'semanal', $tipo = 'manual' ) {
		$hasta = current_time( 'mysql' );
		$dias  = ( 'mensual' === $periodo ) ? 30 : 7;
		$desde = gmdate( 'Y-m-d H:i:s', strtotime( $hasta ) - $dias * DAY_IN_SECONDS );

		$contenido = array(
			'estado'           => Auditoria_Health::snapshot(),
			'actividad'        => Auditoria_DB::activity_summary( $desde, $hasta ),
			'usuarios_activos' => Auditoria_DB::top_users( $desde, $hasta ),
			'ediciones'        => Auditoria_DB::entries_by_accion( 'contenido_editado', $desde, $hasta, 20 ),
			'cambios_usuarios' => Auditoria_DB::entries_by_accion( array( 'perfil_actualizado', 'cambio_rol' ), $desde, $hasta, 20 ),
			'cambios_menus'    => Auditoria_DB::entries_by_accion( array( 'menu_creado', 'menu_actualizado', 'menu_eliminado', 'widgets_actualizados', 'widget_editado' ), $desde, $hasta, 20 ),
			'cambios_tienda'   => Auditoria_DB::entries_by_accion( array( 'producto_editado', 'cupon_editado', 'pedido_cambio_estado', 'ajuste_tienda', 'config_tienda_modificada' ), $desde, $hasta, 20 ),
		);

		$report_id = Auditoria_DB::save_report( $tipo, $periodo, $desde, $hasta, $contenido );

		Auditoria_Logger::log( 'nucleo', 'reporte_generado', sprintf(
			'Se generó un reporte %s (%s).',
			$periodo,
			'automatico' === $tipo ? 'automático' : 'manual'
		), array( 'reporte_id' => $report_id ) );

		// Envío por correo si está configurado.
		$settings = get_option( 'auditoria_check_settings', array() );
		if ( ! empty( $settings['enviar_email'] ) && ! empty( $settings['email_reporte'] ) ) {
			self::send_email( $report_id, $settings['email_reporte'] );
		}

		return $report_id;
	}

	/**
	 * Renderiza un reporte guardado como HTML (pantalla, correo y descarga).
	 *
	 * @param object $report Fila de la tabla de reportes.
	 * @return string HTML.
	 */
	public static function render_html( $report, $modo = 'completo' ) {
		$c = json_decode( $report->contenido, true );
		if ( ! $c ) {
			return '<p>Reporte ilegible.</p>';
		}

		// En modo "correo" se omite todo lo que convertiría el mensaje en un
		// mapa de ataque si el buzón se reenvía o se filtra: detalle de
		// vulnerabilidades, chequeos de exposición, nombre de la base de
		// datos y datos personales de usuarios y clientes.
		$resumido = ( 'correo' === $modo );
		if ( $resumido ) {
			// Todas las tablas de detalle llevan una columna Usuario, así que
			// ninguna debe viajar en el correo.
			unset( $c['cambios_usuarios'], $c['cambios_tienda'], $c['usuarios_activos'], $c['ediciones'], $c['cambios_menus'] );
			// La integridad del núcleo lista rutas de archivos comprometidos.
			unset( $c['estado']['integridad'] );
		}

		$estado  = $c['estado'];
		$general = $estado['general'];
		$nucleo  = $estado['nucleo'];
		$plugins = $estado['plugins'];
		$temas   = $estado['temas'];
		$users   = $estado['usuarios'];

		ob_start();
		?>
		<div class="ac-reporte">
			<h2>Reporte <?php echo esc_html( $report->periodo ); ?> — <?php echo esc_html( $general['sitio'] ); ?></h2>
			<p class="ac-reporte-meta">
				<strong>Período:</strong>
				<?php echo esc_html( mysql2date( 'd/m/Y H:i', $report->desde ) ); ?> —
				<?php echo esc_html( mysql2date( 'd/m/Y H:i', $report->hasta ) ); ?>
				&nbsp;·&nbsp; <strong>Generado:</strong> <?php echo esc_html( mysql2date( 'd/m/Y H:i', $report->fecha ) ); ?>
				(<?php echo 'automatico' === $report->tipo ? 'automático' : 'manual'; ?>)
			</p>

			<div class="ac-stats">
				<div class="ac-stat">
					<div class="ac-stat-value"><?php echo esc_html( $nucleo['version_actual'] ); ?></div>
					<div class="ac-stat-label">Versión de WordPress</div>
				</div>
				<div class="ac-stat">
					<div class="ac-stat-value"><?php echo esc_html( $plugins['total'] ); ?></div>
					<div class="ac-stat-label">Plugins instalados</div>
				</div>
				<div class="ac-stat">
					<div class="ac-stat-value <?php echo $plugins['desactualizados'] > 0 ? 'is-warn' : 'is-ok'; ?>"><?php echo esc_html( $plugins['desactualizados'] ); ?></div>
					<div class="ac-stat-label">Plugins desactualizados</div>
				</div>
				<div class="ac-stat">
					<div class="ac-stat-value <?php echo $temas['desactualizados'] > 0 ? 'is-warn' : 'is-ok'; ?>"><?php echo esc_html( $temas['desactualizados'] ); ?></div>
					<div class="ac-stat-label">Temas desactualizados</div>
				</div>
				<div class="ac-stat">
					<div class="ac-stat-value"><?php echo esc_html( $users['total'] ); ?></div>
					<div class="ac-stat-label">Usuarios</div>
				</div>
				<?php if ( isset( $estado['rendimiento']['respuesta_ms'] ) && null !== $estado['rendimiento']['respuesta_ms'] ) : ?>
					<div class="ac-stat">
						<div class="ac-stat-value <?php echo $estado['rendimiento']['respuesta_ms'] < 800 ? 'is-ok' : 'is-warn'; ?>"><?php echo esc_html( $estado['rendimiento']['respuesta_ms'] ); ?> <small style="font-size:13px">ms</small></div>
						<div class="ac-stat-label">Respuesta del sitio</div>
					</div>
				<?php endif; ?>
				<?php if ( isset( $estado['integridad'] ) ) : ?>
					<div class="ac-stat">
						<div class="ac-stat-value <?php echo 'ok' === $estado['integridad']['estado'] ? 'is-ok' : 'is-warn'; ?>">
							<?php echo 'ok' === $estado['integridad']['estado'] ? 'OK' : (int) ( count( $estado['integridad']['modificados'] ) + count( $estado['integridad']['faltantes'] ) ); ?>
						</div>
						<div class="ac-stat-label">Integridad del núcleo</div>
					</div>
				<?php endif; ?>
				<?php if ( isset( $estado['vulnerabilidades'] ) && 'sin_token' !== $estado['vulnerabilidades']['estado'] ) : ?>
					<div class="ac-stat">
						<div class="ac-stat-value <?php echo 'ok' === $estado['vulnerabilidades']['estado'] ? 'is-ok' : 'is-warn'; ?>">
							<?php
							if ( 'ok' === $estado['vulnerabilidades']['estado'] ) {
								echo 'OK';
							} elseif ( 'error' === $estado['vulnerabilidades']['estado'] ) {
								echo '?';
							} else {
								echo (int) $estado['vulnerabilidades']['total'];
							}
							?>
						</div>
						<div class="ac-stat-label">Vulnerabilidades</div>
					</div>
				<?php endif; ?>
			</div>

			<?php
			// Resumen de hallazgos: lo que exige actuar, antes que el inventario.
			$hallazgos = array();
			if ( $plugins['desactualizados'] > 0 ) {
				$hallazgos[] = sprintf( '%d plugin(s) desactualizado(s)', $plugins['desactualizados'] );
			}
			if ( $temas['desactualizados'] > 0 ) {
				$hallazgos[] = sprintf( '%d tema(s) desactualizado(s)', $temas['desactualizados'] );
			}
			if ( 'Sí' === $nucleo['actualizacion_pendiente'] ) {
				$hallazgos[] = 'actualización del núcleo pendiente';
			}
			if ( ! empty( $estado['vulnerabilidades']['total'] ) ) {
				$hallazgos[] = sprintf( '%d vulnerabilidad(es) conocida(s)', $estado['vulnerabilidades']['total'] );
			}
			if ( isset( $estado['integridad']['estado'] ) && 'ok' !== $estado['integridad']['estado'] ) {
				$hallazgos[] = 'archivos del núcleo modificados o faltantes';
			}
			$avisos_seg = 0;
			foreach ( ( isset( $estado['seguridad'] ) ? (array) $estado['seguridad'] : array() ) as $chk ) {
				if ( 'aviso' === $chk['estado'] ) {
					$avisos_seg++;
				}
			}
			// El detalle de exposición no viaja por correo; su recuento tampoco.
			if ( $avisos_seg && ! $resumido ) {
				$hallazgos[] = sprintf( '%d chequeo(s) de seguridad en aviso', $avisos_seg );
			}
			$avisos_rend = 0;
			if ( ! empty( $estado['rendimiento']['metricas'] ) ) {
				foreach ( $estado['rendimiento']['metricas'] as $met ) {
					if ( 'aviso' === $met['estado'] ) {
						$avisos_rend++;
					}
				}
			}
			if ( $avisos_rend ) {
				$hallazgos[] = sprintf( '%d métrica(s) de rendimiento en aviso', $avisos_rend );
			}
			?>
			<div class="ac-hallazgos <?php echo $hallazgos ? '' : 'is-limpio'; ?>">
				<?php if ( $hallazgos ) : ?>
					<strong>Se detectaron <?php echo count( $hallazgos ); ?> punto(s) que requieren atención:</strong>
					<ul>
						<?php foreach ( $hallazgos as $h ) : ?>
							<li><?php echo esc_html( ucfirst( $h ) ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<strong>Sin hallazgos: el sitio está al día y no se detectaron avisos.</strong>
				<?php endif; ?>
			</div>

			<h3>Estado general de WordPress</h3>
			<div class="ac-table-scroll"><table class="ac-table">
				<tbody>
					<tr><td>Sitio</td><td><?php echo esc_html( $general['sitio'] ); ?> (<?php echo esc_html( $general['url'] ); ?>)</td></tr>
					<tr>
						<td>Actualización del núcleo</td>
						<td>
							<?php if ( 'Sí' === $nucleo['actualizacion_pendiente'] ) : ?>
								<span class="ac-badge aviso">Pendiente: versión <?php echo esc_html( $nucleo['version_disponible'] ); ?></span>
							<?php else : ?>
								<span class="ac-badge ok">Al día</span>
							<?php endif; ?>
						</td>
					</tr>
					<tr><td>PHP / MySQL</td><td><?php echo esc_html( $general['php_version'] ); ?> / <?php echo esc_html( $general['db_version'] ); ?></td></tr>
					<tr><td>Tema activo</td><td><?php echo esc_html( $temas['tema_activo'] ); ?></td></tr>
					<tr><td>Zona horaria</td><td><?php echo esc_html( $general['zona_horaria'] ); ?></td></tr>
					<tr><td>Usuarios por rol</td><td>
						<?php
						$partes = array();
						foreach ( $users['por_rol'] as $rol => $n ) {
							$partes[] = esc_html( "$rol: $n" );
						}
						echo $partes ? implode( ' · ', $partes ) : esc_html( $users['total'] );
						?>
					</td></tr>
				</tbody>
			</table></div>

			<h3>Plugins</h3>
			<p class="ac-resumen-linea">
				<strong>Instalados:</strong> <?php echo esc_html( $plugins['total'] ); ?> ·
				<strong>Activos:</strong> <?php echo esc_html( $plugins['activos'] ); ?> ·
				<strong>Inactivos:</strong> <?php echo esc_html( $plugins['inactivos'] ); ?> ·
				<strong>Desactualizados:</strong>
				<?php if ( $plugins['desactualizados'] > 0 ) : ?>
					<span class="ac-badge aviso"><?php echo esc_html( $plugins['desactualizados'] ); ?></span>
				<?php else : ?>
					<span class="ac-badge ok">0</span>
				<?php endif; ?>
			</p>

			<?php if ( ! empty( $plugins['lista_desactualizados'] ) ) : ?>
				<div class="ac-table-scroll"><table class="ac-table">
					<thead><tr><th>Plugin desactualizado</th><th>Versión actual</th><th>Versión disponible</th><th>Activo</th></tr></thead>
					<tbody>
						<?php foreach ( $plugins['lista_desactualizados'] as $p ) : ?>
							<tr>
								<td><?php echo esc_html( $p['nombre'] ); ?></td>
								<td><?php echo esc_html( $p['version_actual'] ); ?></td>
								<td><strong><?php echo esc_html( $p['version_disponible'] ); ?></strong></td>
								<td><?php echo esc_html( $p['activo'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php endif; ?>

			<h3>Temas</h3>
			<p class="ac-resumen-linea">
				<strong>Instalados:</strong> <?php echo esc_html( $temas['total'] ); ?> ·
				<strong>Desactualizados:</strong>
				<?php if ( $temas['desactualizados'] > 0 ) : ?>
					<span class="ac-badge aviso"><?php echo esc_html( $temas['desactualizados'] ); ?></span>
				<?php else : ?>
					<span class="ac-badge ok">0</span>
				<?php endif; ?>
			</p>

			<?php if ( ! empty( $temas['lista_desactualizados'] ) ) : ?>
				<div class="ac-table-scroll"><table class="ac-table">
					<thead><tr><th>Tema desactualizado</th><th>Versión actual</th><th>Versión disponible</th></tr></thead>
					<tbody>
						<?php foreach ( $temas['lista_desactualizados'] as $t ) : ?>
							<tr>
								<td><?php echo esc_html( $t['nombre'] ); ?></td>
								<td><?php echo esc_html( $t['version_actual'] ); ?></td>
								<td><strong><?php echo esc_html( $t['version_disponible'] ); ?></strong></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php endif; ?>

			<?php if ( ! empty( $estado['woocommerce'] ) ) : $woo = $estado['woocommerce']; ?>
				<h3>WooCommerce</h3>
				<div class="ac-table-scroll"><table class="ac-table">
					<tbody>
						<tr><td>Versión de WooCommerce</td><td><?php echo esc_html( $woo['version'] ); ?></td></tr>
						<tr><td>Moneda de la tienda</td><td><?php echo esc_html( $woo['moneda'] ); ?></td></tr>
						<tr><td>Productos publicados</td><td><?php echo esc_html( number_format_i18n( $woo['productos_publicados'] ) ); ?></td></tr>
						<tr><td>Pedidos (últimos 30 días)</td><td><?php echo esc_html( number_format_i18n( $woo['pedidos_30_dias'] ) ); ?></td></tr>
					</tbody>
				</table></div>
			<?php endif; ?>

			<?php if ( ! $resumido ) : ?>
			<h3>Chequeos de seguridad</h3>
			<div class="ac-table-scroll"><table class="ac-table">
				<thead><tr><th>Chequeo</th><th>Estado</th><th>Detalle</th></tr></thead>
				<tbody>
					<?php foreach ( $estado['seguridad'] as $check ) : ?>
						<tr>
							<td><?php echo esc_html( $check['chequeo'] ); ?></td>
							<td><span class="ac-badge <?php echo esc_attr( $check['estado'] ); ?>"><?php echo 'ok' === $check['estado'] ? 'OK' : 'Aviso'; ?></span></td>
							<td><?php echo esc_html( $check['detalle'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table></div>
			<?php endif; ?>

			<?php if ( ! empty( $estado['rendimiento']['metricas'] ) ) : ?>
				<h3>Rendimiento y velocidad</h3>
				<div class="ac-table-scroll"><table class="ac-table">
					<thead><tr><th>Métrica</th><th>Valor</th><th>Estado</th><th>Detalle</th></tr></thead>
					<tbody>
						<?php foreach ( $estado['rendimiento']['metricas'] as $m ) : ?>
							<tr>
								<td><?php echo esc_html( $m['metrica'] ); ?></td>
								<td><strong><?php echo esc_html( $m['valor'] ); ?></strong></td>
								<td><span class="ac-badge <?php echo esc_attr( $m['estado'] ); ?>"><?php echo 'ok' === $m['estado'] ? 'OK' : 'Aviso'; ?></span></td>
								<td><?php echo esc_html( $m['detalle'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php endif; ?>

			<?php if ( isset( $estado['integridad'] ) ) : $int = $estado['integridad']; ?>
				<h3>Integridad del núcleo de WordPress</h3>
				<?php if ( $int['error'] ) : ?>
					<p class="ac-resumen-linea"><span class="ac-badge aviso">Aviso</span> <?php echo esc_html( $int['error'] ); ?></p>
				<?php elseif ( 'ok' === $int['estado'] ) : ?>
					<p class="ac-resumen-linea">
						<span class="ac-badge ok">OK</span>
						Los <strong><?php echo esc_html( number_format_i18n( $int['verificados'] ) ); ?></strong> archivos del núcleo coinciden con los checksums oficiales de WordPress.org. No hay archivos modificados ni faltantes.
					</p>
				<?php else : ?>
					<p class="ac-resumen-linea">
						<span class="ac-badge aviso">Aviso</span>
						Se verificaron <strong><?php echo esc_html( number_format_i18n( $int['verificados'] ) ); ?></strong> archivos:
						<strong><?php echo count( $int['modificados'] ); ?></strong> modificados y
						<strong><?php echo count( $int['faltantes'] ); ?></strong> faltantes.
						Un archivo del núcleo alterado puede indicar una infección — revísalo cuanto antes.
					</p>
					<div class="ac-table-scroll"><table class="ac-table">
						<thead><tr><th>Archivo</th><th>Problema</th></tr></thead>
						<tbody>
							<?php foreach ( array_slice( $int['modificados'], 0, 15 ) as $f ) : ?>
								<tr><td><code><?php echo esc_html( $f ); ?></code></td><td><span class="ac-badge aviso">Modificado</span></td></tr>
							<?php endforeach; ?>
							<?php foreach ( array_slice( $int['faltantes'], 0, 15 ) as $f ) : ?>
								<tr><td><code><?php echo esc_html( $f ); ?></code></td><td><span class="ac-badge aviso">Faltante</span></td></tr>
							<?php endforeach; ?>
						</tbody>
					</table></div>
					<?php $ocultos = count( $int['modificados'] ) + count( $int['faltantes'] ) - 30; ?>
					<?php if ( $ocultos > 0 ) : ?>
						<p class="ac-resumen-linea">… y <?php echo esc_html( $ocultos ); ?> archivos más.</p>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( ! empty( $int['nota'] ) ) : ?>
					<p class="ac-resumen-linea"><em>Nota: <?php echo esc_html( $int['nota'] ); ?></em></p>
				<?php endif; ?>
			<?php endif; ?>

			<?php if ( isset( $estado['vulnerabilidades'] ) && $resumido && 'sin_token' !== $estado['vulnerabilidades']['estado'] ) : ?>
				<h3>Vulnerabilidades conocidas (WPScan)</h3>
				<p class="ac-resumen-linea">
					<?php if ( 'aviso' === $estado['vulnerabilidades']['estado'] ) : ?>
						<span class="ac-badge aviso"><?php echo esc_html( $estado['vulnerabilidades']['total'] ); ?></span>
						vulnerabilidades afectan a componentes instalados. El detalle está disponible en el panel.
					<?php elseif ( 'error' === $estado['vulnerabilidades']['estado'] ) : ?>
						<span class="ac-badge aviso">Sin comprobar</span> El chequeo no pudo completarse; revísalo en el panel.
					<?php else : ?>
						<span class="ac-badge ok">OK</span> Sin vulnerabilidades conocidas.
					<?php endif; ?>
				</p>
			<?php endif; ?>

			<?php if ( isset( $estado['vulnerabilidades'] ) && ! $resumido ) : $vulns = $estado['vulnerabilidades']; ?>
				<h3>Vulnerabilidades conocidas (WPScan)</h3>
				<?php if ( 'sin_token' === $vulns['estado'] ) : ?>
					<p class="ac-resumen-linea">Este chequeo está inactivo. Configura tu token gratuito de WPScan en la pestaña <em>Seguridad</em> para comparar el núcleo, los plugins y los temas contra la base de datos de vulnerabilidades conocidas.</p>
				<?php elseif ( 'error' === $vulns['estado'] && empty( $vulns['items'] ) ) : ?>
					<p class="ac-resumen-linea"><span class="ac-badge aviso">Aviso</span> <?php echo esc_html( $vulns['error'] ); ?></p>
				<?php elseif ( 'ok' === $vulns['estado'] ) : ?>
					<p class="ac-resumen-linea">
						<span class="ac-badge ok">OK</span>
						No se encontraron vulnerabilidades conocidas. Se consultaron <strong><?php echo esc_html( $vulns['consultados'] ); ?></strong> componentes (núcleo, plugins y temas) en la base de datos de WPScan.
					</p>
				<?php else : ?>
					<p class="ac-resumen-linea">
						<span class="ac-badge aviso"><?php echo esc_html( $vulns['total'] ); ?></span>
						Se encontraron vulnerabilidades conocidas que afectan a las versiones instaladas. Actualiza o reemplaza los componentes afectados cuanto antes.
					</p>
					<div class="ac-table-scroll"><table class="ac-table">
						<thead><tr><th>Componente</th><th>Tipo</th><th>Versión instalada</th><th>Vulnerabilidad</th><th>Corregida en</th></tr></thead>
						<tbody>
							<?php foreach ( $vulns['items'] as $vu ) : ?>
								<tr>
									<td><?php echo esc_html( $vu['componente'] ); ?></td>
									<td><?php echo esc_html( $vu['tipo'] ); ?></td>
									<td><?php echo esc_html( $vu['version'] ); ?></td>
									<td><?php echo esc_html( $vu['titulo'] ); ?></td>
									<td>
										<?php if ( 'sin corrección conocida' === $vu['corregida_en'] ) : ?>
											<span class="ac-badge aviso"><?php echo esc_html( $vu['corregida_en'] ); ?></span>
										<?php else : ?>
											<strong><?php echo esc_html( $vu['corregida_en'] ); ?></strong>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table></div>
					<?php if ( $vulns['error'] ) : ?>
						<p class="ac-resumen-linea"><em>Nota: <?php echo esc_html( $vulns['error'] ); ?></em></p>
					<?php endif; ?>
				<?php endif; ?>
			<?php endif; ?>

			<h3>Actividad del período</h3>
			<?php if ( empty( $c['actividad'] ) ) : ?>
				<p class="ac-resumen-linea">No se registró actividad administrativa en este período.</p>
			<?php else : ?>
				<div class="ac-table-scroll"><table class="ac-table">
					<thead><tr><th>Categoría</th><th>Acción</th><th>Total</th></tr></thead>
					<tbody>
						<?php foreach ( $c['actividad'] as $row ) : $row = (array) $row; ?>
							<tr>
								<td><?php echo esc_html( $row['categoria'] ); ?></td>
								<td><?php echo esc_html( $row['accion'] ); ?></td>
								<td><?php echo esc_html( $row['total'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php endif; ?>

			<?php if ( ! empty( $c['ediciones'] ) ) : ?>
				<h3>Ediciones de contenido (antes → después)</h3>
				<?php self::render_cambios_table( $c['ediciones'] ); ?>
			<?php endif; ?>

			<?php if ( ! empty( $c['cambios_usuarios'] ) ) : ?>
				<h3>Cambios en usuarios (antes → después)</h3>
				<?php self::render_cambios_table( $c['cambios_usuarios'] ); ?>
			<?php endif; ?>

			<?php if ( ! empty( $c['cambios_menus'] ) ) : ?>
				<h3>Menús y widgets (antes → después)</h3>
				<?php self::render_cambios_table( $c['cambios_menus'] ); ?>
			<?php endif; ?>

			<?php if ( ! empty( $c['cambios_tienda'] ) ) : ?>
				<h3>Tienda WooCommerce (antes → después)</h3>
				<?php self::render_cambios_table( $c['cambios_tienda'] ); ?>
			<?php endif; ?>

			<?php if ( ! empty( $c['usuarios_activos'] ) ) : ?>
				<h3>Usuarios más activos</h3>
				<div class="ac-table-scroll"><table class="ac-table">
					<thead><tr><th>Usuario</th><th>Acciones registradas</th></tr></thead>
					<tbody>
						<?php foreach ( $c['usuarios_activos'] as $u ) : $u = (array) $u; ?>
							<tr>
								<td><?php echo esc_html( $u['usuario_login'] ); ?></td>
								<td><?php echo esc_html( $u['total'] ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table></div>
			<?php endif; ?>

			<?php if ( ! $resumido && ! empty( $estado['servidor'] ) ) : ?>
			<h3>Servidor</h3>
			<div class="ac-table-scroll"><table class="ac-table">
				<tbody>
					<?php foreach ( $estado['servidor'] as $k => $v ) : ?>
						<tr><td><?php echo esc_html( ucfirst( str_replace( '_', ' ', $k ) ) ); ?></td><td><?php echo esc_html( $v ); ?></td></tr>
					<?php endforeach; ?>
				</tbody>
			</table></div>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Tabla de entradas del log con detalle antes → después
	 * (ediciones de contenido y cambios en usuarios).
	 *
	 * @param array $entradas Filas del log (fecha, usuario_login, descripcion, datos).
	 */
	private static function render_cambios_table( $entradas ) {
		?>
		<div class="ac-table-scroll"><table class="ac-table">
			<thead><tr><th style="width:120px">Fecha</th><th style="width:110px">Usuario</th><th>Cambio</th></tr></thead>
			<tbody>
				<?php foreach ( $entradas as $e ) : ?>
					<?php
					$e       = (array) $e;
					$datos   = json_decode( $e['datos'], true );
					$cambios = ( $datos && ! empty( $datos['cambios'] ) ) ? $datos['cambios'] : array();
					?>
					<tr>
						<td><?php echo esc_html( mysql2date( 'd/m/Y H:i', $e['fecha'] ) ); ?></td>
						<td><?php echo $e['usuario_login'] ? esc_html( $e['usuario_login'] ) : '<em>sistema</em>'; ?></td>
						<td>
							<?php echo esc_html( $e['descripcion'] ); ?>
							<?php foreach ( $cambios as $campo => $valores ) : ?>
								<br><small><strong><?php echo esc_html( $campo ); ?>:</strong>
								<?php echo esc_html( isset( $valores['antes'] ) ? $valores['antes'] : '' ); ?> → <?php echo esc_html( isset( $valores['despues'] ) ? $valores['despues'] : '' ); ?></small>
							<?php endforeach; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table></div>
		<?php
	}

	/**
	 * CSS embebido para el correo y la descarga del reporte
	 * (mismo lenguaje visual que el panel).
	 */
	private static function report_css() {
		return '
			body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #101828; background: #f6f7f9; margin: 0; padding: 24px; }
			.ac-reporte { max-width: 860px; margin: 0 auto; background: #fff; border: 1px solid #e4e7ec; border-radius: 12px; padding: 28px 32px; }
			.ac-reporte h2 { margin: 0 0 4px; font-size: 20px; }
			.ac-reporte-meta { color: #667085; font-size: 13px; margin: 0 0 20px; }
			.ac-reporte h3 { margin: 26px 0 10px; font-size: 15px; }
			.ac-resumen-linea { color: #667085; font-size: 13px; margin: 0 0 10px; }
			.ac-resumen-linea strong { color: #101828; }
			.ac-stats { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 8px; }
			.ac-stat { flex: 1 1 140px; border: 1px solid #e4e7ec; border-radius: 10px; padding: 12px 16px; }
			.ac-stat-value { font-size: 24px; font-weight: 700; }
			.ac-stat-value.is-warn { color: #b42318; }
			.ac-stat-value.is-ok { color: #027a48; }
			.ac-stat-label { font-size: 12px; color: #667085; margin-top: 2px; }
			.ac-table { width: 100%; border-collapse: collapse; font-size: 13px; margin-bottom: 8px; }
			.ac-table th { text-align: left; padding: 9px 12px; background: #fafbfc; border-bottom: 1px solid #e4e7ec; color: #667085; font-size: 11px; text-transform: uppercase; letter-spacing: 0.03em; }
			.ac-table td { padding: 9px 12px; border-bottom: 1px solid #eef0f3; vertical-align: top; }
			.ac-badge { display: inline-block; padding: 2px 10px; border-radius: 99px; font-size: 12px; font-weight: 600; }
			.ac-badge.ok { background: #ecfdf3; color: #027a48; }
			.ac-badge.aviso { background: #fef3f2; color: #b42318; }
			.ac-table-scroll { overflow-x: auto; -webkit-overflow-scrolling: touch; }
			.ac-hallazgos { padding: 14px 16px; margin-bottom: 18px; border: 1px solid #fecdca; border-radius: 12px; background: #fffbfa; }
			.ac-hallazgos.is-limpio { border-color: #a6f4c5; background: #ecfdf3; }
			.ac-hallazgos ul { margin: 8px 0 0; padding-left: 18px; }
			.ac-hallazgos li { font-size: 13px; margin-bottom: 4px; }
			@media (max-width: 600px) {
				body { padding: 10px; }
				.ac-reporte { padding: 18px 14px; border-radius: 0; }
				.ac-table { font-size: 12px; }
				.ac-table th, .ac-table td { padding: 7px 8px; }
				.ac-stat { flex: 1 1 45%; }
			}
			@media print { body { background: #fff; padding: 0; } .ac-reporte { border: none; padding: 0; } .ac-table tr { page-break-inside: avoid; } }
		';
	}

	/**
	 * Documento HTML completo y autónomo de un reporte (correo y descarga).
	 */
	public static function standalone_html( $report, $modo = 'completo' ) {
		$titulo = sprintf(
			'Reporte %s de auditoría — %s — %s',
			$report->periodo,
			get_bloginfo( 'name' ),
			mysql2date( 'd/m/Y', $report->fecha )
		);

		return '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<title>' . esc_html( $titulo ) . '</title>'
			. '<style>' . self::report_css() . '</style>'
			. '</head><body>' . self::render_html( $report, $modo ) . '</body></html>';
	}

	/**
	 * Envía la descarga de un reporte como archivo HTML autónomo.
	 */
	public static function download_html( $report_id ) {
		$report = Auditoria_DB::get_report( $report_id );
		if ( ! $report ) {
			wp_die( 'El reporte no existe.' );
		}

		$filename = sprintf(
			'reporte-auditoria-%s-%s.html',
			$report->periodo,
			mysql2date( 'Y-m-d', $report->fecha )
		);

		header( 'Content-Type: text/html; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		echo self::standalone_html( $report ); // phpcs:ignore WordPress.Security.EscapeOutput -- documento generado internamente, escapado en origen.
		exit;
	}

	/**
	 * Envía un reporte por correo.
	 */
	public static function send_email( $report_id, $to ) {
		$report = Auditoria_DB::get_report( $report_id );
		if ( ! $report ) {
			return false;
		}

		$asunto = sprintf(
			'[%s] Reporte %s de auditoría — %s',
			get_bloginfo( 'name' ),
			$report->periodo,
			mysql2date( 'd/m/Y', $report->fecha )
		);

		$html  = self::standalone_html( $report, 'correo' );
		$html .= '<p style="font-family:sans-serif;font-size:12px;color:#667085;max-width:860px;margin:12px auto">'
			. 'Por seguridad, este correo omite el detalle de vulnerabilidades, los chequeos de exposición y los datos de usuarios. '
			. 'Consulta el reporte completo en el panel: <a href="' . esc_url( admin_url( 'admin.php?page=auditoria-check&tab=reportes&ver=' . (int) $report->id ) ) . '">Auditoría Check → Reportes</a>.'
			. '</p>';

		return wp_mail( $to, $asunto, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
	}

	/**
	 * Neutraliza celdas que las hojas de cálculo interpretarían como fórmula.
	 * Un nombre de usuario puede empezar por "-" o "@" (sanitize_user los
	 * admite), y Excel ejecutaría el contenido al abrir el archivo.
	 */
	private static function csv_seguro( $valor ) {
		$valor = (string) $valor;
		if ( '' !== $valor && false !== strpos( "=+-@\t\r", $valor[0] ) ) {
			return "'" . $valor;
		}
		return $valor;
	}

	/**
	 * Exporta el log filtrado a CSV y lo envía al navegador.
	 */
	public static function export_csv( $args = array() ) {
		$args['por_pagina'] = 10000;
		$args['pagina']     = 1;
		$result = Auditoria_DB::query_log( $args );

		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="auditoria-log-' . gmdate( 'Y-m-d' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		// BOM para que Excel abra el UTF-8 correctamente.
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'Fecha', 'Usuario', 'Rol', 'IP', 'Categoría', 'Acción', 'Descripción' ) );

		foreach ( $result['items'] as $row ) {
			fputcsv( $out, array_map( array( __CLASS__, 'csv_seguro' ), array(
				$row->fecha,
				$row->usuario_login,
				$row->rol,
				$row->ip,
				$row->categoria,
				$row->accion,
				$row->descripcion,
			) ) );
		}

		fclose( $out );
		exit;
	}
}
