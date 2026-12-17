<?php
/**
 * Shared set-up for the standalone tests: a minimal WordPress (options, hooks, posts, HTTP, a
 * database on SQLite) and the plugin loaded on top of it, with the bundled coinsnap-core.
 * Nothing leaves the machine: every HTTP request is answered by the test's own t_route() table,
 * anything else is an error.
 *
 * Not a test itself. Each test file starts with: require __DIR__ . '/bootstrap.php';
 *
 * Set $GLOBALS['t_old_core'] = true before the require to simulate an older (1.0.0) core copy that
 * another plugin loaded first: its classes are already in memory, so the bundled 1.2.0 bootstrap
 * runs in "legacy" mode and coinsnap_core_usable() is false.
 *
 * @package coinsnap-bitcoin-booking-form
 */

if ( PHP_SAPI !== 'cli' ) {
	exit;
}
error_reporting( -1 );
ini_set( 'display_errors', '1' );

define( 'ABSPATH', sys_get_temp_dir() . '/bbf-test-wp-' . getmypid() . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );
define( 'EP_ROOT', 64 );
define( 'BBF_TEST_UPLOADS', sys_get_temp_dir() . '/bbf-test-uploads-' . getmypid() );

// Remove the temporary WordPress and uploads directories when the test ends.
register_shutdown_function( function () {
	foreach ( array( rtrim( ABSPATH, '/' ), BBF_TEST_UPLOADS ) as $dir ) {
		if ( ! is_dir( $dir ) ) {
			continue;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
		}
		rmdir( $dir );
	}
} );

$GLOBALS['t_fail']     = 0;
$GLOBALS['t_pass']     = 0;
$GLOBALS['t_opts']     = array();
$GLOBALS['t_trans']    = array();
$GLOBALS['t_hooks']    = array();
$GLOBALS['t_routes']   = array();
$GLOBALS['t_http']     = array();
$GLOBALS['t_http_log'] = array();
$GLOBALS['t_posts']    = array();
$GLOBALS['t_meta']     = array();
$GLOBALS['t_caps']     = array();
$GLOBALS['t_is_admin'] = false;
$GLOBALS['t_mail']     = array();
$GLOBALS['t_cache']    = array();
$GLOBALS['t_settings_errors'] = array();

function t_ok( $name, $cond ) {
	echo ( $cond ? 'PASS ' : 'FAIL ' ) . $name . "\n";
	$GLOBALS[ $cond ? 't_pass' : 't_fail' ]++;
}
function t_done() {
	echo "\n" . $GLOBALS['t_pass'] . ' passed, ' . $GLOBALS['t_fail'] . " failed\n";
	exit( $GLOBALS['t_fail'] ? 1 : 0 );
}

/** Thrown by the stubs of functions that end the request in WordPress (wp_send_json_*, wp_die). */
class T_Exit extends Exception {
	public $payload;
	public $status;
	public function __construct( $payload, $status ) {
		parent::__construct( 'exit' );
		$this->payload = $payload;
		$this->status  = $status;
	}
}

// ---------- options, transients, cache ----------
function get_option( $k, $d = false ) {
	return array_key_exists( $k, $GLOBALS['t_opts'] ) ? $GLOBALS['t_opts'][ $k ] : $d;
}
function update_option( $k, $v, $a = null ) {
	$old = get_option( $k );
	$GLOBALS['t_opts'][ $k ] = $v;
	if ( $old !== $v ) {
		do_action( 'update_option_' . $k, $old, $v, $k );
	}
	return true;
}
function add_option( $k, $v = '', $dep = '', $a = null ) {
	if ( ! array_key_exists( $k, $GLOBALS['t_opts'] ) ) {
		$GLOBALS['t_opts'][ $k ] = $v;
	}
	return true;
}
function delete_option( $k ) {
	unset( $GLOBALS['t_opts'][ $k ] );
	return true;
}
function get_transient( $k ) {
	return $GLOBALS['t_trans'][ $k ] ?? false;
}
function set_transient( $k, $v, $e = 0 ) {
	$GLOBALS['t_trans'][ $k ] = $v;
	return true;
}
function delete_transient( $k ) {
	unset( $GLOBALS['t_trans'][ $k ] );
	return true;
}
function wp_cache_get( $k, $g = '' ) {
	return $GLOBALS['t_cache'][ $g . ':' . $k ] ?? false;
}
function wp_cache_set( $k, $v, $g = '', $e = 0 ) {
	$GLOBALS['t_cache'][ $g . ':' . $k ] = $v;
	return true;
}
function wp_cache_delete( $k, $g = '' ) {
	unset( $GLOBALS['t_cache'][ $g . ':' . $k ] );
	return true;
}

