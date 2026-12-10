=== Auditoría Check ===
Contributors: licenciadigital
Tags: auditoria, log, seguridad, reportes, actividad
Requires at least: 5.8
Tested up to: 6.7
Requires PHP: 7.4
Stable tag: 1.19.0
License: GPLv2 or later

Registra todos los movimientos de la gestión administrativa de WordPress y genera reportes semanales o mensuales del estado general del sitio.

== Description ==

Auditoría Check mantiene un log completo de la actividad administrativa del sitio y permite generar reportes de estado, de forma manual o automática.

**Log de auditoría** — registra con fecha, usuario, rol e IP:

* Sesiones: inicios, cierres e intentos fallidos de inicio de sesión
* Usuarios: creación, edición de perfil, cambios de rol, eliminación, solicitudes de restablecer contraseña
* Plugins: instalación, activación, desactivación, actualización y eliminación
* Temas: cambio de tema, instalación y actualización
* Contenido: publicación, actualización, papelera, restauración y eliminación de entradas y páginas
* Comentarios: moderación, edición, borrado y reseñas de producto
* Medios: subida y eliminación de archivos
* Ajustes: cambios en las opciones principales de WordPress
* Núcleo: actualizaciones de WordPress y traducciones
* Menús y widgets: modificaciones
* WooCommerce: productos, pedidos, cupones, ajustes de la tienda, webhooks y claves de la API REST

Incluye filtros por categoría, usuario, rango de fechas y búsqueda de texto, además de exportación a CSV.

**Reportes** — semanal (7 días) o mensual (30 días), manual o automático vía WP-Cron, con envío opcional por correo. Cada reporte incluye:

* Estado general de WordPress: versión, actualización del núcleo pendiente, PHP/MySQL, tema activo, usuarios por rol
* Plugins: total instalados, activos, inactivos y desactualizados (con detalle de versiones)
* Temas: instalados y desactualizados
* Chequeos de seguridad: HTTPS, WP_DEBUG, editor de archivos, usuario "admin", registro abierto, indexación, actualizaciones automáticas
* Rendimiento y velocidad: tiempo de respuesta del sitio, velocidad de la base de datos, carga del servidor, memoria PHP, tamaño de la base de datos, opciones autoload, revisiones acumuladas, transients expirados y caché de objetos
* Integridad del núcleo: verificación de los archivos de WordPress contra los checksums oficiales de WordPress.org (detecta archivos modificados o faltantes)
* Resumen de la actividad administrativa del período y usuarios más activos
* Información del servidor

**Ajustes**

* Selección de categorías de eventos a registrar
* Retención del log en días (limpieza automática diaria)
* Programación del reporte automático (desactivado, semanal o mensual)
* Correo de destino para los reportes

== Installation ==

1. Sube la carpeta `auditoria-check` a `/wp-content/plugins/`.
2. Activa el plugin desde el menú "Plugins".
3. Entra al menú "Auditoría Check" del panel de administración.

== Changelog ==

= 1.19.0 — protección del checkout =
* Bloqueo manual temporal, observación y bloqueo automático de envíos del checkout, con historial. La protección está apagada de inicio.

= 1.18.0 — comentarios =
Los comentarios eran el único apartado de la gestión del sitio que no dejaba rastro alguno: quién aprobó un comentario, quién editó el texto de uno ya publicado o quién vació la papelera no aparecía en ninguna parte.

**Auditoría (categoría nueva "Comentarios")**

* Comentarios nuevos, con su estado inicial y quién los envía.
* Cambios de estado —aprobar, rechazar, marcar como spam, papelera, restaurar— **con el nombre de quien los hizo**. Es el evento que faltaba: aprobar un comentario es decidir qué aparece publicado en el sitio.
* Ediciones campo a campo con el antes y el después del contenido, el autor, su correo y su web. Editar un comentario que ya estaba aprobado es la forma discreta de colar un enlace en una página que ya se había revisado.
* Borrados definitivos, conservando el texto de lo que se eliminó.
* Las reseñas de producto de WooCommerce se distinguen de los comentarios normales, porque son información comercial y conviene ver aparte quién toca las valoraciones.
* El spam que WordPress detecta solo no se registra: serían miles de entradas al mes tapando lo que sí importa.

**Endurecimiento (sección nueva "Comentarios" en Seguridad)**

