<?php
/**
 * Backend REST client. All calls run server-side (PHP) so the API key never
 * reaches the browser. Matches docs/01-API-CONTRACT.md.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin wrapper over the Historification backend.
 *
 * Every method returns either a decoded array on success or a WP_Error whose
 * error code is the backend's stable `error.code` (contract §9) so callers can
 * branch on it without parsing messages.
 */
class Historification_Api_Client {

	/**
	 * @return string Base URL without trailing slash.
	 */
	public function base_url() {
		$base = get_option( HISTORIFICATION_OPT_API_BASE, HISTORIFICATION_DEFAULT_API_BASE );
		return untrailingslashit( $base ? $base : HISTORIFICATION_DEFAULT_API_BASE );
	}

	/**
	 * @return string The stored API key (may be empty).
	 */
	public function api_key() {
		return (string) get_option( HISTORIFICATION_OPT_API_KEY, '' );
	}

	/**
	 * @return bool Whether a key is configured.
	 */
	public function is_configured() {
		return '' !== $this->api_key();
	}

	/**
	 * Keyless free-tier signup (POST /v1/billing/register) — the one call made
	 * BEFORE any key exists, so it bypasses request()'s no-key guard. On success
	 * the returned key is stored immediately; the customer never sees it.
	 *
	 * @return array|WP_Error {api_key, site_id, tier} on success.
	 */
	public function register() {
		$body = array(
			'site_url'      => home_url(),
			'email'         => sanitize_email( get_option( 'admin_email', '' ) ),
			'business_name' => get_bloginfo( 'name' ),
		);
		$response = wp_remote_post( $this->base_url() . '/v1/billing/register', array(
			'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
			'timeout' => 30,
		) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'transport_error', $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 && ! empty( $data['api_key'] ) ) {
			update_option( HISTORIFICATION_OPT_API_KEY, (string) $data['api_key'] );
			if ( '' === (string) get_option( HISTORIFICATION_OPT_API_BASE, '' ) ) {
				update_option( HISTORIFICATION_OPT_API_BASE, HISTORIFICATION_DEFAULT_API_BASE );
			}
			return $data;
		}
		$code    = isset( $data['error']['code'] ) ? sanitize_key( $data['error']['code'] ) : 'http_' . $status;
		$message = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : __( 'Could not create your account.', 'historification' );
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * Finalise registration at the end of the wizard (POST /v1/billing/complete,
	 * authenticated with the provisional key). Records identity + terms + plan.
	 * For a paid plan the response carries a Stripe checkout_url.
	 *
	 * @param array $fields name, email, business_name, country, tos_accepted, tier.
	 * @return array|WP_Error {tier, checkout_url?} on success.
	 */
	public function complete_registration( $fields ) {
		$fields = is_array( $fields ) ? $fields : array();
		return $this->request( 'POST', '/v1/billing/complete', array(
			'name'          => sanitize_text_field( isset( $fields['name'] ) ? $fields['name'] : '' ),
			'email'         => sanitize_email( isset( $fields['email'] ) ? $fields['email'] : '' ),
			'business_name' => sanitize_text_field( isset( $fields['business_name'] ) ? $fields['business_name'] : '' ),
			'country'       => sanitize_text_field( isset( $fields['country'] ) ? $fields['country'] : '' ),
			'tos_accepted'  => ! empty( $fields['tos_accepted'] ),
			'tier'          => sanitize_key( isset( $fields['tier'] ) ? $fields['tier'] : 'free' ),
		) );
	}

	/**
	 * Start a paid Stripe checkout (POST /v1/billing/checkout, unauthenticated).
	 * Returns {checkout_url} the browser is sent to. After payment the backend
	 * creates the account (keyed to this domain) and the plugin reconnects to it
	 * silently — so, like the free flow, the customer never handles a key.
	 *
	 * @param string $tier   'starter' | 'pro'.
	 * @param array  $fields email, name, business_name, country, tos_accepted.
	 * @return array|WP_Error {checkout_url} on success.
	 */
	public function checkout( $tier, $fields = array() ) {
		$fields = is_array( $fields ) ? $fields : array();
		$body = array(
			'tier'          => sanitize_key( $tier ),
			'site_url'      => home_url(),
			'email'         => sanitize_email( isset( $fields['email'] ) ? $fields['email'] : '' ),
			'name'          => sanitize_text_field( isset( $fields['name'] ) ? $fields['name'] : '' ),
			'business_name' => sanitize_text_field( isset( $fields['business_name'] ) ? $fields['business_name'] : '' ),
			'country'       => sanitize_text_field( isset( $fields['country'] ) ? $fields['country'] : '' ),
			'tos_accepted'  => ! empty( $fields['tos_accepted'] ),
		);
		$response = wp_remote_post( $this->base_url() . '/v1/billing/checkout', array(
			'headers' => array( 'Content-Type' => 'application/json', 'Accept' => 'application/json' ),
			'body'    => wp_json_encode( $body ),
			'timeout' => 30,
		) );
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'transport_error', $response->get_error_message() );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $status >= 200 && $status < 300 && ! empty( $data['checkout_url'] ) ) {
			return $data;
		}
		$code    = isset( $data['error']['code'] ) ? sanitize_key( $data['error']['code'] ) : 'http_' . $status;
		$message = isset( $data['error']['message'] ) ? (string) $data['error']['message'] : __( 'Could not start checkout.', 'historification' );
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}


	/**
	 * Perform a request against /v1.
	 *
	 * @param string     $method  HTTP method.
	 * @param string     $path    Path beginning with /v1/...
	 * @param array|null $body    Optional JSON body.
	 * @param array      $args    Optional: 'headers', 'timeout'.
	 * @return array|WP_Error Decoded body on 2xx, WP_Error otherwise.
	 */
	public function request( $method, $path, $body = null, $args = array() ) {
		if ( ! $this->is_configured() ) {
			return new WP_Error( 'no_api_key', __( 'No Historification API key configured.', 'historification' ) );
		}

		$headers = array(
			'Authorization' => 'Bearer ' . $this->api_key(),
			'Accept'        => 'application/json',
		);
		if ( null !== $body ) {
			$headers['Content-Type'] = 'application/json';
		}
		if ( ! empty( $args['headers'] ) ) {
			$headers = array_merge( $headers, $args['headers'] );
		}

		$request = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => isset( $args['timeout'] ) ? (int) $args['timeout'] : 30,
		);
		if ( null !== $body ) {
			$request['body'] = wp_json_encode( $body );
		}

		$url      = $this->base_url() . $path;
		$response = wp_remote_request( $url, $request );

		// One retry on a transient backend hiccup (contract: 503 = retry).
		if ( ! is_wp_error( $response ) && 503 === (int) wp_remote_retrieve_response_code( $response ) ) {
			usleep( 500000 );
			$response = wp_remote_request( $url, $request );
		}

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'transport_error', $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );

		if ( $status >= 200 && $status < 300 ) {
			return is_array( $data ) ? $data : array();
		}

		// Map the contract error shape onto a WP_Error.
		$code    = 'http_' . $status;
		$message = __( 'Request failed.', 'historification' );
		if ( isset( $data['error']['code'] ) ) {
			$code = sanitize_key( $data['error']['code'] );
		}
		if ( isset( $data['error']['message'] ) ) {
			$message = (string) $data['error']['message'];
		}
		$err = new WP_Error( $code, $message, array( 'status' => $status, 'details' => isset( $data['error']['details'] ) ? $data['error']['details'] : null ) );
		return $err;
	}

	// --- Account + profile -------------------------------------------------

	public function get_account( $args = array() ) {
		$res = $this->request( 'GET', '/v1/account', null, is_array( $args ) ? $args : array() );
		// Cache the plan tier so the publishing-schedule cap (Pro = 2/day) is
		// known without an extra round-trip.
		if ( is_array( $res ) && ! empty( $res['tier'] ) ) {
			update_option( HISTORIFICATION_OPT_ACCOUNT_TIER, sanitize_key( $res['tier'] ) );
		}
		// Cache any scheduled plan change (effective the 1st of next month) so the
		// publishing schedule can slot future articles under the plan that will
		// actually be in effect on their publish date.
		if ( is_array( $res ) ) {
			if ( ! empty( $res['pending_tier'] ) && ! empty( $res['pending_at'] ) ) {
				update_option( HISTORIFICATION_OPT_PENDING_TIER, sanitize_key( $res['pending_tier'] ) );
				update_option( HISTORIFICATION_OPT_PENDING_AT, (int) strtotime( (string) $res['pending_at'] ) );
			} else {
				delete_option( HISTORIFICATION_OPT_PENDING_TIER );
				delete_option( HISTORIFICATION_OPT_PENDING_AT );
			}
		}
		return $res;
	}

	public function get_profile() {
		return $this->request( 'GET', '/v1/site/profile' );
	}

	public function put_profile( array $profile ) {
		return $this->request( 'PUT', '/v1/site/profile', $profile );
	}

	/** Report a client-side activity event (e.g. a blog publish) to the backend. */
	public function report_event( $type, $meta = array() ) {
		return $this->request( 'POST', '/v1/events', array(
			'type' => (string) $type,
			'meta' => (object) $meta,
		), array( 'timeout' => 15 ) );
	}

	/** Register this site's publishing schedule with the backend (for visibility). */
	public function put_schedule( $frequency, $times, $tz ) {
		return $this->request( 'PUT', '/v1/site/schedule', array(
			'frequency' => (string) $frequency,
			'times'     => array_values( array_map( 'strval', (array) $times ) ),
			'tz'        => (string) $tz,
		), array( 'timeout' => 20 ) );
	}

	// --- Generation --------------------------------------------------------

	public function generate_article( $topic, $prompt = '', $title = '', $with_images = false, $with_references = true, $is_regeneration = false ) {
		return $this->request( 'POST', '/v1/generate/article', array(
			'topic'           => $topic,
			'prompt'          => (string) $prompt,
			'title'           => (string) $title,
			'with_images'     => (bool) $with_images,
			'with_references' => (bool) $with_references,
			'is_regeneration' => (bool) $is_regeneration,
		), array( 'timeout' => 90 ) );
	}

	public function generate_article_ideas( $count, $prompt = '' ) {
		return $this->request( 'POST', '/v1/generate/article-ideas', array(
			'count'  => (int) $count,
			'prompt' => (string) $prompt,
		), array( 'timeout' => 60 ) );
	}

	public function generate_caption( $title, $body_html, $platform, $link = null, $max_chars = null, $prompt = '' ) {
		return $this->request( 'POST', '/v1/generate/caption', array(
			'title'     => $title,
			'body_html' => $body_html,
			'platform'  => $platform,
			'link'      => $link,
			'max_chars' => $max_chars,
			'prompt'    => (string) $prompt,
		), array( 'timeout' => 45 ) );
	}

	public function generate_carousel( $title, $body_html, $n = 10 ) {
		return $this->request( 'POST', '/v1/generate/carousel', array(
			'title'     => $title,
			'body_html' => $body_html,
			'n'         => (int) $n,
		) );
	}

	public function generate_carousel_image( $prompt, $slot ) {
		return $this->request( 'POST', '/v1/generate/carousel-image', array(
			'prompt' => $prompt,
			'slot'   => (int) $slot,
		) );
	}

	public function generate_narrated_video( array $payload ) {
		return $this->request( 'POST', '/v1/generate/narrated-video', $payload );
	}

	/**
	 * Status of one generation job.
	 *
	 * @param string $job_id Job id.
	 * @param array  $args   Optional request args, e.g. a longer 'timeout'.
	 * @return array|WP_Error
	 */
	public function get_job( $job_id, $args = array() ) {
		return $this->request( 'GET', '/v1/jobs/' . rawurlencode( $job_id ), null, is_array( $args ) ? $args : array() );
	}

	public function cancel_job( $job_id ) {
		return $this->request( 'POST', '/v1/jobs/' . rawurlencode( $job_id ) . '/cancel' );
	}

	// --- OAuth -------------------------------------------------------------

	public function oauth_start( $platform, $return_url ) {
		return $this->request( 'POST', '/v1/oauth/' . rawurlencode( $platform ) . '/start', array(
			'return_url' => $return_url,
		) );
	}

	public function oauth_status() {
		return $this->request( 'GET', '/v1/oauth/status' );
	}

	public function oauth_revoke( $platform ) {
		return $this->request( 'DELETE', '/v1/oauth/' . rawurlencode( $platform ) );
	}

	// --- Insights ----------------------------------------------------------

	/**
	 * Pull Instagram media insights for the connected account.
	 *
	 * @param int $limit Max recent media to fetch.
	 * @return array|WP_Error { platform, ig_user_id, count, media:[...] }
	 */
	public function insights_instagram( $limit = 100 ) {
		return $this->request( 'GET', '/v1/insights/instagram?limit=' . (int) $limit, null, array( 'timeout' => 120 ) );
	}

	/**
	 * Pull Facebook Page post insights for the connected Page.
	 *
	 * @param int $limit Max recent posts to fetch.
	 * @return array|WP_Error { platform, page_id, count, posts:[...] }
	 */
	public function insights_facebook( $limit = 100 ) {
		return $this->request( 'GET', '/v1/insights/facebook?limit=' . (int) $limit, null, array( 'timeout' => 120 ) );
	}

	/**
	 * Pull YouTube video insights for the connected channel.
	 *
	 * @param int $limit Max recent videos to fetch.
	 * @return array|WP_Error { platform, count, videos:[...] }
	 */
	public function insights_youtube( $limit = 100 ) {
		return $this->request( 'GET', '/v1/insights/youtube?limit=' . (int) $limit, null, array( 'timeout' => 120 ) );
	}

	// --- Publishing --------------------------------------------------------

	public function publish( $platform, array $payload ) {
		return $this->request( 'POST', '/v1/publish/' . rawurlencode( $platform ), $payload );
	}

	// --- Plan --------------------------------------------------------------

	/**
	 * Request a plan change. Paid<->paid / ->free take effect the 1st of next
	 * month; a free->paid upgrade returns a Stripe checkout_url instead. The
	 * return_url is where Stripe sends the browser back after checkout.
	 */
	public function change_plan( $tier, $return_url = '' ) {
		return $this->request( 'POST', '/v1/account/plan', array(
			'tier'       => (string) $tier,
			'return_url' => (string) $return_url,
		), array( 'timeout' => 25 ) );
	}

	// --- Billing -----------------------------------------------------------

	/** Get a Stripe billing-portal URL (manage / cancel the subscription). */
	public function billing_portal( $return_url ) {
		return $this->request( 'POST', '/v1/billing/portal', array(
			'return_url' => (string) $return_url,
		), array( 'timeout' => 20 ) );
	}

	// --- Support: chatbot, tickets, suggestions ----------------------------

	/** Ask the support chatbot a question (metered as credits). */
	public function support_ask( $question, array $history = array() ) {
		return $this->request( 'POST', '/v1/support/ask', array(
			'question' => (string) $question,
			'history'  => array_values( $history ),
		), array( 'timeout' => 45 ) );
	}

	/** Open a support ticket. */
	public function support_create_ticket( $subject, $message, $email = null ) {
		return $this->request( 'POST', '/v1/support/tickets', array(
			'subject' => (string) $subject,
			'message' => (string) $message,
			'email'   => $email ? (string) $email : null,
		), array( 'timeout' => 20 ) );
	}

	/** List this site's support tickets. */
	public function support_list_tickets() {
		return $this->request( 'GET', '/v1/support/tickets', null, array( 'timeout' => 20 ) );
	}

	/** List the shared suggestions board. */
	public function support_list_suggestions() {
		return $this->request( 'GET', '/v1/support/suggestions', null, array( 'timeout' => 20 ) );
	}

	/** Submit a new suggestion. */
	public function support_create_suggestion( $title, $body = '' ) {
		return $this->request( 'POST', '/v1/support/suggestions', array(
			'title' => (string) $title,
			'body'  => (string) $body,
		), array( 'timeout' => 20 ) );
	}

	/** Toggle this site's upvote on a suggestion. */
	public function support_vote_suggestion( $id ) {
		return $this->request( 'POST', '/v1/support/suggestions/' . rawurlencode( $id ) . '/vote', null, array( 'timeout' => 20 ) );
	}

	public function get_publish( $publish_id ) {
		return $this->request( 'GET', '/v1/publish/' . rawurlencode( $publish_id ) );
	}

	public function verify_publish( $publish_id ) {
		return $this->request( 'GET', '/v1/publish/' . rawurlencode( $publish_id ) . '/verify' );
	}

	public function cancel_publish( $publish_id ) {
		return $this->request( 'DELETE', '/v1/publish/' . rawurlencode( $publish_id ) );
	}
}
