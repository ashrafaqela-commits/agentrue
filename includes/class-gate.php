<?php
defined( 'ABSPATH' ) || exit;

/**
 * Applies agent verification to the store: classifies each request, logs agent traffic,
 * tags orders, and (in Enforce mode) blocks impostors.
 *
 * Statuses:
 *  verified          – valid Web Bot Auth signature from an allow-listed operator, or a valid
 *                      Visa Trusted Agent Protocol signature.
 *  invalid           – signature present but wrong, expired or forged (impostor).
 *  replayed          – a valid signature that was already used once (captured and re-sent).
 *  impostor_ua       – user agent claims to be an AI shopping agent, but the request is not signed.
 *  crawler           – an AI crawler (GPTBot, ClaudeBot…) that does not sign; counted, not logged.
 *  unknown_operator  – validly formed signature from an operator not in the allow-list.
 *  unverifiable      – the operator's key directory could not be reached (never blocked).
 *  human             – nothing agent-like about the request.
 */
class Agentrue_Gate {

	const LOG_OPTION = 'agentrue_agent_log';
	const LOG_MAX    = 300;

	/** @var array|null */
	protected static $current = null;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'evaluate_request' ), 1 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'tag_order' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'tag_order' ), 10, 1 );
		add_action( 'send_headers', array( __CLASS__, 'send_status_header' ) );

		// Funnel: cart adds and checkout failures by agents.
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'track_cart' ), 10, 0 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'track_classic_checkout_errors' ), 9999, 2 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'track_store_api_errors' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( __CLASS__, 'rest_status_header' ), 10, 1 );

		// Let verified agents past common CAPTCHA plugins (only verified agents, never impostors).
		if ( Agentrue_Settings::on( 'skip_captcha_verified' ) ) {
			add_filter( 'cfturnstile_whitelisted', array( __CLASS__, 'captcha_whitelist' ), 20 ); // Simple Cloudflare Turnstile.
			add_filter( 'wkcft_should_validate', array( __CLASS__, 'captcha_should_validate' ), 20, 1 ); // Turnstile CAPTCHA for WooCommerce.
			add_filter( 'rcfwc_whitelisted', array( __CLASS__, 'captcha_whitelist' ), 20 ); // reCAPTCHA for WooCommerce.
			add_filter( 'hcap_whitelist_ip', array( __CLASS__, 'captcha_whitelist_ip' ), 20, 2 ); // hCaptcha for WP.
		}
	}

	/**
	 * CAPTCHA plugins that let verified agents through, keyed by plugin folder.
	 *
	 * @return array folder => name
	 */
	public static function supported_captcha_plugins() {
		return array(
			'simple-cloudflare-turnstile'      => 'Simple Cloudflare Turnstile',
			'turnstile-captcha-for-woocommerce' => 'Turnstile CAPTCHA for WooCommerce',
			'recaptcha-woo'                    => 'reCAPTCHA for WooCommerce',
			'hcaptcha-for-forms-and-more'      => 'hCaptcha for WP',
		);
	}

	/**
	 * hCaptcha for WP: treat verified agents like an allow-listed IP.
	 *
	 * @param bool   $allowlisted Current value.
	 * @param string $ip          Visitor IP.
	 */
	public static function captcha_whitelist_ip( $allowlisted, $ip = '' ) {
		return $allowlisted || self::is_verified_agent();
	}

	/**
	 * Simple Cloudflare Turnstile: treat verified agents as whitelisted.
	 *
	 * @param bool $whitelisted Current value.
	 */
	public static function captcha_whitelist( $whitelisted ) {
		return $whitelisted || self::is_verified_agent();
	}

	/**
	 * Turnstile CAPTCHA for WooCommerce: skip validation for verified agents.
	 *
	 * @param bool $should Current value.
	 */
	public static function captcha_should_validate( $should ) {
		return self::is_verified_agent() ? false : $should;
	}

	/* ------------------------------------------------------------------ */

	/** Allow-listed operator origins => display name. */
	public static function operators() {
		$defaults = array(
			'https://chatgpt.com'    => 'ChatGPT agent',
			'https://agent.bot.goog' => 'Google agent',
		);
		$custom   = array();
		foreach ( preg_split( '/[\r\n]+/', (string) Agentrue_Settings::get_text( 'operators' ) ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$parts  = array_map( 'trim', explode( '|', $line, 2 ) );
			$origin = Agentrue_WebBotAuth::origin( $parts[0] );
			if ( $origin ) {
				$custom[ $origin ] = isset( $parts[1] ) && '' !== $parts[1] ? $parts[1] : wp_parse_url( $origin, PHP_URL_HOST );
			}
		}
		return array_merge( $defaults, $custom );
	}

	/** User-agent tokens of AI agents that act for a shopper (they should sign their requests). */
	public static function ai_user_agents() {
		return array( 'ChatGPT-User', 'ChatGPT Agent', 'Claude-User', 'Perplexity-User', 'Google-Agent', 'GrokAgent', 'Operator' );
	}

	/** User-agent tokens of AI crawlers (indexing, not shopping; most do not sign). */
	public static function ai_crawlers() {
		return array( 'OAI-SearchBot', 'GPTBot', 'ClaudeBot', 'Claude-SearchBot', 'PerplexityBot', 'Google-Extended', 'Applebot-Extended', 'Bytespider', 'CCBot', 'meta-externalagent' );
	}

	public static function ua_claim( $ua ) {
		foreach ( self::ai_user_agents() as $token ) {
			if ( false !== stripos( (string) $ua, $token ) ) {
				return $token;
			}
		}
		return '';
	}

	public static function ua_crawler( $ua ) {
		foreach ( self::ai_crawlers() as $token ) {
			if ( false !== stripos( (string) $ua, $token ) ) {
				return $token;
			}
		}
		return '';
	}

	/**
	 * Classify a request description (testable without globals).
	 *
	 * @param array $req Request (see Agentrue_WebBotAuth::current_request()).
	 */
	public static function classify( array $req ) {
		$ops    = self::operators();
		$result = Agentrue_WebBotAuth::verify( $req, array_keys( $ops ), Agentrue_Settings::on( 'verify_any' ), array( 'tap' => Agentrue_Settings::on( 'accept_visa_tap' ) ) );
		$ua     = isset( $req['headers']['user-agent'] ) ? (string) $req['headers']['user-agent'] : '';
		$claim  = self::ua_claim( $ua );
		$bot    = $claim ? '' : self::ua_crawler( $ua );

		if ( 'unsigned' === $result['status'] ) {
			if ( $claim ) {
				$result['status'] = 'impostor_ua';
				$result['reason'] = sprintf( 'claims to be %s but is not signed', $claim );
			} else {
				$result['status'] = $bot ? 'crawler' : 'human';
			}
		}
		if ( 'visa-tap' === $result['scheme'] ) {
			$result['label'] = 'Visa Trusted Agent';
			if ( 'verified' === $result['status'] && 'pay' === $result['intent'] ) {
				$result['reason'] = 'payment signature (agent-payer-auth)';
			}
		} else {
			$result['label'] = isset( $ops[ $result['operator'] ] ) ? $ops[ $result['operator'] ] : ( $result['operator'] ? wp_parse_url( $result['operator'], PHP_URL_HOST ) : ( $claim ? $claim : $bot ) );
		}
		$result['ua']    = substr( $ua, 0, 200 );
		return $result;
	}

	public static function evaluate_request() {
		if ( null !== self::$current || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$req           = Agentrue_WebBotAuth::current_request();
		self::$current = self::classify( $req );

		if ( 'human' !== self::$current['status'] ) {
			if ( 'crawler' !== self::$current['status'] ) {
				self::log( self::$current, $req );
			}
			Agentrue_Stats::record( self::$current['status'], self::$current['label'], self::is_checkout_request( $req ) && 'POST' === $req['method'] ? 'checkouts' : 'visits' );
		}

		if ( self::should_block( self::$current, $req ) ) {
			status_header( 403 );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=UTF-8' );
			echo 'Forbidden: agent identity could not be verified.'; // phpcs:ignore WordPress.Security.EscapeOutput
			exit;
		}
	}

	/** @return array Current request classification. */
	public static function current() {
		if ( null === self::$current ) {
			self::$current = self::classify( Agentrue_WebBotAuth::current_request() );
		}
		return self::$current;
	}

	public static function is_verified_agent() {
		$c = self::current();
		return 'verified' === $c['status'];
	}

	protected static function is_checkout_request( array $req ) {
		$path = $req['path'];
		if ( false !== strpos( $path, '/wc/store/' ) && false !== strpos( $path, 'checkout' ) ) {
			return true;
		}
		if ( false !== strpos( $req['query'], 'wc-ajax=checkout' ) ) {
			return true;
		}
		$checkout = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;
		if ( $checkout > 0 && 'POST' === $req['method'] ) {
			$slug = get_post_field( 'post_name', $checkout );
			if ( $slug && false !== strpos( $path, '/' . $slug ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Enforce mode rules:
	 *  - invalid (forged / expired signature): blocked everywhere.
	 *  - impostor_ua: blocked on checkout only (they may be harmless crawlers elsewhere), if enabled.
	 *  - unverifiable / unknown_operator: never blocked.
	 */
	public static function should_block( array $c, array $req ) {
		if ( 'enforce' !== Agentrue_Settings::get( 'mode' ) ) {
			return false;
		}
		$block = false;
		if ( 'invalid' === $c['status'] || 'replayed' === $c['status'] ) {
			$block = true;
		} elseif ( 'impostor_ua' === $c['status'] && Agentrue_Settings::on( 'block_impostor_checkout' ) && self::is_checkout_request( $req ) ) {
			$block = true;
		}
		/**
		 * Filter whether to block a request.
		 *
		 * @param bool  $block Block?
		 * @param array $c     Classification.
		 * @param array $req   Request description.
		 */
		return (bool) apply_filters( 'agentrue_should_block', $block, $c, $req );
	}

	/**
	 * Same X-Agentrue header on REST responses (the Store API skips send_headers).
	 *
	 * @param WP_HTTP_Response $response Response.
	 */
	public static function rest_status_header( $response ) {
		if ( $response instanceof WP_HTTP_Response && self::is_verified_agent() ) {
			$response->header( 'X-Agentrue', 'verified' );
		}
		return $response;
	}

	public static function send_status_header() {
		$c = self::current();
		if ( 'verified' === $c['status'] && ! headers_sent() ) {
			header( 'X-Agentrue: verified' );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Orders                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * @param WC_Order $order Order being created.
	 */
	public static function tag_order( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$c = self::current();
		if ( $order->get_meta( '_agentrue_status' ) ) {
			return; // Already tagged (Store API fires the hook more than once).
		}
		$order->update_meta_data( '_agentrue_status', $c['status'] );
		if ( 'human' !== $c['status'] ) {
			$order->update_meta_data( '_agentrue_operator', $c['operator'] );
			$order->update_meta_data( '_agentrue_label', $c['label'] );
			$order->update_meta_data( '_agentrue_reason', $c['reason'] );
			if ( ! empty( $c['scheme'] ) ) {
				$order->update_meta_data( '_agentrue_scheme', $c['scheme'] );
			}
			// Stable, documented keys other plugins (fraud, analytics, disputes) can read.
			$host = $c['operator'] ? (string) wp_parse_url( $c['operator'], PHP_URL_HOST ) : '';
			if ( '' === $host && $c['operator'] && preg_match( '/^[a-z0-9.-]+$/i', $c['operator'] ) ) {
				$host = strtolower( $c['operator'] ); // Operator given as a bare host.
			}
			if ( '' !== $host ) {
				$order->update_meta_data( '_agentrue_agent_host', $host );
			}
			if ( ! empty( $c['keyid'] ) ) {
				$order->update_meta_data( '_agentrue_keyid', substr( (string) $c['keyid'], 0, 200 ) );
			}
			if ( ! empty( $c['intent'] ) ) {
				$order->update_meta_data( '_agentrue_intent', $c['intent'] );
			}
			if ( 'verified' === $c['status'] ) {
				$order->update_meta_data( '_agentrue_verified_at', gmdate( 'c' ) );
				// Placed by software for someone, not a person referred by an AI answer.
				$order->update_meta_data( '_agentrue_source', 'agent_placed' );
				$order->update_meta_data( '_agentrue_assistant', $c['label'] );
			}
			$order->add_order_note( self::order_note( $c ) );
			Agentrue_Stats::record( $c['status'], $c['label'], 'orders' );
			Agentrue_Stats::record( $c['status'], $c['label'], 'revenue', (float) $order->get_total() );

			/**
			 * Fires after an order placed by an AI agent (verified or not) has been labelled.
			 *
			 * @param WC_Order $order Order.
			 * @param array    $c     Classification: status, label, operator, keyid, scheme, intent, reason.
			 */
			do_action( 'agentrue_order_tagged', $order, $c );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Funnel tracking                                                     */
	/* ------------------------------------------------------------------ */

	public static function track_cart() {
		$c = self::current();
		if ( 'human' !== $c['status'] ) {
			Agentrue_Stats::record( $c['status'], $c['label'], 'carts' );
		}
	}

	/**
	 * Classic checkout: remember why an agent's checkout failed.
	 *
	 * @param array    $data   Posted data.
	 * @param WP_Error $errors Validation errors.
	 */
	public static function track_classic_checkout_errors( $data, $errors ) {
		$c = self::current();
		if ( 'human' === $c['status'] ) {
			return;
		}
		$messages = ( $errors instanceof WP_Error ) ? $errors->get_error_messages() : array();
		if ( function_exists( 'wc_get_notices' ) ) {
			foreach ( (array) wc_get_notices( 'error' ) as $notice ) {
				$messages[] = is_array( $notice ) && isset( $notice['notice'] ) ? $notice['notice'] : (string) $notice;
			}
		}
		if ( $messages ) {
			Agentrue_Stats::record( $c['status'], $c['label'], 'fail', 1, reset( $messages ) );
		}
	}

	/**
	 * Store API (block checkout and agents using the API): remember failed checkouts.
	 *
	 * @param WP_HTTP_Response $response Response.
	 * @param WP_REST_Server   $server   Server.
	 * @param WP_REST_Request  $request  Request.
	 * @return WP_HTTP_Response Unchanged response.
	 */
	public static function track_store_api_errors( $response, $server, $request ) {
		if ( ! $response instanceof WP_HTTP_Response || ! $request instanceof WP_REST_Request || $response->get_status() < 400 ) {
			return $response;
		}
		$route = $request->get_route();
		if ( 0 !== strpos( $route, '/wc/store' ) || false === strpos( $route, 'checkout' ) ) {
			return $response;
		}
		$c = self::current();
		if ( 'human' !== $c['status'] ) {
			$body = $response->get_data();
			Agentrue_Stats::record( $c['status'], $c['label'], 'fail', 1, is_array( $body ) && isset( $body['message'] ) ? $body['message'] : '' );
		}
		return $response;
	}

	public static function order_note( array $c ) {
		switch ( $c['status'] ) {
			case 'verified':
				/* translators: %s agent name */
				return sprintf( __( 'Agentrue: placed by a verified AI agent (%s). Signature checked against the operator\'s published key.', 'agentrue' ), $c['label'] );
			case 'replayed':
				return __( 'Agentrue: WARNING – a captured agent request was sent again (replay). Review before fulfilling.', 'agentrue' );
			case 'invalid':
				/* translators: %s reason */
				return sprintf( __( 'Agentrue: WARNING – request carried a forged or invalid agent signature (%s). Review before fulfilling.', 'agentrue' ), $c['reason'] );
			case 'impostor_ua':
				/* translators: %s claimed agent */
				return sprintf( __( 'Agentrue: request claimed to be %s but was not signed. Possible impostor – review before fulfilling.', 'agentrue' ), $c['label'] );
			default:
				/* translators: 1 status 2 reason */
				return sprintf( __( 'Agentrue: agent status %1$s (%2$s).', 'agentrue' ), $c['status'], $c['reason'] );
		}
	}

	public static function status_labels() {
		return array(
			'verified'         => __( 'Verified agent', 'agentrue' ),
			'invalid'          => __( 'Forged signature', 'agentrue' ),
			'replayed'         => __( 'Replayed request', 'agentrue' ),
			'crawler'          => __( 'AI crawler', 'agentrue' ),
			'impostor_ua'      => __( 'Unsigned impostor', 'agentrue' ),
			'unknown_operator' => __( 'Unlisted operator', 'agentrue' ),
			'unverifiable'     => __( 'Could not verify', 'agentrue' ),
			'human'            => __( 'Human', 'agentrue' ),
		);
	}

	/* ------------------------------------------------------------------ */
	/* Log                                                                 */
	/* ------------------------------------------------------------------ */

	public static function log( array $c, array $req ) {
		$log = get_option( self::LOG_OPTION, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		array_unshift(
			$log,
			array(
				't'      => time(),
				'status' => $c['status'],
				'label'  => sanitize_text_field( $c['label'] ),
				'reason' => sanitize_text_field( $c['reason'] ),
				'method' => sanitize_key( $req['method'] ),
				'path'   => sanitize_text_field( substr( $req['path'], 0, 200 ) ),
				'ua'     => sanitize_text_field( $c['ua'] ),
				'blocked'=> self::should_block( $c, $req ),
			)
		);
		update_option( self::LOG_OPTION, array_slice( $log, 0, self::LOG_MAX ), false );
	}

	public static function log_entries() {
		$log = get_option( self::LOG_OPTION, array() );
		return is_array( $log ) ? $log : array();
	}

	public static function summary( $days = 7 ) {
		$since = time() - $days * DAY_IN_SECONDS;
		$out   = array(
			'by_status' => array(),
			'by_label'  => array(),
			'blocked'   => 0,
		);
		foreach ( self::log_entries() as $e ) {
			if ( $e['t'] < $since ) {
				continue;
			}
			$out['by_status'][ $e['status'] ] = ( isset( $out['by_status'][ $e['status'] ] ) ? $out['by_status'][ $e['status'] ] : 0 ) + 1;
			if ( $e['label'] ) {
				$out['by_label'][ $e['label'] ] = ( isset( $out['by_label'][ $e['label'] ] ) ? $out['by_label'][ $e['label'] ] : 0 ) + 1;
			}
			if ( ! empty( $e['blocked'] ) ) {
				$out['blocked']++;
			}
		}
		arsort( $out['by_label'] );
		return $out;
	}

	/**
	 * Requests that tried to pass as an AI agent and failed, grouped by who they claimed to be.
	 *
	 * @param int $days Days back.
	 * @return array[] Rows: label, status, count, last, reasons (reason => count).
	 */
	public static function impostors( $days = 30 ) {
		$since = time() - $days * DAY_IN_SECONDS;
		$rows  = array();
		foreach ( self::log_entries() as $e ) {
			if ( $e['t'] < $since || ! in_array( $e['status'], array( 'invalid', 'replayed', 'impostor_ua', 'unknown_operator' ), true ) ) {
				continue;
			}
			$key = $e['status'] . '|' . $e['label'];
			if ( ! isset( $rows[ $key ] ) ) {
				$rows[ $key ] = array(
					'label'   => $e['label'] ? $e['label'] : __( 'Unknown', 'agentrue' ),
					'status'  => $e['status'],
					'count'   => 0,
					'last'    => 0,
					'blocked' => 0,
					'reasons' => array(),
				);
			}
			$rows[ $key ]['count']++;
			$rows[ $key ]['last'] = max( $rows[ $key ]['last'], (int) $e['t'] );
			if ( ! empty( $e['blocked'] ) ) {
				$rows[ $key ]['blocked']++;
			}
			$r                             = (string) $e['reason'];
			$rows[ $key ]['reasons'][ $r ] = ( isset( $rows[ $key ]['reasons'][ $r ] ) ? $rows[ $key ]['reasons'][ $r ] : 0 ) + 1;
		}
		foreach ( $rows as &$row ) {
			arsort( $row['reasons'] );
		}
		unset( $row );
		usort(
			$rows,
			function ( $a, $b ) {
				return $b['count'] - $a['count'];
			}
		);
		return $rows;
	}

	/* ------------------------------------------------------------------ */
	/* Self-test                                                           */
	/* ------------------------------------------------------------------ */

	/**
	 * Proves verification works on this server: generates a throwaway key, signs a request,
	 * verifies it, then verifies a tampered copy (must fail).
	 */
	public static function self_test() {
		if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
			return array( 'ok' => false, 'message' => __( 'libsodium is missing on this server, so signatures cannot be verified. Ask your host to enable the PHP sodium extension.', 'agentrue' ) );
		}
		$kp     = sodium_crypto_sign_keypair();
		$secret = sodium_crypto_sign_secretkey( $kp );
		$pub    = sodium_crypto_sign_publickey( $kp );
		$origin = 'https://selftest.agentrue.invalid';
		$filter = function ( $keys, $o ) use ( $origin, $pub ) {
			return $o === $origin ? array( array( 'kty' => 'OKP', 'crv' => 'Ed25519', 'x' => Agentrue_WebBotAuth::b64url_encode( $pub ) ) ) : $keys;
		};
		add_filter( 'agentrue_pre_directory_keys', $filter, 10, 2 );
		$req = array(
			'method'    => 'GET',
			'authority' => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'scheme'    => 'https',
			'path'      => '/',
			'query'     => '',
			'headers'   => array(),
		);
		$req['headers'] = Agentrue_WebBotAuth::sign( $req, $secret, $origin );
		$good           = Agentrue_WebBotAuth::verify( $req, array( $origin ) );
		$bad            = $req;
		$bad['authority'] = 'attacker.invalid';
		$bad_res        = Agentrue_WebBotAuth::verify( $bad, array( $origin ) );
		remove_filter( 'agentrue_pre_directory_keys', $filter, 10 );

		// Trusted Agent Protocol: a signed checkout is accepted once; sending it again is a replay.
		$kid        = 'agentrue-selftest-' . wp_generate_password( 8, false );
		$tap_filter = function () use ( $kid, $pub ) {
			return array( array( 'kty' => 'OKP', 'crv' => 'Ed25519', 'kid' => $kid, 'x' => Agentrue_WebBotAuth::b64url_encode( $pub ) ) );
		};
		add_filter( 'agentrue_pre_tap_keys', $tap_filter );
		$tap            = $req;
		$tap['method']  = 'POST';
		$tap['path']    = '/checkout/';
		$tap['query']   = 'step=pay';
		$tap['headers'] = Agentrue_WebBotAuth::sign_tap( $tap, $secret, $kid, 'agent-payer-auth' );
		$tap_first      = Agentrue_WebBotAuth::verify( $tap );
		$tap_again      = Agentrue_WebBotAuth::verify( $tap );
		// The RFC 9421 form (lowercase keyid, canonical separators) must verify too.
		$tap_rfc            = $tap;
		$tap_rfc['headers'] = Agentrue_WebBotAuth::sign_tap( $tap, $secret, $kid, 'agent-payer-auth', '', true );
		$tap_rfc_res        = Agentrue_WebBotAuth::verify( $tap_rfc );
		remove_filter( 'agentrue_pre_tap_keys', $tap_filter );

		$ok = 'verified' === $good['status'] && 'invalid' === $bad_res['status'] && 'verified' === $tap_first['status'] && 'replayed' === $tap_again['status'] && 'verified' === $tap_rfc_res['status'];
		return array(
			'ok'      => $ok,
			'message' => $ok
				? __( 'Self-test passed: signed agent requests were verified in both the Visa reference format and the RFC 9421 format, a tampered request was rejected, and a re-sent payment request was caught as a replay.', 'agentrue' )
				/* translators: 1 good status 2 bad status 3 TAP status 4 replay status 5 RFC format status */
				: sprintf( __( 'Self-test failed (signed: %1$s, tampered: %2$s, Visa agent: %3$s, replay: %4$s, RFC 9421 format: %5$s).', 'agentrue' ), $good['status'], $bad_res['status'], $tap_first['status'], $tap_again['status'], $tap_rfc_res['status'] ),
		);
	}
}

/**
 * Public helper for other plugins/themes: is the current request a verified AI agent?
 * Use it to skip CAPTCHA or bot challenges for verified agents only.
 *
 * @return bool
 */
function agentrue_is_verified_agent() {
	return class_exists( 'Agentrue_Gate' ) && Agentrue_Gate::is_verified_agent();
}