* Captcha de Cloudflare Turnstile en el formulario, con las mismas claves del acceso. Quien puede moderar queda exento, para no quedarte fuera al responder desde la propia entrada.
* Límite de comentarios por IP en una ventana de diez minutos, más estricto que el de WordPress, que solo mira el envío anterior.
* Cierre automático de comentarios en entradas más antiguas que los días que elijas: el spam automático se ceba con las entradas viejas, que ya nadie vigila.
* Retirada del campo "Web" del formulario, que no le sirve al lector y es el motivo de la mayor parte del spam.
* Desactivación de pingbacks y trackbacks, cerrando también `wp-trackback.php`, que sigue abierto aunque se bloquee XML-RPC, y retirando el anuncio de la URL de pingback de la cabecera del sitio.
* Desactivación completa de los comentarios, cerrando los nuevos y ocultando los existentes.

**Sobre WooCommerce:** en una tienda, las reseñas de producto *son* comentarios. Cerrarlos sin distinguir dejaría la tienda sin valoraciones, así que cada restricción indica si las alcanza, el cierre por antigüedad nunca se les aplica, y al desactivar los comentarios se conservan salvo que se pida lo contrario.

**Chequeos nuevos en los reportes:** comentarios abiertos sin ninguna restricción, cola de moderación desatendida por encima de doscientos pendientes, y pingbacks abiertos.

= 1.17.2 — octava pasada de auditoría =
Revisión del plugin completo con pruebas de intrusión reales contra un WordPress de prueba: control de acceso por rol, inyección SQL, XSS, inyección de fórmulas en el CSV, rutas manipuladas, enumeración de cuentas, evasión del ocultamiento del login y falsificación de la IP registrada.

* **El registro externo de versiones anteriores quedaba sin proteger.** Hasta la 1.17.1 el archivo se llamaba `registro.log`, sin extensión `.php` ni guarda interna: en Apache lo tapa el `.htaccess` del directorio, pero en Nginx —que no lo lee— quedaba descargable acertando el nombre, y contiene IPs, cuentas y la descripción de cada evento. Al actualizar, ese archivo se convierte automáticamente en un rotado protegido, sin perder nada de su contenido.
* **La interfaz siempre decía que había cero archivos rotados**, aunque hubiera un histórico entero: buscaba los rotados con el patrón de nombres antiguo.
* **Aviso nuevo: claves de prueba del captcha.** Cloudflare publica en su documentación unas claves de demostración, y la primera pareja da por válido cualquier token. Quien las deja puestas ve el widget del captcha y cree estar protegido sin estarlo. Ahora se detectan las seis claves de demostración y se avisa entre los chequeos de seguridad de cada reporte.
* **Actualizaciones automáticas.** El plugin comprueba por su cuenta si hay una versión nueva publicada y la ofrece en Escritorio → Actualizaciones, igual que cualquier plugin del directorio oficial. El archivo que se instala debe proceder del repositorio esperado y por HTTPS: cualquier otra procedencia se descarta sin descargar nada, porque un actualizador es un mecanismo que ejecuta código descargado.
* **Chequeo nuevo: fiabilidad de la IP registrada.** `REMOTE_ADDR` no es falsificable desde el cliente, pero el propio servidor puede reescribirla (mod_remoteip, mod_rpaf) a partir de la cabecera `X-Forwarded-For`; si esa confianza no se limita a los proxies propios, las IPs del log dejan de valer como prueba. El chequeo detecta si el mecanismo está activo y explica qué confirmar con el proveedor, entre los chequeos de seguridad de cada reporte. Es informativo a propósito: la comprobación sale del propio servidor y no puede demostrar que un visitante externo pueda hacer lo mismo, así que nunca se cuenta como riesgo en los reportes.

Sin hallazgos en el resto de la revisión: los roles sin `manage_options` reciben 403 en todas las pestañas, no hay endpoints AJAX ni REST propios, las cargas de inyección SQL y XSS en los filtros no producen efecto, la exportación CSV neutraliza el 100 % de las celdas interpretables como fórmula, las rutas manipuladas en la restauración de copias se rechazan sin tocar `wp-config.php`, y ninguna de las veintidós variantes probadas de `wp-login.php` alcanza el formulario de acceso.

= 1.17.1 — correcciones de la auditoría sobre el control del .htaccess =
Séptima pasada de auditoría interna, centrada en la sección "Servidor" añadida en 1.17.0. Todos los fallos se reprodujeron y se verificaron corregidos sobre un WordPress real:

