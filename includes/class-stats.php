<?php
defined( 'ABSPATH' ) || exit;

/**
 * Daily agent funnel counters: visits, cart adds, checkout attempts, orders, revenue
 * and the reasons checkouts failed. Kept for 90 days in one option.
 */
class Agentrue_Stats {

	const OPTION           = 'agentrue_stats';
	const KEEP_DAYS        = 90;
	const MAX_ROWS_PER_DAY = 40;

	/** Counter names. */
	public static function fields() {
		return array( 'visits', 'carts', 'checkouts', 'orders', 'revenue' );
	}

	/**
	 * Add to a counter for an agent.
	 *
	 * @param string $status Classification status.
	 * @param string $label  Agent name.
	 * @param string $field  visits | carts | checkouts | orders | revenue | fail.
	 * @param float  $amount Amount to add (revenue) or 1.
	 * @param string $reason Failure reason (field "fail").
	 */
	public static function record( $status, $label, $field, $amount = 1, $reason = '' ) {
		$data = get_option( self::OPTION, array() );
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		$day = gmdate( 'Y-m-d' );
		$key = sanitize_key( $status ) . '|' . substr( sanitize_text_field( (string) $label ), 0, 60 );
		// Labels can come from request headers, so cap the number of rows per day.
		if ( ! isset( $data[ $day ][ $key ] ) && isset( $data[ $day ] ) && count( $data[ $day ] ) >= self::MAX_ROWS_PER_DAY ) {
			$key = sanitize_key( $status ) . '|' . __( 'Other', 'agentrue' );
		}
		if ( ! isset( $data[ $day ][ $key ] ) ) {
			$data[ $day ][ $key ] = array_fill_keys( self::fields(), 0 );
			$data[ $day ][ $key ]['fails'] = array();
		}
		$row =& $data[ $day ][ $key ];
		if ( 'fail' === $field ) {
			$reason = substr( sanitize_text_field( wp_strip_all_tags( (string) $reason ) ), 0, 140 );
			if ( '' === $reason ) {
				$reason = __( 'Checkout error', 'agentrue' );
			}
			if ( isset( $row['fails'][ $reason ] ) || count( $row['fails'] ) < 20 ) {
				$row['fails'][ $reason ] = ( isset( $row['fails'][ $reason ] ) ? $row['fails'][ $reason ] : 0 ) + 1;
			}
		} elseif ( in_array( $field, self::fields(), true ) ) {
			$row[ $field ] += 'revenue' === $field ? (float) $amount : (int) $amount;
		}
		unset( $row );

		// Drop days older than the retention window.
		$cutoff = gmdate( 'Y-m-d', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
		foreach ( array_keys( $data ) as $d ) {
			if ( $d < $cutoff ) {
				unset( $data[ $d ] );
			}
		}
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Totals per agent over the last N days, busiest first.
	 *
	 * @param int $days Days to include.
	 * @return array[] Rows: status, label, visits, carts, checkouts, orders, revenue, fails (reason => count).
	 */
	public static function report( $days = 30 ) {
		$data = get_option( self::OPTION, array() );
		$from = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		$rows = array();
		if ( ! is_array( $data ) ) {
			return $rows;
		}
		foreach ( $data as $day => $agents ) {
			if ( $day < $from || ! is_array( $agents ) ) {
				continue;
			}
			foreach ( $agents as $key => $r ) {
				if ( ! isset( $rows[ $key ] ) ) {
					list( $status, $label ) = array_pad( explode( '|', $key, 2 ), 2, '' );
					$rows[ $key ]           = array_merge( array( 'status' => $status, 'label' => $label, 'fails' => array() ), array_fill_keys( self::fields(), 0 ) );
				}
				foreach ( self::fields() as $f ) {
					$rows[ $key ][ $f ] += isset( $r[ $f ] ) ? $r[ $f ] : 0;
				}
				foreach ( isset( $r['fails'] ) ? (array) $r['fails'] : array() as $reason => $n ) {
					$rows[ $key ]['fails'][ $reason ] = ( isset( $rows[ $key ]['fails'][ $reason ] ) ? $rows[ $key ]['fails'][ $reason ] : 0 ) + (int) $n;
				}
			}
		}
		foreach ( $rows as &$row ) {
			arsort( $row['fails'] );
		}
		unset( $row );
		uasort(
			$rows,
			function ( $a, $b ) {
				return array( $b['orders'], $b['visits'] ) <=> array( $a['orders'], $a['visits'] );
			}
		);
		return array_values( $rows );
	}

	public static function clear() {
		delete_option( self::OPTION );
	}
}