// ---------- hooks ----------
function add_action( $tag, $cb, $prio = 10, $args = 1 ) {
	$GLOBALS['t_hooks'][ $tag ][] = array( $cb, $args, $prio );
	return true;
}
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) {
	return add_action( $tag, $cb, $prio, $args );
}
function do_action( $tag, ...$a ) {
	$GLOBALS['t_did'][ $tag ] = ( $GLOBALS['t_did'][ $tag ] ?? 0 ) + 1;
	foreach ( $GLOBALS['t_hooks'][ $tag ] ?? array() as $h ) {
		call_user_func_array( $h[0], array_slice( $a, 0, $h[1] ) );
	}
}
function apply_filters( $tag, $value, ...$a ) {
	foreach ( $GLOBALS['t_hooks'][ $tag ] ?? array() as $h ) {
		$value = call_user_func_array( $h[0], array_slice( array_merge( array( $value ), $a ), 0, $h[1] ) );
	}
	return $value;
}
function did_action( $tag ) {
	return $GLOBALS['t_did'][ $tag ] ?? 0;
}
function register_activation_hook( $file, $cb ) {
	$GLOBALS['t_activation'] = $cb;
}
function register_deactivation_hook( ...$a ) {}
function register_rest_route( $ns, $route, $args ) {
	$GLOBALS['t_routes'][ $ns . $route ] = $args;
}
function register_setting( $group, $name, $args = array() ) {
	$GLOBALS['t_settings'][ $name ] = array( 'group' => $group, 'args' => $args );
}
function add_settings_section( ...$a ) {}
function add_settings_field( ...$a ) {}
function add_settings_error( ...$a ) {
	$GLOBALS['t_settings_errors'][] = $a;
}
function add_shortcode( ...$a ) {}
function register_post_type( ...$a ) {}
function wp_enqueue_style( ...$a ) {}
function wp_enqueue_script( ...$a ) {}
function add_meta_box( ...$a ) {}
function add_rewrite_endpoint( ...$a ) {}
function _doing_it_wrong( ...$a ) {
	$GLOBALS['t_doing_wrong'] = ( $GLOBALS['t_doing_wrong'] ?? 0 ) + 1;
}

// ---------- strings ----------
function __( $s, $d = null ) {
	return $s;
}
function _n( $a, $b, $n, $d = null ) {
	return 1 === $n ? $a : $b;
}
function esc_html__( $s, $d = null ) {
	return htmlspecialchars( $s, ENT_QUOTES );
}
function esc_attr__( $s, $d = null ) {
	return htmlspecialchars( $s, ENT_QUOTES );
}
function esc_html_e( $s, $d = null ) {
	echo htmlspecialchars( $s, ENT_QUOTES );
}
function esc_attr_e( $s, $d = null ) {
	echo htmlspecialchars( $s, ENT_QUOTES );
}
function esc_html( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES );
}
function esc_attr( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES );
}
function esc_textarea( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES );
}
function esc_url( $s ) {
	return (string) $s;
}
function esc_url_raw( $s ) {
	return trim( (string) $s );
}
function sanitize_url( $s ) {
	return trim( (string) $s );
}
function sanitize_text_field( $s ) {
	if ( is_array( $s ) || is_object( $s ) ) {
		return '';
	}
	return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $s ) ) );
}
function sanitize_textarea_field( $s ) {
	if ( is_array( $s ) || is_object( $s ) ) {
		return '';
	}
	return trim( strip_tags( (string) $s ) );
}
function wp_strip_all_tags( $s ) {
	return trim( strip_tags( (string) $s ) );
}
function sanitize_key( $s ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) );
}
function sanitize_email( $s ) {
	return filter_var( trim( (string) $s ), FILTER_VALIDATE_EMAIL ) ? trim( (string) $s ) : '';
}
function is_email( $s ) {
	return (bool) filter_var( trim( (string) $s ), FILTER_VALIDATE_EMAIL );
}
function wp_unslash( $s ) {
	return $s;
}
function wp_json_encode( $v, $o = 0 ) {
	return json_encode( $v, $o );
}
function wp_kses( $s, $allowed = array() ) {
	return $s;
}
function wp_kses_post( $s ) {
	return $s;
}
function absint( $n ) {
	return abs( (int) $n );
}
function checked( $a, $b = true, $echo = true ) {
	$r = ( (string) $a === (string) $b ) ? " checked='checked'" : '';
	if ( $echo ) {
		echo $r;
	}
	return $r;
}
function selected( $a, $b = true, $echo = true ) {
	$r = ( (string) $a === (string) $b ) ? " selected='selected'" : '';
	if ( $echo ) {
		echo $r;
	}
	return $r;
}
function wp_parse_args( $a, $d = array() ) {
	return array_merge( $d, (array) $a );
}
function shortcode_atts( $pairs, $atts, $sc = '' ) {
	return array_merge( $pairs, array_intersect_key( (array) $atts, $pairs ) );
}
function number_format_i18n( $n, $d = 0 ) {
	return number_format( (float) $n, $d );
}