* **Un `# BEGIN` sin su `# END` se comía el resto del archivo.** El reemplazo de bloques comparaba marcas por prefijo, así que un `.htaccess` con la marca de apertura pero sin la de cierre —o con un bloque duplicado— provocaba que se descartara todo lo que venía después. Ahora se comparan líneas exactas y, ante un archivo con esa forma, se aborta con un mensaje claro sin escribir nada.
* **Marcas ajenas con el mismo prefijo.** Un bloque de terceros llamado `# BEGIN WordPress Firewall` se confundía con el de WordPress. Ya no: sobrevive intacto.
* **Regenerar reglas con enlaces permanentes simples borraba las existentes.** WordPress no genera reglas de reescritura en ese modo, y el bloque vacío resultante se escribía igualmente. Ahora se rechaza la operación explicándolo.
* **Multisitio.** La regeneración no contempla las reglas de una red, así que se bloquea en lugar de escribir unas incompletas.
* **Restaurar una copia se saltaba la red de seguridad.** Ahora pasa por la misma verificación que el resto de escrituras: se comprueba el sitio con una petición real y, si deja de responder, se deshace solo. Una copia vacía se rechaza antes de tocar nada.
* **La comprobación posterior solo miraba la portada.** Ahora prueba además una URL interna, que es justo lo que rompe un `.htaccess` mal escrito.
* **`memory_limit` mostraba un valor falso.** Se leía después de que WordPress lo elevara para el panel, así que el diagnóstico decía 256M donde el servidor daba 128M. Ahora se lee el valor real del servidor.
* **El contador de copias no aparecía** en el resumen de la sección.
* **Pulsar Enter podía regenerar el `.htaccess`.** El botón neutro que absorbe el envío implícito estaba después de los demás en el documento, y el navegador usa el primero. Ahora va delante.
* **El desinstalador nunca borraba las copias del `.htaccess`**: leía la ruta después de haber borrado la opción que la guarda.
* La sonda de reescritura se cachea diez minutos, en vez de hacer una petición HTTP cada vez que se abre la pestaña.
* El diagnóstico ya no crea el directorio del registro externo por el simple hecho de abrir la pestaña.

= 1.17.0 — control del .htaccess =
Nueva sección "Servidor" en la pestaña Seguridad, con diagnóstico y reparación del archivo .htaccess:

* Detecta si el servidor usa .htaccess (Apache, LiteSpeed) o lo ignora (Nginx), si el archivo existe y si tiene permisos de escritura.
* **Reparar reglas de reescritura**: soluciona el caso clásico de que todo el sitio devuelva 404 salvo la portada, que además impide que funcione la ruta de acceso personalizada. Comprueba con una petición real si las URLs bonitas resuelven, y regenera las reglas con la función del propio WordPress.
* **Límites de PHP**: compara memoria, tamaño de subida, tamaño de envío, tiempos de ejecución y número de campos con los valores recomendados, y permite aplicarlos. Los valores "sin límite" (-1) no se marcan como bajos. Si el servidor usa PHP-FPM o CGI, donde .htaccess no puede fijar valores de PHP, se indica y no se ofrece la acción.
* **Toda escritura es reversible**: se guarda una copia previa del archivo, se comprueba el sitio con una petición real después de escribir y, si deja de responder, el cambio se deshace solo. Las copias se pueden restaurar desde la misma pantalla.
* Los límites se escriben en un bloque propio delimitado, sin tocar el resto del archivo, y se pueden retirar con un botón.
* Los dos diagnósticos se añaden a los chequeos de seguridad de los reportes.

= 1.16.2 — sexta pasada de auditoría =
* Corrección de uso: limpiar el log con el modo "anteriores a N días" no borraba nada en sitios cuyo historial es reciente (por ejemplo, miles de intentos de acceso fallidos de los últimos días), y la interfaz no lo advertía. Ahora el contador se actualiza al escribir la cifra de días, avisa explícitamente cuando no hay nada que borrar y aparece un modo nuevo, "Borrar solo los intentos de sesión fallidos", para limpiar el ruido de un ataque de fuerza bruta conservando el resto del historial.
* Los archivos rotados del registro externo perdían la guarda PHP porque el sufijo de fecha quedaba tras la extensión: el histórico completo podía servirse en claro en servidores que ignoran .htaccess. Ahora el sufijo va antes de .php.
* El permiso temporal para destinos internos se concedía a cualquier host, de modo que una redirección del receptor hacia una dirección interna en los puertos estándar seguía siendo posible. Ahora se limita al host del webhook.
* Corregido un error fatal al crear un usuario si no se podía leer su ficha.
* El estado de error del registro externo se lleva por destino: un fallo del webhook ya no marca el archivo como averiado.
* Si el webhook no responde, se deja de reintentar durante el resto de la petición (una importación masiva podía acumular minutos de esperas) y el descarte de un lote deja de ser silencioso.
* El recuento de registros del archivo ya no incluye la línea de la guarda.
* La pestaña Sesiones recupera el botón "cerrar todas las de este usuario" (la acción existía sin control en la interfaz), cuenta solo sesiones vivas, valida el identificador de sesión y ya no muestra un aviso de éxito cuando no se cerró nada.
* Las alertas de cierre de sesiones ya no se envían cuando no se cerró ninguna.

= 1.16.1 — quinta pasada de auditoría =
Correcciones sobre el registro externo y la gestión de sesiones de 1.16.0:

