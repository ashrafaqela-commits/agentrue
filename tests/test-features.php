<?php
function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
function add_query_arg( $a, $u ) { return $u . '?' . http_build_query( $a ); }
function get_term( $id, $tax ) { return (object) array( 'name' => 'Footwear' ); }
function gmdate_stub() {}
class WC_Order { public $meta = array(); public $notes = array(); public $total = 99.5;
	function get_meta( $k ) { return isset( $this->meta[ $k ] ) ? $this->meta[ $k ] : ''; }
	function update_meta_data( $k, $v ) { $this->meta[ $k ] = $v; }
	function add_order_note( $n ) { $this->notes[] = $n; }
	function get_total() { return $this->total; } }
class FakeProduct { public $id, $name, $price, $link;
	function __construct( $i, $n, $p ) { $this->id = $i; $this->name = $n; $this->price = $p; $this->link = 'https://shop.example.com/product/p' . $i . '/'; }
	function get_name() { return $this->name; } function get_price() { return $this->price; } function get_id() { return $this->id; }
	function get_permalink() { return $this->link; } function get_category_ids() { return array( 5 ); } }
$GLOBALS['_products'] = array( new FakeProduct( 1, 'Waterproof Hiking Boots', 120 ), new FakeProduct( 2, 'Leather Wallet', 40 ) );
function wc_get_products( $a ) { return $GLOBALS['_products']; }
// Fake storefront search: default WordPress behaviour, every word must be in the name.
$GLOBALS['_search_mode'] = 'and';
function wp_remote_get( $url, $a = array() ) { parse_str( parse_url( $url, PHP_URL_QUERY ), $q ); return array( 'q' => $q['s'] ); }
function wp_remote_retrieve_response_code( $r ) { return isset( $r['q'] ) ? 200 : 0; }
function wp_remote_retrieve_body( $r ) {
	$out = '<html><body class="search">';
	foreach ( $GLOBALS['_products'] as $p ) {
		$words = preg_split( '/\s+/', strtolower( $r['q'] ) );
		$hay   = strtolower( $p->name );
		$hit   = 'and' === $GLOBALS['_search_mode'] ? count( array_filter( $words, function ( $w ) use ( $hay ) { return false === strpos( $hay, $w ); } ) ) === 0
			: count( array_filter( $words, function ( $w ) use ( $hay ) { return strlen( $w ) > 2 && false !== strpos( $hay, $w ); } ) ) > 0;
		if ( $hit ) $out .= '<a href="' . $p->link . '">' . $p->name . '</a>';
	}
	return $out . '</body></html>';
}
require __DIR__ . '/bootstrap.php';
class Agentrue_Settings { static $on = array( 'skip_captcha_verified' => true ); static function on( $k ) { return ! empty( self::$on[ $k ] ); } static function get( $k ) { return 'monitor'; } }
class Agentrue_Stats { static function record() {} }
require dirname( __DIR__ ) . '/includes/class-webbotauth.php';
require dirname( __DIR__ ) . '/includes/class-gate.php';
require dirname( __DIR__ ) . '/includes/class-scanner.php';

echo "Search check\n";
$r = Agentrue_Scanner::search_check();
check( 'tested 2 products', 2 === $r['tested'], json_encode( $r ) );
check( 'exact names found', 2 === $r['exact_found'], json_encode( $r ) );
check( 'shopper phrases fail on AND search', 0 === $r['natural_found'], json_encode( $r ) );
check( 'example query looks natural', isset( $r['examples']['waterproof hiking footwear under 144'] ), json_encode( array_keys( $r['examples'] ) ) );
$GLOBALS['_search_mode'] = 'or';
$r = Agentrue_Scanner::search_check();
check( 'relevance search passes', 2 === $r['natural_found'], json_encode( $r ) );

echo "CAPTCHA status\n";
update_option( 'active_plugins', array() );
check( 'none', 'none' === Agentrue_Scanner::captcha_status()['state'] );
update_option( 'active_plugins', array( 'recaptcha-woo/recaptcha-woo.php', 'woocommerce/woocommerce.php' ) );
check( 'supported reCAPTCHA handled', 'handled' === Agentrue_Scanner::captcha_status()['state'] );
Agentrue_Settings::$on['skip_captcha_verified'] = false;
check( 'skip off', 'skip_off' === Agentrue_Scanner::captcha_status()['state'] );
Agentrue_Settings::$on['skip_captcha_verified'] = true;
update_option( 'active_plugins', array( 'some-other-recaptcha/x.php', 'hcaptcha-for-forms-and-more/hcaptcha.php' ) );
$c = Agentrue_Scanner::captcha_status();
check( 'unknown plugin unsupported', 'unsupported' === $c['state'] && array( 'some-other-recaptcha' ) === $c['unsupported'], json_encode( $c ) );