// ---------- site, users ----------
function plugin_dir_path( $f ) {
	return dirname( $f ) . '/';
}
function plugin_dir_url( $f ) {
	return 'https://site.test/wp-content/plugins/' . basename( dirname( $f ) ) . '/';
}
function plugin_basename( $f ) {
	return basename( dirname( $f ) ) . '/' . basename( $f );
}
function get_home_url() {
	return 'https://site.test';
}
function home_url( $p = '' ) {
	return 'https://site.test/' . ltrim( $p, '/' );
}
function rest_url( $p = '' ) {
	return 'https://site.test/wp-json/' . ltrim( $p, '/' );
}
function admin_url( $p = '' ) {
	return 'https://site.test/wp-admin/' . ltrim( $p, '/' );
}
function add_query_arg( $k, $v, $url ) {
	return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . rawurlencode( $k ) . '=' . rawurlencode( $v );
}
function is_admin() {
	return $GLOBALS['t_is_admin'];
}
function is_ssl() {
	return true;
}
function current_user_can( $cap, ...$a ) {
	return in_array( $cap, $GLOBALS['t_caps'], true );
}
function get_current_user_id() {
	return $GLOBALS['t_caps'] ? 1 : 0;
}
function wp_verify_nonce( $nonce, $action ) {
	return 'nonce-' . $action === $nonce;
}
function wp_create_nonce( $action ) {
	return 'nonce-' . $action;
}
function wp_salt( $s = 'auth' ) {
	return 'test-salt-' . $s;
}
function wp_hash( $s ) {
	return hash_hmac( 'md5', $s, 'site-salt' );
}
function wp_generate_password( $n = 12, $special = true ) {
	return substr( bin2hex( random_bytes( $n ) ), 0, $n );
}
function settings_fields( $group ) {
	echo '<input type="hidden" name="option_page" value="' . esc_attr( $group ) . '" /><input type="hidden" name="_wpnonce" value="nonce-' . esc_attr( $group ) . '-options" />';
}
function settings_errors( $setting = '' ) {
	foreach ( $GLOBALS['t_settings_errors'] as $e ) {
		if ( '' === $setting || $e[0] === $setting ) {
			echo '<div class="notice notice-error settings-error"><p>' . htmlspecialchars( (string) $e[2], ENT_QUOTES ) . '</p></div>';
		}
	}
}
function submit_button( ...$a ) {
	echo '<button type="submit">Save</button>';
}
function current_time( $f, $gmt = false ) {
	return 'timestamp' === $f ? time() : gmdate( 'Y-m-d H:i:s' );
}
function wp_upload_dir() {
	return array( 'basedir' => BBF_TEST_UPLOADS, 'baseurl' => 'https://site.test/wp-content/uploads' );
}
function wp_mkdir_p( $d ) {
	return is_dir( $d ) || mkdir( $d, 0777, true );
}
function wp_delete_file( $f ) {
	if ( is_file( $f ) ) {
		unlink( $f );
	}
}
function wp_mail( ...$a ) {
	if ( ! empty( $GLOBALS['t_mail_fails'] ) ) {
		return false; // the mail server refused it
	}
	$GLOBALS['t_mail'][] = $a;
	return true;
}

