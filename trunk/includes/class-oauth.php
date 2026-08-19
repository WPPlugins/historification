<?php
/**
 * Network connection actions. The connect button asks the backend for an
 * authorize URL and redirects the browser there; the backend handles the
 * callback and redirects back to our settings page with a status flag.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_OAuth {

	/** @var Historification_Api_Client */
	private $api;

	const PLATFORMS = array( 'youtube', 'instagram', 'facebook' );

	public function __construct( Historification_Api_Client $api ) {
		$this->api = $api;
		add_action( 'admin_post_historification_connect', array( $this, 'handle_connect' ) );
		add_action( 'admin_post_historification_disconnect', array( $this, 'handle_disconnect' ) );
	}

	private function settings_url() {
		return admin_url( 'admin.php?page=' . Historification_Settings::PAGE_SLUG );
	}

	public function handle_connect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'historification' ) );
		}
		$platform = isset( $_GET['platform'] ) ? sanitize_key( wp_unslash( $_GET['platform'] ) ) : '';
		check_admin_referer( 'historification_connect_' . $platform );

		if ( ! in_array( $platform, self::PLATFORMS, true ) ) {
			wp_safe_redirect( add_query_arg( 'historification_error', 'unsupported_platform', $this->settings_url() ) );
			exit;
		}

		$result = $this->api->oauth_start( $platform, $this->settings_url() );
		if ( is_wp_error( $result ) || empty( $result['authorize_url'] ) ) {
			$code = is_wp_error( $result ) ? $result->get_error_code() : 'start_failed';
			wp_safe_redirect( add_query_arg( 'historification_error', $code, $this->settings_url() ) );
			exit;
		}

		// Off to the platform's consent screen (external URL — not wp_safe_redirect).
		wp_redirect( esc_url_raw( $result['authorize_url'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	public function handle_disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'historification' ) );
		}
		$platform = isset( $_GET['platform'] ) ? sanitize_key( wp_unslash( $_GET['platform'] ) ) : '';
		check_admin_referer( 'historification_disconnect_' . $platform );

		$result = $this->api->oauth_revoke( $platform );
		$flag   = is_wp_error( $result ) ? array( 'historification_error' => $result->get_error_code() )
		                                 : array( 'historification_notice' => 'disconnected_' . $platform );
		wp_safe_redirect( add_query_arg( $flag, $this->settings_url() ) );
		exit;
	}

	/**
	 * Build a nonce-protected connect URL for a platform.
	 *
	 * @param string $platform Network slug.
	 * @return string
	 */
	public static function connect_url( $platform ) {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=historification_connect&platform=' . rawurlencode( $platform ) ),
			'historification_connect_' . $platform
		);
	}

	/**
	 * Build a nonce-protected disconnect URL for a platform.
	 *
	 * @param string $platform Network slug.
	 * @return string
	 */
	public static function disconnect_url( $platform ) {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=historification_disconnect&platform=' . rawurlencode( $platform ) ),
			'historification_disconnect_' . $platform
		);
	}
}
