<?php
/**
 * Publish meta box: one styled feature row per network (narrated video).
 * Mirrors the Instagram-carousel row — brand logo (grey→colour by status),
 * Publish (with caption modal) / View post + re-check, and an info modal.
 *
 * @package Historification
 * @var WP_Post              $post
 * @var array|WP_Error|null  $status
 * @var string               $video_url
 * @var array                $networks
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View template: these variables are local to the including render method, not global.


$has_video = ! empty( $video_url );
$descs = array(
	'youtube'   => __( 'Publish the narrated video as a YouTube video.', 'historification' ),
	'instagram' => __( 'Publish the narrated video as an Instagram Reel.', 'historification' ),
	'facebook'  => __( 'Publish the narrated video to your Facebook Page.', 'historification' ),
);

// Shared caption (set in metabox-generate.php). Fallback for safety.
$pub_caption = isset( $shared_caption ) ? $shared_caption : $post->post_title;
?>
<div class="historification-publish" data-post="<?php echo esc_attr( $post->ID ); ?>">

	<?php foreach ( $networks as $slug => $label ) : ?>
		<?php
		$connected = is_array( $status ) && ! empty( $status[ $slug ] );
		$record    = get_post_meta( $post->ID, Historification_CPT::META_PUBLISH_PREFIX . $slug, true );
		$post_url  = ( is_array( $record ) && ! empty( $record['post_url'] ) ) ? $record['post_url'] : '';
		$published = (bool) $post_url;
		$can       = $has_video && $connected;
		$tip       = ! $has_video
			? __( 'Generate the narrated video first.', 'historification' )
			: ( ! $connected ? sprintf( /* translators: %s: network */ __( 'Connect %s in Settings first.', 'historification' ), $label ) : '' );
		?>
		<div class="hsf-feature-row hsf-net-row<?php echo ( $can || $published ) ? '' : ' is-disabled'; ?>"
			data-platform="<?php echo esc_attr( $slug ); ?>">
			<?php echo historification_network_logo( $slug, $published ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<span class="hsf-slideshow-text">
				<strong><?php echo esc_html( $label ); ?></strong>
				<span class="description"><?php echo esc_html( isset( $descs[ $slug ] ) ? $descs[ $slug ] : '' ); ?></span>
			</span>
			<span class="hsf-ig-action">
				<span class="hsf-status hsf-pub-status"></span>
				<?php if ( $published ) : ?>
					<a class="button" href="<?php echo esc_url( $post_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View post', 'historification' ); ?></a>
					<button type="button" class="button hsf-pub-verify" title="<?php esc_attr_e( 'Check if it\'s still live', 'historification' ); ?>"><span class="dashicons dashicons-update"></span></button>
				<?php else : ?>
					<span class="hsf-tip"<?php if ( ! $can && $tip ) : ?> data-tip="<?php echo esc_attr( $tip ); ?>"<?php endif; ?>>
						<button type="button" class="button button-primary hsf-publish-btn" data-platform="<?php echo esc_attr( $slug ); ?>" <?php disabled( ! $can ); ?>><?php esc_html_e( 'Publish', 'historification' ); ?></button>
					</span>
				<?php endif; ?>
				<button type="button" class="hsf-info-btn" data-info="pub_<?php echo esc_attr( $slug ); ?>"
					data-title="<?php echo esc_attr( sprintf( /* translators: %s: network */ __( 'Publish to %s — how it works', 'historification' ), $label ) ); ?>"
					title="<?php esc_attr_e( 'About this feature', 'historification' ); ?>">i</button>
			</span>
		</div>
	<?php endforeach; ?>

	<textarea class="hsf-pub-default-caption" hidden><?php echo esc_textarea( $pub_caption ); ?></textarea>

	<?php
	// Security token kept (hidden): the Ken Burns toggle save relies on it.
	wp_nonce_field( 'historification_save_meta', 'historification_meta_nonce' );
	?>

	<?php
	// Per-network info modals.
	$pub_info = array(
		'youtube' => array(
			'what'   => __( 'Uploads the narrated video to your connected YouTube channel as a public video.', 'historification' ),
			'format' => __( 'YouTube takes the vertical narrated video as a standard upload (it appears as a Short when it\'s vertical and under the length limit).', 'historification' ),
		),
		'instagram' => array(
			'what'   => __( 'Publishes the narrated video to your Instagram account as a Reel.', 'historification' ),
			'format' => __( 'This is separate from the image carousel above — the carousel posts the 10 images as an album, while this posts the video as a Reel. You can do either or both.', 'historification' ),
		),
		'facebook' => array(
			'what'   => __( 'Publishes the narrated video to your connected Facebook Page.', 'historification' ),
			'format' => __( 'Facebook receives the video as a Page video post.', 'historification' ),
		),
	);
	foreach ( $networks as $slug => $label ) :
		$info = $pub_info[ $slug ];
		?>
		<div id="hsf-infodata-pub_<?php echo esc_attr( $slug ); ?>" hidden>
			<div class="hsf-info">
				<h4><?php esc_html_e( 'What it does', 'historification' ); ?></h4>
				<p><?php echo esc_html( $info['what'] ); ?></p>

				<h4><?php esc_html_e( 'What you need first', 'historification' ); ?></h4>
				<p><?php
					printf(
						/* translators: %s: network */
						esc_html__( 'A finished narrated video, and %s connected (Historification → Settings). Until both are ready the button is greyed out and hovering it explains why. The logo turns from grey to full colour once the video is live.', 'historification' ),
						esc_html( $label )
					);
				?></p>

				<h4><?php esc_html_e( 'Format', 'historification' ); ?></h4>
				<p><?php echo esc_html( $info['format'] ); ?></p>

				<h4><?php esc_html_e( 'The caption', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'When you click Publish you can edit the caption first, or write one with AI ("Generate caption", 1 credit). It is tuned to the network\'s length.', 'historification' ); ?></p>

				<h4><?php esc_html_e( 'How to delete a published post', 'historification' ); ?></h4>
				<p><?php
					printf(
						/* translators: %s: network */
						esc_html__( 'The plugin can publish but never deletes from your account. Remove the post directly on %s, then click the refresh icon (↻) here — the plugin re-checks, sees it is gone, and resets this row so you can publish again. A temporary connection error will not wrongly mark it deleted.', 'historification' ),
						esc_html( $label )
					);
				?></p>

				<h4><?php esc_html_e( 'Cost', 'historification' ); ?></h4>
				<p><?php esc_html_e( 'Each publish counts as one "publish" on your monthly plan. An AI caption costs 1 credit; your own caption text is free.', 'historification' ); ?></p>
			</div>
		</div>
	<?php endforeach; ?>
</div>