* GRAVE: el botón "Cerrar" cerraba todas las sesiones del usuario, no la de esa fila. Un administrador con sesión en dos dispositivos se expulsaba a sí mismo al cerrar la del otro, quedando fuera del panel en mitad de un incidente. Ahora se cierra la sesión concreta y la propia nunca se cierra, tampoco desde "cerrar todas las de este usuario".
* "Cerrar todas menos la mía" contaba mal las sesiones, no registraba a quién se expulsó y podía dejar sesiones vivas en silencio si había más de 500 cuentas: ahora agrupa por usuario, deja constancia de los afectados y avisa cuando la lista está truncada.
* Nueva regla de alerta para el cierre forzado de sesiones: es justo lo que haría un atacante para quedarse solo en el sitio.
* El archivo del registro externo pasa a llamarse registro.log.php con una guarda PHP al principio, de modo que quede protegido también en servidores que ignoran .htaccess (Nginx). El .htaccess se genera además compatible con Apache 2.2, donde antes podía provocar un error 500.
* Los fallos de escritura del registro externo ya no son silenciosos: se detectan, se muestran en la interfaz y dejan de reportar "Activo" cuando en realidad no se guarda nada. Se comprueba la escritura del archivo, no solo la del directorio.
* Se silencian los avisos de PHP de la escritura: contenían la ruta completa del registro, que es precisamente lo que no debe acabar en una página de error.
* Abrir la pestaña Seguridad ya no crea el directorio del registro ni lee el archivo entero cuando la función está desactivada.
* El envío al webhook revalida el destino en cada redirección, limita el puerto permitido al host del webhook, acota el buffer a 200 eventos y comprueba la serialización antes de enviar.
* Los filtros temporales que permiten destinos internos se restauran siempre (try/finally) y usan un callback propio, para no desactivar la protección SSRF del resto del sitio ni interferir con otros plugins.
* "Enviar prueba al webhook" ahora guarda primero, de modo que se prueba la URL recién escrita y no la anterior; además ya no se dispara al pulsar Enter en un campo del formulario.
* Los resultados de las pruebas se marcan como éxito o error de forma explícita: un webhook que respondía HTTP 500 se mostraba en verde.
* Cambiar la URL del registro externo queda registrado con su antes → después.
* Un fallo del registro externo ya no puede impedir la evaluación de las alertas críticas.

= 1.16.0 — registro externo y gestión de sesiones =

**Copia del registro fuera del sitio.** Quien consigue una cuenta de administrador puede vaciar la tabla del log, incluida la entrada que deja constancia de esa limpieza: un registro bajo el control del atacante no sirve como evidencia. Dos destinos, combinables:

* Archivo de solo añadido en el servidor, en formato JSON Lines a partir de la segunda línea (la primera es una guarda PHP; para procesarlo: `tail -n +2 registro.log.php | jq`), dentro de un directorio con nombre imprevisible y protegido frente a accesos por web (.htaccess, index.php y sin listado). Rota automáticamente cada 8 MB y conserva los rotados.
* Webhook a un sistema externo. Los eventos se envían agrupados al cerrar cada petición y sin bloquear el sitio. Si se configura un secreto, cada envío se firma con HMAC-SHA256 en la cabecera X-Auditoria-Signature para que el receptor pueda verificar el origen. Incluye botón de prueba.
* Los destinos en redes internas se rechazan por defecto (defensa frente a SSRF); pueden permitirse con el filtro `auditoria_check_permitir_destino_interno`.

**Nueva pestaña "Sesiones".** Quién tiene la sesión abierta ahora mismo, con usuario, rol, IP, dispositivo, hora de inicio y caducidad. Permite cerrar las sesiones de un usuario concreto o todas las del sitio salvo la propia — la respuesta inmediata ante una cuenta comprometida, sin tener que cambiar contraseñas a ciegas. La sesión propia se identifica y no se puede cerrar por accidente. Cada cierre forzado queda registrado en el log.

= 1.15.2 =
* El alta de una cuenta ya no genera una falsa "solicitud de restablecimiento de contraseña". WordPress y WooCommerce envían un correo de bienvenida con enlace para establecer la contraseña, y eso dispara el mismo evento: en una tienda añadía una línea de ruido por cada cliente. Las solicitudes reales desde "¿Olvidaste tu contraseña?" se siguen registrando.

= 1.15.1 — cuarta pasada de auditoría =
Correcciones sobre la seguridad de WooCommerce de 1.15.0 y sobre la interfaz:

