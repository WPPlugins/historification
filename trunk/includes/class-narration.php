<?php
/**
 * Narrated-video script settings — the prompt instructions and per-tier word
 * counts the backend uses to write the voiceover.
 *
 * The defaults below are seeded on first activation and are fully editable on
 * the Settings screen. They are sent to the backend with every video job, so
 * the backend is no longer the source of truth — this site's saved values are.
 *
 * Editable placeholders in the prompt: {title}, {count}, {word_range}, {voice}.
 * The backend always appends the JSON-output requirement and the slide
 * descriptions, so those don't belong in the editable text.
 *
 * @package Historification
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Historification_Narration {

	/** Default narration instructions (the editable part of the prompt). */
	const DEFAULT_PROMPT = "You are writing a TIGHT voiceover script for a {count}-slide carousel about the article: \"{title}\". {voice}\n\nFor each slide, write a narration segment of {word_range} words — stay at the low end. Pack facts, not flourish.\n\nRULES — this must be punchy and fit a short social video:\n- One or two short sentences per slide. No subordinate clauses stacked on.\n- Cut filler adjectives and adverbs (e.g. 'truly', 'remarkable', 'fascinating', 'incredible', 'rich tapestry', 'journey through'). State the fact plainly.\n- No intros or outros: do NOT open with 'Welcome', 'Today we', 'In this video', 'Let us explore' or close with 'Thank you', 'In conclusion', 'We hope you enjoyed'.\n- No rhetorical questions or scene-setting. Lead with the concrete detail.\n- Every word must carry information. If a word can be removed without losing meaning, remove it.";

	/** Default words-per-slide range for each length tier. */
	const DEFAULT_RANGES = array(
		'short'  => '15-25',
		'medium' => '30-45',
		'long'   => '50-70',
	);

	/**
	 * Seed the defaults on first activation (only if not already set, so an
	 * upgrade never overwrites a user's edits).
	 */
	public static function seed_defaults() {
		if ( false === get_option( HISTORIFICATION_OPT_NARRATION_PROMPT, false ) ) {
			add_option( HISTORIFICATION_OPT_NARRATION_PROMPT, self::DEFAULT_PROMPT );
		}
		if ( false === get_option( HISTORIFICATION_OPT_NARRATION_RANGES, false ) ) {
			add_option( HISTORIFICATION_OPT_NARRATION_RANGES, self::DEFAULT_RANGES );
		}
	}

	/** The current narration prompt (saved value, or the default). */
	public static function prompt() {
		$p = get_option( HISTORIFICATION_OPT_NARRATION_PROMPT, '' );
		$p = is_string( $p ) ? trim( $p ) : '';
		return '' !== $p ? $p : self::DEFAULT_PROMPT;
	}

	/** Optional opening-hook brief (empty = off). */
	public static function hook() {
		return trim( (string) get_option( HISTORIFICATION_OPT_VIDEO_HOOK, '' ) );
	}

	/** Optional comment call-to-action brief (empty = off). */
	public static function cta() {
		return trim( (string) get_option( HISTORIFICATION_OPT_VIDEO_CTA, '' ) );
	}

	/** Optional closing-line / link-in-bio brief (empty = off). */
	public static function outro() {
		return trim( (string) get_option( HISTORIFICATION_OPT_VIDEO_OUTRO, '' ) );
	}

	/** Where the CTA lands: 'early' (first ~15s, default) or 'middle' (midpoint). */
	public static function cta_placement() {
		return 'middle' === get_option( HISTORIFICATION_OPT_VIDEO_CTA_PLACEMENT, 'early' ) ? 'middle' : 'early';
	}

	/**
	 * The full script prompt sent to the backend: the editable narration prompt
	 * plus, if configured, an opening-hook rule and an early comment-CTA rule.
	 * The model rephrases each one per video (so a run of videos isn't repetitive)
	 * and writes them in the same language as the rest of the script.
	 *
	 * @return string
	 */
	public static function script_prompt() {
		$prompt = self::prompt();
		$hook   = self::hook();
		$cta    = self::cta();
		$outro  = self::outro();
		$place  = self::cta_placement();
		if ( '' !== $hook || '' !== $cta || '' !== $outro ) {
			// CRITICAL alignment rule: the hook/CTA/outro live INSIDE the existing
			// segments, never as extra ones — there must stay exactly one segment
			// per slide or the narration drifts out of sync with the images.
			$cta_where = ( 'middle' === $place ) ? 'a middle segment' : 'segment 1 or 2';
			$prompt .= "\n\nKEEP EXACTLY {count} segments — one per slide. The additions below go INSIDE"
				. " existing segments (the hook into segment 1, the CTA into " . $cta_where . ", the closing"
				. " line into the LAST segment); do NOT add any extra segment for them.";
		}
		if ( '' !== $hook ) {
			$prompt .= "\n\nOPENING HOOK (required): make the FIRST sentence of SEGMENT 1 a short, punchy line"
				. " that conveys the following, then continue straight into slide 1's content in the SAME"
				. " segment — this is the only intro allowed: \"" . $hook . "\". Segment 1 will therefore be a"
				. " bit longer than the others — that is expected and fine. Rephrase the hook freshly each"
				. " video; never reuse the exact wording, and write it in the same language as the script.";
		}
		if ( '' !== $cta ) {
			if ( 'middle' === $place ) {
				$prompt .= "\n\nCALL TO ACTION (required): around the MIDDLE of the video — pick a middle segment"
					. " (NOT the first two, NOT the last) and weave in one short, natural line that conveys the"
					. " following: \"" . $cta . "\". Vary the wording every video so it never repeats verbatim, and"
					. " write it in the same language as the script.";
			} else {
				$prompt .= "\n\nCALL TO ACTION (required): inside segment 1 or 2 (the first ~15 seconds), weave in a"
					. " short, natural invitation that conveys the following: \"" . $cta . "\". Vary the wording"
					. " every video so it never repeats verbatim, and write it in the same language as the script.";
			}
		}
		if ( '' !== $outro ) {
			$prompt .= "\n\nCLOSING LINE (required): make the LAST sentence of the FINAL segment (segment {count})"
				. " a short sign-off that conveys the following, then stop — this is the only outro allowed: \""
				. $outro . "\". Keep it to one brief sentence appended to that segment's own content (do NOT add"
				. " an extra segment). Rephrase it freshly each video; never reuse the exact wording, and write it"
				. " in the same language as the script.";
		}
		return $prompt;
	}

	/**
	 * The current word ranges, validated and merged over the defaults so a
	 * missing/invalid tier always has a sane "min-max" value.
	 *
	 * @return array{short:string,medium:string,long:string}
	 */
	public static function ranges() {
		$saved  = get_option( HISTORIFICATION_OPT_NARRATION_RANGES, array() );
		$saved  = is_array( $saved ) ? $saved : array();
		$ranges = self::DEFAULT_RANGES;
		foreach ( array_keys( $ranges ) as $tier ) {
			if ( isset( $saved[ $tier ] ) && preg_match( '/^\s*\d+\s*-\s*\d+\s*$/', (string) $saved[ $tier ] ) ) {
				list( $lo, $hi ) = array_map( 'intval', explode( '-', $saved[ $tier ] ) );
				$ranges[ $tier ] = $lo . '-' . $hi;
			}
		}
		return $ranges;
	}
}
