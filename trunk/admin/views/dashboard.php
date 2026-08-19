<?php
/**
 * Dashboard view.
 *
 * @package Historification
 * @var bool                 $configured
 * @var array|WP_Error|null  $account
 * @var array|WP_Error|null  $status
 * @var array                $stats
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View template: these variables are local to the including render method, not global.


$settings_url  = admin_url( 'admin.php?page=' . Historification_Settings::PAGE_SLUG );
$wizard_url    = admin_url( 'admin.php?page=' . Historification_Wizard::PAGE_SLUG );
$articles_url  = admin_url( 'admin.php?page=' . Historification_Articles::PAGE_SLUG );
$wizard_done   = (bool) get_option( 'historification_wizard_done' );
$networks      = array( 'youtube' => 'YouTube', 'instagram' => 'Instagram', 'facebook' => 'Facebook' );

/**
 * Render a small SVG donut from labelled segments, with a value in the middle.
 *
 * @param array  $segments    [ ['value'=>int,'color'=>'#hex','label'=>str], ... ]
 * @param string $center_num  Big number in the hole.
 * @param string $center_sub  Caption under it.
 */
if ( ! function_exists( 'historification_donut' ) ) :
function historification_donut( array $segments, $center_num, $center_sub ) {
	$total = 0;
	foreach ( $segments as $s ) {
		$total += max( 0, (int) $s['value'] );
	}
	$r    = 52;
	$circ = 2 * M_PI * $r;
	$off  = 0.0;
	$svg  = '<svg viewBox="0 0 140 140" class="hsf-donut" role="img" aria-hidden="true">';
	$svg .= '<circle cx="70" cy="70" r="52" fill="none" stroke="#eef0f1" stroke-width="20"/>';
	if ( $total > 0 ) {
		foreach ( $segments as $s ) {
			$v = max( 0, (int) $s['value'] );
			if ( $v <= 0 ) {
				continue;
			}
			$len  = ( $v / $total ) * $circ;
			$svg .= sprintf(
				'<circle cx="70" cy="70" r="52" fill="none" stroke="%s" stroke-width="20" stroke-linecap="butt" stroke-dasharray="%.3f %.3f" stroke-dashoffset="%.3f" transform="rotate(-90 70 70)"><title>%s</title></circle>',
				esc_attr( $s['color'] ),
				$len,
				$circ - $len,
				-$off,
				esc_attr( $s['label'] . ': ' . $v )
			);
			$off += $len;
		}
	}
	$svg .= '<text x="70" y="68" text-anchor="middle" class="hsf-donut-num">' . esc_html( $center_num ) . '</text>';
	$svg .= '<text x="70" y="88" text-anchor="middle" class="hsf-donut-sub">' . esc_html( $center_sub ) . '</text>';
	$svg .= '</svg>';
	return $svg;
}

/** Legend list for a donut/segment set. */
function historification_legend( array $segments ) {
	$out = '<ul class="hsf-legend">';
	foreach ( $segments as $s ) {
		$out .= sprintf(
			'<li><span class="hsf-legend-dot" style="background:%s"></span>%s<strong>%d</strong></li>',
			esc_attr( $s['color'] ),
			esc_html( $s['label'] ),
			(int) $s['value']
		);
	}
	return $out . '</ul>';
}