* CRÍTICO: el captcha del registro se enganchó a "woocommerce_registration_errors", que WooCommerce dispara desde dentro de wc_create_new_customer() — es decir, también en el CHECKOUT y en las altas por API. En una tienda con la compra como invitado desactivada, ningún cliente nuevo podía completar una compra. Ahora se usa "woocommerce_process_registration_errors", que solo corre en el formulario de Mi cuenta.
* CRÍTICO: el widget del captcha se pintaba en el formulario de acceso del checkout, pero el script de Cloudflare solo se cargaba en Mi cuenta, dejando el widget vacío y el acceso imposible desde el checkout.
* La restricción de la API REST no hacía nada: los identificadores comprobados no coincidían con los que WooCommerce pasa realmente. Ahora protege pedidos, ajustes, webhooks y estado del sistema, deja pasar los informes (cortarlos rompe WooCommerce Analytics) y permite que cada cliente lea su propio perfil.
* La auditoría de claves de la API REST no funcionaba: los hooks usados no existen en WooCommerce. Se sustituye por detección mediante instantánea, que sí registra altas y revocaciones.
* "Ocultar la versión de WooCommerce" tampoco hacía nada: la etiqueta generator es un filtro (no una acción de wp_head) y la versión la añade WordPress al imprimir los archivos, no la URL del asset.
* La detección de card testing usaba la IP de la petición, que en los pagos confirmados por la pasarela es la del proveedor: agrupaba a todos los clientes bajo una sola dirección y en los avisos por cron perdía el evento. Ahora usa la IP del comprador guardada en el pedido, y es silenciable con una regla propia.
* Los ajustes de seguridad de la tienda se ponían a cero al guardar con WooCommerce desactivado, dejándola desprotegida en silencio al reactivarlo.
* Guardar la pestaña Seguridad en un sitio sin enlaces permanentes descartaba todo el formulario (tokens, alertas, ajustes de la tienda); ahora solo se descarta la ruta de acceso.
* Desactivar los canales de alerta o subir el umbral también queda registrado con su antes → después.
* Las tablas del reporte ya no se apilan en móvil (no tienen etiquetas de columna): usan el scroll horizontal. Las media queries se acotan a pantalla, para que la impresión y el PDF conserven las tablas.

= 1.15.0 — seguridad para WooCommerce =
Nueva sección "Tienda" en la pestaña Seguridad, visible solo si WooCommerce está activo:

* Captcha en los formularios de "Mi cuenta". El acceso y el registro de clientes de WooCommerce NO pasan por wp-login.php, así que ni la ruta de acceso personalizada ni el captcha del panel los protegían: era la vía abierta de fuerza bruta en cualquier sitio con tienda.
* Detección de "card testing": alerta cuando se acumulan varios pagos fallidos desde la misma IP en una hora, el patrón con el que se validan tarjetas robadas contra el checkout. Umbral configurable con enfriamiento de una hora.
* Restricción de la API REST de la tienda: exige la capacidad manage_woocommerce para leer pedidos, clientes, informes y ajustes. La Store API pública del carrito y el checkout no se ve afectada.
* Ocultar la versión de WooCommerce (etiqueta generator y número de versión en los CSS y JS de la tienda).
* Auditoría de las dos vías de exfiltración continua de datos: creación, modificación y eliminación de webhooks (con su URL de destino) y de claves de la API REST (con sus permisos). Nueva regla de alerta crítica para ambas.
* Cuatro chequeos nuevos en los reportes: captcha de Mi cuenta, claves de API vivas, webhooks apuntando a dominios externos y estado del registro de clientes.

= 1.14.0 — reorganización de pestañas =
* Las tarjetas "Alertas de eventos críticos" y "Vulnerabilidades (WPScan)" pasan de Ajustes a Seguridad, junto con el botón "Guardar y enviar alerta de prueba": son controles de seguridad, no de configuración de la herramienta.
* Seguridad queda agrupada en tres bloques: Acceso (ruta de login, captcha, XML-RPC), Exposición (endurecimiento) y Vigilancia (alertas, WPScan). Ajustes queda en dos: Registro y Reportes.
* Apagar las alertas críticas ahora queda registrado con su antes → después, igual que el resto de ajustes de seguridad.

= 1.13.0 — interfaz responsiva =
Revisión de diseño e implementación de las mejoras de organización y responsividad:

