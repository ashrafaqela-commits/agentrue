<?php
require __DIR__ . '/bootstrap.php';
require dirname( __DIR__ ) . '/includes/class-webbotauth.php';
$W = 'Agentrue_WebBotAuth';

echo "Canonical serialization\n";
check( 'spaced legacy line', $W::canonical_signature_params( '("@authority" "@path"); created=1; expires=2; keyId="k"; alg="Ed25519"; nonce="n"; tag="agent-payer-auth"' ) === '("@authority" "@path");created=1;expires=2;keyId="k";alg="Ed25519";nonce="n";tag="agent-payer-auth"' );
check( 'already canonical unchanged', $W::canonical_signature_params( '("@authority" "signature-agent");created=1;keyid="a";tag="web-bot-auth"' ) === '("@authority" "signature-agent");created=1;keyid="a";tag="web-bot-auth"' );
check( 'component params kept', $W::canonical_signature_params( '("@authority" "signature-agent";key="sig1");created=1' ) === '("@authority" "signature-agent";key="sig1");created=1' );
check( 'extra spaces in inner list', $W::canonical_signature_params( '(  "@authority"   "@path" ) ;created=1' ) === '("@authority" "@path");created=1' );
check( 'boolean param', $W::canonical_signature_params( '("@path");created=1;flag' ) === '("@path");created=1;flag' );

$kp = sodium_crypto_sign_keypair(); $sk = sodium_crypto_sign_secretkey( $kp ); $pk = sodium_crypto_sign_publickey( $kp );
$kid = 'test-kid';
add_filter( 'agentrue_pre_tap_keys', function () use ( $kid, $pk ) { return array( array( 'kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => $kid, 'x' => Agentrue_WebBotAuth::b64url_encode( $pk ) ) ); } );
$req = array( 'method' => 'POST', 'authority' => 'shop.example.com', 'scheme' => 'https', 'path' => '/checkout/', 'query' => 'step=pay', 'headers' => array() );

echo "Visa TAP\n";
foreach ( array( 'agent-browser-auth', 'agent-payer-auth', 'agent-payment-auth' ) as $tag ) {
	foreach ( array( false => 'legacy', true => 'rfc' ) as $rfc => $name ) {
		$r = $req; $r['headers'] = $W::sign_tap( $req, $sk, $kid, $tag, '', (bool) $rfc );
		$v = $W::verify( $r );
		check( "$tag $name verifies", 'verified' === $v['status'], json_encode( $v ) );
		if ( 'agent-browser-auth' !== $tag ) check( "$tag $name intent pay", 'pay' === $v['intent'] );
		$v2 = $W::verify( $r );
		check( "$tag $name replay caught", 'replayed' === $v2['status'], $v2['status'] );
	}
}
// RFC-style agent that writes spaces in the header but signs canonical bytes.
$now = time();
$hdr = '("@authority" "@path"); created=' . $now . '; expires=' . ( $now + 300 ) . '; keyid="' . $kid . '"; alg="ed25519"; nonce="sp1"; tag="agent-browser-auth"';
$canon = $W::canonical_signature_params( $hdr );
$base = '"@authority": shop.example.com' . "\n" . '"@path": /checkout/' . "\n" . '"@signature-params": ' . $canon;
$r = $req; $r['headers'] = array( 'signature-input' => 'sig1=' . $hdr, 'signature' => 'sig1=:' . base64_encode( sodium_crypto_sign_detached( $base, $sk ) ) . ':' );
$v = $W::verify( $r ); check( 'spaced header, canonical signature verifies', 'verified' === $v['status'], json_encode( $v ) );

// Tampering.
$r = $req; $r['headers'] = $W::sign_tap( $req, $sk, $kid, 'agent-payer-auth', '', true ); $r['path'] = '/other/';
$v = $W::verify( $r ); check( 'tampered path rejected', 'verified' !== $v['status'], $v['status'] );
$r = $req; $r['headers'] = $W::sign_tap( $req, $sk, $kid, 'agent-payer-auth', '', true ); $r['headers']['signature-input'] = str_replace( 'tag="agent-payer-auth"', 'tag="agent-browser-auth"', $r['headers']['signature-input'] );
$v = $W::verify( $r ); check( 'tampered tag rejected', 'verified' !== $v['status'], $v['status'] );
$kp2 = sodium_crypto_sign_keypair();
$r = $req; $r['headers'] = $W::sign_tap( $req, sodium_crypto_sign_secretkey( $kp2 ), $kid, 'agent-payer-auth', '', true );
$v = $W::verify( $r ); check( 'wrong key rejected', 'verified' !== $v['status'], $v['status'] );
$r = $req; $r['headers'] = $W::sign_tap( $req, $sk, $kid, 'agent-payer-auth', 'fixednonce1', true ); $W::verify( $r );
$r2 = $req; $r2['headers'] = $W::sign_tap( $req, $sk, $kid, 'agent-payer-auth', 'fixednonce1', false );
$v = $W::verify( $r2 ); check( 'same nonce in other format is a replay', 'replayed' === $v['status'], $v['status'] );

echo "Web Bot Auth\n";
$origin = 'https://agent.example';
add_filter( 'agentrue_pre_directory_keys', function ( $k, $o ) use ( $origin, $pk ) { return $o === $origin ? array( array( 'kty' => 'OKP', 'crv' => 'Ed25519', 'x' => Agentrue_WebBotAuth::b64url_encode( $pk ) ) ) : $k; }, 10, 2 );
$g = array( 'method' => 'GET', 'authority' => 'shop.example.com', 'scheme' => 'https', 'path' => '/', 'query' => '', 'headers' => array() );
$g['headers'] = $W::sign( $g, $sk, $origin );
$v = $W::verify( $g, array( $origin ) ); check( 'canonical WBA verifies', 'verified' === $v['status'], json_encode( $v ) );
// Agent that adds spaces to the header but signed canonical bytes.
$g2 = $g; $g2['headers']['signature-input'] = str_replace( ';', '; ', $g['headers']['signature-input'] );
$v = $W::verify( $g2, array( $origin ) ); check( 'spaced WBA header still verifies', 'verified' === $v['status'], json_encode( $v ) );
$g3 = $g; $g3['authority'] = 'evil.example';
$v = $W::verify( $g3, array( $origin ) ); check( 'WBA tampered authority rejected', 'verified' !== $v['status'], $v['status'] );

echo "\n{$GLOBALS['_pass']} passed, {$GLOBALS['_fail']} failed\n";
exit( $GLOBALS['_fail'] ? 1 : 0 );
