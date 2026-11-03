<?php
/**
 * Help & Feedback: the in-plugin support chatbot, support tickets, and the
 * shared suggestions board. Adds one admin page with three tabs; every action
 * proxies to the backend through the server-side API client (the key never
 * reaches the browser).
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Support {

	const PAGE_SLUG = 'historification-help';

	/** @var Historification_Api_Client */
	private $api;

	public function __construct( Historification_Api_Client $api ) {
		$this->api = $api;
		add_action( 'admin_menu', array( $this, 'register_menu' ), 12 );
		add_action( 'wp_ajax_historification_support_ask', array( $this, 'ajax_ask' ) );
		add_action( 'wp_ajax_historification_ticket_create', array( $this, 'ajax_ticket_create' ) );
		add_action( 'wp_ajax_historification_tickets_list', array( $this, 'ajax_tickets_list' ) );
		add_action( 'wp_ajax_historification_suggestions_list', array( $this, 'ajax_suggestions_list' ) );
		add_action( 'wp_ajax_historification_suggestion_create', array( $this, 'ajax_suggestion_create' ) );
		add_action( 'wp_ajax_historification_suggestion_vote', array( $this, 'ajax_suggestion_vote' ) );
		add_action( 'wp_ajax_historification_billing_portal', array( $this, 'ajax_billing_portal' ) );
		add_action( 'wp_ajax_historification_change_plan', array( $this, 'ajax_change_plan' ) );
	}

	public function register_menu() {
		add_submenu_page(
			Historification_Settings::PARENT_SLUG,
			__( 'Help & Feedback', 'historification' ),
			__( 'Help & Feedback', 'historification' ),
			'edit_posts',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function render_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'historification' ) );
		}
		$api           = $this->api;
		$is_configured = $api->is_configured();
		include HISTORIFICATION_DIR . 'admin/views/help.php';
	}

	// --- AJAX guards -------------------------------------------------------

	/** Shared preamble: verify nonce + capability, else send a JSON error. */
	private function guard() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
		if ( ! $this->api->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'Please finish setup first: go to Historification > Setup.', 'historification' ) ) );
		}
	}

	/** Turn a WP_Error into a JSON error response; otherwise return the array. */
	private function unwrap( $res ) {
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message(), 'code' => $res->get_error_code() ) );
		}
		return is_array( $res ) ? $res : array();
	}

	// --- AJAX handlers -----------------------------------------------------

	public function ajax_ask() {
		$this->guard();
		$question = isset( $_POST['question'] ) ? sanitize_textarea_field( wp_unslash( $_POST['question'] ) ) : '';
		if ( '' === trim( $question ) ) {
			wp_send_json_error( array( 'message' => __( 'Type a question first.', 'historification' ) ) );
		}
		$history = array();
		if ( isset( $_POST['history'] ) ) {
			$decoded = json_decode( wp_unslash( $_POST['history'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( is_array( $decoded ) ) {
				foreach ( array_slice( $decoded, -6 ) as $turn ) {
					if ( isset( $turn['role'], $turn['content'] ) && in_array( $turn['role'], array( 'user', 'assistant' ), true ) ) {
						$history[] = array(
							'role'    => $turn['role'],
							'content' => sanitize_textarea_field( (string) $turn['content'] ),
						);
					}
				}
			}
		}
		$res = $this->unwrap( $this->api->support_ask( $question, $history ) );
		wp_send_json_success( array(
			'answer'          => isset( $res['answer'] ) ? (string) $res['answer'] : '',
			'credits_charged' => isset( $res['credits_charged'] ) ? (int) $res['credits_charged'] : 0,
		) );
	}

	public function ajax_ticket_create() {
		$this->guard();
		$subject = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '';
		$message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		$email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		if ( '' === trim( $subject ) || '' === trim( $message ) ) {
			wp_send_json_error( array( 'message' => __( 'Please add a subject and a message.', 'historification' ) ) );
		}
		$res = $this->unwrap( $this->api->support_create_ticket( $subject, $message, $email ? $email : null ) );
		wp_send_json_success( $res );
	}

	public function ajax_tickets_list() {
		$this->guard();
		$res = $this->unwrap( $this->api->support_list_tickets() );
		wp_send_json_success( array( 'tickets' => isset( $res['tickets'] ) ? $res['tickets'] : array() ) );
	}

	public function ajax_suggestions_list() {
		$this->guard();
		$res = $this->unwrap( $this->api->support_list_suggestions() );
		wp_send_json_success( array( 'suggestions' => isset( $res['suggestions'] ) ? $res['suggestions'] : array() ) );
	}

	public function ajax_suggestion_create() {
		$this->guard();
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$body  = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : '';
		if ( '' === trim( $title ) ) {
			wp_send_json_error( array( 'message' => __( 'Give your suggestion a title.', 'historification' ) ) );
		}
		$res = $this->unwrap( $this->api->support_create_suggestion( $title, $body ) );
		wp_send_json_success( $res );
	}

	public function ajax_suggestion_vote() {
		$this->guard();
		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( '' === $id ) {
			wp_send_json_error( array( 'message' => __( 'Missing suggestion id.', 'historification' ) ) );
		}
		$res = $this->unwrap( $this->api->support_vote_suggestion( $id ) );
		wp_send_json_success( $res );
	}

	public function ajax_billing_portal() {
		$this->guard();
		$return_url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		$res        = $this->unwrap( $this->api->billing_portal( $return_url ) );
		wp_send_json_success( array( 'portal_url' => isset( $res['portal_url'] ) ? (string) $res['portal_url'] : '' ) );
	}

	public function ajax_change_plan() {
		$this->guard();
		$tier = isset( $_POST['tier'] ) ? sanitize_key( wp_unslash( $_POST['tier'] ) ) : '';
		if ( ! in_array( $tier, array( 'free', 'starter', 'pro' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Pick a valid plan.', 'historification' ) ) );
		}
		// Send the customer back to the Settings page after Stripe checkout so a
		// free->paid upgrade lands right back in the plugin, now subscribed.
		$return_url = admin_url( 'admin.php?page=' . Historification_Settings::PAGE_SLUG );
		$res        = $this->unwrap( $this->api->change_plan( $tier, $return_url ) );
		// Refresh the cached tier so the Usage strip and per-day cap stay in sync.
		if ( isset( $res['tier'] ) ) {
			update_option( HISTORIFICATION_OPT_ACCOUNT_TIER, sanitize_key( $res['tier'] ) );
		}
		wp_send_json_success( $res );
	}
}
