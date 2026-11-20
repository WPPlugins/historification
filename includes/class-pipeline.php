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

	/** When the batch last made progress — lets the UI show a stalled queue. */
	const PROGRESS_AT = 'historification_pipeline_progress_at';

	/** Which set of failures the owner has already been emailed about. */
	const NOTIFIED = 'historification_pipeline_notified';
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
		// Watchdog: a batch must never be able to strand itself. Any admin page
		// load and the hourly publishing sweep both re-arm a queue that has work
		// left but no tick scheduled.
		add_action( 'admin_init', array( $this, 'rearm_if_stalled' ) );
		add_action( Historification_Scheduler::ACTION, array( $this, 'rearm_if_stalled' ) );
		add_action( 'wp_ajax_historification_generate_all', array( $this, 'ajax_generate_all' ) );
		add_action( 'wp_ajax_historification_pipeline_tick', array( $this, 'ajax_tick' ) );
		add_action( 'wp_ajax_historification_pipeline_stop', array( $this, 'ajax_stop' ) );
		add_action( 'admin_post_historification_pipeline_resume', array( $this, 'handle_resume' ) );
		add_action( 'admin_post_historification_pipeline_retry', array( $this, 'handle_retry' ) );
		// Tell the owner something broke — on screen, and by email once a day.
		add_action( 'admin_notices', array( $this, 'failure_notice' ) );
		add_action( Historification_Scheduler::ACTION, array( $this, 'maybe_email_failures' ) );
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
		if ( $n ) {
			update_option( self::PROGRESS_AT, time(), false );
			if ( ! wp_next_scheduled( self::CRON ) ) {
				wp_schedule_single_event( time() + 30, self::CRON );
			}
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
				// error_for() re-checks the article and clears the flag if the work
				// actually finished, so a completed article never shows as failed.
				$why = self::error_for( $id );
				if ( '' === $why ) {
					continue;
				}
				$errors++;
				$items[] = array(
					'id'       => $id,
					'title'    => get_the_title( $id ),
					'step'     => 'error',
					'error'    => $why,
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

	/**
	 * The recurring batch step.
	 *
	 * The next run is booked BEFORE the work starts, not after. Generating a
	 * video can outlive the request (PHP timeout, memory, a fatal), and when the
	 * follow-up was only scheduled afterwards a single dead request broke the
	 * chain for good: the posts stayed queued and nothing ever ticked them again.
	 * Booking first means the worst case is one wasted pass, never a stuck queue.
	 */
	public function cron_tick() {
		if ( ! wp_next_scheduled( self::CRON ) && $this->has_pending_work() ) {
			wp_schedule_single_event( time() + 60, self::CRON );
		}
		$p = $this->tick();
		$this->sync_next_tick( (int) $p['remaining'] > 0 );
	}

	/**
	 * Keep the scheduled tick in step with whether work remains: book one when
	 * there is work and none is pending, drop it when the queue is empty.
	 *
	 * @param bool $work_remains Whether the batch still has anything to do.
	 */
	private function sync_next_tick( $work_remains ) {
		$next = wp_next_scheduled( self::CRON );
		if ( $work_remains ) {
			if ( ! $next ) {
				wp_schedule_single_event( time() + 60, self::CRON );
			}
			update_option( self::PROGRESS_AT, time(), false );
			return;
		}
		if ( $next ) {
			wp_unschedule_event( $next, self::CRON );
		}
		delete_option( self::PROGRESS_AT );
	}

	/** @return bool Whether any queued post still has work left (errors excluded). */
	public function has_pending_work() {
		foreach ( $this->queued_ids() as $id ) {
			if ( 'error' !== get_post_meta( $id, self::META, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Watchdog: if posts are queued but nothing is scheduled to process them, the
	 * chain died somewhere. Start it again. Cheap to call often — it only looks
	 * at the scheduler and the queue, and does nothing in the normal case.
	 */
	public function rearm_if_stalled() {
		if ( wp_next_scheduled( self::CRON ) ) {
			return;
		}
		if ( get_option( self::LIMIT_FLAG, 0 ) ) {
			return; // Deliberately halted for the month, not stalled.
		}
		if ( ! $this->has_pending_work() ) {
			return;
		}
		wp_schedule_single_event( time() + 30, self::CRON );
	}

	/**
	 * How long a queued batch has gone without progress, in seconds, or 0 when
	 * there is no batch. Used by the Articles page to say so out loud.
	 *
	 * @return int
	 */
	public static function stalled_for() {
		$since = (int) get_option( self::PROGRESS_AT, 0 );
		return $since ? max( 0, time() - $since ) : 0;
	}

	/**
	 * A dismissible warning on every Historification screen when articles have
	 * stopped with a problem, so a failure is never something you have to go
	 * looking for.
	 */
	public function failure_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$on_ours = $screen && (
			false !== strpos( (string) $screen->id, 'historification' )
			|| in_array( $screen->post_type, Historification_CPT::supported_types(), true )
		);
		if ( ! $on_ours || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$ids = self::failed_ids();
		if ( ! $ids ) {
			return;
		}
		$url = admin_url( 'admin.php?page=' . Historification_Articles::PAGE_SLUG );
		printf(
			'<div class="notice notice-warning is-dismissible"><p><strong>%s</strong> %s</p></div>',
			esc_html( sprintf(
				/* translators: %d: number of articles that failed */
				_n( '%d article stopped with a problem.', '%d articles stopped with a problem.', count( $ids ), 'historification' ),
				count( $ids )
			) ),
			wp_kses(
				sprintf(
					/* translators: %s: link to the Articles page */
					__( 'Nothing is lost — open <a href="%s">Articles</a> to see what happened and press “Try again”.', 'historification' ),
					esc_url( $url )
				),
				array( 'a' => array( 'href' => array() ) )
			)
		);
	}

	/**
	 * Email the site owner when articles have failed, at most once a day and
	 * only when the set of failures has changed — so a problem reaches them even
	 * if they never open wp-admin, without becoming a daily nag.
	 */
	public function maybe_email_failures() {
		if ( '0' === get_option( HISTORIFICATION_OPT_ERROR_EMAILS, '1' ) ) {
			return;
		}
		$ids = self::failed_ids();
		if ( ! $ids ) {
			delete_option( self::NOTIFIED );
			return;
		}
		sort( $ids );
		$signature = md5( implode( ',', $ids ) );
		$last      = (array) get_option( self::NOTIFIED, array() );
		if ( isset( $last['sig'] ) && $last['sig'] === $signature ) {
			return; // Same failures as last time — already reported.
		}

		$lines = array();
		foreach ( array_slice( $ids, 0, 20 ) as $id ) {
			$lines[] = sprintf( '- %s: %s', get_the_title( $id ), self::error_for( $id ) );
		}
		$body = sprintf(
			/* translators: 1: number of articles, 2: site name, 3: list of articles, 4: Articles page URL */
			__( "%1\$d of your Historification articles stopped before they were finished on %2\$s.

%3\$s

Nothing is lost. Open the Articles page and press \"Try again\" on each one:
%4\$s

You can turn these emails off in Historification > Settings > Features.", 'historification' ),
			count( $ids ),
			get_bloginfo( 'name' ),
			implode( "\n", $lines ),
			admin_url( 'admin.php?page=' . Historification_Articles::PAGE_SLUG )
		);
		wp_mail(
			get_option( 'admin_email' ),
			sprintf(
				/* translators: %s: site name */
				__( 'Historification: some articles need your attention on %s', 'historification' ),
				get_bloginfo( 'name' )
			),
			$body
		);
		update_option( self::NOTIFIED, array( 'sig' => $signature, 'at' => time() ), false );
	}

	/**
	 * The problem to show for one article, or '' when there is nothing to show.
	 *
	 * A recorded failure is only believed when the thing it was producing is
	 * still missing. Generation jobs that look hung (a slow video, a timed-out
	 * request) frequently finish moments later, and the old flag was written
	 * once and never revisited — so a complete, published article could carry a
	 * scary red failure for ever. Checking the article's real state makes the
	 * warning trustworthy, which is the only thing that makes it worth showing.
	 *
	 * Stale flags are cleared as they are found, so the state heals itself
	 * wherever anyone looks.
	 */
	public static function error_for( $post_id ) {
		if ( 'error' !== get_post_meta( $post_id, self::META, true ) ) {
			return '';
		}
		if ( Historification_CPT::is_ready( $post_id ) ) {
			self::clear_error( $post_id );
			return '';
		}
		$msg = (string) get_post_meta( $post_id, self::ERR_META, true );
		return $msg ? $msg : __( 'Something went wrong while building this article.', 'historification' );
	}

	/**
	 * Drop a failure record. Used when the work turned out to have finished, and
	 * when the owner asks to try again.
	 */
	public static function clear_error( $post_id ) {
		delete_post_meta( $post_id, self::ERR_META );
		delete_post_meta( $post_id, self::META );
	}

	/**
	 * Articles that really are unfinished and really did stop, newest first.
	 * Everything that reports a problem — the row badge, the admin notice and
	 * the email — counts from this one list, so they can never disagree.
	 *
	 * @return int[]
	 */
	public static function failed_ids() {
		$ids = get_posts( array(
			'post_type'        => Historification_CPT::supported_types(),
			'post_status'      => array( 'draft', 'pending', 'future', 'private', 'publish' ),
			'meta_key'         => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'       => 'error', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			'fields'           => 'ids',
			'numberposts'      => -1,
			'no_found_rows'    => true,
			'suppress_filters' => false,
		) );
		$real = array();
		foreach ( (array) $ids as $id ) {
			// error_for() clears anything that has since completed.
			if ( '' !== self::error_for( (int) $id ) ) {
				$real[] = (int) $id;
			}
		}
		return $real;
	}

	/** A nonce-protected "try this article again" link. */
	public static function retry_url( $post_id ) {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=historification_pipeline_retry&post=' . (int) $post_id ),
			'historification_pipeline_retry_' . (int) $post_id
		);
	}

	/**
	 * Retry one failed article: clear the failure and put it back in the queue.
	 * Deliberately manual — an automatic retry of a failing step would keep
	 * charging the client's credits in a loop.
	 */
	public function handle_retry() {
		$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'historification' ) );
		}
		check_admin_referer( 'historification_pipeline_retry_' . $post_id );
		delete_post_meta( $post_id, self::ERR_META );
		delete_post_meta( $post_id, Historification_CPT::META_ACTIVE_JOBS );
		update_post_meta( $post_id, self::META, 'queued' );
		update_option( self::PROGRESS_AT, time(), false );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_single_event( time() + 15, self::CRON );
		}
		wp_safe_redirect( add_query_arg(
			'hsf_retried', 1,
			admin_url( 'admin.php?page=' . Historification_Articles::PAGE_SLUG )
		) );
		exit;
	}

	/**
	 * "Resume" on the Articles page: run a tick now and make sure the chain is
	 * armed again. Safe to press at any time — queued posts are picked up where
	 * they stopped, and anything already finished is skipped.
	 */
	public function handle_resume() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'historification' ) );
		}
		check_admin_referer( 'historification_pipeline_resume' );
		delete_option( self::LIMIT_FLAG );
		$p = $this->tick();
		$this->sync_next_tick( (int) $p['remaining'] > 0 );
		wp_safe_redirect( add_query_arg(
			'hsf_resumed', 1,
			admin_url( 'admin.php?page=' . Historification_Articles::PAGE_SLUG )
		) );
		exit;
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
