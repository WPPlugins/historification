<?php
/**
 * Media importer — pulls generated media into THIS WordPress.
 *
 * Architecture rule: the customer's WordPress owns its media. The
 * Historification backend stores generated files only transiently (they are
 * auto-deleted after a few days); as soon as a generation job succeeds, the
 * plugin downloads every file into wp-content/uploads and rewrites the post
 * meta to local URLs.
 *
 * Imports run in the background (WP-Cron), a few files per pass, so they
 * survive small PHP time limits on shared hosting.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Media {

	const CRON_HOOK      = 'historification_import_media';
	const FILES_PER_PASS = 4;

	public function __construct() {
		add_action( self::CRON_HOOK, array( $this, 'import' ) );
	}

	/**
	 * Queue a background import for a post (no-op if one is already queued).
	 *
	 * @param int $post_id Post id.
	 */
	public static function schedule_import( $post_id ) {
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( (int) $post_id ) ) ) {
			wp_schedule_single_event( time() + 5, self::CRON_HOOK, array( (int) $post_id ) );
		}
	}

	/**
	 * Whether a URL points outside this site (i.e. still backend-hosted).
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private static function is_external( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$site = wp_parse_url( home_url(), PHP_URL_HOST );
		return $host && $site && strtolower( $host ) !== strtolower( $site );
	}

	/**
	 * Import up to FILES_PER_PASS external media files for a post, then
	 * reschedule itself until everything is local.
	 *
	 * @param int $post_id Post id.
	 */
	public function import( $post_id ) {
		$post_id = (int) $post_id;
		if ( ! get_post( $post_id ) ) {
			return;
		}

		$budget  = self::FILES_PER_PASS;
		$changed = false;

		// Carousel images.
		$images = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		if ( is_array( $images ) ) {
			foreach ( $images as $i => $url ) {
				if ( $budget < 1 ) {
					break;
				}
				if ( ! self::is_external( $url ) ) {
					continue;
				}
				$local = $this->pull( $post_id, $url, 'carousel' );
				if ( $local ) {
					$images[ $i ] = $local;
					$changed      = true;
				}
				$budget--;
			}
			if ( $changed ) {
				update_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, $images );
			}
		}

		// Narrated video.
		$video = (string) get_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, true );
		if ( $budget > 0 && $video && self::is_external( $video ) ) {
			$local = $this->pull( $post_id, $video, 'video' );
			if ( $local ) {
				update_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, $local );
				$changed = true;
			}
			$budget--;
		}

		// Anything left? Run another pass shortly.
		if ( $this->has_external_media( $post_id ) ) {
			wp_schedule_single_event( time() + 15, self::CRON_HOOK, array( $post_id ) );
			return;
		}

		// Fully local now — note it on each component that has media.
		if ( is_array( $images ) && $images ) {
			Historification_CPT::log( $post_id, 'carousel', __( 'All images stored in this WordPress (uploads/historification).', 'historification' ) );
		}
		if ( $video ) {
			Historification_CPT::log( $post_id, 'video', __( 'Video stored in this WordPress (uploads/historification).', 'historification' ) );
		}
	}

	/**
	 * @param int $post_id Post id.
	 * @return bool True if any media URL still points off-site.
	 */
	private function has_external_media( $post_id ) {
		$images = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		if ( is_array( $images ) ) {
			foreach ( $images as $url ) {
				if ( self::is_external( $url ) ) {
					return true;
				}
			}
		}
		$video = (string) get_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, true );
		return $video && self::is_external( $video );
	}

	/**
	 * Download one file into uploads/historification/<post>/ and return its URL.
	 *
	 * @param int    $post_id   Post id.
	 * @param string $url       Remote URL.
	 * @param string $component Log component (carousel|video).
	 * @return string|false Local URL, or false on failure.
	 */
	private function pull( $post_id, $url, $component = 'carousel' ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$tmp = download_url( $url, 180 );
		if ( is_wp_error( $tmp ) ) {
			Historification_CPT::log( $post_id, $component, sprintf( 'Media import FAILED for %s: %s', basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ), $tmp->get_error_message() ) );
			return false;
		}

		$name = sanitize_file_name( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
		if ( '' === $name ) {
			$name = 'media-' . md5( $url );
		}

		$uploads = wp_upload_dir();
		$dir     = trailingslashit( $uploads['basedir'] ) . 'historification/' . $post_id;
		wp_mkdir_p( $dir );
		$dest = $dir . '/' . $name;

		// Same-name regeneration: overwrite is the intended behaviour.
		global $wp_filesystem;
		if ( ! $wp_filesystem instanceof WP_Filesystem_Base ) {
			WP_Filesystem();
		}
		if ( ! $wp_filesystem instanceof WP_Filesystem_Base ) {
			wp_delete_file( $tmp );
			return false;
		}
		if ( ! $wp_filesystem->move( $tmp, $dest, true ) ) {
			if ( ! $wp_filesystem->copy( $tmp, $dest, true ) ) {
				wp_delete_file( $tmp );
				return false;
			}
			wp_delete_file( $tmp );
		}
		$wp_filesystem->chmod( $dest, FS_CHMOD_FILE );

		return trailingslashit( $uploads['baseurl'] ) . 'historification/' . $post_id . '/' . $name;
	}
}
