<?php
/**
 * Generate meta box: three visually separated components (article, carousel,
 * narrated video), each with its media preview and an activity log.
 *
 * @package Historification
 * @var WP_Post $post
 * @var array   $images
 * @var array   $prompts
 * @var array   $punchlines
 * @var array   $segments
 * @var string  $video_url
 * @var string  $carousel_job
 * @var string  $video_job
 * @var array   $logs       array( component => entries[] ), newest first
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View template: these variables are local to the including render method, not global.


$configured = historification()->api->is_configured();

/**
 * Inline brand logo for a social network. Greyscale wireframe until published,
 * full brand colour once live. Returns raw SVG (static plugin output).
 *
 * @param string $platform  youtube|instagram|facebook.
 * @param bool   $published  Whether the post is live on that network.
 * @return string
 */
function historification_network_logo( $platform, $published ) {
	$grey = '#8c8f94';
	if ( 'youtube' === $platform ) {
		$c = $published ? '#FF0000' : $grey;
		return '<svg class="hsf-net-logo" viewBox="0 0 24 24" aria-hidden="true">'
			. '<rect x="1" y="5" width="22" height="14" rx="4" fill="' . $c . '"/>'
			. '<path d="M10 8.6 L16 12 L10 15.4 Z" fill="#fff"/></svg>';
	}
	if ( 'facebook' === $platform ) {
		$c = $published ? '#1877F2' : $grey;
		return '<svg class="hsf-net-logo" viewBox="0 0 24 24" aria-hidden="true">'
			. '<rect x="1.5" y="1.5" width="21" height="21" rx="6" fill="' . $c . '"/>'
			. '<path fill="#fff" d="M13.4 21v-6.8h2.05l.35-2.6h-2.4V9.9c0-.75.2-1.26 1.28-1.26h1.2V6.32c-.21-.03-.93-.09-1.77-.09-1.75 0-2.95 1.07-2.95 3.03v1.54H9.1v2.6h1.81V21z"/></svg>';
	}
	// Instagram: gradient when published, grey camera outline when not. Unique
	// gradient id per render to avoid duplicate-id collisions on the page.
	if ( $published ) {
		$uid = 'hsfIg' . wp_unique_id();
		return '<svg class="hsf-net-logo" viewBox="0 0 24 24" aria-hidden="true">'
			. '<defs><linearGradient id="' . esc_attr( $uid ) . '" x1="0" y1="1" x2="1" y2="0">'
			. '<stop offset="0" stop-color="#feda75"/><stop offset="0.45" stop-color="#d62976"/>'
			. '<stop offset="1" stop-color="#4f5bd5"/></linearGradient></defs>'
			. '<rect x="1.5" y="1.5" width="21" height="21" rx="6" fill="url(#' . esc_attr( $uid ) . ')"/>'
			. '<rect x="6" y="6" width="12" height="12" rx="4" fill="none" stroke="#fff" stroke-width="1.7"/>'
			. '<circle cx="12" cy="12" r="3.1" fill="none" stroke="#fff" stroke-width="1.7"/>'
			. '<circle cx="16.7" cy="7.3" r="1.05" fill="#fff"/></svg>';
	}
	return '<svg class="hsf-net-logo" viewBox="0 0 24 24" aria-hidden="true">'
		. '<rect x="6" y="6" width="12" height="12" rx="4" fill="none" stroke="' . $grey . '" stroke-width="1.7"/>'
		. '<circle cx="12" cy="12" r="3.1" fill="none" stroke="' . $grey . '" stroke-width="1.7"/>'
		. '<circle cx="16.7" cy="7.3" r="1.05" fill="' . $grey . '"/></svg>';
}

/**
 * Render the kebab (⋮) menu for a component card.
 *
 * @param string $component  article|carousel|video.
 * @param string $regenerate Optional label for a regenerate action.
 * @param bool   $show_regen Whether the regenerate item should appear.
 */
function historification_render_kebab( $component, $regenerate = '', $show_regen = false, $archived_count = 0, $extra = array(), $archived_label = '', $menu_prepend = '' ) {
	?>
	<div class="hsf-kebab">
		<button type="button" class="hsf-kebab-btn" aria-haspopup="true" aria-expanded="false" title="<?php esc_attr_e( 'More actions', 'historification' ); ?>">&#8942;</button>
		<div class="hsf-kebab-menu" hidden>
			<?php
			// Plugin-built switch controls; escaped at build time, filtered again here.
			echo wp_kses(
				$menu_prepend,
				array(
					'div'   => array( 'class' => true ),
					'label' => array(
						'class' => true,
						'title' => true,
						'for'   => true,
					),
					'input' => array(
						'type'     => true,
						'id'       => true,
						'class'    => true,
						'checked'  => true,
						'disabled' => true,
					),
					'span'  => array( 'class' => true ),
				)
			);
			?>
			<button type="button" class="hsf-kebab-item" data-action="log" data-component="<?php echo esc_attr( $component ); ?>">
				<?php esc_html_e( 'Activity log', 'historification' ); ?>
			</button>
			<?php foreach ( $extra as $item ) : ?>
				<button type="button" class="hsf-kebab-item" data-action="<?php echo esc_attr( $item['action'] ); ?>"
					data-component="<?php echo esc_attr( $component ); ?>"
					<?php if ( ! empty( $item['url'] ) ) : ?>data-url="<?php echo esc_url( $item['url'] ); ?>"<?php endif; ?>>
					<?php echo esc_html( $item['label'] ); ?>
				</button>
			<?php endforeach; ?>
			<?php if ( $archived_count > 0 ) : ?>
				<button type="button" class="hsf-kebab-item" data-action="archive" data-component="<?php echo esc_attr( $component ); ?>">
					<?php
					/* translators: %d: number of archived items */
					$label_tpl = $archived_label ? $archived_label : __( 'Archived images (%d)', 'historification' );
					echo esc_html( sprintf( $label_tpl, $archived_count ) );
					?>
				</button>
			<?php endif; ?>
			<?php if ( $regenerate && $show_regen ) : ?>
				<button type="button" class="hsf-kebab-item" data-action="regenerate" data-component="<?php echo esc_attr( $component ); ?>">
					<?php echo esc_html( $regenerate ); ?>
				</button>
			<?php endif; ?>
		</div>
	</div>
	<?php
}

