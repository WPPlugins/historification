<?php
/**
 * "How Historification runs your content" — a shared, plain-language description of
 * the end-to-end automation, included on the Dashboard, Articles and Settings
 * pages. Rendered as a collapsible panel, COLLAPSED by default (click to expand).
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View template: these variables are local to the including render method, not global.


$hsf_steps    = Historification_Pipeline::automation_summary();
$hsf_auto_on  = Historification_Pipeline::auto_generate_enabled();
$hsf_settings = admin_url( 'admin.php?page=' . Historification_Settings::PAGE_SLUG );
?>
<details class="hsf-automation">
	<summary class="hsf-automation-summary">
		<span class="hsf-automation-caret" aria-hidden="true"></span>
		<span class="dashicons dashicons-controls-play"></span>
		<span class="hsf-automation-title"><?php esc_html_e( 'How Historification runs your content', 'historification' ); ?></span>
		<span class="hsf-automation-status <?php echo $hsf_auto_on ? 'is-on' : 'is-off'; ?>">
			<?php
			echo $hsf_auto_on
				? esc_html__( 'Automatic build: ON', 'historification' )
				: esc_html__( 'Automatic build: OFF', 'historification' );
			?>
		</span>
	</summary>
	<div class="hsf-automation-body">
		<ol class="hsf-automation-steps">
			<?php foreach ( $hsf_steps as $hsf_title => $hsf_desc ) : ?>
				<li>
					<strong><?php echo esc_html( $hsf_title ); ?></strong>
					<span><?php echo esc_html( $hsf_desc ); ?></span>
				</li>
			<?php endforeach; ?>
		</ol>
		<p class="hsf-automation-foot">
			<?php if ( $hsf_auto_on ) : ?>
				<?php
				printf(
					/* translators: %s: Settings URL */
					wp_kses( __( 'Automatic monthly build is <strong>on</strong>. You can turn it off any time in <a href="%s">Settings → Features</a>.', 'historification' ), array( 'strong' => array(), 'a' => array( 'href' => array() ) ) ),
					esc_url( $hsf_settings )
				);
				?>
			<?php else : ?>
				<?php
				printf(
					/* translators: %s: Settings URL */
					wp_kses( __( 'Automatic monthly build is <strong>off</strong> — turn it on in <a href="%s">Settings → Features</a> to have your drafts built automatically each month.', 'historification' ), array( 'strong' => array(), 'a' => array( 'href' => array() ) ) ),
					esc_url( $hsf_settings )
				);
				?>
			<?php endif; ?>
		</p>
	</div>
</details>
