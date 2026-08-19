<?php
/**
 * Public-facing output — the Ken Burns "Visual Summary" slideshow and the
 * published YouTube video embed (shown beside the article intro).
 *
 * Faithful port of the old obelisk article page: a 337px box injected into
 * the article body just before its last <h2> (usually the Conclusion),
 * floated right so prose wraps around it; centered fallback when the body
 * has no sections. Crossfading layers, 5 Ken Burns directions, punchline
 * overlay, counter, scrub bar and pause control.
 *
 * Works on any theme via the_content — no template edits needed, so it's
 * live from the moment the plugin is installed.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Frontend {

	public function __construct() {
		add_filter( 'the_content', array( $this, 'inject_slideshow' ), 20 );
		// The published YouTube video goes in near the top (intro), before the
		// slideshow which sits by the closing section.
		add_filter( 'the_content', array( $this, 'inject_video' ), 19 );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		// Manual placement: drop [historification_slideshow] anywhere in the
		// content to position the player yourself (auto-placement turns off).
		add_shortcode( 'historification_slideshow', array( $this, 'shortcode' ) );
		// Likewise for the YouTube video embed.
		add_shortcode( 'historification_video', array( $this, 'video_shortcode' ) );
	}

	/**
	 * Site-wide kill switch (Settings → Features). When off, the player never
	 * renders publicly and the per-article toggle is hidden in the editor.
	 *
	 * @return bool
	 */
	public static function site_enabled() {
		return '0' !== get_option( HISTORIFICATION_OPT_SLIDESHOW, '1' );
	}

	/**
	 * Site-wide kill switch for the published-YouTube-video embed (Settings →
	 * Features). When off, the video never renders on public articles.
	 *
	 * @return bool
	 */
	public static function video_site_enabled() {
		return '0' !== get_option( HISTORIFICATION_OPT_VIDEO_EMBED, '1' );
	}

	public function register_assets() {
		wp_register_style(
			'historification-slideshow',
			HISTORIFICATION_URL . 'public/css/slideshow.css',
			array(),
			HISTORIFICATION_VERSION
		);
		// Article image sizing (uniform 275px). Loaded on every supported single
		// article so it also constrains images in already-published posts.
		wp_register_style(
			'historification-article',
			HISTORIFICATION_URL . 'public/css/article.css',
			array(),
			HISTORIFICATION_VERSION
		);
		if ( is_singular( Historification_CPT::supported_types() ) ) {
			wp_enqueue_style( 'historification-article' );
		}
		wp_register_script(
			'historification-slideshow',
			HISTORIFICATION_URL . 'public/js/slideshow.js',
			array(),
			HISTORIFICATION_VERSION,
			true
		);
	}

	/**
	 * Whether the slideshow should render for a post. Default ON whenever a
	 * carousel exists; per-post meta '_hsf_show_slideshow' = '0' disables.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function enabled( $post_id ) {
		$flag = get_post_meta( $post_id, Historification_CPT::META_SHOW_SLIDESHOW, true );
		return '0' !== $flag;
	}

	/**
	 * Whether the slideshow should render for this post at all: site switch on,
	 * per-post toggle on, full 10-image carousel (archived slots don't count).
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	private function should_render( $post_id ) {
		if ( ! $post_id || ! self::site_enabled() || ! self::enabled( $post_id ) ) {
			return false;
		}
		$images = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		$images = is_array( $images ) ? array_values( array_filter( $images ) ) : array();
		return count( $images ) >= 10;
	}

	/**
	 * Enqueue assets + slide data for a post and return the player markup.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function render_player( $post_id ) {
		$images     = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_IMAGES, true );
		$images     = is_array( $images ) ? array_values( array_filter( $images ) ) : array();
		$punchlines = get_post_meta( $post_id, Historification_CPT::META_CAROUSEL_PUNCHLINES, true );
		$punchlines = is_array( $punchlines ) ? $punchlines : array();

		wp_enqueue_style( 'historification-slideshow' );
		wp_enqueue_script( 'historification-slideshow' );
		wp_add_inline_script(
			'historification-slideshow',
			'window.HistorificationSlideshow = ' . wp_json_encode( array(
				'images'     => array_values( array_map( 'esc_url', $images ) ),
				'punchlines' => array_values( array_map( 'sanitize_text_field', $punchlines ) ),
			) ) . ';',
			'before'
		);
		return $this->markup();
	}

	/**
	 * [historification_slideshow] — render the player exactly where the
	 * shortcode sits. Returns '' when the slideshow shouldn't show.
	 *
	 * @return string
	 */
	public function shortcode() {
		$post_id = get_the_ID();
		if ( ! $this->should_render( $post_id ) ) {
			return '';
		}
		return $this->render_player( $post_id );
	}

	/**
	 * Append the slideshow to singular article content, before the last <h2>.
	 * Skipped when the author placed [historification_slideshow] manually.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function inject_slideshow( $content ) {
		if ( ! is_singular( Historification_CPT::supported_types() ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post_id = get_the_ID();
		if ( ! $this->should_render( $post_id ) ) {
			return $content;
		}

		// Manual placement wins: the shortcode renders the player; we only
		// add the float-clear so the next theme element sits below it.
		if ( has_shortcode( get_post_field( 'post_content', $post_id ), 'historification_slideshow' ) ) {
			return $content . '<div style="clear:both;"></div>';
		}

		$markup = $this->render_player( $post_id );

		// Same placement as the old site: just before the body's last <h2>
		// so it floats beside the closing section. No <h2>? Centered at end.
		$pos = strripos( $content, '<h2' );
		if ( false !== $pos ) {
			$content = substr( $content, 0, $pos ) . $markup . substr( $content, $pos );
		} else {
			$content .= '<div class="hsf-asl-center">' . $markup . '</div>';
		}
		// Clear the float so whatever the theme renders next sits below.
		$content .= '<div style="clear:both;"></div>';
		return $content;
	}

	/**
	 * The YouTube video id for a post, IF its narrated video was successfully
	 * published to YouTube. Reads the publish record written by class-publish
	 * (status 'succeeded'); prefers the raw video id, falls back to parsing the
	 * post URL (handles both /shorts/<id> and watch?v=<id>).
	 *
	 * @param int $post_id Post id.
	 * @return string Video id, or '' when there's nothing published.
	 */
	public static function youtube_video_id( $post_id ) {
		$rec = get_post_meta( $post_id, Historification_CPT::META_PUBLISH_PREFIX . 'youtube', true );
		if ( ! is_array( $rec ) || ( isset( $rec['status'] ) && 'succeeded' !== $rec['status'] ) ) {
			return '';
		}
		$id = isset( $rec['post_id'] ) ? trim( (string) $rec['post_id'] ) : '';
		if ( '' === $id && ! empty( $rec['post_url'] ) ) {
			if ( preg_match( '~(?:shorts/|v=|youtu\.be/)([A-Za-z0-9_-]{6,})~', $rec['post_url'], $m ) ) {
				$id = $m[1];
			}
		}
		// Video ids are URL-safe; reject anything unexpected.
		return preg_match( '~^[A-Za-z0-9_-]{6,}$~', $id ) ? $id : '';
	}

	/**
	 * Enqueue the (shared) styles and return the YouTube embed markup for a
	 * post, or '' if no video is published. Aspect ratio follows the site's
	 * video shape setting (vertical Short by default; square if configured).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function render_video( $post_id ) {
		if ( ! self::video_site_enabled() ) {
			return '';
		}
		$id = self::youtube_video_id( $post_id );
		if ( '' === $id ) {
			return '';
		}
		wp_enqueue_style( 'historification-slideshow' );

		$cfg   = get_option( HISTORIFICATION_OPT_VIDEO_CFG, array() );
		$shape = ( is_array( $cfg ) && isset( $cfg['shape'] ) && 'square' === $cfg['shape'] ) ? 'square' : 'vertical';

		return '<div class="hsf-ytvideo-wrap hsf-ytvideo-' . esc_attr( $shape ) . '">'
			. '<p class="hsf-asl-label">' . esc_html__( 'Watch the video', 'historification' ) . '</p>'
			. '<div class="hsf-ytvideo-frame">'
			. '<iframe src="https://www.youtube.com/embed/' . esc_attr( $id ) . '" '
			. 'title="' . esc_attr__( 'Narrated video', 'historification' ) . '" '
			. 'loading="lazy" referrerpolicy="strict-origin-when-cross-origin" '
			. 'allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" '
			. 'allowfullscreen></iframe>'
			. '</div>'
			. '</div>';
	}

	/**
	 * [historification_video] — render the YouTube embed exactly where the
	 * shortcode sits. Returns '' when nothing is published.
	 *
	 * @return string
	 */
	public function video_shortcode() {
		return $this->render_video( get_the_ID() );
	}

	/**
	 * Inject the published YouTube video into singular article content, floated
	 * beside the introduction (just before the first <h2>). Skipped when the
	 * author placed [historification_video] manually.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function inject_video( $content ) {
		if ( ! is_singular( Historification_CPT::supported_types() ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$post_id = get_the_ID();
		if ( ! self::video_site_enabled() || '' === self::youtube_video_id( $post_id ) ) {
			return $content;
		}
		// Manual placement wins — only clear the float so following content sits below.
		if ( has_shortcode( get_post_field( 'post_content', $post_id ), 'historification_video' ) ) {
			return $content . '<div style="clear:both;"></div>';
		}

		$markup = $this->render_video( $post_id );
		if ( '' === $markup ) {
			return $content;
		}

		// Float beside the intro: just before the body's first <h2>. No <h2>?
		// Prepend so it leads the article.
		$pos = stripos( $content, '<h2' );
		if ( false !== $pos ) {
			$content = substr( $content, 0, $pos ) . $markup . substr( $content, $pos );
		} else {
			$content = $markup . $content;
		}
		return $content . '<div style="clear:both;"></div>';
	}

	/**
	 * @return string Slideshow HTML shell (data arrives via inline JS).
	 */
	private function markup() {
		return '<div class="hsf-asl-wrap" id="hsf-asl-wrap">'
			. '<p class="hsf-asl-label">' . esc_html__( 'Visual Summary — Article in Motion', 'historification' ) . '</p>'
			. '<div class="hsf-asl-viewport" id="hsf-asl-viewport">'
			. '<div class="hsf-asl-layer" id="hsf-asl-layer-a"><img id="hsf-asl-img-a" src="" alt="" /></div>'
			. '<div class="hsf-asl-layer" id="hsf-asl-layer-b"><img id="hsf-asl-img-b" src="" alt="" /></div>'
			. '<div class="hsf-asl-punchline" id="hsf-asl-punchline"></div>'
			. '<div class="hsf-asl-counter" id="hsf-asl-counter"></div>'
			. '</div>'
			. '<div class="hsf-asl-controls">'
			. '<div class="hsf-asl-scrub" id="hsf-asl-scrub"><div class="hsf-asl-scrub-fill" id="hsf-asl-scrub-fill"></div></div>'
			. '<button type="button" class="hsf-asl-pause" id="hsf-asl-pause" aria-label="' . esc_attr__( 'Pause', 'historification' ) . '" title="' . esc_attr__( 'Pause', 'historification' ) . '"></button>'
			. '</div>'
			. '</div>';
	}
}