/**
 * Render a component's log entries into a hidden container the modal reads.
 *
 * @param string $component Component key.
 * @param array  $entries   Log entries (newest first).
 */
function historification_render_log_data( $component, $entries ) {
	?>
	<div id="hsf-logdata-<?php echo esc_attr( $component ); ?>" hidden>
		<?php if ( $entries ) : ?>
			<ul class="hsf-log-list">
				<?php foreach ( $entries as $entry ) : ?>
					<li class="<?php echo ( false !== strpos( $entry['m'], 'FAILED' ) ) ? 'is-fail' : ''; ?>">
						<span class="hsf-log-time"><?php echo esc_html( $entry['t'] ); ?> UTC</span>
						<?php echo esc_html( $entry['m'] ); ?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<p class="description"><?php esc_html_e( 'No activity yet.', 'historification' ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}
?>
<div class="historification-generate" data-post="<?php echo esc_attr( $post->ID ); ?>"
	data-active="<?php echo esc_attr( wp_json_encode( $active_jobs ) ); ?>">

	<p class="hsf-back-to-articles">
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Historification_Articles::PAGE_SLUG ) ); ?>" class="button">
			<span class="dashicons dashicons-arrow-left-alt2"></span>
			<?php esc_html_e( 'All Articles', 'historification' ); ?>
		</a>
	</p>

	<?php if ( ! $configured ) : ?>
		<div class="notice notice-warning inline"><p>
			<?php
			printf(
				/* translators: %s: settings URL */
				wp_kses( __( 'Add your API key in <a href="%s">Historification Settings</a> to enable generation.', 'historification' ), array( 'a' => array( 'href' => array() ) ) ),
				esc_url( admin_url( 'admin.php?page=' . Historification_Settings::PAGE_SLUG ) )
			);
			?>
		</p></div>
	<?php else : ?>
		<?php
		// What this article's steps will draw from: the monthly article allowance
		// and the credits its carousel + narrated video consume.
		echo wp_kses(
			Historification_Usage::strip( array( 'articles', 'credits' ) ),
			array(
				'div'    => array( 'class' => true ),
				'span'   => array(
					'class' => true,
					'title' => true,
				),
				'strong' => array(),
			)
		);
		?>
	<?php endif; ?>

	<!-- ── Publishing schedule ─────────────────────────────────────────────
	     When this article publishes, its media goes out to every network, so
	     the slot is only offered once the carousel + video are ready. ── -->
	<?php
	$hsf_sched_ts   = (int) get_post_meta( $post->ID, Historification_CPT::META_SCHEDULED_AT, true );
	$hsf_is_pub     = 'publish' === $post->post_status;
	$hsf_is_ready   = Historification_CPT::is_ready( $post->ID );
	?>
	<div class="hsf-card">
		<div class="hsf-card-head">
			<span class="hsf-state <?php echo ( $hsf_is_pub || $hsf_sched_ts ) ? 'is-ok' : 'is-bad'; ?>">
				<?php echo ( $hsf_is_pub || $hsf_sched_ts ) ? '&#10003;' : '&#10005;'; ?>
			</span>
			<h4>📅 <?php esc_html_e( 'Publishing schedule', 'historification' ); ?></h4>
			<span class="hsf-chip <?php echo ( $hsf_is_pub || $hsf_sched_ts ) ? 'is-ready' : ''; ?>">
				<?php
				if ( $hsf_is_pub ) {
					esc_html_e( 'Published', 'historification' );
				} elseif ( $hsf_sched_ts ) {
					echo esc_html( Historification_Schedule::format( $hsf_sched_ts ) );
				} else {
					esc_html_e( 'Not scheduled', 'historification' );
				}
				?>
			</span>
		</div>
		<div class="hsf-card-body">
			<?php if ( $hsf_is_pub ) : ?>
				<p class="description">
					<?php
					/* translators: %s: publication date/time */
					printf( esc_html__( 'Published on %s.', 'historification' ), esc_html( get_the_date( 'M j, Y', $post ) . ' ' . get_the_date( 'H:i', $post ) ) );
					?>
				</p>
			<?php elseif ( ! $hsf_is_ready ) : ?>
				<p class="description">
					<?php esc_html_e( 'This article will become schedulable once its carousel and narrated video are both ready. Publishing sends the post and pushes the video to your connected networks.', 'historification' ); ?>
				</p>
			<?php else : ?>
				<p class="description">
					<?php esc_html_e( 'When this date arrives, the article is published and its video is pushed to your connected networks.', 'historification' ); ?>
				</p>
				<div class="hsf-sched-cell" data-post="<?php echo esc_attr( $post->ID ); ?>">
					<input type="datetime-local" class="hsf-sched-input"
						value="<?php echo esc_attr( $hsf_sched_ts ? wp_date( 'Y-m-d\TH:i', $hsf_sched_ts ) : '' ); ?>" />
					<span class="hsf-sched-actions">
						<a href="#" class="hsf-sched-save"><?php esc_html_e( 'Save', 'historification' ); ?></a>
						<?php if ( $hsf_sched_ts ) : ?>
							&middot; <a href="#" class="hsf-sched-clear"><?php esc_html_e( 'Clear', 'historification' ); ?></a>
						<?php else : ?>
							&middot; <a href="#" class="hsf-sched-next"><?php esc_html_e( 'Next free slot', 'historification' ); ?></a>
						<?php endif; ?>
					</span>
					<span class="hsf-sched-msg" aria-live="polite"></span>
				</div>
			<?php endif; ?>
		</div>
	</div>

	<!-- ── 1. Article — only shown while the post has no content; once
	     written, the editor itself IS the article and this card vanishes. ── -->
	<?php $has_content = '' !== trim( (string) $post->post_content ); ?>
	<?php if ( ! $has_content ) : ?>
		<div class="hsf-card">
			<div class="hsf-card-head">
				<h4>📝 <?php esc_html_e( 'Article', 'historification' ); ?></h4>
				<span class="hsf-chip"><?php esc_html_e( 'Empty', 'historification' ); ?></span>
				<span class="hsf-status" id="hsf-article-status"></span>
				<?php
				// The article generation options (real photos, references) live in
				// this card's kebab menu. They are per-article switches but "sticky":
				// flipping one saves it as the default for all future articles.
				ob_start();
				?>
				<div class="hsf-kebab-toggle">
					<label class="hsf-switch hsf-images-switch" title="<?php esc_attr_e( 'Add real photos from Wikimedia Commons (free to use, with attribution)', 'historification' ); ?>">
						<input type="checkbox" id="hsf-article-images" <?php checked( '1' === get_option( HISTORIFICATION_OPT_ARTICLE_IMAGES, '1' ) ); ?> />
						<span class="hsf-switch-slider"></span>
					</label>
					<span class="hsf-kebab-toggle-label"><?php esc_html_e( 'Add real photos', 'historification' ); ?></span>
				</div>
				<div class="hsf-kebab-toggle">
					<label class="hsf-switch hsf-images-switch" title="<?php esc_attr_e( 'Add numbered citations and a references list for the non-obvious claims', 'historification' ); ?>">
						<input type="checkbox" id="hsf-article-references" <?php checked( '1' === get_option( HISTORIFICATION_OPT_ARTICLE_REFERENCES, '1' ) ); ?> />
						<span class="hsf-switch-slider"></span>
					</label>
					<span class="hsf-kebab-toggle-label"><?php esc_html_e( 'Add references', 'historification' ); ?></span>
				</div>
				<div class="hsf-kebab-sep"></div>
				<?php
				$hsf_article_toggles = ob_get_clean();
				historification_render_kebab( 'article', '', false, 0, array(), '', $hsf_article_toggles );
				?>
			</div>
			<div class="hsf-card-body">
				<p class="description"><?php esc_html_e( 'Enter a one-line editorial brief; the engine writes the title, body, excerpt, category, tags and countries into the post.', 'historification' ); ?></p>
				<?php
				// If this draft was created from a generated idea, seed the brief
				// so the writer can expand it into a full article in one click.
				$hsf_idea_brief = (string) get_post_meta( $post->ID, Historification_Ideas::META_BRIEF, true );
				$hsf_topic_seed = '' !== $hsf_idea_brief ? $hsf_idea_brief : (string) $post->post_title;
				?>
				<?php if ( '' !== $hsf_idea_brief ) : ?>
					<p class="description" style="color:#007017;margin:0 0 6px;"><?php esc_html_e( 'Pre-filled from a generated idea — edit the brief or generate as-is.', 'historification' ); ?></p>
				<?php endif; ?>
				<input type="text" class="large-text" id="hsf-topic" value="<?php echo esc_attr( $hsf_topic_seed ); ?>" placeholder="<?php esc_attr_e( 'e.g. the history of the dive watch', 'historification' ); ?>" />
				<p class="hsf-article-actions">
						<button type="button" class="button button-primary" id="hsf-generate-article" <?php disabled( ! $configured ); ?>>
							<?php esc_html_e( 'Generate article', 'historification' ); ?>
						</button>
						<span class="description hsf-article-opts-hint"><?php esc_html_e( 'Photo and reference options are in the menu (top-right).', 'historification' ); ?></span>
					</p>
			</div>
			<?php historification_render_log_data( 'article', $logs['article'] ); ?>
		</div>
	<?php endif; ?>

	<!-- ── 2. Image carousel ──────────────────────────────────────────── -->
	<?php
	$live_count = count( array_filter( $images ) );
	$has_full   = $live_count >= 10;
	?>
	<div class="hsf-card">
		<div class="hsf-card-head">
			<h4>
				<span class="hsf-state <?php echo $has_full ? 'is-ok' : 'is-bad'; ?>"
					title="<?php echo $has_full ? esc_attr__( 'All 10 images present', 'historification' ) : esc_attr__( 'Images missing', 'historification' ); ?>">
					<?php echo $has_full ? '&#10003;' : '&#10005;'; ?>
				</span>
				🖼️ <?php esc_html_e( 'Image carousel', 'historification' ); ?>
			</h4>
			<span class="hsf-chip <?php echo $live_count ? 'is-ready' : ''; ?>" id="hsf-carousel-chip">
				<?php
				echo $live_count
					/* translators: %d: image count */
					? esc_html( sprintf( __( '%d images', 'historification' ), $live_count ) )
					: esc_html__( 'None yet', 'historification' );
				?>
			</span>
			<span class="hsf-status" id="hsf-carousel-status"></span>
			<?php historification_render_kebab( 'carousel', __( 'Regenerate carousel', 'historification' ), $has_full, count( $archived ) ); ?>
		</div>
		<div class="hsf-card-body">
			<p class="description"><?php esc_html_e( 'Generates 10 images from the saved article, in your site style. Save the post first. Hover an image for its scene; the caption is its punchline.', 'historification' ); ?></p>
			<!-- Visible only while images are missing; with a full set the
			     regenerate action lives in the kebab menu instead. -->
			<p id="hsf-carousel-btn-row" <?php echo $has_full ? 'hidden' : ''; ?>>
				<button type="button" class="button" id="hsf-generate-carousel" <?php disabled( ! $configured ); ?>>
					<?php esc_html_e( 'Generate carousel', 'historification' ); ?>
				</button>
			</p>
			<div class="hsf-thumbs" id="hsf-carousel-thumbs">
				<?php
				// Once a carousel exists, always show the full set of 10 slots so a
				// missing image (e.g. one the model refused) appears as an empty,
				// individually-regeneratable slot rather than silently vanishing.
				$slot_total = $live_count > 0 ? max( 10, count( $images ) ) : count( $images );
				for ( $i = 0; $i < $slot_total; $i++ ) :
					$img = isset( $images[ $i ] ) ? $images[ $i ] : '';
					?>
					<?php if ( '' !== (string) $img ) : ?>
						<figure class="hsf-thumb" data-slot="<?php echo esc_attr( $i ); ?>">
							<a href="<?php echo esc_url( $img ); ?>" target="_blank" rel="noopener">
								<img src="<?php echo esc_url( $img ); ?>" alt=""
									title="<?php echo esc_attr( isset( $prompts[ $i ] ) ? $prompts[ $i ] : '' ); ?>" />
							</a>
							<button type="button" class="hsf-archive-btn" data-slot="<?php echo esc_attr( $i ); ?>"
								title="<?php esc_attr_e( 'Archive this image — empties the slot so you can regenerate it', 'historification' ); ?>">🗄</button>
							<?php if ( isset( $punchlines[ $i ] ) && '' !== $punchlines[ $i ] ) : ?>
								<figcaption><?php echo esc_html( $punchlines[ $i ] ); ?></figcaption>
							<?php endif; ?>
						</figure>
					<?php else : ?>
						<figure class="hsf-thumb hsf-thumb-empty" data-slot="<?php echo esc_attr( $i ); ?>">
							<div class="hsf-empty-slot" role="button" tabindex="0"
								title="<?php esc_attr_e( 'Open to edit the prompt and generate this image', 'historification' ); ?>">
								<span class="hsf-empty-slot-num"><?php /* translators: %d: carousel slot number */ echo esc_html( sprintf( __( 'Slot %d', 'historification' ), $i + 1 ) ); ?></span>
								<span class="hsf-empty-slot-hint">✏️ <?php esc_html_e( 'Click to edit prompt & generate', 'historification' ); ?></span>
								<span class="hsf-empty-slot-preview"><?php echo esc_html( wp_trim_words( isset( $prompts[ $i ] ) ? $prompts[ $i ] : '', 14 ) ); ?></span>
								<textarea class="hsf-slot-prompt" hidden><?php echo esc_textarea( isset( $prompts[ $i ] ) ? $prompts[ $i ] : '' ); ?></textarea>
								<span class="hsf-status hsf-slot-status"></span>
							</div>
							<?php if ( isset( $punchlines[ $i ] ) && '' !== $punchlines[ $i ] ) : ?>
								<figcaption><?php echo esc_html( $punchlines[ $i ] ); ?></figcaption>
							<?php endif; ?>
						</figure>
					<?php endif; ?>
				<?php endfor; ?>
			</div>

			<?php
			// Instagram carousel publishing — styled feature row (above Ken Burns).
			$ig_connected = is_array( $status ) && ! empty( $status['instagram'] );
			$ig_rec = get_post_meta( $post->ID, Historification_CPT::META_PUBLISH_PREFIX . 'ig_carousel', true );
			$ig_url = ( is_array( $ig_rec ) && ! empty( $ig_rec['post_url'] ) ) ? $ig_rec['post_url'] : '';
			$ig_can = $has_full && $ig_connected;
			$ig_tip = ! $has_full
				? __( 'You need all 10 images before posting to Instagram.', 'historification' )
				: ( ! $ig_connected ? __( 'Connect Instagram in Settings first.', 'historification' ) : '' );

			// One shared caption for every network: the saved shared caption if
			// present, else a sensible default of title + excerpt + link. (Also
			// reused by the video publish rows below — same $shared_caption.)
			$shared_caption = (string) get_post_meta( $post->ID, Historification_CPT::META_CAPTION, true );
			if ( '' === $shared_caption ) {
				$shared_caption = $post->post_title;
				if ( $post->post_excerpt ) {
					$shared_caption .= "\n\n" . $post->post_excerpt;
				}
				$shared_caption .= "\n\n" . sprintf(
					/* translators: 1: site name, 2: article URL */
					__( 'Read more on %1$s: %2$s', 'historification' ),
					get_bloginfo( 'name' ),
					Historification_CPT::public_permalink( $post->ID )
				);
			}
			?>
			<div class="hsf-feature-row hsf-ig-row<?php echo ( $ig_can || $ig_url ) ? '' : ' is-disabled'; ?>" id="hsf-ig-row">
				<?php
				// Logo is greyscale wireframe until the carousel is published to
				// Instagram, then full brand colour (mirrors the old site).
				$ig_published = (bool) $ig_url;
				?>
				<svg class="hsf-ig-logo <?php echo $ig_published ? 'is-published' : ''; ?>" viewBox="0 0 24 24" width="34" height="34" aria-hidden="true" focusable="false">
					<defs>
						<linearGradient id="hsfIgGrad" x1="0" y1="1" x2="1" y2="0">
							<stop offset="0" stop-color="#feda75"/>
							<stop offset="0.45" stop-color="#d62976"/>
							<stop offset="1" stop-color="#4f5bd5"/>
						</linearGradient>
					</defs>
					<?php if ( $ig_published ) : ?>
						<rect class="hsf-ig-bg" x="1.5" y="1.5" width="21" height="21" rx="6" fill="url(#hsfIgGrad)"/>
					<?php endif; ?>
					<rect x="6" y="6" width="12" height="12" rx="4" fill="none"
						stroke="<?php echo $ig_published ? '#fff' : '#8c8f94'; ?>" stroke-width="1.7"/>
					<circle cx="12" cy="12" r="3.1" fill="none"
						stroke="<?php echo $ig_published ? '#fff' : '#8c8f94'; ?>" stroke-width="1.7"/>
					<circle cx="16.7" cy="7.3" r="1.05" fill="<?php echo $ig_published ? '#fff' : '#8c8f94'; ?>"/>
				</svg>
				<span class="hsf-slideshow-text">
					<strong><?php esc_html_e( 'Post carousel to Instagram', 'historification' ); ?></strong>
					<span class="description"><?php esc_html_e( 'Publish all 10 images as an Instagram album post.', 'historification' ); ?></span>
				</span>
				<span class="hsf-ig-action">
					<span class="hsf-status" id="hsf-ig-status"></span>
					<?php if ( $ig_url ) : ?>
						<a class="button" href="<?php echo esc_url( $ig_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View on Instagram', 'historification' ); ?></a>
						<button type="button" class="button hsf-ig-verify" title="<?php esc_attr_e( 'Check if it\'s still live on Instagram', 'historification' ); ?>" aria-label="<?php esc_attr_e( 'Re-check Instagram post', 'historification' ); ?>"><span class="dashicons dashicons-update"></span></button>
					<?php else : ?>
						<span class="hsf-tip"<?php if ( ! $ig_can && $ig_tip ) : ?> data-tip="<?php echo esc_attr( $ig_tip ); ?>"<?php endif; ?>>
							<button type="button" class="button button-primary hsf-ig-post-btn" <?php disabled( ! $ig_can ); ?>><?php esc_html_e( 'Post to Instagram', 'historification' ); ?></button>
						</span>
					<?php endif; ?>
					<button type="button" class="hsf-info-btn" data-info="igcarousel"
						data-title="<?php esc_attr_e( 'Instagram carousel — how it works', 'historification' ); ?>"
						title="<?php esc_attr_e( 'About this feature', 'historification' ); ?>">i</button>
				</span>
				<textarea class="hsf-ig-default-caption" hidden><?php echo esc_textarea( $shared_caption ); ?></textarea>
			</div>

			<?php if ( Historification_Frontend::site_enabled() ) : ?>
				<?php $slideshow_on = $has_full && Historification_Frontend::enabled( $post->ID ); ?>
				<div class="hsf-slideshow-row<?php echo $has_full ? '' : ' is-disabled'; ?>" id="hsf-slideshow-row"
					<?php if ( ! $has_full ) : ?>
						data-tip="<?php esc_attr_e( 'You need all 10 images before this slideshow can be enabled.', 'historification' ); ?>"
					<?php endif; ?>>
					<label class="hsf-switch">
						<input type="checkbox" id="hsf-slideshow-toggle" name="hsf_show_slideshow" value="1"
							<?php checked( $slideshow_on ); ?> <?php disabled( ! $has_full ); ?> />
						<span class="hsf-switch-slider"></span>
					</label>
					<input type="hidden" id="hsf-slideshow-present" name="hsf_show_slideshow_present" value="1" <?php disabled( ! $has_full ); ?> />
					<span class="hsf-slideshow-text">
						<strong><?php esc_html_e( 'Ken Burns slideshow', 'historification' ); ?></strong>
						<span class="description"><?php esc_html_e( 'Show the animated "Visual Summary" player on the public article page.', 'historification' ); ?></span>
					</span>
					<button type="button" class="hsf-info-btn" data-info="slideshow"
						data-title="<?php esc_attr_e( 'Ken Burns slideshow — how it works', 'historification' ); ?>"
						title="<?php esc_attr_e( 'About this feature', 'historification' ); ?>">i</button>
				</div>
			<?php endif; ?>
		</div>
		<?php historification_render_log_data( 'carousel', $logs['carousel'] ); ?>
		<div id="hsf-infodata-igcarousel" hidden>
			<div class="hsf-info">
				<h4><?php esc_html_e( 'What it does', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'Publishes all 10 carousel images as a single Instagram album (a "carousel" post) to the Instagram Business account connected in Settings. The Instagram logo on the row is a grey outline until the post is live, then turns full colour.', 'historification' ); ?></p>

				<h4><?php esc_html_e( 'What you need first', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'All 10 images present, and Instagram connected (Historification → Settings → Connected networks). If either is missing the button is greyed out and hovering it explains why.', 'historification' ); ?></p>

				<h4><?php esc_html_e( 'The caption', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'When you click "Post to Instagram" you can edit the caption first. It starts from the article title, summary and link. The "Generate caption (1 credit)" button writes an Instagram-tuned caption with AI in your brand voice. Your caption is remembered — even if you later remove the post, it is kept so you can re-post with the same text.', 'historification' ); ?></p>

				<h4><?php esc_html_e( 'How to delete a published post', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'For your security, the plugin can publish but cannot delete posts from your Instagram. To remove one, delete it directly in the Instagram app or website. Then come back here and click the small refresh icon (↻) next to "View on Instagram": the plugin re-checks the post, sees it is gone, and resets this row to "Post to Instagram" so you can publish again. If Instagram can\'t be reached at that moment, nothing is changed (a temporary glitch will never wrongly mark your post as deleted).', 'historification' ); ?></p>

				<h4><?php esc_html_e( 'Why can\'t I publish a carousel to Facebook or YouTube?', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'A 10-image swipeable carousel is an Instagram-native format. Facebook Pages and YouTube don\'t offer the same multi-image album post through their publishing tools, so the carousel goes to Instagram only. For Facebook and YouTube you share the narrated video instead — use the Publish section below, which turns this same carousel into a video for those networks.', 'historification' ); ?></p>

				<h4><?php esc_html_e( 'Does it cost anything?', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'Publishing the carousel counts as one "publish" against your monthly plan. Generating a caption with AI costs 1 credit. Editing or posting your own caption text is free.', 'historification' ); ?></p>
			</div>
		</div>
		<div id="hsf-infodata-slideshow" hidden>
			<div class="hsf-info">
				<h4><?php esc_html_e( 'What it is', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'The "Visual Summary — Article in Motion" player turns the 10 carousel images into an animated slideshow on the public article page: each image slowly pans and zooms (the "Ken Burns" effect), cross-fading to the next every 8 seconds, with the punchline captions, a slide counter, a progress bar and a pause control. It requires the complete set of 10 images — partial carousels never show it.', 'historification' ); ?></p>

				<h4><?php esc_html_e( 'Where it appears by default', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'It is placed automatically next to the LAST section of the article (usually the conclusion), floated to the right so the text wraps around it — the same placement the original Obelisk site used. If the article has no section headings, it appears centered at the end. On phones it always centers above the closing text.', 'historification' ); ?></p>
				<svg viewBox="0 0 460 200" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Default placement diagram">
					<rect x="10" y="10" width="280" height="180" rx="6" fill="#f6f7f7" stroke="#dcdcde"/>
					<rect x="25" y="25" width="180" height="10" rx="3" fill="#c3c4c7"/>
					<rect x="25" y="45" width="250" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="25" y="57" width="250" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="25" y="69" width="230" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="25" y="92" width="120" height="9" rx="3" fill="#c3c4c7"/>
					<rect x="25" y="110" width="130" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="25" y="122" width="130" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="25" y="134" width="125" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="25" y="146" width="130" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="25" y="158" width="110" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="165" y="105" width="110" height="70" rx="6" fill="#fd7e14" opacity="0.85"/>
					<text x="220" y="143" font-size="10" fill="#fff" text-anchor="middle" font-family="sans-serif"><?php esc_html_e( 'Slideshow', 'historification' ); ?></text>
					<text x="150" y="100" font-size="9" fill="#8c8f94" font-family="sans-serif"><?php esc_html_e( 'Last section ("Conclusion")', 'historification' ); ?></text>
					<rect x="330" y="10" width="100" height="180" rx="8" fill="#f6f7f7" stroke="#dcdcde"/>
					<rect x="342" y="25" width="76" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="342" y="37" width="76" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="350" y="55" width="60" height="50" rx="5" fill="#fd7e14" opacity="0.85"/>
					<rect x="342" y="115" width="76" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="342" y="127" width="70" height="6" rx="3" fill="#e0e0e0"/>
					<text x="380" y="180" font-size="9" fill="#8c8f94" text-anchor="middle" font-family="sans-serif"><?php esc_html_e( 'Phone: centered', 'historification' ); ?></text>
				</svg>

				<h4><?php esc_html_e( 'How to choose your own position', 'historification' ); ?></h4>
				<p>
					<?php esc_html_e( 'Add this shortcode anywhere in the article (in a Shortcode block or its own paragraph):', 'historification' ); ?>
					<code>[historification_slideshow]</code>
				</p>
				<p><?php esc_html_e( 'When the shortcode is present, automatic placement switches off and the player renders exactly where you put it. Remove the shortcode to return to the default position.', 'historification' ); ?></p>
				<svg viewBox="0 0 280 170" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Custom placement diagram">
					<rect x="10" y="10" width="260" height="150" rx="6" fill="#f6f7f7" stroke="#dcdcde"/>
					<rect x="25" y="25" width="160" height="9" rx="3" fill="#c3c4c7"/>
					<rect x="25" y="44" width="230" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="25" y="56" width="230" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="75" y="72" width="130" height="40" rx="5" fill="#fd7e14" opacity="0.85"/>
					<text x="140" y="95" font-size="9" fill="#fff" text-anchor="middle" font-family="sans-serif">[historification_slideshow]</text>
					<rect x="25" y="124" width="230" height="6" rx="3" fill="#e0e0e0"/>
					<rect x="25" y="136" width="200" height="6" rx="3" fill="#e0e0e0"/>
				</svg>

				<h4><?php esc_html_e( 'Per-article switch', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'The toggle next to this button controls THIS article only. It unlocks once all 10 carousel images exist, and is on by default for complete carousels.', 'historification' ); ?></p>

				<h4><?php esc_html_e( 'Turning it off everywhere', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'Historification → Settings → Features → untick "Enable the Visual Summary slideshow site-wide". That removes the player from every published article at once and hides this toggle on all posts. Per-article settings are remembered and come back if you re-enable it.', 'historification' ); ?></p>
			</div>
		</div>
		<div id="hsf-archivedata-carousel" hidden>
			<?php if ( $archived ) : ?>
				<?php
				// Slots an archived image can return to (currently empty ones).
				$empty_slots = array();
				foreach ( $images as $slot_i => $slot_url ) {
					if ( '' === (string) $slot_url ) {
						$empty_slots[] = $slot_i;
					}
				}
				?>
				<div class="hsf-archive-grid">
					<?php foreach ( array_reverse( $archived, true ) as $arch_idx => $rec ) : ?>
						<figure class="hsf-archive-item">
							<a href="<?php echo esc_url( $rec['url'] ); ?>" target="_blank" rel="noopener">
								<img src="<?php echo esc_url( $rec['url'] ); ?>" alt="" />
							</a>
							<figcaption>
								<strong><?php /* translators: %d: carousel slot number */ echo esc_html( sprintf( __( 'Slot %d', 'historification' ), (int) $rec['slot'] + 1 ) ); ?></strong>
								<span class="hsf-log-time"><?php echo esc_html( $rec['archived_at'] ); ?> UTC</span>
								<?php if ( ! empty( $rec['prompt'] ) ) : ?>
									<em><?php echo esc_html( wp_trim_words( $rec['prompt'], 18 ) ); ?></em>
								<?php endif; ?>
							</figcaption>
							<?php if ( $empty_slots ) : ?>
								<div class="hsf-restore-row">
									<select class="hsf-restore-slot">
										<?php foreach ( $empty_slots as $es ) : ?>
											<option value="<?php echo esc_attr( $es ); ?>"
												<?php selected( (int) $rec['slot'], $es ); ?>>
												<?php /* translators: %d: carousel slot number */ echo esc_html( sprintf( __( 'Slot %d', 'historification' ), $es + 1 ) ); ?>
											</option>
										<?php endforeach; ?>
									</select>
									<button type="button" class="button button-small hsf-restore-btn" data-index="<?php echo esc_attr( $arch_idx ); ?>">
										<?php esc_html_e( 'Restore', 'historification' ); ?>
									</button>
								</div>
							<?php else : ?>
								<p class="description hsf-restore-none"><?php esc_html_e( 'No empty slots — archive an image first to restore this one.', 'historification' ); ?></p>
							<?php endif; ?>
						</figure>
					<?php endforeach; ?>
				</div>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'No archived images.', 'historification' ); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<!-- ── 3. Narrated video ──────────────────────────────────────────── -->
	<div class="hsf-card">
		<div class="hsf-card-head">
			<h4>
				<span class="hsf-state <?php echo $video_url ? 'is-ok' : 'is-bad'; ?>"
					title="<?php echo $video_url ? esc_attr__( 'Video ready', 'historification' ) : esc_attr__( 'No video yet', 'historification' ); ?>">
					<?php echo $video_url ? '&#10003;' : '&#10005;'; ?>
				</span>
				🎬 <?php esc_html_e( 'Narrated video', 'historification' ); ?>
			</h4>
			<span class="hsf-chip <?php echo $video_url ? 'is-ready' : ''; ?>">
				<?php echo $video_url ? esc_html__( 'Ready', 'historification' ) : esc_html__( 'None yet', 'historification' ); ?>
			</span>
			<span class="hsf-status" id="hsf-video-status"></span>
			<?php
			$video_cfg   = get_option( HISTORIFICATION_OPT_VIDEO_CFG, array() );
			$video_cfg   = is_array( $video_cfg ) ? $video_cfg : array();
			$video_voice = ! empty( $video_cfg['voice'] ) ? $video_cfg['voice'] : 'onyx';
			$video_archived = get_post_meta( $post->ID, Historification_CPT::META_VIDEO_ARCHIVED, true );
			$video_archived = is_array( $video_archived ) ? $video_archived : array();

			$video_extras = array(
				array( 'action' => 'vsettings', 'label' => __( 'Video settings', 'historification' ) ),
			);
			if ( $segments ) {
				$video_extras[] = array(
					'action' => 'script',
					/* translators: %d: number of narration segments */
					'label'  => sprintf( __( 'Narration script (%d segments)', 'historification' ), count( $segments ) ),
				);
			}
			historification_render_kebab(
				'video',
				__( 'Regenerate video', 'historification' ),
				(bool) $video_url,
				count( $video_archived ),
				$video_extras,
				/* translators: %d: number of archived videos */
				__( 'Archived videos (%d)', 'historification' )
			);
			?>
		</div>
		<div class="hsf-card-body" data-vcfg="<?php echo esc_attr( wp_json_encode( $video_cfg ) ); ?>">
			<p class="description"><?php esc_html_e( 'Assembles a vertical narrated video from the carousel. Takes a few minutes.', 'historification' ); ?></p>
			<p class="hsf-vsettings-row">
				<button type="button" class="button-link hsf-video-settings-link">
					<span class="dashicons dashicons-admin-generic"></span>
					<?php
					/* translators: %s: voice name */
					echo esc_html( sprintf( __( 'Video settings (voice: %s)', 'historification' ), ucfirst( $video_voice ) ) );
					?>
				</button>
			</p>
			<p id="hsf-video-btn-row" <?php echo $video_url ? 'hidden' : ''; ?>>
				<button type="button" class="button" id="hsf-generate-video" <?php disabled( ! $configured || empty( $images ) ); ?>>
					<?php esc_html_e( 'Generate video', 'historification' ); ?>
				</button>
			</p>
			<div id="hsf-video-preview">
				<?php if ( $video_url ) : ?>
					<video src="<?php echo esc_url( $video_url ); ?>" controls preload="metadata" style="max-width:280px;"></video>
				<?php endif; ?>
			</div>

			<?php if ( ! empty( $fb_stats ) && (int) $fb_stats->fb_posts > 0 ) : ?>
				<div class="hsf-fb-perf">
					<span class="hsf-fb-perf-head">
						<span class="dashicons dashicons-chart-bar"></span>
						<?php
						/* translators: %d: number of social posts */
						printf( esc_html__( 'Social performance (%d posts)', 'historification' ), (int) $fb_stats->fb_posts );
						?>
					</span>
					<span class="hsf-fb-perf-stats">
						<span><strong><?php echo esc_html( Historification_Insights::fmt( $fb_stats->views ) ); ?></strong> <?php esc_html_e( 'views', 'historification' ); ?></span>
						<span><strong><?php echo esc_html( Historification_Insights::fmt( $fb_stats->impressions ) ); ?></strong> <?php esc_html_e( 'impressions', 'historification' ); ?></span>
						<span><strong><?php echo esc_html( Historification_Insights::fmt( $fb_stats->reactions ) ); ?></strong> <?php esc_html_e( 'reactions', 'historification' ); ?></span>
						<span><strong><?php echo esc_html( Historification_Insights::fmt( $fb_stats->shares ) ); ?></strong> <?php esc_html_e( 'shares', 'historification' ); ?></span>
					</span>
					<a class="hsf-fb-perf-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Historification_Insights::PAGE_SLUG ) ); ?>"><?php esc_html_e( 'All insights →', 'historification' ); ?></a>
				</div>
			<?php endif; ?>

			<div class="hsf-pub-section">
				<?php include HISTORIFICATION_DIR . 'admin/views/metabox-publish.php'; ?>
			</div>
		</div>
		<?php if ( $segments ) : ?>
			<div id="hsf-scriptdata-video" hidden>
				<div class="hsf-script-note">
					<p>
						<?php
						printf(
							/* translators: %s: settings URL */
							wp_kses( __( 'This script is written automatically when you generate the video, from the carousel slides. To change how it\'s written — its length, tone and rules — edit the prompt under <a href="%s">Settings → Narrated video script</a>.', 'historification' ), array( 'a' => array( 'href' => array() ) ) ),
							esc_url( admin_url( 'admin.php?page=' . Historification_Settings::PAGE_SLUG . '#hsf_narration_prompt' ) )
						);
						?>
					</p>
					<p>
						<?php esc_html_e( 'To get a new script, regenerate the video (⋮ menu on this card → “Regenerate video”). Each regeneration writes a fresh script and a new video, and archives the previous one.', 'historification' ); ?>
					</p>
				</div>
				<ol class="hsf-script-list">
					<?php foreach ( $segments as $seg ) : ?>
						<li><?php echo esc_html( $seg ); ?></li>
					<?php endforeach; ?>
				</ol>
			</div>
		<?php endif; ?>
		<?php historification_render_log_data( 'video', $logs['video'] ); ?>
		<div id="hsf-archivedata-video" hidden>
			<?php if ( $video_archived ) : ?>
				<div class="hsf-video-archive">
					<?php foreach ( array_reverse( $video_archived, true ) as $varch_idx => $vrec ) : ?>
						<div class="hsf-video-archive-item">
							<video src="<?php echo esc_url( $vrec['url'] ); ?>" controls preload="metadata"></video>
							<div class="hsf-video-archive-meta">
								<span class="hsf-log-time"><?php echo esc_html( $vrec['archived_at'] ); ?> UTC</span>
								<button type="button" class="button button-small hsf-restore-video-btn" data-index="<?php echo esc_attr( $varch_idx ); ?>">
									<?php esc_html_e( 'Restore this video', 'historification' ); ?>
								</button>
							</div>
						</div>
					<?php endforeach; ?>
				</div>
			<?php else : ?>
				<p class="description"><?php esc_html_e( 'No archived videos.', 'historification' ); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<!-- Shared modal (activity logs) -->
	<div class="hsf-modal-overlay" id="hsf-modal" hidden>
		<div class="hsf-modal" role="dialog" aria-modal="true" aria-labelledby="hsf-modal-title">
			<div class="hsf-modal-head">
				<h3 id="hsf-modal-title"></h3>
				<button type="button" class="hsf-modal-close" id="hsf-modal-close" aria-label="<?php esc_attr_e( 'Close', 'historification' ); ?>">&times;</button>
			</div>
			<div class="hsf-modal-body" id="hsf-modal-body"></div>
		</div>
	</div>
</div>
