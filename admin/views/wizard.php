<?php
/**
 * Onboarding wizard shell. All screens are rendered by admin/js/wizard.js into
 * #hsf-wizard-root; this file only provides the chrome.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="hsf-wizard-wrap">
	<div class="hsf-wizard-card">
		<div class="hsf-wizard-head">
			<button type="button" class="hsf-wizard-back" id="hsf-wizard-back" hidden>&larr; <?php esc_html_e( 'Back', 'historification' ); ?></button>
			<img class="hsf-wizard-logo" src="<?php echo esc_url( HISTORIFICATION_URL . 'admin/images/logo.svg' ); ?>" alt="" width="28" height="28" />
			<span class="hsf-wizard-title"><?php esc_html_e( 'Historification Setup', 'historification' ); ?></span>
			<span class="hsf-wizard-progress" id="hsf-wizard-progress"></span>
		</div>
		<div id="hsf-wizard-root">
			<div class="hsf-step">
				<p class="hsf-muted"><?php esc_html_e( 'Loading…', 'historification' ); ?></p>
			</div>
		</div>
	</div>

	<?php // Floating support button + ticket modal — available on every step. ?>
	<button type="button" class="hsf-help-fab" id="hsf-help-fab">
		<?php esc_html_e( 'Need help?', 'historification' ); ?>
	</button>
	<div class="hsf-help-modal" id="hsf-help-modal" hidden>
		<div class="hsf-help-box">
			<button type="button" class="hsf-help-close" id="hsf-help-close" aria-label="Close">&times;</button>
			<h3><?php esc_html_e( 'Contact support', 'historification' ); ?></h3>
			<p class="hsf-muted"><?php esc_html_e( 'Stuck or unsure about anything? Send us a message and a real person will get back to you.', 'historification' ); ?></p>
			<input type="text" id="hsf-help-subject" placeholder="<?php esc_attr_e( 'Subject', 'historification' ); ?>">
			<textarea id="hsf-help-message" rows="5" placeholder="<?php esc_attr_e( 'What can we help you with?', 'historification' ); ?>"></textarea>
			<input type="email" id="hsf-help-email" placeholder="<?php esc_attr_e( 'Your email (so we can reply)', 'historification' ); ?>" value="<?php echo esc_attr( get_option( 'admin_email', '' ) ); ?>">
			<div class="hsf-help-actions">
				<button type="button" class="button button-primary button-hero" id="hsf-help-send"><?php esc_html_e( 'Send message', 'historification' ); ?></button>
			</div>
			<div id="hsf-help-result"></div>
		</div>
	</div>
</div>
