<?php
/**
 * Main plugin loader — wires up every subsystem.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Singleton plugin bootstrap.
 */
final class Historification_Plugin {

	/** @var Historification_Plugin|null */
	private static $instance = null;

	/** @var Historification_Api_Client */
	public $api;

	/** @var Historification_Settings */
	public $settings;

	/** @var Historification_CPT */
	public $cpt;

	/** @var Historification_Generate */
	public $generate;
	public $pipeline;

	/** @var Historification_Publish */
	public $publish;

	/** @var Historification_OAuth */
	public $oauth;

	/** @var Historification_Scheduler */
	public $scheduler;

	/** @var Historification_Schedule */
	public $schedule;

	/** @var Historification_Dashboard */
	public $dashboard;

	/** @var Historification_Ideas */
	public $ideas;

	/** @var Historification_Articles */
	public $articles;

	/** @var Historification_Insights */
	public $insights;

	/** @var Historification_Wizard */
	public $wizard;

	/** @var Historification_Media */
	public $media;

	/** @var Historification_Frontend */
	public $frontend;

	/** @var Historification_Short_Links */
	public $shortlinks;

	/** @var Historification_Support */
	public $support;

	/**
	 * @return Historification_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->includes();
		$this->init();
	}

	private function includes() {
		require_once HISTORIFICATION_DIR . 'includes/class-api-client.php';
		require_once HISTORIFICATION_DIR . 'includes/class-usage.php';
		require_once HISTORIFICATION_DIR . 'includes/class-cpt-article.php';
		require_once HISTORIFICATION_DIR . 'includes/class-settings.php';
		require_once HISTORIFICATION_DIR . 'includes/class-oauth.php';
		require_once HISTORIFICATION_DIR . 'includes/class-generate.php';
		require_once HISTORIFICATION_DIR . 'includes/class-pipeline.php';
		require_once HISTORIFICATION_DIR . 'includes/class-publish.php';
		require_once HISTORIFICATION_DIR . 'includes/class-scheduler.php';
		require_once HISTORIFICATION_DIR . 'includes/class-schedule.php';
		require_once HISTORIFICATION_DIR . 'includes/class-narration.php';
		require_once HISTORIFICATION_DIR . 'includes/class-ideas.php';
		require_once HISTORIFICATION_DIR . 'includes/class-dashboard.php';
		require_once HISTORIFICATION_DIR . 'includes/class-articles.php';
		require_once HISTORIFICATION_DIR . 'includes/class-insights.php';
		require_once HISTORIFICATION_DIR . 'includes/class-wizard.php';
		require_once HISTORIFICATION_DIR . 'includes/class-media.php';
		require_once HISTORIFICATION_DIR . 'includes/class-frontend.php';
		require_once HISTORIFICATION_DIR . 'includes/class-shortlinks.php';
		require_once HISTORIFICATION_DIR . 'includes/class-support.php';
	}

	private function init() {
		$this->api       = new Historification_Api_Client();
		$this->cpt       = new Historification_CPT();
		$this->settings  = new Historification_Settings( $this->api );
		$this->oauth     = new Historification_OAuth( $this->api );
		$this->generate  = new Historification_Generate( $this->api );
		$this->pipeline  = new Historification_Pipeline();
		$this->publish   = new Historification_Publish( $this->api );
		$this->scheduler = new Historification_Scheduler( $this->api );
		$this->schedule  = new Historification_Schedule();
		$this->dashboard = new Historification_Dashboard( $this->api );
		$this->ideas     = new Historification_Ideas( $this->api );
		$this->articles  = new Historification_Articles();
		$this->insights  = new Historification_Insights();
		$this->wizard    = new Historification_Wizard( $this->api );
		$this->media     = new Historification_Media();
		$this->frontend  = new Historification_Frontend();
		$this->shortlinks = new Historification_Short_Links();
		$this->support   = new Historification_Support( $this->api );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		// Translations for WordPress.org-hosted plugins are auto-loaded since WP 4.6;
		// no manual load_plugin_textdomain() call is needed.
		// One-time: stamp the origin marker on pre-existing Historification posts.
		add_action( 'admin_init', array( 'Historification_CPT', 'maybe_backfill_generated' ) );
		// Ensure the editable narration prompt/ranges exist (covers --force upgrades
		// where the activation hook doesn't fire). Idempotent.
		add_action( 'admin_init', array( 'Historification_Narration', 'seed_defaults' ) );
		add_action( 'admin_init', array( 'Historification_Ideas', 'seed_defaults' ) );
		add_action( 'admin_init', array( 'Historification_Generate', 'seed_article_prompt' ) );
	}

	/**
	 * Enqueue admin CSS/JS only on our screens and the article editor.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_admin_assets( $hook ) {
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_our_cpt  = $screen && in_array( $screen->post_type, Historification_CPT::supported_types(), true );
		$is_our_page = false !== strpos( (string) $hook, 'historification' );

		if ( ! $is_our_cpt && ! $is_our_page ) {
			return;
		}

		wp_enqueue_style(
			'historification-admin',
			HISTORIFICATION_URL . 'admin/css/admin.css',
			array(),
			HISTORIFICATION_VERSION
		);
		wp_enqueue_script(
			'historification-admin',
			HISTORIFICATION_URL . 'admin/js/admin.js',
			array( 'jquery', 'wp-i18n' ),
			HISTORIFICATION_VERSION,
			true
		);
		// Wizard assets (its own bundle — only on the wizard screen).
		if ( false !== strpos( (string) $hook, Historification_Wizard::PAGE_SLUG ) ) {
			wp_enqueue_style(
				'historification-wizard',
				HISTORIFICATION_URL . 'admin/css/wizard.css',
				array(),
				HISTORIFICATION_VERSION
			);
			wp_enqueue_script(
				'historification-wizard',
				HISTORIFICATION_URL . 'admin/js/wizard.js',
				array( 'jquery' ),
				HISTORIFICATION_VERSION,
				true
			);
			wp_localize_script(
				'historification-wizard',
				'HistorificationWizard',
				array(
					'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
					'nonce'        => wp_create_nonce( 'historification_ajax' ),
					'settingsUrl'  => admin_url( 'admin.php?page=' . Historification_Settings::PAGE_SLUG ),
					'dashboardUrl' => admin_url( 'admin.php?page=' . Historification_Settings::PARENT_SLUG ),
					// Prefills + links for the registration gate.
					'adminEmail'   => sanitize_email( get_option( 'admin_email', '' ) ),
					'siteName'     => get_bloginfo( 'name' ),
					'termsUrl'     => 'https://historification.net/terms',
					'privacyUrl'   => 'https://historification.net/privacy',
					'plans'        => array(
						array( 'id' => 'free', 'name' => __( 'Free', 'historification' ), 'price' => __( '£0', 'historification' ), 'per' => '',
							'blurb' => __( 'Try it out: design your style, then create up to 5 articles a month.', 'historification' ) ),
						array( 'id' => 'starter', 'name' => __( 'Starter', 'historification' ), 'price' => __( '£29', 'historification' ), 'per' => __( '/mo', 'historification' ),
							'blurb' => __( 'One fully-produced article a day — article, carousel and narrated video, published for you.', 'historification' ) ),
						array( 'id' => 'pro', 'name' => __( 'Pro', 'historification' ), 'price' => __( '£79', 'historification' ), 'per' => __( '/mo', 'historification' ),
							'blurb' => __( 'Twice-daily publishing and the highest limits — for businesses publishing at high volume.', 'historification' ) ),
					),
				)
			);
		}

		wp_localize_script(
			'historification-admin',
			'HistorificationData',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'historification_ajax' ),
				'i18n'    => array(
					'working'    => __( 'Working…', 'historification' ),
					'failed'     => __( 'Failed', 'historification' ),
					'done'       => __( 'Done', 'historification' ),
					'confirmPub' => __( 'Publish this video to the selected network?', 'historification' ),
					// Batch "Generate everything". {tokens} are replaced in JS.
					'genConfirm' => __( 'Create everything (article + image carousel + narrated video) for {n} draft(s)?{nl}This uses roughly {credits} credits and runs in the background — you can keep working, but leave this tab open to watch progress. Continue?', 'historification' ),
					'genNone'    => __( 'No drafts on this page to generate.', 'historification' ),
					'genStarting' => __( 'Starting…', 'historification' ),
					'genFailStart' => __( 'Failed to start.', 'historification' ),
					'genProgress' => __( '{n} article(s) left · {working} rendering now · {waiting} queued{errors}…', 'historification' ),
					'genResuming' => __( 'Resuming — a batch is already running…', 'historification' ),
					'genErrSuffix' => __( ' · {e} error(s)', 'historification' ),
					'genAllDone' => __( 'All done! Reloading…', 'historification' ),
					'genDoneErr' => __( 'Finished — {e} had errors (see below).', 'historification' ),
					'genStop'    => __( 'Stop', 'historification' ),
					'genStopped' => __( 'Stopped. Anything already being created will still finish.', 'historification' ),
					'genErrHead' => __( 'Articles that failed:', 'historification' ),
					'genErrOpen' => __( 'open', 'historification' ),
				),
			)
		);
	}

	/**
	 * Activation: register the CPT (so rewrite rules flush) and seed defaults.
	 */
	public static function activate() {
		// class-settings is required too: register_cpt() references
		// Historification_Settings::PARENT_SLUG for its show_in_menu parent.
		require_once HISTORIFICATION_DIR . 'includes/class-settings.php';
		require_once HISTORIFICATION_DIR . 'includes/class-cpt-article.php';
		require_once HISTORIFICATION_DIR . 'includes/class-narration.php';
		require_once HISTORIFICATION_DIR . 'includes/class-ideas.php';
		require_once HISTORIFICATION_DIR . 'includes/class-generate.php';
		require_once HISTORIFICATION_DIR . 'includes/class-insights.php';
		( new Historification_CPT() )->register_cpt();
		flush_rewrite_rules();

		// Provision the Facebook-insights storage table.
		Historification_Insights::maybe_create_table();

		if ( false === get_option( HISTORIFICATION_OPT_API_BASE ) ) {
			add_option( HISTORIFICATION_OPT_API_BASE, HISTORIFICATION_DEFAULT_API_BASE );
		}

		// Seed the editable prompts (narration + ideas + article) with defaults.
		Historification_Narration::seed_defaults();
		Historification_Ideas::seed_defaults();
		Historification_Generate::seed_article_prompt();

		// Send the admin into the setup wizard on first activation.
		if ( ! get_option( 'historification_wizard_done' ) ) {
			set_transient( 'historification_activation_redirect', 1, 60 );
		}
	}

	/**
	 * Deactivation: clear scheduled events and flush rewrite rules.
	 */
	public static function deactivate() {
		require_once HISTORIFICATION_DIR . 'includes/class-scheduler.php';
		require_once HISTORIFICATION_DIR . 'includes/class-insights.php';
		Historification_Scheduler::clear_schedule();
		Historification_Insights::clear_daily_sync();
		// Clear the batch-pipeline + monthly auto-build events too.
		wp_clear_scheduled_hook( 'historification_pipeline_tick' );
		wp_clear_scheduled_hook( 'historification_monthly_generate' );
		flush_rewrite_rules();
	}
}