/** A labelled progress bar (used for plan usage). */
function historification_usage_bar( $label, $used, $limit, $color ) {
	$limit = max( 0, (int) $limit );
	$used  = max( 0, (int) $used );
	$pct   = $limit > 0 ? min( 100, round( $used / $limit * 100 ) ) : 0;
	ob_start();
	?>
	<div class="hsf-usage">
		<div class="hsf-usage-head">
			<span class="hsf-usage-label"><?php echo esc_html( $label ); ?></span>
			<span class="hsf-usage-val"><?php echo esc_html( $used . ' / ' . $limit ); ?></span>
		</div>
		<div class="hsf-usage-track">
			<div class="hsf-usage-fill" style="width:<?php echo esc_attr( $pct ); ?>%;background:<?php echo esc_attr( $color ); ?>"></div>
		</div>
		<div class="hsf-usage-pct"><?php echo esc_html( $pct . '%' ); ?> <span><?php esc_html_e( 'used this month', 'historification' ); ?></span></div>
	</div>
	<?php
	return ob_get_clean();
}
endif;
?>
<div class="wrap historification-dashboard">
	<h1><?php esc_html_e( 'Historification', 'historification' ); ?></h1>

	<?php if ( ! $configured ) : ?>
		<div class="notice notice-warning"><p>
			<?php
			printf(
				/* translators: %s: settings URL */
				wp_kses( __( 'Welcome! Add your API key in <a href="%s">Settings</a> to get started.', 'historification' ), array( 'a' => array( 'href' => array() ) ) ),
				esc_url( $settings_url )
			);
			?>
		</p></div>
	<?php elseif ( ! $wizard_done ) : ?>
		<div class="notice notice-warning historification-setup-banner"><p>
			<strong><?php esc_html_e( 'Your Historification engine isn’t set up yet.', 'historification' ); ?></strong>
			<?php esc_html_e( 'Answer a few quick questions and see a real sample of your daily content — in your own style and voice.', 'historification' ); ?>
			&nbsp;<a class="button button-primary" href="<?php echo esc_url( $wizard_url ); ?>"><?php esc_html_e( 'Run setup', 'historification' ); ?></a>
		</p></div>
	<?php endif; ?>

	<?php include HISTORIFICATION_DIR . 'admin/views/partial-automation.php'; ?>

	<?php
	// --- Top row: plan usage gauges + headline numbers ---------------------
	$tier = ( is_array( $account ) && isset( $account['tier'] ) ) ? ucfirst( $account['tier'] ) : '';
	?>
	<div class="hsf-dash-grid hsf-dash-top">
		<?php if ( is_array( $account ) && isset( $account['tier'] ) ) : ?>
			<div class="hsf-panel hsf-panel-plan">
				<div class="hsf-panel-head">
					<h2><?php esc_html_e( 'Plan usage', 'historification' ); ?></h2>
					<span class="hsf-plan-badge"><?php echo esc_html( $tier ); ?></span>
				</div>
				<?php
				echo historification_usage_bar( __( 'Articles', 'historification' ), $account['usage_this_month']['articles'], $account['limits']['articles'], '#2271b1' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo historification_usage_bar( __( 'Publishes', 'historification' ), $account['usage_this_month']['publishes'], $account['limits']['publishes'], '#7048e8' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				// Credits (AI images/carousels/videos). Guarded: older backends omit it.
				if ( isset( $account['limits']['credits'] ) ) {
					echo historification_usage_bar( __( 'Credits', 'historification' ), isset( $account['usage_this_month']['credits'] ) ? $account['usage_this_month']['credits'] : 0, $account['limits']['credits'], '#d63638' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				?>
			</div>
		<?php endif; ?>

		<div class="hsf-panel hsf-panel-headline">
			<div class="hsf-headline-grid">
				<a class="hsf-headline" href="<?php echo esc_url( $articles_url ); ?>">
					<span class="hsf-headline-num"><?php echo esc_html( $stats['draft_ready'] ); ?></span>
					<span class="hsf-headline-label"><?php esc_html_e( 'Ready to publish', 'historification' ); ?></span>
				</a>
				<a class="hsf-headline" href="<?php echo esc_url( $articles_url ); ?>">
					<span class="hsf-headline-num"><?php echo esc_html( $stats['scheduled'] ); ?></span>
					<span class="hsf-headline-label"><?php esc_html_e( 'Scheduled', 'historification' ); ?></span>
				</a>
				<a class="hsf-headline" href="<?php echo esc_url( $articles_url ); ?>">
					<span class="hsf-headline-num"><?php echo esc_html( $stats['published'] ); ?></span>
					<span class="hsf-headline-label"><?php esc_html_e( 'Published', 'historification' ); ?></span>
				</a>
				<a class="hsf-headline" href="<?php echo esc_url( $articles_url ); ?>">
					<span class="hsf-headline-num"><?php echo esc_html( $stats['total'] ); ?></span>
					<span class="hsf-headline-label"><?php esc_html_e( 'Total articles', 'historification' ); ?></span>
				</a>
			</div>
		</div>
	</div>

	<?php
	// --- Production funnel --------------------------------------------------
	// Each stage is a subset of the one before it: every article → with a full
	// carousel → plus a video (ready) → scheduled → published.
	$ready_total = $stats['draft_ready'] + $stats['scheduled'] + $stats['published'];
	$funnel = array(
		array( 'label' => __( 'All articles', 'historification' ),    'value' => $stats['total'],          'color' => '#8c8f94' ),
		array( 'label' => __( 'Full carousel', 'historification' ),   'value' => $stats['draft_carousel'] + $stats['draft_ready'] + $stats['scheduled'] + $stats['published'], 'color' => '#5aa6e0' ),
		array( 'label' => __( 'With video', 'historification' ),      'value' => $stats['draft_video'] + $stats['scheduled'] + $stats['published'], 'color' => '#2271b1' ),
		array( 'label' => __( 'Scheduled', 'historification' ),       'value' => $stats['scheduled'],      'color' => '#7048e8' ),
		array( 'label' => __( 'Published', 'historification' ),       'value' => $stats['published'],      'color' => '#00a32a' ),
	);
	$funnel_max = max( 1, $stats['total'] );
	?>
	<div class="hsf-dash-grid hsf-dash-charts">
		<div class="hsf-panel hsf-panel-funnel">
			<div class="hsf-panel-head"><h2><?php esc_html_e( 'Production funnel', 'historification' ); ?></h2></div>
			<div class="hsf-funnel">
				<?php foreach ( $funnel as $stage ) : ?>
					<?php $w = round( (int) $stage['value'] / $funnel_max * 100 ); ?>
					<div class="hsf-funnel-row">
						<span class="hsf-funnel-label"><?php echo esc_html( $stage['label'] ); ?></span>
						<span class="hsf-funnel-bar-wrap">
							<span class="hsf-funnel-bar" style="width:<?php echo esc_attr( max( 2, $w ) ); ?>%;background:<?php echo esc_attr( $stage['color'] ); ?>"></span>
						</span>
						<span class="hsf-funnel-val"><?php echo esc_html( $stage['value'] ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>
			<p class="hsf-panel-foot"><?php esc_html_e( 'Each stage is a subset of the one above — how articles progress from draft to published.', 'historification' ); ?></p>
		</div>

		<?php
		// --- Content mix donut ---------------------------------------------
		$not_ready = max( 0, $stats['draft'] - $stats['draft_ready'] );
		$mix = array(
			array( 'label' => __( 'In production', 'historification' ), 'value' => $not_ready,            'color' => '#dcdcde' ),
			array( 'label' => __( 'Ready', 'historification' ),         'value' => $stats['draft_ready'], 'color' => '#2271b1' ),
			array( 'label' => __( 'Scheduled', 'historification' ),     'value' => $stats['scheduled'],   'color' => '#7048e8' ),
			array( 'label' => __( 'Published', 'historification' ),     'value' => $stats['published'],   'color' => '#00a32a' ),
		);
		?>
		<div class="hsf-panel hsf-panel-donut">
			<div class="hsf-panel-head"><h2><?php esc_html_e( 'Content mix', 'historification' ); ?></h2></div>
			<div class="hsf-donut-wrap">
				<?php
				echo historification_donut( $mix, (string) $stats['total'], __( 'articles', 'historification' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo historification_legend( $mix ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
			</div>
		</div>

		<?php
		// --- Network reach donut -------------------------------------------
		$net = array(
			array( 'label' => 'YouTube',   'value' => (int) $stats['net']['youtube'],   'color' => '#ff0000' ),
			array( 'label' => 'Instagram', 'value' => (int) $stats['net']['instagram'], 'color' => '#d62976' ),
			array( 'label' => 'Facebook',  'value' => (int) $stats['net']['facebook'],  'color' => '#1877f2' ),
		);
		$net_total = $net[0]['value'] + $net[1]['value'] + $net[2]['value'];
		?>
		<div class="hsf-panel hsf-panel-donut">
			<div class="hsf-panel-head"><h2><?php esc_html_e( 'Network reach', 'historification' ); ?></h2></div>
			<div class="hsf-donut-wrap">
				<?php
				echo historification_donut( $net, (string) $net_total, __( 'posts', 'historification' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo historification_legend( $net ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				?>
			</div>
		</div>
	</div>

	<?php
	// --- Facebook performance (imported insights) --------------------------
	if ( class_exists( 'Historification_Insights' ) && Historification_Insights::has_data() ) :
		$fb_totals   = Historification_Insights::totals();
		$fb_top      = Historification_Insights::by_article( 'views', 5 );
		$insights_url = admin_url( 'admin.php?page=' . Historification_Insights::PAGE_SLUG );
		?>
		<div class="hsf-panel hsf-panel-fb">
			<div class="hsf-panel-head">
				<h2><?php esc_html_e( 'Social performance', 'historification' ); ?></h2>
				<a href="<?php echo esc_url( $insights_url ); ?>" class="hsf-panel-link"><?php esc_html_e( 'All insights', 'historification' ); ?></a>
			</div>
			<div class="hsf-fb-dash">
				<div class="hsf-fb-dash-tiles">
					<?php
					$fb_tiles = array(
						'views'       => __( 'Views', 'historification' ),
						'impressions' => __( 'Impressions', 'historification' ),
						'reactions'   => __( 'Reactions', 'historification' ),
						'shares'      => __( 'Shares', 'historification' ),
						'net_follows' => __( 'New follows', 'historification' ),
					);
					foreach ( $fb_tiles as $k => $label ) :
						?>
						<div class="hsf-fb-dash-tile">
							<span class="hsf-fb-dash-num"><?php echo esc_html( Historification_Insights::fmt( isset( $fb_totals->$k ) ? $fb_totals->$k : 0 ) ); ?></span>
							<span class="hsf-fb-dash-label"><?php echo esc_html( $label ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>
				<?php if ( ! empty( $fb_top ) ) : ?>
					<div class="hsf-fb-top">
						<h3><?php esc_html_e( 'Top articles by views', 'historification' ); ?></h3>
						<ol class="hsf-fb-top-list">
							<?php foreach ( $fb_top as $a ) : ?>
								<li>
									<a href="<?php echo esc_url( get_edit_post_link( (int) $a->post_id ) ); ?>"><?php echo esc_html( get_the_title( (int) $a->post_id ) ); ?></a>
									<span class="hsf-fb-top-num"><?php echo esc_html( Historification_Insights::fmt( $a->views ) ); ?></span>
								</li>
							<?php endforeach; ?>
						</ol>
					</div>
				<?php endif; ?>
			</div>
		</div>
	<?php endif; ?>

	<?php if ( is_array( $status ) ) : ?>
		<div class="hsf-panel hsf-panel-networks">
			<div class="hsf-panel-head">
				<h2><?php esc_html_e( 'Connected networks', 'historification' ); ?></h2>
				<a href="<?php echo esc_url( $settings_url ); ?>" class="hsf-panel-link"><?php esc_html_e( 'Manage', 'historification' ); ?></a>
			</div>
			<p class="hsf-net-badges">
				<?php foreach ( $networks as $slug => $label ) : ?>
					<span class="historification-badge <?php echo ! empty( $status[ $slug ] ) ? 'connected' : ''; ?>">
						<?php echo esc_html( $label ); ?>:
						<?php echo ! empty( $status[ $slug ] ) ? esc_html__( 'on', 'historification' ) : esc_html__( 'off', 'historification' ); ?>
					</span>
				<?php endforeach; ?>
			</p>
		</div>
	<?php endif; ?>

	<p class="hsf-dash-cta">
		<a class="button button-primary" href="<?php echo esc_url( $articles_url ); ?>">
			<?php esc_html_e( 'Manage articles', 'historification' ); ?>
		</a>
		<span class="description"><?php esc_html_e( 'View, filter and finish the media for every article Historification created.', 'historification' ); ?></span>
	</p>
</div>
