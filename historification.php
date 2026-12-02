<?php
/**
 * Plugin Name:       Historification
 * Plugin URI:        https://historification.net
 * Description:        Transform how your company communicates for the age of reels and shorts — AI article, image carousel and narrated short-form video, auto-published to YouTube, Instagram and Facebook. Powered by the Historification hosted backend.
 * Version:           2.4.51
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Historification
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       historification
 * Domain Path:       /languages
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'HISTORIFICATION_VERSION', '2.4.51' );
define( 'HISTORIFICATION_FILE', __FILE__ );
define( 'HISTORIFICATION_DIR', plugin_dir_path( __FILE__ ) );
define( 'HISTORIFICATION_URL', plugin_dir_url( __FILE__ ) );
define( 'HISTORIFICATION_BASENAME', plugin_basename( __FILE__ ) );

// Default backend base URL. Overridable on the settings screen.
define( 'HISTORIFICATION_DEFAULT_API_BASE', 'https://api.historification.net' );

// Option + meta key names — single source of truth.
define( 'HISTORIFICATION_OPT_API_KEY', 'historification_api_key' );
define( 'HISTORIFICATION_OPT_API_BASE', 'historification_api_base' );
define( 'HISTORIFICATION_OPT_PROFILE', 'historification_profile' );
define( 'HISTORIFICATION_OPT_SCHEDULE', 'historification_schedule' );
define( 'HISTORIFICATION_OPT_VIDEO_CFG', 'historification_video_cfg' );
define( 'HISTORIFICATION_OPT_SLIDESHOW', 'historification_slideshow_enabled' );
define( 'HISTORIFICATION_OPT_VIDEO_EMBED', 'historification_video_embed_enabled' );
define( 'HISTORIFICATION_OPT_PUBLISH_SLOTS', 'historification_publish_slots' ); // daily publish times (HH:MM, site tz)
define( 'HISTORIFICATION_OPT_PUBLISH_FREQ', 'historification_publish_frequency' ); // cadence key (daily, every_2_days, …)
define( 'HISTORIFICATION_OPT_ACCOUNT_TIER', 'historification_account_tier' ); // cached plan tier (for the per-day cap)
define( 'HISTORIFICATION_OPT_PENDING_TIER', 'historification_pending_tier' ); // a plan change scheduled for next month (tier key)
define( 'HISTORIFICATION_OPT_PENDING_AT', 'historification_pending_tier_at' ); // Unix ts when the pending plan change takes effect
define( 'HISTORIFICATION_OPT_NARRATION_PROMPT', 'historification_narration_prompt' ); // editable script instructions
define( 'HISTORIFICATION_OPT_NARRATION_RANGES', 'historification_narration_ranges' ); // words/slide per length tier
define( 'HISTORIFICATION_OPT_VIDEO_HOOK', 'historification_video_hook' ); // optional opening hook for narrated videos
define( 'HISTORIFICATION_OPT_VIDEO_CTA', 'historification_video_cta' );   // optional comment/link call-to-action
define( 'HISTORIFICATION_OPT_VIDEO_CTA_PLACEMENT', 'historification_video_cta_placement' ); // early|middle (where the CTA lands)
define( 'HISTORIFICATION_OPT_VIDEO_OUTRO', 'historification_video_outro' ); // optional closing line (e.g. read-the-article / link-in-bio)
define( 'HISTORIFICATION_OPT_CAPTION_PROMPT', 'historification_caption_prompt' ); // optional per-site social-caption instructions (hashtags, tone)
define( 'HISTORIFICATION_OPT_IDEAS_PROMPT', 'historification_ideas_prompt' ); // editable idea-generation instructions
define( 'HISTORIFICATION_OPT_IDEAS_COUNT', 'historification_ideas_count' );   // ideas per batch (a week of publishing)
define( 'HISTORIFICATION_OPT_ARTICLE_PROMPT', 'historification_article_prompt' ); // editable article-body instructions
define( 'HISTORIFICATION_OPT_ARTICLE_IMAGES', 'historification_article_images' ); // illustrate articles with real Commons stamp images
define( 'HISTORIFICATION_OPT_ARTICLE_REFERENCES', 'historification_article_references' ); // add numbered citations + a references list to articles
define( 'HISTORIFICATION_OPT_SHORT_LINKS', 'historification_short_links' ); // legacy /a/<code> → target URL redirect map
define( 'HISTORIFICATION_OPT_AUTO_SOCIAL', 'historification_auto_social' ); // auto-publish video to social when an article goes live
define( 'HISTORIFICATION_OPT_AUTO_GENERATE', 'historification_auto_generate' ); // auto-build waiting drafts (article+carousel+video) on the 1st of each month
define( 'HISTORIFICATION_OPT_AUTO_INSIGHTS', 'historification_auto_insights' ); // refresh social analytics once a day
define( 'HISTORIFICATION_OPT_ERROR_EMAILS', 'historification_error_emails' );   // email the admin when articles fail
define( 'HISTORIFICATION_CPT', 'hsf_article' );

require_once HISTORIFICATION_DIR . 'includes/class-historification.php';

/**
 * Main plugin instance accessor.
 *
 * @return Historification_Plugin
 */
function historification() {
	return Historification_Plugin::instance();
}

historification();

register_activation_hook( __FILE__, array( 'Historification_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Historification_Plugin', 'deactivate' ) );
