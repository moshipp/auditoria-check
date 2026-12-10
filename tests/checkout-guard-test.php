<?php
// Ejecutar desde la raíz: php tests/checkout-guard-test.php
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
function wp_parse_args( $a, $d ) { return array_replace( $d, $a ); }
function get_option( $key, $default ) { return $GLOBALS['config'] ?? $default; }
function sanitize_text_field( $x ) { return $x; }
function wp_unslash( $x ) { return $x; }
require __DIR__ . '/../includes/class-auditoria-logger.php';
require __DIR__ . '/../includes/class-auditoria-checkout-guard.php';

function same( $expected, $actual, $label ) {
	if ( $expected !== $actual ) { throw new RuntimeException( $label . ': ' . var_export( $actual, true ) ); }
}
foreach ( array( '172.71.118.242', '172.23.0.2', '127.0.0.1', '100.64.2.1', '::ffff:ac17:0002', '2606:4700::123', 'bad', '' ) as $ip ) {
	same( '', Auditoria_Checkout_Guard::public_ip( $ip ), 'Rechazar IP no utilizable: ' . $ip );
}
same( '8.8.8.8', Auditoria_Checkout_Guard::public_ip( '::ffff:0808:0808' ), 'IPv4 mapeada en hexadecimal' );
same( '2001:4860::8888', Auditoria_Checkout_Guard::public_ip( '2001:4860:0:0:0:0:0:8888' ), 'IPv6 canónica' );
$_SERVER['REMOTE_ADDR']='172.71.118.242';
$_SERVER['HTTP_CF_CONNECTING_IP']='8.8.8.8';
same( '8.8.8.8', Auditoria_Checkout_Guard::public_ip( Auditoria_Logger::get_ip() ), 'Edge Cloudflare con identidad confiable' );
$_SERVER['REMOTE_ADDR']='172.23.0.2';
same( '', Auditoria_Checkout_Guard::public_ip( Auditoria_Logger::get_ip() ), 'No creer una cabecera de proxy interno no identificado' );
$_SERVER['REMOTE_ADDR']='9.9.9.9';
same( '9.9.9.9', Auditoria_Logger::get_ip(), 'No creer cabecera de cliente directo' );

class WP_REST_Response {
	public $data; public $status; public $headers;
	public function __construct( $data, $status, $headers ) { $this->data=$data; $this->status=$status; $this->headers=$headers; }
}
class Request {
	private $method; private $route;
	public function __construct( $m, $r ) { $this->method=$m; $this->route=$r; }
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
}
class DBManual {
	public $prefix='wp_'; public $reads=0;
	public function prepare( $sql, ...$args ) { return $sql; }
	public function get_var( $sql ) { $this->reads++; return time()+88; }
}
$wpdb = new DBManual();
$config = array( 'ready'=>true, 'verified'=>true, 'mode'=>'off' );
foreach ( array( array('GET','/wc/store/v1/checkout'), array('POST','/wc/store/v1/checkout/42'), array('POST','/wc-api/payment'), array('POST','/other/wc/store/v1/checkout') ) as $case ) {
	same( null, Auditoria_Checkout_Guard::store( null, new Request( $case[0], $case[1] ), '', array() ), 'Ruta o método fuera de alcance' );
}
same( 0, $wpdb->reads, 'Rutas ajenas no consultan el contador' );
$r = Auditoria_Checkout_Guard::store( null, new Request( 'POST', '/wc/store/v1/checkout' ), '', array() );
same( 429, $r->status, 'Bloqueo manual en Store API' );
same( 'no-store', $r->headers['Cache-Control'], 'No cachear un bloqueo' );
$config['verified']=false;
same( null, Auditoria_Checkout_Guard::store( null, new Request( 'POST', '/wc/store/v1/checkout' ), '', array() ), 'Sin IP verificada nunca rechaza' );
echo "Pruebas de ámbito, direcciones y bloqueo manual: OK\n";
