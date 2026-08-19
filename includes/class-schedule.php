<?php
/**
 * Publishing schedule — assigns each Historification article a publication
 * date/time from the plan's daily slots, and publishes them when due.
 *
 * The plan defines how many articles go out per day (Pro = 2). The site sets
 * the exact times (default 10:00 + 14:00, site timezone). Each new article is
 * assigned the next free slot on creation; the Articles page lets you adjust
 * or clear it. A due, media-complete draft is published by the recurring sweep
 * (it waits if its media isn't ready yet, so nothing publishes half-finished).
 *
 * Times are stored as Unix timestamps (unambiguous) and shown in site time.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Schedule {

	/**
	 * Publishing cadences → how many articles per publishing day and how many
	 * days between publishing days. The select on Settings offers only the
	 * cadences whose `per_day` fits the plan's daily cap (you can publish LESS
	 * often than your plan, never more).
	 */
	const FREQUENCIES = array(
		'twice_daily'  => array( 'per_day' => 2, 'interval' => 1 ),
		'daily'        => array( 'per_day' => 1, 'interval' => 1 ),
		'every_2_days' => array( 'per_day' => 1, 'interval' => 2 ),
		'every_3_days' => array( 'per_day' => 1, 'interval' => 3 ),
		'weekly'       => array( 'per_day' => 1, 'interval' => 7 ),
		'paused'       => array( 'per_day' => 0, 'interval' => 1 ),
	);

	/** Default publish time(s) of day, used until the user sets their own. */
	private static function default_times( $count ) {
		$defaults = array( '10:00', '14:00', '18:00', '21:00' );
		$count    = max( 1, min( (int) $count, count( $defaults ) ) );
		return array_slice( $defaults, 0, $count );
	}

	/**
	 * The active publishing cadence — the client's own choice, stored as a plugin
	 * option and freely editable in Settings. Any account may pick any cadence; the
	 * monthly article allowance (enforced by the backend) is what limits real output.
	 */
	public static function frequency() {
		$freq = (string) get_option( HISTORIFICATION_OPT_PUBLISH_FREQ, 'daily' );
		return isset( self::FREQUENCIES[ $freq ] ) ? $freq : 'daily';
	}

	/** Human label for a cadence key. */
	public static function frequency_label( $key ) {
		$labels = array(
			'twice_daily'  => __( 'Twice a day', 'historification' ),
			'daily'        => __( 'Once a day', 'historification' ),
			'every_2_days' => __( 'Every 2 days', 'historification' ),
			'every_3_days' => __( 'Every 3 days', 'historification' ),
			'weekly'       => __( 'Once a week', 'historification' ),
			'paused'       => __( 'Paused', 'historification' ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
	}

	/**
	 * A short note about a scheduled plan change (for the Articles-page banner), or
	 * '' if none is queued. Explains that future articles use the new times.
	 */
	public static function pending_change_note() {
		$pending = strtolower( (string) get_option( HISTORIFICATION_OPT_PENDING_TIER, '' ) );
		$at      = (int) get_option( HISTORIFICATION_OPT_PENDING_AT, 0 );
		if ( '' === $pending || $at <= 0 ) {
			return '';
		}
		return sprintf(
			/* translators: 1: date, 2: plan name */
			__( 'Your plan changes to %2$s on %1$s. Your monthly allowances update then; your publishing schedule stays exactly as you set it.', 'historification' ),
			wp_date( 'j M Y', $at ),
			ucfirst( $pending )
		);
	}

	/** All cadence keys — every account may choose any publishing cadence. */
	public static function available_frequencies() {
		return array_keys( self::FREQUENCIES );
	}

	/**
	 * The client's chosen publish time(s) of day, in the site's LOCAL timezone
	 * (WP Settings → General), sized to the chosen cadence (twice-a-day needs two
	 * times). Falls back to sensible defaults until the user sets their own.
	 *
	 * @return string[]
	 */
	public static function times() {
		$per_day = (int) self::FREQUENCIES[ self::frequency() ]['per_day'];
		if ( $per_day <= 0 ) {
			return array();
		}
		$stored = (array) get_option( HISTORIFICATION_OPT_PUBLISH_SLOTS, array() );
		$valid  = array();
		foreach ( $stored as $t ) {
			if ( preg_match( '/^([01]?\d|2[0-3]):[0-5]\d$/', (string) $t ) ) {
				list( $h, $m ) = array_map( 'intval', explode( ':', (string) $t ) );
				$valid[] = sprintf( '%02d:%02d', $h, $m );
			}
		}
		$defaults = self::default_times( $per_day );
		for ( $i = 0; $i < $per_day; $i++ ) {
			if ( ! isset( $valid[ $i ] ) ) {
				$valid[ $i ] = $defaults[ $i ];
			}
		}
		return array_slice( $valid, 0, $per_day );
	}

	public function __construct() {
		add_action( 'wp_ajax_historification_reschedule', array( $this, 'ajax_reschedule' ) );
		add_action( 'wp_ajax_historification_schedule_next', array( $this, 'ajax_schedule_next' ) );
		add_action( 'wp_ajax_historification_unschedule', array( $this, 'ajax_unschedule' ) );
		// On the recurring sweep: first assign slots to any ready-but-unscheduled
		// drafts (self-heal), then publish the ones whose slot is due.
		add_action( Historification_Scheduler::ACTION, array( $this, 'schedule_ready_drafts' ), 5 );
		add_action( Historification_Scheduler::ACTION, array( $this, 'run_due_publishes' ), 10 );

		// Register the schedule with the backend whenever it changes, plus a
		// one-time backfill so existing sites appear on the admin dashboard.
		add_action( 'update_option_' . HISTORIFICATION_OPT_PUBLISH_FREQ, array( __CLASS__, 'push_schedule' ) );
		add_action( 'add_option_' . HISTORIFICATION_OPT_PUBLISH_FREQ, array( __CLASS__, 'push_schedule' ) );
		add_action( 'update_option_' . HISTORIFICATION_OPT_PUBLISH_SLOTS, array( __CLASS__, 'push_schedule' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_backfill_schedule' ) );
	}

	/** Send this site's cadence + times + WP timezone to the backend. */
	public static function push_schedule() {
		$api = historification()->api;
		if ( ! $api || ! $api->is_configured() ) {
			return;
		}
		$tz = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : (string) get_option( 'timezone_string', '' );
		$api->put_schedule( self::frequency(), self::times(), $tz );
	}

	/** Push the schedule once after upgrade so already-configured sites register. */
	public static function maybe_backfill_schedule() {
		if ( get_option( 'historification_schedule_registered' ) ) {
			return;
		}
		update_option( 'historification_schedule_registered', '1' );
		self::push_schedule();
	}

	/**
	 * Assign a publish slot to every generated, ready (carousel + video) draft
	 * that doesn't have one yet. Keeps the "Scheduled to publishing" list honest:
	 * a ready article always carries a date, regardless of how it became ready
	 * (editor, bulk import, manual edit). Runs on the recurring sweep.
	 */
	public function schedule_ready_drafts() {
		$ids = get_posts( array(
			'post_type'              => Historification_CPT::supported_types(),
			'post_status'            => array( 'draft', 'pending' ),
			'posts_per_page'         => 50,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_query'             => array(
				'relation' => 'AND',
				array( 'key' => Historification_CPT::META_GENERATED, 'value' => '1' ),
				array( 'key' => Historification_CPT::META_SCHEDULED_AT, 'compare' => 'NOT EXISTS' ),
			),
		) );
		foreach ( $ids as $pid ) {
			if ( Historification_CPT::is_ready( $pid ) ) {
				self::ensure_scheduled( $pid );
			}
		}
	}

	/** Back-compat alias: the publish time(s) of day. @return string[] */
	public static function slots() {
		return self::times();
	}

	/** @return int Publications per publishing day (the cadence's per-day count). */
	public static function per_day() {
		return self::FREQUENCIES[ self::frequency() ]['per_day'];
	}

	/**
	 * Timestamps already assigned to Historification articles (so we don't
	 * double-book a slot).
	 *
	 * @return int[]
	 */
	private static function taken_timestamps() {
		$ids = get_posts( array(
			'post_type'              => Historification_CPT::supported_types(),
			'post_status'            => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_query'             => array(
				array( 'key' => Historification_CPT::META_SCHEDULED_AT, 'compare' => 'EXISTS' ),
			),
		) );
		$taken = array();
		foreach ( $ids as $id ) {
			$ts = (int) get_post_meta( $id, Historification_CPT::META_SCHEDULED_AT, true );
			if ( $ts > 0 ) {
				$taken[] = $ts;
			}
		}
		return $taken;
	}

	/**
	 * The next free publication slot (Unix ts) at/after now, in site timezone,
	 * not already taken by another article.
	 *
	 * @param int[]|null $taken Optional pre-fetched taken list (for batch use).
	 * @return int Timestamp, or 0 if no slots configured.
	 */
	public static function next_free_slot( $taken = null ) {
		$freq     = self::FREQUENCIES[ self::frequency() ];
		$per_day  = (int) $freq['per_day'];
		$interval = max( 1, (int) $freq['interval'] );
		$times    = self::times();
		if ( $per_day <= 0 || empty( $times ) ) {
			return 0; // paused, or no times configured
		}
		$taken  = null === $taken ? self::taken_timestamps() : $taken;
		$tz     = wp_timezone();
		$now_ts = ( new DateTime( 'now', $tz ) )->getTimestamp();
		$start  = ( new DateTime( 'now', $tz ) )->setTime( 0, 0, 0 );

		// Walk forward one publishing day every `interval` days, using the client's
		// own chosen times of day, and take the first free slot.
		for ( $d = 0; $d <= 730; $d += $interval ) {
			$day = ( clone $start )->modify( "+{$d} day" );
			foreach ( $times as $hhmm ) {
				list( $h, $m ) = array_map( 'intval', explode( ':', $hhmm ) );
				$ts = ( clone $day )->setTime( $h, $m, 0 )->getTimestamp();
				if ( $ts <= $now_ts || in_array( $ts, $taken, true ) ) {
					continue;
				}
				return $ts;
			}
		}
		return 0;
	}

	/**
	 * Assign the next free slot to an article if it's Historification-created,
	 * not yet published, and not already scheduled. Called on article creation.
	 *
	 * @param int $post_id Post id.
	 * @return int The assigned timestamp, or 0 if none.
	 */
	public static function ensure_scheduled( $post_id ) {
		if ( ! Historification_CPT::is_generated( $post_id ) ) {
			return 0;
		}
		$post = get_post( $post_id );
		if ( ! $post || in_array( $post->post_status, array( 'publish', 'trash' ), true ) ) {
			return 0;
		}
		if ( ! Historification_CPT::is_ready( $post_id ) ) {
			return 0; // media not ready — slot assigned only once carousel + video exist.
		}
		if ( (int) get_post_meta( $post_id, Historification_CPT::META_SCHEDULED_AT, true ) > 0 ) {
			return 0; // already scheduled.
		}
		$ts = self::next_free_slot();
		if ( $ts > 0 ) {
			update_post_meta( $post_id, Historification_CPT::META_SCHEDULED_AT, $ts );
			Historification_CPT::log( $post_id, 'article', sprintf(
				/* translators: %s: scheduled date/time */
				__( 'Scheduled for publication: %s.', 'historification' ),
				wp_date( 'Y-m-d H:i', $ts )
			) );
		}
		return $ts;
	}

	/**
	 * Publish articles whose scheduled time has passed and whose media is ready.
	 * Not-ready articles wait (nothing publishes half-finished). Runs on the
	 * recurring sweep.
	 */
	public function run_due_publishes() {
		$now = time();
		$ids = get_posts( array(
			'post_type'      => Historification_CPT::supported_types(),
			'post_status'    => array( 'draft', 'pending' ),
			'posts_per_page' => 20,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array(
				array(
					'key'     => Historification_CPT::META_SCHEDULED_AT,
					'value'   => $now,
					'compare' => '<=',
					'type'    => 'NUMERIC',
				),
			),
		) );
		foreach ( $ids as $pid ) {
			if ( ! Historification_CPT::is_generated( $pid ) || ! Historification_CPT::is_ready( $pid ) ) {
				continue; // wait for media before going live.
			}
			wp_update_post( array( 'ID' => $pid, 'post_status' => 'publish' ) );
			Historification_CPT::log( $pid, 'article', __( 'Published automatically on its scheduled slot.', 'historification' ) );
			// Report the blog publish to the backend so it appears in the operator's
			// transaction log (metadata only — just the event).
			$plugin = historification();
			if ( $plugin && isset( $plugin->api ) ) {
				$plugin->api->report_event( 'article_published' );
			}
			// Push the narrated video out to the connected social networks too.
			if ( $plugin && isset( $plugin->publish ) ) {
				$plugin->publish->auto_publish_video( $pid );
			}
		}
	}

	// --- AJAX (from the Articles page) -------------------------------------

	private function guard() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
		return $post_id;
	}

	/** Set an explicit date/time (from a datetime-local value in site tz). */
	public function ajax_reschedule() {
		$post_id = $this->guard();
		$value   = isset( $_POST['datetime'] ) ? sanitize_text_field( wp_unslash( $_POST['datetime'] ) ) : '';
		// Expect "YYYY-MM-DDTHH:MM" (datetime-local), interpret in site tz.
		$dt = date_create_from_format( 'Y-m-d\TH:i', $value, wp_timezone() );
		if ( ! $dt ) {
			$dt = date_create_from_format( 'Y-m-d H:i', $value, wp_timezone() );
		}
		if ( ! $dt ) {
			wp_send_json_error( array( 'message' => __( 'Invalid date/time.', 'historification' ) ) );
		}
		$ts = $dt->getTimestamp();
		update_post_meta( $post_id, Historification_CPT::META_SCHEDULED_AT, $ts );
		Historification_CPT::log( $post_id, 'article', sprintf(
			/* translators: %s: date/time */
			__( 'Publication rescheduled to %s.', 'historification' ), wp_date( 'Y-m-d H:i', $ts )
		) );
		wp_send_json_success( array( 'ts' => $ts, 'label' => self::format( $ts ) ) );
	}

	/** Assign the next free slot. */
	public function ajax_schedule_next() {
		$post_id = $this->guard();
		delete_post_meta( $post_id, Historification_CPT::META_SCHEDULED_AT );
		$ts = self::ensure_scheduled( $post_id );
		if ( ! $ts ) {
			wp_send_json_error( array( 'message' => __( 'Could not find a free slot.', 'historification' ) ) );
		}
		wp_send_json_success( array( 'ts' => $ts, 'label' => self::format( $ts ), 'input' => wp_date( 'Y-m-d\TH:i', $ts ) ) );
	}

	/** Remove the schedule. */
	public function ajax_unschedule() {
		$post_id = $this->guard();
		delete_post_meta( $post_id, Historification_CPT::META_SCHEDULED_AT );
		Historification_CPT::log( $post_id, 'article', __( 'Publication schedule cleared.', 'historification' ) );
		wp_send_json_success( array( 'cleared' => true ) );
	}

	/** Human label for a scheduled timestamp (site tz). */
	public static function format( $ts ) {
		$ts = (int) $ts;
		if ( $ts <= 0 ) {
			return '';
		}
		return wp_date( 'M j, Y · H:i', $ts );
	}
}
