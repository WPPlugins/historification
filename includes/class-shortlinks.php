<?php
/**
 * Legacy short-link redirects.
 *
 * The old site published per-network short links like `/a/<code>` that 301 to
 * the article with the network's UTM tracking baked in (so traffic source is
 * attributable). Those codes live in the `HISTORIFICATION_OPT_SHORT_LINKS`
 * option as a `code => target_url` map (imported from the old database). This
 * handler serves them so the links shared on social networks no longer 404.
 *
 * General feature: on a site with no map the handler simply does nothing.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Short_Links {

	public function __construct() {
		// Priority 0: redirect before WordPress renders its 404 template.
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 0 );
	}

	public function maybe_redirect() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( '' === $path ) {
			return;
		}
		// Match /a/<code> (alphanumeric, the old codes are 6 chars; allow 1-12).
		if ( ! preg_match( '#^/a/([A-Za-z0-9]{1,12})$#', untrailingslashit( $path ), $m ) ) {
			return;
		}
		$map = get_option( HISTORIFICATION_OPT_SHORT_LINKS, array() );
		if ( ! is_array( $map ) || empty( $map[ $m[1] ] ) ) {
			return; // unknown code → let WordPress 404 as normal.
		}
		// Stored, admin-imported targets (own domain). 301 = permanent move.
		wp_redirect( esc_url_raw( $map[ $m[1] ] ), 301 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}
}
