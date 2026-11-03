<?php
/**
 * Onboarding wizard: guided setup that fills the topic profile, discovers the
 * image style (from the site's own reference images when possible), picks the
 * narration voice, and generates a first sample.
 *
 * All backend calls run server-side through the API client (key never reaches
 * the browser). Abuse limits (re-roll caps, one-trial-per-domain, the global
 * daily budget) are enforced by the backend — the UI just surfaces them.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Wizard {

	const PAGE_SLUG = 'historification-wizard';

	/** @var Historification_Api_Client */
	private $api;

	public function __construct( Historification_Api_Client $api ) {
		$this->api = $api;
		add_action( 'admin_menu', array( $this, 'register_menu' ), 10 );
		add_action( 'admin_init', array( $this, 'maybe_redirect_after_activation' ) );

		$ajax = array(
			'historification_wizard_state'         => 'ajax_state',
			'historification_wizard_register'      => 'ajax_register',
			'historification_wizard_complete'      => 'ajax_complete',
			'historification_wizard_poll_checkout' => 'ajax_poll_checkout',
			'historification_wizard_ticket'        => 'ajax_ticket',
			'historification_wizard_connect'       => 'ajax_connect',
			'historification_wizard_collect'       => 'ajax_collect',
			'historification_wizard_draft'         => 'ajax_draft',
			'historification_wizard_extract_style' => 'ajax_extract_style',
			'historification_wizard_samples'       => 'ajax_samples',
			'historification_wizard_poll'          => 'ajax_poll',
			'historification_wizard_voices'        => 'ajax_voices',
			'historification_wizard_save'          => 'ajax_save',
			'historification_wizard_sample_post'   => 'ajax_sample_post',
		);
		foreach ( $ajax as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( $this, $method ) );
		}
	}

	public function register_menu() {
		// Once setup is complete, drop the "Setup" item from the menu (and hide
		// the dashboard banner — see dashboard.php). The wizard page stays
		// registered under a null parent so it's still reachable by URL via the
		// "Re-run setup" link in Settings.
		$done   = (bool) get_option( 'historification_wizard_done' );
		$parent = $done ? null : Historification_Settings::PARENT_SLUG;
		add_submenu_page(
			$parent,
			__( 'Setup', 'historification' ),
			__( 'Setup', 'historification' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * One-time redirect into the wizard right after activation (when no
	 * profile exists yet). Uses a transient set by the activator.
	 */
	public function maybe_redirect_after_activation() {
		if ( ! get_transient( 'historification_activation_redirect' ) ) {
			return;
		}
		delete_transient( 'historification_activation_redirect' );
		if ( get_option( 'historification_wizard_done' ) || wp_doing_ajax() || is_network_admin() ) {
			return;
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		include HISTORIFICATION_DIR . 'admin/views/wizard.php';
	}

	// --- AJAX ---------------------------------------------------------------

	private function guard() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
	}

	private function fail( WP_Error $err ) {
		$data = $err->get_error_data();
		wp_send_json_error( array(
			'code'    => $err->get_error_code(),
			'message' => $err->get_error_message(),
			'status'  => is_array( $data ) && isset( $data['status'] ) ? $data['status'] : 0,
		) );
	}

	private function domain() {
		return wp_parse_url( home_url(), PHP_URL_HOST );
	}

	/** Local + backend state the wizard boots from. */
	public function ajax_state() {
		$this->guard();
		$out = array(
			'configured'  => $this->api->is_configured(),
			'wizard_done' => (bool) get_option( 'historification_wizard_done' ),
			'profile'     => get_option( HISTORIFICATION_OPT_PROFILE, array() ),
			'site_name'   => get_bloginfo( 'name' ),
			'has_posts'   => $this->published_post_count() > 0,
		);
		if ( $out['configured'] ) {
			$state = $this->api->request( 'GET', '/v1/wizard/state' );
			if ( ! is_wp_error( $state ) ) {
				$out['backend'] = $state;
			}
		}
		wp_send_json_success( $out );
	}

	private function published_post_count() {
		$counts = wp_count_posts( 'post' );
		return $counts ? (int) $counts->publish : 0;
	}

	/**
	 * Public REST route the backend fetches during a reconnect to prove this
	 * server really controls the domain: it serves the one-time token the
	 * wizard just stored (and nothing else — no site data). The token is only
	 * served while fresh (10 min) and is deleted after use.
	 */
	/**
	 * Silently create a PROVISIONAL account when the wizard starts, so the trial
	 * can run. No identity/terms yet — those are captured at the end via
	 * ajax_complete. If the domain already has an account we reconnect to it.
	 */
	public function ajax_register() {
		$this->guard();
		if ( $this->api->is_configured() ) {
			wp_send_json_success( array( 'tier' => get_option( HISTORIFICATION_OPT_ACCOUNT_TIER, 'free' ), 'already' => true ) );
		}
		$result = $this->api->register();
		if ( is_wp_error( $result ) && 'domain_already_registered' === $result->get_error_code() ) {
			// This domain already has an account. Ask the owner to paste their API
			// key (the manual reconnect screen) instead of auto-reconnecting, so no
			// ownership token is ever exposed — the key itself is the credential.
			wp_send_json_error( array(
				'code'    => 'domain_registered',
				'message' => __( 'This site already has a Historification account. Please reconnect with your API key to continue.', 'historification' ),
			) );
		}
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		wp_send_json_success( array( 'tier' => isset( $result['tier'] ) ? $result['tier'] : 'free' ) );
	}

	/**
	 * Finalise registration at the END of the wizard: record the user's identity,
	 * terms acceptance and chosen plan on the (provisional) account. Free just
	 * saves; a paid plan returns a Stripe checkout URL to upgrade this account.
	 */
	public function ajax_complete() {
		$this->guard();
		if ( ! $this->api->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'Please start setup first.', 'historification' ) ) );
		}
		$fields = array(
			'plan'          => isset( $_POST['plan'] ) ? sanitize_key( $_POST['plan'] ) : 'free',
			'tier'          => isset( $_POST['plan'] ) ? sanitize_key( $_POST['plan'] ) : 'free',
			'email'         => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
			'name'          => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'business_name' => isset( $_POST['business_name'] ) ? sanitize_text_field( wp_unslash( $_POST['business_name'] ) ) : '',
			'country'       => isset( $_POST['country'] ) ? sanitize_text_field( wp_unslash( $_POST['country'] ) ) : '',
			'tos_accepted'  => ! empty( $_POST['tos_accepted'] ),
		);
		if ( ! $fields['tos_accepted'] ) {
			wp_send_json_error( array( 'message' => __( 'Please accept the Terms & Conditions to continue.', 'historification' ) ) );
		}
		if ( '' === trim( $fields['email'] ) || '' === trim( $fields['name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter your name and email.', 'historification' ) ) );
		}
		$res = $this->api->complete_registration( $fields );
		if ( is_wp_error( $res ) ) {
			$this->fail( $res );
		}
		if ( ! empty( $res['checkout_url'] ) ) {
			wp_send_json_success( array( 'paid' => true, 'checkout_url' => $res['checkout_url'] ) );
		}
		wp_send_json_success( array( 'tier' => isset( $res['tier'] ) ? $res['tier'] : 'free' ) );
	}

	/**
	 * After a paid checkout, the plugin polls this until the payment lands. The
	 * account already exists (provisional/free); the Stripe webhook upgrades its
	 * tier on payment, so we simply watch for the tier to become paid.
	 */
	public function ajax_poll_checkout() {
		$this->guard();
		$acct = $this->api->get_account();
		if ( ! is_wp_error( $acct ) && isset( $acct['tier'] ) && in_array( $acct['tier'], array( 'starter', 'pro' ), true ) ) {
			wp_send_json_success( array( 'connected' => true, 'tier' => $acct['tier'] ) );
		}
		wp_send_json_success( array( 'connected' => false, 'pending' => true ) );
	}

	/**
	 * Open a support ticket from the setup page's floating help button. Files it
	 * against the shared support endpoint (operator sees it in the admin support
	 * view). Requires the account to exist — before that, we point the user to
	 * finish signing up or email us directly.
	 */
	public function ajax_ticket() {
		$this->guard();
		$subject = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '';
		$message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		$email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( '' === trim( $subject ) || '' === trim( $message ) ) {
			wp_send_json_error( array( 'message' => __( 'Please add a subject and a message.', 'historification' ) ) );
		}
		if ( ! $this->api->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'Please finish creating your account first, then send us a message — or email support@historification.net.', 'historification' ) ) );
		}
		$res = $this->api->support_create_ticket( $subject, $message, $email ? $email : null );
		if ( is_wp_error( $res ) ) {
			$this->fail( $res );
		}
		wp_send_json_success( array( 'ok' => true ) );
	}

	/**
	 * Fallback: reconnect an EXISTING account by pasting its API key (used when
	 * this domain is already registered — e.g. after a reinstall wiped the
	 * stored key). The key is saved, then verified against the backend
	 * (GET /v1/account); a rejected key is rolled back so it can't stick, and a
	 * plain-language reason is returned.
	 */
	public function ajax_connect() {
		$this->guard();
		$key = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';
		if ( '' === $key ) {
			wp_send_json_error( array( 'message' => __( 'Please paste your API key.', 'historification' ) ) );
		}

		$prev = (string) get_option( HISTORIFICATION_OPT_API_KEY, '' );
		update_option( HISTORIFICATION_OPT_API_KEY, $key );
		if ( '' === (string) get_option( HISTORIFICATION_OPT_API_BASE, '' ) ) {
			update_option( HISTORIFICATION_OPT_API_BASE, HISTORIFICATION_DEFAULT_API_BASE );
		}

		$acct = $this->api->request( 'GET', '/v1/account' );
		if ( is_wp_error( $acct ) ) {
			update_option( HISTORIFICATION_OPT_API_KEY, $prev ); // never let a bad key stick
			$data   = $acct->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			// 401/403 => the key itself is wrong; anything else => we couldn't reach us.
			$msg = ( 401 === $status || 403 === $status )
				? __( 'That key wasn’t accepted. Copy the whole key again — no spaces — and try once more.', 'historification' )
				: __( 'Couldn’t reach Historification to check the key. Check your connection and try again.', 'historification' );
			wp_send_json_error( array( 'code' => $acct->get_error_code(), 'message' => $msg ) );
		}

		wp_send_json_success( array( 'tier' => isset( $acct['tier'] ) ? $acct['tier'] : 'free' ) );
	}

	/**
	 * Gather everything we can read locally: identity, content sample,
	 * reference images, logo. Returned to JS, which feeds it to the draft call.
	 */
	public function ajax_collect() {
		$this->guard();

		$parts   = array();
		$parts[] = 'Site title: ' . get_bloginfo( 'name' );
		$tagline = get_bloginfo( 'description' );
		if ( $tagline ) {
			$parts[] = 'Tagline: ' . $tagline;
		}

		// About page, if any.
		$about = get_posts( array(
			'post_type' => 'page', 'post_status' => 'publish', 'numberposts' => 1,
			's' => 'about', 'orderby' => 'relevance',
		) );
		if ( $about ) {
			$parts[] = 'About page: ' . wp_trim_words( wp_strip_all_tags( $about[0]->post_content ), 150 );
		}

		// Recent posts sample (titles + excerpts).
		$posts = get_posts( array(
			'post_type' => 'post',
			'post_status' => 'publish', 'numberposts' => 12,
		) );
		if ( $posts ) {
			$lines = array();
			foreach ( $posts as $p ) {
				$excerpt = $p->post_excerpt ? $p->post_excerpt : wp_trim_words( wp_strip_all_tags( $p->post_content ), 30 );
				$lines[] = '- ' . $p->post_title . ': ' . $excerpt;
			}
			$parts[] = "Recent articles:\n" . implode( "\n", $lines );
		}

		// Taxonomy vocabulary.
		$cats = get_terms( array( 'taxonomy' => 'category', 'number' => 15, 'hide_empty' => true, 'fields' => 'names' ) );
		if ( ! is_wp_error( $cats ) && $cats ) {
			$parts[] = 'Categories: ' . implode( ', ', $cats );
		}

		// Reference images for style extraction: featured images first, then
		// images embedded in recent content (covers externally-hosted media).
		$image_urls = array();
		foreach ( $posts as $p ) {
			if ( count( $image_urls ) >= 3 ) {
				break;
			}
			$thumb = get_the_post_thumbnail_url( $p, 'large' );
			if ( $thumb ) {
				$image_urls[] = $thumb;
				continue;
			}
			if ( preg_match( '/<img[^>]+src=["\']([^"\']+)["\']/', (string) $p->post_content, $m ) ) {
				$image_urls[] = $m[1];
			}
		}
		$image_urls = array_values( array_unique( $image_urls ) );

		// Logo (small images only — sent as base64 for the vision pass).
		$logo_b64 = '';
		$logo_id  = get_theme_mod( 'custom_logo' );
		$logo_url = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : get_site_icon_url( 512 );
		if ( $logo_url ) {
			$resp = wp_remote_get( $logo_url, array( 'timeout' => 10 ) );
			if ( ! is_wp_error( $resp ) ) {
				$body = wp_remote_retrieve_body( $resp );
				if ( $body && strlen( $body ) < 1048576 ) {
					$logo_b64 = base64_encode( $body );
				}
			}
		}

		wp_send_json_success( array(
			'source_text' => implode( "\n\n", $parts ),
			'image_urls'  => array_slice( $image_urls, 0, 3 ),
			'logo_b64'    => $logo_b64,
			'post_count'  => count( $posts ),
		) );
	}

	/** Draft the profile from text or a reference URL (backend AI). */
	public function ajax_draft() {
		$this->guard();
		$mode = isset( $_POST['mode'] ) ? sanitize_key( $_POST['mode'] ) : 'text';
		$body = array(
			'mode'   => 'url' === $mode ? 'url' : 'text',
			'domain' => $this->domain(),
		);
		if ( 'url' === $mode ) {
			$body['url'] = isset( $_POST['url'] ) ? esc_url_raw( wp_unslash( $_POST['url'] ) ) : '';
		} else {
			$body['text'] = isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '';
		}
		if ( ! empty( $_POST['logo_b64'] ) ) {
			$logo = preg_replace( '/[^A-Za-z0-9+\/=]/', '', (string) wp_unslash( $_POST['logo_b64'] ) );
			if ( strlen( $logo ) < 1500000 ) {
				$body['logo_b64'] = $logo;
			}
		}
		$result = $this->api->request( 'POST', '/v1/wizard/draft-profile', $body, array( 'timeout' => 60 ) );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		wp_send_json_success( $result );
	}

	/** Extract the style recipe from reference image URLs (vision). */
	public function ajax_extract_style() {
		$this->guard();
		$urls = isset( $_POST['image_urls'] ) ? (array) wp_unslash( $_POST['image_urls'] ) : array();
		$urls = array_slice( array_filter( array_map( 'esc_url_raw', $urls ) ), 0, 3 );
		if ( ! $urls ) {
			wp_send_json_error( array( 'message' => __( 'No reference images found.', 'historification' ) ) );
		}
		$result = $this->api->request( 'POST', '/v1/wizard/extract-style', array( 'image_urls' => $urls ), array( 'timeout' => 60 ) );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		wp_send_json_success( $result );
	}

	/** Start a style-samples job (3 previews, or 1 hero image). */
	public function ajax_samples() {
		$this->guard();
		$body = array(
			'subject'    => isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '',
			'niche'      => isset( $_POST['niche'] ) ? sanitize_text_field( wp_unslash( $_POST['niche'] ) ) : '',
			'style_seed' => isset( $_POST['style_seed'] ) ? sanitize_text_field( wp_unslash( $_POST['style_seed'] ) ) : '',
			'reroll'     => ! empty( $_POST['reroll'] ),
			'hero'       => ! empty( $_POST['hero'] ),
			'domain'     => $this->domain(),
			'idempotency_key' => wp_generate_uuid4(),
		);
		if ( ! empty( $_POST['picked_recipe'] ) ) {
			$body['picked_recipe'] = sanitize_textarea_field( wp_unslash( $_POST['picked_recipe'] ) );
		}
		if ( ! empty( $_POST['exclude'] ) ) {
			$body['exclude'] = array_map( 'sanitize_textarea_field', (array) wp_unslash( $_POST['exclude'] ) );
		}
		$result = $this->api->request( 'POST', '/v1/wizard/style-samples', $body, array( 'timeout' => 30 ) );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		wp_send_json_success( $result );
	}

	/** Poll any wizard job. */
	public function ajax_poll() {
		$this->guard();
		$job_id = isset( $_POST['job_id'] ) ? sanitize_text_field( wp_unslash( $_POST['job_id'] ) ) : '';
		if ( '' === $job_id ) {
			wp_send_json_error( array( 'message' => __( 'Something went wrong. Please refresh the page and try again.', 'historification' ) ) );
		}
		$job = $this->api->get_job( $job_id );
		if ( is_wp_error( $job ) ) {
			$this->fail( $job );
		}
		wp_send_json_success( $job );
	}

	/** Voice options with sample MP3s. */
	public function ajax_voices() {
		$this->guard();
		$result = $this->api->request( 'GET', '/v1/wizard/voices', null, array( 'timeout' => 60 ) );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}
		wp_send_json_success( $result );
	}

	/**
	 * Persist the wizard outcome: profile (local + backend), style recipe,
	 * video voice/format. With final=1, also mark the wizard complete.
	 */
	public function ajax_save() {
		$this->guard();

		$profile = array(
			'niche'           => isset( $_POST['niche'] ) ? sanitize_textarea_field( wp_unslash( $_POST['niche'] ) ) : '',
			'voice'           => isset( $_POST['voice'] ) ? sanitize_textarea_field( wp_unslash( $_POST['voice'] ) ) : '',
			'brand_name'      => isset( $_POST['brand_name'] ) ? sanitize_text_field( wp_unslash( $_POST['brand_name'] ) ) : '',
			'target_audience' => isset( $_POST['target_audience'] ) ? sanitize_textarea_field( wp_unslash( $_POST['target_audience'] ) ) : '',
			'guardrails'      => isset( $_POST['guardrails'] ) ? sanitize_textarea_field( wp_unslash( $_POST['guardrails'] ) ) : '',
		);
		update_option( HISTORIFICATION_OPT_PROFILE, $profile );

		$payload = $profile;
		if ( ! empty( $_POST['carousel_style'] ) ) {
			$payload['carousel_style'] = sanitize_textarea_field( wp_unslash( $_POST['carousel_style'] ) );
		}
		$result = $this->api->put_profile( $payload );
		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}

		$cfg = get_option( HISTORIFICATION_OPT_VIDEO_CFG, array() );
		if ( ! is_array( $cfg ) ) {
			$cfg = array();
		}
		if ( ! empty( $_POST['tts_voice'] ) ) {
			$cfg['voice'] = sanitize_key( wp_unslash( $_POST['tts_voice'] ) );
		}
		$cfg['format'] = 'vertical'; // wizard default: phone-shaped
		update_option( HISTORIFICATION_OPT_VIDEO_CFG, $cfg );

		if ( ! empty( $_POST['final'] ) ) {
			update_option( 'historification_wizard_done', 1 );
			$this->api->request( 'POST', '/v1/wizard/complete' );
		}
		wp_send_json_success( array( 'saved' => true ) );
	}

	/** Create the draft article post the sample generation writes into. */
	public function ajax_sample_post() {
		$this->guard();
		$topic   = isset( $_POST['topic'] ) ? sanitize_text_field( wp_unslash( $_POST['topic'] ) ) : '';
		$post_id = wp_insert_post( array(
			'post_type'   => 'post',
			'post_status' => 'draft',
			'post_title'  => $topic ? $topic : __( 'My first Historification article', 'historification' ),
		), true );
		if ( is_wp_error( $post_id ) ) {
			$this->fail( $post_id );
		}
		// Created by Historification (the wizard's sample article).
		Historification_CPT::mark_generated( $post_id );
		Historification_Schedule::ensure_scheduled( $post_id );
		wp_send_json_success( array( 'post_id' => $post_id, 'edit_url' => get_edit_post_link( $post_id, 'raw' ) ) );
	}
}
