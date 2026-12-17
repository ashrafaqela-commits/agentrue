<?php
// Minimal WordPress stubs so the plugin classes can be unit-tested from the CLI.
define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
$GLOBALS['_filters'] = array();
$GLOBALS['_transients'] = array();
$GLOBALS['_options'] = array();
$GLOBALS['_actions_fired'] = array();
class WP_Error { public $m; function __construct( $c = '', $m = '' ) { $this->m = $m; } function get_error_message() { return $this->m; } }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function add_filter( $tag, $cb, $prio = 10, $args = 1 ) { $GLOBALS['_filters'][ $tag ][] = array( $cb, $args ); return true; }
function add_action( $tag, $cb, $prio = 10, $args = 1 ) { return add_filter( $tag, $cb, $prio, $args ); }
function remove_filter( $tag, $cb, $prio = 10 ) { if ( empty( $GLOBALS['_filters'][ $tag ] ) ) return false; foreach ( $GLOBALS['_filters'][ $tag ] as $i => $f ) { if ( $f[0] === $cb ) unset( $GLOBALS['_filters'][ $tag ][ $i ] ); } return true; }
function apply_filters( $tag, $value, ...$args ) { if ( empty( $GLOBALS['_filters'][ $tag ] ) ) return $value; foreach ( $GLOBALS['_filters'][ $tag ] as $f ) { $value = call_user_func_array( $f[0], array_slice( array_merge( array( $value ), $args ), 0, max( 1, $f[1] ) ) ); } return $value; }
function do_action( $tag, ...$args ) { $GLOBALS['_actions_fired'][] = array( $tag, $args ); if ( empty( $GLOBALS['_filters'][ $tag ] ) ) return; foreach ( $GLOBALS['_filters'][ $tag ] as $f ) { call_user_func_array( $f[0], array_slice( $args, 0, $f[1] ) ); } }
function get_transient( $k ) { return isset( $GLOBALS['_transients'][ $k ] ) ? $GLOBALS['_transients'][ $k ] : false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['_transients'][ $k ] ); return true; }
function get_option( $k, $d = false ) { return isset( $GLOBALS['_options'][ $k ] ) ? $GLOBALS['_options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['_options'][ $k ] = $v; return true; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function home_url( $p = '' ) { return 'https://shop.example.com' . $p; }
function __( $s, $d = '' ) { return $s; }
function esc_html__( $s, $d = '' ) { return $s; }
function _n( $a, $b, $n, $d = '' ) { return 1 == $n ? $a : $b; }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $k ) ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_unslash( $s ) { return $s; }
function wp_check_invalid_utf8( $s ) { return $s; }
function wp_generate_password( $n = 12, $s = true ) { return substr( bin2hex( random_bytes( $n ) ), 0, $n ); }
function is_ssl() { return true; }
if ( ! function_exists( 'wp_remote_get' ) ) { function wp_remote_get( $u, $a = array() ) { return new WP_Error( 'offline', 'offline in tests' ); } }
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) { function wp_remote_retrieve_response_code( $r ) { return 0; } }
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) { function wp_remote_retrieve_body( $r ) { return ''; } }
function current_time( $t ) { return 'timestamp' === $t ? time() : gmdate( 'Y-m-d H:i:s' ); }
$GLOBALS['_fail'] = 0; $GLOBALS['_pass'] = 0;
function check( $name, $cond, $info = '' ) { if ( $cond ) { $GLOBALS['_pass']++; echo "  ok   $name\n"; } else { $GLOBALS['_fail']++; echo "  FAIL $name $info\n"; } }
function wp_parse_args( $a, $d = array() ) { return array_merge( $d, (array) $a ); }
