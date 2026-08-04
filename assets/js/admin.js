/**
 * Auditoría Check — interacciones del panel.
 */
( function () {
	'use strict';

	// Botón Imprimir / PDF en la vista de un reporte.
	var imprimir = document.getElementById( 'ac-imprimir' );
	if ( imprimir ) {
		imprimir.addEventListener( 'click', function () {
			window.print();
		} );
	}

	// Panel de limpieza del log.
	var toggleLimpieza = document.getElementById( 'ac-toggle-limpieza' );
	var panelLimpieza  = document.getElementById( 'ac-panel-limpieza' );
	var cancelar       = document.getElementById( 'ac-cancelar-limpieza' );
	var confirmarTodo  = document.getElementById( 'ac-confirmar-todo' );
	var formLimpieza   = document.getElementById( 'ac-form-limpieza' );

	if ( toggleLimpieza && panelLimpieza ) {
		toggleLimpieza.addEventListener( 'click', function () {
			panelLimpieza.hidden = ! panelLimpieza.hidden;
			if ( ! panelLimpieza.hidden ) {
				panelLimpieza.scrollIntoView( { behavior: 'smooth', block: 'nearest' } );
			}
		} );
	}

	if ( cancelar && panelLimpieza ) {
		cancelar.addEventListener( 'click', function () {
			panelLimpieza.hidden = true;
		} );
	}

	// El bloque de confirmación solo aparece al elegir "vaciar todo".
	if ( formLimpieza && confirmarTodo ) {
		formLimpieza.addEventListener( 'change', function ( e ) {
			if ( 'modo_limpieza' === e.target.name ) {
				confirmarTodo.hidden = ( 'todo' !== e.target.value );
			}
		} );

		formLimpieza.addEventListener( 'submit', function ( e ) {
			var modo = formLimpieza.querySelector( 'input[name="modo_limpieza"]:checked' );
			if ( ! modo ) {
				return;
			}
			var mensajes = {
				antiguedad: '¿Eliminar las entradas más antiguas del log? Esta acción no se puede deshacer.',
				filtro: '¿Eliminar todas las entradas que coinciden con los filtros aplicados? Esta acción no se puede deshacer.',
				todo: '¿Vaciar POR COMPLETO el log de auditoría? Esta acción no se puede deshacer.'
			};
			if ( ! window.confirm( mensajes[ modo.value ] ) ) {
				e.preventDefault();
			}
		} );
	}

	// El contador de "borrar entradas anteriores a N días" se actualiza al
	// escribir, para que nadie ejecute una limpieza que no borraría nada.
	var campoDias = document.getElementById( 'ac-limpiar-dias' );
	var pistaDias = document.getElementById( 'ac-hint-antiguedad' );
	if ( campoDias && pistaDias ) {
		var tramos = {};
		try {
			tramos = JSON.parse( campoDias.getAttribute( 'data-tramos' ) || '{}' );
		} catch ( e ) {
			tramos = {};
		}

		campoDias.addEventListener( 'input', function () {
			var dias = parseInt( campoDias.value, 10 );
			if ( ! dias || dias < 1 ) {
				return;
			}

			// Se usa el tramo conocido más cercano por debajo: da una cota
			// inferior honesta sin consultar al servidor en cada tecla.
			var claves = Object.keys( tramos ).map( Number ).sort( function ( a, b ) { return a - b; } );
			var ref = null;
			claves.forEach( function ( k ) {
				if ( k <= dias ) { ref = k; }
			} );

            if ( null === ref ) {
                pistaDias.textContent = '(se calculará al aplicar)';
                return;
            }

			var n = tramos[ ref ];
			if ( ! n ) {
				pistaDias.innerHTML = '<strong>(ninguno: no hay registros de más de ' + dias + ' días)</strong>';
			} else if ( ref === dias ) {
				pistaDias.textContent = '(se borrarían ' + n + ' registros)';
			} else {
				pistaDias.textContent = '(se borrarían como mucho ' + n + ' registros)';
			}
		} );
	}

	// Toggle "Ver cambios" en las filas del log (delegado en el documento).
	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.ac-toggle-cambios' );
		if ( ! btn ) {
			return;
		}

		var fila    = btn.closest( 'tr' );
		var detalle = fila && fila.nextElementSibling;
		if ( ! detalle || ! detalle.classList.contains( 'ac-cambios-row' ) ) {
			return;
		}

		var abierto = ! detalle.hidden;
		detalle.hidden = abierto;
		btn.setAttribute( 'aria-expanded', abierto ? 'false' : 'true' );
		btn.textContent = abierto ? 'Ver cambios' : 'Ocultar cambios';
	} );
} )();
