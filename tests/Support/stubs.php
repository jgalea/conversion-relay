<?php
// WordPress function stubs for the unit suite.

declare( strict_types=1 );

// phpcs:disable

function sanitize_text_field( $v ) {
	$v = trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $v ) ) );
	while ( preg_match( '/%[a-f0-9]{2}/i', $v, $m ) ) {
		$v = str_replace( $m[0], '', $v );
	}
	return $v;
}
function _n( $single, $plural, $number, $domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}
function get_current_user_id() {
	return (int) ( $GLOBALS['wpch_test_user_id'] ?? 1 );
}
function wp_generate_password( $length = 12, $special = true ) {
	return substr( md5( uniqid( '', true ) ), 0, (int) $length );
}
function is_ssl() {
	return false;
}
function wp_unslash( $v ) {
	return $v;
}
function home_url( $p = '' ) {
	return 'https://example.test' . $p;
}
function add_query_arg( ...$a ) {
	return '/';
}
function wp_hash( $v ) {
	return md5( 'salt' . $v );
}
function is_wp_error( $v ) {
	return false;
}
function sanitize_key( $v ) {
	return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $v ) );
}
function esc_url_raw( $v ) {
	return (string) $v;
}
function map_deep( $v, $cb ) {
	return $v;
}
function current_time( $t, $gmt = 0 ) {
	return gmdate( 'Y-m-d H:i:s' );
}
function set_transient( $k, $v, $ttl = 0 ) {
	$GLOBALS['wpch_test_transients'][ $k ] = $v;
	return true;
}
function get_transient( $k ) {
	return $GLOBALS['wpch_test_transients'][ $k ] ?? false;
}
function delete_transient( $k ) {
	unset( $GLOBALS['wpch_test_transients'][ $k ] );
	return true;
}
function wp_json_encode( $d, $options = 0, $depth = 512 ) {
	return json_encode( $d, $options, $depth );
}
function is_user_logged_in() {
	return ! empty( $GLOBALS['wpch_test_logged_in'] );
}
function add_action( ...$a ) {
	return true;
}
function add_filter( ...$a ) {
	return true;
}
function wp_generate_uuid4() {
	return '00000000-0000-4000-8000-000000000000';
}
function wp_safe_remote_post( $url, $args = array() ) {
	$GLOBALS['wpch_test_http'][] = array(
		'url'  => $url,
		'args' => $args,
	);
	return array(
		'response' => array( 'code' => $GLOBALS['wpch_test_http_code'] ?? 200 ),
		'body'     => $GLOBALS['wpch_test_http_body'] ?? '{}',
	);
}
function wp_remote_retrieve_response_code( $r ) {
	return $r['response']['code'];
}
function wp_remote_retrieve_body( $r ) {
	return $r['body'];
}
function wp_schedule_single_event( $time, $hook, $args = array() ) {
	// Real cron drops an event once it runs; tests that re-deliver by hand would
	// otherwise all look like duplicates, so the duplicate rule is opt-in.
	if ( ! empty( $GLOBALS['wpch_test_schedule_fails'] ) || ( ! empty( $GLOBALS['wpch_test_cron_dedupe'] ) && false !== wp_next_scheduled( $hook, $args ) ) ) {
		return false;
	}
	$GLOBALS['wpch_test_scheduled'][] = array(
		'hook' => $hook,
		'args' => $args,
	);
	return true;
}
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( $GLOBALS['wpch_test_scheduled'] ?? array() as $s ) {
		if ( $s['hook'] === $hook && $s['args'] === $args ) {
			return time();
		}
	}
	return false;
}
function spawn_cron() {
	return true;
}
function wc_get_order( $id ) {
	return $GLOBALS['wpch_test_orders'][ (int) $id ] ?? false;
}
function wc_get_orders( $args = array() ) {
	return $GLOBALS['wpch_test_orders_by_email'][ $args['billing_email'] ?? '' ] ?? array();
}
function is_search() {
	return ! empty( $GLOBALS['wpch_test_search'] );
}
function get_search_query() {
	return (string) ( $GLOBALS['wpch_test_search'] ?? '' );
}
function is_checkout() {
	return ! empty( $GLOBALS['wpch_test_checkout'] );
}
function WC() {
	return $GLOBALS['wpch_test_wc'] ?? null;
}
function get_post_meta( $id, $key = '', $single = false ) {
	return '';
}
function get_post_field( $field, $id ) {
	return '';
}
function delete_option( $name ) {
	unset( $GLOBALS['wpch_test_options'][ $name ] );
	return true;
}
function is_multisite() {
	return false;
}
function as_unschedule_all_actions( $hook = '', $args = array(), $group = '' ) {
	$GLOBALS['wpch_test_unscheduled_group'] = $group;
}
function wp_unschedule_hook( $hook ) {
	$GLOBALS['wpch_test_unscheduled_hooks'][] = $hook;
}
function wp_http_validate_url( $url ) {
	return filter_var( $url, FILTER_VALIDATE_URL ) ? $url : false;
}
function delete_metadata( $type, $id, $key, $value = '', $all = false ) {
	$GLOBALS['wpch_test_deleted_meta'][] = $key;
	return true;
}
function wcs_get_subscriptions_for_order( $order, $args = array() ) {
	$parent = $GLOBALS['wpch_test_subscription_parent'] ?? null;
	return $parent ? array(
		new class( $parent ) {
			private $parent;
			public function __construct( $parent ) {
				$this->parent = $parent;
			}
			public function get_parent() {
				return $this->parent;
			}
		},
	) : array();
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap, ...$args ) {
		return ! empty( $GLOBALS['wpch_test_caps'][ $cap ] );
	}
}
if ( ! function_exists( 'wp_print_inline_script_tag' ) ) {
	function wp_print_inline_script_tag( $js, $attributes = array() ) {
		$GLOBALS['wpch_test_inline_scripts'][] = $js;
	}
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) {
		return 'https://example.test/wp-json/' . $path;
	}
}
if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $action = -1 ) {
		return 'nonce';
	}
}
if ( ! function_exists( 'check_admin_referer' ) ) {
	function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
		return 1;
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . $path;
	}
}
if ( ! function_exists( 'wp_safe_redirect' ) ) {
	function wp_safe_redirect( $location, $status = 302 ) {
		throw new \WPConversionHub\Tests\Support\Redirected( $location );
	}
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $status;
		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}
		public function header( $key, $value ) {}
		public function get_data() {
			return $this->data;
		}
		public function get_status() {
			return $this->status;
		}
	}
}
function wp_safe_remote_get( $url, $args = array() ) {
	$GLOBALS['wpch_test_http_get'][]      = $url;
	$GLOBALS['wpch_test_http_get_args'][] = $args;
	if ( isset( $GLOBALS['wpch_test_redirects'][ $url ] ) ) {
		return array(
			'response' => array( 'code' => 301 ),
			'headers'  => array( 'location' => $GLOBALS['wpch_test_redirects'][ $url ] ),
			'body'     => '',
		);
	}
	return array(
		'response' => array( 'code' => $GLOBALS['wpch_test_http_get_codes'][ $url ] ?? 200 ),
		'headers'  => array(),
		'body'     => $GLOBALS['wpch_test_pages'][ $url ] ?? '',
	);
}
function wp_remote_retrieve_header( $r, $name ) {
	return $r['headers'][ strtolower( $name ) ] ?? '';
}
if ( ! class_exists( 'WP_Http' ) ) {
	class WP_Http {
		public static function make_absolute_url( $maybe_relative_path, $url ) {
			if ( preg_match( '#^https?://#i', $maybe_relative_path ) ) {
				return $maybe_relative_path;
			}
			$p = parse_url( $url );
			if ( 0 === strpos( $maybe_relative_path, '//' ) ) {
				return $p['scheme'] . ':' . $maybe_relative_path;
			}
			return $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) . '/' . ltrim( $maybe_relative_path, '/' );
		}
	}
}
function wp_parse_url( $url, $component = -1 ) {
	return parse_url( $url, $component );
}
function get_site_option( $name, $default = false ) {
	return $GLOBALS['wpch_test_site_options'][ $name ] ?? $default;
}