// ---------- multisite ----------
$GLOBALS['t_multisite'] = false;
$GLOBALS['t_sites']     = array( 1 );
$GLOBALS['t_blog']      = 1;
$GLOBALS['t_blog_opts'] = array();
$GLOBALS['t_blog_stack'] = array();
function is_multisite() {
	return $GLOBALS['t_multisite'];
}
function get_sites( $args = array() ) {
	$GLOBALS['t_get_sites_calls'][] = $args;
	return array_slice( $GLOBALS['t_sites'], (int) ( $args['offset'] ?? 0 ), (int) ( $args['number'] ?? 100 ) );
}
/** Each site has its own options and table prefix (wp_ for site 1, wp_N_ otherwise), as in WordPress. */
function switch_to_blog( $id ) {
	$GLOBALS['t_blog_stack'][]                       = $GLOBALS['t_blog'];
	$GLOBALS['t_blog_opts'][ $GLOBALS['t_blog'] ] = $GLOBALS['t_opts'];
	$GLOBALS['t_blog']                               = (int) $id;
	$GLOBALS['t_opts']                               = $GLOBALS['t_blog_opts'][ (int) $id ] ?? array();
	$GLOBALS['wpdb']->prefix                         = 1 === (int) $id ? 'wp_' : 'wp_' . (int) $id . '_';
	$GLOBALS['wpdb']->options                        = $GLOBALS['wpdb']->prefix . 'options';
	$GLOBALS['t_switches']                           = ( $GLOBALS['t_switches'] ?? 0 ) + 1;
	return true;
}
function restore_current_blog() {
	$prev                                            = array_pop( $GLOBALS['t_blog_stack'] );
	$GLOBALS['t_blog_opts'][ $GLOBALS['t_blog'] ] = $GLOBALS['t_opts'];
	$GLOBALS['t_blog']                               = (int) $prev;
	$GLOBALS['t_opts']                               = $GLOBALS['t_blog_opts'][ (int) $prev ] ?? array();
	$GLOBALS['wpdb']->prefix                         = 1 === (int) $prev ? 'wp_' : 'wp_' . (int) $prev . '_';
	$GLOBALS['wpdb']->options                        = $GLOBALS['wpdb']->prefix . 'options';
	$GLOBALS['t_restores']                           = ( $GLOBALS['t_restores'] ?? 0 ) + 1;
	return true;
}
function get_bloginfo( $k = '' ) {
	return 'version' === $k ? '6.8' : 'Test site';
}
function t_exit( $payload, $status ) {
	throw new T_Exit( $payload, $status );
}
function wp_send_json_success( $data = null, $status = 200 ) {
	t_exit( array( 'success' => true, 'data' => $data ), $status );
}
function wp_send_json_error( $data = null, $status = 200 ) {
	t_exit( array( 'success' => false, 'data' => $data ), $status );
}
function wp_die( $message = '', $title = '', $args = array() ) {
	t_exit( $message, is_array( $args ) ? ( $args['response'] ?? 500 ) : 500 );
}

// ---------- posts ----------
class WP_Post {
	public $ID;
	public $post_type;
	public $post_title;
	public $post_status;
	public function __construct( $id, $type, $title, $status = 'publish' ) {
		$this->ID          = $id;
		$this->post_type   = $type;
		$this->post_title  = $title;
		$this->post_status = $status;
	}
}
function get_post( $id ) {
	return $GLOBALS['t_posts'][ (int) $id ] ?? null;
}
function get_post_meta( $id, $key = '', $single = false ) {
	return $GLOBALS['t_meta'][ (int) $id ][ $key ] ?? '';
}
function wp_get_referer() {
	return $GLOBALS['t_referer'] ?? false;
}
function wp_validate_redirect( $location, $fallback = '' ) {
	return ( is_string( $location ) && 0 === strpos( $location, 'https://shop.test/' ) ) ? $location : $fallback;
}
function get_locale() {
	return 'en_US';
}
function get_the_title( $id ) {
	$p = get_post( $id );
	return $p ? $p->post_title : '';
}

