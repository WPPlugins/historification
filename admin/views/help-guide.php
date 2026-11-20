<?php
/**
 * User Guide — browsable help articles for the Help & Feedback page.
 * Included inside the "User guide" tab of admin/views/help.php.
 *
 * Content mirrors the chatbot knowledge base (backend core/support_kb.py); keep
 * the two in sync when features change. Each article's body is one translatable
 * string (kept as safe HTML and printed with wp_kses_post).
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View template: these variables are local to the including render method, not global.


$hsf_help_url  = admin_url( 'admin.php?page=' . Historification_Support::PAGE_SLUG );
$hsf_terms_url = 'https://historification.net/terms.html';
$hsf_privacy_url = 'https://historification.net/privacy.html';

$hsf_kses = array(
	'p'      => array(),
	'ul'     => array(),
	'ol'     => array(),
	'li'     => array(),
	'strong' => array(),
	'em'     => array(),
	'code'   => array(),
	'a'      => array( 'href' => array(), 'target' => array(), 'rel' => array() ),
	'br'     => array(),
);

// Which article to open on arrival, when linked to from elsewhere
// (?page=historification-help&tab=guide&article=<key>).
$hsf_wanted = isset( $_GET['article'] ) ? sanitize_key( wp_unslash( $_GET['article'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

// Ordered categories → articles. Body is safe inline HTML.
$hsf_guide = array(
	__( 'Getting started', 'historification' ) => array(
		array(
			'key'   => 'what-it-does',
			'title' => __( 'What Historification does', 'historification' ),
			'body'  => __( '<p>Historification turns one topic into a complete set of content. From a single idea it writes an <strong>article</strong>, builds a 10-image <strong>carousel</strong> and a narrated vertical <strong>video</strong>, publishes them to your social networks, and reports how they perform.</p><p>You stay in control: you review and edit everything, and nothing goes out until you have connected your accounts and approved it.</p>', 'historification' ),
		),
		array(
			'key'   => 'setup-wizard',
			'title' => __( 'The setup wizard', 'historification' ),
			'body'  => __( '<p>The first time you activate the plugin, a setup wizard reads your site — its title, tagline, About page, recent posts, a few images and your logo — and drafts your <strong>topic profile</strong>: your niche, brand voice, audience and guardrails. It also extracts an image style, lets you pick a narration voice, and generates a first sample article.</p><p>You can re-run it any time from the <strong>Re-run setup wizard</strong> link at the top of Settings.</p>', 'historification' ),
		),
		array(
			'key'   => 'finding-your-way',
			'title' => __( 'Finding your way around', 'historification' ),
			'body'  => __( '<p>Everything is under the <strong>Historification</strong> menu in WordPress admin:</p><ul><li><strong>Dashboard</strong> — an overview of your plan usage and production.</li><li><strong>Articles</strong> — where you generate ideas, build content and schedule.</li><li><strong>Insights</strong> — social performance.</li><li><strong>Settings</strong> — all configuration and your plan.</li><li><strong>Help &amp; Feedback</strong> — this page.</li></ul>', 'historification' ),
		),
	),
	__( 'Creating content', 'historification' ) => array(
		array(
			'key'   => 'ideas',
			'title' => __( 'Generating article ideas', 'historification' ),
			'body'  => __( '<p>On the Articles page, <strong>Generate ideas</strong> brainstorms a batch of headlines (about a week of publishing) as ready-to-write drafts. You can add a one-off theme, angle, period or region to steer just that batch.</p>', 'historification' ),
		),
		array(
			'key'   => 'article',
			'title' => __( 'Writing an article', 'historification' ),
			'body'  => __( '<p>Open a draft and click <strong>Generate article</strong>. It writes the body (roughly 1,200–2,500 words) in your house voice, with a category, tags and an excerpt.</p><p>In the article card’s ⋮ menu, two options become your default once set: <strong>Add real photos</strong> inserts real, freely-licensed Wikimedia Commons photos with captions and attribution; <strong>Add references</strong> adds numbered citations where a real source can be cited.</p><p><strong>Rewriting</strong> an article you already generated does not use up your monthly article allowance — only the first generation does.</p>', 'historification' ),
		),
		array(
			'key'   => 'carousel',
			'title' => __( 'The image carousel', 'historification' ),
			'body'  => __( '<p><strong>Generate carousel</strong> creates 10 images from your saved article in your chosen image style. You can:</p><ul><li>Regenerate a single image — archive a slot, edit its prompt, and rebuild just that one.</li><li>Regenerate the whole set (old images are archived, never deleted).</li><li>Restore an archived image — its prompt and caption come back with it.</li><li>Post all 10 to Instagram as an album (needs all 10 and Instagram connected).</li><li>Show a Ken Burns “Visual Summary” slideshow on the public article.</li></ul>', 'historification' ),
		),
		array(
			'key'   => 'video',
			'title' => __( 'The narrated video', 'historification' ),
			'body'  => __( '<p><strong>Generate video</strong> assembles a vertical narrated video from the carousel images (it takes a few minutes). In <strong>Video settings</strong> you choose the voice (with samples), format, length (short/medium/long), caption style, speed, and whether captions show.</p><p>The narration script is written automatically from the slides; regenerating the video rewrites it. Previous videos are archived and can be restored.</p>', 'historification' ),
		),
	),
	__( 'Publishing', 'historification' ) => array(
		array(
			'key'   => 'networks',
			'title' => __( 'Connecting your networks', 'historification' ),
			'body'  => __( '<p>In <strong>Settings → Networks</strong>, connect Instagram, Facebook and YouTube. It’s a secure login — your keys never touch the browser. Connecting Facebook or Instagram links both through one Meta login. If a connection expires, reconnect from the same place.</p>', 'historification' ),
		),
		array(
			'key'   => 'publishing',
			'title' => __( 'Publishing a video', 'historification' ),
			'body'  => __( '<p>Once a video is ready, publish it from the article editor to any connected network: a YouTube video/Short, an Instagram Reel, or a Facebook Page video. One AI caption is written and shared across networks so they match — generating a caption costs 1 credit; writing your own is free.</p><p>With <strong>Auto-publish to social</strong> on (Settings → Features, default on), the video posts automatically to every connected network when a scheduled article goes live.</p>', 'historification' ),
		),
		array(
			'key'   => 'schedule',
			'title' => __( 'The publishing schedule', 'historification' ),
			'body'  => __( '<p>You choose your publishing schedule in <strong>Settings → Publishing</strong>: pick a cadence (from twice a day down to weekly, or paused) and the time(s) of day, in your site’s timezone. Your plan’s monthly article allowance still applies, so pick a pace that fits it. An article with a full carousel and video is automatically given the next free slot — you can also set an exact time or clear it.</p>', 'historification' ),
		),
		array(
			'key'   => 'auto-build',
			'title' => __( 'Generate everything / auto-build', 'historification' ),
			'body'  => __( '<p><strong>Generate everything on this page</strong> creates the article, carousel and video for every draft shown. Keep the tab open to watch progress; it also continues in the background and works on about 5 items at once, so a full page can take a while. Anything that fails is listed so you can retry it.</p><p><strong>Auto-build content on the 1st</strong> (Settings → Features, on by default) builds any waiting drafts automatically each month, up to your plan’s limit.</p>', 'historification' ),
		),
		array(
			'key'   => 'removing-a-post',
			'title' => __( 'Removing a social post', 'historification' ),
			'body'  => __( '<p>The plugin can publish but does not delete posts from your social accounts. To remove one, delete it on the platform itself, then click the re-check (↻) button on that row and the plugin resets it.</p>', 'historification' ),
		),
	),
	__( 'Measuring performance', 'historification' ) => array(
		array(
			'key'   => 'insights',
			'title' => __( 'The Insights page', 'historification' ),
			'body'  => __( '<p>Insights shows how your posts perform, matched back to the article that produced them. Use <strong>Sync now</strong> on each network to pull the latest numbers (up to 10 syncs a day). The Followers tile combines Instagram followers, Facebook Page followers and YouTube subscribers.</p>', 'historification' ),
		),
		array(
			'key'   => 'analytics-caveats',
			'title' => __( 'Reach and analytics caveats', 'historification' ),
			'body'  => __( '<p>Two platform limits to know about: Facebook no longer provides per-post reach or impressions (only Instagram reports reach), and YouTube shares and watch-time stay at zero until you <strong>reconnect YouTube</strong> to grant analytics permission. Everything else fills in on each sync.</p>', 'historification' ),
		),
		array(
			'key'   => 'matching',
			'title' => __( 'Matching posts to articles', 'historification' ),
			'body'  => __( '<p>Anything the plugin published is matched to its article exactly. For posts it didn’t publish, you can <strong>Re-match all</strong>, <strong>auto-match by caption</strong>, or match a post to an article by hand from its row.</p>', 'historification' ),
		),
	),
	__( 'Plans, credits & billing', 'historification' ) => array(
		array(
			'key'   => 'allowances',
			'title' => __( 'Articles, credits and publishes', 'historification' ),
			'body'  => __( '<p>Your plan includes three monthly allowances:</p><ul><li><strong>Articles</strong> — writing a new article uses one (regenerating an existing one does not).</li><li><strong>Credits</strong> — pay for AI images, carousels, narrated videos, captions and assistant answers. A caption or assistant answer is a small number of credits; a carousel and video are larger. A fully produced article is roughly 155 credits.</li><li><strong>Publishes</strong> — each time a video or carousel goes to a network counts as one.</li></ul><p>Allowances reset on the 1st of each month and don’t roll over.</p>', 'historification' ),
		),
		array(
			'key'   => 'plans',
			'title' => __( 'The plans', 'historification' ),
			'body'  => __( '<p><strong>Free</strong> — 5 articles/month, for trying it out. <strong>Starter</strong> — 1 article/day, £29/month. <strong>Pro</strong> — 2 articles/day, £79/month.</p>', 'historification' ),
		),
		array(
			'key'   => 'changing-plan',
			'title' => __( 'Changing your plan', 'historification' ),
			'body'  => __( '<p>In Settings, the <strong>Plan usage</strong> panel has a <strong>Change plan</strong> dropdown showing each plan’s articles/day and price. Pick one and confirm.</p><ul><li>The change takes effect on the <strong>1st of next month</strong>; your current plan stays active until then.</li><li>Once a change is scheduled the plan is <strong>locked</strong> — to adjust or cancel it, open a support ticket and we’ll help.</li><li>Upgrading from Free needs a subscription, so it sends you to the pricing page.</li></ul>', 'historification' ),
		),
		array(
			'key'   => 'billing',
			'title' => __( 'Managing or cancelling billing', 'historification' ),
			'body'  => __( '<p>The <strong>Manage billing / cancel subscription</strong> button at the top of this page opens your secure Stripe billing portal, where you can update your card or cancel. Cancellation takes effect at the end of the period you’ve already paid for.</p>', 'historification' ),
		),
	),
	__( 'Terms & privacy (plain language)', 'historification' ) => array(
		array(
			'key'   => 'billing-terms',
			'title' => __( 'Billing terms', 'historification' ),
			'body'  => sprintf(
				/* translators: %s: link to the full Terms page */
				__( '<p>Paid plans are billed monthly in advance. <strong>Payments are non-refundable</strong> — there are no refunds for partial months, unused allowance, downgrades, or time you didn’t use the service. You can cancel any time; it takes effect at the end of the paid period, and the plugin keeps working on the Free tier afterwards. Plan changes take effect the following month, never mid-month.</p><p>See the full <a href="%s" target="_blank" rel="noopener">Terms &amp; Conditions</a> for the exact wording.</p>', 'historification' ),
				esc_url( $hsf_terms_url )
			),
		),
		array(
			'key'   => 'content-and-ai',
			'title' => __( 'Your content and AI', 'historification' ),
			'body'  => __( '<p>You own the articles, images, videos and captions you generate. AI can make mistakes, so <strong>you are the editor of record</strong>: review everything before it publishes — the plugin gives you controls at every step for exactly that. You are responsible for following each social network’s rules for what you post.</p>', 'historification' ),
		),
		array(
			'key'   => 'privacy',
			'title' => __( 'Your data and privacy', 'historification' ),
			'body'  => sprintf(
				/* translators: %s: link to the full Privacy page */
				__( '<p>The Historification service processes your content only to provide the service — writing articles, building media, publishing, and reporting performance. Your social-network access tokens are stored <strong>encrypted</strong> and used only to publish and read back performance for your own accounts. We record metadata about actions (what was generated or published, counts, credits) for billing and support — not third-party personal data or your article text. We don’t sell your data, and you can disconnect any network any time in Settings.</p><p>See the full <a href="%s" target="_blank" rel="noopener">Privacy Policy</a> for detail.</p>', 'historification' ),
				esc_url( $hsf_privacy_url )
			),
		),
	),
	__( 'Troubleshooting', 'historification' ) => array(
		array(
			'key'   => 'generation-stopped',
			'title' => __( 'Generation stopped', 'historification' ),
			'body'  => __( '<p>Usually your monthly article or credit allowance is used up — it resets on the 1st. Failed items show an error you can open and retry. To get more this month, upgrade (takes effect next month) or wait for the reset.</p>', 'historification' ),
		),
		array(
			'key'   => 'stuck',
			'title' => __( 'A carousel or video seems stuck', 'historification' ),
			'body'  => __( '<p>Anything that runs too long (about 20 minutes) are stopped automatically and flagged, so a batch never jams. Open the affected article and try that step again.</p>', 'historification' ),
		),
		array(
			'key'   => 'network-trouble',
			'title' => __( 'A network won’t connect or keeps failing', 'historification' ),
			'body'  => __( '<p>Reconnect it from Settings → Networks. For Instagram you need an Instagram Business account linked to a Facebook Page; for YouTube, allow the analytics permission when reconnecting so shares and watch-time populate. If it still fails, open a support ticket with the exact message you see.</p>', 'historification' ),
		),
	),
);
?>
<div class="hsf-guide">
	<input type="search" id="hsf-guide-search" class="hsf-guide-search" placeholder="<?php esc_attr_e( 'Search the guide…', 'historification' ); ?>" aria-label="<?php esc_attr_e( 'Search the guide', 'historification' ); ?>" />
	<p class="description hsf-guide-empty" id="hsf-guide-empty" style="display:none"><?php esc_html_e( 'No help articles match your search. Try the assistant or open a support ticket.', 'historification' ); ?></p>

	<?php foreach ( $hsf_guide as $section => $articles ) : ?>
		<section class="hsf-guide-section">
			<h2 class="hsf-guide-cat"><?php echo esc_html( $section ); ?></h2>
			<?php foreach ( $articles as $article ) : ?>
				<?php
				// A stable id per article, so any screen can link straight to it
				// (Help tab, "How this works" links, support replies).
				$hsf_art_key  = isset( $article['key'] ) ? $article['key'] : sanitize_title( $article['title'] );
				$hsf_art_open = ( $hsf_wanted === $hsf_art_key );
				?>
				<details class="hsf-guide-article" id="hsf-guide-<?php echo esc_attr( $hsf_art_key ); ?>"<?php echo $hsf_art_open ? ' open' : ''; ?>>
					<summary><?php echo esc_html( $article['title'] ); ?></summary>
					<div class="hsf-guide-body"><?php echo wp_kses( $article['body'], $hsf_kses ); ?></div>
				</details>
			<?php endforeach; ?>
		</section>
	<?php endforeach; ?>

	<p class="description hsf-guide-foot">
		<?php
		printf(
			/* translators: %s: link that switches to the assistant tab */
			wp_kses( __( 'Can’t find it? <a href="#" class="hsf-goto-ask">Ask the assistant</a> or open a support ticket above.', 'historification' ), array( 'a' => array( 'href' => array(), 'class' => array() ) ) )
		);
		?>
	</p>
