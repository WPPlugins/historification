<?php
/**
 * AJAX generation handlers: article (sync), carousel + narrated video (async),
 * and the shared job poller.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Generate {

	/** @var Historification_Api_Client */
	private $api;

	public function __construct( Historification_Api_Client $api ) {
		$this->api = $api;
		add_action( 'wp_ajax_historification_generate_article', array( $this, 'ajax_article' ) );
		add_action( 'wp_ajax_historification_generate_carousel', array( $this, 'ajax_carousel' ) );
		add_action( 'wp_ajax_historification_generate_video', array( $this, 'ajax_video' ) );
		add_action( 'wp_ajax_historification_poll_job', array( $this, 'ajax_poll' ) );
		add_action( 'wp_ajax_historification_get_log', array( $this, 'ajax_get_log' ) );
		add_action( 'wp_ajax_historification_archive_image', array( $this, 'ajax_archive_image' ) );
		add_action( 'wp_ajax_historification_regen_image', array( $this, 'ajax_regen_image' ) );
		add_action( 'wp_ajax_historification_cancel_job', array( $this, 'ajax_cancel_job' ) );
		add_action( 'wp_ajax_historification_restore_image', array( $this, 'ajax_restore_image' ) );
		add_action( 'wp_ajax_historification_video_voices', array( $this, 'ajax_video_voices' ) );
		add_action( 'wp_ajax_historification_save_video_cfg', array( $this, 'ajax_save_video_cfg' ) );
		add_action( 'wp_ajax_historification_restore_video', array( $this, 'ajax_restore_video' ) );
		add_action( 'wp_ajax_historification_save_article_prefs', array( $this, 'ajax_save_article_prefs' ) );
	}

	/**
	 * Persist the article-generation toggles (real photos, references) the moment
	 * the user flips one, so the chosen state becomes the default for ALL future
	 * articles. The switches are per-article controls but "sticky" across articles;
	 * they live in global site options.
	 */
	public function ajax_save_article_prefs() {
		$this->guard(); // nonce + edit_post capability
		if ( isset( $_POST['with_images'] ) ) {
			update_option( HISTORIFICATION_OPT_ARTICLE_IMAGES,
				'1' === sanitize_text_field( wp_unslash( $_POST['with_images'] ) ) ? '1' : '0' );
		}
		if ( isset( $_POST['with_references'] ) ) {
			update_option( HISTORIFICATION_OPT_ARTICLE_REFERENCES,
				'1' === sanitize_text_field( wp_unslash( $_POST['with_references'] ) ) ? '1' : '0' );
		}
		wp_send_json_success();
	}

	/**
	 * Archive the current narrated video (with its script + timestamp) before a
	 * new one replaces it — paid media is never discarded.
	 *
	 * @param int    $post_id Post id.
	 * @param string $new_url The incoming video URL.
	 */
	private function archive_previous_video( $post_id, $new_url ) {
		$old = (string) get_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, true );
		if ( '' === $old || $old === $new_url ) {
			return;
		}
		$segments = get_post_meta( $post_id, Historification_CPT::META_VIDEO_SEGMENTS, true );
		$archived = get_post_meta( $post_id, Historification_CPT::META_VIDEO_ARCHIVED, true );
		$archived = is_array( $archived ) ? $archived : array();
		$archived[] = array(
			'url'         => $old,
			'segments'    => is_array( $segments ) ? $segments : array(),
			'archived_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( count( $archived ) > 50 ) {
			$archived = array_slice( $archived, -50 );
		}
		update_post_meta( $post_id, Historification_CPT::META_VIDEO_ARCHIVED, $archived );
		Historification_CPT::log( $post_id, 'video', __( 'Previous video archived before regeneration (kept for re-use).', 'historification' ) );
	}

	/**
	 * Restore an archived narrated video as the current one (the current video,
	 * if any, is archived first so nothing is lost).
	 */
	public function ajax_restore_video() {
		$post_id  = $this->guard();
		$index    = isset( $_POST['index'] ) ? absint( $_POST['index'] ) : -1;
		$archived = get_post_meta( $post_id, Historification_CPT::META_VIDEO_ARCHIVED, true );
		$archived = is_array( $archived ) ? $archived : array();
		if ( ! isset( $archived[ $index ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Archived video not found.', 'historification' ) ) );
		}
		$rec = $archived[ $index ];
		unset( $archived[ $index ] );
		$archived = array_values( $archived );

		// Archive the current video (if different) so it stays available.
		$cur = (string) get_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, true );
		if ( '' !== $cur && $cur !== $rec['url'] ) {
			$cur_seg    = get_post_meta( $post_id, Historification_CPT::META_VIDEO_SEGMENTS, true );
			$archived[] = array(
				'url'         => $cur,
				'segments'    => is_array( $cur_seg ) ? $cur_seg : array(),
				'archived_at' => gmdate( 'Y-m-d H:i:s' ),
			);
		}
		update_post_meta( $post_id, Historification_CPT::META_VIDEO_ARCHIVED, $archived );
		update_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, esc_url_raw( $rec['url'] ) );
		update_post_meta( $post_id, Historification_CPT::META_VIDEO_SEGMENTS, isset( $rec['segments'] ) ? (array) $rec['segments'] : array() );
		Historification_CPT::log( $post_id, 'video', sprintf(
			/* translators: %s: archived timestamp */
			__( 'Restored an archived video (originally archived %s UTC).', 'historification' ),
			isset( $rec['archived_at'] ) ? $rec['archived_at'] : '?'
		) );
		Historification_Media::schedule_import( $post_id );
		wp_send_json_success( array( 'restored' => true ) );
	}

	/** Voice options + sample clips (for the Video settings panel). */
	public function ajax_video_voices() {
		$this->guard();
		$result = $this->api->request( 'GET', '/v1/wizard/voices', null, array( 'timeout' => 60 ) );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		wp_send_json_success( $result );
	}

	/** Persist the narrated-video settings used at generation time. */
	public function ajax_save_video_cfg() {
		$post_id = $this->guard();
		$cfg     = get_option( HISTORIFICATION_OPT_VIDEO_CFG, array() );
		$cfg     = is_array( $cfg ) ? $cfg : array();

		if ( isset( $_POST['voice'] ) ) {
			$cfg['voice'] = sanitize_key( wp_unslash( $_POST['voice'] ) );
		}
		if ( isset( $_POST['format'] ) ) {
			$cfg['format'] = ( 'square' === sanitize_text_field( wp_unslash( $_POST['format'] ) ) ) ? 'square' : 'vertical';
		}
		if ( isset( $_POST['script_len'] ) ) {
			$len = sanitize_key( wp_unslash( $_POST['script_len'] ) );
			$cfg['script_len'] = in_array( $len, array( 'short', 'medium', 'long' ), true ) ? $len : 'medium';
		}
		if ( isset( $_POST['caption_style'] ) ) {
			$cfg['caption_style'] = ( 'minimal' === sanitize_text_field( wp_unslash( $_POST['caption_style'] ) ) ) ? 'minimal' : 'tiktok';
		}
		if ( isset( $_POST['speed'] ) ) {
			$speed = (float) wp_unslash( $_POST['speed'] );
			// Engine speeds the final cut with ffmpeg atempo; keep within a safe range.
			$cfg['speed'] = max( 0.5, min( 2.0, $speed ) );
		}
		$cfg['captions'] = ! empty( $_POST['captions'] );

		update_option( HISTORIFICATION_OPT_VIDEO_CFG, $cfg );
		Historification_CPT::log( $post_id, 'video', sprintf(
			/* translators: 1: voice, 2: format */
			__( 'Video settings saved — voice: %1$s, format: %2$s.', 'historification' ),
			isset( $cfg['voice'] ) ? $cfg['voice'] : 'onyx',
			isset( $cfg['format'] ) ? $cfg['format'] : 'vertical'
		) );
		wp_send_json_success( array( 'cfg' => $cfg ) );
	}

	/**
	 * Restore an archived image into a chosen EMPTY slot (image + its prompt
	 * and punchline travel together). Removes the record from the archive.
	 */
	public function ajax_restore_image() {
		$post_id = $this->guard();
		$index   = isset( $_POST['index'] ) ? absint( $_POST['index'] ) : -1;
		$slot    = isset( $_POST['slot'] ) ? absint( $_POST['slot'] ) : -1;

		$archived = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_ARCHIVED, true );
		$archived = is_array( $archived ) ? $archived : array();
		if ( ! isset( $archived[ $index ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Archived image not found.', 'historification' ) ) );
		}
		if ( $slot < 0 || $slot > 9 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid slot.', 'historification' ) ) );
		}

		$images = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		$images = is_array( $images ) ? $images : array();
		if ( isset( $images[ $slot ] ) && '' !== (string) $images[ $slot ] ) {
			wp_send_json_error( array( 'message' => __( 'That slot is no longer empty — refresh the page.', 'historification' ) ) );
		}
		while ( count( $images ) <= $slot ) {
			$images[] = '';
		}

		$rec = $archived[ $index ];
		$images[ $slot ] = (string) $rec['url'];
		update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, $images );

		// The archived prompt + punchline belong to the image — bring them back.
		foreach ( array( 'prompt' => Historification_CPT::META_CAROUSEL_PROMPTS,
						'punchline' => Historification_CPT::META_CAROUSEL_PUNCHLINES ) as $field => $meta_key ) {
			if ( ! isset( $rec[ $field ] ) || '' === (string) $rec[ $field ] ) {
				continue;
			}
			$list = get_post_meta( $post_id, $meta_key, true );
			$list = is_array( $list ) ? $list : array();
			while ( count( $list ) <= $slot ) {
				$list[] = '';
			}
			$list[ $slot ] = (string) $rec[ $field ];
			update_post_meta( $post_id, $meta_key, $list );
		}

		unset( $archived[ $index ] );
		update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_ARCHIVED, array_values( $archived ) );

		Historification_CPT::log( $post_id, 'carousel', sprintf(
			'Slot %d restored from archive (%s, archived %s UTC).',
			$slot + 1,
			basename( (string) wp_parse_url( $rec['url'], PHP_URL_PATH ) ),
			isset( $rec['archived_at'] ) ? $rec['archived_at'] : '?'
		) );
		Historification_Media::schedule_import( $post_id );
		wp_send_json_success( array( 'slot' => $slot ) );
	}

	/**
	 * Record/clear the active job per kind so a page refresh can resume the
	 * progress display (persistence across reloads).
	 *
	 * @param int        $post_id Post id.
	 * @param string     $kind    carousel|narrated_video|carousel_slot.
	 * @param array|null $data    Job data, or null to clear.
	 */
	private function set_active_job( $post_id, $kind, $data ) {
		$jobs = get_post_meta( $post_id, Historification_CPT::META_ACTIVE_JOBS, true );
		$jobs = is_array( $jobs ) ? $jobs : array();
		if ( null === $data ) {
			unset( $jobs[ $kind ] );
		} else {
			$jobs[ $kind ] = $data;
		}
		update_post_meta( $post_id, Historification_CPT::META_ACTIVE_JOBS, $jobs );
	}

	/**
	 * Archive every live carousel image (used before a full regeneration so
	 * nothing is ever silently replaced).
	 *
	 * @param int $post_id Post id.
	 * @return int Number of images archived.
	 */
	private function archive_all_images( $post_id ) {
		$images = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		$images = is_array( $images ) ? $images : array();
		$live   = array_filter( $images );
		if ( ! $live ) {
			return 0;
		}
		$prompts    = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PROMPTS, true );
		$punchlines = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PUNCHLINES, true );
		$archived   = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_ARCHIVED, true );
		$archived   = is_array( $archived ) ? $archived : array();
		$now        = gmdate( 'Y-m-d H:i:s' );
		foreach ( $images as $slot => $url ) {
			if ( '' === (string) $url ) {
				continue;
			}
			$archived[] = array(
				'slot'        => $slot,
				'url'         => (string) $url,
				'prompt'      => is_array( $prompts ) && isset( $prompts[ $slot ] ) ? (string) $prompts[ $slot ] : '',
				'punchline'   => is_array( $punchlines ) && isset( $punchlines[ $slot ] ) ? (string) $punchlines[ $slot ] : '',
				'archived_at' => $now,
			);
		}
		update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_ARCHIVED, $archived );
		update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, array() );
		Historification_CPT::log( $post_id, 'carousel', sprintf(
			'%d image(s) archived ahead of full regeneration.', count( $live )
		) );
		return count( $live );
	}

	/**
	 * Reconcile job reality with what the post knows. Called on editor load:
	 * any job that was "started" in the log but never resolved (page closed
	 * mid-run, pre-persistence versions, crashed browser) gets one status
	 * lookup, and either (a) a closing log entry explaining the outcome, or
	 * (b) re-tracked as active so the UI resumes showing progress + Stop.
	 *
	 * @param int $post_id Post id.
	 * @return array The (possibly updated) active-jobs map.
	 */
	public function reconcile( $post_id ) {
		$jobs = get_post_meta( $post_id, Historification_CPT::META_ACTIVE_JOBS, true );
		$jobs = is_array( $jobs ) ? $jobs : array();
		if ( ! $this->api->is_configured() ) {
			return $jobs;
		}

		$kinds = array(
			'carousel'       => Historification_CPT::META_CAROUSEL_JOB,
			'narrated_video' => Historification_CPT::META_VIDEO_JOB,
		);
		$changed = false;

		foreach ( $kinds as $kind => $meta_key ) {
			if ( isset( $jobs[ $kind ] ) ) {
				continue; // tracked — the UI resumes it already.
			}
			$job_id = (string) get_post_meta( $post_id, $meta_key, true );
			if ( '' === $job_id ) {
				continue;
			}
			$component = ( 'narrated_video' === $kind ) ? 'video' : 'carousel';

			// Unresolved = the log has this job's "started" entry but nothing after it.
			$started = false;
			$resolved = false;
			foreach ( Historification_CPT::get_log( $post_id, $component ) as $entry ) {
				if ( false === strpos( $entry['m'], $job_id ) ) {
					continue;
				}
				if ( false === strpos( $entry['m'], 'started' ) ) {
					$resolved = true;
					break;
				}
				$started = true;
			}
			if ( $resolved || ! $started ) {
				continue;
			}

			$job = $this->api->get_job( $job_id );
			if ( is_wp_error( $job ) ) {
				continue; // backend unreachable — try again next load.
			}
			$status = isset( $job['status'] ) ? $job['status'] : 'pending';
			if ( 'succeeded' === $status ) {
				// Apply the finished result even though no editor was watching.
				$this->apply_result( $post_id, $kind, is_array( $job['result'] ?? null ) ? $job['result'] : array() );
				Historification_CPT::log( $post_id, $component, sprintf(
					'Job %s finished while no editor was open — result applied now.', $job_id
				) );
			} elseif ( 'failed' === $status ) {
				Historification_CPT::log( $post_id, $component, sprintf(
					'Job %s ended: FAILED (%s) %s — recorded during reconciliation.',
					$job_id,
					isset( $job['error_code'] ) ? $job['error_code'] : 'unknown',
					isset( $job['error_message'] ) ? $job['error_message'] : ''
				) );
			} else {
				// Still running — re-track it so the UI shows progress + Stop.
				$jobs[ $kind ] = array(
					'job_id'     => $job_id,
					'started_at' => gmdate( 'Y-m-d H:i:s' ),
					'recovered'  => 1,
				);
				$changed = true;
				Historification_CPT::log( $post_id, $component, sprintf(
					'Reconnected to job %s — still running.', $job_id
				) );
			}
		}

		if ( $changed ) {
			update_post_meta( $post_id, Historification_CPT::META_ACTIVE_JOBS, $jobs );
		}
		return $jobs;
	}

	/**
	 * Cancel an in-flight generation job (user pressed Stop).
	 */
	public function ajax_cancel_job() {
		$post_id = $this->guard();
		$job_id  = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		$kind    = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : 'job';
		if ( '' === $job_id ) {
			wp_send_json_error( array( 'message' => __( 'Something went wrong. Please refresh the page and try again.', 'historification' ) ) );
		}
		$result = $this->api->cancel_job( $job_id );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		$component = ( 'narrated_video' === $kind ) ? 'video' : ( 'carousel_slot' === $kind ? 'carousel' : $kind );
		if ( in_array( $component, array( 'article', 'carousel', 'video' ), true ) ) {
			Historification_CPT::log( $post_id, $component, sprintf( 'STOPPED by user — job %s cancelled.', $job_id ) );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Validate nonce + capability, return the post id or die with a JSON error.
	 *
	 * @return int
	 */
	private function guard() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
		return $post_id;
	}

	/**
	 * Convert a WP_Error into a JSON error response.
	 *
	 * @param WP_Error $err Error.
	 */
	private function fail( WP_Error $err ) {
		wp_send_json_error( array(
			'code'    => $err->get_error_code(),
			'message' => self::friendly_error( $err->get_error_code(), $err->get_error_message() ),
		) );
	}

	/**
	 * Turn a backend/provider error code into a short, user-friendly message.
	 * The raw string is logged separately; this is only for on-screen display.
	 *
	 * @param string $code Stable error code from the backend.
	 * @param string $raw  Raw provider message (fallback / pattern match).
	 * @return string
	 */
	public static function friendly_error( $code, $raw = '', $plain = false ) {
		$messages = array(
			'insufficient_quota'   => __( 'Content generation is temporarily unavailable on our side. Please try again later, or contact support if this continues.', 'historification' ),
			'rate_limited'         => __( 'Too many requests right now. Wait a minute and try again.', 'historification' ),
			'rate_limit_exceeded'  => __( 'You’ve reached your plan’s monthly limit — it resets at the start of next month. Raise the plan for a higher allowance.', 'historification' ),
			'provider_auth'        => __( 'Content generation is temporarily unavailable on our side. Please try again later, or contact support if this continues.', 'historification' ),
			'content_policy'       => __( 'The request was blocked by the AI provider’s content policy. Adjust the article or prompts and try again.', 'historification' ),
			'provider_unavailable' => __( 'The AI provider is temporarily unavailable. Please try again shortly.', 'historification' ),
			'account_disabled'     => __( 'This account is disabled. Please contact support.', 'historification' ),
			'cancelled'            => __( 'Cancelled.', 'historification' ),
		);
		if ( isset( $messages[ $code ] ) ) {
			return $messages[ $code ];
		}
		// Fall back to pattern-matching the raw string for older backends that
		// only send the generic "job_failed" code.
		$raw_l = strtolower( (string) $raw );
		if ( false !== strpos( $raw_l, 'insufficient_quota' ) || false !== strpos( $raw_l, 'exceeded your current quota' ) ) {
			return $messages['insufficient_quota'];
		}
		if ( false !== strpos( $raw_l, 'this month' ) ) { // "You have used X/Y ... this month."
			return $messages['rate_limit_exceeded'];
		}
		if ( false !== strpos( $raw_l, 'rate limit' ) || false !== strpos( $raw_l, 'ratelimit' ) || false !== strpos( $raw_l, '429' ) ) {
			return $messages['rate_limited'];
		}
		if ( false !== strpos( $raw_l, 'content_policy' ) || false !== strpos( $raw_l, 'content policy' ) || false !== strpos( $raw_l, 'safety system' ) ) {
			return $messages['content_policy'];
		}
		return $plain
			? __( 'Something went wrong during generation. Please try again.', 'historification' )
			: __( 'Something went wrong during generation. Open the activity log for details, then try again.', 'historification' );
	}

	/** Default article-body writing instructions (the editable part of the prompt). */
	const DEFAULT_ARTICLE_PROMPT = "Write a comprehensive, educational, and engaging article based on the editor's brief.\n\nRequirements:\n- Write 1200-2500 words of well-structured HTML content\n- Use <h2> and <h3> for section headings (NOT <h1>)\n- Section headings must be the topic itself, with NO label prefix. Never begin a heading with words like 'Introduction:', 'Anecdote:', 'Conclusion:', 'Overview:' or 'Background:' — write the subject directly (e.g. 'Historical Emergence of Aboriginal Art', not 'Introduction: ...')\n- Use <p> for paragraphs, <ul>/<ol> for lists where appropriate\n- Include concrete facts, specific detail, and genuine insight\n- Weave in 2-3 vivid anecdotes (real names, dates, places) and practical tips relevant to the niche's enthusiasts\n- Write authoritatively but accessibly; avoid generic filler\n- SEO-friendly: naturally incorporate relevant keywords\n- Stay tightly focused on the single subject in the headline; do NOT broaden into a survey that jumps between multiple countries, people or decades unless the headline explicitly calls for that scope\n- Do NOT include the article title inside the content (rendered separately)\n- End with a brief conclusion";

	/** Seed the editable article prompt on install (idempotent). */
	public static function seed_article_prompt() {
		if ( false === get_option( HISTORIFICATION_OPT_ARTICLE_PROMPT, false ) ) {
			add_option( HISTORIFICATION_OPT_ARTICLE_PROMPT, self::DEFAULT_ARTICLE_PROMPT );
		}
	}

	/** Current article-body instructions (saved value, or default). */
	public static function article_prompt() {
		$p = get_option( HISTORIFICATION_OPT_ARTICLE_PROMPT, '' );
		$p = is_string( $p ) ? trim( $p ) : '';
		return '' !== $p ? $p : self::DEFAULT_ARTICLE_PROMPT;
	}

	public function ajax_article() {
		$post_id = $this->guard();
		$topic   = isset( $_POST['topic'] ) ? sanitize_text_field( wp_unslash( $_POST['topic'] ) ) : '';
		if ( '' === $topic ) {
			wp_send_json_error( array( 'message' => __( 'Enter a topic first.', 'historification' ) ) );
		}
		// The per-article switches double as the site default for future articles —
		// persist whatever the user chose (null = leave the option unchanged).
		$with_images = $with_references = null;
		if ( isset( $_POST['with_images'] ) ) {
			$with_images = '1' === sanitize_text_field( wp_unslash( $_POST['with_images'] ) );
			update_option( HISTORIFICATION_OPT_ARTICLE_IMAGES, $with_images ? '1' : '0' );
		}
		if ( isset( $_POST['with_references'] ) ) {
			$with_references = '1' === sanitize_text_field( wp_unslash( $_POST['with_references'] ) );
			update_option( HISTORIFICATION_OPT_ARTICLE_REFERENCES, $with_references ? '1' : '0' );
		}
		$result = $this->generate_body( $post_id, $topic, $with_images, $with_references );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		wp_send_json_success( array( 'reload' => true ) );
	}

	/**
	 * Write an article body into the post. Headless-friendly: returns true|WP_Error
	 * with NO HTTP response, so both the editor AJAX handler and the batch pipeline
	 * share it. A blank $topic is derived from the idea brief or the post title; a
	 * null toggle falls back to the site option default.
	 *
	 * @param int       $post_id         Post id.
	 * @param string    $topic           Editorial brief.
	 * @param bool|null $with_images     Override, or null for the site default.
	 * @param bool|null $with_references Override, or null for the site default.
	 * @return true|WP_Error
	 */
	public function generate_body( $post_id, $topic = '', $with_images = null, $with_references = null ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'gone', __( 'Post not found.', 'historification' ) );
		}
		if ( '' === trim( (string) $topic ) ) {
			$brief = (string) get_post_meta( $post_id, Historification_Ideas::META_BRIEF, true );
			$topic = '' !== trim( $brief ) ? $brief : (string) $post->post_title;
		}
		if ( '' === trim( (string) $topic ) ) {
			return new WP_Error( 'no_topic', __( 'No topic or title to write from.', 'historification' ) );
		}

		// The post's current headline is the main reference for the content — the
		// "Auto Draft" placeholder isn't a real title, so it isn't sent.
		$existing_title  = trim( (string) $post->post_title );
		$ref_title       = ( '' === $existing_title || 'Auto Draft' === $existing_title ) ? '' : $existing_title;
		$with_images     = is_null( $with_images ) ? ( '1' === get_option( HISTORIFICATION_OPT_ARTICLE_IMAGES, '1' ) ) : (bool) $with_images;
		$with_references = is_null( $with_references ) ? ( '1' === get_option( HISTORIFICATION_OPT_ARTICLE_REFERENCES, '1' ) ) : (bool) $with_references;
		// Rewriting an article that already has a body is a REGENERATION — it must
		// not count against the monthly articles quota (only new articles do).
		$is_regeneration = '' !== trim( (string) $post->post_content );

		Historification_CPT::log( $post_id, 'article', sprintf( 'Generation requested — title: "%s", brief: "%s"%s', $ref_title, $topic, $is_regeneration ? ' (regeneration)' : '' ) );
		$result = $this->api->generate_article( $topic, self::article_prompt(), $ref_title, $with_images, $with_references, $is_regeneration );
		if ( is_wp_error( $result ) ) {
			Historification_CPT::log( $post_id, 'article', sprintf( 'FAILED (%s): %s', $result->get_error_code(), $result->get_error_message() ) );
			return $result;
		}
		$words = str_word_count( wp_strip_all_tags( isset( $result['html'] ) ? $result['html'] : '' ) );
		Historification_CPT::log( $post_id, 'article', sprintf( 'Done — "%s" (%d words, category: %s)',
			isset( $result['title'] ) ? $result['title'] : '?', $words,
			! empty( $result['category'] ) ? $result['category'] : 'none' ) );

		// Keep the idea's headline if this draft came from a generated idea;
		// otherwise use the AI-written title. Either way the body/excerpt are
		// the freshly generated ones.
		$from_idea      = '' !== (string) get_post_meta( $post_id, Historification_Ideas::META_BRIEF, true );
		$keep_title     = $from_idea && '' !== $existing_title;
		$new_title      = $keep_title ? $existing_title : ( isset( $result['title'] ) ? $result['title'] : $existing_title );

		// Insert real stamp images (Wikimedia Commons) the engine matched, near
		// the passages that mention them — and always log the outcome so an
		// image-free article is never a silent mystery.
		$body = isset( $result['html'] ) ? (string) $result['html'] : '';
		if ( $with_images ) {
			$found    = ! empty( $result['images'] ) && is_array( $result['images'] ) ? $result['images'] : array();
			$proposed = isset( $result['images_proposed'] ) ? (int) $result['images_proposed'] : count( $found );
			if ( ! empty( $found ) ) {
				$body = $this->insert_article_images( $post_id, $body, $found );
			} elseif ( 0 === $proposed ) {
				Historification_CPT::log( $post_id, 'article', __( 'Real photos: no specific, identifiable subjects were found in the article to illustrate.', 'historification' ) );
			} else {
				Historification_CPT::log( $post_id, 'article', sprintf(
					/* translators: %d: number of stamps identified */
					__( 'Real photos: %d subject(s) identified, but none had a free-to-use photo on Wikimedia Commons — nothing inserted.', 'historification' ),
					$proposed
				) );
			}
		} else {
			Historification_CPT::log( $post_id, 'article', __( 'Real photos: skipped (switched off for this article).', 'historification' ) );
		}

		Historification_CPT::log( $post_id, 'article', $with_references
			? __( 'References: on — citations added where the model could cite a real source.', 'historification' )
			: __( 'References: skipped (switched off for this article).', 'historification' ) );

		// Persist into the article (WordPress is the source of truth).
		wp_update_post( array(
			'ID'           => $post_id,
			'post_title'   => $new_title,
			'post_content' => wp_kses_post( $body ),
			'post_excerpt' => isset( $result['excerpt'] ) ? sanitize_textarea_field( $result['excerpt'] ) : '',
		) );
		// The idea is now a full article — drop the brief marker.
		delete_post_meta( $post_id, Historification_Ideas::META_BRIEF );
		// The article body was generated by Historification — mark its origin so
		// automation can target it (and ignore posts written by other means).
		Historification_CPT::mark_generated( $post_id );
		// Assign the next free publication slot (plan-based daily schedule).
		Historification_Schedule::ensure_scheduled( $post_id );
		$this->apply_taxonomies( $post_id, $result );

		return true;
	}

	/**
	 * Mirror the backend's taxonomy suggestions onto the post: category
	 * (find-or-create), tags, and the site's country taxonomy when present.
	 *
	 * @param int   $post_id Post id.
	 * @param array $result  Backend article response.
	 */
	private function apply_taxonomies( $post_id, array $result ) {
		$category = isset( $result['category'] ) ? sanitize_text_field( $result['category'] ) : '';
		if ( '' !== $category ) {
			$term = get_term_by( 'name', $category, 'category' );
			if ( ! $term ) {
				$created = wp_insert_term( $category, 'category' );
				$term_id = ! is_wp_error( $created ) ? (int) $created['term_id'] : 0;
			} else {
				$term_id = (int) $term->term_id;
			}
			if ( $term_id ) {
				wp_set_post_categories( $post_id, array( $term_id ) );
			}
		}

		$tags = isset( $result['tags'] ) ? array_filter( array_map( 'sanitize_text_field', (array) $result['tags'] ) ) : array();
		if ( $tags ) {
			wp_set_post_tags( $post_id, $tags, false );
		}

		// Site-specific country taxonomy (e.g. the obelisk theme registers 'country').
		$countries = isset( $result['countries'] ) ? array_filter( array_map( 'sanitize_text_field', (array) $result['countries'] ) ) : array();
		if ( $countries && taxonomy_exists( 'country' ) ) {
			wp_set_object_terms( $post_id, $countries, 'country', false );
		}
	}

	public function ajax_carousel() {
		$post_id = $this->guard();
		$result  = $this->start_carousel( $post_id );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		wp_send_json_success( array( 'job_id' => $result['job_id'], 'kind' => 'carousel' ) );
	}

	/**
	 * Start a full (10-image) carousel generation job for a post. Shared by the
	 * editor AJAX handler and the auto-generation bot. Archives any current
	 * images first (nothing is silently replaced), records the job + active-job
	 * state so reconcile/poll can land the result.
	 *
	 * @param int $post_id Post id.
	 * @return array|WP_Error {job_id} on success.
	 */
	public function start_carousel( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || '' === trim( (string) $post->post_content ) ) {
			return new WP_Error( 'no_article', __( 'Generate and save the article body first.', 'historification' ) );
		}

		$result = $this->api->generate_carousel( $post->post_title, $post->post_content, 10 );
		if ( is_wp_error( $result ) ) {
			Historification_CPT::log( $post_id, 'carousel', sprintf( 'FAILED to start (%s): %s', $result->get_error_code(), $result->get_error_message() ) );
			return $result;
		}
		// Never silently replace media: everything current goes to the archive.
		$this->archive_all_images( $post_id );
		Historification_CPT::log( $post_id, 'carousel', sprintf( 'Job %s started (10 images requested)', $result['job_id'] ) );
		update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_JOB, sanitize_text_field( $result['job_id'] ) );
		$this->set_active_job( $post_id, 'carousel', array(
			'job_id'     => sanitize_text_field( $result['job_id'] ),
			'started_at' => gmdate( 'Y-m-d H:i:s' ),
		) );
		return $result;
	}

	public function ajax_video() {
		$post_id = $this->guard();
		$result  = $this->start_video( $post_id );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		wp_send_json_success( array( 'job_id' => $result['job_id'], 'kind' => 'narrated_video' ) );
	}

	/**
	 * Start a narrated-video job from a post's live carousel images, using the
	 * site's saved video settings. Shared by the editor AJAX handler and the
	 * auto-generation bot.
	 *
	 * @param int $post_id Post id.
	 * @return array|WP_Error {job_id} on success.
	 */
	public function start_video( $post_id ) {
		$post   = get_post( $post_id );
		$images = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		// Skip archived (empty) slots — the video uses the live images only.
		$images = is_array( $images ) ? array_values( array_filter( $images ) ) : array();
		if ( count( $images ) < 1 ) {
			return new WP_Error( 'no_carousel', __( 'Generate the carousel first.', 'historification' ) );
		}

		$cfg = get_option( HISTORIFICATION_OPT_VIDEO_CFG, array() );
		$cfg = is_array( $cfg ) ? $cfg : array();
		// Send this site's editable narration prompt + per-tier word ranges so the
		// backend uses them instead of any built-in default.
		$cfg['script_prompt'] = Historification_Narration::script_prompt();
		$cfg['word_ranges']   = Historification_Narration::ranges();
		$payload = array(
			'title'      => $post ? $post->post_title : '',
			'images'     => array_values( $images ),
			'prompts'    => (array) get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PROMPTS, true ),
			'punchlines' => (array) get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PUNCHLINES, true ),
			'cfg'        => $cfg,
		);
		$result = $this->api->generate_narrated_video( $payload );
		if ( is_wp_error( $result ) ) {
			Historification_CPT::log( $post_id, 'video', sprintf( 'FAILED to start (%s): %s', $result->get_error_code(), $result->get_error_message() ) );
			return $result;
		}
		Historification_CPT::log( $post_id, 'video', sprintf( 'Job %s started (%d slides, voice: %s)',
			$result['job_id'], count( $images ),
			! empty( $payload['cfg']['voice'] ) ? $payload['cfg']['voice'] : 'default' ) );
		update_post_meta( $post_id, Historification_CPT::META_VIDEO_JOB, sanitize_text_field( $result['job_id'] ) );
		$this->set_active_job( $post_id, 'narrated_video', array(
			'job_id'     => sanitize_text_field( $result['job_id'] ),
			'started_at' => gmdate( 'Y-m-d H:i:s' ),
		) );
		return $result;
	}

	/**
	 * Archive one carousel image: record it (with timestamp), empty the slot.
	 */
	public function ajax_archive_image() {
		$post_id = $this->guard();
		$slot    = isset( $_POST['slot'] ) ? absint( $_POST['slot'] ) : -1;

		$images = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		$images = is_array( $images ) ? $images : array();
		if ( $slot < 0 || $slot >= count( $images ) || '' === (string) $images[ $slot ] ) {
			wp_send_json_error( array( 'message' => __( 'Nothing to archive in that slot.', 'historification' ) ) );
		}

		$prompts    = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PROMPTS, true );
		$punchlines = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PUNCHLINES, true );
		$archived   = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_ARCHIVED, true );
		$archived   = is_array( $archived ) ? $archived : array();

		$archived[] = array(
			'slot'        => $slot,
			'url'         => (string) $images[ $slot ],
			'prompt'      => is_array( $prompts ) && isset( $prompts[ $slot ] ) ? (string) $prompts[ $slot ] : '',
			'punchline'   => is_array( $punchlines ) && isset( $punchlines[ $slot ] ) ? (string) $punchlines[ $slot ] : '',
			'archived_at' => gmdate( 'Y-m-d H:i:s' ),
		);
		update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_ARCHIVED, $archived );

		$old_file        = basename( (string) wp_parse_url( $images[ $slot ], PHP_URL_PATH ) );
		$images[ $slot ] = '';
		update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, $images );

		Historification_CPT::log( $post_id, 'carousel', sprintf(
			'Slot %d archived (%s) — slot is now empty and can be regenerated.', $slot + 1, $old_file
		) );
		wp_send_json_success( array( 'slot' => $slot, 'archived_count' => count( $archived ) ) );
	}

	/**
	 * Regenerate one carousel slot, optionally with a user-edited prompt.
	 */
	public function ajax_regen_image() {
		$post_id = $this->guard();
		$slot    = isset( $_POST['slot'] ) ? absint( $_POST['slot'] ) : -1;
		$prompt  = isset( $_POST['prompt'] ) ? sanitize_textarea_field( wp_unslash( $_POST['prompt'] ) ) : '';
		if ( $slot < 0 || $slot > 9 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid slot.', 'historification' ) ) );
		}
		if ( strlen( $prompt ) < 3 ) {
			wp_send_json_error( array( 'message' => __( 'Write a prompt for this image first.', 'historification' ) ) );
		}

		// The edited prompt becomes the slot's prompt of record.
		$prompts = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PROMPTS, true );
		$prompts = is_array( $prompts ) ? $prompts : array();
		$old     = isset( $prompts[ $slot ] ) ? (string) $prompts[ $slot ] : '';
		$prompts[ $slot ] = $prompt;
		update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PROMPTS, $prompts );

		$result = $this->api->generate_carousel_image( $prompt, $slot );
		if ( is_wp_error( $result ) ) {
			Historification_CPT::log( $post_id, 'carousel', sprintf(
				'Slot %d regeneration FAILED to start (%s): %s', $slot + 1, $result->get_error_code(), $result->get_error_message()
			) );
			$this->fail( $result );
		}
		Historification_CPT::log( $post_id, 'carousel', sprintf(
			'Slot %d regeneration job %s started%s — prompt: "%s"',
			$slot + 1, $result['job_id'],
			( $old && $old !== $prompt ) ? ' (prompt edited)' : '',
			$prompt
		) );
		$this->set_active_job( $post_id, 'carousel_slot', array(
			'job_id'     => sanitize_text_field( $result['job_id'] ),
			'slot'       => $slot,
			'started_at' => gmdate( 'Y-m-d H:i:s' ),
		) );
		wp_send_json_success( array( 'job_id' => $result['job_id'], 'kind' => 'carousel_slot', 'slot' => $slot ) );
	}

	/**
	 * Poll a job; on success persist its result to the right meta keys.
	 */
	public function ajax_poll() {
		$post_id = $this->guard();
		$job_id  = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		$kind    = isset( $_POST['kind'] ) ? sanitize_key( wp_unslash( $_POST['kind'] ) ) : '';
		if ( '' === $job_id ) {
			wp_send_json_error( array( 'message' => __( 'Something went wrong. Please refresh the page and try again.', 'historification' ) ) );
		}

		$job = $this->api->get_job( $job_id );
		if ( is_wp_error( $job ) ) {
			$this->fail( $job );
		}

		$status   = isset( $job['status'] ) ? $job['status'] : 'pending';
		$progress = isset( $job['progress'] ) ? (float) $job['progress'] : 0.0;
		$response = array( 'status' => $status, 'progress' => $progress );

		// Terminal → the job is no longer "active" (resume-on-refresh state).
		if ( in_array( $status, array( 'succeeded', 'failed' ), true ) && '' !== $kind ) {
			$this->set_active_job( $post_id, $kind, null );
		}

		if ( 'succeeded' === $status && isset( $job['result'] ) ) {
			$result = $job['result'];
			if ( 'carousel' === $kind ) {
				$images = isset( $result['images'] ) ? array_map( 'esc_url_raw', (array) $result['images'] ) : array();
				update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, $images );
				update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PROMPTS, array_map( 'sanitize_text_field', (array) ( $result['prompts'] ?? array() ) ) );
				update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PUNCHLINES, array_map( 'sanitize_text_field', (array) ( $result['punchlines'] ?? array() ) ) );
				$this->maybe_set_featured_image( $post_id, $images );
				// Surface any per-image failures (e.g. the image model refused a
				// prompt on content-policy grounds) so a short carousel isn't a
				// silent mystery — the empty slots can be regenerated individually.
				$errors = isset( $result['errors'] ) && is_array( $result['errors'] ) ? $result['errors'] : array();
				if ( $errors ) {
					foreach ( $errors as $err ) {
						$slot_no = isset( $err['slot'] ) ? ( (int) $err['slot'] + 1 ) : 0;
						$reason  = isset( $err['error'] ) ? (string) $err['error'] : '';
						Historification_CPT::log( $post_id, 'carousel', sprintf(
							'Slot %d skipped — %s', $slot_no, self::friendly_error( '', $reason )
						) );
					}
					Historification_CPT::log( $post_id, 'carousel', sprintf(
						'Done — %d of %d images ready (%d failed, job %s). Regenerate the empty slot(s) below; tweak the prompt if it was blocked. Importing into the media library…',
						count( $images ), count( $images ) + count( $errors ), count( $errors ), $job_id
					) );
				} else {
					Historification_CPT::log( $post_id, 'carousel', sprintf( 'Done — %d images ready (job %s); importing into the media library…', count( $images ), $job_id ) );
				}
				Historification_Media::schedule_import( $post_id );
				$response['images'] = $images;
				$response['errors'] = $errors;
			} elseif ( 'carousel_slot' === $kind ) {
				$slot = isset( $_POST['slot'] ) ? absint( $_POST['slot'] ) : -1;
				$url  = isset( $result['url'] ) ? esc_url_raw( $result['url'] ) : '';
				if ( $slot >= 0 && $slot <= 9 && $url ) {
					$images = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
					$images = is_array( $images ) ? $images : array();
					while ( count( $images ) <= $slot ) {
						$images[] = '';
					}
					$images[ $slot ] = $url;
					update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, $images );
					Historification_CPT::log( $post_id, 'carousel', sprintf(
						'Slot %d image ready (job %s); importing into the media library…', $slot + 1, $job_id
					) );
					Historification_Media::schedule_import( $post_id );
					$response['slot'] = $slot;
					$response['url']  = $url;
				}
			} elseif ( 'narrated_video' === $kind ) {
				$video_url = isset( $result['video_url'] ) ? esc_url_raw( $result['video_url'] ) : '';
				$this->archive_previous_video( $post_id, $video_url );
				update_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, $video_url );
				update_post_meta( $post_id, Historification_CPT::META_VIDEO_SEGMENTS, (array) ( $result['segments'] ?? array() ) );
				Historification_CPT::log( $post_id, 'video', sprintf( 'Done — video ready, %ss (job %s); importing into the media library…',
					isset( $result['duration'] ) ? $result['duration'] : '?', $job_id ) );
				Historification_Media::schedule_import( $post_id );
				$response['video_url'] = $video_url;
			}
			// Completing the carousel or video may make the article ready — assign
			// its publish slot now (no-op if not ready or already scheduled).
			Historification_Schedule::ensure_scheduled( $post_id );
		} elseif ( 'failed' === $status ) {
			$code = isset( $job['error_code'] ) ? (string) $job['error_code'] : 'job_failed';
			$raw  = isset( $job['error_message'] ) ? (string) $job['error_message'] : '';
			$component = 'narrated_video' === $kind ? 'video' : $kind;
			// Log the raw provider error verbatim (for debugging); show the user a
			// friendly version.
			Historification_CPT::log( $post_id, $component, sprintf( 'FAILED (%s): %s (job %s)', $code, $raw, $job_id ) );
			$response['error_code']    = $code;
			$response['error_message'] = self::friendly_error( $code, $raw );
		}

		wp_send_json_success( $response );
	}

	/**
	 * Return a component's activity log as ready-to-display HTML. Lets the log
	 * modal show entries added after page load (e.g. a job that failed while the
	 * editor was open) instead of the stale page-load snapshot.
	 */
	public function ajax_get_log() {
		$post_id   = $this->guard();
		$component = isset( $_POST['component'] ) ? sanitize_key( wp_unslash( $_POST['component'] ) ) : '';
		$allowed   = array( 'article', 'carousel', 'video' );
		if ( ! in_array( $component, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown component.', 'historification' ) ) );
		}
		$entries = Historification_CPT::get_log( $post_id, $component );
		if ( empty( $entries ) ) {
			wp_send_json_success( array( 'html' => '<p class="description">' . esc_html__( 'No activity yet.', 'historification' ) . '</p>' ) );
		}
		$html = '<ul class="hsf-log-list">';
		foreach ( $entries as $entry ) {
			$is_fail = ( false !== strpos( $entry['m'], 'FAILED' ) );
			$html   .= sprintf(
				'<li class="%1$s"><span class="hsf-log-time">%2$s UTC</span> %3$s</li>',
				$is_fail ? 'is-fail' : '',
				esc_html( $entry['t'] ),
				esc_html( $entry['m'] )
			);
		}
		$html .= '</ul>';
		wp_send_json_success( array( 'html' => $html ) );
	}

	/**
	 * Persist a finished job's result to the post (carousel or narrated video).
	 * Shared by reconcile() so a job that completes while no editor is open is
	 * still applied. (ajax_poll applies inline during live polling.)
	 *
	 * @param int    $post_id Post id.
	 * @param string $kind    carousel|narrated_video.
	 * @param array  $result  Job result.
	 */
	private function apply_result( $post_id, $kind, array $result ) {
		if ( 'carousel' === $kind ) {
			$images = isset( $result['images'] ) ? array_map( 'esc_url_raw', (array) $result['images'] ) : array();
			if ( ! $images ) {
				return;
			}
			update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, $images );
			update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PROMPTS, array_map( 'sanitize_text_field', (array) ( $result['prompts'] ?? array() ) ) );
			update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PUNCHLINES, array_map( 'sanitize_text_field', (array) ( $result['punchlines'] ?? array() ) ) );
			$this->maybe_set_featured_image( $post_id, $images );
			Historification_Media::schedule_import( $post_id );
		} elseif ( 'narrated_video' === $kind ) {
			$video_url = isset( $result['video_url'] ) ? esc_url_raw( $result['video_url'] ) : '';
			if ( '' === $video_url ) {
				return;
			}
			$this->archive_previous_video( $post_id, $video_url );
			update_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, $video_url );
			update_post_meta( $post_id, Historification_CPT::META_VIDEO_SEGMENTS, (array) ( $result['segments'] ?? array() ) );
			Historification_Media::schedule_import( $post_id );
		}
		// Assign a publish slot if this completion made the article ready.
		Historification_Schedule::ensure_scheduled( $post_id );
	}

	/**
	 * How long a job may go WITHOUT ITS PROGRESS MOVING before we treat it as
	 * lost. Judged on movement, not age: a batch queues many jobs and the worker
	 * renders them one at a time, so a job's age includes the time it spent
	 * waiting its turn. Age alone condemned the back half of every large batch
	 * while the backend went on to finish — and charge for — the work.
	 */
	const JOB_STALL_MAX = 3600; // 1 hour without moving, in seconds.

	/** Absolute ceiling, so a genuinely lost job cannot jam the batch for ever. */
	const JOB_MAX_AGE = 21600; // 6 hours, in seconds.

	/** Consecutive failed status checks before a job is given up on. */
	const JOB_MAX_MISSES = 10;

	/**
	 * Poll this post's in-flight carousel/video jobs and land any that finished.
	 * The headless counterpart to the editor's live polling — used by the batch
	 * pipeline so jobs complete with no editor open. Clears the active-job marker
	 * on a terminal (succeeded / failed / timed-out) job.
	 *
	 * @param int $post_id Post id.
	 * @return array Map of kind => reason ('failed'|'timeout') for any job that ended
	 *               badly this pass, so the batch pipeline can stop retrying that post.
	 *               Empty when everything is fine / still running / just finished OK.
	 */
	public function land_active_jobs( $post_id ) {
		$jobs   = get_post_meta( $post_id, Historification_CPT::META_ACTIVE_JOBS, true );
		$jobs   = is_array( $jobs ) ? $jobs : array();
		$failed = array();
		foreach ( array( 'carousel', 'narrated_video' ) as $kind ) {
			if ( empty( $jobs[ $kind ]['job_id'] ) ) {
				continue;
			}
			$component = ( 'narrated_video' === $kind ) ? 'video' : 'carousel';
			$marker    = $jobs[ $kind ];
			// A longer read timeout than the default: this call is often the first
			// to reach the backend after a quiet spell, so it may wait on a cold
			// start. Losing it used to cost us a finished job.
			$job = $this->api->get_job( (string) $marker['job_id'], array( 'timeout' => 45 ) );

			if ( is_wp_error( $job ) ) {
				// We could not ASK. That says nothing about the job, so never fail it
				// on this alone — only after many consecutive misses, and only once
				// it is stale by the rules below.
				$misses = (int) ( $marker['misses'] ?? 0 ) + 1;
				$marker['misses'] = $misses;
				$this->set_active_job( $post_id, $kind, $marker );
				if ( $misses >= self::JOB_MAX_MISSES && $this->job_is_stale( $marker ) ) {
					$this->set_active_job( $post_id, $kind, null );
					$failed[ $kind ] = 'timeout';
					Historification_CPT::log( $post_id, $component, __( 'Batch: the service could not be reached repeatedly, so it was stopped.', 'historification' ) );
				}
				continue;
			}

			// We reached the backend: forget earlier misses, and note any movement.
			$progress = isset( $job['progress'] ) ? (float) $job['progress'] : 0.0;
			$marker['misses'] = 0;
			if ( ! isset( $marker['progress'] ) || (float) $marker['progress'] !== $progress ) {
				$marker['progress'] = $progress;
				$marker['moved_at'] = gmdate( 'Y-m-d H:i:s' );
			}
			$this->set_active_job( $post_id, $kind, $marker );
			$stale = $this->job_is_stale( $marker );

			$status = isset( $job['status'] ) ? $job['status'] : 'pending';
			if ( 'succeeded' === $status ) {
				$this->apply_result( $post_id, $kind, is_array( $job['result'] ?? null ) ? $job['result'] : array() );
				$this->set_active_job( $post_id, $kind, null );
				Historification_CPT::log( $post_id, $component, __( 'Batch: finished and saved to this article.', 'historification' ) );
			} elseif ( 'failed' === $status ) {
				$this->set_active_job( $post_id, $kind, null );
				$failed[ $kind ] = 'failed';
				Historification_CPT::log( $post_id, $component, sprintf(
					/* translators: %s: error code */
					__( 'Batch: failed (%s).', 'historification' ),
					isset( $job['error_code'] ) ? $job['error_code'] : 'unknown'
				) );
			} elseif ( $stale ) {
				// Still queued or rendering, and it has not moved in an hour (or has
				// run for six). Give up so the batch does not wait on it for ever.
				$this->set_active_job( $post_id, $kind, null );
				$failed[ $kind ] = 'timeout';
				Historification_CPT::log( $post_id, $component, __( 'Batch: stopped after a long spell with no progress.', 'historification' ) );
			}
		}
		return $failed;
	}

	/**
	 * True if an active-job marker is older than JOB_MAX_AGE. `started_at` is stored
	 * as a UTC `gmdate('Y-m-d H:i:s')` string.
	 *
	 * @param array $job Active-job marker.
	 * @return bool
	 */
	private function job_is_stale( array $job ) {
		if ( empty( $job['started_at'] ) ) {
			return false;
		}
		$started = strtotime( $job['started_at'] . ' UTC' );
		if ( ! $started ) {
			return false;
		}
		// Hard ceiling: something is genuinely wrong.
		if ( ( time() - $started ) > self::JOB_MAX_AGE ) {
			return true;
		}
		// Otherwise judge it on movement. moved_at is stamped whenever the
		// backend reports a different progress value; until then it is the
		// moment the job was queued.
		$moved = ! empty( $job['moved_at'] ) ? strtotime( $job['moved_at'] . ' UTC' ) : $started;
		return $moved && ( time() - $moved ) > self::JOB_STALL_MAX;
	}

	/**
	 * @param int $post_id Post id.
	 * @return bool True while a carousel/video job is in flight for this post.
	 */
	public function has_active_job( $post_id ) {
		$jobs = get_post_meta( $post_id, Historification_CPT::META_ACTIVE_JOBS, true );
		return is_array( $jobs ) && ( ! empty( $jobs['carousel'] ) || ! empty( $jobs['narrated_video'] ) );
	}

	/**
	 * Sideload the first carousel image as the post's featured image (only if
	 * the post doesn't have one yet) so standard-post listings show a cover.
	 *
	 * @param int   $post_id Post id.
	 * @param array $images  Carousel image URLs.
	 */
	/**
	 * Sideload each Commons stamp image into the media library and insert it into
	 * the article body near the passage that mentions it (the model's verbatim
	 * "anchor"). Returns the modified HTML.
	 *
	 * @param int    $post_id Post id.
	 * @param string $html    Article body HTML.
	 * @param array  $images  Resolved images: [{anchor,caption,image_url,source_url,attribution}].
	 * @return string
	 */
	private function insert_article_images( $post_id, $html, array $images ) {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$added = 0;
		foreach ( $images as $img ) {
			$src = isset( $img['image_url'] ) ? esc_url_raw( $img['image_url'] ) : '';
			if ( '' === $src ) {
				continue;
			}
			$caption     = isset( $img['caption'] ) ? sanitize_text_field( $img['caption'] ) : '';
			$anchor      = isset( $img['anchor'] ) ? (string) $img['anchor'] : '';
			$attribution = isset( $img['attribution'] ) ? sanitize_text_field( $img['attribution'] ) : '';
			$source_url  = isset( $img['source_url'] ) ? esc_url_raw( $img['source_url'] ) : '';

			$att_id = media_sideload_image( $src, $post_id, $caption, 'id' );
			if ( is_wp_error( $att_id ) ) {
				Historification_CPT::log( $post_id, 'article', sprintf(
					'Could not import photo (%s): %s', $attribution, $att_id->get_error_message()
				) );
				continue;
			}
			$local = wp_get_attachment_image_url( (int) $att_id, 'large' );
			if ( ! $local ) {
				$local = wp_get_attachment_url( (int) $att_id );
			}
			$figure = $this->build_image_figure( $local, $caption, $attribution, $source_url );
			$html   = $this->insert_figure_after_anchor( $html, $anchor, $figure );
			Historification_CPT::log( $post_id, 'article', sprintf(
				'Added real photo (%s) near "%s".', $attribution, $anchor
			) );
			$added++;
		}
		if ( $added ) {
			Historification_CPT::log( $post_id, 'article', sprintf( '%d real photo(s) inserted from Wikimedia Commons.', $added ) );
		}
		return $html;
	}

	/** Build a <figure> for a sideloaded stamp image, with caption + credit. */
	private function build_image_figure( $src, $caption, $attribution, $source_url ) {
		$cap = '';
		if ( '' !== $caption || '' !== $attribution ) {
			$cap = '<figcaption>';
			if ( '' !== $caption ) {
				$cap .= esc_html( $caption );
			}
			if ( '' !== $attribution ) {
				$credit = '' !== $source_url
					? '<a href="' . esc_url( $source_url ) . '" target="_blank" rel="noopener nofollow">' . esc_html( $attribution ) . '</a>'
					: esc_html( $attribution );
				$cap .= ' <span class="hsf-img-credit">' . $credit . '</span>';
			}
			$cap .= '</figcaption>';
		}
		// Fixed display width so every article image is the same size (275px). The
		// inline style covers contexts where the plugin CSS isn't loaded (feeds,
		// AMP); public/css/article.css enforces the same on the site (and shrinks
		// images in already-published articles too).
		return '<figure class="wp-block-image hsf-article-figure" style="max-width:275px;margin:1em auto;">'
			. '<img src="' . esc_url( $src ) . '" alt="' . esc_attr( $caption ) . '" width="275" '
			. 'style="width:275px;max-width:100%;height:auto;display:block;" loading="lazy" />'
			. $cap . '</figure>';
	}

	/**
	 * Insert a figure right after the paragraph that contains the anchor phrase.
	 * Falls back to appending at the end (but always BEFORE the references list, so
	 * references stay last) if the phrase can't be located.
	 */
	private function insert_figure_after_anchor( $html, $anchor, $figure ) {
		$anchor = trim( $anchor );
		if ( '' === $anchor ) {
			return $this->append_body_figure( $html, $figure );
		}
		$pos = stripos( $html, $anchor );
		if ( false === $pos ) {
			return $this->append_body_figure( $html, $figure );
		}
		$close = stripos( $html, '</p>', $pos );
		if ( false === $close ) {
			return $this->append_body_figure( $html, $figure );
		}
		$at = $close + 4; // length of "</p>"
		return substr( $html, 0, $at ) . $figure . substr( $html, $at );
	}

	/**
	 * Append a figure to the end of the article body — but before the references
	 * section if one exists, so the "References" list always remains last.
	 */
	private function append_body_figure( $html, $figure ) {
		$pos = stripos( $html, '<section class="hsf-references"' );
		if ( false === $pos ) {
			return $html . $figure;
		}
		return substr( $html, 0, $pos ) . $figure . substr( $html, $pos );
	}

	private function maybe_set_featured_image( $post_id, array $images ) {
		$first = '';
		foreach ( $images as $url ) {
			if ( '' !== (string) $url ) {
				$first = (string) $url;
				break;
			}
		}
		if ( '' === $first || has_post_thumbnail( $post_id ) ) {
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$attachment_id = media_sideload_image( $first, $post_id, get_the_title( $post_id ), 'id' );
		if ( ! is_wp_error( $attachment_id ) ) {
			set_post_thumbnail( $post_id, (int) $attachment_id );
		}
	}
}