// ---------- HTTP: answered only from the test's route table ----------
class WP_Error {
	public $code;
	public $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
}
function is_wp_error( $x ) {
	return $x instanceof WP_Error;
}
/** Answer requests whose "METHOD url" contains $match with ( $code, $body ), a callable, or 'down'. Newest route wins. */
function t_route( $match, $answer ) {
	array_unshift( $GLOBALS['t_http'], array( $match, $answer ) );
}
function t_resp( $code, $body ) {
	return array( 'code' => $code, 'body' => is_string( $body ) ? $body : json_encode( $body ) );
}
function wp_remote_request( $url, $args = array() ) {
	$line                    = strtoupper( $args['method'] ?? 'GET' ) . ' ' . $url;
	$GLOBALS['t_http_log'][] = array( 'line' => $line, 'body' => isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : null, 'raw' => $args['body'] ?? null );
	foreach ( $GLOBALS['t_http'] as $route ) {
		if ( false !== strpos( $line, $route[0] ) ) {
			$answer = is_callable( $route[1] ) ? call_user_func( $route[1], $url, $args ) : $route[1];
			return 'down' === $answer ? new WP_Error( 'http_request_failed', 'cURL error 28' ) : $answer;
		}
	}
	return new WP_Error( 'http_request_failed', 'not routed by the test: ' . $line );
}
function wp_remote_get( $url, $args = array() ) {
	return wp_remote_request( $url, array_merge( $args, array( 'method' => 'GET' ) ) );
}
function wp_remote_post( $url, $args = array() ) {
	return wp_remote_request( $url, array_merge( $args, array( 'method' => 'POST' ) ) );
}
function wp_remote_retrieve_response_code( $r ) {
	return is_array( $r ) ? ( $r['code'] ?? 0 ) : '';
}
function wp_remote_retrieve_body( $r ) {
	return is_array( $r ) ? ( $r['body'] ?? '' ) : '';
}
function t_requests( $match ) {
	return array_values( array_filter( $GLOBALS['t_http_log'], function ( $r ) use ( $match ) {
		return false !== strpos( $r['line'], $match );
	} ) );
}

