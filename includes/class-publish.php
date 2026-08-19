<?php
/**
 * AJAX publishing handlers: start a publish (generating a per-platform caption
 * first) and poll its status.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Publish {

	/** @var Historification_Api_Client */
	private $api;

	public function __construct( Historification_Api_Client $api ) {
		$this->api = $api;
		add_action( 'wp_ajax_historification_publish', array( $this, 'ajax_publish' ) );
		add_action( 'wp_ajax_historification_poll_publish', array( $this, 'ajax_poll_publish' ) );
		add_action( 'wp_ajax_historification_publish_carousel', array( $this, 'ajax_publish_carousel' ) );
		add_action( 'wp_ajax_historification_generate_caption', array( $this, 'ajax_generate_caption' ) );
		add_action( 'wp_ajax_historification_verify_ig', array( $this, 'ajax_verify_ig' ) );
		add_action( 'wp_ajax_historification_verify_publish', array( $this, 'ajax_verify_publish' ) );
		// Poll in-flight auto-publishes on the recurring sweep (records post URLs).
		add_action( Historification_Scheduler::ACTION, array( $this, 'reconcile_auto_publishes' ) );
	}

	/**
	 * When an article goes live, publish its narrated video to every connected
	 * network not already posted to. Captions are AI-generated per network (with
	 * a title+link fallback). Called by the scheduled publish sweep.
	 *
	 * @param int $post_id Article post id.
	 */
	public function auto_publish_video( $post_id ) {
		if ( '1' !== get_option( HISTORIFICATION_OPT_AUTO_SOCIAL, '1' ) ) {
			return;
		}
		if ( empty( get_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, true ) ) ) {
			return; // nothing to publish
		}
		$status = $this->api->oauth_status();
		if ( ! is_array( $status ) ) {
			return; // backend unreachable — a later sweep can still pick it up
		}
		$started = false;
		foreach ( Historification_OAuth::PLATFORMS as $platform ) {
			if ( empty( $status[ $platform ] ) ) {
				continue; // network not connected
			}
			$rec = get_post_meta( $post_id, Historification_CPT::META_PUBLISH_PREFIX . $platform, true );
			if ( is_array( $rec ) && ( ! empty( $rec['post_url'] ) || 'pending' === ( isset( $rec['status'] ) ? $rec['status'] : '' ) ) ) {
				continue; // already published or in-flight
			}
			$res = $this->do_publish( $post_id, $platform ); // auto-generates the caption
			if ( ! is_wp_error( $res ) ) {
				$started = true;
			}
		}
		if ( $started ) {
			update_post_meta( $post_id, '_hsf_autosocial_pending', time() );
		}
	}

	/**
	 * Poll any in-flight auto-publishes and persist their results, so the
	 * "Published to" column fills in once each network confirms. Clears the
	 * pending marker when everything resolves (or after 24h, to stop polling
	 * stuck jobs). Runs on the recurring sweep.
	 */
	public function reconcile_auto_publishes() {
		$ids = get_posts( array(
			'post_type'      => Historification_CPT::supported_types(),
			'post_status'    => array( 'publish', 'draft', 'pending' ),
			'posts_per_page' => 30,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array( array( 'key' => '_hsf_autosocial_pending', 'compare' => 'EXISTS' ) ),
		) );
		foreach ( $ids as $pid ) {
			$started_at = (int) get_post_meta( $pid, '_hsf_autosocial_pending', true );
			$still_pending = false;
			foreach ( Historification_OAuth::PLATFORMS as $platform ) {
				$rec = get_post_meta( $pid, Historification_CPT::META_PUBLISH_PREFIX . $platform, true );
				if ( ! is_array( $rec ) || empty( $rec['publish_id'] ) || ! empty( $rec['post_url'] ) ) {
					continue;
				}
				if ( 'pending' === ( isset( $rec['status'] ) ? $rec['status'] : '' ) ) {
					if ( ! $this->persist_publish_result( $pid, $platform, $rec['publish_id'] ) ) {
						$still_pending = true;
					}
				}
			}
			if ( ! $still_pending || ( time() - $started_at ) > DAY_IN_SECONDS ) {
				delete_post_meta( $pid, '_hsf_autosocial_pending' );
			}
		}
	}

	/**
	 * Poll one publish and persist its outcome (server-side twin of ajax_poll_publish).
	 *
	 * @return bool True if the publish reached a terminal state (succeeded/failed).
	 */
	private function persist_publish_result( $post_id, $platform, $publish_id ) {
		$pub = $this->api->get_publish( $publish_id );
		if ( is_wp_error( $pub ) ) {
			return false; // transient — retry next sweep
		}
		$status = isset( $pub['status'] ) ? $pub['status'] : 'pending';
		if ( 'succeeded' === $status ) {
			update_post_meta( $post_id, Historification_CPT::META_PUBLISH_PREFIX . $platform, array(
				'publish_id' => $publish_id,
				'status'     => 'succeeded',
				'post_url'   => isset( $pub['post_url'] ) ? esc_url_raw( $pub['post_url'] ) : '',
				'post_id'    => isset( $pub['post_id'] ) ? sanitize_text_field( $pub['post_id'] ) : '',
			) );
			Historification_CPT::log( $post_id, 'video', sprintf(
				/* translators: 1: network, 2: post URL */
				__( 'Auto-published narrated video to %1$s: %2$s', 'historification' ),
				ucfirst( $platform ), isset( $pub['post_url'] ) ? $pub['post_url'] : ''
			) );
			return true;
		}
		if ( 'failed' === $status ) {
			Historification_CPT::log( $post_id, 'video', sprintf(
				/* translators: 1: network, 2: error message */
				__( 'Auto-publish to %1$s failed: %2$s', 'historification' ),
				ucfirst( $platform ), isset( $pub['error_message'] ) ? $pub['error_message'] : ''
			) );
			// Reset the record so it can be retried manually from the editor.
			delete_post_meta( $post_id, Historification_CPT::META_PUBLISH_PREFIX . $platform );
			return true;
		}
		return false; // still running
	}

	/** Back-compat: the IG carousel row verifies its own record. */
	public function ajax_verify_ig() {
		$this->verify_record( $this->guard(), 'ig_carousel' );
	}

	/** Generic: verify a video publish for one network (youtube|instagram|facebook). */
	public function ajax_verify_publish() {
		$post_id  = $this->guard();
		$platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';
		if ( ! in_array( $platform, Historification_OAuth::PLATFORMS, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unsupported network.', 'historification' ) ) );
		}
		$this->verify_record( $post_id, $platform );
	}

	/**
	 * Re-check a publish record; if the post was deleted on the platform, drop
	 * the record so the row reverts to unpublished. Network errors never revert.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     Publish-record key ('ig_carousel' or a network slug).
	 */
	private function verify_record( $post_id, $key ) {
		$component = ( 'ig_carousel' === $key ) ? 'carousel' : 'video';
		$noun      = ( 'ig_carousel' === $key ) ? __( 'Instagram carousel', 'historification' ) : ucfirst( $key );
		$rec       = get_post_meta( $post_id, Historification_CPT::META_PUBLISH_PREFIX . $key, true );
		if ( ! is_array( $rec ) || empty( $rec['publish_id'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No post on record.', 'historification' ) ) );
		}
		$res = $this->api->verify_publish( $rec['publish_id'] );
		if ( is_wp_error( $res ) ) {
			$this->fail( $res );
		}
		$live    = ! empty( $res['live'] );
		$checked = ! empty( $res['checked'] );

		if ( ! $live && $checked ) {
			delete_post_meta( $post_id, Historification_CPT::META_PUBLISH_PREFIX . $key );
			Historification_CPT::log( $post_id, $component, sprintf(
				/* translators: %s: network/format */
				__( '%s post is no longer live — reverted to unpublished.', 'historification' ), $noun
			) );
			wp_send_json_success( array( 'reverted' => true ) );
		}
		if ( ! $checked ) {
			Historification_CPT::log( $post_id, $component, sprintf(
				/* translators: %s: network/format */
				__( 'Could not reach %s to verify the post — left as published.', 'historification' ), $noun
			) );
			wp_send_json_success( array( 'reverted' => false, 'checked' => false ) );
		}
		Historification_CPT::log( $post_id, $component, sprintf(
			/* translators: %s: network/format */
			__( 'Verified: %s post is still live.', 'historification' ), $noun
		) );
		wp_send_json_success( array( 'reverted' => false, 'live' => true, 'checked' => true ) );
	}

	/**
	 * Generate an AI caption for a platform (costs 1 credit on the backend).
	 */
	/**
	 * The site's editable social-caption instructions (empty = backend default).
	 * Lets a client shape captions per site — e.g. mandatory hashtags to widen
	 * reach — without affecting other tenants.
	 *
	 * @return string
	 */
	public static function caption_prompt() {
		$p = get_option( HISTORIFICATION_OPT_CAPTION_PROMPT, '' );
		return is_string( $p ) ? trim( $p ) : '';
	}

	public function ajax_generate_caption() {
		$post_id  = $this->guard();
		$platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : 'instagram';
		$max      = isset( $_POST['max_chars'] ) ? absint( $_POST['max_chars'] ) : 0;
		$post     = get_post( $post_id );
		if ( ! $post ) {
			wp_send_json_error( array( 'message' => __( 'Post not found.', 'historification' ) ) );
		}
		$result = $this->api->generate_caption(
			$post->post_title, $post->post_content, $platform, Historification_CPT::public_permalink( $post_id ),
			$max > 0 ? $max : null, self::caption_prompt()
		);
		if ( is_wp_error( $result ) ) {
			Historification_CPT::log( $post_id, 'video', sprintf(
				'Caption generation FAILED (%s): %s', $result->get_error_code(), $result->get_error_message()
			) );
			$this->fail( $result );
		}
		$caption = isset( $result['caption'] ) ? $result['caption'] : '';
		// A plain generation becomes the shared caption for every network; a
		// length-capped "shorter version" is for that one network only.
		if ( $max <= 0 ) {
			update_post_meta( $post_id, Historification_CPT::META_CAPTION, $caption );
			Historification_CPT::log( $post_id, 'video', __( 'AI caption generated (1 credit) — shared across all networks.', 'historification' ) );
		} else {
			Historification_CPT::log( $post_id, 'video', sprintf(
				/* translators: 1: platform, 2: char limit */
				__( 'Shorter caption generated for %1$s (≤%2$d chars, 1 credit).', 'historification' ),
				ucfirst( $platform ), $max
			) );
		}
		wp_send_json_success( array( 'caption' => $caption, 'shared' => ( $max <= 0 ) ) );
	}

	/**
	 * Publish the image carousel as an Instagram carousel post (album).
	 * Stored under its own meta key ('ig_carousel') so the video publish to
	 * Instagram is tracked separately.
	 */
	public function ajax_publish_carousel() {
		$post_id = $this->guard();
		$post    = get_post( $post_id );
		$images  = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		$images  = is_array( $images ) ? array_values( array_filter( $images ) ) : array();
		if ( count( $images ) < 2 ) {
			wp_send_json_error( array( 'message' => __( 'A carousel post needs at least 2 images.', 'historification' ) ) );
		}

		// Use the caption the editor supplied; fall back to a simple default.
		$caption_text = isset( $_POST['caption'] ) ? sanitize_textarea_field( wp_unslash( $_POST['caption'] ) ) : '';
		if ( '' === trim( $caption_text ) ) {
			$caption_text = $post->post_title . "\n\n" . Historification_CPT::public_permalink( $post_id );
		}

		$result = $this->api->publish( 'instagram', array(
			'media'      => 'carousel',
			'images'     => $images,
			'caption'    => $caption_text,
			'title'      => $post->post_title,
			'article_id' => (string) $post_id,
		) );
		if ( is_wp_error( $result ) ) {
			Historification_CPT::log( $post_id, 'carousel', sprintf(
				'Instagram carousel publish FAILED to start (%s): %s',
				$result->get_error_code(), $result->get_error_message()
			) );
			$this->fail( $result );
		}

		Historification_CPT::log( $post_id, 'carousel', sprintf(
			'Instagram carousel publish %s started (%d images).',
			$result['publish_id'], count( $images )
		) );
		// Keep the caption so it survives if the post is later removed from IG.
		update_post_meta( $post_id, Historification_CPT::META_CAPTION, $caption_text );
		update_post_meta( $post_id, Historification_CPT::META_PUBLISH_PREFIX . 'ig_carousel', array(
			'publish_id' => sanitize_text_field( $result['publish_id'] ),
			'status'     => 'pending',
		) );
		wp_send_json_success( array( 'publish_id' => $result['publish_id'], 'platform' => 'ig_carousel' ) );
	}

	private function guard() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
		return $post_id;
	}

	private function fail( WP_Error $err ) {
		wp_send_json_error( array( 'code' => $err->get_error_code(), 'message' => $err->get_error_message() ) );
	}

	/**
	 * Kick off a publish to one platform. Generates the caption server-side so
	 * each network gets length-appropriate copy, then enqueues the publish.
	 */
	public function ajax_publish() {
		$post_id  = $this->guard();
		$platform = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';
		$post     = get_post( $post_id );
		$video_url = get_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, true );

		if ( ! in_array( $platform, Historification_OAuth::PLATFORMS, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unsupported network.', 'historification' ) ) );
		}
		if ( empty( $video_url ) ) {
			wp_send_json_error( array( 'message' => __( 'No narrated video to publish.', 'historification' ) ) );
		}

		$caption = isset( $_POST['caption'] ) ? sanitize_textarea_field( wp_unslash( $_POST['caption'] ) ) : '';
		$result  = $this->do_publish( $post_id, $platform, $caption );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		wp_send_json_success( array( 'publish_id' => $result['publish_id'], 'platform' => $platform ) );
	}

	/**
	 * The single caption every network shares for this article's video. Generated
	 * ONCE (Instagram-styled, so Facebook and YouTube match what Instagram shows)
	 * and cached in _hsf_caption; the next network reuses it instead of generating
	 * its own — which is what used to make the captions differ across networks.
	 * A failure falls back to title+link but is NOT cached, so it retries later.
	 *
	 * @param int $post_id Article post id.
	 * @return string
	 */
	private function shared_caption( $post_id ) {
		$existing = (string) get_post_meta( $post_id, Historification_CPT::META_CAPTION, true );
		if ( '' !== trim( $existing ) ) {
			return $existing; // already shared across networks — reuse verbatim.
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return '';
		}
		$link = Historification_CPT::public_permalink( $post_id );
		// Canonical platform = instagram, so every network gets Instagram's copy.
		$caption = $this->api->generate_caption( $post->post_title, $post->post_content, 'instagram', $link, null, self::caption_prompt() );
		if ( is_wp_error( $caption ) || empty( $caption['caption'] ) ) {
			return $post->post_title . "\n\n" . $link; // not cached — retry next publish.
		}
		update_post_meta( $post_id, Historification_CPT::META_CAPTION, $caption['caption'] );
		Historification_CPT::log( $post_id, 'video', __( 'AI caption generated (1 credit) — shared across all networks.', 'historification' ) );
		return $caption['caption'];
	}

	/**
	 * Generate a caption and start a publish for one platform. Shared by the
	 * AJAX handler and the scheduled sweep.
	 *
	 * @param int    $post_id  Article post id.
	 * @param string $platform Network slug.
	 * @return array|WP_Error  {publish_id} on success.
	 */
	public function do_publish( $post_id, $platform, $caption_override = '' ) {
		$post      = get_post( $post_id );
		$video_url = get_post_meta( $post_id, Historification_CPT::META_VIDEO_URL, true );
		if ( ! $post || empty( $video_url ) ) {
			return new WP_Error( 'no_video', __( 'No narrated video to publish.', 'historification' ) );
		}

		if ( '' !== trim( (string) $caption_override ) ) {
			// Editor supplied a caption (no extra AI/credit spend).
			$caption_text = $caption_override;
			// The first caption used for this article becomes the shared one, so a
			// later manual publish to another network (e.g. retrying one that was
			// blocked) is pre-filled with the very same text.
			if ( '' === trim( (string) get_post_meta( $post_id, Historification_CPT::META_CAPTION, true ) ) ) {
				update_post_meta( $post_id, Historification_CPT::META_CAPTION, $caption_text );
			}
		} else {
			// Auto-publish sweep: use the one caption shared by every network, so
			// Facebook/YouTube post the same text Instagram does (generated once).
			$caption_text = $this->shared_caption( $post_id );
		}

		$result = $this->api->publish( $platform, array(
			'video_url'  => $video_url,
			'caption'    => $caption_text,
			'title'      => $post->post_title,
			'article_id' => (string) $post_id,
		) );
		if ( is_wp_error( $result ) ) {
			Historification_CPT::log( $post_id, 'video', sprintf(
				/* translators: 1: network, 2: error code, 3: error message */
				__( 'Publish to %1$s FAILED to start (%2$s): %3$s', 'historification' ),
				ucfirst( $platform ), $result->get_error_code(), $result->get_error_message()
			) );
			return $result;
		}

		update_post_meta( $post_id, Historification_CPT::META_PUBLISH_PREFIX . $platform, array(
			'publish_id' => sanitize_text_field( $result['publish_id'] ),
			'status'     => 'pending',
		) );
		Historification_CPT::log( $post_id, 'video', sprintf(
			/* translators: 1: network, 2: publish id */
			__( 'Publishing narrated video to %1$s — job %2$s started.', 'historification' ),
			ucfirst( $platform ), $result['publish_id']
		) );
		return $result;
	}

	/**
	 * Poll a publish; persist post_url/post_id on success.
	 */
	public function ajax_poll_publish() {
		$post_id    = $this->guard();
		$platform   = isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : '';
		$publish_id = isset( $_POST['publish_id'] ) ? sanitize_text_field( wp_unslash( $_POST['publish_id'] ) ) : '';
		if ( '' === $publish_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing publish id.', 'historification' ) ) );
		}

		$pub = $this->api->get_publish( $publish_id );
		if ( is_wp_error( $pub ) ) {
			$this->fail( $pub );
		}

		$status   = isset( $pub['status'] ) ? $pub['status'] : 'pending';
		$response = array( 'status' => $status, 'progress' => isset( $pub['progress'] ) ? (float) $pub['progress'] : 0.0 );

		if ( 'succeeded' === $status ) {
			$record = array(
				'publish_id' => $publish_id,
				'status'     => 'succeeded',
				'post_url'   => isset( $pub['post_url'] ) ? esc_url_raw( $pub['post_url'] ) : '',
				'post_id'    => isset( $pub['post_id'] ) ? sanitize_text_field( $pub['post_id'] ) : '',
			);
			update_post_meta( $post_id, Historification_CPT::META_PUBLISH_PREFIX . $platform, $record );
			$response['post_url'] = $record['post_url'];
			if ( 'ig_carousel' === $platform ) {
				Historification_CPT::log( $post_id, 'carousel', sprintf(
					/* translators: %s: post URL */
					__( 'Instagram carousel post LIVE: %s', 'historification' ), $record['post_url']
				) );
			} else {
				Historification_CPT::log( $post_id, 'video', sprintf(
					/* translators: 1: network, 2: post URL */
					__( 'Narrated video LIVE on %1$s: %2$s', 'historification' ),
					ucfirst( $platform ), $record['post_url']
				) );
			}
		} elseif ( 'failed' === $status ) {
			$response['error_code']    = isset( $pub['error_code'] ) ? $pub['error_code'] : 'publish_failed';
			$response['error_message'] = isset( $pub['error_message'] ) ? $pub['error_message'] : '';
			$pub_component = ( 'ig_carousel' === $platform ) ? 'carousel' : 'video';
			$pub_label     = ( 'ig_carousel' === $platform ) ? __( 'Instagram carousel publish', 'historification' )
				: sprintf( /* translators: %s: network */ __( 'Publish to %s', 'historification' ), ucfirst( $platform ) );
			Historification_CPT::log( $post_id, $pub_component, sprintf(
				/* translators: 1: action label, 2: error code, 3: error message */
				__( '%1$s FAILED (%2$s): %3$s', 'historification' ),
				$pub_label, $response['error_code'], $response['error_message']
			) );
		}

		wp_send_json_success( $response );
	}
}
