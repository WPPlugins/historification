<?php
/**
 * Facebook Insights — import + report on Facebook Page content stats.
 *
 * Facebook's Business Suite exports a "Content / Publish time / Summary" CSV:
 * one row per published post (Reel / Photo / …) with lifetime metrics
 * (impressions, reactions, shares, views, watch time, …). Every caption we
 * publish embeds an `obelisk-stamps.com/a/<code>` short link, and the plugin
 * already owns the `code => target_url` map (the legacy short-links option,
 * see {@see Historification_Short_Links}). That short code is the join key:
 * resolve it back to the WordPress post, and each Facebook post's numbers can
 * be attributed to the article that produced it.
 *
 * This class stores the imported rows in a small custom table (keyed by the
 * Facebook Post ID, so re-importing a fresher export just upserts the lifetime
 * numbers), resolves each row to a post, and exposes aggregates for the
 * Insights page, the Articles list column, the editor card and the dashboard.
 *
 * Rows that can't be matched to an article (no link, or an unknown code) are
 * still imported — they're surfaced in a separate "Unmatched posts" section so
 * totals stay complete and you can fix the link/short-code later and re-match.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Insights {

	const PAGE_SLUG    = 'historification-insights';
	const DB_VERSION   = '3'; // v2 adds the `platform` column; v3 renames the table to a unique prefix.
	const OPT_DB_VER   = 'historification_insights_db';
	const IMPORT_ACTION = 'historification_import_insights';
	const REMATCH_ACTION = 'historification_rematch_insights';
	/** Recurring job that refreshes every connected network once a day. */
	const DAILY_ACTION = 'historification_daily_insights_sync';

	const SYNC_IG_ACTION = 'historification_sync_instagram';
	const SYNC_FB_ACTION = 'historification_sync_facebook';
	const SYNC_YT_ACTION = 'historification_sync_youtube';
	const AUTOMATCH_ACTION = 'historification_automatch';

	/** Supported platforms → label. */
	const PLATFORMS = array( 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'youtube' => 'YouTube' );

	/** Per-request memoised publish-record lookup maps ({by_id,by_url}), keyed by platform. */
	private $publish_maps = array();

	/** Header (lower-cased, trimmed) => table column. Order-independent. */
	const COLUMN_MAP = array(
		'post id'                => 'fb_post_id',
		'page id'                => 'page_id',
		'page name'              => 'page_name',
		'title'                  => 'caption',
		'duration (sec)'         => 'duration',
		'publish time'           => 'published_at',
		'permalink'              => 'post_url',
		'post type'              => 'post_type',
		'comments'               => 'comments',
		'impressions'            => 'impressions',
		'interactions'           => 'interactions',
		'net follows'            => 'net_follows',
		'reactions'              => 'reactions',
		'saves'                  => 'saves',
		'shares'                 => 'shares',
		'viewers'                => 'viewers',
		'views'                  => 'views',
		'average seconds viewed' => 'avg_seconds',
		'seconds viewed'         => 'seconds_viewed',
	);

	/** Numeric metric columns (summed when aggregating per article). */
	const METRICS = array(
		'impressions', 'reactions', 'shares', 'saves', 'comments',
		'interactions', 'net_follows', 'viewers', 'views',
	);

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ), 9 );
		add_action( 'admin_init', array( __CLASS__, 'maybe_create_table' ) );
		add_action( 'admin_post_' . self::REMATCH_ACTION, array( $this, 'handle_rematch' ) );
		add_action( 'admin_post_' . self::SYNC_IG_ACTION, array( $this, 'handle_sync_instagram' ) );
		add_action( 'admin_post_' . self::SYNC_FB_ACTION, array( $this, 'handle_sync_facebook' ) );
		add_action( 'admin_post_' . self::SYNC_YT_ACTION, array( $this, 'handle_sync_youtube' ) );
		// Once-a-day automatic refresh of all three networks.
		add_action( 'init', array( $this, 'ensure_daily_sync_scheduled' ) );
		add_action( self::DAILY_ACTION, array( $this, 'run_daily_sync' ) );
		add_action( 'wp_ajax_historification_match_insight', array( $this, 'ajax_match_insight' ) );
		add_action( 'admin_post_' . self::AUTOMATCH_ACTION, array( $this, 'handle_automatch' ) );
	}

	/**
	 * Auto-match unmatched rows whose caption contains a word UNIQUE to exactly
	 * one article title (high precision — common stamp words appear in many
	 * titles so they're ignored; only a distinctive single-title word counts,
	 * and only when one article clearly leads).
	 */
	public function handle_automatch() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'historification' ) );
		}
		check_admin_referer( self::AUTOMATCH_ACTION );
		$n = self::auto_match_by_caption();
		set_transient( 'historification_insights_import_' . get_current_user_id(), array( 'automatched' => $n ), 60 );
		wp_safe_redirect( add_query_arg( 'hsf_automatched', 1, admin_url( 'admin.php?page=' . self::PAGE_SLUG ) ) );
		exit;
	}

	/**
	 * Significant words from a string: lower-case, ≥5 letters, minus a small
	 * stamp-domain stop list. (The unique-title-word filter does the heavy
	 * lifting; this just reduces noise.)
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private static function sig_words( $text ) {
		$text = strtolower( wp_strip_all_tags( (string) $text ) );
		$text = str_replace( array( '’', "'", '“', '”' ), ' ', $text );
		preg_match_all( '/[a-z]{5,}/', $text, $m );
		$stop = array_flip( array(
			'stamp', 'stamps', 'postage', 'postal', 'history', 'historical', 'philately',
			'philatelic', 'stories', 'story', 'through', 'these', 'their', 'which', 'where',
			'world', 'collection', 'collectors', 'collecting', 'article', 'latest', 'discover',
			'explore', 'journey', 'behind', 'powerful', 'captivating', 'fascinating', 'untold',
			'unlock', 'small', 'pieces', 'profound', 'reveal', 'reveals', 'featured', 'about',
			'global', 'commemorative', 'commemorating',
		) );
		$out = array();
		foreach ( $m[0] as $w ) {
			if ( ! isset( $stop[ $w ] ) ) {
				$out[] = $w;
			}
		}
		return $out;
	}

	/**
	 * Run the caption→article auto-matcher. Returns the number newly matched.
	 *
	 * @return int
	 */
	public static function auto_match_by_caption() {
		global $wpdb;
		$table = self::table();

		// 1. Build a word → article-id map from titles; keep words unique to one.
		$posts = get_posts( array(
			'post_type'              => Historification_CPT::supported_types(),
			'post_status'            => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page'         => -1,
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );
		$df = array(); // word => [post_id => true]
		foreach ( $posts as $p ) {
			foreach ( array_unique( self::sig_words( $p->post_title ) ) as $w ) {
				$df[ $w ][ $p->ID ] = true;
			}
		}
		$signature = array(); // word => the single article whose title owns it
		foreach ( $df as $w => $ids ) {
			if ( 1 === count( $ids ) ) {
				$signature[ $w ] = (int) array_key_first( $ids );
			}
		}
		if ( ! $signature ) {
			return 0;
		}

		// 2. Score each unmatched caption by its signature-word votes.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT fb_post_id, caption FROM %i WHERE post_id IS NULL", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$matched = 0;
		foreach ( (array) $rows as $r ) {
			$votes = array(); // post_id => count of distinct signature words
			foreach ( array_unique( self::sig_words( $r->caption ) ) as $w ) {
				if ( isset( $signature[ $w ] ) ) {
					$pid = $signature[ $w ];
					$votes[ $pid ] = isset( $votes[ $pid ] ) ? $votes[ $pid ] + 1 : 1;
				}
			}
			if ( ! $votes ) {
				continue;
			}
			arsort( $votes );
			$keys   = array_keys( $votes );
			$top    = $keys[0];
			$second = isset( $keys[1] ) ? $votes[ $keys[1] ] : 0;
			// Match only a clear single leader (no tie).
			if ( $votes[ $top ] > $second ) {
				$wpdb->update( $table, array( 'post_id' => $top ), array( 'fb_post_id' => $r->fb_post_id ), array( '%d' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$matched++;
			}
		}
		return $matched;
	}

	/**
	 * Manually tie an unmatched insights row to an article (or clear it).
	 * AJAX: { fbid, post_id }. post_id 0 clears the match.
	 */
	public function ajax_match_insight() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
		$fbid    = isset( $_POST['fbid'] ) ? sanitize_text_field( wp_unslash( $_POST['fbid'] ) ) : '';
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( '' === $fbid ) {
			wp_send_json_error( array( 'message' => __( 'Missing post reference.', 'historification' ) ) );
		}
		if ( $post_id > 0 ) {
			$p = get_post( $post_id );
			if ( ! $p || ! in_array( $p->post_type, Historification_CPT::supported_types(), true ) ) {
				wp_send_json_error( array( 'message' => __( 'That article could not be found.', 'historification' ) ) );
			}
		}
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::table(),
			array( 'post_id' => $post_id > 0 ? $post_id : null ),
			array( 'fb_post_id' => $fbid ),
			array( '%d' ),
			array( '%s' )
		);
		wp_send_json_success( array(
			'post_id' => $post_id,
			'title'   => $post_id > 0 ? get_the_title( $post_id ) : '',
		) );
	}

	/**
	 * Candidate articles for the manual-match dropdown: id => title.
	 *
	 * @return array<int,string>
	 */
	public static function match_options() {
		$posts = get_posts( array(
			'post_type'              => Historification_CPT::supported_types(),
			// A social post always belongs to a LIVE article, so only offer published
			// posts as match targets (no drafts/pending/future/private).
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'orderby'                => 'title',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );
		$out = array();
		foreach ( $posts as $p ) {
			$out[ $p->ID ] = '' !== $p->post_title ? $p->post_title : sprintf( '#%d', $p->ID );
		}
		return $out;
	}

	/**
	 * Fully-qualified table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'historification_fb_insights';
	}

	/**
	 * Pre-2.4.45 table name. Kept only so maybe_create_table() can migrate an
	 * existing install off the too-short `hsf_` prefix. Do not use elsewhere.
	 *
	 * @return string
	 */
	private static function legacy_table() {
		global $wpdb;
		return $wpdb->prefix . 'hsf_fb_insights';
	}

	/**
	 * Create/upgrade the storage table. Idempotent — gated on a db-version
	 * option so it's a single cheap option read on the hot path. Mirrors the
	 * seed_defaults() pattern used elsewhere so a `--force` reinstall (which
	 * skips the activation hook) still provisions the table.
	 */
	public static function maybe_create_table() {
		if ( get_option( self::OPT_DB_VER ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// v3 migration: adopt a unique table prefix. Older installs stored this
		// data under `{prefix}hsf_fb_insights`; `hsf_` is too short to be safely
		// unique. RENAME TABLE is atomic and keeps every row, so this runs once
		// and only when the old table is present and the new one is not.
		$legacy = self::legacy_table();
		if ( $legacy !== $table ) {
			$has_legacy = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy ) ) === $legacy; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$has_new    = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;   // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $has_legacy && ! $has_new ) {
				// %i (identifier placeholder, WP 6.2+) quotes the table names for us,
				// so the query is fully prepared rather than interpolated.
				$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $legacy, $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}

		// fb_post_id is the natural key: re-importing a later export upserts the
		// (lifetime, cumulative) numbers in place.
		$sql = "CREATE TABLE {$table} (
			fb_post_id varchar(40) NOT NULL,
			platform varchar(20) DEFAULT 'facebook' NOT NULL,
			page_id varchar(40) DEFAULT '' NOT NULL,
			page_name varchar(191) DEFAULT '' NOT NULL,
			post_url text NOT NULL,
			post_type varchar(40) DEFAULT '' NOT NULL,
			caption longtext NOT NULL,
			short_code varchar(16) DEFAULT '' NOT NULL,
			post_id bigint(20) unsigned DEFAULT NULL,
			published_at datetime DEFAULT NULL,
			duration int(11) DEFAULT 0 NOT NULL,
			comments bigint(20) DEFAULT 0 NOT NULL,
			impressions bigint(20) DEFAULT 0 NOT NULL,
			interactions bigint(20) DEFAULT 0 NOT NULL,
			net_follows bigint(20) DEFAULT 0 NOT NULL,
			reactions bigint(20) DEFAULT 0 NOT NULL,
			saves bigint(20) DEFAULT 0 NOT NULL,
			shares bigint(20) DEFAULT 0 NOT NULL,
			viewers bigint(20) DEFAULT 0 NOT NULL,
			views bigint(20) DEFAULT 0 NOT NULL,
			avg_seconds float DEFAULT 0 NOT NULL,
			seconds_viewed float DEFAULT 0 NOT NULL,
			imported_at datetime DEFAULT NULL,
			PRIMARY KEY  (fb_post_id),
			KEY post_id (post_id),
			KEY short_code (short_code),
			KEY platform (platform)
		) {$charset};";
		dbDelta( $sql );
		update_option( self::OPT_DB_VER, self::DB_VERSION, false );
	}

	public function register_menu() {
		add_submenu_page(
			Historification_Settings::PARENT_SLUG,
			__( 'Social Insights', 'historification' ),
			__( 'Insights', 'historification' ),
			'edit_posts',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}


	/**
	 * Re-resolve every stored row's article match from its short code. Useful
	 * when the legacy short-links map is imported/updated after the stats, so
	 * previously-unmatched rows can be attributed without re-uploading.
	 */
	public function handle_rematch() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'historification' ) );
		}
		check_admin_referer( self::REMATCH_ACTION );
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT fb_post_id, short_code, platform, post_url, post_id FROM %i", $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$cache = array();
		$matched = 0;
		foreach ( (array) $rows as $r ) {
			// Authoritative first (the plugin's own publish record), then the
			// caption short-link. If nothing resolves, KEEP the existing match —
			// never wipe a manual/prior match.
			$pid = $this->resolve_by_publish_record( (string) $r['platform'], (string) $r['fb_post_id'], (string) $r['post_url'] )
				?: ( $r['short_code'] ? $this->resolve_post_id( $r['short_code'], $cache ) : null );
			if ( $pid ) {
				if ( (int) $r['post_id'] !== (int) $pid ) {
					$wpdb->update( $table, array( 'post_id' => $pid ), array( 'fb_post_id' => $r['fb_post_id'], 'platform' => $r['platform'] ), array( '%d' ), array( '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
				$matched++;
			}
		}
		$redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		set_transient( 'historification_insights_import_' . get_current_user_id(), array( 'rematched' => count( (array) $rows ), 'matched' => $matched ), 60 );
		wp_safe_redirect( add_query_arg( 'hsf_rematched', 1, $redirect ) );
		exit;
	}

	/**
	 * Pull Instagram media insights from the backend (Graph API) and upsert
	 * them, matched to articles via the same `/a/<code>` caption resolver.
	 */
	public function handle_sync_instagram() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'historification' ) );
		}
		check_admin_referer( self::SYNC_IG_ACTION );
		// Land on the combined "All" view so the summed totals are visible.
		$redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG );

		$result = $this->sync_instagram_now();
		if ( is_wp_error( $result ) ) {
			set_transient( 'historification_insights_import_' . get_current_user_id(), array( 'ig_error' => $result->get_error_message() ), 60 );
			wp_safe_redirect( add_query_arg( 'hsf_ig_err', 1, $redirect ) );
			exit;
		}
		set_transient( 'historification_insights_import_' . get_current_user_id(), $result, 60 );
		wp_safe_redirect( add_query_arg( 'hsf_ig_synced', 1, $redirect ) );
		exit;
	}

	/**
	 * Pull Instagram insights and store them. Shared by the "Sync now" button and
	 * the daily job, so a scheduled sync does exactly what a click does.
	 *
	 * @return array|WP_Error Summary on success.
	 */
	public function sync_instagram_now() {
		$resp = historification()->api->insights_instagram( 300 );
		if ( is_wp_error( $resp ) ) {
			$msg  = $resp->get_error_message();
			$data = $resp->get_error_data();
			// Surface the token's actual scopes when the backend reports them,
			// so a still-missing permission is obvious.
			if ( is_array( $data ) && ! empty( $data['details']['granted_scopes'] ) ) {
				$msg .= ' [token scopes: ' . implode( ', ', array_map( 'sanitize_text_field', (array) $data['details']['granted_scopes'] ) ) . ']';
			}
			return new WP_Error( $resp->get_error_code(), $msg, $data );
		}

		// Account-level follower count (not per-post) — store it so the tile + card
		// can show "how many followers you have" after a sync.
		if ( isset( $resp['followers'] ) && (int) $resp['followers'] > 0 ) {
			update_option( 'historification_ig_followers', (int) $resp['followers'], false );
		}

		$media      = isset( $resp['media'] ) && is_array( $resp['media'] ) ? $resp['media'] : array();
		$code_cache = array();
		$imported   = 0;
		$matched    = 0;
		foreach ( $media as $m ) {
			$row = $this->ig_media_to_row( $m, $code_cache );
			if ( $this->upsert( $row ) ) {
				$imported++;
				if ( $row['post_id'] ) {
					$matched++;
				}
			}
		}

		update_option( 'historification_ig_synced_at', time(), false );
		return array( 'ig_synced' => $imported, 'matched' => $matched, 'unmatched' => $imported - $matched );
	}

	/**
	 * Map one Graph-API media object onto a unified insights row. IG metric
	 * names are mapped onto the shared columns (reach→impressions, likes→
	 * reactions, etc.) so the per-article aggregates work across platforms.
	 *
	 * @param array $m     Media object from the backend.
	 * @param array $cache Short-code resolution cache (by reference).
	 * @return array
	 */
	private function ig_media_to_row( $m, &$cache ) {
		$metrics   = isset( $m['metrics'] ) && is_array( $m['metrics'] ) ? $m['metrics'] : array();
		$caption   = isset( $m['caption'] ) ? (string) $m['caption'] : '';
		$code      = $this->extract_short_code( $caption );
		$media_id  = isset( $m['media_id'] ) ? (string) $m['media_id'] : '';
		$permalink = isset( $m['permalink'] ) ? (string) $m['permalink'] : '';
		// ig_reels_avg_watch_time is milliseconds → seconds.
		$avg_ms   = isset( $metrics['ig_reels_avg_watch_time'] ) ? (float) $metrics['ig_reels_avg_watch_time'] : 0.0;
		return array(
			'fb_post_id'     => isset( $m['media_id'] ) ? (string) $m['media_id'] : '',
			'platform'       => 'instagram',
			'page_id'        => '',
			'page_name'      => 'Instagram',
			'post_url'       => isset( $m['permalink'] ) ? esc_url_raw( (string) $m['permalink'] ) : '',
			'post_type'      => isset( $m['media_product_type'] ) && $m['media_product_type'] ? (string) $m['media_product_type'] : ( isset( $m['media_type'] ) ? (string) $m['media_type'] : '' ),
			'caption'        => $caption,
			'short_code'     => $code,
			// Authoritative first: match by the plugin's own publish record (media
			// id / permalink); fall back to the caption short-link.
			'post_id'        => $this->resolve_by_publish_record( 'instagram', $media_id, $permalink )
				?: ( $code ? $this->resolve_post_id( $code, $cache ) : null ),
			'published_at'   => $this->parse_date( isset( $m['timestamp'] ) ? (string) $m['timestamp'] : '' ),
			'duration'       => 0,
			'comments'       => isset( $m['comments'] ) ? (int) $m['comments'] : 0,
			'impressions'    => isset( $metrics['reach'] ) ? (int) $metrics['reach'] : 0,
			'interactions'   => isset( $metrics['total_interactions'] ) ? (int) $metrics['total_interactions'] : 0,
			'net_follows'    => 0,
			'reactions'      => isset( $m['likes'] ) ? (int) $m['likes'] : 0,
			'saves'          => isset( $metrics['saved'] ) ? (int) $metrics['saved'] : 0,
			'shares'         => isset( $metrics['shares'] ) ? (int) $metrics['shares'] : 0,
			'viewers'        => 0,
			'views'          => isset( $metrics['views'] ) ? (int) $metrics['views'] : 0,
			'avg_seconds'    => $avg_ms > 0 ? round( $avg_ms / 1000, 2 ) : 0.0,
			'seconds_viewed' => 0.0,
		);
	}

	/**
	 * Pull Facebook Page post insights from the backend (Graph API) and upsert
	 * them, matched to articles via the same `/a/<code>` caption resolver.
	 *
	 * The API is the live source: a synced post's numbers overwrite any earlier
	 * CSV-imported values for the same post (ids are normalised to match). Reels
	 * aren't covered by the API edge and keep their CSV values.
	 */
	public function handle_sync_facebook() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'historification' ) );
		}
		check_admin_referer( self::SYNC_FB_ACTION );
		// Land on the combined "All" view so the summed totals are visible.
		$redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG );

		$result = $this->sync_facebook_now();
		if ( is_wp_error( $result ) ) {
			set_transient( 'historification_insights_import_' . get_current_user_id(), array( 'fb_error' => $result->get_error_message() ), 60 );
			wp_safe_redirect( add_query_arg( 'hsf_fb_err', 1, $redirect ) );
			exit;
		}
		set_transient( 'historification_insights_import_' . get_current_user_id(), $result, 60 );
		wp_safe_redirect( add_query_arg( 'hsf_fb_synced', 1, $redirect ) );
		exit;
	}

	/**
	 * Pull Facebook Page insights and store them. Shared by the "Sync now"
	 * button and the daily job.
	 *
	 * @return array|WP_Error Summary on success.
	 */
	public function sync_facebook_now() {
		$resp = historification()->api->insights_facebook( 300 );
		if ( is_wp_error( $resp ) ) {
			$msg  = $resp->get_error_message();
			$data = $resp->get_error_data();
			if ( is_array( $data ) && ! empty( $data['details']['granted_scopes'] ) ) {
				$msg .= ' [token scopes: ' . implode( ', ', array_map( 'sanitize_text_field', (array) $data['details']['granted_scopes'] ) ) . ']';
			}
			return new WP_Error( $resp->get_error_code(), $msg, $data );
		}

		// Page-level follower count (account-level, not per-post).
		if ( isset( $resp['followers'] ) && (int) $resp['followers'] > 0 ) {
			update_option( 'historification_fb_followers', (int) $resp['followers'], false );
		}
		$posts      = isset( $resp['posts'] ) && is_array( $resp['posts'] ) ? $resp['posts'] : array();
		$code_cache = array();
		$imported   = 0;
		$matched    = 0;
		foreach ( $posts as $p ) {
			$row = $this->fb_post_to_row( $p, $code_cache );
			if ( '' === $row['fb_post_id'] ) {
				continue;
			}
			// Engagement-only upsert: refresh reactions/comments/shares but NEVER
			// overwrite the CSV's reach/views (Meta's API can't report them).
			if ( $this->upsert_fb_engagement( $row ) ) {
				$imported++;
				if ( $row['post_id'] ) {
					$matched++;
				}
			}
		}

		update_option( 'historification_fb_synced_at', time(), false );
		return array( 'fb_synced' => $imported, 'matched' => $matched, 'unmatched' => $imported - $matched );
	}

	/**
	 * Pull YouTube video insights from the backend (Data API) and upsert them,
	 * matched to articles via the `/a/<code>` link or an article permalink in
	 * the video description. Uses the already-granted youtube.readonly scope —
	 * no extra permission needed.
	 */
	public function handle_sync_youtube() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'historification' ) );
		}
		check_admin_referer( self::SYNC_YT_ACTION );
		// Land on the combined "All" view so the summed totals are visible.
		$redirect = admin_url( 'admin.php?page=' . self::PAGE_SLUG );

		$result = $this->sync_youtube_now();
		if ( is_wp_error( $result ) ) {
			set_transient( 'historification_insights_import_' . get_current_user_id(), array( 'yt_error' => $result->get_error_message() ), 60 );
			wp_safe_redirect( add_query_arg( 'hsf_yt_err', 1, $redirect ) );
			exit;
		}
		set_transient( 'historification_insights_import_' . get_current_user_id(), $result, 60 );
		wp_safe_redirect( add_query_arg( 'hsf_yt_synced', 1, $redirect ) );
		exit;
	}

	/**
	 * Pull YouTube insights and store them. Shared by the "Sync now" button and
	 * the daily job.
	 *
	 * @return array|WP_Error Summary on success.
	 */
	public function sync_youtube_now() {
		$resp = historification()->api->insights_youtube( 300 );
		if ( is_wp_error( $resp ) ) {
			return $resp;
		}

		// Channel-level subscriber count (account-level, not per-video).
		if ( isset( $resp['subscribers'] ) && (int) $resp['subscribers'] > 0 ) {
			update_option( 'historification_yt_subscribers', (int) $resp['subscribers'], false );
		}
		$videos     = isset( $resp['videos'] ) && is_array( $resp['videos'] ) ? $resp['videos'] : array();
		$code_cache = array();
		$imported   = 0;
		$matched    = 0;
		foreach ( $videos as $v ) {
			$row = $this->yt_video_to_row( $v, $code_cache );
			if ( '' === $row['fb_post_id'] ) {
				continue;
			}
			if ( $this->upsert( $row ) ) {
				$imported++;
				if ( $row['post_id'] ) {
					$matched++;
				}
			}
		}

		update_option( 'historification_yt_synced_at', time(), false );
		return array( 'yt_synced' => $imported, 'matched' => $matched, 'unmatched' => $imported - $matched );
	}

	/**
	 * Map one YouTube video onto a unified insights row. YouTube's Data API
	 * exposes views/likes/comments (no shares, reach or watch time without the
	 * Analytics API), so those columns stay 0.
	 *
	 * @param array $v     Video object from the backend.
	 * @param array $cache Short-code resolution cache (by reference).
	 * @return array
	 */
	private function yt_video_to_row( $v, &$cache ) {
		$desc     = isset( $v['description'] ) ? (string) $v['description'] : '';
		$code     = $this->extract_short_code( $desc );
		$video_id = isset( $v['video_id'] ) ? (string) $v['video_id'] : '';
		$vpermalink = isset( $v['permalink'] ) ? (string) $v['permalink'] : '';
		return array(
			'fb_post_id'     => isset( $v['video_id'] ) ? (string) $v['video_id'] : '',
			'platform'       => 'youtube',
			'page_id'        => '',
			'page_name'      => 'YouTube',
			'post_url'       => isset( $v['permalink'] ) ? esc_url_raw( (string) $v['permalink'] ) : '',
			'post_type'      => 'video',
			'caption'        => isset( $v['title'] ) ? (string) $v['title'] : '',
			'short_code'     => $code,
			// Authoritative first: the plugin's own publish record; else description/title.
			'post_id'        => $this->resolve_by_publish_record( 'youtube', $video_id, $vpermalink )
				?: $this->resolve_youtube_post( $desc, isset( $v['title'] ) ? (string) $v['title'] : '', $cache ),
			'published_at'   => $this->parse_date( isset( $v['published_at'] ) ? (string) $v['published_at'] : '' ),
			'duration'       => 0,
			'comments'       => isset( $v['comments'] ) ? (int) $v['comments'] : 0,
			// shares + impressions come from the YouTube Analytics API (0 until the
			// customer reconnects YouTube to grant the analytics scope).
			'impressions'    => isset( $v['impressions'] ) ? (int) $v['impressions'] : 0,
			'interactions'   => ( isset( $v['likes'] ) ? (int) $v['likes'] : 0 ) + ( isset( $v['comments'] ) ? (int) $v['comments'] : 0 ) + ( isset( $v['shares'] ) ? (int) $v['shares'] : 0 ),
			'net_follows'    => 0,
			'reactions'      => isset( $v['likes'] ) ? (int) $v['likes'] : 0,
			'saves'          => 0,
			'shares'         => isset( $v['shares'] ) ? (int) $v['shares'] : 0,
			'viewers'        => 0,
			'views'          => isset( $v['views'] ) ? (int) $v['views'] : 0,
			'avg_seconds'    => 0.0,
			'seconds_viewed' => isset( $v['minutes_watched'] ) ? (float) $v['minutes_watched'] * 60.0 : 0.0,
		);
	}

	/**
	 * Resolve a YouTube video to an article: try the description (short link /
	 * permalink), then fall back to an exact title match — YouTube titles mirror
	 * the article headline verbatim, so this catches videos whose descriptions
	 * carry no resolvable link.
	 *
	 * @param string $desc  Video description.
	 * @param string $title Video title.
	 * @param array  $cache Resolution cache (by reference).
	 * @return int|null
	 */
	private function resolve_youtube_post( $desc, $title, &$cache ) {
		$pid = $this->resolve_from_text( $desc, $cache );
		if ( $pid ) {
			return $pid;
		}
		$title = trim( (string) $title );
		if ( '' === $title ) {
			return null;
		}
		$key = 't:' . $title;
		if ( array_key_exists( $key, $cache ) ) {
			return $cache[ $key ];
		}
		$ids = get_posts( array(
			'post_type'      => Historification_CPT::supported_types(),
			'post_status'    => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'title'          => $title,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
		$cache[ $key ] = $ids ? (int) $ids[0] : null;
		return $cache[ $key ];
	}

	/**
	 * Resolve an article from free text: first a `/a/<code>` short link, then
	 * any obelisk article permalink found in the text. Used for YouTube, whose
	 * descriptions may carry either form.
	 *
	 * @param string $text  Description/caption text.
	 * @param array  $cache Resolution cache (by reference).
	 * @return int|null
	 */
	private function resolve_from_text( $text, &$cache ) {
		$code = $this->extract_short_code( $text );
		if ( $code ) {
			$pid = $this->resolve_post_id( $code, $cache );
			if ( $pid ) {
				return $pid;
			}
		}
		// Fallback: a direct link to a post on this site.
		if ( preg_match_all( '#https?://[^\s"<]+#', (string) $text, $m ) ) {
			foreach ( $m[0] as $url ) {
				if ( false === strpos( $url, '/a/' ) ) {
					$pid = url_to_postid( strtok( $url, '?#' ) );
					if ( $pid ) {
						return (int) $pid;
					}
				}
			}
		}
		return null;
	}

	/**
	 * Authoritative match: when the plugin publishes a post it records the
	 * platform's post/media id + permalink on the source article
	 * (`_hsf_publish_<platform>`). Match a synced insights row back to its article
	 * by that id (or permalink) — no caption/short-link needed, and 100% accurate
	 * for anything the plugin published itself. Returns null for posts the plugin
	 * didn't publish (they fall back to the caption/short-link resolver).
	 *
	 * @param string $platform  instagram|facebook|youtube.
	 * @param string $media_id  Platform post/media id from the sync.
	 * @param string $permalink Post permalink from the sync.
	 * @return int|null Article id, or null.
	 */
	private function resolve_by_publish_record( $platform, $media_id, $permalink ) {
		if ( ! isset( $this->publish_maps[ $platform ] ) ) {
			$this->publish_maps[ $platform ] = $this->build_publish_map( $platform );
		}
		$map = $this->publish_maps[ $platform ];
		$mid = $this->norm_media_id( $media_id, $platform );
		if ( '' !== $mid && isset( $map['by_id'][ $mid ] ) ) {
			return $map['by_id'][ $mid ];
		}
		$url = untrailingslashit( (string) $permalink );
		if ( '' !== $url && isset( $map['by_url'][ $url ] ) ) {
			return $map['by_url'][ $url ];
		}
		// Facebook publishes our videos as Reels: the feed story id differs from the
		// video id we stored at publish time, but the post permalink still embeds
		// that video id (e.g. .../reel/2484.../ or .../videos/2484...). Pull it out
		// and match — this recovers reels that neither id nor url matching catches.
		if ( 'facebook' === $platform && '' !== (string) $permalink
			&& preg_match( '#/(?:reels?|videos?)/(\d+)#', (string) $permalink, $m )
			&& isset( $map['by_id'][ $m[1] ] ) ) {
			return $map['by_id'][ $m[1] ];
		}
		return null;
	}

	/**
	 * Build {by_id, by_url} => article-id lookup maps from this site's publish
	 * records for one platform (one query, memoised per request).
	 *
	 * @param string $platform Platform slug.
	 * @return array{by_id:array,by_url:array}
	 */
	private function build_publish_map( $platform ) {
		global $wpdb;
		$key  = Historification_CPT::META_PUBLISH_PREFIX . $platform;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", $key
		), ARRAY_A );
		$by_id  = array();
		$by_url = array();
		foreach ( (array) $rows as $r ) {
			$v = maybe_unserialize( $r['meta_value'] );
			if ( ! is_array( $v ) ) {
				continue;
			}
			$art = (int) $r['post_id'];
			if ( ! empty( $v['post_id'] ) ) {
				$by_id[ $this->norm_media_id( (string) $v['post_id'], $platform ) ] = $art;
			}
			if ( ! empty( $v['post_url'] ) ) {
				$by_url[ untrailingslashit( (string) $v['post_url'] ) ] = $art;
			}
		}
		return array( 'by_id' => $by_id, 'by_url' => $by_url );
	}

	/**
	 * Normalise a platform post id for comparison. Facebook ids arrive as
	 * `{page_id}_{post_id}` on one side and bare on the other, so strip the prefix
	 * for Facebook only — Instagram media ids and YouTube video ids can legitimately
	 * contain underscores and must NOT be split.
	 *
	 * @param string $id       Raw id.
	 * @param string $platform Platform slug.
	 * @return string
	 */
	private function norm_media_id( $id, $platform ) {
		$id = trim( (string) $id );
		if ( 'facebook' === $platform && '' !== $id && false !== strpos( $id, '_' ) ) {
			$parts = explode( '_', $id );
			$id    = end( $parts );
		}
		return $id;
	}

	/**
	 * Map one Graph-API Page post onto a unified insights row. The post id is
	 * normalised (the `{page_id}_` prefix is stripped) so it collides with the
	 * CSV "Post ID" for the same post — a sync refreshes that row in place.
	 *
	 * @param array $p     Post object from the backend.
	 * @param array $cache Short-code resolution cache (by reference).
	 * @return array
	 */
	private function fb_post_to_row( $p, &$cache ) {
		$metrics = isset( $p['metrics'] ) && is_array( $p['metrics'] ) ? $p['metrics'] : array();
		$caption = isset( $p['caption'] ) ? (string) $p['caption'] : '';
		$code    = $this->extract_short_code( $caption );
		// Strip the "{page_id}_" prefix so the id matches the CSV's bare Post ID.
		$raw_id  = isset( $p['post_id'] ) ? (string) $p['post_id'] : '';
		$parts   = explode( '_', $raw_id );
		$bare_id = end( $parts );
		$react   = isset( $p['reactions'] ) ? (int) $p['reactions'] : 0;
		$comm    = isset( $p['comments'] ) ? (int) $p['comments'] : 0;
		$shares  = isset( $p['shares'] ) ? (int) $p['shares'] : 0;
		return array(
			'fb_post_id'     => (string) $bare_id,
			'platform'       => 'facebook',
			'page_id'        => '',
			'page_name'      => 'Facebook',
			'post_url'       => isset( $p['permalink'] ) ? esc_url_raw( (string) $p['permalink'] ) : '',
			'post_type'      => isset( $p['post_type'] ) ? (string) $p['post_type'] : 'post',
			'caption'        => $caption,
			'short_code'     => $code,
			// Authoritative first: the plugin's own publish record. We match on the
			// feed-story id, the ATTACHED VIDEO id (what we actually store at publish
			// time — the story id differs), then the permalink; else the caption link.
			'post_id'        => $this->resolve_by_publish_record( 'facebook', $bare_id, isset( $p['permalink'] ) ? (string) $p['permalink'] : '' )
				?: $this->resolve_by_publish_record( 'facebook', isset( $p['attached_id'] ) ? (string) $p['attached_id'] : '', isset( $p['permalink'] ) ? (string) $p['permalink'] : '' )
				?: ( $code ? $this->resolve_post_id( $code, $cache ) : null ),
			'published_at'   => $this->parse_date( isset( $p['created_time'] ) ? (string) $p['created_time'] : '' ),
			'duration'       => 0,
			'comments'       => $comm,
			'impressions'    => isset( $metrics['impressions'] ) ? (int) $metrics['impressions'] : 0,
			'interactions'   => $react + $comm + $shares,
			'net_follows'    => 0,
			'reactions'      => $react,
			'saves'          => 0,
			'shares'         => $shares,
			'viewers'        => 0,
			// Real view count from the video node (reels/videos). 0 for non-video
			// posts or when Meta has no data yet.
			'views'          => isset( $p['views'] ) ? (int) $p['views'] : 0,
			'avg_seconds'    => 0.0,
			'seconds_viewed' => 0.0,
		);
	}

	/** Strip thousands separators / stray characters → numeric. */
	private function num( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return 0;
		}
		return (float) str_replace( array( ',', ' ' ), '', $raw );
	}

	/** "MM/DD/YYYY HH:MM" → "Y-m-d H:i:s" (site-agnostic; null if unparseable). */
	private function parse_date( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return null;
		}
		$ts = strtotime( $raw );
		return $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : null;
	}

	/**
	 * Extract the `/a/<code>` short code from a caption, if present.
	 *
	 * @param string $caption Post caption.
	 * @return string Short code or ''.
	 */
	private function extract_short_code( $caption ) {
		if ( preg_match( '#/a/([A-Za-z0-9]{1,12})#', (string) $caption, $m ) ) {
			return $m[1];
		}
		return '';
	}

	/**
	 * Resolve a short code → WordPress post id via the legacy short-links map.
	 *
	 * @param string $code  Short code.
	 * @param array  $cache Per-import resolution cache (by reference).
	 * @return int|null Post id or null when unknown/unresolvable.
	 */
	private function resolve_post_id( $code, &$cache ) {
		if ( array_key_exists( $code, $cache ) ) {
			return $cache[ $code ];
		}
		$pid = null;
		$map = get_option( HISTORIFICATION_OPT_SHORT_LINKS, array() );
		if ( is_array( $map ) && ! empty( $map[ $code ] ) ) {
			$target = (string) $map[ $code ];
			// Drop the UTM query string before resolving — url_to_postid()
			// matches on the permalink path only.
			$clean = strtok( $target, '?' );
			$found = url_to_postid( $clean );
			if ( $found ) {
				$pid = $found;
			}
		}
		$cache[ $code ] = $pid;
		return $pid;
	}

	/**
	 * Upsert one parsed row (keyed on fb_post_id).
	 *
	 * @param array $row Parsed row incl. short_code + post_id.
	 * @return bool
	 */
	private function upsert( $row ) {
		global $wpdb;
		// Preserve a manual/auto match across re-syncs: if this sync couldn't
		// resolve an article from the caption (post_id null) but the stored row
		// already has one, keep it — don't clobber earlier matching work.
		if ( empty( $row['post_id'] ) ) {
			$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT post_id FROM %i WHERE fb_post_id = %s', self::table(), $row['fb_post_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $existing ) {
				$row['post_id'] = (int) $existing;
			}
		}
		$data = array(
			'fb_post_id'     => $row['fb_post_id'],
			'platform'       => isset( $row['platform'] ) ? $row['platform'] : 'facebook',
			'page_id'        => $row['page_id'],
			'page_name'      => $row['page_name'],
			'post_url'       => $row['post_url'],
			'post_type'      => $row['post_type'],
			'caption'        => $row['caption'],
			'short_code'     => $row['short_code'],
			'post_id'        => $row['post_id'] ? (int) $row['post_id'] : null,
			'published_at'   => $row['published_at'],
			'duration'       => $row['duration'],
			'comments'       => $row['comments'],
			'impressions'    => $row['impressions'],
			'interactions'   => $row['interactions'],
			'net_follows'    => $row['net_follows'],
			'reactions'      => $row['reactions'],
			'saves'          => $row['saves'],
			'shares'         => $row['shares'],
			'viewers'        => $row['viewers'],
			'views'          => $row['views'],
			'avg_seconds'    => $row['avg_seconds'],
			'seconds_viewed' => $row['seconds_viewed'],
			'imported_at'    => gmdate( 'Y-m-d H:i:s' ),
		);
		$format = array(
			'%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s',
			'%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%f', '%f', '%s',
		);
		// REPLACE upserts on the fb_post_id primary key.
		return false !== $wpdb->replace( self::table(), $data, $format ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Engagement-only upsert for the Facebook Graph sync. Meta's API no longer
	 * reports per-post reach/views for photo/link posts, so a full upsert would
	 * clobber the CSV's view numbers with 0. Here we only refresh the live
	 * engagement columns (reactions/comments/shares/interactions) + metadata and
	 * DELIBERATELY preserve the row's reach/views/impressions from the CSV. A post
	 * the CSV never contained is inserted fresh (its views stay 0 until a CSV
	 * export includes it).
	 *
	 * @param array $row Parsed Facebook row.
	 * @return bool
	 */
	private function upsert_fb_engagement( $row ) {
		global $wpdb;
		$table    = self::table();
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT post_id, reactions, comments, shares FROM %i WHERE fb_post_id = %s AND platform = %s", $table, $row['fb_post_id'], 'facebook'
		), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( ! $existing ) {
			// Not from the CSV — insert the full row (no view data to protect).
			return $this->upsert( $row );
		}

		// Keep any existing manual/auto match when this sync didn't resolve one.
		if ( empty( $row['post_id'] ) && ! empty( $existing['post_id'] ) ) {
			$row['post_id'] = (int) $existing['post_id'];
		}

		// Coalesce each engagement metric: take the API value only when it's
		// non-zero, else keep the stored (CSV) value. Meta's API sometimes returns
		// 0 for a metric it can't read (e.g. per-post comments), and we must never
		// wipe a real CSV number to 0.
		$react = (int) $row['reactions'] > 0 ? (int) $row['reactions'] : (int) $existing['reactions'];
		$comm  = (int) $row['comments']  > 0 ? (int) $row['comments']  : (int) $existing['comments'];
		$share = (int) $row['shares']    > 0 ? (int) $row['shares']    : (int) $existing['shares'];

		$data = array(
			'reactions'    => $react,
			'comments'     => $comm,
			'shares'       => $share,
			'interactions' => $react + $comm + $share,
			'caption'      => $row['caption'],
			'post_url'     => $row['post_url'],
			'post_type'    => $row['post_type'],
			'short_code'   => $row['short_code'],
			'imported_at'  => gmdate( 'Y-m-d H:i:s' ),
		);
		$format = array( '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' );
		if ( ! empty( $row['post_id'] ) ) {
			$data['post_id'] = (int) $row['post_id'];
			$format[]        = '%d';
		}
		// Views now come live from the video node (reels/videos). Write them when the
		// API reports a real number (>0); a 0 preserves any legacy value we may hold.
		if ( (int) $row['views'] > 0 ) {
			$data['views'] = (int) $row['views'];
			$format[]      = '%d';
		}
		// impressions / net_follows / saves / viewers / avg_seconds / seconds_viewed
		// are intentionally NOT written — any legacy values stay.
		return false !== $wpdb->update( $table, $data, array( 'fb_post_id' => $row['fb_post_id'], 'platform' => 'facebook' ), $format, array( '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	// ── Queries (consumed by the views) ──────────────────────────────────────

	/**
	 * Whether any insights have been imported yet.
	 *
	 * @return bool
	 */
	public static function has_data() {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $table ) ) > 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Follower / subscriber counts recorded at each network's last sync (0 if that
	 * network was never synced). Account-level, stored as options (the per-post
	 * table can't hold them), refreshed each time that network's sync runs.
	 */
	public static function ig_followers() {
		return (int) get_option( 'historification_ig_followers', 0 );
	}
	public static function fb_followers() {
		return (int) get_option( 'historification_fb_followers', 0 );
	}
	public static function yt_subscribers() {
		return (int) get_option( 'historification_yt_subscribers', 0 );
	}

	/**
	 * When a network was last synced (Unix ts), or 0 if never.
	 *
	 * @param string $net instagram|facebook|youtube (or ig|fb|yt).
	 * @return int
	 */
	public static function last_synced( $net ) {
		$key = array(
			'instagram' => 'ig', 'ig' => 'ig',
			'facebook'  => 'fb', 'fb' => 'fb',
			'youtube'   => 'yt', 'yt' => 'yt',
		);
		$short = isset( $key[ $net ] ) ? $key[ $net ] : $net;
		return (int) get_option( 'historification_' . $short . '_synced_at', 0 );
	}

	/**
	 * A short "Last synced …" label for a network's card, or '' if never synced.
	 *
	 * @param string $net Network key.
	 * @return string
	 */
	public static function last_synced_label( $net ) {
		$ts = self::last_synced( $net );
		if ( $ts <= 0 ) {
			return __( 'Not synced yet.', 'historification' );
		}
		return sprintf(
			/* translators: %s: human date/time, e.g. "16 Jul 2026, 14:30" */
			__( 'Last synced: %s', 'historification' ),
			wp_date( 'j M Y, H:i', $ts )
		);
	}

	/**
	 * Combined audience across every connected network — Instagram followers +
	 * Facebook Page followers + YouTube subscribers. Powers the "Followers" tile.
	 *
	 * @return int
	 */
	public static function total_followers() {
		return self::ig_followers() + self::fb_followers() + self::yt_subscribers();
	}

	/**
	 * Whether YouTube Analytics is actually returning data (any stored video has
	 * shares or watch-time). Drives the "reconnect for shares/watch-time" note —
	 * once it's live, the note is hidden.
	 *
	 * @return bool
	 */
	public static function yt_analytics_active() {
		global $wpdb;
		$t = self::table();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE platform = 'youtube' AND ( shares > 0 OR seconds_viewed > 0 )", $t ) ) > 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** Per-network follower counts, for the "X followers" line on each source card. */
	public static function followers_by_network() {
		return array(
			'instagram' => self::ig_followers(),
			'facebook'  => self::fb_followers(),
			'youtube'   => self::yt_subscribers(),
		);
	}

	/**
	 * Row count per platform plus the total (drives the platform toggle tabs).
	 *
	 * @return array{all:int,facebook:int,instagram:int}
	 */
	public static function platform_counts() {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT platform, COUNT(*) AS n FROM %i GROUP BY platform", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$out   = array( 'all' => 0, 'facebook' => 0, 'instagram' => 0, 'youtube' => 0 );
		foreach ( (array) $rows as $r ) {
			$n = (int) $r->n;
			$out['all'] += $n;
			if ( isset( $out[ $r->platform ] ) ) {
				$out[ $r->platform ] += $n;
			}
		}
		return $out;
	}

	/**
	 * Per-article aggregates (one row per matched post), ranked.
	 *
	 * @param string $order_by One of self::METRICS or 'avg_seconds'.
	 * @param int    $limit    0 = no limit.
	 * @return array<int,object> Rows with post_id + summed metrics + posts count.
	 */
	public static function by_article( $order_by = 'views', $limit = 0, $platform = '' ) {
		global $wpdb;
		$table  = self::table();
		$allowed = array_merge( self::METRICS, array( 'avg_seconds', 'seconds_viewed' ) );
		if ( ! in_array( $order_by, $allowed, true ) ) {
			$order_by = 'views';
		}
		$agg = self::sum_select();
		$avg = 'avg_seconds' === $order_by ? 'AVG(avg_seconds)' : "SUM({$order_by})";
		$sql = "SELECT post_id, COUNT(*) AS fb_posts, {$agg}, AVG(avg_seconds) AS avg_seconds
			FROM {$table} WHERE post_id IS NOT NULL" . self::platform_clause( $platform ) . " GROUP BY post_id ORDER BY {$avg} DESC";
		if ( $limit > 0 ) {
			$sql .= $wpdb->prepare( ' LIMIT %d', $limit );
		}
		return $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Imported rows that couldn't be matched to an article.
	 *
	 * @return array<int,object>
	 */
	public static function unmatched( $platform = '' ) {
		global $wpdb;
		$table = self::table();
		// Table name is from $wpdb->prefix; platform_clause() is allow-listed + esc_sql'd.
		return $wpdb->get_results( "SELECT fb_post_id, platform, page_name, post_url, post_type, caption, short_code, published_at, impressions, reactions, shares, views FROM {$table} WHERE post_id IS NULL" . self::platform_clause( $platform ) . ' ORDER BY views DESC, impressions DESC' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Site-wide totals across every imported row (matched + unmatched).
	 *
	 * @return object Summed metrics + row/matched counts.
	 */
	public static function totals( $platform = '' ) {
		global $wpdb;
		$table = self::table();
		$agg   = self::sum_select();
		$row   = $wpdb->get_row( "SELECT COUNT(*) AS fb_posts, SUM(post_id IS NOT NULL) AS matched, {$agg}, AVG(avg_seconds) AS avg_seconds FROM {$table} WHERE 1=1" . self::platform_clause( $platform ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
		return $row ? $row : (object) array();
	}

	/**
	 * Aggregated metrics for a single post (editor card + Articles column).
	 *
	 * @param int $post_id Post id.
	 * @return object|null
	 */
	public static function stats_for_post( $post_id, $platform = '' ) {
		global $wpdb;
		$table = self::table();
		$agg   = self::sum_select();
		$sql   = "SELECT COUNT(*) AS fb_posts, {$agg}, AVG(avg_seconds) AS avg_seconds FROM {$table} WHERE post_id = %d" . self::platform_clause( $platform );
		return $wpdb->get_row( $wpdb->prepare( $sql, $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Aggregated metrics for many posts at once (Articles list — one query).
	 *
	 * @param int[] $post_ids Post ids.
	 * @return array<int,object> Keyed by post_id.
	 */
	public static function stats_for_posts( array $post_ids, $platform = '' ) {
		$post_ids = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
		if ( ! $post_ids ) {
			return array();
		}
		global $wpdb;
		$table = self::table();
		$agg   = self::sum_select();
		$in    = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$sql   = $wpdb->prepare( "SELECT post_id, {$agg}, AVG(avg_seconds) AS avg_seconds FROM {$table} WHERE post_id IN ({$in})" . self::platform_clause( $platform ) . ' GROUP BY post_id', $post_ids ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out   = array();
		foreach ( (array) $wpdb->get_results( $sql ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
			$out[ (int) $r->post_id ] = $r;
		}
		return $out;
	}

	/**
	 * A safe SQL platform filter, e.g. " AND platform = 'instagram'", or '' for
	 * all platforms. Platform is whitelisted against self::PLATFORMS.
	 *
	 * @param string $platform '' | 'facebook' | 'instagram'.
	 * @param string $keyword  'AND' or 'WHERE'.
	 * @return string
	 */
	private static function platform_clause( $platform, $keyword = 'AND' ) {
		if ( ! isset( self::PLATFORMS[ $platform ] ) ) {
			return '';
		}
		return " {$keyword} platform = '" . esc_sql( $platform ) . "'";
	}

	/** The `SUM(col) AS col` list shared by the aggregate queries. */
	private static function sum_select() {
		$parts = array();
		foreach ( self::METRICS as $m ) {
			$parts[] = "SUM({$m}) AS {$m}";
		}
		return implode( ', ', $parts );
	}

	/** Human label for a metric column. */
	public static function metric_label( $key ) {
		$labels = array(
			'views'        => __( 'Views', 'historification' ),
			'impressions'  => __( 'Impressions', 'historification' ),
			'reactions'    => __( 'Reactions', 'historification' ),
			'shares'       => __( 'Shares', 'historification' ),
			'saves'        => __( 'Saves', 'historification' ),
			'comments'     => __( 'Comments', 'historification' ),
			'interactions' => __( 'Interactions', 'historification' ),
			'net_follows'  => __( 'New follows', 'historification' ),
			'viewers'      => __( 'Viewers', 'historification' ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : ucfirst( str_replace( '_', ' ', $key ) );
	}

	// ── Render ───────────────────────────────────────────────────────────────

	public function render_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		$has_links = (bool) get_option( HISTORIFICATION_OPT_SHORT_LINKS );
		$sort      = isset( $_GET['sort'] ) ? sanitize_key( wp_unslash( $_GET['sort'] ) ) : 'views'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		// Platform filter ('' = all). Validated against the supported set.
		$platform  = isset( $_GET['platform'] ) ? sanitize_key( wp_unslash( $_GET['platform'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( self::PLATFORMS[ $platform ] ) ) {
			$platform = '';
		}
		$has_data  = self::has_data();
		$totals    = $has_data ? self::totals( $platform ) : null;
		$articles  = $has_data ? self::by_article( $sort, 0, $platform ) : array();
		$unmatched = $has_data ? self::unmatched( $platform ) : array();
		// Per-platform import state, so the page can show the right CTA.
		$counts    = self::platform_counts();
		// Is Instagram connected? (gates the Sync button.)
		$status      = historification()->api->is_configured() ? historification()->api->oauth_status() : null;
		$ig_connected = is_array( $status ) && ! empty( $status['instagram'] );
		$fb_connected = is_array( $status ) && ! empty( $status['facebook'] );
		$yt_connected = is_array( $status ) && ! empty( $status['youtube'] );
		$summary   = get_transient( 'historification_insights_import_' . get_current_user_id() );
		if ( $summary ) {
			delete_transient( 'historification_insights_import_' . get_current_user_id() );
		}
		include HISTORIFICATION_DIR . 'admin/views/insights.php';
	}

	/** Pretty-print a number for the views (e.g. 12,300). */
	public static function fmt( $n ) {
		return number_format_i18n( (float) $n );
	}
	/**
	 * Make sure the daily sync is registered exactly once. Uses Action Scheduler
	 * when it is available (WooCommerce ships it) and falls back to wp-cron, the
	 * same pattern as the publishing sweep in [[class-scheduler]].
	 */
	public function ensure_daily_sync_scheduled() {
		if ( ! self::auto_sync_enabled() ) {
			self::clear_daily_sync();
			return;
		}
		if ( function_exists( 'as_schedule_recurring_action' ) && function_exists( 'as_next_scheduled_action' ) ) {
			if ( false === as_next_scheduled_action( self::DAILY_ACTION ) ) {
				as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::DAILY_ACTION, array(), 'historification' );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::DAILY_ACTION ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_ACTION );
		}
	}

	/** Remove the daily sync (deactivation, or the setting switched off). */
	public static function clear_daily_sync() {
		$ts = wp_next_scheduled( self::DAILY_ACTION );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::DAILY_ACTION );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::DAILY_ACTION );
		}
	}

	/** Whether the automatic daily sync is switched on (default: yes). */
	public static function auto_sync_enabled() {
		return '0' !== get_option( HISTORIFICATION_OPT_AUTO_INSIGHTS, '1' );
	}

	/**
	 * The daily job: refresh every CONNECTED network, one after another.
	 *
	 * Networks that aren't connected are skipped rather than attempted, so a site
	 * using only YouTube doesn't log a daily Instagram failure. Each network is
	 * independent — one failing never stops the others. The outcome is stored so
	 * the Insights page can show when the last automatic run happened and why it
	 * failed, if it did.
	 */
	public function run_daily_sync() {
		$api = historification()->api;
		if ( ! $api || ! $api->is_configured() ) {
			return;
		}
		$status = $api->oauth_status();
		if ( is_wp_error( $status ) ) {
			update_option( 'historification_auto_insights_last', array(
				'at'     => time(),
				'result' => array( 'error' => $status->get_error_message() ),
			), false );
			return;
		}

		$outcome = array();
		$jobs    = array(
			'instagram' => 'sync_instagram_now',
			'facebook'  => 'sync_facebook_now',
			'youtube'   => 'sync_youtube_now',
		);
		foreach ( $jobs as $platform => $method ) {
			if ( empty( $status[ $platform ] ) ) {
				$outcome[ $platform ] = 'not connected';
				continue;
			}
			$res = $this->$method();
			if ( is_wp_error( $res ) ) {
				$outcome[ $platform ] = 'failed: ' . $res->get_error_message();
				continue;
			}
			$synced = 0;
			foreach ( array( 'ig_synced', 'fb_synced', 'yt_synced' ) as $k ) {
				if ( isset( $res[ $k ] ) ) {
					$synced = (int) $res[ $k ];
				}
			}
			$outcome[ $platform ] = sprintf( '%d post(s), %d matched', $synced, isset( $res['matched'] ) ? (int) $res['matched'] : 0 );
		}

		update_option( 'historification_auto_insights_last', array(
			'at'     => time(),
			'result' => $outcome,
		), false );
	}
}