// ---------- REST ----------
class WP_REST_Request {
	private $body;
	private $headers = array();
	private $params  = array();
	public function __construct( $body = '', $headers = array(), $params = array() ) {
		$this->body = $body;
		foreach ( $headers as $k => $v ) {
			$this->headers[ strtolower( $k ) ] = $v;
		}
		$this->params = $params;
	}
	public function get_body() {
		return $this->body;
	}
	public function get_header( $k ) {
		return $this->headers[ strtolower( $k ) ] ?? null;
	}
	public function get_param( $k ) {
		return $this->params[ $k ] ?? null;
	}
	public function get_params() {
		return $this->params;
	}
}
class WP_REST_Response {
	public $data;
	public $status;
	public function __construct( $data = null, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
}
function rest_ensure_response( $r ) {
	return $r instanceof WP_REST_Response ? $r : new WP_REST_Response( $r );
}

// ---------- database: wpdb on SQLite, so the SQL really runs ----------
class T_Wpdb {
	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $insert_id  = 0;
	public $last_error = '';
	public $pdo;
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->t_create();
	}
	/** Count of statements run (to check how many queries something costs). */
	public $t_queries = 0;
	/** The plugin's tables (and an options table) for a site prefix: wp_ (main site), wp_2_, ... */
	public function t_create( $prefix = 'wp_' ) {
		$sql = array(
			"CREATE TABLE IF NOT EXISTS wp_options ( option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT NOT NULL UNIQUE, option_value TEXT NOT NULL, autoload TEXT NOT NULL DEFAULT 'yes' )",
			"CREATE TABLE IF NOT EXISTS wp_coinsnapbbf_bookings (
				id INTEGER PRIMARY KEY AUTOINCREMENT, invoice_id TEXT NOT NULL DEFAULT '' UNIQUE, form_id INTEGER NOT NULL DEFAULT 0,
				status TEXT NOT NULL DEFAULT 'pending', customer_name TEXT NOT NULL DEFAULT '', customer_email TEXT NOT NULL DEFAULT '',
				customer_notes TEXT NOT NULL DEFAULT '', products TEXT NOT NULL DEFAULT '', amount NUMERIC NOT NULL DEFAULT 0,
				currency TEXT NOT NULL DEFAULT 'EUR', provider TEXT NOT NULL DEFAULT 'coinsnap', merchant_mailed INTEGER NOT NULL DEFAULT 0,
				created_at TEXT NOT NULL DEFAULT '', updated_at TEXT NOT NULL DEFAULT '' )",
			"CREATE TABLE IF NOT EXISTS wp_coinsnapbbf_payments (
				id INTEGER PRIMARY KEY AUTOINCREMENT, source_id INTEGER NOT NULL, transaction_id TEXT NOT NULL, invoice_number TEXT NULL,
				customer_name TEXT NOT NULL, customer_email TEXT NOT NULL, customer_company TEXT NULL, amount REAL NOT NULL,
				currency TEXT NOT NULL, description TEXT NULL, payment_provider TEXT NOT NULL, payment_invoice_id TEXT NOT NULL UNIQUE,
				payment_status TEXT NOT NULL DEFAULT 'unpaid', payment_url TEXT NULL, ip TEXT NULL, user_agent TEXT NULL,
				created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP )",
		);
		foreach ( $sql as $q ) {
			$this->pdo->exec( str_replace( 'IF NOT EXISTS wp_', 'IF NOT EXISTS ' . $prefix, $q ) );
		}
	}
	public function get_charset_collate() {
		return '';
	}
	public function esc_like( $s ) {
		return addcslashes( (string) $s, '_%\\' );
	}
	public function prepare( $sql, ...$args ) {
		if ( isset( $args[0] ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback( '/%[sdif]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			if ( '%d' === $m[0] ) {
				return (string) (int) $v;
			}
			if ( '%f' === $m[0] ) {
				return sprintf( '%F', (float) $v );
			}
			if ( '%i' === $m[0] ) {
				return '"' . str_replace( '"', '""', (string) $v ) . '"';
			}
			return $this->pdo->quote( (string) $v );
		}, $sql );
	}
	private function run( $sql ) {
		$this->last_error = '';
		++$this->t_queries;
		// MySQL's INSERT IGNORE.
		$sql = preg_replace( '/^INSERT IGNORE INTO/', 'INSERT OR IGNORE INTO', $sql );
		// MySQL's LIKE '...\\_...' escapes; SQLite needs an ESCAPE clause.
		if ( false !== strpos( $sql, 'LIKE' ) && false !== strpos( $sql, '\\' ) ) {
			$sql = preg_replace( "/(LIKE '[^']*')/", '$1 ESCAPE \'\\\'', $sql );
		}
		if ( preg_match( "/^SHOW TABLES LIKE '(.+)'$/", $sql, $m ) ) {
			$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = " . $this->pdo->quote( $m[1] );
		}
		try {
			return $this->pdo->query( $sql );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			return false;
		}
	}
	public function query( $sql ) {
		$st = $this->run( $sql );
		return $st ? $st->rowCount() : false;
	}
	public function get_row( $sql, $output = null ) {
		$st  = $this->run( $sql );
		$row = $st ? $st->fetch( PDO::FETCH_ASSOC ) : false;
		return $row ? $row : null;
	}
	public function get_results( $sql, $output = null ) {
		$st = $this->run( $sql );
		return $st ? $st->fetchAll( PDO::FETCH_ASSOC ) : array();
	}
	public function get_col( $sql ) {
		$st = $this->run( $sql );
		return $st ? $st->fetchAll( PDO::FETCH_COLUMN, 0 ) : array();
	}
	public function get_var( $sql ) {
		$st  = $this->run( $sql );
		$row = $st ? $st->fetch( PDO::FETCH_NUM ) : false;
		return $row ? $row[0] : null;
	}
	public function insert( $table, $data, $format = null ) {
		$cols = implode( ',', array_keys( $data ) );
		$vals = implode( ',', array_map( array( $this->pdo, 'quote' ), array_map( 'strval', array_values( $data ) ) ) );
		$n    = $this->query( "INSERT INTO \"$table\" ($cols) VALUES ($vals)" );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $n;
	}
	public function update( $table, $data, $where, $f = null, $wf = null ) {
		$set = array();
		foreach ( $data as $k => $v ) {
			$set[] = $k . ' = ' . $this->pdo->quote( (string) $v );
		}
		$cond = array();
		foreach ( $where as $k => $v ) {
			$cond[] = $k . ' = ' . $this->pdo->quote( (string) $v );
		}
		return $this->query( "UPDATE \"$table\" SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $cond ) );
	}
	public function t_booking( $invoice_id ) {
		return $this->get_row( 'SELECT * FROM wp_coinsnapbbf_bookings WHERE invoice_id = ' . $this->pdo->quote( $invoice_id ) );
	}
	public function t_payment_status( $invoice_id ) {
		return $this->get_var( 'SELECT payment_status FROM wp_coinsnapbbf_payments WHERE payment_invoice_id = ' . $this->pdo->quote( $invoice_id ) );
	}
}
$GLOBALS['wpdb'] = new T_Wpdb();