* Las tablas del log, de reportes y del propio reporte quedaban recortadas por un "overflow: hidden": las últimas columnas eran literalmente inalcanzables, incluso en escritorio si había WooCommerce o direcciones IPv6. Ahora tienen contenedor con scroll y sombras que indican que hay más contenido.
* Bajo 782px las tablas se apilan en tarjetas siguiendo el patrón de las list tables del núcleo: la descripción pasa a ser la columna principal y el resto se muestra como metadatos con su etiqueta.
* Las pestañas ya no desbordan la pantalla: bajo 600px se reorganizan en una rejilla con icono y etiqueta corta.
* Los campos de formulario usan 16px en móvil, lo que evita el zoom automático de iOS Safari al enfocarlos, y los botones alcanzan los 40px de alto táctil.
* Se eliminaron los anchos fijos en línea que empujaban scroll horizontal en pantallas pequeñas, y los campos de contraseña ahora heredan el estilo del plugin.
* La barra de filtros se reorganiza en tres zonas (campos, acciones del filtro y acciones sobre los datos), de modo que "Limpiar log" ya no queda pegado a "Filtrar" según el ancho de la ventana.
* Los reportes abren con un resumen de hallazgos que enumera lo que requiere atención, en lugar de dejarlo repartido entre quince secciones.
* Jerarquía visual: los estados correctos se atenúan y los avisos destacan; los riesgos detectados en el sitio se distinguen de los errores de una acción.
* Las casillas se alinean con la primera línea de su texto, las opciones de endurecimiento tienen etiquetas clicables, y la advertencia sobre guardar la ruta de acceso pasa de nota gris a bloque destacado.
* El correo y la descarga del reporte también se adaptan a pantallas pequeñas.

= 1.12.2 — tercera pasada de auditoría =
Correcciones sobre los arreglos de 1.12.1, de nuevo verificadas:

* CRÍTICO: las alertas por Telegram dejaron de enviarse en 1.12.1 (el chat ID pasó a los ajustes pero las lecturas seguían buscándolo en el almacén de secretos). Ningún aviso crítico llegaba, y la prueba respondía "no hay ningún canal activado".
* CRÍTICO: el bloqueo de la enumeración de autores se registró en template_redirect con prioridad por defecto, después de redirect_canonical() del núcleo, que redirige ?author=N y termina la petición — la enumeración volvía a funcionar. Ahora se registra con prioridad 0.
* "?author[]=1" provocaba un error fatal (500) accesible por cualquier visitante. Además "?author=1a" y "?author=1,2" evadían el bloqueo aunque WordPress los resuelve al autor 1.
* Los atajos /login, /admin y /dashboard del núcleo redirigían a la URL de acceso, publicando la ruta secreta a cualquier visitante. Ahora se desactivan.
* La página 404 de las rutas bloqueadas usa ahora la plantilla del tema, en lugar de la pantalla de wp_die que delataba la presencia de un plugin de endurecimiento. (Las cabeceras de no-cacheo aún difieren de un 404 normal.)
* La ruta de acceso personalizada exige enlaces permanentes: sin ellos no resolvería y el sitio quedaría sin acceso. Ahora se avisa y no se permite activarla.
* El reporte mensual automático no se programaba tras reactivar el plugin (el intervalo "monthly" no existía aún en la activación). Además el intervalo ya no pisa el de otros plugins.
* Trazabilidad del propio log: la limpieza por filtros ahora registra el criterio exacto usado, los cambios de ajustes registran su antes → después (apagar el registro de eventos o las alertas deja constancia) y la limpieza automática por retención también se registra.
* Los cambios de datos de perfil hechos fuera del formulario (importadores, WP-CLI, otros plugins) ya no se pierden ni se atribuyen a otra operación.
* Multisitio: las tablas se crean automáticamente en cada sitio de la red; antes, en los subsitios, los eventos se perdían en silencio.

= 1.12.1 — segunda pasada de auditoría =
Correcciones sobre los propios arreglos de 1.12.0, verificadas de nuevo:

* El bloqueo de /wp-admin comprobaba el último segmento de la ruta en vez del script que realmente ejecuta el servidor, de modo que "/wp-admin/users.php/admin-post.php" seguía sin bloquearse.
* Restringir la reescritura de la URL de acceso a usuarios con sesión dejaba enlaces muertos: el correo de alta de un usuario nuevo y el de restablecer contraseña apuntaban a wp-login.php, que el propio plugin responde con 404. Ahora se reescribe siempre y, en su lugar, se ocultan los enlaces públicos al acceso (widget Meta, wp_loginout, registro) para visitantes sin sesión.
* El bloqueo de la enumeración de autores corría en "init" y devolvía HTML del tema en las peticiones REST con ?author=; ahora corre en "template_redirect" y no toca REST ni AJAX.
* La migración de secretos podía borrarlos si dos peticiones concurrentes la ejecutaban a la vez (con Turnstile activo eso desactivaba el captcha en silencio). Ahora nunca sobrescribe con valores vacíos y detecta secretos pendientes tras un rollback.
* Al rotar una credencial marcando además la casilla "borrar", el valor nuevo se descartaba; ahora tiene prioridad.
* El chat ID de Telegram no podía vaciarse nunca (se trataba como secreto); pasa a ser un ajuste normal.
* El correo del reporte seguía incluyendo nombres de usuario en las tablas de ediciones y de menús, y las rutas de archivos comprometidos de la integridad del núcleo; ambas cosas quedan fuera.
* El correo mostraba "Sin vulnerabilidades conocidas" cuando el chequeo había fallado (token caducado o límite de la API); ahora indica "Sin comprobar".
* Los campos "instructions" y "description" de las pasarelas salen de la lista blanca de WooCommerce: en las pasarelas de transferencia y cheque del núcleo, los comercios guardan ahí su número de cuenta bancaria.
* La migración de esquema ya no se ejecuta en peticiones del frontend y marca la versión antes de trabajar, evitando ALTER TABLE concurrentes.
* Correcciones menores: tope de profundidad en el enmascaramiento recursivo, límite de segmento al recortar instalaciones en subdirectorio, wp-signup.php ya no se bloquea en multisitio, y el 404 solo usa la plantilla del tema cuando el entorno está listo.

