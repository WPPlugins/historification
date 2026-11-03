<?php
/**
 * Top-level menu + dashboard page (usage, connections, recent activity).
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Dashboard {

	/** @var Historification_Api_Client */
	private $api;

	public function __construct( Historification_Api_Client $api ) {
		$this->api = $api;
		// Priority 9 so the top-level menu exists before submenus (settings,
		// CPT) attach to it.
		add_action( 'admin_menu', array( $this, 'register_menu' ), 9 );
	}

	public function register_menu() {
		add_menu_page(
			__( 'Historification', 'historification' ),
			__( 'Historification', 'historification' ),
			'manage_options',
			Historification_Settings::PARENT_SLUG,
			array( $this, 'render_page' ),
			'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyNTYgMjU2Ij48cGF0aCBmaWxsPSJibGFjayIgZD0iTTU4IDYxYTkgOSAwIDAgMSA5LTloMTZhOSA5IDAgMCAxIDkgOXYxMzRhOSA5IDAgMCAxLTkgOUg2N2E5IDkgMCAwIDEtOS05ek0xNjQgNjFhOSA5IDAgMCAxIDktOWgxNmE5IDkgMCAwIDEgOSA5djEzNGE5IDkgMCAwIDEtOSA5aC0xNmE5IDkgMCAwIDEtOS05ek0xMDQgOTR2NjhsNTItMzR6Ii8+PC9zdmc+',
			26
		);
		add_submenu_page(
			Historification_Settings::PARENT_SLUG,
			__( 'Dashboard', 'historification' ),
			__( 'Dashboard', 'historification' ),
			'manage_options',
			Historification_Settings::PARENT_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$configured = $this->api->is_configured();
		$account    = $configured ? $this->api->get_account() : null;
		$status     = $configured ? $this->api->oauth_status() : null;
		$stats      = $this->compute_stats();

		include HISTORIFICATION_DIR . 'admin/views/dashboard.php';
	}

	/**
	 * Pipeline + output counts across all Historification posts. One query
	 * (ids only; WP_Query primes the meta cache) then a cheap meta scan — the
	 * post volume per site is small (tens to low hundreds).
	 *
	 * @return array{
	 *   draft:int, draft_carousel:int, draft_video:int, draft_ready:int, draft_published:int,
	 *   scheduled:int, published:int, total:int, net:array<string,int>
	 * }
	 */
	private function compute_stats() {
		$q = new WP_Query( array(
			'post_type'              => Historification_CPT::supported_types(),
			'post_status'            => array( 'draft', 'pending', 'future', 'publish' ),
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			// Only content Historification made, matching the Articles page; a site's
			// older posts are not part of the production numbers.
			'meta_query'             => array(
				array( 'key' => Historification_CPT::META_GENERATED, 'value' => '1' ),
			),
		) );

		$networks = array( 'youtube', 'instagram', 'facebook' );
		$stats = array(
			'draft' => 0, 'draft_carousel' => 0, 'draft_video' => 0, 'draft_ready' => 0,
			'draft_published' => 0, 'scheduled' => 0, 'published' => 0, 'total' => 0,
			'net' => array( 'youtube' => 0, 'instagram' => 0, 'facebook' => 0 ),
		);

		foreach ( $q->posts as $pid ) {
			$stats['total']++;
			$status = get_post_status( $pid );

			$images    = get_post_meta( $pid, Historification_CPT::META_CAROUSEL_IMAGES, true );
			$live      = is_array( $images ) ? count( array_filter( $images ) ) : 0;
			$full      = $live >= 10;
			$has_video = (bool) get_post_meta( $pid, Historification_CPT::META_VIDEO_URL, true );

			$published_to = 0;
			foreach ( $networks as $slug ) {
				$rec = get_post_meta( $pid, Historification_CPT::META_PUBLISH_PREFIX . $slug, true );
				if ( is_array( $rec ) && ! empty( $rec['post_url'] ) ) {
					$stats['net'][ $slug ]++;
					$published_to++;
				}
			}

			if ( 'draft' === $status || 'pending' === $status ) {
				$stats['draft']++;
				if ( $full ) {
					$stats['draft_carousel']++;
				}
				if ( $has_video ) {
					$stats['draft_video']++;
				}
				if ( Historification_CPT::is_ready( $pid ) ) {
					$stats['draft_ready']++;
				}
				if ( $published_to > 0 ) {
					$stats['draft_published']++;
				}
				// Scheduling is tracked by meta on drafts (the sweep publishes
				// them at the slot), not the WP 'future' status.
				if ( (int) get_post_meta( $pid, Historification_CPT::META_SCHEDULED_AT, true ) > 0 ) {
					$stats['scheduled']++;
				}
			} elseif ( 'future' === $status ) {
				$stats['scheduled']++;
			} elseif ( 'publish' === $status ) {
				$stats['published']++;
			}
		}
		wp_reset_postdata();
		return $stats;
	}
}
