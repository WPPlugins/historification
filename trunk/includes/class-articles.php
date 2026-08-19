<?php
/**
 * "Articles" admin page — manage the posts Historification generated.
 *
 * A dedicated submenu (separate from the dashboard) listing only posts marked
 * `_hsf_generated`, with status filters, media/publish status columns, and
 * pagination — the manage view for HSF content.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Articles {

	const PAGE_SLUG  = 'historification-articles';
	const PER_PAGE   = 20;

	/** Networks shown in the "Published to" column. */
	const NETWORKS = array( 'youtube' => 'YouTube', 'instagram' => 'Instagram', 'facebook' => 'Facebook' );

	public function __construct() {
		// Priority 9 (with the dashboard) so it sits right under "Dashboard".
		add_action( 'admin_menu', array( $this, 'register_menu' ), 9 );
		add_action( 'wp_ajax_historification_bulk_archive', array( $this, 'ajax_bulk_archive' ) );
	}

	/**
	 * Bulk-archive (move to Trash) the selected Historification articles. Used by
	 * the checkbox bulk action on the Articles page — e.g. to clear a batch of
	 * generated ideas that came out off-concept. Trash is restorable.
	 */
	public function ajax_bulk_archive() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
		$ids     = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array();
		$trashed = 0;
		$skipped_published = 0;
		foreach ( $ids as $id ) {
			if ( ! $id ) {
				continue;
			}
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			// Never archive an already-published article from here.
			if ( 'publish' === $post->post_status ) {
				$skipped_published++;
				continue;
			}
			// Safety: only ever trash Historification-generated posts the user can delete.
			if ( ! Historification_CPT::is_generated( $id ) || ! current_user_can( 'delete_post', $id ) ) {
				continue;
			}
			if ( wp_trash_post( $id ) ) {
				$trashed++;
			}
		}
		wp_send_json_success( array( 'trashed' => $trashed, 'skipped_published' => $skipped_published ) );
	}

	public function register_menu() {
		add_submenu_page(
			Historification_Settings::PARENT_SLUG,
			__( 'Historification Articles', 'historification' ),
			__( 'Articles', 'historification' ),
			'edit_posts',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * The status filter → post_status set it queries.
	 *
	 * @return array<string,array>
	 */
	private function status_filters() {
		return array(
			'all'       => array( 'label' => __( 'All', 'historification' ),                  'statuses' => array( 'publish', 'draft', 'pending', 'future', 'private' ) ),
			'scheduled' => array( 'label' => __( 'Scheduled to publishing', 'historification' ), 'statuses' => array( 'draft', 'pending' ), 'ready' => true ),
			'draft'     => array( 'label' => __( 'Drafts', 'historification' ),               'statuses' => array( 'draft', 'pending' ), 'ready' => false ),
			'publish'   => array( 'label' => __( 'Published', 'historification' ),            'statuses' => array( 'publish' ) ),
		);
	}

	/**
	 * Base meta query: only Historification-generated posts.
	 *
	 * @return array
	 */
	private function generated_meta_query() {
		return array(
			array( 'key' => Historification_CPT::META_GENERATED, 'value' => '1' ),
		);
	}

	/**
	 * Count of generated posts per status filter (for the filter tabs).
	 *
	 * @return array<string,int>
	 */
	private function counts() {
		$ids = get_posts( array(
			'post_type'              => Historification_CPT::supported_types(),
			'post_status'            => array( 'publish', 'draft', 'pending', 'future', 'private' ),
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_query'             => $this->generated_meta_query(),
		) );
		$counts = array( 'all' => 0, 'scheduled' => 0, 'draft' => 0, 'publish' => 0 );
		foreach ( $ids as $id ) {
			$counts['all']++;
			$status = get_post_status( $id );
			if ( 'publish' === $status ) {
				$counts['publish']++;
			} elseif ( 'draft' === $status || 'pending' === $status ) {
				// "Ready" (full carousel + video) → scheduled-to-publishing; the
				// rest are still drafts being worked on.
				if ( Historification_CPT::is_ready( $id ) ) {
					$counts['scheduled']++;
				} else {
					$counts['draft']++;
				}
			}
		}
		return $counts;
	}

	public function render_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$filters = $this->status_filters();
		$current = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all';
		if ( ! isset( $filters[ $current ] ) ) {
			$current = 'all';
		}
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;

		// Sort by scheduled date (newest first), then title (A→Z). Posts without
		// a scheduled date sort to the bottom, alphabetically among themselves.
		// We sort all matching ids in PHP, then re-query that exact order with
		// post__in so WordPress pagination keeps working.
		$ids = get_posts( array(
			'post_type'              => Historification_CPT::supported_types(),
			'post_status'            => $filters[ $current ]['statuses'],
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_query'             => $this->generated_meta_query(),
		) );
		// Scheduled-to-publishing vs Drafts is a readiness split (carousel + video),
		// not a post_status one — filter the draft set in PHP.
		if ( isset( $filters[ $current ]['ready'] ) ) {
			$want = (bool) $filters[ $current ]['ready'];
			$ids  = array_values( array_filter( $ids, function ( $id ) use ( $want ) {
				return Historification_CPT::is_ready( $id ) === $want;
			} ) );
		}
		usort( $ids, function ( $a, $b ) {
			$sa = (int) get_post_meta( $a, Historification_CPT::META_SCHEDULED_AT, true );
			$sb = (int) get_post_meta( $b, Historification_CPT::META_SCHEDULED_AT, true );
			if ( $sa !== $sb ) {
				return $sb <=> $sa; // scheduled date, descending.
			}
			return strcasecmp( get_the_title( $a ), get_the_title( $b ) ); // title, ascending.
		} );

		$query = new WP_Query( array(
			'post_type'      => Historification_CPT::supported_types(),
			'post_status'    => $filters[ $current ]['statuses'],
			'posts_per_page' => self::PER_PAGE,
			'paged'          => $paged,
			'post__in'       => $ids ? $ids : array( 0 ),
			'orderby'        => 'post__in',
			'meta_query'     => $this->generated_meta_query(),
		) );

		$counts   = $this->counts();
		$networks = self::NETWORKS;
		// Facebook performance for the posts on this page (one query).
		$fb_map   = class_exists( 'Historification_Insights' )
			? Historification_Insights::stats_for_posts( wp_list_pluck( $query->posts, 'ID' ) )
			: array();

		include HISTORIFICATION_DIR . 'admin/views/articles.php';
		wp_reset_postdata();
	}

	/**
	 * Render the media + publish columns for one post (shared by the view).
	 *
	 * @param int $post_id Post id.
	 * @return array{carousel:string,full:bool,has_video:bool,networks:string[]}
	 */
	public static function row_media( $post_id ) {
		$images = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		$live   = is_array( $images ) ? count( array_filter( $images ) ) : 0;
		$video  = Historification_CPT::has_video( $post_id );

		$nets = array();
		foreach ( array_keys( self::NETWORKS ) as $slug ) {
			$rec = get_post_meta( $post_id, Historification_CPT::META_PUBLISH_PREFIX . $slug, true );
			if ( is_array( $rec ) && ! empty( $rec['post_url'] ) ) {
				$nets[] = self::NETWORKS[ $slug ];
			}
		}
		return array(
			'carousel'       => $live > 0 ? sprintf( '%d/10', $live ) : '&mdash;',
			'carousel_count' => $live,
			'full'           => $live >= 10,
			'has_video'      => $video,
			'networks'       => $nets,
		);
	}
}