= 1.12.0 — corrección de seguridad =
Auditoría interna del propio plugin. Se recomienda actualizar de inmediato.

* CRÍTICO: la ruta de acceso personalizada se podía evadir con "//wp-login.php", "///wp-login.php" o "/wp-login.php/x" (PATH_INFO), sirviendo el formulario de acceso real y permitiendo autenticar. Ahora la ruta se normaliza (barras repetidas, segmentos relativos, mayúsculas y punto final) antes de compararla, y también se bloquea wp-signup.php.
* CRÍTICO: "/wp-admin/edit.php/admin-post.php" revelaba la ruta de acceso secreta en la cabecera de redirección. Las excepciones de wp-admin ahora se comprueban por segmento exacto, y el slug solo se reescribe para usuarios con sesión (antes cualquier tema que usara wp_login_url lo publicaba).
* CRÍTICO: el token de Telegram, el de WPScan y el secret de Turnstile se guardaban en la opción general, que WordPress carga en cada petición del sitio, y se mostraban en campos de texto visibles. Ahora viven en una opción propia sin autoload, con campos de contraseña que nunca devuelven el valor guardado (migración automática al actualizar).
* El captcha de Turnstile no cubría XML-RPC ni las contraseñas de aplicación: mientras esté activo, ambas vías quedan cerradas. Se limita además el tamaño del token aceptado.
* El bloqueo del listado de usuarios y de la enumeración de autores eximía a cualquier usuario con sesión; ahora se exige la capacidad list_users. Se cierran también el sitemap de autores, oEmbed y el autor en los feeds.
* El reporte enviado por correo ya no incluye el detalle de vulnerabilidades, los chequeos de exposición, el nombre de la base de datos ni los datos personales de usuarios y clientes; enlaza al panel para el detalle completo.
* El enmascaramiento de credenciales de pasarelas de WooCommerce pasa a lista blanca y recorre los arrays anidados (antes se escapaban claves como passphrase, signature o merchant_id).
* Los widgets de terceros ya no vuelcan su configuración completa al log.
* La página 404 de las rutas bloqueadas usa la plantilla del tema, para no delatar que hay un login oculto.
* Los chequeos de diagnóstico limitan el tamaño de la respuesta descargada (un debug.log grande agotaba la memoria).
* Nuevo índice (accion, ip, fecha) en la tabla del log: la consulta de la alerta de ráfaga ya no degrada con el volumen.
* Se corrige la detección de IP tras Cloudflare con direcciones IPv4 mapeadas en IPv6 (::ffff:...), que registraban la IP del proxy.
* La exportación CSV neutraliza las celdas que las hojas de cálculo interpretarían como fórmula.
* Los mensajes de error de Telegram se depuran antes de registrarse (la URL de la API contiene el token).
* uninstall.php elimina también la opción de secretos.

= 1.11.0 =
* Nueva limpieza manual del log desde la pestaña "Log de auditoría": borrar entradas anteriores a N días, borrar solo lo que coincide con los filtros aplicados, o vaciar el log completo (con confirmación escribiendo BORRAR y opción de borrar también los reportes guardados).
* Cada limpieza queda registrada como primera entrada del log nuevo, indicando qué se borró y cuántos registros.

= 1.10.0 =
* Nuevas métricas de tiempo de carga y caché en "Rendimiento y velocidad": tiempo de carga en visita repetida, detección de caché de página (Cloudflare, LiteSpeed, WP Super Cache, W3TC, WP Rocket, Nginx y otros — por cabeceras, huellas en el HTML y plugins activos), compresión gzip/brotli del HTML y caché del navegador en archivos estáticos (Cache-Control/Expires).

