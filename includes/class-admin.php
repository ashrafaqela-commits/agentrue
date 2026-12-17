<?php
defined( 'ABSPATH' ) || exit;

class Agentrue_Admin {

	const SLUG = 'agentrue';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_agentrue_scan', array( __CLASS__, 'handle_scan' ) );
		add_action( 'admin_post_agentrue_settings', array( __CLASS__, 'handle_settings' ) );
		add_action( 'admin_post_agentrue_selftest', array( __CLASS__, 'handle_selftest' ) );
		add_action( 'admin_post_agentrue_clear_log', array( __CLASS__, 'handle_clear_log' ) );
		// Orders list column (HPOS + legacy) and order screen box.
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'order_column' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'order_column_value' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'order_column' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'order_column_value_legacy' ), 10, 2 );
		add_action( 'add_meta_boxes', array( __CLASS__, 'order_meta_box' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( AGENTRUE_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Readiness score', 'agentrue' ) . '</a>' );
		return $links;
	}

	public static function url( $tab = 'traffic', $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::SLUG, 'tab' => $tab ), $args ), admin_url( 'admin.php' ) );
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', 'Agentrue', 'Agentrue', 'manage_woocommerce', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function assets( $hook ) {
		$screen   = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_order = $screen && ( 'woocommerce_page_wc-orders' === $screen->id || 'shop_order' === $screen->id || 'edit-shop_order' === $screen->id );
		if ( false === strpos( (string) $hook, self::SLUG ) && ! $is_order ) {
			return;
		}
		wp_enqueue_style( 'agentrue-admin', AGENTRUE_URL . 'assets/admin.css', array(), AGENTRUE_VERSION );
	}

	public static function handle_scan() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Forbidden', 403 );
		}
		check_admin_referer( 'agentrue_scan' );
		Agentrue_Scanner::run();
		wp_safe_redirect( self::url( 'readiness', array( 'scanned' => 1 ) ) );
		exit;
	}

	public static function handle_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Forbidden', 403 );
		}
		check_admin_referer( 'agentrue_settings' );
		$values = isset( $_POST['agentrue'] ) ? (array) wp_unslash( $_POST['agentrue'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- sanitized in save().
		$clean = array();
		foreach ( $values as $k => $v ) {
			$clean[ sanitize_key( $k ) ] = 'operators' === $k ? sanitize_textarea_field( (string) $v ) : sanitize_text_field( (string) $v );
		}
		Agentrue_Settings::save( $clean );
		Agentrue_Feed::add_rewrites();
		flush_rewrite_rules();
		Agentrue_Scanner::run();
		wp_safe_redirect( self::url( 'settings', array( 'saved' => 1 ) ) );
		exit;
	}


	public static function handle_selftest() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Forbidden', 403 );
		}
		check_admin_referer( 'agentrue_selftest' );
		$r = Agentrue_Gate::self_test();
		set_transient( 'agentrue_selftest_' . get_current_user_id(), $r, 60 );
		wp_safe_redirect( self::url( 'traffic' ) );
		exit;
	}

	public static function handle_clear_log() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'Forbidden', 403 );
		}
		check_admin_referer( 'agentrue_clear_log' );
		delete_option( Agentrue_Gate::LOG_OPTION );
		Agentrue_Stats::clear();
		wp_safe_redirect( self::url( 'traffic' ) );
		exit;
	}

	protected static function badge( $status ) {
		$labels = Agentrue_Gate::status_labels();
		$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
		return '<span class="ag-status ag-' . esc_attr( $status ) . '">' . esc_html( $label ) . '</span>';
	}

	protected static function post_button( $action, $label, $class = 'secondary' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="as-inline">';
		wp_nonce_field( $action );
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		submit_button( $label, $class, 'submit', false );
		echo '</form> ';
	}

	protected static function render_traffic() {
		$test = get_transient( 'agentrue_selftest_' . get_current_user_id() );
		if ( $test ) {
			delete_transient( 'agentrue_selftest_' . get_current_user_id() );
			printf( '<div class="notice notice-%s"><p>%s</p></div>', $test['ok'] ? 'success' : 'error', esc_html( $test['message'] ) );
		}
		$mode = Agentrue_Settings::get( 'mode' );
		$sum  = Agentrue_Gate::summary( 7 );
		$st   = $sum['by_status'];
		$get  = function ( $k ) use ( $st ) {
			return isset( $st[ $k ] ) ? (int) $st[ $k ] : 0;
		};

		echo '<div class="as-grid">';
		echo '<div class="as-card as-wide ag-mode"><div><strong>' . esc_html__( 'Mode:', 'agentrue' ) . '</strong> ';
		echo 'enforce' === $mode
			? '<span class="ag-status ag-invalid">' . esc_html__( 'Enforce – forged agents are blocked', 'agentrue' ) . '</span>'
			: '<span class="ag-status ag-unverifiable">' . esc_html__( 'Monitor – nothing is blocked, everything is logged', 'agentrue' ) . '</span>';
		echo '</div><div>';
		self::post_button( 'agentrue_selftest', __( 'Run verification self-test', 'agentrue' ) );
		echo '<a class="button" href="' . esc_url( self::url( 'settings' ) ) . '">' . esc_html__( 'Change mode', 'agentrue' ) . '</a>';
		echo '</div></div>';

		$cards = array(
			array( __( 'Verified agents', 'agentrue' ), $get( 'verified' ), 'verified' ),
			array( __( 'Forged or replayed', 'agentrue' ), $get( 'invalid' ) + $get( 'replayed' ), 'invalid' ),
			array( __( 'Unsigned impostors', 'agentrue' ), $get( 'impostor_ua' ), 'impostor_ua' ),
			array( __( 'Blocked requests', 'agentrue' ), (int) $sum['blocked'], 'human' ),
		);
		foreach ( $cards as $c ) {
			echo '<div class="as-card as-stat"><small>' . esc_html( $c[0] ) . ' · ' . esc_html__( '7 days', 'agentrue' ) . '</small><strong>' . esc_html( $c[1] ) . '</strong></div>';
		}

		self::render_funnel();
		self::render_impostors();

		echo '<div class="as-card as-wide"><h3>' . esc_html__( 'Recent agent requests', 'agentrue' ) . '</h3>';
		$log = array_slice( Agentrue_Gate::log_entries(), 0, 50 );
		if ( empty( $log ) ) {
			echo '<p class="as-muted">' . esc_html__( 'No AI agent traffic yet. When ChatGPT agent or another signed agent visits your store, each request is checked against the operator\'s published key and listed here.', 'agentrue' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'agentrue' ) . '</th><th>' . esc_html__( 'Status', 'agentrue' ) . '</th><th>' . esc_html__( 'Agent', 'agentrue' ) . '</th><th>' . esc_html__( 'Request', 'agentrue' ) . '</th><th>' . esc_html__( 'Detail', 'agentrue' ) . '</th></tr></thead><tbody>';
			foreach ( $log as $e ) {
				printf(
					'<tr><td>%s</td><td>%s%s</td><td>%s</td><td><code>%s %s</code></td><td>%s</td></tr>',
					esc_html( sprintf( /* translators: %s time */ __( '%s ago', 'agentrue' ), human_time_diff( $e['t'] ) ) ),
					self::badge( $e['status'] ), // phpcs:ignore WordPress.Security.EscapeOutput
					! empty( $e['blocked'] ) ? ' <span class="ag-status ag-invalid">' . esc_html__( 'blocked', 'agentrue' ) . '</span>' : '',
					esc_html( $e['label'] ),
					esc_html( strtoupper( $e['method'] ) ),
					esc_html( $e['path'] ),
					esc_html( $e['reason'] )
				);
			}
			echo '</tbody></table>';
			self::post_button( 'agentrue_clear_log', __( 'Clear log and funnel', 'agentrue' ) );
		}
		echo '</div>';

		echo '<div class="as-card as-wide"><h3>' . esc_html__( 'How verification works', 'agentrue' ) . '</h3><ol class="as-how">';
		echo '<li>' . esc_html__( 'AI agents such as ChatGPT agent and Google agent sign their requests with a private key (Web Bot Auth, RFC 9421). Agents registered with Visa sign with the Trusted Agent Protocol.', 'agentrue' ) . '</li>';
		echo '<li>' . esc_html__( 'Agentrue fetches the public key from the operator\'s directory (or Visa\'s key set) and checks the signature on your own server. No third-party service sees your traffic.', 'agentrue' ) . '</li>';
		echo '<li>' . esc_html__( 'Each signed request that changes something, like adding to cart or paying, can be used only once. A captured request sent again is caught as a replay.', 'agentrue' ) . '</li>';
		echo '<li>' . esc_html__( 'Orders are labelled Verified agent, Forged signature, Replayed request or Unsigned impostor, so you can fulfil real agent orders with confidence.', 'agentrue' ) . '</li>';
		echo '<li>' . esc_html__( 'Verified agents skip Simple Cloudflare Turnstile, Turnstile CAPTCHA for WooCommerce, reCAPTCHA for WooCommerce and hCaptcha for WP automatically. Impostors still get the challenge. Developers can call agentrue_is_verified_agent() to do the same for other challenges.', 'agentrue' ) . '</li>';
		echo '</ol></div>';
		echo '</div>';
	}

	/** Who tried to pass as an AI agent and failed, in the last 30 days. */
	protected static function render_impostors() {
		$rows = Agentrue_Gate::impostors( 30 );
		echo '<div class="as-card as-wide"><h3>' . esc_html__( 'Who tried to pass as an agent · 30 days', 'agentrue' ) . '</h3>';
		if ( empty( $rows ) ) {
			echo '<p class="as-muted">' . esc_html__( 'Nobody so far. When a scraper calls itself ChatGPT without a valid signature, or a signed request is forged or replayed, it is listed here.', 'agentrue' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Claimed to be', 'agentrue' ) . '</th><th>' . esc_html__( 'What went wrong', 'agentrue' ) . '</th><th>' . esc_html__( 'Requests', 'agentrue' ) . '</th><th>' . esc_html__( 'Blocked', 'agentrue' ) . '</th><th>' . esc_html__( 'Last seen', 'agentrue' ) . '</th><th>' . esc_html__( 'Most common reason', 'agentrue' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 20 ) as $r ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td></tr>',
				esc_html( $r['label'] ),
				self::badge( $r['status'] ), // phpcs:ignore WordPress.Security.EscapeOutput
				(int) $r['count'],
				(int) $r['blocked'],
				esc_html( sprintf( /* translators: %s time */ __( '%s ago', 'agentrue' ), human_time_diff( $r['last'] ) ) ),
				esc_html( (string) key( $r['reasons'] ) )
			);
		}
		echo '</tbody></table>';
		if ( 'enforce' !== Agentrue_Settings::get( 'mode' ) ) {
			echo '<p class="as-muted">' . esc_html__( 'You are in Monitor mode, so these were logged but not blocked. Switch to Enforce in Settings to block forged and replayed requests.', 'agentrue' ) . '</p>';
		}
		echo '</div>';
	}

	/** Agent funnel table: how far each agent got in the last 30 days. */
	protected static function render_funnel() {
		$rows = Agentrue_Stats::report( 30 );
		echo '<div class="as-card as-wide"><h3>' . esc_html__( 'Agent funnel · 30 days', 'agentrue' ) . '</h3>';
		if ( empty( $rows ) ) {
			echo '<p class="as-muted">' . esc_html__( 'Nothing yet. When AI agents and crawlers visit, you will see here how many reached the cart, tried to check out and placed an order, and what stopped the rest.', 'agentrue' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped ag-funnel"><thead><tr><th>' . esc_html__( 'Agent', 'agentrue' ) . '</th><th>' . esc_html__( 'Visits', 'agentrue' ) . '</th><th>' . esc_html__( 'Cart adds', 'agentrue' ) . '</th><th>' . esc_html__( 'Checkout attempts', 'agentrue' ) . '</th><th>' . esc_html__( 'Orders', 'agentrue' ) . '</th><th>' . esc_html__( 'Revenue', 'agentrue' ) . '</th><th>' . esc_html__( 'What stopped them', 'agentrue' ) . '</th></tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 20 ) as $r ) {
			$top = '';
			if ( ! empty( $r['fails'] ) ) {
				$reason = (string) key( $r['fails'] );
				/* translators: 1 reason 2 count */
				$top = sprintf( __( '%1$s (%2$d×)', 'agentrue' ), $reason, (int) current( $r['fails'] ) );
			}
			printf(
				'<tr><td>%s<br><small>%s</small></td><td>%d</td><td>%d</td><td>%d</td><td>%d</td><td>%s</td><td>%s</td></tr>',
				self::badge( $r['status'] ), // phpcs:ignore WordPress.Security.EscapeOutput
				esc_html( $r['label'] ),
				(int) $r['visits'],
				(int) $r['carts'],
				(int) $r['checkouts'],
				(int) $r['orders'],
				wp_kses_post( wc_price( $r['revenue'] ) ),
				esc_html( $top )
			);
		}
		echo '</tbody></table></div>';
	}

	public static function order_column( $columns ) {
		$new = array();
		foreach ( $columns as $k => $v ) {
			$new[ $k ] = $v;
			if ( 'order_status' === $k ) {
				$new['agentrue'] = __( 'Agent', 'agentrue' );
			}
		}
		if ( ! isset( $new['agentrue'] ) ) {
			$new['agentrue'] = __( 'Agent', 'agentrue' );
		}
		return $new;
	}

	public static function order_column_value( $column, $order ) {
		if ( 'agentrue' !== $column || ! $order instanceof WC_Order ) {
			return;
		}
		$status = $order->get_meta( '_agentrue_status' );
		if ( $status && 'human' !== $status ) {
			echo self::badge( $status ); // phpcs:ignore WordPress.Security.EscapeOutput
			$label = $order->get_meta( '_agentrue_label' );
			if ( $label ) {
				echo '<br><small>' . esc_html( $label ) . '</small>';
			}
		} else {
			echo '<span class="as-muted">–</span>';
		}
	}

	public static function order_column_value_legacy( $column, $post_id ) {
		self::order_column_value( $column, wc_get_order( $post_id ) );
	}

	public static function order_meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'agentrue-agent', __( 'AI agent check', 'agentrue' ), array( __CLASS__, 'render_order_box' ), $screen, 'side', 'high' );
	}

	public static function render_order_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		$status = $order->get_meta( '_agentrue_status' );
		if ( ! $status ) {
			echo '<p class="as-muted">' . esc_html__( 'Placed before Agentrue was active.', 'agentrue' ) . '</p>';
			return;
		}
		echo '<p>' . self::badge( $status ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput
		if ( 'human' !== $status ) {
			echo '<p><strong>' . esc_html( $order->get_meta( '_agentrue_label' ) ) . '</strong><br>' . esc_html( $order->get_meta( '_agentrue_reason' ) ) . '</p>';
			$rows = array(
				__( 'Agent host', 'agentrue' )  => $order->get_meta( '_agentrue_agent_host' ),
				__( 'Key id', 'agentrue' )      => $order->get_meta( '_agentrue_keyid' ),
				__( 'Verified at', 'agentrue' ) => $order->get_meta( '_agentrue_verified_at' ),
			);
			echo '<p class="as-muted">';
			foreach ( $rows as $k => $v ) {
				if ( '' !== (string) $v ) {
					echo esc_html( $k ) . ': <code>' . esc_html( $v ) . '</code><br>';
				}
			}
			echo '</p>';
		} elseif ( 'ai_referral' === $order->get_meta( '_agentrue_source' ) ) {
			/* translators: %s assistant name */
			echo '<p>' . esc_html( sprintf( __( 'A person who came from %s placed this order. It was not placed by an agent.', 'agentrue' ), $order->get_meta( '_agentrue_assistant' ) ) ) . '</p>';
		}
	}

	/* ------------------------------------------------------------------ */

	public static function render() {
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( $_GET['tab'] ) : 'traffic'; // phpcs:ignore WordPress.Security.NonceVerification
		$tabs = array(
			'traffic'  => __( 'Agent traffic', 'agentrue' ),
			'readiness' => __( 'Readiness', 'agentrue' ),
			'fixes'    => __( 'Fix list', 'agentrue' ),
			'sales'    => __( 'AI sales', 'agentrue' ),
			'settings' => __( 'Settings', 'agentrue' ),
		);
		echo '<div class="wrap agentrue">';
		echo '<h1 class="as-title">Agentrue <span>' . esc_html__( 'Verified AI agents for WooCommerce', 'agentrue' ) . '</span></h1>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $label ) {
			printf( '<a class="nav-tab %s" href="%s">%s</a>', $key === $tab ? 'nav-tab-active' : '', esc_url( self::url( $key ) ), esc_html( $label ) );
		}
		echo '</nav>';

		switch ( $tab ) {
			case 'fixes':
				self::render_fixes();
				break;
			case 'sales':
				self::render_sales();
				break;
			case 'settings':
				self::render_settings();
				break;
			case 'readiness':
				self::render_overview();
				break;
			default:
				self::render_traffic();
		}
		echo '</div>';
	}

	protected static function scan_button( $label = null ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="as-inline">';
		wp_nonce_field( 'agentrue_scan' );
		echo '<input type="hidden" name="action" value="agentrue_scan">';
		submit_button( $label ? $label : __( 'Run scan now', 'agentrue' ), 'primary', 'submit', false );
		echo '</form>';
	}

	protected static function render_overview() {
		$scan = Agentrue_Scanner::last();
		if ( ! $scan ) {
			echo '<div class="as-empty"><h2>' . esc_html__( 'Is your store ready for AI shoppers?', 'agentrue' ) . '</h2>';
			echo '<p>' . esc_html__( 'ChatGPT, Gemini and Perplexity now research and buy products for people. Run a scan to see how visible and buyable your store is to these agents.', 'agentrue' ) . '</p>';
			self::scan_button( __( 'Scan my store', 'agentrue' ) );
			echo '</div>';
			return;
		}

		$score = (int) $scan['score'];
		$color = $score >= 85 ? '#1a7f37' : ( $score >= 70 ? '#4a7c00' : ( $score >= 50 ? '#b26a00' : '#b42318' ) );
		echo '<div class="as-grid">';

		echo '<div class="as-card as-score">';
		printf(
			'<div class="as-ring" style="--p:%1$d;--c:%2$s"><div><strong>%1$d</strong><small>/100</small></div></div>',
			$score, // phpcs:ignore WordPress.Security.EscapeOutput
			esc_attr( $color )
		);
		echo '<div><h2>' . esc_html( sprintf( /* translators: %s grade */ __( 'Grade %s', 'agentrue' ), $scan['grade'] ) ) . '</h2>';
		echo '<p>' . esc_html( sprintf( /* translators: 1 catalog score 2 store score */ __( 'Catalog data %1$d · Store setup %2$d', 'agentrue' ), $scan['catalog']['score'], $scan['store']['score'] ) ) . '</p>';
		echo '<p class="as-muted">' . esc_html( sprintf( /* translators: 1 products 2 time */ __( '%1$d products scanned · %2$s ago', 'agentrue' ), $scan['catalog']['product_count'], human_time_diff( $scan['scanned_at'] ) ) ) . '</p>';
		self::scan_button( __( 'Rescan', 'agentrue' ) );
		echo '</div></div>';

		echo '<div class="as-card"><h3>' . esc_html__( 'Store setup', 'agentrue' ) . '</h3><ul class="as-checks">';
		foreach ( Agentrue_Scanner::store_checks() as $key => $def ) {
			if ( ! isset( $scan['store']['results'][ $key ] ) ) {
				continue; // Check added after this scan ran; it appears after the next scan.
			}
			$ok = ! empty( $scan['store']['results'][ $key ] );
			printf( '<li class="%s">%s</li>', $ok ? 'ok' : 'bad', esc_html( $def[0] ) );
		}
		if ( ! empty( $scan['store']['search_info']['examples'] ) ) {
			echo '<p class="as-muted">' . esc_html__( 'Search test, the way an agent types it:', 'agentrue' ) . '<br>';
			foreach ( $scan['store']['search_info']['examples'] as $q => $found ) {
				echo ( $found ? '&#10003; ' : '&#10007; ' ) . '<code>' . esc_html( $q ) . '</code><br>';
			}
			echo '</p>';
		}
		echo '</ul>';
		if ( ! empty( $scan['store']['blocked_bots'] ) ) {
			echo '<p class="as-warn">' . esc_html__( 'Blocked bots:', 'agentrue' ) . ' ' . esc_html( implode( ', ', $scan['store']['blocked_bots'] ) ) . '</p>';
		}
		echo '</div>';

		echo '<div class="as-card"><h3>' . esc_html__( 'Catalog coverage', 'agentrue' ) . '</h3><table class="as-bars">';
		$total = max( 1, (int) $scan['catalog']['product_count'] );
		foreach ( Agentrue_Scanner::product_checks() as $key => $def ) {
			$pct = (int) round( 100 * $scan['catalog']['passed'][ $key ] / $total );
			printf(
				'<tr><td>%s</td><td><div class="as-bar"><span style="width:%d%%"></span></div></td><td>%d%%</td></tr>',
				esc_html( $def[0] ),
				$pct, // phpcs:ignore WordPress.Security.EscapeOutput
				$pct // phpcs:ignore WordPress.Security.EscapeOutput
			);
		}
		echo '</table></div>';

		echo '<div class="as-card as-wide"><h3>' . esc_html__( 'Top fixes', 'agentrue' ) . '</h3>';
		self::fix_list( array_slice( $scan['fixes'], 0, 5 ), false );
		echo '<p><a href="' . esc_url( self::url( 'fixes' ) ) . '">' . esc_html__( 'See all fixes →', 'agentrue' ) . '</a></p></div>';

		echo '<div class="as-card as-wide"><h3>' . esc_html__( 'What AI agents see', 'agentrue' ) . '</h3><ul class="as-links">';
		$links = array(
			__( 'Product catalog (JSON)', 'agentrue' ) => rest_url( 'agentrue/v1/products' ),
			__( 'Store info (JSON)', 'agentrue' )      => rest_url( 'agentrue/v1/store' ),
			__( 'Product feed (XML)', 'agentrue' )     => home_url( '/agentrue-feed.xml' ),
			'llms.txt'                                   => home_url( '/llms.txt' ),
			'robots.txt'                                 => home_url( '/robots.txt' ),
		);
		foreach ( $links as $label => $url ) {
			printf( '<li><strong>%s</strong> <a href="%s" target="_blank" rel="noopener">%s</a></li>', esc_html( $label ), esc_url( $url ), esc_html( $url ) );
		}
		echo '</ul></div>';

		echo '</div>';
	}

	protected static function fix_list( $fixes, $show_products = true ) {
		if ( empty( $fixes ) ) {
			echo '<p class="as-good">' . esc_html__( 'Nothing to fix. Your store is agent-ready.', 'agentrue' ) . '</p>';
			return;
		}
		echo '<ol class="as-fixes">';
		foreach ( $fixes as $fix ) {
			echo '<li class="impact-' . esc_attr( $fix['impact'] ) . '">';
			echo '<span class="as-badge">' . esc_html( ucfirst( $fix['impact'] ) ) . '</span> ';
			echo '<strong>' . esc_html( $fix['title'] ) . '</strong>';
			echo '<p>' . esc_html( $fix['help'] ) . '</p>';
			if ( $show_products && ! empty( $fix['products'] ) ) {
				echo '<p class="as-products">';
				foreach ( $fix['products'] as $pid ) {
					printf( '<a href="%s">%s</a> ', esc_url( get_edit_post_link( $pid ) ), esc_html( get_the_title( $pid ) ) );
				}
				echo '</p>';
			}
			echo '</li>';
		}
		echo '</ol>';
	}

	protected static function render_fixes() {
		$scan = Agentrue_Scanner::last();
		if ( ! $scan ) {
			self::scan_button( __( 'Scan my store', 'agentrue' ) );
			return;
		}
		echo '<div class="as-card as-wide">';
		self::fix_list( $scan['fixes'], true );
		echo '</div>';
	}

	protected static function render_sales() {
		$r   = Agentrue_Analytics::report( 90 );
		$cur = $r['currency'];
		$pct = $r['revenue_total'] > 0 ? round( 100 * $r['revenue_ai'] / $r['revenue_total'], 1 ) : 0;
		echo '<div class="as-grid">';
		echo '<div class="as-card as-stat"><small>' . esc_html__( 'AI-driven revenue (90 days)', 'agentrue' ) . '</small><strong>' . wp_kses_post( wc_price( $r['revenue_ai'], array( 'currency' => $cur ) ) ) . '</strong></div>';
		echo '<div class="as-card as-stat"><small>' . esc_html__( 'AI-driven orders', 'agentrue' ) . '</small><strong>' . esc_html( $r['orders_ai'] ) . '</strong></div>';
		echo '<div class="as-card as-stat"><small>' . esc_html__( 'Share of revenue', 'agentrue' ) . '</small><strong>' . esc_html( $pct ) . '%</strong></div>';
		echo '<div class="as-card as-wide"><p>';
		printf(
			/* translators: 1 orders placed by agents 2 their revenue 3 referral orders 4 their revenue */
			esc_html__( 'Placed by a verified agent (software bought for someone): %1$d orders, %2$s. Referred by an AI answer (a person clicked through and bought): %3$d orders, %4$s.', 'agentrue' ),
			(int) $r['orders_agent'],
			wp_kses_post( wc_price( $r['revenue_agent'], array( 'currency' => $cur ) ) ),
			(int) ( $r['orders_ai'] - $r['orders_agent'] ),
			wp_kses_post( wc_price( $r['revenue_ai'] - $r['revenue_agent'], array( 'currency' => $cur ) ) )
		);
		echo '</p><p class="as-muted">' . esc_html__( 'The two are kept apart because they mean different things for fraud review, refunds and disputes.', 'agentrue' ) . '</p></div>';

		echo '<div class="as-card as-wide"><h3>' . esc_html__( 'By assistant', 'agentrue' ) . '</h3>';
		if ( empty( $r['by_assistant'] ) ) {
			echo '<p class="as-muted">' . esc_html__( 'No AI-driven orders yet. Agentrue reads WooCommerce order attribution, so past orders from ChatGPT, Perplexity, Gemini and others appear here automatically.', 'agentrue' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Assistant', 'agentrue' ) . '</th><th>' . esc_html__( 'Orders', 'agentrue' ) . '</th><th>' . esc_html__( 'Revenue', 'agentrue' ) . '</th></tr></thead><tbody>';
			foreach ( $r['by_assistant'] as $name => $row ) {
				printf( '<tr><td>%s</td><td>%d</td><td>%s</td></tr>', esc_html( $name ), (int) $row['orders'], wp_kses_post( wc_price( $row['revenue'], array( 'currency' => $cur ) ) ) );
			}
			echo '</tbody></table>';
			echo '<h3>' . esc_html__( 'Recent AI orders', 'agentrue' ) . '</h3><table class="widefat striped"><tbody>';
			foreach ( $r['recent'] as $o ) {
				$order = wc_get_order( $o['id'] );
				printf(
					'<tr><td><a href="%s">#%d</a></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
					esc_url( $order ? $order->get_edit_order_url() : '#' ),
					(int) $o['id'],
					esc_html( $o['date'] ),
					esc_html( $o['assistant'] ),
					'agent' === $o['kind'] ? esc_html__( 'Placed by agent', 'agentrue' ) : esc_html__( 'AI referral', 'agentrue' ),
					wp_kses_post( wc_price( $o['total'], array( 'currency' => $cur ) ) )
				);
			}
			echo '</tbody></table>';
		}
		echo '</div></div>';
	}

	protected static function render_settings() {
		if ( isset( $_GET['saved'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'agentrue' ) . '</p></div>';
		}
		$s = Agentrue_Settings::all();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="as-card as-wide">';
		wp_nonce_field( 'agentrue_settings' );
		echo '<input type="hidden" name="action" value="agentrue_settings">';
		echo '<h3>' . esc_html__( 'Agent verification', 'agentrue' ) . '</h3><table class="form-table">';
		printf(
			'<tr><th scope="row">%s</th><td><label><input type="radio" name="agentrue[mode]" value="monitor" %s> %s</label><br><label><input type="radio" name="agentrue[mode]" value="enforce" %s> %s</label></td></tr>',
			esc_html__( 'Mode', 'agentrue' ),
			checked( 'monitor', $s['mode'], false ),
			esc_html__( 'Monitor – log and label orders, never block (recommended to start)', 'agentrue' ),
			checked( 'enforce', $s['mode'], false ),
			esc_html__( 'Enforce – block requests with forged, expired or replayed agent signatures', 'agentrue' )
		);
		self::checkbox_row( 'block_impostor_checkout', __( 'Impostors at checkout', 'agentrue' ), __( 'In Enforce mode, also block unsigned requests that claim to be an AI agent (for example a fake "ChatGPT-User") when they try to check out.', 'agentrue' ), $s );
		$ops = array();
		foreach ( Agentrue_Gate::operators() as $origin => $name ) {
			$ops[] = esc_html( $name . ' (' . $origin . ')' );
		}
		printf(
			'<tr><th scope="row">%s</th><td><p>%s</p><textarea name="agentrue[operators]" rows="3" class="large-text code" placeholder="https://agent.example.com | Example Agent">%s</textarea><p class="description">%s</p></td></tr>',
			esc_html__( 'Trusted agent operators', 'agentrue' ),
			wp_kses_post( implode( '<br>', $ops ) ),
			esc_textarea( $s['operators'] ),
			esc_html__( 'Add more operators, one per line: https://origin | Display name. Agentrue fetches each operator\'s public keys from its /.well-known/http-message-signatures-directory.', 'agentrue' )
		);
		self::checkbox_row( 'verify_any', __( 'Verify any operator', 'agentrue' ), __( 'Also verify signed agents from operators not listed above (fetches their key directory on first visit).', 'agentrue' ), $s );
		self::checkbox_row( 'accept_visa_tap', __( 'Visa Trusted Agent Protocol', 'agentrue' ), __( 'Verify agents registered with Visa (signatures tagged agent-browser-auth or agent-payer-auth) against Visa\'s published key set.', 'agentrue' ), $s );
		self::checkbox_row( 'skip_captcha_verified', __( 'Let verified agents past CAPTCHA', 'agentrue' ), __( 'Verified agents skip Simple Cloudflare Turnstile and Turnstile CAPTCHA for WooCommerce. Unsigned and forged requests still get the CAPTCHA.', 'agentrue' ), $s );
		echo '</table><h3>' . esc_html__( 'Agent-ready data', 'agentrue' ) . '</h3><table class="form-table">';
		self::checkbox_row( 'feed_enabled', __( 'Agent product feed', 'agentrue' ), __( 'Publish a JSON catalog and a Google Merchant–compatible XML feed for AI agents.', 'agentrue' ), $s );
		self::checkbox_row( 'llms_txt_enabled', 'llms.txt', __( 'Publish /llms.txt describing your store and where agents find your data.', 'agentrue' ), $s );
		self::checkbox_row( 'allow_ai_bots', __( 'Allow AI shopping bots', 'agentrue' ), __( 'Add explicit Allow rules for AI crawlers and agents to your virtual robots.txt.', 'agentrue' ), $s );
		echo '</table>';
		submit_button( __( 'Save settings', 'agentrue' ) );
		echo '</form>';
	}

	protected static function checkbox_row( $key, $label, $desc, $s ) {
		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="agentrue[%2$s]" value="yes" %3$s> %4$s</label></td></tr>',
			esc_html( $label ),
			esc_attr( $key ),
			checked( 'yes', $s[ $key ], false ),
			esc_html( $desc )
		);
	}
}
