<?php
/**
 * Settings page view.
 *
 * @package Historification
 * @var string     $api_key
 * @var string     $api_base
 * @var array      $profile
 * @var array|WP_Error|null $account
 * @var array|WP_Error|null $status
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View template: these variables are local to the including render method, not global.


$networks   = array(
	'youtube'   => __( 'YouTube', 'historification' ),
	'instagram' => __( 'Instagram', 'historification' ),
	'facebook'  => __( 'Facebook', 'historification' ),
);
$wizard_url = admin_url( 'admin.php?page=' . Historification_Wizard::PAGE_SLUG );

// Tab bar — the panels below are grouped under these so the page isn't one long
// scroll. The whole thing is ONE form, so Save (top + bottom) saves every tab.
$hsf_tabs = array(
	'general'    => __( 'Features', 'historification' ),
	'publishing' => __( 'Publishing', 'historification' ),
	'content'    => __( 'Content', 'historification' ),
	'video'      => __( 'Video & captions', 'historification' ),
	'networks'   => __( 'Networks', 'historification' ),
);
?>
<div class="wrap historification-settings">
	<h1><?php esc_html_e( 'Historification Settings', 'historification' ); ?></h1>

	<p class="description" style="margin:4px 0 16px;">
		<a href="<?php echo esc_url( $wizard_url ); ?>"><?php esc_html_e( 'Re-run setup wizard', 'historification' ); ?></a>
		<?php esc_html_e( '— re-answer the guided questions and preview a fresh sample.', 'historification' ); ?>
	</p>

	<?php include HISTORIFICATION_DIR . 'admin/views/partial-automation.php'; ?>

	<?php if ( is_array( $account ) && isset( $account['tier'] ) ) : ?>
		<div class="hsf-panel hsf-settings-plan">
			<div class="hsf-panel-head">
				<h2><?php esc_html_e( 'Plan usage', 'historification' ); ?></h2>
				<span class="hsf-plan-badge"><?php echo esc_html( ucfirst( $account['tier'] ) ); ?></span>
			</div>
			<div class="hsf-settings-plan-bars">
				<?php
				$bars = array(
					array( __( 'Articles this month', 'historification' ), (int) $account['usage_this_month']['articles'], (int) $account['limits']['articles'], '#2271b1' ),
					array( __( 'Publishes this month', 'historification' ), (int) $account['usage_this_month']['publishes'], (int) $account['limits']['publishes'], '#7048e8' ),
				);
				foreach ( $bars as $bar ) :
					list( $label, $used, $limit, $color ) = $bar;
					$pct = $limit > 0 ? min( 100, round( $used / $limit * 100 ) ) : 0;
					?>
					<div class="hsf-usage">
						<div class="hsf-usage-head">
							<span class="hsf-usage-label"><?php echo esc_html( $label ); ?></span>
							<span class="hsf-usage-val"><?php echo esc_html( $used . ' / ' . $limit ); ?></span>
						</div>
						<div class="hsf-usage-track">
							<div class="hsf-usage-fill" style="width:<?php echo esc_attr( $pct ); ?>%;background:<?php echo esc_attr( $color ); ?>"></div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>

			<?php
			$hsf_cur     = sanitize_key( $account['tier'] );
			$has_sub     = ! empty( $account['has_subscription'] );
			$hsf_pending = isset( $account['pending_tier'] ) ? sanitize_key( (string) $account['pending_tier'] ) : '';
			$hsf_plans   = array(
				'free'    => __( 'Free', 'historification' ),
				'starter' => __( 'Starter', 'historification' ),
				'pro'     => __( 'Pro', 'historification' ),
			);
			// Per-plan facts (articles/day + price) from the backend, keyed by tier.
			$hsf_plan_meta = array();
			if ( ! empty( $account['plans'] ) && is_array( $account['plans'] ) ) {
				foreach ( $account['plans'] as $p ) {
					if ( isset( $p['tier'] ) ) {
						$hsf_plan_meta[ $p['tier'] ] = $p;
					}
				}
			}
			/**
			 * Build a plan option label, e.g. "Starter — 1 article/day · £29/mo".
			 * Falls back to just the name if the backend didn't send plan facts.
			 */
			$hsf_plan_label = function ( $val, $name ) use ( $hsf_plan_meta ) {
				if ( empty( $hsf_plan_meta[ $val ] ) ) {
					return $name;
				}
				$m      = $hsf_plan_meta[ $val ];
				$apd    = isset( $m['articles_per_day'] ) ? (int) $m['articles_per_day'] : 0;
				$amonth = isset( $m['articles_month'] ) ? (int) $m['articles_month'] : 0;
				$price  = isset( $m['price_gbp'] ) ? (int) $m['price_gbp'] : 0;
				if ( $apd > 0 ) {
					/* translators: %d: number of articles */
					$articles = sprintf( _n( '%d article/day', '%d articles/day', $apd, 'historification' ), $apd );
				} else {
					/* translators: %d: number of articles */
					$articles = sprintf( _n( '%d article/month', '%d articles/month', $amonth, 'historification' ), $amonth );
				}
				/* translators: %d: monthly price in GBP */
				$price_txt = $price > 0 ? sprintf( __( '£%d/mo', 'historification' ), $price ) : __( 'Free', 'historification' );
				return $name . ' — ' . $articles . ' · ' . $price_txt;
			};
			?>
			<div class="hsf-plan-change">
				<label for="hsf-plan-select"><strong><?php esc_html_e( 'Change plan', 'historification' ); ?></strong></label>
				<?php $hsf_help_url = admin_url( 'admin.php?page=' . Historification_Support::PAGE_SLUG ); ?>
				<div class="hsf-plan-change-row">
					<select id="hsf-plan-select" <?php disabled( (bool) $hsf_pending ); ?>>
						<?php foreach ( $hsf_plans as $val => $label ) : ?>
							<option value="<?php echo esc_attr( $val ); ?>" <?php selected( $hsf_pending ? $hsf_pending : $hsf_cur, $val ); ?>>
								<?php echo esc_html( $hsf_plan_label( $val, $label ) ); ?><?php echo $val === $hsf_cur ? ' (' . esc_html__( 'current', 'historification' ) . ')' : ''; ?>
							</option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="button button-primary" id="hsf-plan-apply" data-help="<?php echo esc_url( $hsf_help_url ); ?>" <?php disabled( (bool) $hsf_pending ); ?>><?php esc_html_e( 'Change plan', 'historification' ); ?></button>
					<span class="hsf-plan-msg" id="hsf-plan-msg" aria-live="polite"></span>
				</div>
				<p class="description" id="hsf-plan-pending" <?php echo $hsf_pending ? '' : 'style="display:none"'; ?>>
					<?php
					if ( $hsf_pending ) {
						printf(
							/* translators: 1: plan name, 2: date */
							esc_html__( 'Scheduled: your plan changes to %1$s on %2$s.', 'historification' ),
							esc_html( isset( $hsf_plans[ $hsf_pending ] ) ? $hsf_plans[ $hsf_pending ] : $hsf_pending ),
							esc_html( ! empty( $account['pending_at'] ) ? gmdate( 'j M Y', strtotime( $account['pending_at'] ) ) : '' )
						);
					}
					?>
				</p>
				<p class="description hsf-plan-locked" id="hsf-plan-locked" <?php echo $hsf_pending ? '' : 'style="display:none"'; ?>>
					<?php
					printf(
						/* translators: %s: link to the Help & Feedback page */
						wp_kses( __( 'A change is already scheduled, so the plan is locked. To adjust or cancel it, please <a href="%s">open a support ticket</a>.', 'historification' ), array( 'a' => array( 'href' => array() ) ) ),
						esc_url( $hsf_help_url )
					);
					?>
				</p>
				<p class="description" <?php echo $hsf_pending ? 'style="display:none"' : ''; ?> id="hsf-plan-hint"><?php esc_html_e( 'Plan changes take effect on the 1st of next month. Your current plan stays active until then.', 'historification' ); ?></p>
			</div>
		</div>
	<?php elseif ( $api_key && is_wp_error( $account ) ) : ?>
		<div class="notice notice-error inline"><p>
			<?php
			/* translators: %s: error message */
			echo esc_html( sprintf( __( 'Could not connect to the Historification service: %s', 'historification' ), $account->get_error_message() ) );
			?>
		</p></div>
	<?php endif; ?>

	<h2 class="nav-tab-wrapper hsf-settings-tabs">
		<?php foreach ( $hsf_tabs as $key => $label ) : ?>
			<a href="#<?php echo esc_attr( $key ); ?>" class="nav-tab" data-tab="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
	</h2>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hsf-settings-form">
		<input type="hidden" name="action" value="historification_save_settings" />
		<?php wp_nonce_field( 'historification_save_settings' ); ?>

		<div class="hsf-save-row hsf-save-top"><?php submit_button( '', 'primary', 'submit_top', false ); ?></div>

		<!-- ── Tab: Features ─────────────────────────────────────────────── -->
		<div class="hsf-tab-panel" data-panel="general">
			<?php
			// The connection (API key + backend URL) is provisioned by Historification,
			// not something the site owner changes — so it's hidden by default. Operators
			// can reveal it with: add_filter( 'historification_show_connection', '__return_true' );
			if ( apply_filters( 'historification_show_connection', false ) ) :
				?>
			<div class="hsf-panel">
				<div class="hsf-panel-head"><h2><?php esc_html_e( 'Connection', 'historification' ); ?></h2></div>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="hsf_api_key"><?php esc_html_e( 'API key', 'historification' ); ?></label></th>
						<td>
							<input name="api_key" id="hsf_api_key" type="password" class="regular-text"
								value="<?php echo esc_attr( $api_key ); ?>" autocomplete="off" placeholder="hsf_…" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hsf_api_base"><?php esc_html_e( 'Backend URL', 'historification' ); ?></label></th>
						<td>
							<input name="api_base" id="hsf_api_base" type="url" class="regular-text"
								value="<?php echo esc_attr( $api_base ); ?>" />
							<p class="description"><?php esc_html_e( 'Leave as default unless instructed otherwise.', 'historification' ); ?></p>
						</td>
					</tr>
				</table>
			</div>
			<?php endif; ?>

			<div class="hsf-panel">
				<div class="hsf-panel-head"><h2><?php esc_html_e( 'Features', 'historification' ); ?></h2></div>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Ken Burns slideshow', 'historification' ); ?></th>
						<td>
							<label>
								<input name="hsf_slideshow_enabled" type="checkbox" value="1"
									<?php checked( Historification_Frontend::site_enabled() ); ?> />
								<?php esc_html_e( 'Enable the "Visual Summary" slideshow site-wide', 'historification' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'When off, the slideshow disappears from every published article and the per-article switch is hidden in the editor.', 'historification' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'YouTube video embed', 'historification' ); ?></th>
						<td>
							<label>
								<input name="hsf_video_embed_enabled" type="checkbox" value="1"
									<?php checked( Historification_Frontend::video_site_enabled() ); ?> />
								<?php esc_html_e( 'Embed the published YouTube video beside each article intro', 'historification' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'When off, articles no longer show the YouTube video. The video stays published on YouTube — only the embed on your site is hidden.', 'historification' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Auto-publish to social', 'historification' ); ?></th>
						<td>
							<label>
								<input name="hsf_auto_social_enabled" type="checkbox" value="1"
									<?php checked( '1' === get_option( HISTORIFICATION_OPT_AUTO_SOCIAL, '1' ) ); ?> />
								<?php esc_html_e( 'When a scheduled article goes live, also publish its narrated video to your connected networks', 'historification' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'On each article\'s scheduled slot, the narrated video is published to every connected network (YouTube, Instagram, Facebook) with an AI-generated caption per network (1 credit each). Networks already posted to are skipped. When off, publishing stays manual from the editor.', 'historification' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Auto-build content on the 1st', 'historification' ); ?></th>
						<td>
							<label>
								<input name="hsf_auto_generate_enabled" type="checkbox" value="1"
									<?php checked( Historification_Pipeline::auto_generate_enabled() ); ?> />
								<?php esc_html_e( 'On the 1st of each month, automatically build the content for any articles still waiting (recommended — on by default)', 'historification' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'This is the heart of the automation: once a month we create the full set (article → image carousel → narrated video) for every draft still waiting for its content — so a month of posts is built and scheduled without you clicking “Generate everything.” It stops automatically when your monthly plan limit is reached, and only builds drafts that already exist (create them with “Generate ideas”). Turn it off only if you prefer to build everything by hand.', 'historification' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Email me when something fails', 'historification' ); ?></th>
						<td>
							<label>
								<input name="hsf_error_emails_enabled" type="checkbox" value="1"
									<?php checked( '0' !== get_option( HISTORIFICATION_OPT_ERROR_EMAILS, '1' ) ); ?> />
								<?php esc_html_e( 'Email me if an article stops before it is finished (recommended — on by default)', 'historification' ); ?>
							</label>
							<p class="description">
								<?php
								printf(
									/* translators: %s: the site admin email address */
									esc_html__( 'Sent to %s, at most once a day and only when something new has gone wrong. Failed articles are also flagged on the Articles page with a “Try again” button.', 'historification' ),
									esc_html( get_option( 'admin_email' ) )
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Daily analytics refresh', 'historification' ); ?></th>
						<td>
							<label>
								<input name="hsf_auto_insights_enabled" type="checkbox" value="1"
									<?php checked( Historification_Insights::auto_sync_enabled() ); ?> />
								<?php esc_html_e( 'Refresh your social analytics automatically once a day (recommended — on by default)', 'historification' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Once a day, views, likes, comments and follower counts are pulled from every connected network, so Social Insights is up to date without you pressing “Sync now”. Networks you have not connected are skipped, and one network failing never stops the others. It costs no credits.', 'historification' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Real photos in articles', 'historification' ); ?></th>
						<td>
							<label>
								<input name="hsf_article_images_enabled" type="checkbox" value="1"
									<?php checked( '1' === get_option( HISTORIFICATION_OPT_ARTICLE_IMAGES, '1' ) ); ?> />
								<?php esc_html_e( 'Illustrate generated articles with real photos from Wikimedia Commons (free to use)', 'historification' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'When generating an article, looks up real, freely-licensed photos (Wikimedia Commons) of the key subjects it mentions — people, places, events, landmarks or objects — and inserts them inline with a caption and attribution. Only confident matches are added; nothing is inserted if no suitable image is found. You can also flip this per article with the switch next to the “Generate article” button.', 'historification' ); ?>
							</p>
						</td>
					</tr>
				</table>
			</div>
		</div>

		<!-- ── Tab: Publishing ───────────────────────────────────────────── -->
		<div class="hsf-tab-panel" data-panel="publishing">
			<div class="hsf-panel">
				<div class="hsf-panel-head"><h2><?php esc_html_e( 'Publishing schedule', 'historification' ); ?></h2></div>
				<table class="form-table" role="presentation">
					<?php
					// Publishing cadence + times are the client's own choice (fully editable).
						$hsf_freq_key = Historification_Schedule::frequency();
						$hsf_freqs    = Historification_Schedule::available_frequencies();
						$hsf_times    = Historification_Schedule::times();
						$hsf_slots    = (array) get_option( HISTORIFICATION_OPT_PUBLISH_SLOTS, array() );
						$hsf_time1    = isset( $hsf_times[0] ) ? $hsf_times[0] : '10:00';
						$hsf_time2    = isset( $hsf_slots[1] ) ? (string) $hsf_slots[1] : ( isset( $hsf_times[1] ) ? $hsf_times[1] : '14:00' );
					?>
					<tr>
						<th scope="row"><label for="hsf_publish_frequency"><?php esc_html_e( 'Publishing frequency', 'historification' ); ?></label></th>
						<td>
							<select name="publish_frequency" id="hsf_publish_frequency">
								<?php foreach ( $hsf_freqs as $hsf_fk ) : ?>
									<option value="<?php echo esc_attr( $hsf_fk ); ?>" <?php selected( $hsf_freq_key, $hsf_fk ); ?>><?php echo esc_html( Historification_Schedule::frequency_label( $hsf_fk ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description" style="max-width:640px;"><?php esc_html_e( 'How often Historification publishes a ready article. Change it any time. Your plan monthly article allowance still applies - choose a pace that fits it. New ready articles are auto-assigned the next free slot.', 'historification' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Publish time(s)', 'historification' ); ?></th>
						<td>
							<label><?php esc_html_e( 'First', 'historification' ); ?> <input type="time" name="publish_time_1" value="<?php echo esc_attr( $hsf_time1 ); ?>" /></label>
							&nbsp;&nbsp;
							<label><?php esc_html_e( 'Second (used only when publishing twice a day)', 'historification' ); ?> <input type="time" name="publish_time_2" value="<?php echo esc_attr( $hsf_time2 ); ?>" /></label>
							<p class="description"><?php esc_html_e( 'Times of day in your site local timezone (set it under Settings then General). The second time is only used when you publish twice a day.', 'historification' ); ?></p>
						</td>
					</tr>
				</table>
			</div>
		</div>

		<!-- ── Tab: Content ──────────────────────────────────────────────── -->
		<div class="hsf-tab-panel" data-panel="content">
			<div class="hsf-panel">
				<div class="hsf-panel-head"><h2><?php esc_html_e( 'Topic profile', 'historification' ); ?></h2></div>
				<p class="description" style="margin-top:0;"><?php esc_html_e( 'This defines the editorial context every generation inherits.', 'historification' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="hsf_brand"><?php esc_html_e( 'Business or brand name', 'historification' ); ?></label></th>
						<td><input name="brand_name" id="hsf_brand" type="text" class="regular-text" value="<?php echo esc_attr( $profile['brand_name'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsf_niche"><?php esc_html_e( 'Niche', 'historification' ); ?></label></th>
						<td><textarea name="niche" id="hsf_niche" rows="2" class="large-text"><?php echo esc_textarea( $profile['niche'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'e.g. “Brazilian politics from a pragmatic, pro-market left perspective”. Narrow is better.', 'historification' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsf_voice"><?php esc_html_e( 'Voice & tone', 'historification' ); ?></label></th>
						<td><textarea name="voice" id="hsf_voice" rows="2" class="large-text"><?php echo esc_textarea( $profile['voice'] ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsf_audience"><?php esc_html_e( 'Target audience', 'historification' ); ?></label></th>
						<td><textarea name="target_audience" id="hsf_audience" rows="2" class="large-text"><?php echo esc_textarea( $profile['target_audience'] ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsf_guardrails"><?php esc_html_e( 'Editorial guardrails', 'historification' ); ?></label></th>
						<td><textarea name="guardrails" id="hsf_guardrails" rows="2" class="large-text"><?php echo esc_textarea( $profile['guardrails'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Things to always avoid or always include.', 'historification' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="hsf_carousel_style"><?php esc_html_e( 'Image style', 'historification' ); ?></label></th>
						<td><textarea name="carousel_style" id="hsf_carousel_style" rows="3" class="large-text" placeholder="<?php esc_attr_e( 'e.g. Bold, modern flat editorial illustration; vibrant palette; clean geometric composition; square 1:1; no text in the image.', 'historification' ); ?>"><?php echo esc_textarea( isset( $profile['carousel_style'] ) ? $profile['carousel_style'] : '' ); ?></textarea>
							<p class="description"><?php esc_html_e( 'The visual look applied to every carousel and video image — describe the art style (e.g. “modern flat illustration”, “photographic”, “vintage engraving”). Leave blank to use the default refined editorial illustration. Always end with “square 1:1, no text in the image”.', 'historification' ); ?></p></td>
					</tr>
				</table>
			</div>

			<div class="hsf-panel">
				<div class="hsf-panel-head"><h2><?php esc_html_e( 'Article content', 'historification' ); ?></h2></div>
				<p class="description" style="max-width:680px;margin-top:0;">
					<?php esc_html_e( 'How the full article body is written when you click “Generate article”. Your topic profile (niche, voice, audience) is always applied automatically, and Historification always adds the required output format (title, excerpt, tags, etc.) — so you can’t break generation by editing this.', 'historification' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="hsf_article_prompt"><?php esc_html_e( 'Writing instructions', 'historification' ); ?></label></th>
						<td>
							<textarea name="hsf_article_prompt" id="hsf_article_prompt" rows="12" class="large-text code"><?php echo esc_textarea( Historification_Generate::article_prompt() ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Length, structure, tone and style rules for the article body.', 'historification' ); ?></p>
						</td>
					</tr>
				</table>
			</div>

			<div class="hsf-panel">
				<div class="hsf-panel-head"><h2><?php esc_html_e( 'Article ideas', 'historification' ); ?></h2></div>
				<p class="description" style="max-width:680px;margin-top:0;">
					<?php esc_html_e( '“Generate article ideas” on the Articles page creates a batch of draft headlines in your editorial voice. Tune how they’re generated here.', 'historification' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Ideas per batch', 'historification' ); ?></th>
						<td>
							<strong class="hsf-fixed-value"><?php echo esc_html( Historification_Ideas::count() ); ?></strong>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hsf_ideas_prompt"><?php esc_html_e( 'Idea instructions', 'historification' ); ?></label></th>
						<td>
							<textarea name="hsf_ideas_prompt" id="hsf_ideas_prompt" rows="9" class="large-text code"><?php echo esc_textarea( Historification_Ideas::prompt() ); ?></textarea>
							<p class="description">
								<?php
								printf(
									/* translators: %s: placeholder token */
									esc_html__( 'How ideas are brainstormed. Your topic profile (niche, voice, audience) is always applied automatically. Placeholder: %s. Historification always adds the required output format.', 'historification' ),
									'{count}'
								);
								?>
							</p>
						</td>
					</tr>
				</table>
			</div>
		</div>

		<!-- ── Tab: Video & captions ─────────────────────────────────────── -->
		<div class="hsf-tab-panel" data-panel="video">
			<div class="hsf-panel">
				<div class="hsf-panel-head"><h2><?php esc_html_e( 'Narrated video script', 'historification' ); ?></h2></div>
				<p class="description" style="max-width:680px;margin-top:0;">
					<?php esc_html_e( 'Controls how the voiceover script is written. The placeholders below are filled in automatically for each video; Historification always adds the slide descriptions and the required output format.', 'historification' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="hsf_narration_prompt"><?php esc_html_e( 'Script instructions', 'historification' ); ?></label></th>
						<td>
							<textarea name="hsf_narration_prompt" id="hsf_narration_prompt" rows="12" class="large-text code"><?php echo esc_textarea( Historification_Narration::prompt() ); ?></textarea>
							<p class="description">
								<?php
								printf(
									/* translators: %s: list of placeholder tokens */
									esc_html__( 'Available placeholders: %s — leave them in the text and they get replaced per video.', 'historification' ),
									'{title}, {count}, {word_range}, {voice}'
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Words per slide', 'historification' ); ?></th>
						<td>
							<?php
								$ranges     = Historification_Narration::ranges();
								$range_rows = array(
									'short'  => array( __( 'Short', 'historification' ), '15-25', __( '~45-75 seconds', 'historification' ), __( 'Default', 'historification' ) ),
									'medium' => array( __( 'Medium', 'historification' ), '30-45', __( '~1.5-2 minutes', 'historification' ), '' ),
									'long'   => array( __( 'Long', 'historification' ), '50-70', __( 'Over 2 minutes', 'historification' ), '' ),
								);
							?>
							<table class="hsf-ranges-table">
								<thead>
									<tr>
										<th scope="col"><?php esc_html_e( 'Length tier', 'historification' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Words per slide', 'historification' ); ?></th>
										<th scope="col"><?php esc_html_e( 'Approximate video length', 'historification' ); ?></th>
									</tr>
								</thead>
								<tbody>
								<?php foreach ( $range_rows as $key => $row ) : ?>
									<tr>
										<th scope="row">
											<span class="hsf-range-tier"><?php echo esc_html( $row[0] ); ?></span>
											<?php if ( $row[3] ) : ?><span class="hsf-range-tag"><?php echo esc_html( $row[3] ); ?></span><?php endif; ?>
										</th>
										<td class="hsf-range-value"><?php echo esc_html( $ranges[ $key ] ); ?></td>
										<td class="hsf-range-note"><?php echo esc_html( $row[2] ); ?></td>
									</tr>
								<?php endforeach; ?>
								</tbody>
							</table>
							<p class="description" id="hsf-ranges-help"><?php esc_html_e( 'How many words are spoken per slide, for each length tier. Each video picks a tier via the "Narration length" dropdown in the article\'s Video settings (Narrated video card → Video settings); the default is Short. Fewer words = shorter video. A safety cap quietly speeds up any video that would otherwise exceed ~2 minutes (it rarely triggers except on Long), so nothing ever runs over.', 'historification' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hsf_video_hook"><?php esc_html_e( 'Opening hook', 'historification' ); ?></label></th>
						<td>
							<textarea name="hsf_video_hook" id="hsf_video_hook" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'e.g. Promise to explain why the left is actually capitalist', 'historification' ); ?>"><?php echo esc_textarea( Historification_Narration::hook() ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Optional. A line the narrator opens every video with — describe what it should say or promise (not the exact words). The script rephrases it freshly each video so they don’t feel repetitive. Leave blank for no hook.', 'historification' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hsf_video_cta"><?php esc_html_e( 'Call-to-action', 'historification' ); ?></label></th>
						<td>
							<textarea name="hsf_video_cta" id="hsf_video_cta" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'e.g. Ask viewers to comment if they are left-wing and capitalist, and why', 'historification' ); ?>"><?php echo esc_textarea( Historification_Narration::cta() ); ?></textarea>
							<p class="description">
								<?php esc_html_e( 'Optional. A short spoken invitation — e.g. to comment, or to use the link in bio. Describe what to invite (not the exact words). Rephrased each video. Leave blank for none.', 'historification' ); ?>
							</p>
							<p>
								<label for="hsf_video_cta_placement"><strong><?php esc_html_e( 'Placement:', 'historification' ); ?></strong></label>
								<?php $hsf_cta_place = Historification_Narration::cta_placement(); ?>
								<select name="hsf_video_cta_placement" id="hsf_video_cta_placement">
									<option value="early" <?php selected( 'early', $hsf_cta_place ); ?>><?php esc_html_e( 'Beginning (first ~15 seconds)', 'historification' ); ?></option>
									<option value="middle" <?php selected( 'middle', $hsf_cta_place ); ?>><?php esc_html_e( 'Middle of the video', 'historification' ); ?></option>
								</select>
								<span class="description"><?php esc_html_e( 'Where the call-to-action is spoken.', 'historification' ); ?></span>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="hsf_video_outro"><?php esc_html_e( 'Closing line', 'historification' ); ?></label></th>
						<td>
							<textarea name="hsf_video_outro" id="hsf_video_outro" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'e.g. Read the full article on our website, link in bio', 'historification' ); ?>"><?php echo esc_textarea( Historification_Narration::outro() ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Optional. A short sign-off the narrator ends every video with — e.g. pointing viewers to the full article or the link in bio. Describe what it should say (not the exact words); it is rephrased each video. Leave blank for no closing line.', 'historification' ); ?></p>
						</td>
					</tr>
				</table>
			</div>

			<div class="hsf-panel">
				<div class="hsf-panel-head"><h2><?php esc_html_e( 'Social captions', 'historification' ); ?></h2></div>
				<p class="description" style="max-width:680px;margin-top:0;">
					<?php esc_html_e( 'When you publish an article to a network, the “Generate caption” button writes the post caption in your brand voice. Optionally steer it here — most usefully, list hashtags it should always include to widen reach.', 'historification' ); ?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="hsf_caption_prompt"><?php esc_html_e( 'Caption instructions', 'historification' ); ?></label></th>
						<td>
							<textarea name="hsf_caption_prompt" id="hsf_caption_prompt" rows="6" class="large-text" placeholder="<?php esc_attr_e( 'e.g. Write an inviting caption that sparks debate. Always end with these hashtags plus a few relevant ones: #example1 #example2', 'historification' ); ?>"><?php echo esc_textarea( Historification_Publish::caption_prompt() ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Optional. Extra instructions for the caption generator — tone, a call-to-action, and hashtags to always include (list them explicitly). Leave blank for the default (an inviting caption with relevant hashtags). Write it in your site language.', 'historification' ); ?></p>
						</td>
					</tr>
				</table>
			</div>
		</div>

		<!-- ── Tab: Networks ─────────────────────────────────────────────── -->
		<div class="hsf-tab-panel" data-panel="networks">
			<div class="hsf-panel">
				<div class="hsf-panel-head"><h2><?php esc_html_e( 'Connected networks', 'historification' ); ?></h2></div>
				<?php if ( ! $api_key ) : ?>
					<p class="description" style="margin:0;"><?php esc_html_e( 'Finish setup first, then connect your networks here.', 'historification' ); ?></p>
				<?php else : ?>
					<div class="hsf-net-list">
						<?php foreach ( $networks as $slug => $label ) : ?>
							<?php $connected = is_array( $status ) && ! empty( $status[ $slug ] ); ?>
							<div class="hsf-net-row">
								<span class="hsf-net-name"><?php echo esc_html( $label ); ?></span>
								<span class="historification-badge <?php echo $connected ? 'connected' : ''; ?>">
									<?php echo $connected ? esc_html__( 'Connected', 'historification' ) : esc_html__( 'Not connected', 'historification' ); ?>
								</span>
								<?php if ( $connected ) : ?>
									<a class="button" href="<?php echo esc_url( Historification_OAuth::disconnect_url( $slug ) ); ?>"><?php esc_html_e( 'Disconnect', 'historification' ); ?></a>
								<?php else : ?>
									<a class="button button-primary" href="<?php echo esc_url( Historification_OAuth::connect_url( $slug ) ); ?>"><?php esc_html_e( 'Connect', 'historification' ); ?></a>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</div>
					<p class="hsf-panel-foot"><?php esc_html_e( 'Connecting Facebook or Instagram links both via one Meta login.', 'historification' ); ?></p>
				<?php endif; ?>
			</div>
		</div>

		<div class="hsf-save-row hsf-save-bottom"><?php submit_button(); ?></div>
	</form>

	<?php ob_start(); ?>
	( function () {
		var KEY   = 'historification_settings_tab';
		var tabs  = Array.prototype.slice.call( document.querySelectorAll( '.hsf-settings-tabs .nav-tab' ) );
		var panels = Array.prototype.slice.call( document.querySelectorAll( '.hsf-tab-panel' ) );
		if ( ! tabs.length ) { return; }
		function names() { return tabs.map( function ( t ) { return t.getAttribute( 'data-tab' ); } ); }
		function activate( key ) {
			if ( names().indexOf( key ) === -1 ) { key = tabs[0].getAttribute( 'data-tab' ); }
			tabs.forEach( function ( t ) { t.classList.toggle( 'nav-tab-active', t.getAttribute( 'data-tab' ) === key ); } );
			panels.forEach( function ( p ) { p.classList.toggle( 'is-active', p.getAttribute( 'data-panel' ) === key ); } );
			try { localStorage.setItem( KEY, key ); } catch ( e ) {}
		}
		tabs.forEach( function ( t ) {
			t.addEventListener( 'click', function ( e ) { e.preventDefault(); activate( t.getAttribute( 'data-tab' ) ); } );
		} );
		var stored = '';
		try { stored = localStorage.getItem( KEY ) || ''; } catch ( e ) {}
		activate( ( location.hash ? location.hash.slice( 1 ) : '' ) || stored || tabs[0].getAttribute( 'data-tab' ) );
	} )();

	// Self-serve plan change.
	( function () {
		var btn = document.getElementById( 'hsf-plan-apply' );
		if ( ! btn ) { return; }
		var sel = document.getElementById( 'hsf-plan-select' );
		var msg = document.getElementById( 'hsf-plan-msg' );
		var pend = document.getElementById( 'hsf-plan-pending' );
		var PLAN = {
			current: <?php echo wp_json_encode( isset( $hsf_cur ) ? $hsf_cur : '' ); ?>,
			hasSub: <?php echo ! empty( $has_sub ) ? 'true' : 'false'; ?>,
			effective: <?php echo wp_json_encode( date_i18n( 'j F Y', strtotime( 'first day of next month' ) ) ); ?>,
			labels: <?php echo wp_json_encode( isset( $hsf_plans ) ? $hsf_plans : array() ); ?>
		};
		var T = {
			ask: <?php echo wp_json_encode( __( 'Change your plan to {new}?', 'historification' ) ); ?>,
			keep: <?php echo wp_json_encode( __( 'Keep your {cur} plan and cancel any scheduled change?', 'historification' ) ); ?>,
			effect: <?php echo wp_json_encode( __( 'This takes effect on {date}. Your current {cur} plan stays active until then.', 'historification' ) ); ?>,
			stripe: <?php echo wp_json_encode( __( 'Your Stripe billing will be updated at your next billing date.', 'historification' ) ); ?>,
			cancel: <?php echo wp_json_encode( __( 'Your subscription will be cancelled at the end of the paid period. There is no refund for the remaining time.', 'historification' ) ); ?>,
			upgrade: <?php echo wp_json_encode( __( 'Subscribe to the {new} plan now? You\'ll be taken to our secure Stripe checkout to enter your card. Your plan starts as soon as payment goes through.', 'historification' ) ); ?>,
			cont: <?php echo wp_json_encode( __( 'Continue?', 'historification' ) ); ?>
		};
		function fill( s, map ) { return s.replace( /\{(\w+)\}/g, function ( _m, k ) { return map[ k ] != null ? map[ k ] : ''; } ); }
		function label( t ) { return PLAN.labels[ t ] || t; }
		var lockedNote = document.getElementById( 'hsf-plan-locked' );
		var hintNote = document.getElementById( 'hsf-plan-hint' );
		// Free accounts upgrade immediately on payment, not on the 1st of next
		// month — so show upgrade-appropriate wording (the "1st of next month"
		// rule only applies to switching between paid plans / downgrading).
		if ( hintNote && PLAN.current === 'free' ) {
			hintNote.textContent = <?php echo wp_json_encode( __( 'Upgrading starts your subscription straight away — you pay securely by card and your new plan is active immediately.', 'historification' ) ); ?>;
		}
		// Once a change is scheduled the plan is locked — no further self-service
		// changes; they must open a ticket. Reflect that immediately (no reload).
		function lockPlan() {
			sel.disabled = true;
			btn.disabled = true;
			if ( lockedNote ) { lockedNote.style.display = ''; }
			if ( hintNote ) { hintNote.style.display = 'none'; }
		}

		btn.addEventListener( 'click', function () {
			var D = window.HistorificationData || {};
			var tier = sel.value;
			var isUpgrade = ( PLAN.current === 'free' && tier !== 'free' );
			// Build a plain-language confirmation before doing anything.
			var lines = [];
			if ( tier === PLAN.current ) {
				lines.push( fill( T.keep, { cur: label( PLAN.current ) } ) );
			} else if ( isUpgrade ) {
				// Free -> paid activates on payment, not on the 1st — so no
				// "takes effect next month" language here.
				lines.push( fill( T.upgrade, { 'new': label( tier ) } ) );
			} else {
				lines.push( fill( T.ask, { 'new': label( tier ) } ), '' );
				lines.push( fill( T.effect, { date: PLAN.effective, cur: label( PLAN.current ) } ) );
				if ( PLAN.hasSub ) { lines.push( tier === 'free' ? T.cancel : T.stripe ); }
			}
			lines.push( '', T.cont );
			if ( ! window.confirm( lines.join( '\n' ) ) ) { return; }

			msg.textContent = <?php echo wp_json_encode( __( 'Saving…', 'historification' ) ); ?>;
			msg.style.color = '#996800';
			btn.disabled = true;
			var body = new URLSearchParams();
			body.set( 'action', 'historification_change_plan' );
			body.set( 'nonce', D.nonce );
			body.set( 'tier', tier );
			fetch( D.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					btn.disabled = false;
					if ( ! res || ! res.success ) {
						msg.textContent = ( res && res.data && res.data.message ) || <?php echo wp_json_encode( __( 'Could not change the plan.', 'historification' ) ); ?>;
						msg.style.color = '#b32d2e';
						return;
					}
					var d = res.data || {};
					if ( d.status === 'locked' ) {
						msg.textContent = '';
						lockPlan();
						return;
					}
					if ( d.status === 'needs_checkout' && d.checkout_url ) {
						msg.textContent = d.message || <?php echo wp_json_encode( __( 'Opening secure checkout…', 'historification' ) ); ?>;
						msg.style.color = '#996800';
						// Full-page redirect to Stripe (no popup blocker); Stripe
						// returns the browser to this Settings page after payment.
						window.location.assign( d.checkout_url );
						return;
					}
					msg.textContent = d.message || <?php echo wp_json_encode( __( 'Saved.', 'historification' ) ); ?>;
					msg.style.color = '#007017';
					if ( d.pending_tier && pend ) {
						pend.style.display = '';
						pend.textContent = ( d.message || '' );
						lockPlan();   // a change is now scheduled → lock further edits
					} else if ( pend ) {
						pend.style.display = 'none';
					}
				} )
				.catch( function () {
					btn.disabled = false;
					msg.textContent = <?php echo wp_json_encode( __( 'Network error — please try again.', 'historification' ) ); ?>;
					msg.style.color = '#b32d2e';
				} );
		} );
	} )();
	<?php wp_add_inline_script( 'historification-admin', ob_get_clean() ); ?>
</div>
