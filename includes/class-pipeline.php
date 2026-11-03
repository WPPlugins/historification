<?php
/**
 * Batch "generate everything" pipeline.
 *
 * Turns a set of draft posts into fully-built articles by driving each one
 * through article -> carousel -> narrated video, reusing the same generation
 * methods the editor uses. State lives in a per-post meta flag; a small state
 * machine (tick) advances every queued post ONE step per pass. The Articles-page
 * JS pings the tick every few seconds while open, and a WP-Cron fallback keeps it
 * moving if the tab is closed.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Pipeline {

	/** Post-meta flag: present = in the batch. Value: 'queued' | 'error'. */
	const META = '_hsf_pipeline';
	/** Post-meta holding the failure reason when META = 'error'. */
	const ERR_META = '_hsf_pipeline_err';
	/** Option flag: set when a run halted because the monthly plan limit was hit. */
	const LIMIT_FLAG = 'historification_pipeline_limit';
	/** WP-Cron fallback hook. */
	const CRON = 'historification_pipeline_tick';
	/** Monthly auto-build hook — fires on the 1st, builds any waiting drafts. */
	const MONTHLY_CRON = 'historification_monthly_generate';
	/** Max carousel/video jobs in flight across the whole batch (be a good citizen). */
	const MAX_INFLIGHT = 5;
	/** Sync article generations per tick (each ~10s — keep the request short). */
	const MAX_ARTICLES_PER_TICK = 1;

	public function __construct() {
		add_action( self::CRON, array( $this, 'cron_tick' ) );
		add_action( self::MONTHLY_CRON, array( $this, 'run_monthly' ) );
		add_action( 'admin_init', array( __CLASS__, 'seed_default' ), 5 );
		add_action( 'admin_init', array( $this, 'maybe_schedule_monthly' ) );
		add_action( 'wp_ajax_historification_generate_all', array( $this, 'ajax_generate_all' ) );
		add_action( 'wp_ajax_historification_pipeline_tick', array( $this, 'ajax_tick' ) );
		add_action( 'wp_ajax_historification_pipeline_stop', array( $this, 'ajax_stop' ) );
	}

	// ── Monthly auto-build (opt-in) ─────────────────────────────────────────────

	/** Whether auto-building drafts on the 1st is enabled (ON by default). */
	public static function auto_generate_enabled() {
		return '1' === get_option( HISTORIFICATION_OPT_AUTO_GENERATE, '1' );
	}

	/**
	 * One-time migration: auto-build is now ON by default for every client. This
	 * turns it on for existing installs once (guarded by a flag), so a later
	 * opt-out in Settings is still respected — we never force it back on.
	 */
	public static function seed_default() {
		if ( get_option( 'historification_autogen_seeded' ) ) {
			return;
		}
		update_option( 'historification_autogen_seeded', '1' );
		update_option( HISTORIFICATION_OPT_AUTO_GENERATE, '1' );
	}

	/**
	 * Plain-language, step-by-step description of the end-to-end automation, shown
	 * on the Dashboard, Articles and Settings pages so it's clear how the plugin
	 * runs a blog. Ordered: it IS a sequence (ideas → build → publish → review).
	 *
	 * @return array<string,string> title => description
	 */
	public static function automation_summary() {
		return array(
			__( 'Stock a queue of ideas', 'historification' ) =>
				__( 'Use “Generate article ideas” on the Articles page to build up a queue of headlines as drafts.', 'historification' ),
			__( 'Auto-build on the 1st', 'historification' ) =>
				__( 'At the start of each month, Historification automatically writes the article, builds the image carousel and creates the narrated video for your waiting drafts — up to your plan’s monthly limit.', 'historification' ),
			__( 'Auto-publish on your schedule', 'historification' ) =>
				__( 'Each finished article is published on your plan’s schedule (Pro: twice a day; other plans: once a day), and its video is posted to your connected social networks.', 'historification' ),
			__( 'You stay in control', 'historification' ) =>
				__( 'Nothing publishes without your setup — review or edit any article, carousel or video before it goes live, and switch any of this off in Settings.', 'historification' ),
		);
	}

	/**
	 * The next "1st of the month, 00:05 site-time" timestamp in the future. Using a
	 * single-event-per-month (rescheduled each run) keeps it pinned to the 1st,
	 * which a fixed interval would drift off.
	 *
	 * @return int
	 */
	private static function next_monthly_run_ts() {
		$tz    = wp_timezone();
		$now   = new DateTime( 'now', $tz );
		$first = ( clone $now )->modify( 'first day of this month' )->setTime( 0, 5, 0 );
		if ( $first->getTimestamp() <= $now->getTimestamp() ) {
			$first = ( clone $now )->modify( 'first day of next month' )->setTime( 0, 5, 0 );
		}
		return $first->getTimestamp();
	}

	/** Line up the next monthly run if one isn't already scheduled. */
	private function schedule_next_monthly() {
		if ( ! wp_next_scheduled( self::MONTHLY_CRON ) ) {
			wp_schedule_single_event( self::next_monthly_run_ts(), self::MONTHLY_CRON );
		}
	}

	/**
	 * Keep the monthly event in sync with the setting: scheduled while opted in,
	 * cleared when opted out. Cheap enough to run on admin_init + after a save.
	 */
	public function maybe_schedule_monthly() {
		$scheduled = wp_next_scheduled( self::MONTHLY_CRON );
		if ( self::auto_generate_enabled() ) {
			if ( ! $scheduled ) {
				$this->schedule_next_monthly();
			}
		} elseif ( $scheduled ) {
			wp_unschedule_event( $scheduled, self::MONTHLY_CRON );
		}
	}

	/** Generated drafts still waiting to have their content built (not yet ready). */
	private function eligible_draft_ids() {
		$ids = get_posts( array(
			'post_type'              => Historification_CPT::supported_types(),
			'post_status'            => array( 'draft', 'pending' ),
			'numberposts'            => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_key'               => Historification_CPT::META_GENERATED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'             => '1',
		) );
		$out = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post && 'done' !== $this->state_of( $id, $post ) ) {
				$out[] = $id; // needs an article, carousel and/or video
			}
		}
		return $out;
	}

	/**
	 * Fires on the 1st of the month (via WP-Cron). If the client opted in and has
	 * drafts still waiting for their content, enqueue them into the batch pipeline
	 * and start building — the pipeline then advances one step per tick, throttled
	 * and capped by the monthly plan limit (it halts cleanly when the cap is hit).
	 */
	public function run_monthly() {
		if ( ! self::auto_generate_enabled() ) {
			return; // opted out — don't reschedule (re-enabling in Settings re-adds it)
		}
		$this->schedule_next_monthly(); // line up next month before doing any work
		$ids = $this->eligible_draft_ids();
		if ( empty( $ids ) ) {
			return; // nothing waiting to build this month
		}
		$this->queue( $ids, true ); // trusted (no user in cron); kicks off the pipeline cron
	}

	/** Flag a post as failed, remembering a friendly reason so the UI can show it. */
	private function mark_error( $post_id, $err ) {
		update_post_meta( $post_id, self::META, 'error' );
		$msg = is_wp_error( $err )
			? Historification_Generate::friendly_error( $err->get_error_code(), $err->get_error_message(), true )
			: (string) $err;
		update_post_meta( $post_id, self::ERR_META, wp_trim_words( $msg, 40 ) );
	}

	/**
	 * A friendly, translatable reason for a post whose carousel/video job ended
	 * badly (failed on the server or timed out), for the batch error list.
	 *
	 * @param array $failed Map of kind => 'failed'|'timeout' from land_active_jobs().
	 * @return string
	 */
	private function job_failure_message( array $failed ) {
		reset( $failed );
		$kind   = (string) key( $failed );
		$reason = (string) current( $failed );
		$label  = ( 'narrated_video' === $kind )
			? __( 'video', 'historification' )
			: __( 'carousel', 'historification' );
		return ( 'timeout' === $reason )
			/* translators: %s: "carousel" or "video" */
			? sprintf( __( 'The %s took too long and was stopped. Open the article to try again.', 'historification' ), $label )
			/* translators: %s: "carousel" or "video" */
			: sprintf( __( 'The %s failed to generate. Open the article to try again.', 'historification' ), $label );
	}

	/** Remove a post from the batch (and clear any stored error). */
	private function dequeue( $post_id ) {
		delete_post_meta( $post_id, self::META );
		delete_post_meta( $post_id, self::ERR_META );
	}

	/** True if this error is "you've hit your monthly plan allowance" (429). */
	private function is_limit_error( $err ) {
		return is_wp_error( $err ) && 'rate_limit_exceeded' === $err->get_error_code();
	}

	/**
	 * The monthly-limit reached its cap: stop the whole batch. Every post still
	 * queued would hit the same cap, so there's nothing useful left to try —
	 * clear the not-yet-processed posts and cancel the cron, but keep any posts
	 * that already failed for a DIFFERENT reason so their errors stay visible.
	 * A flag lets the UI show a friendly "all set for this month" message.
	 */
	private function halt_on_limit() {
		foreach ( $this->queued_ids() as $id ) {
			if ( 'error' !== get_post_meta( $id, self::META, true ) ) {
				$this->dequeue( $id );
			}
		}
		$ts = wp_next_scheduled( self::CRON );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON );
		}
		update_option( self::LIMIT_FLAG, 1, false );
	}

	/** Friendly message shown when a run stops because the monthly plan is used up. */
	public static function limit_message() {
		return __( "You’ve reached this month’s plan limit. Your allowance resets on the 1st.", 'historification' );
	}

	// ── Queueing ──────────────────────────────────────────────────────────────

	/**
	 * Add posts to the batch. Skips published posts and anything the user can't
	 * edit. Returns how many were queued.
	 *
	 * @param int[] $ids Post ids.
	 * @return int
	 */
	public function queue( array $ids, $trusted = false ) {
		// A fresh run clears any "you're all set for this month" flag from a prior one.
		delete_option( self::LIMIT_FLAG );
		$n = 0;
		foreach ( $ids as $id ) {
			$id   = (int) $id;
			$post = get_post( $id );
			if ( ! $post || 'publish' === $post->post_status ) {
				continue;
			}
			// The per-user capability check applies to the interactive (AJAX) path;
			// the monthly auto-build runs under WP-Cron with no user, so it passes
			// $trusted = true (it's already gated by the opt-in setting + the
			// generated-draft filter).
			if ( ! $trusted && ! current_user_can( 'edit_post', $id ) ) {
				continue;
			}
			update_post_meta( $id, self::META, 'queued' );
			$n++;
		}
		if ( $n && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + 30, self::CRON );
		}
		return $n;
	}

	/** @return int[] Post ids currently in the batch. */
	private function queued_ids() {
		return get_posts( array(
			'post_type'      => Historification_CPT::supported_types(),
			'post_status'    => array( 'draft', 'pending', 'future', 'private', 'publish' ),
			'meta_key'       => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'fields'         => 'ids',
			'numberposts'    => -1,
			'no_found_rows'  => true,
			'suppress_filters' => false,
		) );
	}

	// ── The state machine ─────────────────────────────────────────────────────

	/**
	 * Advance every queued post by (at most) one step, then report progress.
	 *
	 * @return array{remaining:int, working:int, done:int, errors:int, items:array}
	 */
	public function tick() {
		// Only one tick may run at a time. Writing an article takes far longer than
		// the gap between ticks, and a post looks unwritten until it finishes, so an
		// overlapping tick would write it again and use up another article from the
		// plan. The database releases this lock itself if the request dies.
		global $wpdb;
		$lock = 'hsf_tick_' . md5( DB_NAME . $wpdb->prefix );
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '0' === (string) $held ) {
			return $this->progress();
		}

		try {
			return $this->advance_queue();
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * One pass of the state machine. Call through tick(), which holds the lock.
	 *
	 * @return array Progress snapshot for the UI.
	 */
	private function advance_queue() {
		$gen = historification()->generate;
		$ids = $this->queued_ids();

		// 1) Land any finished jobs and count what's still running.
		$inflight = 0;
		foreach ( $ids as $id ) {
			if ( 'error' === get_post_meta( $id, self::META, true ) ) {
				continue;
			}
			$failed = $gen->land_active_jobs( $id );
			if ( ! empty( $failed ) ) {
				// A carousel/video job failed or hung on the backend. Stop this post
				// here — a silent retry would loop forever (re-billing every pass) and
				// keep the batch from ever reaching "0 remaining". Surface it instead.
				$this->mark_error( $id, $this->job_failure_message( $failed ) );
				continue;
			}
			if ( $gen->has_active_job( $id ) ) {
				$inflight++;
			}
		}

		// 2) Advance idle posts one step, within the concurrency budget.
		$articles = 0;
		foreach ( $ids as $id ) {
			if ( 'error' === get_post_meta( $id, self::META, true ) ) {
				continue;
			}
			$post = get_post( $id );
			if ( ! $post || in_array( $post->post_status, array( 'trash', 'publish' ), true ) ) {
				// Gone, archived, or already published — drop it from the batch.
				$this->dequeue( $id );
				continue;
			}
			if ( $gen->has_active_job( $id ) ) {
				continue; // a job is running for this post — wait.
			}

			$state = $this->state_of( $id, $post );
			if ( 'article' === $state ) {
				if ( $articles >= self::MAX_ARTICLES_PER_TICK ) {
					continue;
				}
				$articles++;
				$r = $gen->generate_body( $id );
				if ( is_wp_error( $r ) ) {
					if ( $this->is_limit_error( $r ) ) {
						$this->halt_on_limit();
						break;
					}
					$this->mark_error( $id, $r );
				}
			} elseif ( 'carousel' === $state ) {
				if ( $inflight >= self::MAX_INFLIGHT ) {
					continue;
				}
				$r = $gen->start_carousel( $id );
				if ( is_wp_error( $r ) ) {
					if ( $this->is_limit_error( $r ) ) {
						$this->halt_on_limit();
						break;
					}
					$this->mark_error( $id, $r );
				} else {
					$inflight++;
				}
			} elseif ( 'video' === $state ) {
				if ( $inflight >= self::MAX_INFLIGHT ) {
					continue;
				}
				$r = $gen->start_video( $id );
				if ( is_wp_error( $r ) ) {
					if ( $this->is_limit_error( $r ) ) {
						$this->halt_on_limit();
						break;
					}
					$this->mark_error( $id, $r );
				} else {
					$inflight++;
				}
			} else { // 'done'
				$this->dequeue( $id );
			}
		}

		return $this->progress();
	}

	/**
	 * The next step this post needs: article | carousel | video | done.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post.
	 * @return string
	 */
	private function state_of( $post_id, $post ) {
		if ( '' === trim( (string) $post->post_content ) ) {
			return 'article';
		}
		$imgs = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		$imgs = is_array( $imgs ) ? array_filter( $imgs ) : array();
		if ( count( $imgs ) < 10 ) {
			return 'carousel';
		}
		if ( '' === (string) get_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, true ) ) {
			return 'video';
		}
		return 'done';
	}

	/** @return array Progress snapshot for the UI. */
	public function progress() {
		$gen       = historification()->generate;
		$ids       = $this->queued_ids();
		$items     = array();
		$remaining = 0;
		$working   = 0;
		$errors    = 0;
		foreach ( $ids as $id ) {
			$flag = get_post_meta( $id, self::META, true );
			if ( 'error' === $flag ) {
				$errors++;
				$items[] = array(
					'id'       => $id,
					'title'    => get_the_title( $id ),
					'step'     => 'error',
					'error'    => (string) get_post_meta( $id, self::ERR_META, true ),
					'edit_url' => get_edit_post_link( $id, 'raw' ),
				);
				continue;
			}
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$remaining++;
			$step = $gen->has_active_job( $id ) ? 'rendering' : $this->state_of( $id, $post );
			// "Working" must mean ACTUALLY rendering right now (a job is in flight),
			// not merely "not finished". Counting queued posts here made a healthy
			// run look frozen ("27 rendering" when only MAX_INFLIGHT were running).
			if ( 'rendering' === $step ) {
				$working++;
			}
			$items[] = array( 'id' => $id, 'title' => get_the_title( $id ), 'step' => $step );
		}
		$limit_reached = (bool) get_option( self::LIMIT_FLAG, 0 );
		return array(
			'remaining'     => $remaining,
			'working'       => $working,
			'waiting'       => max( 0, $remaining - $working ),
			'errors'        => $errors,
			'items'         => $items,
			'limit_reached' => $limit_reached,
			'message'       => $limit_reached ? self::limit_message() : '',
		);
	}

	// ── Entry points ───────────────────────────────────────────────────────────

	public function cron_tick() {
		$p = $this->tick();
		if ( (int) $p['remaining'] > 0 && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + 60, self::CRON );
		}
	}

	public function ajax_generate_all() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
		if ( ! historification()->api->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'Please finish setup first: go to Historification > Setup.', 'historification' ) ) );
		}
		$ids = ( isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) )
			? array_map( 'absint', wp_unslash( $_POST['ids'] ) ) : array();
		$n = $this->queue( $ids );
		if ( ! $n ) {
			wp_send_json_error( array( 'message' => __( 'No eligible drafts to generate.', 'historification' ) ) );
		}
		wp_send_json_success( array_merge( array( 'queued' => $n ), $this->tick() ) );
	}

	public function ajax_tick() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
		wp_send_json_success( $this->tick() );
	}

	/**
	 * Stop the batch: clear every post from the queue and cancel the cron. Any job
	 * already handed to the backend finishes on its own (its result still lands),
	 * but no new steps are started. Returns how many were removed.
	 */
	public function stop() {
		delete_option( self::LIMIT_FLAG );
		$n = 0;
		foreach ( $this->queued_ids() as $id ) {
			$this->dequeue( $id );
			$n++;
		}
		$ts = wp_next_scheduled( self::CRON );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON );
		}
		return $n;
	}

	public function ajax_stop() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
		wp_send_json_success( array( 'stopped' => $this->stop() ) );
	}
}
