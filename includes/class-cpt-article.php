<?php
/**
 * The hsf_article custom post type + editor meta boxes.
 *
 * WordPress is the source of truth for article content; generated asset URLs and
 * job ids are stored as post meta.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_CPT {

	const META_CAROUSEL_IMAGES     = '_hsf_carousel_images';
	const META_CAROUSEL_PROMPTS    = '_hsf_carousel_prompts';
	const META_CAROUSEL_PUNCHLINES = '_hsf_carousel_punchlines';
	const META_CAROUSEL_JOB        = '_hsf_carousel_job';
	const META_VIDEO_URL           = '_hsf_video_url';
	const META_VIDEO_JOB           = '_hsf_video_job';
	const META_VIDEO_SEGMENTS      = '_hsf_video_segments';
	const META_PUBLISH_PREFIX      = '_hsf_publish_'; // + platform
	const META_LOG_PREFIX          = '_hsf_log_';     // + component (article|carousel|video)
	const META_SHOW_SLIDESHOW      = '_hsf_show_slideshow'; // '0' hides; default on
	const META_CAROUSEL_ARCHIVED   = '_hsf_carousel_archived'; // archived image records
	const META_VIDEO_ARCHIVED      = '_hsf_video_archived';    // archived narrated videos
	const META_ACTIVE_JOBS         = '_hsf_active_jobs'; // kind => {job_id, slot?, started_at}
	const META_IG_CAPTION          = '_hsf_ig_caption';  // legacy (pre-shared caption)
	const META_CAPTION             = '_hsf_caption';     // shared caption across all networks
	const META_GENERATED           = '_hsf_generated';   // '1' = article created by Historification
	const META_SCHEDULED_AT        = '_hsf_scheduled_at'; // Unix ts: target publication time

	/**
	 * Append a timestamped entry to a component's activity log (kept on the
	 * post, capped at the most recent 50 entries).
	 *
	 * @param int    $post_id   Post id.
	 * @param string $component article|carousel|video.
	 * @param string $message   Human-readable event.
	 */
	public static function log( $post_id, $component, $message ) {
		$key = self::META_LOG_PREFIX . sanitize_key( $component );
		$log = get_post_meta( $post_id, $key, true );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log[] = array(
			't' => gmdate( 'Y-m-d H:i:s' ),
			'm' => (string) $message,
		);
		if ( count( $log ) > 50 ) {
			$log = array_slice( $log, -50 );
		}
		update_post_meta( $post_id, $key, $log );
	}

	/**
	 * @param int    $post_id   Post id.
	 * @param string $component Component key.
	 * @return array Log entries, newest first.
	 */
	public static function get_log( $post_id, $component ) {
		$log = get_post_meta( $post_id, self::META_LOG_PREFIX . sanitize_key( $component ), true );
		return is_array( $log ) ? array_reverse( $log ) : array();
	}

	/**
	 * Post types that get the Historification generate/publish boxes.
	 * Standard posts only — the old hsf_article CPT is retired (its posts were
	 * converted to regular posts; no separate "Articles" menu).
	 *
	 * @return string[]
	 */
	public static function supported_types() {
		return array( 'post' );
	}

	/**
	 * The permalink an article WILL have once public, suitable for social
	 * captions. get_permalink() returns the ugly "?p=123" form for drafts /
	 * pending / scheduled posts; captions are usually written before the post
	 * is published, so we resolve the pretty permalink (e.g. /articles/slug)
	 * by previewing the post as if it were published.
	 *
	 * @param int|WP_Post $post Post id or object.
	 * @return string Pretty permalink, or '' if the post can't be resolved.
	 */
	public static function public_permalink( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return '';
		}
		$draft_states = array( 'draft', 'pending', 'auto-draft', 'future' );
		if ( ! in_array( $post->post_status, $draft_states, true ) ) {
			return get_permalink( $post );
		}
		// Resolve as if published: a draft has no slug yet, so derive one from
		// the title (matching how WordPress will slugify it on publish).
		$preview = clone $post;
		$preview->post_status = 'publish';
		if ( '' === $preview->post_name ) {
			$preview->post_name = sanitize_title(
				$preview->post_title ? $preview->post_title : $preview->ID,
				$preview->ID
			);
		}
		return get_permalink( $preview );
	}

	public function __construct() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post', array( $this, 'save_meta' ), 10, 2 );
	}

	/**
	 * Persist the auto-publish toggle from the publish meta box.
	 *
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post object.
	 */
	public function save_meta( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST['historification_meta_nonce'] ) ||
			! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['historification_meta_nonce'] ) ), 'historification_save_meta' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$auto = ! empty( $_POST['hsf_auto_publish'] ) ? '1' : '0';
		update_post_meta( $post_id, Historification_Scheduler::META_AUTO, $auto );
		// The slideshow toggle only submits when it was enabled (10/10 images);
		// a disabled control must not overwrite the stored preference.
		if ( isset( $_POST['hsf_show_slideshow_present'] ) ) {
			$show = ! empty( $_POST['hsf_show_slideshow'] ) ? '1' : '0';
			update_post_meta( $post_id, self::META_SHOW_SLIDESHOW, $show );
		}
	}

	/**
	 * Retired: the hsf_article CPT is no longer registered. Kept as a no-op so
	 * the activation hook stays compatible across upgrades.
	 */
	public function register_cpt() {}

	public function add_meta_boxes() {
		// One box, bottom section: generation cards + the publish card.
		add_meta_box(
			'historification_generate',
			__( 'Historification', 'historification' ),
			array( $this, 'render_generate_box' ),
			self::supported_types(),
			'normal',
			'high'
		);
	}

	public function render_generate_box( $post ) {
		$images     = get_post_meta( $post->ID, self::META_CAROUSEL_IMAGES, true );
		$images     = is_array( $images ) ? $images : array();
		$prompts    = get_post_meta( $post->ID, self::META_CAROUSEL_PROMPTS, true );
		$prompts    = is_array( $prompts ) ? $prompts : array();
		$punchlines = get_post_meta( $post->ID, self::META_CAROUSEL_PUNCHLINES, true );
		$punchlines = is_array( $punchlines ) ? $punchlines : array();
		$segments   = get_post_meta( $post->ID, self::META_VIDEO_SEGMENTS, true );
		$segments   = is_array( $segments ) ? $segments : array();
		$video_url  = get_post_meta( $post->ID, self::META_VIDEO_URL, true );
		$archived   = get_post_meta( $post->ID, self::META_CAROUSEL_ARCHIVED, true );
		$archived   = is_array( $archived ) ? $archived : array();
		$carousel_job = get_post_meta( $post->ID, self::META_CAROUSEL_JOB, true );
		$video_job    = get_post_meta( $post->ID, self::META_VIDEO_JOB, true );
		// Publish-card data (formerly the side metabox).
		$api      = historification()->api;
		$status   = $api->is_configured() ? $api->oauth_status() : null;
		$networks = array(
			'youtube'   => __( 'YouTube', 'historification' ),
			'instagram' => __( 'Instagram', 'historification' ),
			'facebook'  => __( 'Facebook', 'historification' ),
		);

		// Facebook performance for this article (if any insights imported).
		$fb_stats = class_exists( 'Historification_Insights' ) ? Historification_Insights::stats_for_post( $post->ID ) : null;

		// Reconcile first: closes orphaned jobs in the log (or re-tracks ones
		// that are genuinely still running), then render from current truth.
		$active_jobs = historification()->generate->reconcile( $post->ID );
		$logs = array(
			'article'  => self::get_log( $post->ID, 'article' ),
			'carousel' => self::get_log( $post->ID, 'carousel' ),
			'video'    => self::get_log( $post->ID, 'video' ),
		);
		include HISTORIFICATION_DIR . 'admin/views/metabox-generate.php';
	}


	/**
	 * Whether the post has a valid narrated video file (not just a directory URL
	 * or import placeholder). Requires the URL to end with a video extension.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function has_video( $post_id ) {
		$url = (string) get_post_meta( $post_id, self::META_VIDEO_URL, true );
		return ! empty( $url ) && (bool) preg_match( '/\.(mp4|webm|mov)(\?.*)?$/i', $url );
	}

	/**
	 * Whether an article has the media required to publish (≥2 images + a video).
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function is_ready( $post_id ) {
		$images = get_post_meta( $post_id, self::META_CAROUSEL_IMAGES, true );
		return is_array( $images ) && count( array_filter( $images ) ) >= 10 && self::has_video( $post_id );
	}

	/**
	 * Mark a post as created by Historification (its article was AI-generated by
	 * the plugin or wizard). Lets automation target only HSF content and ignore
	 * posts written/imported by other means.
	 *
	 * @param int $post_id Post id.
	 */
	public static function mark_generated( $post_id ) {
		update_post_meta( $post_id, self::META_GENERATED, '1' );
	}

	/**
	 * @param int $post_id Post id.
	 * @return bool Whether the post was created by Historification.
	 */
	public static function is_generated( $post_id ) {
		return '1' === (string) get_post_meta( $post_id, self::META_GENERATED, true );
	}

	/**
	 * One-time backfill: stamp the origin marker on posts that already carry
	 * Historification media meta (carousel/video) but predate the marker. Runs
	 * once, gated by an option, so it's cheap on later loads.
	 */
	public static function maybe_backfill_generated() {
		if ( get_option( 'historification_generated_backfilled' ) ) {
			return;
		}
		$q = new WP_Query( array(
			'post_type'              => self::supported_types(),
			'post_status'            => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			// Has any HSF media meta but no origin marker yet.
			'meta_query'             => array(
				'relation' => 'AND',
				array( 'key' => self::META_GENERATED, 'compare' => 'NOT EXISTS' ),
				array(
					'relation' => 'OR',
					array( 'key' => self::META_CAROUSEL_IMAGES, 'compare' => 'EXISTS' ),
					array( 'key' => self::META_VIDEO_URL, 'compare' => 'EXISTS' ),
					array( 'key' => self::META_CAROUSEL_JOB, 'compare' => 'EXISTS' ),
				),
			),
		) );
		foreach ( $q->posts as $pid ) {
			self::mark_generated( $pid );
		}
		update_option( 'historification_generated_backfilled', 1 );
	}
}
