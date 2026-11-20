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

	/**
	 * Which guide articles answer the questions each screen raises. Keys match
	 * the 'key' on each article in admin/views/help-guide.php.
	 *
	 * The guide is thorough but it was only reachable by going looking for it.
	 * Surfacing the relevant few in WordPress's own Help tab means the answer is
	 * where a WordPress user already expects to find one — nothing new to learn.
	 */
	const SCREEN_HELP = array(
		'historification-articles' => array( 'ideas', 'article', 'auto-build', 'schedule', 'stuck' ),
		'historification-settings' => array( 'networks', 'schedule', 'plans', 'changing-plan', 'billing' ),
		'historification-insights' => array( 'insights', 'matching', 'analytics-caveats' ),
		'historification-wizard'   => array( 'setup-wizard', 'what-it-does' ),
		'historification'          => array( 'what-it-does', 'finding-your-way', 'auto-build' ),
		'post'                     => array( 'article', 'carousel', 'video', 'publishing', 'stuck' ),
	);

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
		// Answers in the place WordPress users already look for them.
		add_action( 'current_screen', array( $this, 'add_help_tab' ) );
	}

	/**
	 * A link that opens one guide article directly.
	 *
	 * @param string $key Article key (see SCREEN_HELP / help-guide.php).
	 * @return string
	 */
	public static function guide_url( $key = '' ) {
		$args = array( 'page' => self::PAGE_SLUG, 'tab' => 'guide' );
		if ( $key ) {
			$args['article'] = $key;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Human titles for the guide keys we link to. Kept here (rather than read
	 * from the guide view) so the Help tab costs nothing to render.
	 *
	 * @return array<string,string>
	 */
	private static function guide_titles() {
		return array(
			'what-it-does'      => __( 'What Historification does', 'historification' ),
			'finding-your-way'  => __( 'Finding your way around', 'historification' ),
			'setup-wizard'      => __( 'The setup wizard', 'historification' ),
			'ideas'             => __( 'Generating article ideas', 'historification' ),
			'article'           => __( 'Writing an article', 'historification' ),
			'carousel'          => __( 'The image carousel', 'historification' ),
			'video'             => __( 'The narrated video', 'historification' ),
			'networks'          => __( 'Connecting your networks', 'historification' ),
			'publishing'        => __( 'Publishing a video', 'historification' ),
			'schedule'          => __( 'The publishing schedule', 'historification' ),
			'auto-build'        => __( 'Generate everything / auto-build', 'historification' ),
			'insights'          => __( 'The Insights page', 'historification' ),
			'matching'          => __( 'Matching posts to articles', 'historification' ),
			'analytics-caveats' => __( 'Reach and analytics caveats', 'historification' ),
			'plans'             => __( 'The plans', 'historification' ),
			'changing-plan'     => __( 'Changing your plan', 'historification' ),
			'billing'           => __( 'Managing or cancelling billing', 'historification' ),
			'stuck'             => __( 'A carousel or video seems stuck', 'historification' ),
		);
	}

	/**
	 * Add a Historification tab to the Help panel at the top-right of our
	 * screens (and the post editor), listing the guide articles that answer the
	 * questions THAT screen raises, plus a way to ask a person.
	 */
	public function add_help_tab() {
		$screen = get_current_screen();
		if ( ! $screen || ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		// Already on the help page — the whole guide is right there.
		if ( false !== strpos( (string) $screen->id, self::PAGE_SLUG ) ) {
			return;
		}

		$keys = array();
		foreach ( self::SCREEN_HELP as $needle => $articles ) {
			if ( 'post' === $needle ) {
				if ( 'post' === $screen->base
					&& in_array( $screen->post_type, Historification_CPT::supported_types(), true ) ) {
					$keys = $articles;
				}
				continue;
			}
			if ( false !== strpos( (string) $screen->id, $needle ) ) {
				$keys = $articles;
				// Keep looking: the more specific slugs contain the parent one,
				// so a later match wins.
			}
		}
		if ( ! $keys ) {
			return;
		}

		$titles = self::guide_titles();
		$items  = '';
		foreach ( $keys as $key ) {
			if ( empty( $titles[ $key ] ) ) {
				continue;
			}
			$items .= sprintf(
				'<li><a href="%s">%s</a></li>',
				esc_url( self::guide_url( $key ) ),
				esc_html( $titles[ $key ] )
			);
		}

		$content = '<p>' . esc_html__( 'Short answers for what is on this screen:', 'historification' ) . '</p>'
			. '<ul>' . $items . '</ul>'
			. '<p>' . sprintf(
				/* translators: 1: link to the full guide, 2: link to the assistant */
				wp_kses(
					__( 'Still stuck? Read the <a href="%1$s">full guide</a>, or <a href="%2$s">ask the assistant</a> — it answers in plain language and can open a support ticket for you.', 'historification' ),
					array( 'a' => array( 'href' => array() ) )
				),
				esc_url( self::guide_url() ),
				esc_url( add_query_arg(
					array( 'page' => self::PAGE_SLUG, 'tab' => 'ask' ),
					admin_url( 'admin.php' )
				) )
			) . '</p>';

		$screen->add_help_tab( array(
			'id'      => 'historification-help',
			'title'   => __( 'Historification', 'historification' ),
			'content' => $content,
		) );
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'Historification', 'historification' ) . '</strong></p>'
			. '<p><a href="' . esc_url( self::guide_url() ) . '">' . esc_html__( 'User guide', 'historification' ) . '</a></p>'
			. '<p><a href="' . esc_url( add_query_arg(
				array( 'page' => self::PAGE_SLUG, 'tab' => 'tickets' ),
				admin_url( 'admin.php' )
			) ) . '">' . esc_html__( 'Contact support', 'historification' ) . '</a></p>'
		);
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
