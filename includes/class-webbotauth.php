<?php
defined( 'ABSPATH' ) || exit;

/**
 * Agent signature verifier (HTTP Message Signatures, RFC 9421): Web Bot Auth and
 * Visa Trusted Agent Protocol.
 *
 * Verifies that a request really comes from the AI agent operator it claims,
 * entirely inside WordPress: no third-party verification service.
 *
 * Flow:
 *  1. Read Signature-Input, Signature and Signature-Agent headers.
 *  2. Fetch the operator's key directory: {Signature-Agent origin}/.well-known/http-message-signatures-directory
 *     (cached). Only allow-listed operators are fetched unless "verify any operator" is on.
 *  3. Find the key whose JWK thumbprint (RFC 7638) equals keyid.
 *  4. Rebuild the RFC 9421 signature base and verify the Ed25519 signature with libsodium.
 *
 * Visa Trusted Agent Protocol signatures (tags agent-browser-auth / agent-payer-auth) are
 * checked against Visa's published key set (Ed25519 or RSA-PSS), with an 8 minute maximum
 * window and a nonce that may only be used once.
 */
class Agentrue_WebBotAuth {

	const DIRECTORY_PATH = '/.well-known/http-message-signatures-directory';
	const CLOCK_SKEW     = 60;
	const VISA_JWKS      = 'https://mcp.visa.com/.well-known/jwks';
	const VISA_OPERATOR  = 'https://mcp.visa.com';
	const TAP_TAGS       = array( 'agent-browser-auth', 'agent-payer-auth', 'agent-payment-auth' );
	const TAP_MAX_WINDOW = 480;

	/* ------------------------------------------------------------------ */
	/* Structured-field mini parser (enough of RFC 8941 for these headers) */
	/* ------------------------------------------------------------------ */