</div>

<?php ob_start(); ?>
( function () {
	// Arrived from a "How this works" link: bring that article into view.
	var wanted = new URLSearchParams( window.location.search ).get( 'article' );
	if ( wanted ) {
		var target = document.getElementById( 'hsf-guide-' + wanted );
		if ( target ) {
			target.open = true;
			setTimeout( function () {
				target.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			}, 150 );
		}
	}
	var box = document.getElementById( 'hsf-guide-search' );
	if ( ! box ) { return; }
	var empty = document.getElementById( 'hsf-guide-empty' );
	box.addEventListener( 'input', function () {
		var q = box.value.trim().toLowerCase();
		var anyVisible = false;
		document.querySelectorAll( '.hsf-guide-section' ).forEach( function ( sec ) {
			var secVisible = false;
			sec.querySelectorAll( '.hsf-guide-article' ).forEach( function ( art ) {
				var hit = ! q || art.textContent.toLowerCase().indexOf( q ) !== -1;
				art.style.display = hit ? '' : 'none';
				if ( hit ) { secVisible = true; anyVisible = true; }
				art.open = !!q && hit;
			} );
			sec.style.display = secVisible ? '' : 'none';
		} );
		if ( empty ) { empty.style.display = anyVisible ? 'none' : ''; }
	} );
	// Let the "Ask the assistant" links jump to that tab.
	document.querySelectorAll( '.hsf-goto-ask' ).forEach( function ( a ) {
		a.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			var tab = document.querySelector( '#hsf-help-tabs .hsf-tab[data-tab="ask"]' );
			if ( tab ) { tab.click(); }
		} );
	} );
} )();
<?php wp_add_inline_script( 'historification-admin', ob_get_clean() ); ?>