= 1.9.0 =
* Nuevos chequeos activos de endurecimiento en los reportes (peticiones reales al sitio como visitante anónimo): listado de usuarios por la API REST, enumeración de autores (?author=N), readme.html expuesto, debug.log accesible, listado de directorios en uploads, versión de WordPress visible, cabeceras de seguridad ausentes, estado de XML-RPC y de la ruta de acceso.
* Nueva tarjeta "Endurecimiento (requisitos básicos)" en Seguridad con correcciones de un clic: bloquear el listado de usuarios de la API REST, bloquear la enumeración de autores, ocultar la versión de WordPress y enviar cabeceras de seguridad.

= 1.8.0 =
* Soporte WooCommerce (categoría propia del log, activable en Ajustes): productos y variaciones (precio normal, precio rebajado, inventario, estado de inventario y SKU con antes → después), pedidos (creación, cambios de estado, papelera y eliminación — compatible con HPOS y almacenamiento clásico), cupones (valor y tipo de descuento) y ajustes de la tienda (moneda, país, impuestos, etc.).
* Las configuraciones de pasarelas de pago/envíos/correos registran qué claves cambiaron, enmascarando credenciales (claves, tokens, contraseñas).
* Nueva sección "WooCommerce" (estado de la tienda) y "Tienda WooCommerce (antes → después)" en los reportes.

= 1.7.1 =
* Corrección: en sitios detrás del proxy de Cloudflare, el log registraba la IP del servidor de Cloudflare en lugar de la del visitante. Ahora se usa la cabecera CF-Connecting-IP, validando que la conexión provenga de un rango oficial de Cloudflare para impedir cabeceras falsificadas.
* La verificación de Turnstile también envía la IP real del visitante a Cloudflare.

= 1.7.0 =
* Nueva pestaña "Seguridad": ruta de acceso personalizada (wp-login.php y /wp-admin responden 404 a visitantes; el login vive en una URL propia), captcha de Cloudflare Turnstile en el formulario de acceso y bloqueo opcional de la autenticación por XML-RPC.
* Los cambios de seguridad quedan registrados en el log con su antes → después.

= 1.6.0 =
* Nuevo chequeo de vulnerabilidades conocidas con la API de WPScan: el núcleo, los plugins y los temas instalados se comparan contra la base de datos de WPScan en cada reporte, filtrando por versión instalada.
* Nueva sección "Vulnerabilidades conocidas (WPScan)" y tile en la cabecera del reporte.
* Nueva tarjeta en Ajustes para el token de la API (gratuito en wpscan.com), con caché de 12 horas para respetar el límite del plan gratuito.

= 1.5.0 =
* Alertas en tiempo real por correo y Telegram para eventos críticos: ráfaga de intentos de sesión fallidos (umbral configurable con enfriamiento anti-spam), creación/elevación de administradores, eliminación de usuarios, cambios en plugins y temas, y modificación de ajustes críticos.
* Nueva tarjeta "Alertas de eventos críticos" en Ajustes con configuración de canales (correo / bot de Telegram) y botón "Guardar y enviar alerta de prueba".
* Cada alerta enviada queda registrada en el propio log de auditoría.

= 1.4.0 =
* Los menús ahora registran el antes → después: creación, cambio de nombre, elementos añadidos/eliminados/reordenados y eliminación del menú completo (mediante instantáneas persistentes).
* Los widgets registran el antes → después de la distribución por área y de la edición del contenido de cada instancia.
* Nueva sección "Menús y widgets (antes → después)" en los reportes.

= 1.3.0 =
* Los cambios de perfil de usuario ahora registran el antes → después de cada campo (email, nombre visible, nombre, apellidos, alias, biografía, sitio web y contraseña — sin guardar valores de contraseña).
* Los cambios de rol también incluyen el detalle antes → después con etiquetas legibles.
* Nueva sección "Cambios en usuarios (antes → después)" en los reportes.

= 1.2.0 =
* Las ediciones de contenido ahora registran el antes → después de cada campo modificado (título, contenido, extracto, URL, autor, estado, fecha).
* Nueva fila expandible "Ver cambios" en el log de auditoría.
* Nueva sección "Ediciones de contenido (antes → después)" en los reportes.
* Se filtran los tipos internos del editor de bloques (menús de navegación, plantillas, estilos globales) para reducir ruido en el log.

= 1.1.0 =
* Nueva sección "Rendimiento y velocidad" en los reportes: respuesta del sitio, base de datos, carga del servidor, memoria, autoload, revisiones, transients y caché de objetos.
* Nueva sección "Integridad del núcleo": verificación contra los checksums oficiales de WordPress.org.
* Nuevos tiles de respuesta del sitio e integridad en la cabecera del reporte.

= 1.0.0 =
* Versión inicial: log de auditoría, reportes semanales/mensuales manuales y automáticos, chequeos de seguridad, exportación CSV, envío por correo.