	/**
	 * Parse an sf-dictionary into label => raw member string.
	 * Splits on top-level commas (ignores commas inside quotes, parentheses or :byte sequences:).
	 *
	 * @param string $header Header value.
	 * @return array
	 */
	public static function split_dictionary( $header ) {
		$out   = array();
		$buf   = '';
		$depth = 0;
		$inq   = false;
		$inb   = false;
		$len   = strlen( (string) $header );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $header[ $i ];
			if ( $inq ) {
				$buf .= $c;
				if ( '\\' === $c && $i + 1 < $len ) {
					$buf .= $header[ ++$i ];
				} elseif ( '"' === $c ) {
					$inq = false;
				}
				continue;
			}
			if ( '"' === $c ) {
				$inq = true;
			} elseif ( ':' === $c && 0 === $depth ) {
				$inb = ! $inb;
			} elseif ( '(' === $c ) {
				$depth++;
			} elseif ( ')' === $c ) {
				$depth--;
			} elseif ( ',' === $c && 0 === $depth && ! $inb ) {
				self::add_member( $out, $buf );
				$buf = '';
				continue;
			}
			$buf .= $c;
		}
		self::add_member( $out, $buf );
		return $out;
	}

	protected static function add_member( array &$out, $raw ) {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return;
		}
		$eq = strpos( $raw, '=' );
		if ( false === $eq ) {
			$out[ strtolower( $raw ) ] = '?1';
			return;
		}
		$out[ strtolower( trim( substr( $raw, 0, $eq ) ) ) ] = trim( substr( $raw, $eq + 1 ) );
	}

	/** Unquote an sf-string, or return null if not a string. */
	public static function sf_string( $value ) {
		$value = trim( (string) $value );
		if ( strlen( $value ) < 2 || '"' !== $value[0] || '"' !== substr( $value, -1 ) ) {
			return null;
		}
		return stripcslashes( substr( $value, 1, -1 ) );
	}

	/**
	 * Parse ";k=v;k2=v2" parameters into array (values unquoted / int).
	 *
	 * @param string $params Raw parameter string.
	 */
	public static function parse_params( $params ) {
		$out = array();
		if ( ! preg_match_all( '/;\s*([a-z0-9_\-\.\*]+)(?:=("(?:[^"\\\\]|\\\\.)*"|[^;]*))?/i', (string) $params, $m, PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $p ) {
			$v = isset( $p[2] ) ? trim( $p[2] ) : '?1';
			$s = self::sf_string( $v );
			if ( null !== $s ) {
				$v = $s;
			} elseif ( preg_match( '/^-?\d+$/', $v ) ) {
				$v = (int) $v;
			}
			$out[ strtolower( $p[1] ) ] = $v;
		}
		return $out;
	}

	/**
	 * Parse one Signature-Input member: ("a" "b";key="x");created=1;keyid="..".
	 *
	 * @param string $raw Member value.
	 * @return array|null [ 'components' => [ [identifier, name, params] ], 'params' => [...], 'raw' => string ]
	 */
	public static function parse_signature_input( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw || '(' !== $raw[0] ) {
			return null;
		}
		$close = self::matching_paren( $raw );
		if ( false === $close ) {
			return null;
		}
		$inner      = substr( $raw, 1, $close - 1 );
		$params_raw = substr( $raw, $close + 1 );
		$components = array();
		if ( preg_match_all( '/("(?:[^"\\\\]|\\\\.)*")((?:;[a-z0-9_\-\.\*]+(?:=(?:"(?:[^"\\\\]|\\\\.)*"|[^\s;]*))?)*)/i', $inner, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $c ) {
				$components[] = array(
					'identifier' => $c[1] . $c[2],
					'name'       => strtolower( (string) self::sf_string( $c[1] ) ),
					'params'     => self::parse_params( $c[2] ),
				);
			}
		}
		return array(
			'components' => $components,
			'params'     => self::parse_params( $params_raw ),
			'raw'        => $raw,
		);
	}

	protected static function matching_paren( $s ) {
		$inq = false;
		$len = strlen( $s );
		for ( $i = 1; $i < $len; $i++ ) {
			$c = $s[ $i ];
			if ( $inq ) {
				if ( '\\' === $c ) {
					$i++;
				} elseif ( '"' === $c ) {
					$inq = false;
				}
				continue;
			}
			if ( '"' === $c ) {
				$inq = true;
			} elseif ( ')' === $c ) {
				return $i;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                             */
	/* ------------------------------------------------------------------ */

	public static function b64url_decode( $s ) {
		$s = strtr( (string) $s, '-_', '+/' );
		$p = strlen( $s ) % 4;
		if ( $p ) {
			$s .= str_repeat( '=', 4 - $p );
		}
		return base64_decode( $s, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	public static function b64url_encode( $bin ) {
		return rtrim( strtr( base64_encode( $bin ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/** RFC 7638 thumbprint of an OKP/Ed25519 JWK. */
	public static function jwk_thumbprint( array $jwk ) {
		if ( empty( $jwk['x'] ) ) {
			return '';
		}
		$json = '{"crv":"' . ( isset( $jwk['crv'] ) ? $jwk['crv'] : 'Ed25519' ) . '","kty":"' . ( isset( $jwk['kty'] ) ? $jwk['kty'] : 'OKP' ) . '","x":"' . $jwk['x'] . '"}';
		return self::b64url_encode( hash( 'sha256', $json, true ) );
	}

	/** Normalise an operator URL to its https origin, or '' if not acceptable. */
	public static function origin( $url ) {
		$parts = wp_parse_url( trim( (string) $url ) );
		if ( empty( $parts['host'] ) || empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) ) {
			return '';
		}
		$origin = 'https://' . strtolower( $parts['host'] );
		if ( ! empty( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			$origin .= ':' . (int) $parts['port'];
		}
		return $origin;
	}

	/* ------------------------------------------------------------------ */
	/* Key directories                                                     */
	/* ------------------------------------------------------------------ */

	/**
	 * Fetch a JSON key set ({"keys":[...]}) and cache it.
	 *
	 * @param string $url    HTTPS URL.
	 * @param string $accept Accept header.
	 * @return array|WP_Error Raw key list.
	 */
	protected static function fetch_key_set( $url, $accept ) {
		$cache_key = 'agentrue_keys_' . md5( $url );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return isset( $cached['error'] ) ? new WP_Error( 'directory_unavailable', $cached['error'] ) : $cached['keys'];
		}
		$res = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 3,
				'redirection' => 1,
				'headers'     => array( 'Accept' => $accept ),
			)
		);
		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			$msg = is_wp_error( $res ) ? $res->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $res );
			set_transient( $cache_key, array( 'error' => $msg ), 10 * MINUTE_IN_SECONDS );
			return new WP_Error( 'directory_unavailable', $msg );
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		$keys = ( is_array( $data ) && isset( $data['keys'] ) && is_array( $data['keys'] ) ) ? array_values( array_filter( $data['keys'], 'is_array' ) ) : array();
		set_transient( $cache_key, array( 'keys' => $keys ), HOUR_IN_SECONDS );
		return $keys;
	}

	/**
	 * Return the Ed25519 JWKs published by a Web Bot Auth operator origin (cached).
	 *
	 * @param string $origin https origin.
	 * @return array|WP_Error
	 */
	public static function directory_keys( $origin ) {
		/**
		 * Short-circuit the key directory (used by the built-in self-test and unit tests).
		 *
		 * @param array|null $keys   Keys, or null to fetch normally.
		 * @param string     $origin Operator origin.
		 */
		$pre = apply_filters( 'agentrue_pre_directory_keys', null, $origin );
		if ( is_array( $pre ) ) {
			return $pre;
		}
		$keys = self::fetch_key_set( $origin . self::DIRECTORY_PATH, 'application/http-message-signatures-directory+json, application/json' );
		if ( is_wp_error( $keys ) ) {
			return $keys;
		}
		return array_values(
			array_filter(
				$keys,
				function ( $k ) {
					return isset( $k['kty'], $k['x'] ) && 'OKP' === $k['kty'];
				}
			)
		);
	}

	/**
	 * Public keys of agents registered with a payment network's Trusted Agent Protocol (Visa).
	 *
	 * @return array|WP_Error Keys (OKP Ed25519 or RSA) that carry a kid.
	 */
	public static function tap_keys() {
		/**
		 * Short-circuit the Trusted Agent Protocol key set (used by the self-test and tests).
		 *
		 * @param array|null $keys Keys, or null to fetch normally.
		 */
		$pre = apply_filters( 'agentrue_pre_tap_keys', null );
		if ( is_array( $pre ) ) {
			return $pre;
		}
		/**
		 * JWKS endpoints that publish Trusted Agent Protocol keys.
		 *
		 * @param string[] $urls HTTPS URLs.
		 */
		$urls  = (array) apply_filters( 'agentrue_tap_jwks_urls', array( self::VISA_JWKS ) );
		$all   = array();
		$error = null;
		foreach ( $urls as $url ) {
			if ( 0 !== strpos( (string) $url, 'https://' ) ) {
				continue;
			}
			$keys = self::fetch_key_set( (string) $url, 'application/json' );
			if ( is_wp_error( $keys ) ) {
				$error = $keys;
				continue;
			}
			foreach ( $keys as $k ) {
				if ( empty( $k['kid'] ) || empty( $k['kty'] ) ) {
					continue;
				}
				if ( ( 'OKP' === $k['kty'] && ! empty( $k['x'] ) ) || ( 'RSA' === $k['kty'] && ! empty( $k['n'] ) && ! empty( $k['e'] ) ) ) {
					$all[] = $k;
				}
			}
		}
		if ( empty( $all ) && $error ) {
			return $error;
		}
		return $all;
	}

	/* ------------------------------------------------------------------ */
	/* Crypto                                                              */
	/* ------------------------------------------------------------------ */

	/** DER length bytes. */
	protected static function der_len( $len ) {
		if ( $len < 128 ) {
			return chr( $len );
		}
		$bytes = ltrim( pack( 'N', $len ), "\0" );
		return chr( 0x80 | strlen( $bytes ) ) . $bytes;
	}

	/** DER INTEGER from unsigned big-endian bytes. */
	protected static function der_int( $bin ) {
		$bin = ltrim( $bin, "\0" );
		if ( '' === $bin || ord( $bin[0] ) > 0x7f ) {
			$bin = "\0" . $bin;
		}
		return "\x02" . self::der_len( strlen( $bin ) ) . $bin;
	}

	/**
	 * PEM public key from an RSA JWK.
	 *
	 * @param array $jwk JWK with n and e.
	 * @return string|false
	 */
	public static function rsa_pem_from_jwk( array $jwk ) {
		$n = self::b64url_decode( isset( $jwk['n'] ) ? $jwk['n'] : '' );
		$e = self::b64url_decode( isset( $jwk['e'] ) ? $jwk['e'] : '' );
		if ( ! $n || ! $e ) {
			return false;
		}
		$rsa  = self::der_int( $n ) . self::der_int( $e );
		$rsa  = "\x30" . self::der_len( strlen( $rsa ) ) . $rsa;
		$alg  = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
		$bits = "\x03" . self::der_len( strlen( $rsa ) + 1 ) . "\0" . $rsa;
		$spki = "\x30" . self::der_len( strlen( $alg ) + strlen( $bits ) ) . $alg . $bits;
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $spki ), 64, "\n" ) . "-----END PUBLIC KEY-----\n"; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/** MGF1 with SHA-256. */
	protected static function mgf1( $seed, $len ) {
		$out = '';
		for ( $i = 0; strlen( $out ) < $len; $i++ ) {
			$out .= hash( 'sha256', $seed . pack( 'N', $i ), true );
		}
		return substr( $out, 0, $len );
	}

	/**
	 * Verify an RSASSA-PSS (SHA-256, MGF1-SHA-256) signature. Accepts any salt length,
	 * so both the JOSE PS256 convention (32 bytes) and the "maximum" salt length work.
	 *
	 * @param string $message   Signed bytes.
	 * @param string $signature Signature bytes.
	 * @param array  $jwk       RSA JWK.
	 * @return bool
	 */
	public static function rsa_pss_verify( $message, $signature, array $jwk ) {
		if ( ! function_exists( 'openssl_public_decrypt' ) ) {
			return false;
		}
		$pem = self::rsa_pem_from_jwk( $jwk );
		$key = $pem ? openssl_pkey_get_public( $pem ) : false;
		if ( ! $key ) {
			return false;
		}
		$n = ltrim( (string) self::b64url_decode( $jwk['n'] ), "\0" );
		$k = strlen( $n );
		if ( $k < 128 || strlen( $signature ) !== $k ) {
			return false;
		}
		$raw = '';
		if ( ! openssl_public_decrypt( $signature, $raw, $key, OPENSSL_NO_PADDING ) ) {
			return false;
		}
		$raw      = str_pad( $raw, $k, "\0", STR_PAD_LEFT );
		$mod_bits = ( $k - 1 ) * 8 + strlen( decbin( ord( $n[0] ) ) );
		$em_bits  = $mod_bits - 1;
		$em_len   = (int) ceil( $em_bits / 8 );
		$em       = substr( $raw, -$em_len );
		if ( strlen( $raw ) > $em_len && trim( substr( $raw, 0, strlen( $raw ) - $em_len ), "\0" ) !== '' ) {
			return false;
		}
		$h_len = 32;
		if ( $em_len < $h_len + 2 || "\xbc" !== substr( $em, -1 ) ) {
			return false;
		}
		$masked = substr( $em, 0, $em_len - $h_len - 1 );
		$h      = substr( $em, $em_len - $h_len - 1, $h_len );
		$zbits  = 8 * $em_len - $em_bits;
		$mask   = ( 0xff >> $zbits ) & 0xff;
		if ( ord( $masked[0] ) & ~$mask & 0xff ) {
			return false;
		}
		$db    = $masked ^ self::mgf1( $h, strlen( $masked ) );
		$db[0] = chr( ord( $db[0] ) & $mask );
		$pos   = strspn( $db, "\0" );
		if ( $pos >= strlen( $db ) || "\x01" !== $db[ $pos ] ) {
			return false;
		}
		$salt = substr( $db, $pos + 1 );
		$m    = str_repeat( "\0", 8 ) . hash( 'sha256', $message, true ) . $salt;
		return hash_equals( $h, hash( 'sha256', $m, true ) );
	}

	/**
	 * Verify a signature with a JWK and algorithm.
	 *
	 * @param string $alg       ed25519 | rsa-pss-sha256.
	 * @param array  $jwk       Public key.
	 * @param string $base      Signature base.
	 * @param string $signature Signature bytes.
	 * @return bool
	 */
	protected static function verify_with( $alg, array $jwk, $base, $signature ) {
		if ( 'ed25519' === $alg ) {
			if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) || empty( $jwk['x'] ) ) {
				return false;
			}
			$pub = self::b64url_decode( $jwk['x'] );
			if ( false === $pub || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $pub ) || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) ) {
				return false;
			}
			return sodium_crypto_sign_verify_detached( $signature, $base, $pub );
		}
		if ( 'rsa-pss-sha256' === $alg && isset( $jwk['kty'] ) && 'RSA' === $jwk['kty'] ) {
			return self::rsa_pss_verify( $base, $signature, $jwk );
		}
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Replay protection                                                   */
	/* ------------------------------------------------------------------ */

	/**
	 * Record a nonce and report whether it was already used.
	 *
	 * @param string $scope Key scope (scheme + key id).
	 * @param string $nonce Nonce from the signature.
	 * @param int    $ttl   Seconds to remember it.
	 * @return bool True if this nonce was seen before.
	 */
	public static function nonce_seen( $scope, $nonce, $ttl ) {
		$key = 'agentrue_nonce_' . md5( $scope . '|' . $nonce );
		if ( false !== get_transient( $key ) ) {
			return true;
		}
		set_transient( $key, 1, max( 60, (int) $ttl ) );
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Signature base (RFC 9421 §2.5)                                      */
	/* ------------------------------------------------------------------ */

	/**
	 * Value of one covered component, or null if it cannot be resolved.
	 *
	 * @param array $component Parsed component.
	 * @param array $req       Request: method, authority, path, query, scheme, headers (lowercase => value).
	 */
	public static function component_value( array $component, array $req ) {
		$name = $component['name'];
		switch ( $name ) {
			case '@method':
				return strtoupper( $req['method'] );
			case '@authority':
				return strtolower( $req['authority'] );
			case '@scheme':
				return strtolower( $req['scheme'] );
			case '@path':
				return '' === $req['path'] ? '/' : $req['path'];
			case '@query':
				return '?' . $req['query'];
			case '@target-uri':
				return strtolower( $req['scheme'] ) . '://' . strtolower( $req['authority'] ) . $req['path'] . ( '' !== $req['query'] ? '?' . $req['query'] : '' );
			case '@request-target':
				return $req['path'] . ( '' !== $req['query'] ? '?' . $req['query'] : '' );
		}
		if ( '@' === substr( $name, 0, 1 ) ) {
			return null; // Unsupported derived component.
		}
		if ( ! isset( $req['headers'][ $name ] ) ) {
			return null;
		}
		$value = trim( preg_replace( '/\s+/', ' ', (string) $req['headers'][ $name ] ) );
		if ( isset( $component['params']['key'] ) ) {
			$dict = self::split_dictionary( $value );
			$k    = strtolower( (string) $component['params']['key'] );
			return isset( $dict[ $k ] ) ? $dict[ $k ] : null;
		}
		return $value;
	}

	public static function signature_base( array $parsed, array $req, $params_line = null ) {
		$lines = array();
		foreach ( $parsed['components'] as $c ) {
			$v = self::component_value( $c, $req );
			if ( null === $v ) {
				return null;
			}
			$lines[] = $c['identifier'] . ': ' . $v;
		}
		$lines[] = '"@signature-params": ' . ( null === $params_line ? $parsed['raw'] : $params_line );
		return implode( "\n", $lines );
	}

	/**
	 * The Signature-Input member re-serialized in canonical Structured Fields form
	 * (RFC 9421 section 2.3): single spaces between inner-list items and no spaces
	 * around ";". Parameter names and values keep the spelling the agent declared.
	 *
	 * @param string $raw Member value as received.
	 * @return string|null Canonical form, or null if it cannot be parsed.
	 */
	public static function canonical_signature_params( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw || '(' !== $raw[0] ) {
			return null;
		}
		$close = self::matching_paren( $raw );
		if ( false === $close ) {
			return null;
		}
		$item_re  = '/("(?:[^"\\\\]|\\\\.)*")((?:\s*;\s*[a-z0-9_\-\.\*]+(?:=(?:"(?:[^"\\\\]|\\\\.)*"|[^\s;"]*))?)*)/i';
		$param_re = '/;\s*([a-z0-9_\-\.\*]+)(?:\s*=\s*("(?:[^"\\\\]|\\\\.)*"|[^\s;]*))?/i';
		$items    = array();
		if ( preg_match_all( $item_re, substr( $raw, 1, $close - 1 ), $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $c ) {
				$items[] = $c[1] . self::canonical_param_string( $c[2], $param_re );
			}
		}
		return '(' . implode( ' ', $items ) . ')' . self::canonical_param_string( substr( $raw, $close + 1 ), $param_re );
	}

	/** Rebuild ";a=1; b=\"x\"" as ";a=1;b=\"x\"". */
	protected static function canonical_param_string( $params, $param_re ) {
		$out = '';
		if ( preg_match_all( $param_re, (string) $params, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $p ) {
				$out .= ';' . $p[1] . ( isset( $p[2] ) && '' !== $p[2] ? '=' . $p[2] : '' );
			}
		}
		return $out;
	}

	/**
	 * The @signature-params lines to try. Agents that follow RFC 9421 sign the canonical
	 * form; Visa's reference agent signs the header text as written ("; " separators).
	 * Both are accepted so the plugin keeps working while agents move to the RFC form.
	 *
	 * @param array $parsed Parsed Signature-Input member.
	 * @return string[]
	 */
	public static function params_line_variants( array $parsed ) {
		$lines     = array( $parsed['raw'] );
		$canonical = self::canonical_signature_params( $parsed['raw'] );
		if ( null !== $canonical && $canonical !== $parsed['raw'] ) {
			$lines[] = $canonical;
		}
		return $lines;
	}

	/* ------------------------------------------------------------------ */
	/* Verify                                                              */
	/* ------------------------------------------------------------------ */

	/** Decode an sf-binary ":base64:" signature value. */
	protected static function signature_bytes( $raw ) {
		if ( ! preg_match( '/^:([A-Za-z0-9+\/=]+):$/', trim( (string) $raw ), $m ) ) {
			return false;
		}
		return base64_decode( $m[1], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/** True if the parsed input covers a component. */
	protected static function covers( array $parsed, $name ) {
		foreach ( $parsed['components'] as $c ) {
			if ( $name === $c['name'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Verify a request.
	 *
	 * Two schemes are supported:
	 *  - Web Bot Auth (tag "web-bot-auth"): keys from the operator named in Signature-Agent.
	 *  - Visa Trusted Agent Protocol (tags "agent-browser-auth" / "agent-payer-auth"): keys from Visa's key set.
	 *
	 * @param array $req     Request description (see component_value) – headers keys lowercase.
	 * @param array $trusted Allow-listed Web Bot Auth operator origins.
	 * @param bool  $any     Fetch directories for operators not in the allow-list.
	 * @param array $opts    Options: tap (bool) accept Trusted Agent Protocol signatures.
	 * @return array { status, reason, operator, keyid, scheme, intent }
	 */
	public static function verify( array $req, array $trusted = array(), $any = false, array $opts = array() ) {
		$opts   = wp_parse_args( $opts, array( 'tap' => true ) );
		$h      = $req['headers'];
		$result = array(
			'status'   => 'unsigned',
			'reason'   => '',
			'operator' => '',
			'keyid'    => '',
			'scheme'   => '',
			'intent'   => '',
		);
		if ( empty( $h['signature-input'] ) || empty( $h['signature'] ) ) {
			return $result;
		}
		$result['status'] = 'invalid';

		$inputs = self::split_dictionary( $h['signature-input'] );
		$sigs   = self::split_dictionary( $h['signature'] );

		// Pick the signature to check: a Trusted Agent Protocol tag first, then web-bot-auth, then the first one.
		$pick = null;
		$rank = 99;
		foreach ( $inputs as $label => $raw ) {
			$p = self::parse_signature_input( $raw );
			if ( ! $p || ! isset( $sigs[ $label ] ) ) {
				continue;
			}
			$tag = isset( $p['params']['tag'] ) ? (string) $p['params']['tag'] : '';
			$r   = in_array( $tag, self::TAP_TAGS, true ) ? ( $opts['tap'] ? 0 : 98 ) : ( 'web-bot-auth' === $tag ? 1 : 2 );
			if ( $r < $rank ) {
				$rank = $r;
				$pick = array( $label, $p, $tag );
			}
		}
		if ( ! $pick ) {
			$result['reason'] = 'malformed signature headers';
			return $result;
		}
		list( $label, $parsed, $tag ) = $pick;

		$sig = self::signature_bytes( $sigs[ $label ] );
		if ( false === $sig || '' === $sig ) {
			$result['reason'] = 'malformed signature value';
			return $result;
		}

		$params = $parsed['params'];
		$now    = time();
		if ( empty( $params['created'] ) || empty( $params['expires'] ) ) {
			$result['reason'] = 'missing created/expires';
			return $result;
		}
		if ( (int) $params['created'] > $now + self::CLOCK_SKEW ) {
			$result['reason'] = 'signature created in the future';
			return $result;
		}
		if ( (int) $params['expires'] < $now - self::CLOCK_SKEW ) {
			$result['reason'] = 'signature expired';
			return $result;
		}
		$result['keyid'] = isset( $params['keyid'] ) ? (string) $params['keyid'] : '';

		if ( 0 === $rank ) {
			return self::verify_tap( $req, $parsed, $sig, $tag, $result );
		}
		return self::verify_wba( $req, $parsed, $label, $sig, $trusted, $any, $result );
	}

	/**
	 * Web Bot Auth: Ed25519 key from the operator's published directory.
	 */
	protected static function verify_wba( array $req, array $parsed, $label, $sig, array $trusted, $any, array $result ) {
		$h                = $req['headers'];
		$params           = $parsed['params'];
		$result['scheme'] = 'web-bot-auth';

		if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			$result['reason'] = 'libsodium not available on this server';
			return $result;
		}
		if ( isset( $params['alg'] ) && 'ed25519' !== strtolower( (string) $params['alg'] ) ) {
			$result['reason'] = 'unsupported algorithm';
			return $result;
		}

		// Operator from Signature-Agent (sf-string, or dictionary member matching the label).
		$agent_raw = isset( $h['signature-agent'] ) ? (string) $h['signature-agent'] : '';
		$agent_url = self::sf_string( $agent_raw );
		if ( null === $agent_url ) {
			$dict      = self::split_dictionary( $agent_raw );
			$agent_url = isset( $dict[ $label ] ) ? self::sf_string( $dict[ $label ] ) : ( $dict ? self::sf_string( reset( $dict ) ) : null );
		}
		$origin = self::origin( (string) $agent_url );
		if ( '' === $origin ) {
			$result['reason'] = 'missing or non-https Signature-Agent';
			return $result;
		}
		$result['operator'] = $origin;

		// Signature-Agent must itself be covered by the signature, otherwise it can be swapped.
		if ( ! self::covers( $parsed, 'signature-agent' ) ) {
			$result['reason'] = 'Signature-Agent not covered by signature';
			return $result;
		}

		if ( ! in_array( $origin, $trusted, true ) && ! $any ) {
			$result['status'] = 'unknown_operator';
			$result['reason'] = 'operator not in allow-list';
			return $result;
		}

		$keys = self::directory_keys( $origin );
		if ( is_wp_error( $keys ) ) {
			$result['status'] = 'unverifiable';
			$result['reason'] = 'key directory unavailable: ' . $keys->get_error_message();
			return $result;
		}
		$keyid = $result['keyid'];
		$jwk   = null;
		foreach ( $keys as $k ) {
			if ( ( isset( $k['kid'] ) && $k['kid'] === $keyid ) || self::jwk_thumbprint( $k ) === $keyid ) {
				$jwk = $k;
				break;
			}
		}
		if ( ! $jwk ) {
			$result['reason'] = 'key not found in operator directory';
			return $result;
		}

		$ok = false;
		foreach ( self::params_line_variants( $parsed ) as $line ) {
			$base = self::signature_base( $parsed, $req, $line );
			if ( null === $base ) {
				$result['reason'] = 'a covered component is missing from the request';
				return $result;
			}
			if ( self::verify_with( 'ed25519', $jwk, $base, $sig ) ) {
				$ok = true;
				break;
			}
		}
		if ( ! $ok ) {
			$result['reason'] = 'signature does not match';
			return $result;
		}

		// Replay protection for requests that change something (cart, checkout, account).
		if ( ! empty( $params['nonce'] ) && ! in_array( strtoupper( $req['method'] ), array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
			if ( self::nonce_seen( 'wba|' . $origin . '|' . $keyid, (string) $params['nonce'], (int) $params['expires'] - time() + self::CLOCK_SKEW ) ) {
				$result['status'] = 'replayed';
				$result['reason'] = 'this signed request was already used once';
				return $result;
			}
		}

		$result['status'] = 'verified';
		return $result;
	}

	/**
	 * Visa Trusted Agent Protocol: Ed25519 or RSA-PSS key from Visa's key set, at most an
	 * 8 minute window, a fresh nonce, and @authority + @path covered.
	 */
	protected static function verify_tap( array $req, array $parsed, $sig, $tag, array $result ) {
		$params             = $parsed['params'];
		$result['scheme']   = 'visa-tap';
		$result['operator'] = self::VISA_OPERATOR;
		$result['intent']   = in_array( $tag, array( 'agent-payer-auth', 'agent-payment-auth' ), true ) ? 'pay' : 'browse';

		foreach ( array( 'keyid', 'alg', 'nonce' ) as $p ) {
			if ( empty( $params[ $p ] ) ) {
				$result['reason'] = 'missing ' . $p;
				return $result;
			}
		}
		$alg = strtolower( (string) $params['alg'] );
		if ( 'ps256' === $alg ) {
			$alg = 'rsa-pss-sha256';
		}
		if ( ! in_array( $alg, array( 'ed25519', 'rsa-pss-sha256' ), true ) ) {
			$result['reason'] = 'unsupported algorithm';
			return $result;
		}
		if ( (int) $params['expires'] - (int) $params['created'] > self::TAP_MAX_WINDOW ) {
			$result['reason'] = 'validity window longer than 8 minutes';
			return $result;
		}
		if ( ! self::covers( $parsed, '@authority' ) || ! self::covers( $parsed, '@path' ) ) {
			$result['reason'] = '@authority and @path must be signed';
			return $result;
		}

		$keys = self::tap_keys();
		if ( is_wp_error( $keys ) ) {
			$result['status'] = 'unverifiable';
			$result['reason'] = 'Visa key set unavailable: ' . $keys->get_error_message();
			return $result;
		}
		$jwk = null;
		foreach ( $keys as $k ) {
			if ( isset( $k['kid'] ) && (string) $k['kid'] === $result['keyid'] ) {
				$jwk = $k;
				break;
			}
		}
		if ( ! $jwk ) {
			$result['reason'] = 'key not registered with Visa';
			return $result;
		}

		// Visa's reference agent signs @path with the query string included; RFC 9421 signs the path only. Accept either.
		$variants = array( $req );
		if ( '' !== $req['query'] ) {
			$with_query          = $req;
			$with_query['path']  = $req['path'] . '?' . $req['query'];
			$variants            = array( $with_query, $req );
		}
		$ok = false;
		foreach ( $variants as $v ) {
			foreach ( self::params_line_variants( $parsed ) as $line ) {
				$base = self::signature_base( $parsed, $v, $line );
				if ( null !== $base && self::verify_with( $alg, $jwk, $base, $sig ) ) {
					$ok = true;
					break 2;
				}
			}
		}
		if ( ! $ok ) {
			$result['reason'] = 'signature does not match';
			return $result;
		}
		if ( self::nonce_seen( 'tap|' . $result['keyid'], (string) $params['nonce'], self::TAP_MAX_WINDOW + self::CLOCK_SKEW ) ) {
			$result['status'] = 'replayed';
			$result['reason'] = 'this signed request was already used once';
			return $result;
		}
		$result['status'] = 'verified';
		return $result;
	}

	/**
	 * Sanitize a raw HTTP header or request-target value.
	 *
	 * Signature verification needs the exact bytes the agent signed, so the
	 * value is not reformatted (sanitize_text_field() would strip percent
	 * encodings and collapse spaces and break valid signatures). Instead it is
	 * limited to what HTTP allows: valid UTF-8, no control characters, and a
	 * maximum length.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $max   Maximum length.
	 * @return string
	 */
	public static function sanitize_http_value( $value, $max = 8192 ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = wp_check_invalid_utf8( (string) $value );
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
		return substr( $value, 0, $max );
	}

	/** Build the request description from PHP globals (all values sanitized). */
	public static function current_request() {
		$headers = array();
		foreach ( array_keys( $_SERVER ) as $k ) {
			if ( ! is_string( $k ) || 0 !== strpos( $k, 'HTTP_' ) ) {
				continue;
			}
			$name = sanitize_key( str_replace( '_', '-', substr( $k, 5 ) ) );
			if ( '' === $name || ! isset( $_SERVER[ $k ] ) || ! is_string( $_SERVER[ $k ] ) ) {
				continue;
			}
			$headers[ $name ] = self::sanitize_http_value( wp_unslash( $_SERVER[ $k ] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_http_value().
		}

		$uri = isset( $_SERVER['REQUEST_URI'] ) ? self::sanitize_http_value( wp_unslash( $_SERVER['REQUEST_URI'] ), 4096 ) : '/'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_http_value().
		if ( '' === $uri || '/' !== $uri[0] ) {
			$uri = '/';
		}
		$qpos = strpos( $uri, '?' );

		$host = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$host = strtolower( (string) preg_replace( '/[^A-Za-z0-9.\-:\[\]]/', '', $host ) );
		if ( '' === $host ) {
			$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		}

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		$method = (string) preg_replace( '/[^A-Z]/', '', strtoupper( $method ) );
		if ( '' === $method ) {
			$method = 'GET';
		}

		return array(
			'method'    => substr( $method, 0, 16 ),
			'authority' => $host,
			'scheme'    => is_ssl() ? 'https' : 'http',
			'path'      => false === $qpos ? $uri : substr( $uri, 0, $qpos ),
			'query'     => false === $qpos ? '' : substr( $uri, $qpos + 1 ),
			'headers'   => $headers,
		);
	}

	/**
	 * Sign a request the way a Trusted Agent Protocol agent does (used by the self-test).
	 *
	 * @param array  $req        Request description.
	 * @param string $secret_key Ed25519 secret key (64 bytes).
	 * @param string $keyid      Key id registered in the key set.
	 * @param string $tag        agent-browser-auth or agent-payer-auth.
	 * @param string $nonce      Nonce (random if empty).
	 * @param bool   $rfc        Sign the RFC 9421 canonical form instead of Visa's reference form.
	 */
	public static function sign_tap( array $req, $secret_key, $keyid, $tag, $nonce = '', $rfc = false ) {
		$now   = time();
		$nonce = '' !== $nonce ? $nonce : self::b64url_encode( random_bytes( 16 ) );
		if ( $rfc ) {
			// RFC 9421 form: lowercase keyid, canonical separators, path without the query.
			$input = '("@authority" "@path");created=' . $now . ';expires=' . ( $now + 300 ) . ';keyid="' . $keyid . '";alg="ed25519";nonce="' . $nonce . '";tag="' . $tag . '"';
			$path  = $req['path'];
		} else {
			// Visa reference agent form.
			$input = '("@authority" "@path"); created=' . $now . '; expires=' . ( $now + 300 ) . '; keyId="' . $keyid . '"; alg="ed25519"; nonce="' . $nonce . '"; tag="' . $tag . '"';
			$path  = $req['path'] . ( '' !== $req['query'] ? '?' . $req['query'] : '' );
		}
		$base  = '"@authority": ' . strtolower( $req['authority'] ) . "\n" . '"@path": ' . $path . "\n" . '"@signature-params": ' . $input;
		return array(
			'signature-input' => 'sig2=' . $input,
			'signature'       => 'sig2=:' . base64_encode( sodium_crypto_sign_detached( $base, $secret_key ) ) . ':', // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		);
	}

	/**
	 * Sign a request (used by the self-test and tests). Returns headers to add.
	 *
	 * @param array  $req        Request description.
	 * @param string $secret_key Ed25519 secret key (64 bytes).
	 * @param string $agent      Signature-Agent URL.
	 */
	public static function sign( array $req, $secret_key, $agent ) {
		$pub   = sodium_crypto_sign_publickey_from_secretkey( $secret_key );
		$keyid = self::jwk_thumbprint( array( 'kty' => 'OKP', 'crv' => 'Ed25519', 'x' => self::b64url_encode( $pub ) ) );
		$now   = time();
		$input = '("@authority" "signature-agent");created=' . $now . ';keyid="' . $keyid . '";alg="ed25519";expires=' . ( $now + 300 ) . ';nonce="' . self::b64url_encode( random_bytes( 16 ) ) . '";tag="web-bot-auth"';
		$req['headers']['signature-agent'] = '"' . $agent . '"';
		$parsed = self::parse_signature_input( $input );
		$base   = self::signature_base( $parsed, $req );
		$sig    = sodium_crypto_sign_detached( $base, $secret_key );
		return array(
			'signature-agent' => '"' . $agent . '"',
			'signature-input' => 'sig1=' . $input,
			'signature'       => 'sig1=:' . base64_encode( $sig ) . ':', // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		);
	}
}
