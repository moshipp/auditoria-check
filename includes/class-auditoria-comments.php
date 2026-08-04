<?php
/**
 * Auditoría de comentarios.
 *
 * Moderar comentarios es gestión administrativa como cualquier otra, y hasta
 * ahora no dejaba rastro: quién aprobó un comentario, quién editó el texto de
 * uno ya publicado o quién vació la papelera no aparecía en ninguna parte. Es
 * justo donde conviene mirar cuando aparece un enlace que nadie recuerda haber
 * autorizado.
 *
 * Se registran sobre todo las acciones de quien administra. Los comentarios
 * que llegan de fuera se registran también, salvo los que el propio WordPress
 * marca como spam nada más entrar: en un sitio con tráfico serían miles de
 * entradas al mes y taparían lo que sí importa.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Auditoria_Comments {

	/**
	 * Estado de los comentarios antes de editarlos, por ID.
	 */
	private static $antes = array();

	public static function init() {
		$settings = get_option( 'auditoria_check_settings', array() );
		$eventos  = isset( $settings['eventos_activos'] ) ? (array) $settings['eventos_activos'] : array();
		if ( ! in_array( 'comentarios', $eventos, true ) ) {
			return;
		}

		add_action( 'wp_insert_comment', array( __CLASS__, 'on_nuevo' ), 10, 2 );
		add_action( 'transition_comment_status', array( __CLASS__, 'on_cambio_estado' ), 10, 3 );
		// Filtro, no acción: es el único punto donde se ven a la vez los datos
		// nuevos y el comentario tal como estaba.
		add_filter( 'wp_update_comment_data', array( __CLASS__, 'capturar_antes' ), 10, 3 );
		add_action( 'edit_comment', array( __CLASS__, 'on_editado' ), 10, 2 );
		add_action( 'delete_comment', array( __CLASS__, 'on_borrado' ), 10, 2 );
	}

	/**
	 * Etiqueta legible del tipo de comentario.
	 *
	 * Las reseñas de WooCommerce son comentarios con otro tipo; llamarlas
	 * "comentario" en el log haría perder el rastro de quién toca las
	 * valoraciones de los productos, que es información comercial.
	 */
	private static function tipo( $comment ) {
		$tipo = isset( $comment->comment_type ) ? (string) $comment->comment_type : '';

		switch ( $tipo ) {
			case 'review':
				return 'reseña';
			case 'pingback':
				return 'pingback';
			case 'trackback':
				return 'trackback';
			default:
				return 'comentario';
		}
	}

	/**
	 * "reseña" es femenino y el resto de tipos son masculinos: sin esto las
	 * descripciones del log salen como "Nuevo reseña".
	 */
	private static function es_femenino( $comment ) {
		return 'reseña' === self::tipo( $comment );
	}

	/**
	 * Artículo indeterminado que concuerda con el tipo ("un" / "una").
	 */
	private static function un( $comment ) {
		return self::es_femenino( $comment ) ? 'una' : 'un';
	}

	/**
	 * Dónde estaba el comentario, para poder situarlo sin abrir la base.
	 */
	private static function donde( $comment ) {
		$post = get_post( (int) $comment->comment_post_ID );
		return $post ? sprintf( '"%s"', $post->post_title ) : sprintf( 'la entrada #%d', (int) $comment->comment_post_ID );
	}

	/**
	 * Autor legible: nombre y correo, o la cuenta si estaba identificado.
	 */
	private static function autor( $comment ) {
		$nombre = isset( $comment->comment_author ) ? (string) $comment->comment_author : '';
		$correo = isset( $comment->comment_author_email ) ? (string) $comment->comment_author_email : '';

		if ( ! empty( $comment->user_id ) ) {
			$user = get_userdata( (int) $comment->user_id );
			if ( $user ) {
				return $user->user_login;
			}
		}

		if ( $nombre && $correo ) {
			return sprintf( '%s <%s>', $nombre, $correo );
		}

		return $nombre ? $nombre : ( $correo ? $correo : 'anónimo' );
	}

	/**
	 * Nombre legible de un estado de comentario.
	 */
	private static function estado( $valor ) {
		$mapa = array(
			'1'          => 'aprobado',
			'approved'   => 'aprobado',
			'0'          => 'pendiente de moderación',
			'hold'       => 'pendiente de moderación',
			'unapproved' => 'pendiente de moderación',
			'spam'       => 'spam',
			'trash'      => 'papelera',
			'delete'     => 'eliminado',
		);

		$valor = (string) $valor;

		return isset( $mapa[ $valor ] ) ? $mapa[ $valor ] : $valor;
	}

	/**
	 * Comentario nuevo.
	 */
	public static function on_nuevo( $id, $comment ) {
		if ( ! is_object( $comment ) ) {
			return;
		}

		// El spam detectado automáticamente no se registra: son miles al mes en
		// cualquier sitio con tráfico y esconderían las acciones reales.
		if ( 'spam' === (string) $comment->comment_approved ) {
			return;
		}

		$tipo = self::tipo( $comment );

		Auditoria_Logger::log( 'comentarios', 'comentario_nuevo', sprintf(
			'%s %s de %s en %s (%s).',
			self::es_femenino( $comment ) ? 'Nueva' : 'Nuevo',
			$tipo,
			self::autor( $comment ),
			self::donde( $comment ),
			self::estado( $comment->comment_approved )
		), array(
			'objeto_id' => (int) $id,
		) );
	}

	/**
	 * Cambios de estado: aprobar, rechazar, marcar spam, papelera, restaurar.
	 *
	 * Es el evento importante de esta categoría: aquí se ve quién decidió que
	 * un comentario apareciera publicado en el sitio.
	 */
	public static function on_cambio_estado( $nuevo, $anterior, $comment ) {
		if ( ! is_object( $comment ) || $nuevo === $anterior ) {
			return;
		}

		Auditoria_Logger::log( 'comentarios', 'comentario_estado', sprintf(
			'Se cambió el estado de %s %s de %s en %s: %s → %s.',
			self::un( $comment ),
			self::tipo( $comment ),
			self::autor( $comment ),
			self::donde( $comment ),
			self::estado( $anterior ),
			self::estado( $nuevo )
		), array(
			'cambios'   => array(
				'Estado' => array(
					'antes'   => self::estado( $anterior ),
					'despues' => self::estado( $nuevo ),
				),
			),
			'objeto_id' => (int) $comment->comment_ID,
		) );
	}

	/**
	 * Guarda cómo estaba el comentario justo antes de que se sobrescriba.
	 */
	public static function capturar_antes( $data, $comment, $commentarr = array() ) {
		if ( is_array( $comment ) && isset( $comment['comment_ID'] ) ) {
			self::$antes[ (int) $comment['comment_ID'] ] = $comment;
		} elseif ( is_object( $comment ) && isset( $comment->comment_ID ) ) {
			self::$antes[ (int) $comment->comment_ID ] = (array) $comment;
		}

		return $data;
	}

	/**
	 * Edición de un comentario, campo a campo.
	 *
	 * Editar un comentario ya aprobado es la forma discreta de colar un enlace
	 * en una página que ya estaba revisada, así que interesa el detalle.
	 */
	public static function on_editado( $id, $data = array() ) {
		$id     = (int) $id;
		$previo = isset( self::$antes[ $id ] ) ? self::$antes[ $id ] : null;
		$actual = get_comment( $id );

		if ( ! $actual ) {
			return;
		}

		$campos = array(
			'comment_content'      => 'Contenido',
			'comment_author'       => 'Autor',
			'comment_author_email' => 'Correo del autor',
			'comment_author_url'   => 'Web del autor',
		);

		$cambios = array();
		if ( is_array( $previo ) ) {
			foreach ( $campos as $clave => $etiqueta ) {
				$antes   = isset( $previo[ $clave ] ) ? (string) $previo[ $clave ] : '';
				$despues = isset( $actual->$clave ) ? (string) $actual->$clave : '';

				if ( $antes === $despues ) {
					continue;
				}

				// El texto completo puede ser larguísimo: se recorta para que
				// el log siga siendo legible, conservando el principio.
				if ( 'comment_content' === $clave ) {
					$antes   = mb_substr( $antes, 0, 300 );
					$despues = mb_substr( $despues, 0, 300 );
				}

				$cambios[ $etiqueta ] = array(
					'antes'   => '' === $antes ? '(vacío)' : $antes,
					'despues' => '' === $despues ? '(vacío)' : $despues,
				);
			}
		}

		unset( self::$antes[ $id ] );

		// Sin diferencias reales no se registra nada: guardar sin cambiar nada
		// es ruido, y el cambio de estado ya lo cubre su propio evento.
		if ( ! $cambios ) {
			return;
		}

		Auditoria_Logger::log( 'comentarios', 'comentario_editado', sprintf(
			'Se editó %s %s de %s en %s.',
			self::un( $actual ),
			self::tipo( $actual ),
			self::autor( $actual ),
			self::donde( $actual )
		), array(
			'cambios'   => $cambios,
			'objeto_id' => $id,
		) );
	}

	/**
	 * Borrado definitivo (no la papelera, que es un cambio de estado).
	 */
	public static function on_borrado( $id, $comment = null ) {
		if ( ! is_object( $comment ) ) {
			$comment = get_comment( $id );
		}
		if ( ! is_object( $comment ) ) {
			return;
		}

		// El spam que se borra en bloque no interesa: sería una entrada por
		// cada comentario basura al vaciar la carpeta.
		if ( 'spam' === (string) $comment->comment_approved ) {
			return;
		}

		Auditoria_Logger::log( 'comentarios', 'comentario_borrado', sprintf(
			'Se eliminó definitivamente %s %s de %s en %s.',
			self::un( $comment ),
			self::tipo( $comment ),
			self::autor( $comment ),
			self::donde( $comment )
		), array(
			'cambios'   => array(
				'Contenido' => array(
					'antes'   => mb_substr( (string) $comment->comment_content, 0, 300 ),
					'despues' => '(eliminado)',
				),
			),
			'objeto_id' => (int) $id,
		) );
	}
}
