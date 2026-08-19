<?php
/**
 * Social Insights view — import/sync social stats + per-article performance.
 *
 * @package Historification
 * @var bool                 $has_links   Whether the legacy short-links map exists.
 * @var bool                 $has_data    Whether any insights are stored.
 * @var string               $sort        Current sort metric.
 * @var string               $platform    Platform filter ('' | 'facebook' | 'instagram').
 * @var object|null          $totals      Totals for the current platform filter.
 * @var array<int,object>    $articles    Per-article aggregates (ranked).
 * @var array<int,object>    $unmatched   Unmatched rows.
 * @var array                $summary     Last import/sync summary (transient).
 * @var array{all:int,facebook:int,instagram:int} $counts Row counts per platform.
 * @var bool                 $ig_connected Whether Instagram is connected.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View template: these variables are local to the including render method, not global.


$base_url   = admin_url( 'admin.php?page=' . Historification_Insights::PAGE_SLUG );
$action_url = admin_url( 'admin-post.php' );
// Preserve the platform filter across sort/links.
$view_url   = $platform ? add_query_arg( 'platform', $platform, $base_url ) : $base_url;
$settings_url = admin_url( 'admin.php?page=' . Historification_Settings::PAGE_SLUG );
// Columns shown in the ranked table, in order. ('net_follows' dropped — it was a
// CSV-only, always-0 metric, and followers are account-level, not per-article.)
$cols = array( 'views', 'impressions', 'reactions', 'shares', 'saves' );
?>
<div class="wrap historification-insights">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Social Insights', 'historification' ); ?></h1>
	<hr class="wp-header-end" />

	<?php if ( is_array( $summary ) ) : ?>
		<?php if ( isset( $summary['ig_error'] ) ) : ?>
			<div class="notice notice-error is-dismissible"><p>
				<?php echo esc_html__( 'Instagram sync failed: ', 'historification' ) . esc_html( $summary['ig_error'] ); ?>
			</p></div>
		<?php elseif ( isset( $summary['fb_error'] ) ) : ?>
			<div class="notice notice-error is-dismissible"><p>
				<?php echo esc_html__( 'Facebook sync failed: ', 'historification' ) . esc_html( $summary['fb_error'] ); ?>
			</p></div>
		<?php elseif ( isset( $summary['yt_error'] ) ) : ?>
			<div class="notice notice-error is-dismissible"><p>
				<?php echo esc_html__( 'YouTube sync failed: ', 'historification' ) . esc_html( $summary['yt_error'] ); ?>
			</p></div>
		<?php else : ?>
			<div class="notice notice-success is-dismissible"><p>
				<?php if ( isset( $summary['ig_synced'] ) ) : ?>
					<?php
					printf(
						/* translators: 1: synced posts, 2: matched, 3: unmatched */
						esc_html__( 'Synced %1$d Instagram posts — %2$d matched to articles, %3$d unmatched.', 'historification' ),
						(int) $summary['ig_synced'], (int) $summary['matched'], (int) $summary['unmatched']
					);
					?>
				<?php elseif ( isset( $summary['fb_synced'] ) ) : ?>
					<?php
					printf(
						/* translators: 1: synced posts, 2: matched, 3: unmatched */
						esc_html__( 'Refreshed engagement for %1$d Facebook posts — %2$d matched to articles, %3$d unmatched.', 'historification' ),
						(int) $summary['fb_synced'], (int) $summary['matched'], (int) $summary['unmatched']
					);
					?>
				<?php elseif ( isset( $summary['yt_synced'] ) ) : ?>
					<?php
					printf(
						/* translators: 1: synced videos, 2: matched, 3: unmatched */
						esc_html__( 'Synced %1$d YouTube videos — %2$d matched to articles, %3$d unmatched.', 'historification' ),
						(int) $summary['yt_synced'], (int) $summary['matched'], (int) $summary['unmatched']
					);
					?>
				<?php elseif ( isset( $summary['automatched'] ) ) : ?>
					<?php
					printf(
						/* translators: %d: number auto-matched */
						esc_html__( 'Auto-matched %d posts to articles by caption. The rest had no distinctive match — match those manually below.', 'historification' ),
						(int) $summary['automatched']
					);
					?>
				<?php elseif ( isset( $summary['rematched'] ) ) : ?>
					<?php
					printf(
						/* translators: 1: rows re-checked, 2: matched count */
						esc_html__( 'Re-matched %1$d posts — %2$d now linked to an article.', 'historification' ),
						(int) $summary['rematched'], (int) $summary['matched']
					);
					?>
				<?php elseif ( isset( $summary['imported'] ) ) : ?>
					<?php
					printf(
						/* translators: 1: imported rows, 2: matched, 3: unmatched */
						esc_html__( 'Imported %1$d Facebook posts — %2$d matched to articles, %3$d unmatched.', 'historification' ),
						(int) $summary['imported'], (int) $summary['matched'], (int) $summary['unmatched']
					);
					?>
				<?php endif; ?>
			</p></div>
		<?php endif; ?>
	<?php endif; ?>

	<?php if ( isset( $_GET['hsf_err'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
		<div class="notice notice-error is-dismissible"><p>
			<?php
			$err  = sanitize_key( wp_unslash( $_GET['hsf_err'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$msgs = array(
				'nofile'    => __( 'No file was uploaded. Choose a CSV and try again.', 'historification' ),
				'open'      => __( 'Could not read the uploaded file.', 'historification' ),
				'empty'     => __( 'The file is empty.', 'historification' ),
				'badheader' => __( 'This doesn’t look like a Facebook content export (no “Post ID” column).', 'historification' ),
			);
			echo esc_html( isset( $msgs[ $err ] ) ? $msgs[ $err ] : __( 'The import failed.', 'historification' ) );
			?>
		</p></div>
	<?php endif; ?>

	<p class="description" style="max-width:820px;margin:4px 0 14px;">
		<?php
		printf(
			/* translators: %s: the site's domain, e.g. example.com */
			esc_html__( 'See which articles drive the most views and engagement across social. Instagram, Facebook and YouTube sync automatically from the connected accounts. Every post is matched back to the article that produced it via the %s/a/… link in its caption.', 'historification' ),
			esc_html( (string) wp_parse_url( home_url(), PHP_URL_HOST ) )
		);
		?>
	</p>

	<!-- Sources ───────────────────────────────────────────────────────── -->
	<?php
	// Source cards, built from a small config so all three stay consistent.
	$hsf_sources = array(
		'instagram' => array(
			'icon'    => 'dashicons-instagram',
			'label'   => __( 'Instagram', 'historification' ),
			'action'  => Historification_Insights::SYNC_IG_ACTION,
			'sync'    => __( 'Sync Instagram now', 'historification' ),
			'desc'    => __( 'Views, reach, likes, comments, saves and shares for recent posts.', 'historification' ),
			'count'   => (int) $counts['instagram'],
			/* translators: %d: number of posts */
			'stored'  => __( '%d posts stored.', 'historification' ),
			'conn'    => (bool) $ig_connected,
			/* translators: %s: Settings page URL */
			'connect' => __( 'Connect Instagram in <a href="%s">Settings</a> to sync its stats automatically.', 'historification' ),
			'foll'    => Historification_Insights::ig_followers(),
			/* translators: %s: follower count */
			'foll_tpl'=> __( '· %s followers.', 'historification' ),
		),
		'facebook'  => array(
			'icon'    => 'dashicons-facebook-alt',
			'label'   => __( 'Facebook', 'historification' ),
			'action'  => Historification_Insights::SYNC_FB_ACTION,
			'sync'    => __( 'Sync engagement now', 'historification' ),
			'desc'    => __( 'Reactions, comments, shares and video views from your Page.', 'historification' ),
			'count'   => (int) $counts['facebook'],
			/* translators: %d: number of posts */
			'stored'  => __( '%d Facebook posts stored.', 'historification' ),
			'conn'    => (bool) $fb_connected,
			/* translators: %s: Settings page URL */
			'connect' => __( 'Connect Facebook in <a href="%s">Settings</a> to sync its stats automatically.', 'historification' ),
			'foll'    => Historification_Insights::fb_followers(),
			/* translators: %s: follower count */
			'foll_tpl'=> __( '· %s followers.', 'historification' ),
		),
		'youtube'   => array(
			'icon'    => 'dashicons-video-alt3',
			'label'   => __( 'YouTube', 'historification' ),
			'action'  => Historification_Insights::SYNC_YT_ACTION,
			'sync'    => __( 'Sync YouTube now', 'historification' ),
			'desc'    => __( 'Views, likes, comments and subscribers for recent videos.', 'historification' ),
			'count'   => (int) $counts['youtube'],
			/* translators: %d: number of videos */
			'stored'  => __( '%d videos stored.', 'historification' ),
			'conn'    => (bool) $yt_connected,
			/* translators: %s: Settings page URL */
			'connect' => __( 'Connect YouTube in <a href="%s">Settings</a> to sync video stats automatically.', 'historification' ),
			'foll'    => Historification_Insights::yt_subscribers(),
			/* translators: %s: subscriber count */
			'foll_tpl'=> __( '· %s subscribers.', 'historification' ),
		),
	);
	?>
	<div class="hsf-insights-sources">
		<?php foreach ( $hsf_sources as $slug => $s ) : ?>
			<div class="hsf-panel hsf-source-card">
				<div class="hsf-source-head">
					<h2><span class="dashicons <?php echo esc_attr( $s['icon'] ); ?>"></span> <?php echo esc_html( $s['label'] ); ?></h2>
					<button type="button" class="hsf-info-btn" data-info="src_<?php echo esc_attr( $slug ); ?>"
						data-title="<?php echo esc_attr( sprintf( /* translators: %s: network */ __( '%s sync — what it does', 'historification' ), $s['label'] ) ); ?>"
						title="<?php esc_attr_e( 'What this does', 'historification' ); ?>">i</button>
				</div>
				<?php if ( $s['conn'] ) : ?>
					<p class="description"><?php echo esc_html( $s['desc'] ); ?></p>
					<form method="post" action="<?php echo esc_url( $action_url ); ?>" class="hsf-sync-form">
						<input type="hidden" name="action" value="<?php echo esc_attr( $s['action'] ); ?>" />
						<?php wp_nonce_field( $s['action'] ); ?>
						<button type="submit" class="button button-primary"><?php echo esc_html( $s['sync'] ); ?></button>
						<?php if ( $s['count'] > 0 ) : ?>
							<span class="description"><?php printf( esc_html( $s['stored'] ), (int) $s['count'] ); ?></span>
						<?php endif; ?>
						<?php if ( (int) $s['foll'] > 0 ) : ?>
							<span class="description"><?php printf( esc_html( $s['foll_tpl'] ), esc_html( number_format_i18n( (int) $s['foll'] ) ) ); ?></span>
						<?php endif; ?>
					</form>
					<p class="description hsf-last-sync"><?php echo esc_html( Historification_Insights::last_synced_label( $slug ) ); ?></p>
				<?php else : ?>
					<p class="description">
						<?php
						/* translators: %s: settings URL */
						printf( wp_kses( $s['connect'], array( 'a' => array( 'href' => array() ) ) ), esc_url( $settings_url ) );
						?>
					</p>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
	</div>

	<?php // Daily-limit note (filled in by JS when the browser hits the sync cap). ?>
	<p id="hsf-sync-limit-note" class="description" style="color:#996800;margin:2px 2px 12px;" aria-live="polite"></p>

	<!-- Info popups for the source cards (opened by the ⓘ buttons via admin.js). -->
	<div id="hsf-infodata-src_instagram" hidden>
		<div class="hsf-info">
			<h4><?php esc_html_e( 'What it syncs', 'historification' ); ?></h4>
			<p><?php esc_html_e( 'Per-post views, reach, likes, comments, saves and shares from your Instagram account, plus your follower count. Each post is matched back to the article that produced it.', 'historification' ); ?></p>
			<h4><?php esc_html_e( 'What’s useful to watch', 'historification' ); ?></h4>
			<p><?php esc_html_e( 'Which articles earn the most reach and saves — a strong signal of what your audience wants more of.', 'historification' ); ?></p>
			<h4><?php esc_html_e( 'Good to know', 'historification' ); ?></h4>
			<p><?php esc_html_e( 'Reading Instagram insights needs the “instagram_manage_insights” permission. If a sync returns a permission error, reconnect Instagram once in Settings.', 'historification' ); ?></p>
		</div>
	</div>
	<div id="hsf-infodata-src_facebook" hidden>
		<div class="hsf-info">
			<h4><?php esc_html_e( 'What it syncs', 'historification' ); ?></h4>
			<p><?php esc_html_e( 'Reactions, comments, shares and video views from your connected Facebook Page, plus your Page follower count.', 'historification' ); ?></p>
			<h4><?php esc_html_e( 'What’s useful to watch', 'historification' ); ?></h4>
			<p><?php esc_html_e( 'How much engagement your Page videos earn, and which articles drive it.', 'historification' ); ?></p>
			<h4><?php esc_html_e( 'Good to know', 'historification' ); ?></h4>
			<p><?php esc_html_e( 'Meta no longer provides per-post reach or impressions through its API, so those stay blank for Facebook — only Instagram reports reach.', 'historification' ); ?></p>
		</div>
	</div>
	<div id="hsf-infodata-src_youtube" hidden>
		<div class="hsf-info">
			<h4><?php esc_html_e( 'What it syncs', 'historification' ); ?></h4>
			<p><?php esc_html_e( 'Views, likes and comments for your recent channel videos, plus your subscriber count.', 'historification' ); ?></p>
			<h4><?php esc_html_e( 'What’s useful to watch', 'historification' ); ?></h4>
			<p><?php esc_html_e( 'Watch-time and which videos get shared — the metrics YouTube rewards most.', 'historification' ); ?></p>
			<h4><?php esc_html_e( 'Good to know', 'historification' ); ?></h4>
			<p><?php esc_html_e( 'Views, likes and comments work out of the box. Shares and watch time come from the YouTube Analytics API — reconnect YouTube once in Settings to enable them.', 'historification' ); ?></p>
		</div>
	</div>

	<!-- Shared modal (reused by the ⓘ buttons; driven by admin.js). -->
	<div class="hsf-modal-overlay" id="hsf-modal" hidden>
		<div class="hsf-modal" role="dialog" aria-modal="true" aria-labelledby="hsf-modal-title">
			<div class="hsf-modal-head">
				<h3 id="hsf-modal-title"></h3>
				<button type="button" class="hsf-modal-close" id="hsf-modal-close" aria-label="<?php esc_attr_e( 'Close', 'historification' ); ?>">&times;</button>
			</div>
			<div class="hsf-modal-body" id="hsf-modal-body"></div>
		</div>
	</div>

	<?php if ( $has_data ) : ?>
		<!-- Platform toggle ──────────────────────────────────────────── -->
		<div class="hsf-tabs hsf-platform-tabs">
			<?php
			$tabs = array(
				''          => array( __( 'All', 'historification' ),       $counts['all'] ),
				'facebook'  => array( __( 'Facebook', 'historification' ),  $counts['facebook'] ),
				'instagram' => array( __( 'Instagram', 'historification' ), $counts['instagram'] ),
				'youtube'   => array( __( 'YouTube', 'historification' ),   $counts['youtube'] ),
			);
			foreach ( $tabs as $key => $info ) :
				$url = $key ? add_query_arg( 'platform', $key, $base_url ) : $base_url;
				?>
				<a href="<?php echo esc_url( $url ); ?>" class="hsf-tab <?php echo $platform === $key ? 'is-active' : ''; ?>">
					<?php echo esc_html( $info[0] ); ?>
					<span class="hsf-tab-count"><?php echo esc_html( (int) $info[1] ); ?></span>
				</a>
			<?php endforeach; ?>
		</div>

		<!-- Totals tiles ─────────────────────────────────────────────── -->
		<div class="hsf-insights-tiles">
			<?php
			$tiles = array(
				'fb_posts'     => __( 'Posts', 'historification' ),
				'views'        => __( 'Views', 'historification' ),
				'impressions'  => __( 'Reach / impressions', 'historification' ),
				'reactions'    => __( 'Reactions', 'historification' ),
				'shares'       => __( 'Shares', 'historification' ),
				// Combined audience across every network (IG followers + FB Page
				// followers + YT subscribers) — replaces the old CSV-only "New follows".
				'total_followers' => __( 'Followers', 'historification' ),
			);
			foreach ( $tiles as $key => $label ) :
				$val = ( 'total_followers' === $key )
					? Historification_Insights::total_followers()
					: ( isset( $totals->$key ) ? $totals->$key : 0 );
				?>
				<div class="hsf-insights-tile">
					<span class="hsf-insights-tile-num"><?php echo esc_html( Historification_Insights::fmt( $val ) ); ?></span>
					<span class="hsf-insights-tile-label"><?php echo esc_html( $label ); ?></span>
				</div>
			<?php endforeach; ?>
			<div class="hsf-insights-tile">
				<span class="hsf-insights-tile-num">
					<?php echo esc_html( (int) ( isset( $totals->matched ) ? $totals->matched : 0 ) . '/' . (int) ( isset( $totals->fb_posts ) ? $totals->fb_posts : 0 ) ); ?>
				</span>
				<span class="hsf-insights-tile-label"><?php esc_html_e( 'Matched to articles', 'historification' ); ?></span>
			</div>
		</div>

		<!-- Per-article ranking ──────────────────────────────────────── -->
		<div class="hsf-panel">
			<div class="hsf-panel-head"><h2><?php esc_html_e( 'Articles by performance', 'historification' ); ?></h2></div>
			<table class="widefat striped historification-insights-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Article', 'historification' ); ?></th>
						<th class="hsf-num"><?php esc_html_e( 'Posts', 'historification' ); ?></th>
						<?php foreach ( $cols as $c ) : ?>
							<?php
							$is_active = ( $sort === $c );
							$url       = add_query_arg( 'sort', $c, $view_url );
							?>
							<th class="hsf-num <?php echo $is_active ? 'hsf-sorted' : ''; ?>">
								<a href="<?php echo esc_url( $url ); ?>"><?php echo esc_html( Historification_Insights::metric_label( $c ) ); ?><?php echo $is_active ? ' ▾' : ''; ?></a>
							</th>
						<?php endforeach; ?>
						<th class="hsf-num"><?php esc_html_e( 'Avg watch', 'historification' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php foreach ( $articles as $a ) : ?>
					<?php
					$pid   = (int) $a->post_id;
					$title = get_the_title( $pid );
					$edit  = get_edit_post_link( $pid );
					?>
					<tr>
						<td><strong><a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $title ? $title : sprintf( '#%d', $pid ) ); ?></a></strong></td>
						<td class="hsf-num"><?php echo esc_html( (int) $a->fb_posts ); ?></td>
						<?php foreach ( $cols as $c ) : ?>
							<td class="hsf-num <?php echo $sort === $c ? 'hsf-sorted' : ''; ?>"><?php echo esc_html( Historification_Insights::fmt( $a->$c ) ); ?></td>
						<?php endforeach; ?>
						<td class="hsf-num"><?php echo esc_html( number_format_i18n( (float) $a->avg_seconds, 1 ) . 's' ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $articles ) ) : ?>
					<tr><td colspan="<?php echo esc_attr( count( $cols ) + 3 ); ?>"><?php esc_html_e( 'No posts matched an article yet for this platform.', 'historification' ); ?></td></tr>
				<?php endif; ?>
				</tbody>
			</table>
		</div>

		<!-- Unmatched ────────────────────────────────────────────────── -->
		<?php if ( ! empty( $unmatched ) ) : ?>
			<?php $match_opts = Historification_Insights::match_options(); ?>
			<div class="hsf-panel hsf-unmatched">
				<div class="hsf-panel-head"><h2>
					<?php esc_html_e( 'Unmatched posts', 'historification' ); ?>
					(<span class="hsf-unmatched-count"><?php echo (int) count( $unmatched ); ?></span>)
				</h2></div>
				<p class="description" style="margin:0 12px 10px;">
					<?php esc_html_e( 'These posts couldn’t be tied to an article automatically. Pick the right article from the dropdown and click Match — its numbers then roll into that article’s totals (refresh to see them in the ranking above).', 'historification' ); ?>
				</p>
				<div class="hsf-rematch-form" style="margin:0 12px 10px;">
					<form method="post" action="<?php echo esc_url( $action_url ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( Historification_Insights::REMATCH_ACTION ); ?>" />
						<?php wp_nonce_field( Historification_Insights::REMATCH_ACTION ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Re-match all posts', 'historification' ); ?></button>
					</form>
					<form method="post" action="<?php echo esc_url( $action_url ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( Historification_Insights::AUTOMATCH_ACTION ); ?>" />
						<?php wp_nonce_field( Historification_Insights::AUTOMATCH_ACTION ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Auto-match by caption', 'historification' ); ?></button>
					</form>
					<span class="description"><?php esc_html_e( 'Re-match resolves links; auto-match links unmatched posts whose caption names a unique article.', 'historification' ); ?></span>
				</div>
				<table class="widefat striped historification-insights-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Caption', 'historification' ); ?></th>
							<th><?php esc_html_e( 'Platform', 'historification' ); ?></th>
							<th><?php esc_html_e( 'Type', 'historification' ); ?></th>
							<th class="hsf-num"><?php esc_html_e( 'Views', 'historification' ); ?></th>
							<th class="hsf-num"><?php esc_html_e( 'Reactions', 'historification' ); ?></th>
							<th><?php esc_html_e( 'Match to article', 'historification' ); ?></th>
							<th></th>
						</tr>
					</thead>
					<tbody>
					<?php foreach ( $unmatched as $u ) : ?>
						<tr>
							<td><?php echo esc_html( wp_trim_words( (string) $u->caption, 14, '…' ) ); ?></td>
							<td><?php echo esc_html( isset( Historification_Insights::PLATFORMS[ $u->platform ] ) ? Historification_Insights::PLATFORMS[ $u->platform ] : $u->platform ); ?></td>
							<td><?php echo esc_html( $u->post_type ); ?></td>
							<td class="hsf-num"><?php echo esc_html( Historification_Insights::fmt( $u->views ) ); ?></td>
							<td class="hsf-num"><?php echo esc_html( Historification_Insights::fmt( $u->reactions ) ); ?></td>
							<td class="hsf-match-cell">
								<select class="hsf-match-select" data-fbid="<?php echo esc_attr( $u->fb_post_id ); ?>">
									<option value="">&mdash; <?php esc_html_e( 'choose article', 'historification' ); ?> &mdash;</option>
									<?php foreach ( $match_opts as $oid => $otitle ) : ?>
										<option value="<?php echo (int) $oid; ?>"><?php echo esc_html( $otitle ); ?></option>
									<?php endforeach; ?>
								</select>
								<button type="button" class="button button-small hsf-match-btn"><?php esc_html_e( 'Match', 'historification' ); ?></button>
								<span class="hsf-match-msg" aria-live="polite"></span>
							</td>
							<td>
								<?php if ( $u->post_url ) : ?>
									<a class="button button-small" target="_blank" rel="noopener" href="<?php echo esc_url( $u->post_url ); ?>"><?php esc_html_e( 'View', 'historification' ); ?></a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</div>

			<?php ob_start(); ?>
			( function () {
				document.addEventListener( 'click', function ( e ) {
					var btn = e.target.closest ? e.target.closest( '.hsf-match-btn' ) : null;
					if ( ! btn ) { return; }
					var row = btn.closest( 'tr' );
					var sel = row.querySelector( '.hsf-match-select' );
					var msg = row.querySelector( '.hsf-match-msg' );
					var pid = sel.value;
					if ( ! pid ) { sel.focus(); return; }
					var D = window.HistorificationData || {};
					btn.disabled = true;
					var body = new URLSearchParams();
					body.append( 'action', 'historification_match_insight' );
					body.append( 'nonce', D.nonce || '' );
					body.append( 'fbid', sel.getAttribute( 'data-fbid' ) );
					body.append( 'post_id', pid );
					fetch( D.ajaxUrl, { method: 'POST', credentials: 'same-origin',
						headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() } )
						.then( function ( r ) { return r.json(); } )
						.then( function ( res ) {
							if ( res && res.success ) {
								if ( msg ) { msg.textContent = '✓ ' + ( res.data && res.data.title ? res.data.title : '' ); }
								row.style.transition = 'opacity .35s';
								row.style.opacity = '0.45';
								setTimeout( function () {
									row.parentNode.removeChild( row );
									var c = document.querySelector( '.hsf-unmatched-count' );
									if ( c ) { c.textContent = Math.max( 0, parseInt( c.textContent, 10 ) - 1 ); }
								}, 600 );
							} else {
								btn.disabled = false;
								if ( msg ) { msg.textContent = ( res && res.data && res.data.message ) || 'Failed'; }
							}
						} )
						.catch( function () { btn.disabled = false; if ( msg ) { msg.textContent = 'Network error'; } } );
				} );
			} )();
			<?php wp_add_inline_script( 'historification-admin', ob_get_clean() ); ?>
		<?php endif; ?>

	<?php else : ?>
		<p class="hsf-insights-empty"><?php esc_html_e( 'No insights yet. Sync Instagram, Facebook or YouTube above to get started.', 'historification' ); ?></p>
	<?php endif; ?>

	<?php
	// Client-side daily cap on the sync buttons: at most 10 syncs/day per browser.
	// Deliberately NOT enforced server-side — it's a gentle guardrail against
	// hammering the social APIs, not a security control.
	$hsf_sync_limit = 10;
	?>
	<?php ob_start(); ?>
	( function () {
		var LIMIT = <?php echo (int) $hsf_sync_limit; ?>;
		var KEY   = 'historification_sync_count_<?php echo (int) get_current_user_id(); ?>';
		var MSG   = <?php echo wp_json_encode( sprintf( /* translators: %d: daily sync limit */ __( 'You’ve reached the daily limit of %d syncs. Please try again tomorrow.', 'historification' ), $hsf_sync_limit ) ); ?>;
		function today() { var d = new Date(); return d.getFullYear() + '-' + ( d.getMonth() + 1 ) + '-' + d.getDate(); }
		function read() {
			try { var s = JSON.parse( localStorage.getItem( KEY ) || '{}' ); if ( s && s.date === today() ) { return s; } } catch ( e ) {}
			return { date: today(), count: 0 };
		}
		function write( s ) { try { localStorage.setItem( KEY, JSON.stringify( s ) ); } catch ( e ) {} }
		var forms = Array.prototype.slice.call( document.querySelectorAll( '.hsf-sync-form' ) );
		var note  = document.getElementById( 'hsf-sync-limit-note' );
		function refresh() {
			var over = read().count >= LIMIT;
			forms.forEach( function ( f ) { var b = f.querySelector( 'button[type=submit]' ); if ( b ) { b.disabled = over; } } );
			if ( note ) { note.textContent = over ? MSG : ''; }
		}
		forms.forEach( function ( f ) {
			f.addEventListener( 'submit', function ( e ) {
				var s = read();
				if ( s.count >= LIMIT ) { e.preventDefault(); refresh(); return; }
				s.count += 1; write( s );
			} );
		} );
		refresh();
	} )();
	<?php wp_add_inline_script( 'historification-admin', ob_get_clean() ); ?>
</div>
