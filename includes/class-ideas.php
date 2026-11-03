<?php
/**
 * Article-ideas settings + batch generation.
 *
 * Generates a batch of headline+brief ideas (default 14 — a week of publishing
 * at the Pro plan's 2/day) and turns each into a draft article, ready to have
 * its body, carousel and video generated. The generation instructions and the
 * batch size are editable on the Settings screen; the defaults are seeded on
 * install and sent to the backend with each request, so the backend has no
 * hard-coded prompt (mirrors [[class-narration]]).
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Ideas {

	/** Marks the per-idea brief stored on a generated draft. */
	const META_BRIEF = '_hsf_idea_brief';

	/** Default batch size: 2/day × 7 days = a week at the Pro plan. */
	const DEFAULT_COUNT = 15;

	/**
	 * How many months of article allowance the idea budget spans. Set to 2 so a
	 * client can pre-fill the current AND the next month of drafts in advance —
	 * enough to tune prompts by hand for a month, then let the automatic 1st-of-
	 * the-month run keep two months of content stocked ahead.
	 */
	const HORIZON_MONTHS = 2;

	/** Default idea-generation instructions ({count} filled at request time). */
	const DEFAULT_PROMPT = "Propose {count} distinct article ideas for an editorial content calendar.\n\nEach idea must be:\n- Specific and concrete — a real angle, story, person, event, place or question, never a generic theme.\n- Tightly scoped to ONE subject — a single country, person, event, year, stamp issue or series — not a broad survey. Prefer narrow ('Polish resistance stamps of the 1944 Warsaw Uprising') over broad ('stamps across occupied Europe'). When a theme is broad, split it into several focused ideas that each take one angle.\n- Genuinely different from the others — vary the era, region, subject and angle so a run of publishing feels fresh and never repetitive.\n- A natural fit for the publication's niche, audience and voice.\n\nFor each idea provide:\n- title: a compelling, specific headline (max 90 characters).\n- brief: one sentence (max 200 characters) telling the writer the angle to take.";

	/** @var Historification_Api_Client */
	private $api;

	public function __construct( Historification_Api_Client $api ) {
		$this->api = $api;
		add_action( 'wp_ajax_historification_generate_ideas', array( $this, 'ajax_generate_ideas' ) );
	}

	/** Seed editable defaults on first install (idempotent). */
	public static function seed_defaults() {
		if ( false === get_option( HISTORIFICATION_OPT_IDEAS_PROMPT, false ) ) {
			add_option( HISTORIFICATION_OPT_IDEAS_PROMPT, self::DEFAULT_PROMPT );
		}
		if ( false === get_option( HISTORIFICATION_OPT_IDEAS_COUNT, false ) ) {
			add_option( HISTORIFICATION_OPT_IDEAS_COUNT, self::DEFAULT_COUNT );
		}
	}

	/** Current idea-generation instructions (saved value, or default). */
	public static function prompt() {
		$p = get_option( HISTORIFICATION_OPT_IDEAS_PROMPT, '' );
		$p = is_string( $p ) ? trim( $p ) : '';
		return '' !== $p ? $p : self::DEFAULT_PROMPT;
	}

	/** Current batch size (1–60). */
	public static function count() {
		$c = (int) get_option( HISTORIFICATION_OPT_IDEAS_COUNT, self::DEFAULT_COUNT );
		return max( 1, min( 60, $c ) );
	}

	/**
	 * How many unwritten idea-drafts are waiting for their article body. Each one
	 * is a future article generation that will consume the monthly articles
	 * allowance, so it counts against the "how many more ideas may I make" budget.
	 *
	 * @return int
	 */
	public static function pending_article_count() {
		$ids = get_posts( array(
			'post_type'              => Historification_CPT::supported_types(),
			'post_status'            => array( 'draft', 'pending' ),
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_key'               => Historification_CPT::META_GENERATED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_value'             => '1',
		) );
		$n = 0;
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post && '' === trim( (string) $post->post_content ) ) {
				$n++; // marked-generated draft with no body yet = an idea awaiting its article.
			}
		}
		return $n;
	}

	/**
	 * The idea/article budget. The plan allows a fixed number of articles per
	 * month; we let clients stock up to HORIZON_MONTHS (2) months of drafts ahead
	 * so they can pre-fill the current + next month. We must still not let
	 * "Generate ideas" create more drafts than they can actually turn into
	 * articles across that horizon (else the button could be clicked forever,
	 * piling up drafts they'll never use). Budget horizon = plan article limit ×
	 * HORIZON_MONTHS; remaining = horizon − articles generated this month −
	 * idea-drafts still waiting.
	 *
	 * @return array{limit:?int, horizon:?int, used:int, pending:int, remaining:?int}
	 *         `remaining` (and `limit`/`horizon`) are null when the backend is
	 *         unreachable → don't block.
	 */
	public static function monthly_budget() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$limit   = null;
		$used    = 0;
		$pending = self::pending_article_count();
		// Shared, memoized account fetch (short timeout + fail-open: a slow or
		// unreachable backend must never hang the Articles page or block ideas).
		$acct = Historification_Usage::account();
		if ( is_array( $acct ) && isset( $acct['limits']['articles'] ) ) {
			$limit = (int) $acct['limits']['articles'];
			$used  = isset( $acct['usage_this_month']['articles'] ) ? (int) $acct['usage_this_month']['articles'] : 0;
		}
		$horizon   = ( null === $limit ) ? null : $limit * self::HORIZON_MONTHS;
		$remaining = ( null === $horizon ) ? null : max( 0, $horizon - $used - $pending );
		$cache     = array( 'limit' => $limit, 'horizon' => $horizon, 'used' => $used, 'pending' => $pending, 'remaining' => $remaining );
		return $cache;
	}

	/**
	 * How many ideas this click may create: the batch size, capped to what's left
	 * in the month's budget. Null budget (backend unreachable) → the full batch.
	 *
	 * @return int
	 */
	public static function generatable_count() {
		$batch     = self::count();
		$remaining = self::monthly_budget()['remaining'];
		return ( null === $remaining ) ? $batch : max( 0, min( $batch, $remaining ) );
	}

	/** Friendly message when the 2-month idea/article budget is already used up. */
	public static function budget_full_message( $budget = null ) {
		$budget  = is_array( $budget ) ? $budget : self::monthly_budget();
		$have    = (int) $budget['used'] + (int) $budget['pending'];
		$horizon = (int) ( isset( $budget['horizon'] ) ? $budget['horizon'] : $budget['limit'] );
		return sprintf(
			/* translators: 1: articles used+waiting, 2: two-month article budget */
			__( 'You already have the next two months of articles lined up (%1$d of %2$d used or waiting as drafts). Finish or publish some of your drafts first — your allowance frees up as you publish, and a fresh month is added on the 1st.', 'historification' ),
			$have,
			$horizon
		);
	}

	/**
	 * Generate a batch of ideas and create a draft article for each.
	 * Returns JSON {created:int, titles:string[]} or an error.
	 */
	public function ajax_generate_ideas() {
		check_ajax_referer( 'historification_ajax', 'nonce' );
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'historification' ) ), 403 );
		}
		if ( ! $this->api->is_configured() ) {
			wp_send_json_error( array( 'message' => __( 'Please finish setup first: go to Historification > Setup.', 'historification' ) ) );
		}

		// Cap this batch to what's left in the month's article budget, so the button
		// can't be clicked indefinitely into a pile of unusable drafts.
		$budget = self::monthly_budget();
		$count  = self::count();
		if ( null !== $budget['remaining'] ) {
			if ( $budget['remaining'] <= 0 ) {
				wp_send_json_error( array( 'message' => self::budget_full_message( $budget ) ) );
			}
			$count = min( $count, (int) $budget['remaining'] );
		}
		// Optional one-off focus/tilt from the popup — appended to the site's idea
		// prompt for THIS batch only (not saved), so each click can steer the ideas.
		$focus  = isset( $_POST['focus'] ) ? sanitize_textarea_field( wp_unslash( $_POST['focus'] ) ) : '';
		$focus  = function_exists( 'mb_substr' ) ? mb_substr( $focus, 0, 500 ) : substr( $focus, 0, 500 );
		$prompt = self::prompt();
		if ( '' !== trim( $focus ) ) {
			$prompt .= "\n\nFor THIS batch specifically, give every idea this focus / angle "
				. '(while still following all the rules above): ' . trim( $focus );
		}
		$result = $this->api->generate_article_ideas( $count, $prompt );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => Historification_Generate::friendly_error( $result->get_error_code(), $result->get_error_message(), true ) ) );
		}

		$ideas = isset( $result['ideas'] ) && is_array( $result['ideas'] ) ? $result['ideas'] : array();
		if ( empty( $ideas ) ) {
			wp_send_json_error( array( 'message' => __( 'No ideas came back. Please try again.', 'historification' ) ) );
		}

		$titles = array();
		foreach ( $ideas as $idea ) {
			$title = isset( $idea['title'] ) ? sanitize_text_field( $idea['title'] ) : '';
			$brief = isset( $idea['brief'] ) ? sanitize_text_field( $idea['brief'] ) : '';
			if ( '' === $title ) {
				continue;
			}
			$post_id = wp_insert_post( array(
				'post_type'    => 'post',
				'post_status'  => 'draft',
				'post_title'   => $title,
				'post_content' => '',
			), true );
			if ( is_wp_error( $post_id ) || ! $post_id ) {
				continue;
			}
			// Mark origin + stash the brief so the editor can expand it into a
			// full article in one click.
			Historification_CPT::mark_generated( $post_id );
			if ( '' !== $brief ) {
				update_post_meta( $post_id, self::META_BRIEF, $brief );
			}
			Historification_CPT::log( $post_id, 'article', sprintf(
				/* translators: %s: the idea brief */
				__( 'Created from a generated idea. Brief: %s', 'historification' ),
				'' !== $brief ? $brief : __( '(none)', 'historification' )
			) );
			$titles[] = $title;
		}

		if ( empty( $titles ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not create draft articles from the ideas.', 'historification' ) ) );
		}
		wp_send_json_success( array( 'created' => count( $titles ), 'titles' => $titles ) );
	}
}
