<?php
/**
 * Plan-usage helper — one place that reads the client's monthly allowance from
 * the backend and renders the little "usage strip" the admin pages show.
 *
 * The backend (`GET /v1/account`) is the source of truth for every limit
 * (articles, publishes and credits). We fetch it AT MOST ONCE per request and
 * memoize it, so a page that shows the strip AND checks the idea budget (which
 * also needs the account) still makes a single API call. A slow/unreachable
 * backend fails open: the accessor returns null and callers render nothing
 * rather than hanging the page.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Usage {

	/** Human labels for each metered metric. */
	private static function labels() {
		return array(
			'articles'  => __( 'Articles', 'historification' ),
			'credits'   => __( 'Credits', 'historification' ),
			'publishes' => __( 'Publishes', 'historification' ),
		);
	}

	/**
	 * The client's account (limits + usage) for this request, memoized.
	 *
	 * @return array|null The decoded `/v1/account` body, or null if the site
	 *                    isn't configured or the backend couldn't be reached.
	 */
	public static function account() {
		static $done = false;
		static $acct = null;
		if ( $done ) {
			return $acct;
		}
		$done = true;
		$api  = historification()->api;
		if ( $api && $api->is_configured() ) {
			// Short timeout so a slow backend never stalls an admin page; a
			// failure just means the strip is hidden (fail-open).
			$res  = $api->get_account( array( 'timeout' => 6 ) );
			$acct = is_array( $res ) ? $res : null;
		}
		return $acct;
	}

	/**
	 * One metric's used/limit pair, or null when unknown.
	 *
	 * @param string $key articles|credits|publishes.
	 * @return array{used:int, limit:int}|null
	 */
	public static function metric( $key ) {
		$a = self::account();
		if ( ! is_array( $a ) || ! isset( $a['limits'][ $key ] ) ) {
			return null;
		}
		$used  = isset( $a['usage_this_month'][ $key ] ) ? (int) $a['usage_this_month'][ $key ] : 0;
		return array( 'used' => $used, 'limit' => (int) $a['limits'][ $key ] );
	}

	/**
	 * A compact inline usage strip for a page — a row of "Label used / limit"
	 * chips (the ones over their allowance turn red), followed by a reset note.
	 * Returns '' when the backend is unreachable or none of the metrics are known.
	 *
	 * @param string[] $metrics Which metrics to show, in order.
	 * @return string HTML (already escaped).
	 */
	public static function strip( array $metrics ) {
		$a = self::account();
		if ( ! is_array( $a ) ) {
			return '';
		}
		$labels = self::labels();
		$tips   = array(
			'credits' => __( 'Credits pay for AI images, carousels and narrated videos.', 'historification' ),
		);
		$chips = array();
		foreach ( $metrics as $key ) {
			$m = self::metric( $key );
			if ( null === $m ) {
				continue;
			}
			$over  = $m['limit'] > 0 && $m['used'] >= $m['limit'];
			$label = isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
			$tip   = isset( $tips[ $key ] ) ? $tips[ $key ] : '';
			$chips[] = sprintf(
				'<span class="hsf-usage-chip%1$s"%2$s><span class="hsf-usage-chip-label">%3$s</span> <strong>%4$s</strong> / %5$s</span>',
				$over ? ' is-over' : '',
				$tip ? ' title="' . esc_attr( $tip ) . '"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $m['used'] ) ),
				esc_html( number_format_i18n( $m['limit'] ) )
			);
		}
		if ( ! $chips ) {
			return '';
		}
		$tier = isset( $a['tier'] ) ? ucfirst( (string) $a['tier'] ) : '';
		$head = $tier
			? '<span class="hsf-usage-chip hsf-usage-chip-plan">' . esc_html( $tier ) . '</span>'
			: '';
		$note = '<span class="hsf-usage-strip-note">' . esc_html__( 'this month · resets on the 1st', 'historification' ) . '</span>';
		return '<div class="hsf-usage-strip">' . $head . implode( '', $chips ) . $note . '</div>';
	}
}
