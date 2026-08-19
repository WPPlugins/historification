<?php
/**
 * Scheduled auto-publish sweep.
 *
 * Uses Action Scheduler when available (the battle-tested runner WooCommerce
 * ships), falling back to wp-cron. The sweep finds articles flagged for
 * auto-publish that have full media, and publishes them to every connected
 * network they haven't reached yet.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Scheduler {

	const ACTION       = 'historification_daily_sweep';
	const META_AUTO    = '_hsf_auto_publish';
	const META_SWEPT   = '_hsf_auto_published_at';

	/** @var Historification_Api_Client */
	private $api;

	public function __construct( Historification_Api_Client $api ) {
		$this->api = $api;
		add_action( 'init', array( $this, 'ensure_scheduled' ) );
		add_action( self::ACTION, array( $this, 'run_sweep' ) );
	}

	/**
	 * Make sure the recurring sweep is registered exactly once.
	 */
	public function ensure_scheduled() {
		if ( function_exists( 'as_schedule_recurring_action' ) && function_exists( 'as_next_scheduled_action' ) ) {
			if ( false === as_next_scheduled_action( self::ACTION ) ) {
				// Every 15 minutes — fine-grained enough to hit fixed slots.
				as_schedule_recurring_action( time() + 60, 15 * MINUTE_IN_SECONDS, self::ACTION, array(), 'historification' );
			}
			return;
		}
		// Fallback: hourly wp-cron.
		if ( ! wp_next_scheduled( self::ACTION ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::ACTION );
		}
	}

	/**
	 * Remove all scheduled sweeps (deactivation / uninstall).
	 */
	public static function clear_schedule() {
		$timestamp = wp_next_scheduled( self::ACTION );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::ACTION );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::ACTION );
		}
	}

	/**
	 * The sweep itself: publish flagged, media-complete articles to every
	 * connected network they have not yet been posted to.
	 */
	public function run_sweep() {
		if ( ! $this->api->is_configured() ) {
			return;
		}

		$status = $this->api->oauth_status();
		if ( is_wp_error( $status ) ) {
			return;
		}
		$connected = array();
		foreach ( Historification_OAuth::PLATFORMS as $p ) {
			if ( ! empty( $status[ $p ] ) ) {
				$connected[] = $p;
			}
		}
		if ( empty( $connected ) ) {
			return;
		}

		$query = new WP_Query( array(
			'post_type'      => Historification_CPT::supported_types(),
			'post_status'    => 'publish',
			'posts_per_page' => 10,
			'meta_query'     => array(
				array(
					'key'   => self::META_AUTO,
					'value' => '1',
				),
			),
			'no_found_rows'  => true,
		) );

		foreach ( $query->posts as $post ) {
			if ( ! Historification_CPT::is_ready( $post->ID ) ) {
				continue;
			}
			foreach ( $connected as $platform ) {
				$existing = get_post_meta( $post->ID, Historification_CPT::META_PUBLISH_PREFIX . $platform, true );
				if ( is_array( $existing ) && ! empty( $existing['publish_id'] ) ) {
					continue; // already published (or in flight) to this network
				}
				$result = historification()->publish->do_publish( $post->ID, $platform );
				if ( is_wp_error( $result ) ) {
					// rate limit / not connected — stop hammering this run.
					break;
				}
			}
			update_post_meta( $post->ID, self::META_SWEPT, current_time( 'mysql', true ) );
		}
		wp_reset_postdata();
	}
}