// dbDelta() for the activation routines; the tables above already exist.
if ( ! is_dir( ABSPATH . 'wp-admin/includes' ) ) {
	mkdir( ABSPATH . 'wp-admin/includes', 0777, true );
}
file_put_contents( ABSPATH . 'wp-admin/includes/upgrade.php', '<?php if ( ! function_exists( "dbDelta" ) ) { function dbDelta( $sql ) { $GLOBALS["t_dbdelta"][] = $sql; return array(); } }' );

// ---------- an older core copy, loaded first by another plugin (optional) ----------
if ( ! empty( $GLOBALS['t_old_core'] ) ) {
	// What core 1.0.0's bootstrap leaves behind: its constants, and its classes in memory before ours
	// is included. Its classes are served here from the bundled copy's files (the 1.0.0 files are not
	// in this repository); only the version matters for the gate.
	define( 'COINSNAP_CORE_VERSION', '1.0.0' );
	define( 'COINSNAP_CORE_PHP_VERSION', '7.4' );
	define( 'COINSNAP_CORE_PLUGIN_FILE', '/plugins/aaa-old/vendor/coinsnap-core.php' );
	define( 'COINSNAP_CORE_PLUGIN_DIR', '/plugins/aaa-old/vendor/' );
	define( 'COINSNAP_CORE_PLUGIN_URL', 'https://site.test/wp-content/plugins/aaa-old/vendor/' );
	$t_old_map = require dirname( __DIR__ ) . '/vendor/coinsnap/coinsnap-core/src/class-map.php';
	spl_autoload_register( function ( $class ) use ( $t_old_map ) {
		if ( 0 !== strpos( $class, 'CoinsnapCore\\' ) ) {
			return;
		}
		$rel = substr( $class, 13 );
		if ( isset( $t_old_map[ $rel ] ) ) {
			require_once dirname( __DIR__ ) . '/vendor/coinsnap/coinsnap-core/src/' . $t_old_map[ $rel ] . '.php';
		}
	} );
	class_exists( 'CoinsnapCore\\PluginInstance' );
}

// ---------- the plugin ----------
require dirname( __DIR__ ) . '/coinsnap-bitcoin-booking-form.php';

// Starts per visitor address: high by default so tests that are not about the limit are not
// throttled; a test sets $GLOBALS['t_rl'] to check the limit.
add_filter( 'coinsnapbbf_create_rate_limit', function () {
	return $GLOBALS['t_rl'] ?? 1000;
} );

/** Run plugins_loaded and init, as WordPress does after loading the plugins. */
function t_boot() {
	do_action( 'plugins_loaded' );
	do_action( 'init' );
	do_action( 'rest_api_init' );
}

/** A configured Coinsnap store, a registered webhook secret, and booking form 10 (EUR). */
function t_configure( array $settings = array() ) {
	$GLOBALS['t_opts']['coinsnapbbf_settings'] = array_merge(
		array(
			'payment_provider'  => 'coinsnap',
			'coinsnap_store_id' => 'STORE',
			'coinsnap_api_key'  => 'APIKEY-1234567890',
			'coinsnap_api_base' => 'https://coinsnap.test',
			'btcpay_host'       => '',
			'btcpay_store_id'   => '',
			'btcpay_api_key'    => '',
		),
		$settings
	);
	$GLOBALS['t_opts']['coinsnapbbf_webhook']         = array( 'coinsnap' => array( 'id' => 'WH1', 'secret' => 'whsecret', 'url' => 'https://site.test/wp-json/coinsnapbbf/v1/webhook/coinsnap' ) );
	$GLOBALS['t_opts']['coinsnap_core_records_since'] = time() - 30 * DAY_IN_SECONDS;
	$GLOBALS['t_opts']['admin_email']                 = 'merchant@example.test';
	t_form( 10, 'EUR', array( '10', '5.5', '20' ) );
}

