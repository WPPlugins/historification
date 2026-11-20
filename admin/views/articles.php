<?php
/**
 * Articles management view — Historification-generated posts.
 *
 * @package Historification
 * @var WP_Query             $query
 * @var array<string,array>  $filters
 * @var string               $current
 * @var int                  $paged
 * @var array<string,int>    $counts
 * @var array<string,string> $networks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View template: these variables are local to the including render method, not global.


$base_url = admin_url( 'admin.php?page=' . Historification_Articles::PAGE_SLUG );
?>
<div class="wrap historification-articles">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Historification Articles', 'historification' ); ?></h1>
	<?php
	$hsf_gen_count   = Historification_Ideas::generatable_count();
	$hsf_ideas_full  = ( 0 === $hsf_gen_count ); // month's article budget is used up
	$hsf_ideas_label = $hsf_ideas_full ? (int) Historification_Ideas::count() : $hsf_gen_count;
	?>
	<button type="button" id="hsf-generate-ideas" class="page-title-action button-primary" data-count="<?php echo esc_attr( $hsf_gen_count ); ?>" <?php disabled( $hsf_ideas_full ); ?>>
		<?php
		/* translators: %d: number of ideas */
		printf( esc_html__( 'Generate %d article ideas', 'historification' ), (int) $hsf_ideas_label );
		?>
	</button>
	<span id="hsf-ideas-status" class="hsf-ideas-status" aria-live="polite"></span>
	<hr class="wp-header-end" />

	<?php
	// Plan allowance relevant to this page: articles + the credits that carousels
	// and videos spend, plus the monthly publish count.
	echo wp_kses(
		Historification_Usage::strip( array( 'articles', 'credits', 'publishes' ) ),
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

	<?php if ( $hsf_ideas_full ) : ?>
		<p class="description hsf-ideas-full-note" style="max-width:760px;margin:4px 0 0;color:#996800;">
			<span class="dashicons dashicons-info-outline" style="vertical-align:text-bottom;"></span>
			<?php echo esc_html( Historification_Ideas::budget_full_message() ); ?>
		</p>
	<?php endif; ?>

	<p class="description" style="max-width:760px;margin:4px 0 14px;">
		<?php
		/* translators: %d: number of ideas */
		printf( esc_html__( 'Posts created by Historification — generate or finish their carousel and narrated video, then publish. Use “Generate article ideas” to brainstorm %d headlines (a week of publishing) as ready-to-write drafts. Posts written or imported by other means aren\'t listed here.', 'historification' ), (int) Historification_Ideas::count() );
		?>
	</p>

	<?php include HISTORIFICATION_DIR . 'admin/views/partial-automation.php'; ?>

	<?php
	// The build queue, shown on EVERY tab and whether or not a browser tab is
	// open. Before this, a batch that stopped was invisible: the posts sat as
	// drafts with nothing to say why. Now the queue states its own size, when it
	// last moved, and offers a way to start it again.
	$hsf_queue   = historification()->pipeline->progress();
	$hsf_pending = (int) $hsf_queue['remaining'];
	$hsf_idle    = Historification_Pipeline::stalled_for();
	// Nothing has moved for 20 minutes: treat the run as stalled rather than busy.
	$hsf_stalled = ( $hsf_pending > 0 && $hsf_idle > 20 * MINUTE_IN_SECONDS );
	?>
	<?php if ( $hsf_pending > 0 ) : ?>
		<div class="hsf-articles-note<?php echo $hsf_stalled ? ' hsf-queue-stalled' : ''; ?>">
			<span class="dashicons <?php echo $hsf_stalled ? 'dashicons-warning' : 'dashicons-update'; ?>"></span>
			<span>
				<?php
				printf(
					/* translators: 1: number of articles waiting, 2: number being built now */
					esc_html( _n(
						'Build queue: %1$d article waiting (%2$d being built now).',
						'Build queue: %1$d articles waiting (%2$d being built now).',
						$hsf_pending,
						'historification'
					) ),
					(int) $hsf_pending,
					(int) $hsf_queue['working']
				);
				if ( $hsf_stalled ) {
					echo '<br><strong>';
					printf(
						/* translators: %s: human time difference, e.g. "2 days" */
						esc_html__( 'No progress for %s — the run seems to have stopped. It restarts itself automatically, or you can start it now.', 'historification' ),
						esc_html( human_time_diff( time() - $hsf_idle, time() ) )
					);
					echo '</strong> ';
					printf(
						'<a class="button button-small" href="%s">%s</a>',
						esc_url( wp_nonce_url(
							admin_url( 'admin-post.php?action=historification_pipeline_resume' ),
							'historification_pipeline_resume'
						) ),
						esc_html__( 'Resume now', 'historification' )
					);
				}
				?>
			</span>
		</div>
	<?php endif; ?>
	<?php if ( ! empty( $_GET['hsf_resumed'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
		<div class="notice notice-success is-dismissible"><p>
			<?php esc_html_e( 'Build restarted. It carries on in the background — reload in a minute to see progress.', 'historification' ); ?>
		</p></div>
	<?php endif; ?>

	<div class="hsf-articles-note">
		<span class="dashicons dashicons-calendar-alt"></span>
		<span>
			<?php
			$slots_label = implode( ', ', Historification_Schedule::slots() );
			printf(
				/* translators: 1: number per day, 2: slot times, 3: settings URL */
				wp_kses( __( 'Publishing schedule: <strong>%1$s</strong> at <strong>%2$s</strong>. Articles with a full carousel and video are auto-assigned the next free slot. <a href="%3$s">Change schedule</a>.', 'historification' ), array( 'strong' => array(), 'a' => array( 'href' => array() ) ) ),
				esc_html( Historification_Schedule::frequency_label( Historification_Schedule::frequency() ) ),
				esc_html( $slots_label ),
				esc_url( admin_url( 'admin.php?page=' . Historification_Settings::PAGE_SLUG ) )
			);
			$hsf_change_note = Historification_Schedule::pending_change_note();
			if ( $hsf_change_note ) {
				echo '<br><strong>' . esc_html( $hsf_change_note ) . '</strong>';
			}
			?>
		</span>
	</div>

	<div class="hsf-panel hsf-articles-panel">
		<div class="hsf-tabs">
			<?php
			foreach ( $filters as $key => $f ) :
				$count = isset( $counts[ $key ] ) ? (int) $counts[ $key ] : 0;
				$url   = 'all' === $key ? $base_url : add_query_arg( 'status', $key, $base_url );
				?>
				<a href="<?php echo esc_url( $url ); ?>" class="hsf-tab <?php echo $current === $key ? 'is-active' : ''; ?>">
					<?php echo esc_html( $f['label'] ); ?>
					<span class="hsf-tab-count"><?php echo esc_html( $count ); ?></span>
				</a>
			<?php endforeach; ?>
		</div>

		<?php
		// Only on the Drafts tab: the batch builds unfinished drafts. "All" mixes in
		// published/complete posts it can't act on, and "Scheduled to publishing"
		// articles are already fully built. (Tab key is 'draft' — see
		// Historification_Articles::status_filters().)
		?>
		<?php if ( 'draft' === $current ) : ?>
			<?php
			// A batch survives a page reload (its state lives in post meta), so if one
			// is still running, resume showing progress instead of looking idle.
			$hsf_batch  = historification()->pipeline->progress();
			$hsf_active = ( (int) $hsf_batch['remaining'] > 0 );
			?>
			<div class="hsf-genall-bar" data-active="<?php echo $hsf_active ? '1' : '0'; ?>">
				<button type="button" id="hsf-generate-all" class="button button-primary" <?php disabled( $hsf_active ); ?> title="<?php esc_attr_e( 'Creates everything (article + carousel + video) for every draft shown on this page.', 'historification' ); ?>">
					<?php esc_html_e( '⚡ Generate everything on this page', 'historification' ); ?>
				</button>
				<button type="button" id="hsf-genall-stop" class="button"<?php echo $hsf_active ? '' : ' style="display:none"'; ?>>
					<?php esc_html_e( 'Stop', 'historification' ); ?>
				</button>
				<span id="hsf-genall-status" class="hsf-ideas-status" aria-live="polite"></span>
			</div>
			<?php if ( $hsf_active ) : ?>
				<p class="description hsf-genall-note">
					<?php esc_html_e( 'A batch is running. It keeps going on the server even if you close this tab — but it advances fastest while this page is open.', 'historification' ); ?>
				</p>
			<?php endif; ?>
			<div id="hsf-genall-errors" class="hsf-genall-errors" style="display:none"></div>
		<?php endif; ?>

		<div class="hsf-bulkbar">
			<button type="button" class="button" id="hsf-bulk-archive" style="display:none" disabled>
				<?php esc_html_e( 'Archive selected', 'historification' ); ?>
				<span class="hsf-bulk-count"></span>
			</button>
		</div>

		<table class="widefat striped historification-articles-table">
		<thead>
			<tr>
				<td class="check-column"><input type="checkbox" id="hsf-check-all" title="<?php esc_attr_e( 'Select all', 'historification' ); ?>" /></td>
				<th><?php esc_html_e( 'Title', 'historification' ); ?></th>
				<th><?php esc_html_e( 'Status', 'historification' ); ?></th>
				<th><?php esc_html_e( 'Carousel', 'historification' ); ?></th>
				<th><?php esc_html_e( 'Video', 'historification' ); ?></th>
				<th><?php esc_html_e( 'Published to', 'historification' ); ?></th>
				<th><?php esc_html_e( 'Social views', 'historification' ); ?></th>
				<th><?php esc_html_e( 'Scheduled for', 'historification' ); ?></th>
				<th></th>
			</tr>
		</thead>
		<tbody>
		<?php if ( $query->have_posts() ) : ?>
			<?php foreach ( $query->posts as $p ) : ?>
				<?php
				$media        = Historification_Articles::row_media( $p->ID );
				$status_obj   = get_post_status_object( $p->post_status );
				$status_name  = $status_obj ? $status_obj->label : $p->post_status;
				$edit_link    = get_edit_post_link( $p->ID );
				$view_link    = get_permalink( $p->ID );
				$is_published = 'publish' === $p->post_status;
				$is_ready     = Historification_CPT::is_ready( $p->ID );
				// In-flight generation jobs (so the list mirrors the editor's progress).
				$active_jobs  = get_post_meta( $p->ID, Historification_CPT::META_ACTIVE_JOBS, true );
				$active_jobs  = is_array( $active_jobs ) ? $active_jobs : array();
				$carousel_job = isset( $active_jobs['carousel']['job_id'] ) ? (string) $active_jobs['carousel']['job_id'] : '';
				$video_job    = isset( $active_jobs['narrated_video']['job_id'] ) ? (string) $active_jobs['narrated_video']['job_id'] : '';
				// Anything that went wrong while building this article. Shown on the
				// row itself: a failure used to be invisible here, so a stopped
				// article looked exactly like one that had simply not started.
				$row_error    = Historification_Pipeline::error_for( $p->ID );
				?>
				<tr>
					<td class="check-column">
						<?php if ( ! $is_published ) : // published articles can't be archived from here. ?>
							<input type="checkbox" class="hsf-row-check" value="<?php echo esc_attr( $p->ID ); ?>" />
						<?php endif; ?>
					</td>
					<td>
						<strong><a href="<?php echo esc_url( $edit_link ); ?>"><?php echo esc_html( $p->post_title ? $p->post_title : __( '(no title)', 'historification' ) ); ?></a></strong>
					</td>
					<td>
						<span class="hsf-status hsf-status-<?php echo esc_attr( $p->post_status ); ?>"><?php echo esc_html( $status_name ); ?></span>
						<?php if ( $row_error ) : ?>
							<div class="hsf-row-error">
								<span class="dashicons dashicons-warning" aria-hidden="true"></span>
								<span class="hsf-row-error-msg"><?php echo esc_html( $row_error ); ?></span>
								<a class="hsf-row-retry" href="<?php echo esc_url( Historification_Pipeline::retry_url( $p->ID ) ); ?>"><?php esc_html_e( 'Try again', 'historification' ); ?></a>
							</div>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $carousel_job && ! $media['full'] ) : ?>
							<span class="hsf-cell hsf-cell-working hsf-job"
								data-post="<?php echo esc_attr( $p->ID ); ?>"
								data-job="<?php echo esc_attr( $carousel_job ); ?>"
								data-kind="carousel"><?php esc_html_e( 'Working…', 'historification' ); ?></span>
						<?php elseif ( $media['full'] ) : ?>
							<span class="hsf-cell hsf-cell-ok"><?php echo esc_html( $media['carousel'] ); ?></span>
						<?php elseif ( (int) $media['carousel_count'] > 0 ) : ?>
							<span class="hsf-cell hsf-cell-partial"><?php echo esc_html( $media['carousel'] ); ?></span>
						<?php else : ?>
							<span class="hsf-cell <?php echo $is_published ? 'hsf-cell-none' : 'hsf-cell-missing'; ?>">&mdash;</span>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $media['has_video'] ) : ?>
							<span class="hsf-cell hsf-cell-ok">&#10003;</span>
						<?php elseif ( $video_job ) : ?>
							<span class="hsf-cell hsf-cell-working hsf-job"
								data-post="<?php echo esc_attr( $p->ID ); ?>"
								data-job="<?php echo esc_attr( $video_job ); ?>"
								data-kind="narrated_video"><?php esc_html_e( 'Working…', 'historification' ); ?></span>
						<?php else : ?>
							<span class="hsf-cell <?php echo $is_published ? 'hsf-cell-none' : 'hsf-cell-missing'; ?>">&mdash;</span>
						<?php endif; ?>
					</td>
					<td><?php echo $media['networks'] ? esc_html( implode( ', ', $media['networks'] ) ) : '&mdash;'; ?></td>
					<td class="hsf-fb-views">
						<?php
						$fb = isset( $fb_map[ $p->ID ] ) ? $fb_map[ $p->ID ] : null;
						if ( $fb && (int) $fb->views > 0 ) {
							/* translators: %d: social post count */
							$tip = sprintf( _n( '%d social post', '%d social posts', (int) $fb->fb_posts, 'historification' ), (int) $fb->fb_posts );
							printf( '<span title="%s">%s</span>', esc_attr( $tip ), esc_html( Historification_Insights::fmt( $fb->views ) ) );
						} else {
							echo '<span class="hsf-cell hsf-cell-none">&mdash;</span>';
						}
						?>
					</td>
					<td class="hsf-sched-cell" data-post="<?php echo esc_attr( $p->ID ); ?>">
						<?php if ( $is_published ) : ?>
							<?php echo esc_html( get_the_date( 'M j, Y', $p ) . ' ' . get_the_date( 'H:i', $p ) ); ?>
						<?php elseif ( ! $is_ready ) : ?>
							<?php
							// Show only the immediate next step. Carousel must be
							// complete before the video can be generated. If that
							// step is already running, say so instead of prompting.
							$carousel_count = (int) $media['carousel_count'];
							$has_body       = '' !== trim( (string) $p->post_content );
							if ( $carousel_job && ! $media['full'] ) {
								$job_msg = __( 'Generating carousel…', 'historification' );
							} elseif ( $video_job ) {
								$job_msg = __( 'Generating video…', 'historification' );
							} else {
								$job_msg = '';
							}
							if ( ! $has_body ) {
								// An idea draft: write the article body first.
								$msg = __( 'Write article', 'historification' );
							} elseif ( ! $media['full'] ) {
								if ( 0 === $carousel_count ) {
									$msg = __( 'Generate carousel', 'historification' );
								} else {
									/* translators: %s: current image count e.g. "9/10" */
									$msg = sprintf( __( 'Finish carousel (%s)', 'historification' ), $media['carousel'] );
								}
							} else {
								$msg = __( 'Generate video', 'historification' );
							}
							?>
							<?php if ( $job_msg ) : ?>
								<span class="hsf-needs-media hsf-generating"><?php echo esc_html( $job_msg ); ?></span>
							<?php else : ?>
								<span class="hsf-needs-media">
									<a href="<?php echo esc_url( $edit_link ); ?>"><?php echo esc_html( $msg ); ?></a>
								</span>
							<?php endif; ?>
						<?php else : ?>
							<?php
							$sched_ts = (int) get_post_meta( $p->ID, Historification_CPT::META_SCHEDULED_AT, true );
							?>
							<input type="datetime-local" class="hsf-sched-input"
								value="<?php echo esc_attr( $sched_ts ? wp_date( 'Y-m-d\TH:i', $sched_ts ) : '' ); ?>" />
							<span class="hsf-sched-actions">
								<a href="#" class="hsf-sched-save"><?php esc_html_e( 'Save', 'historification' ); ?></a>
								<?php if ( $sched_ts ) : ?>
									&middot; <a href="#" class="hsf-sched-clear"><?php esc_html_e( 'Clear', 'historification' ); ?></a>
								<?php else : ?>
									&middot; <a href="#" class="hsf-sched-next"><?php esc_html_e( 'Next free slot', 'historification' ); ?></a>
								<?php endif; ?>
							</span>
							<span class="hsf-sched-msg" aria-live="polite"></span>
						<?php endif; ?>
					</td>
					<td>
						<a class="button button-small" href="<?php echo esc_url( $edit_link ); ?>"><?php esc_html_e( 'Edit', 'historification' ); ?></a>
						<?php if ( $is_published && $view_link ) : ?>
							<a class="button button-small" target="_blank" rel="noopener" href="<?php echo esc_url( $view_link ); ?>"><?php esc_html_e( 'View', 'historification' ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		<?php else : ?>
			<tr><td colspan="9">
				<?php
				printf(
					/* translators: %s: new article URL */
					wp_kses( __( 'No Historification articles here yet. <a href="%s">Create your first one</a>.', 'historification' ), array( 'a' => array( 'href' => array() ) ) ),
					esc_url( admin_url( 'post-new.php' ) )
				);
				?>
			</td></tr>
		<?php endif; ?>
		</tbody>
	</table>

		<?php
		if ( $query->max_num_pages > 1 ) :
			$page_base = add_query_arg( 'status', $current, $base_url );
			?>
			<div class="tablenav bottom">
				<div class="tablenav-pages">
					<?php
					echo wp_kses_post( paginate_links( array(
						'base'      => add_query_arg( 'paged', '%#%', $page_base ),
						'format'    => '',
						'current'   => $paged,
						'total'     => $query->max_num_pages,
						'prev_text' => '&lsaquo;',
						'next_text' => '&rsaquo;',
					) ) );
					?>
				</div>
			</div>
		<?php endif; ?>
	</div>

	<?php ob_start(); ?>
	( function () {
		var all = document.getElementById( 'hsf-check-all' );
		var btn = document.getElementById( 'hsf-bulk-archive' );
		var msg = document.querySelector( '.hsf-bulk-msg' );
		var countEl = document.querySelector( '.hsf-bulk-count' );
		function rows() { return Array.prototype.slice.call( document.querySelectorAll( '.hsf-row-check' ) ); }
		function selected() { return rows().filter( function ( c ) { return c.checked; } ); }
		function refresh() {
			var n = selected().length;
			// Show the Archive button only when at least one row is selected.
			if ( btn ) { btn.style.display = n ? '' : 'none'; btn.disabled = ( n === 0 ); }
			if ( countEl ) { countEl.textContent = n ? '(' + n + ')' : ''; }
		}
		document.addEventListener( 'change', function ( e ) {
			if ( e.target === all ) {
				rows().forEach( function ( c ) { c.checked = all.checked; } );
			}
			if ( e.target.classList && e.target.classList.contains( 'hsf-row-check' ) ) {
				if ( all && ! e.target.checked ) { all.checked = false; }
			}
			refresh();
		} );
		refresh(); // hide the button on load (nothing selected yet)
		if ( btn ) {
			btn.addEventListener( 'click', function () {
				// Read the localized data (ajaxUrl + nonce) at click time — it's
				// printed in the footer, so it isn't available when this script parses.
				var D = window.HistorificationData || {};
				var ids = selected().map( function ( c ) { return c.value; } );
				if ( ! ids.length ) { return; }
				if ( ! window.confirm( ids.length + ' item(s) → Trash (restorable). Continue?' ) ) { return; }
				if ( ! D.ajaxUrl || ! D.nonce ) {
					if ( msg ) { msg.textContent = 'Config error: admin data not loaded — reload the page.'; }
					return;
				}
				btn.disabled = true;
				if ( msg ) { msg.textContent = '…'; }
				var body = new URLSearchParams();
				body.append( 'action', 'historification_bulk_archive' );
				body.append( 'nonce', D.nonce );
				ids.forEach( function ( id ) { body.append( 'ids[]', id ); } );
				fetch( D.ajaxUrl, { method: 'POST', credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body.toString() } )
					.then( function ( r ) { return r.text().then( function ( t ) { return { ok: r.ok, status: r.status, text: t }; } ); } )
					.then( function ( res ) {
						var data = null;
						try { data = JSON.parse( res.text ); } catch ( e ) { data = null; }
						if ( data && data.success ) { window.location.reload(); return; }
						btn.disabled = false;
						if ( msg ) {
							msg.textContent = ( data && data.data && data.data.message )
								? data.data.message
								: ( 'Erro ' + res.status + ( res.text ? ': ' + res.text.slice( 0, 100 ) : '' ) );
						}
					} )
					.catch( function ( err ) { btn.disabled = false; if ( msg ) { msg.textContent = 'Erro de rede: ' + err; } } );
			} );
		}
	} )();
	<?php wp_add_inline_script( 'historification-admin', ob_get_clean() ); ?>

	<!-- Focus popup for "Generate ideas" — an optional one-off tilt per batch. -->
	<div class="hsf-modal-overlay" id="hsf-ideas-modal" hidden>
		<div class="hsf-modal" role="dialog" aria-modal="true" aria-labelledby="hsf-ideas-modal-title">
			<div class="hsf-modal-head">
				<h3 id="hsf-ideas-modal-title">
					<?php
					/* translators: %d: number of ideas */
					printf( esc_html__( 'Generate %d article ideas', 'historification' ), (int) Historification_Ideas::count() );
					?>
				</h3>
				<button type="button" class="hsf-modal-close" id="hsf-ideas-modal-close" aria-label="<?php esc_attr_e( 'Close', 'historification' ); ?>">&times;</button>
			</div>
			<div class="hsf-modal-body">
				<p class="description" style="margin-top:0;">
					<?php esc_html_e( 'Optional: steer this batch. Add a theme, angle, period or region to focus on this time. Leave it blank to use your usual idea style.', 'historification' ); ?>
				</p>
				<textarea id="hsf-ideas-focus" rows="3" class="large-text" placeholder="<?php esc_attr_e( 'e.g. focus on 20th-century labour movements in Latin America', 'historification' ); ?>"></textarea>
				<p class="hsf-ideas-modal-actions">
					<button type="button" class="button button-primary" id="hsf-ideas-generate-confirm">
						<?php esc_html_e( 'Generate ideas', 'historification' ); ?>
					</button>
					<button type="button" class="button" id="hsf-ideas-modal-cancel"><?php esc_html_e( 'Cancel', 'historification' ); ?></button>
				</p>
			</div>
		</div>
	</div>
</div>
