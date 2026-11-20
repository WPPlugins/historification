<?php
/**
 * Settings screen: API key, backend URL, topic profile, and network connections.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Settings {

	/** @var Historification_Api_Client */
	private $api;

	const PARENT_SLUG = 'historification';
	const PAGE_SLUG   = 'historification-settings';

	public function __construct( Historification_Api_Client $api ) {
		$this->api = $api;
		add_action( 'admin_menu', array( $this, 'register_menu' ), 11 );
		add_action( 'admin_post_historification_save_settings', array( $this, 'handle_save' ) );
		add_action( 'admin_notices', array( $this, 'maybe_render_notices' ) );
	}

	public function register_menu() {
		add_submenu_page(
			self::PARENT_SLUG,
			__( 'Historification Settings', 'historification' ),
			__( 'Settings', 'historification' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Persist settings, then push the profile to the backend.
	 */
	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'historification' ) );
		}
		check_admin_referer( 'historification_save_settings' );

		// API key / backend URL: only when the (operator-only) Connection section
		// was actually shown + submitted — otherwise hiding it must NOT wipe them.
		if ( isset( $_POST['api_key'] ) ) {
			$api_key  = sanitize_text_field( wp_unslash( $_POST['api_key'] ) );
			$api_base = isset( $_POST['api_base'] ) ? esc_url_raw( wp_unslash( $_POST['api_base'] ) ) : '';
			update_option( HISTORIFICATION_OPT_API_KEY, $api_key );
			update_option( HISTORIFICATION_OPT_API_BASE, $api_base ? $api_base : HISTORIFICATION_DEFAULT_API_BASE );
		}
		$api_key = (string) get_option( HISTORIFICATION_OPT_API_KEY, '' );

		$profile = array(
			'niche'           => isset( $_POST['niche'] ) ? sanitize_textarea_field( wp_unslash( $_POST['niche'] ) ) : '',
			'voice'           => isset( $_POST['voice'] ) ? sanitize_textarea_field( wp_unslash( $_POST['voice'] ) ) : '',
			'brand_name'      => isset( $_POST['brand_name'] ) ? sanitize_text_field( wp_unslash( $_POST['brand_name'] ) ) : '',
			'target_audience' => isset( $_POST['target_audience'] ) ? sanitize_textarea_field( wp_unslash( $_POST['target_audience'] ) ) : '',
			'guardrails'      => isset( $_POST['guardrails'] ) ? sanitize_textarea_field( wp_unslash( $_POST['guardrails'] ) ) : '',
			// Image art style for carousel + video images (empty = backend default).
			'carousel_style'  => isset( $_POST['carousel_style'] ) ? sanitize_textarea_field( wp_unslash( $_POST['carousel_style'] ) ) : '',
		);
		update_option( HISTORIFICATION_OPT_PROFILE, $profile );

		// Features.
		update_option( HISTORIFICATION_OPT_SLIDESHOW, ! empty( $_POST['hsf_slideshow_enabled'] ) ? '1' : '0' );
		update_option( HISTORIFICATION_OPT_VIDEO_EMBED, ! empty( $_POST['hsf_video_embed_enabled'] ) ? '1' : '0' );
		update_option( HISTORIFICATION_OPT_ARTICLE_IMAGES, ! empty( $_POST['hsf_article_images_enabled'] ) ? '1' : '0' );
		update_option( HISTORIFICATION_OPT_AUTO_SOCIAL, ! empty( $_POST['hsf_auto_social_enabled'] ) ? '1' : '0' );
		update_option( HISTORIFICATION_OPT_AUTO_GENERATE, ! empty( $_POST['hsf_auto_generate_enabled'] ) ? '1' : '0' );
		update_option( HISTORIFICATION_OPT_AUTO_INSIGHTS, ! empty( $_POST['hsf_auto_insights_enabled'] ) ? '1' : '0' );
		update_option( HISTORIFICATION_OPT_ERROR_EMAILS, ! empty( $_POST['hsf_error_emails_enabled'] ) ? '1' : '0' );
		// Register or drop the daily analytics job to match the setting straight away.
		if ( empty( $_POST['hsf_auto_insights_enabled'] ) ) {
			Historification_Insights::clear_daily_sync();
		} else {
			historification()->insights->ensure_daily_sync_scheduled();
		}
		// Schedule (or clear) the 1st-of-month auto-build to match the toggle.
		if ( historification()->pipeline ) {
			historification()->pipeline->maybe_schedule_monthly();
		}

		// Publishing schedule — the client's own choice (cadence + times of day),
		// freely editable. The backend's monthly allowance is what limits real output.
		if ( isset( $_POST['publish_frequency'] ) ) {
			$hsf_freq  = sanitize_key( wp_unslash( $_POST['publish_frequency'] ) );
			$hsf_valid = Historification_Schedule::available_frequencies();
			update_option(
				HISTORIFICATION_OPT_PUBLISH_FREQ,
				in_array( $hsf_freq, $hsf_valid, true ) ? $hsf_freq : 'daily'
			);
		}
		if ( isset( $_POST['publish_time_1'] ) || isset( $_POST['publish_time_2'] ) ) {
			$hsf_new_slots = array();
			foreach ( array( 'publish_time_1', 'publish_time_2' ) as $hsf_field ) {
				$hsf_t = isset( $_POST[ $hsf_field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $hsf_field ] ) ) : '';
				if ( preg_match( '/^([01]?\d|2[0-3]):[0-5]\d$/', $hsf_t ) ) {
					list( $hsf_h, $hsf_m ) = array_map( 'intval', explode( ':', $hsf_t ) );
					$hsf_new_slots[] = sprintf( '%02d:%02d', $hsf_h, $hsf_m );
				}
			}
			if ( $hsf_new_slots ) {
				update_option( HISTORIFICATION_OPT_PUBLISH_SLOTS, $hsf_new_slots );
			}
		}
		// Register the chosen schedule with the backend so its operator view stays in sync.
		Historification_Schedule::push_schedule();

		// Narrated-video script: instructions + per-tier word ranges. A blank
		// prompt falls back to the default (the getter handles that).
		if ( isset( $_POST['hsf_narration_prompt'] ) ) {
			update_option(
				HISTORIFICATION_OPT_NARRATION_PROMPT,
				sanitize_textarea_field( wp_unslash( $_POST['hsf_narration_prompt'] ) )
			);
		}
		// Words-per-slide ranges are fixed (not client-editable), so the save
		// handler no longer reads them — Historification_Narration::ranges() serves
		// the stored/default values read-only on the settings page.

		// Optional opening hook + comment call-to-action for narrated videos.
		if ( isset( $_POST['hsf_video_hook'] ) ) {
			update_option( HISTORIFICATION_OPT_VIDEO_HOOK, sanitize_textarea_field( wp_unslash( $_POST['hsf_video_hook'] ) ) );
		}
		if ( isset( $_POST['hsf_video_cta'] ) ) {
			update_option( HISTORIFICATION_OPT_VIDEO_CTA, sanitize_textarea_field( wp_unslash( $_POST['hsf_video_cta'] ) ) );
		}
		if ( isset( $_POST['hsf_video_cta_placement'] ) ) {
			$hsf_place = sanitize_key( wp_unslash( $_POST['hsf_video_cta_placement'] ) );
			update_option( HISTORIFICATION_OPT_VIDEO_CTA_PLACEMENT, 'middle' === $hsf_place ? 'middle' : 'early' );
		}
		if ( isset( $_POST['hsf_video_outro'] ) ) {
			update_option( HISTORIFICATION_OPT_VIDEO_OUTRO, sanitize_textarea_field( wp_unslash( $_POST['hsf_video_outro'] ) ) );
		}
		if ( isset( $_POST['hsf_caption_prompt'] ) ) {
			update_option( HISTORIFICATION_OPT_CAPTION_PROMPT, sanitize_textarea_field( wp_unslash( $_POST['hsf_caption_prompt'] ) ) );
		}

		// Article ideas: editable instructions + batch size.
		if ( isset( $_POST['hsf_ideas_prompt'] ) ) {
			update_option(
				HISTORIFICATION_OPT_IDEAS_PROMPT,
				sanitize_textarea_field( wp_unslash( $_POST['hsf_ideas_prompt'] ) )
			);
		}
		// Ideas-per-batch is fixed (not client-editable) — shown read-only on the
		// settings page, so the save handler no longer reads it.

		// Article content: editable body-writing instructions.
		if ( isset( $_POST['hsf_article_prompt'] ) ) {
			update_option(
				HISTORIFICATION_OPT_ARTICLE_PROMPT,
				sanitize_textarea_field( wp_unslash( $_POST['hsf_article_prompt'] ) )
			);
		}

		$notice = 'saved';
		if ( '' !== $api_key ) {
			$result = $this->api->put_profile( $profile );
			if ( is_wp_error( $result ) ) {
				$notice = 'profile_error';
			}
		}

		wp_safe_redirect( add_query_arg(
			array( 'page' => self::PAGE_SLUG, 'historification_notice' => $notice ),
			admin_url( 'admin.php' )
		) );
		exit;
	}

	public function maybe_render_notices() {
		if ( empty( $_GET['page'] ) || self::PAGE_SLUG !== $_GET['page'] ) {
			return;
		}
		// Settings-save notices.
		if ( isset( $_GET['historification_notice'] ) ) {
			$notice = sanitize_key( wp_unslash( $_GET['historification_notice'] ) );
			if ( 'saved' === $notice ) {
				$this->notice( __( 'Settings saved.', 'historification' ), 'success' );
			} elseif ( 'profile_error' === $notice ) {
				$this->notice( __( 'Your settings were saved, but could not be sent to the Historification service. Please try again, or contact support if this continues.', 'historification' ), 'warning' );
			}
		}
		// OAuth return notices (set by the backend callback redirect).
		if ( isset( $_GET['historification_connected'] ) ) {
			$platform = sanitize_key( wp_unslash( $_GET['historification_connected'] ) );
			/* translators: %s: network name */
			$this->notice( sprintf( __( 'Connected %s successfully.', 'historification' ), ucfirst( $platform ) ), 'success' );
		}
		if ( isset( $_GET['historification_error'] ) ) {
			$code = sanitize_key( wp_unslash( $_GET['historification_error'] ) );
			$hints = array(
				'no_facebook_page'      => __( 'No Facebook Page was granted. On the Facebook permission screen, click "Edit settings" (not "Reconnect"), then tick your Page and Instagram account. If your Page isn\'t listed, your account must be made an admin of it in Meta Business settings.', 'historification' ),
				'no_instagram_account'  => __( 'The selected Facebook Page has no linked Instagram Business account. Link your Instagram (Business or Creator) to the Page in Meta Business settings, then reconnect.', 'historification' ),
				'oauth_no_refresh_token'=> __( 'Google did not return a refresh token. Remove the app at myaccount.google.com/permissions, then connect again.', 'historification' ),
				'oauth_exchange_failed' => __( 'The network rejected the sign-in (token exchange failed). Try connecting again.', 'historification' ),
				'exchange_failed'       => __( 'Something went wrong finishing the connection. Try again; if it persists, reconnect from scratch.', 'historification' ),
				'invalid_state'         => __( 'The connection link expired. Please start the connection again.', 'historification' ),
				'denied'                => __( 'You declined the permission request. Connect again and approve access to continue.', 'historification' ),
			);
			$message = isset( $hints[ $code ] )
				? $hints[ $code ]
				/* translators: %s: error code */
				: sprintf( __( 'Connection failed (%s). Please try again.', 'historification' ), $code );
			$this->notice( $message, 'error' );
		}
	}

	private function notice( $message, $type ) {
		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $type ),
			esc_html( $message )
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$api_key  = $this->api->api_key();
		$api_base = get_option( HISTORIFICATION_OPT_API_BASE, HISTORIFICATION_DEFAULT_API_BASE );
		$profile  = get_option( HISTORIFICATION_OPT_PROFILE, array() );
		$profile  = wp_parse_args( is_array( $profile ) ? $profile : array(), array(
			'niche' => '', 'voice' => '', 'brand_name' => '', 'target_audience' => '', 'guardrails' => '',
		) );

		// Live account + connection status (best effort).
		$account = $api_key ? $this->api->get_account() : null;
		$status  = $api_key ? $this->api->oauth_status() : null;

		include HISTORIFICATION_DIR . 'admin/views/settings.php';
	}
}