/** A booking form post with enabled products at the given prices. */
function t_form( $id, $currency, array $prices ) {
	$GLOBALS['t_posts'][ $id ] = new WP_Post( $id, 'coinsnapbbf', 'Form ' . $id );
	$products                  = array();
	foreach ( $prices as $i => $p ) {
		$products[] = array( 'article_number' => 'A' . $i, 'description' => 'Product ' . $i, 'fiat_price' => (string) $p, 'enabled' => '1' );
	}
	$GLOBALS['t_meta'][ $id ]['_coinsnapbbf_products']         = $products;
	$GLOBALS['t_meta'][ $id ]['_coinsnapbbf_payment_settings'] = array( 'currency' => $currency, 'success_url' => 'https://site.test/thanks', 'cancel_url' => '' );
}

/** Coinsnap API: creating an invoice answers with $id; the request is logged. */
function t_create_route( $id ) {
	t_route( 'POST https://coinsnap.test/api/v1/stores/STORE/invoices', t_resp( 200, array( 'id' => $id, 'checkoutLink' => 'https://pay.test/' . $id ) ) );
}

/** Coinsnap API: what GET invoice answers. */
function t_invoice( $id, $status, $amount, $currency = 'EUR' ) {
	t_route( 'GET https://coinsnap.test/api/v1/stores/STORE/invoices/' . $id, t_resp( 200, array( 'id' => $id, 'status' => $status, 'amount' => 1, 'invoiceAmount' => $amount, 'currency' => $currency ) ) );
}

/**
 * POST /payment/create as a visitor would. With bbf_product_ids and no bbf_product_keys, the keys the
 * form page prints for those indexes (as the page's script sends them) are added.
 */
function t_create( array $params ) {
	if ( isset( $params['bbf_product_ids'] ) && is_array( $params['bbf_product_ids'] ) && ! array_key_exists( 'bbf_product_keys', $params ) ) {
		$saved                        = $GLOBALS['t_meta'][ (int) ( $params['form_id'] ?? 0 ) ]['_coinsnapbbf_products'] ?? array();
		$params['bbf_product_keys'] = array_map( function ( $i ) use ( $saved ) {
			return is_scalar( $i ) && isset( $saved[ (int) $i ] ) && is_array( $saved[ (int) $i ] ) ? \CoinsnapBBF\Services\CoinsnapBBF_Services_Payment_Service::product_key( $saved[ (int) $i ] ) : 'x';
		}, $params['bbf_product_ids'] );
	}
	$route = $GLOBALS['t_routes']['coinsnapbbf/v1/payment/create'];
	return call_user_func( $route['callback'], new WP_REST_Request( '', array(), $params ) );
}

/** A Coinsnap webhook request for an invoice, signed with $secret at time $t. */
function t_webhook( $invoice_id, $type = 'Settled', $secret = 'whsecret', $t = null ) {
	$t    = null === $t ? time() : $t;
	$body = json_encode( array( 'type' => $type, 'invoiceId' => $invoice_id, 'storeId' => 'STORE' ) );
	return new WP_REST_Request( $body, array( 'X-Coinsnap-Signature' => 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $body, $secret ) ) );
}

/** Deliver a request through the registered webhook route the way WordPress does: permission first. */
function t_deliver( WP_REST_Request $request, $provider = 'coinsnap' ) {
	$route = $GLOBALS['t_routes'][ 'coinsnapbbf/v1/webhook/' . $provider ];
	if ( true !== call_user_func( $route['permission_callback'], $request ) ) {
		return 401;
	}
	return call_user_func( $route['callback'], $request )->status;
}

/** GET /invoice/{id}/status. Returns the paid flag. */
function t_poll( $invoice_id ) {
	$route = $GLOBALS['t_routes']['coinsnapbbf/v1/invoice/(?P<invoice_id>[a-zA-Z0-9_-]+)/status'];
	$res   = call_user_func( $route['callback'], new WP_REST_Request( '', array(), array( 'invoice_id' => $invoice_id ) ) );
	return (bool) ( $res->data['data']['paid'] ?? false );
}

/** Mails sent so far whose subject names $invoice_id. */
function t_mails( $invoice_id ) {
	return count( array_filter( $GLOBALS['t_mail'], function ( $m ) use ( $invoice_id ) {
		return false !== strpos( (string) $m[1], $invoice_id );
	} ) );
}