echo "CAPTCHA filters only for verified\n";
$ref = new ReflectionProperty( 'Agentrue_Gate', 'current' ); $ref->setAccessible( true );
$ref->setValue( null, array( 'status' => 'impostor_ua' ) );
check( 'impostor not whitelisted (rcfwc)', false === Agentrue_Gate::captcha_whitelist( false ) );
check( 'impostor not allowlisted (hcap)', false === Agentrue_Gate::captcha_whitelist_ip( false, '1.2.3.4' ) );
$ref->setValue( null, array( 'status' => 'verified' ) );
check( 'verified whitelisted (rcfwc)', true === Agentrue_Gate::captcha_whitelist( false ) );
check( 'verified allowlisted (hcap)', true === Agentrue_Gate::captcha_whitelist_ip( false, '1.2.3.4' ) );

echo "Order meta\n";
$ref->setValue( null, array( 'status' => 'verified', 'label' => 'ChatGPT agent', 'operator' => 'https://chatgpt.com', 'keyid' => 'abc123', 'intent' => 'pay', 'scheme' => 'web-bot-auth', 'reason' => '' ) );
$o = new WC_Order(); Agentrue_Gate::tag_order( $o );
check( 'host stored', 'chatgpt.com' === $o->get_meta( '_agentrue_agent_host' ) );
check( 'keyid stored', 'abc123' === $o->get_meta( '_agentrue_keyid' ) );
check( 'verified_at stored', (bool) strtotime( $o->get_meta( '_agentrue_verified_at' ) ) );
check( 'source agent_placed', 'agent_placed' === $o->get_meta( '_agentrue_source' ) );
$fired = array_filter( $GLOBALS['_actions_fired'], function ( $a ) { return 'agentrue_order_tagged' === $a[0]; } );
check( 'action fired', 1 === count( $fired ) );
$ref->setValue( null, array( 'status' => 'impostor_ua', 'label' => 'ChatGPT-User', 'operator' => '', 'keyid' => '', 'intent' => '', 'scheme' => '', 'reason' => 'claims to be ChatGPT-User but is not signed' ) );
$o2 = new WC_Order(); Agentrue_Gate::tag_order( $o2 );
check( 'impostor has no verified_at', '' === $o2->get_meta( '_agentrue_verified_at' ) );
check( 'impostor not agent_placed', 'agent_placed' !== $o2->get_meta( '_agentrue_source' ) );

echo "Impostor report\n";
$now = time();
update_option( Agentrue_Gate::LOG_OPTION, array(
	array( 't' => $now - 60, 'status' => 'impostor_ua', 'label' => 'ChatGPT-User', 'reason' => 'claims to be ChatGPT-User but is not signed', 'blocked' => false ),
	array( 't' => $now - 120, 'status' => 'impostor_ua', 'label' => 'ChatGPT-User', 'reason' => 'claims to be ChatGPT-User but is not signed', 'blocked' => true ),
	array( 't' => $now - 180, 'status' => 'invalid', 'label' => 'chatgpt.com', 'reason' => 'signature does not match', 'blocked' => false ),
	array( 't' => $now - 200, 'status' => 'verified', 'label' => 'ChatGPT agent', 'reason' => '', 'blocked' => false ),
	array( 't' => $now - 40 * 86400, 'status' => 'impostor_ua', 'label' => 'Old', 'reason' => 'x', 'blocked' => false ),
) );
$rows = Agentrue_Gate::impostors( 30 );
check( 'two groups', 2 === count( $rows ), json_encode( $rows ) );
check( 'top group counted', 'ChatGPT-User' === $rows[0]['label'] && 2 === $rows[0]['count'] && 1 === $rows[0]['blocked'] );
check( 'verified excluded, old excluded', ! in_array( 'Old', array_column( $rows, 'label' ), true ) );

echo "\n{$GLOBALS['_pass']} passed, {$GLOBALS['_fail']} failed\n";
exit( $GLOBALS['_fail'] ? 1 : 0 );
