/**
 * Historification onboarding wizard.
 *
 * A linear state machine: welcome → source → describe → confirm → style →
 * voice → guardrails → sample → reveal → done. On a brand-new site the
 * "Get started" click silently creates the free Historification account
 * (the backend mints the API key and the plugin stores it — the customer
 * never sees a key). Key entry exists only as a reconnect fallback when the
 * domain is already registered (e.g. reinstall). All AI work happens on the
 * backend through admin-ajax proxies; this file only renders and orchestrates.
 */
/* global HistorificationWizard, jQuery */
(function ($) {
	'use strict';

	var state = {
		step: 'welcome',
		mode: '',            // 'blog' | 'url' | 'fresh'
		needsProvision: false, // create the trial account on Get started
		tier: 'free',
		backend: null,       // wizard state from the API
		collected: null,     // ajax_collect result (blog mode)
		draft: null,         // draft-profile result
		profile: { brand_name: '', niche: '', target_audience: '', voice: '', guardrails: '' },
		refImages: [],
		carouselStyle: '',   // the final style recipe
		rejected: [],        // recipes the user rejected
		pickedRecipe: '',    // round-1 pick
		round: 1,
		rerollsLeft: 3,
		ttsVoice: 'onyx',
		voices: [],
		sampleSubject: '',
		styleSeed: '',
		topics: [],
		samplePostId: 0,
		sampleEditUrl: '',
		heroUrl: '',
		styleOptions: [],      // the 3 distinct {url,label,recipe} styles currently offered
		stylePicked: -1,       // index into styleOptions the user chose
		styleRejected: [],     // recipes rejected via "show different" (sent as exclude)
		samplesLeft: 5,        // free style generations remaining (backend, reinstall-proof)
		maxFreeSamples: 5,
		regPlan: 'free',       // plan chosen on the registration gate
		reg: {}                // identity fields captured on the gate
	};
	var checkoutPoll = null;   // interval handle while waiting for Stripe payment

	/** Pull the reinstall-proof counters the backend reports into local state. */
	function captureBackend(b) {
		if (!b) { return; }
		state.tier = b.tier || state.tier;
		state.rerollsLeft = b.rerolls_left != null ? b.rerolls_left : state.rerollsLeft;
		if (b.free_samples_left != null) { state.samplesLeft = b.free_samples_left; }
		if (b.max_free_samples != null) { state.maxFreeSamples = b.max_free_samples; }
	}

	// The step order is tier-aware. Both tiers pick their image style from three
	// distinct, AI-generated options (and can refine the chosen one). On free the
	// chosen style preview IS the sample, so there is no separate 'sample' step;
	// paid goes on to generate the full article+carousel+video sample.
	// Registration (identity + terms + plan) is the LAST step before done, so
	// people experience the wizard and see their sample before signing up.
	var ORDER_FREE = ['welcome', 'source', 'describe', 'confirm', 'voice', 'guardrails', 'style', 'reveal', 'register', 'done'];
	var ORDER_PAID = ['welcome', 'source', 'describe', 'confirm', 'voice', 'guardrails', 'style', 'sample', 'reveal', 'register', 'done'];
	function ORDER() { return state.tier === 'free' ? ORDER_FREE : ORDER_PAID; }
	function nextStep(step) { var o = ORDER(); var i = o.indexOf(step); return i >= 0 && i < o.length - 1 ? o[i + 1] : step; }

	function ajax(action, data) {
		return $.post(HistorificationWizard.ajaxUrl, $.extend({ action: action, nonce: HistorificationWizard.nonce }, data || {}));
	}

	function esc(s) {
		return $('<i/>').text(s == null ? '' : String(s)).html();
	}

	function root() { return $('#hsf-wizard-root'); }

	function setProgress() {
		var o = ORDER();
		var idx = o.indexOf(state.step);
		var dots = '';
		for (var i = 0; i < o.length; i++) {
			dots += '<span class="hsf-dot' + (i <= idx ? ' on' : '') + '"></span>';
		}
		$('#hsf-wizard-progress').html(dots);
	}

	function go(step) {
		state.step = step;
		setProgress();
		updateBack();
		render[step]();
	}

	// The header Back button: visible on every real step except the first
	// (welcome) and the final (done). It re-enters the previous step, which
	// re-renders from the state we already hold — nothing is lost.
	function updateBack() {
		var i = ORDER().indexOf(state.step);
		var canBack = i > 0 && state.step !== 'done';
		$('#hsf-wizard-back').prop('hidden', !canBack);
	}

	function goBack() {
		var o = ORDER();
		var i = o.indexOf(state.step);
		if (i > 0) { go(o[i - 1]); }
	}

	function errBox(msg) {
		return '<div class="hsf-error">' + esc(msg) + '</div>';
	}

	// Reusable collapsible "questions & reassurance" panel, so every step can tell
	// the user they're doing the right thing. `faqs` is an array of [question,
	// answerHtml]; the answer may contain simple HTML (e.g. <strong>).
	function faqItem(q, a) {
		return '<details class="hsf-faq"><summary>' + esc(q) + '</summary><p>' + a + '</p></details>';
	}
	function faqPanel(label, faqs, intro) {
		return '<details class="hsf-help"><summary>' + esc(label) + '</summary>' +
			(intro ? '<p class="hsf-muted">' + intro + '</p>' : '') +
			faqs.map(function (f) { return faqItem(f[0], f[1]); }).join('') +
			'</details>';
	}

	function busy(html) {
		root().html('<div class="hsf-step hsf-center"><div class="hsf-spinner"></div><p class="hsf-muted">' + html + '</p></div>');
	}

	/** Poll a backend job until it settles. onTick(status, progress). */
	function pollJob(jobId, onDone, onFail, onTick) {
		var t = setInterval(function () {
			ajax('historification_wizard_poll', { job_id: jobId }).done(function (res) {
				if (!res.success) { clearInterval(t); onFail((res.data && res.data.message) || 'Polling failed'); return; }
				var job = res.data;
				if (onTick) { onTick(job.status || '', job.progress || 0); }
				if (job.status === 'succeeded') { clearInterval(t); onDone(job.result || {}); }
				else if (job.status === 'failed') { clearInterval(t); onFail(job.error_message || job.error_code || 'Generation failed'); }
			}).fail(function () { /* transient — keep polling */ });
		}, 4000);
	}

	var render = {};

	function refreshBackendState(then) {
		ajax('historification_wizard_state').done(function (s) {
			if (s.success && s.data && s.data.backend) { captureBackend(s.data.backend); }
			then();
		}).fail(then);
	}

	// --- Registration gate: plan + identity + terms (before anything else) ----
	render.register = function () {
		var plans = HistorificationWizard.plans || [];
		var planCards = plans.map(function (p) {
			return '<div class="hsf-plan' + (p.id === state.regPlan ? ' sel' : '') + '" data-plan="' + esc(p.id) + '">' +
				'<div class="hsf-plan-name">' + esc(p.name) + '</div>' +
				'<div class="hsf-plan-price">' + esc(p.price) + '<span>' + esc(p.per) + '</span></div>' +
				'<div class="hsf-plan-blurb">' + esc(p.blurb) + '</div>' +
				'<span class="hsf-plan-check">✓</span></div>';
		}).join('');
		var r = state.reg;
		root().html(
			'<div class="hsf-step">' +
			'<h1>Last step — create your account</h1>' +
			'<p class="hsf-lead">Love your setup? Pick a plan and tell us who you are to finish. Free needs no card; paid plans check out securely with Stripe.</p>' +
			'<div class="hsf-plans">' + planCards + '</div>' +
			'<div class="hsf-reg-fields">' +
			'<label>Your name<input type="text" id="hsf-reg-name" value="' + esc(r.name || '') + '" placeholder="Jane Doe"></label>' +
			'<label>Email<input type="email" id="hsf-reg-email" value="' + esc(r.email || HistorificationWizard.adminEmail || '') + '" placeholder="you@example.com"></label>' +
			'<label>Business / publication<input type="text" id="hsf-reg-business" value="' + esc(r.business || HistorificationWizard.siteName || '') + '"></label>' +
			'<label>Country of operation<input type="text" id="hsf-reg-country" value="' + esc(r.country || '') + '" placeholder="United Kingdom"></label>' +
			'</div>' +
			'<label class="hsf-tos"><input type="checkbox" id="hsf-reg-tos"' + (r.tos ? ' checked' : '') + '> I agree to the ' +
				'<a href="' + esc(HistorificationWizard.termsUrl) + '" target="_blank" rel="noopener">Terms &amp; Conditions</a> and ' +
				'<a href="' + esc(HistorificationWizard.privacyUrl) + '" target="_blank" rel="noopener">Privacy Policy</a>.</label>' +
			'<p><button class="button button-primary button-hero" id="hsf-reg-go"></button></p>' +
			'<div id="hsf-reg-err"></div>' +
			faqPanel('Questions before you finish', [
				['Is the Free plan really free?', 'Yes — no card needed. Design your style, see a sample, and publish up to 5 articles a month. Upgrade anytime.'],
				['Why do you need my details?', 'So we know who our customers are and can support you properly. Your details are private and never shared.'],
				['What am I agreeing to?', 'Our <a href="' + esc(HistorificationWizard.termsUrl) + '" target="_blank" rel="noopener">Terms &amp; Conditions</a> — how the service works, billing, and your content rights. We record the date you accept.'],
				['Can I change plans later?', 'Yes — from Settings, anytime. Upgrading from Free starts right away (you pay a part-month amount, then the full price on the 1st). Switching between paid plans, or downgrading, takes effect from the 1st of the following month.']
			]) +
			'</div>'
		);
		updateRegButton();
		$('.hsf-plan').on('click', function () {
			state.regPlan = $(this).data('plan');
			$('.hsf-plan').removeClass('sel');
			$(this).addClass('sel');
			updateRegButton();
		});
		$('#hsf-reg-go').on('click', submitRegistration);
	};

	function updateRegButton() {
		var paid = state.regPlan === 'starter' || state.regPlan === 'pro';
		$('#hsf-reg-go').text(paid ? 'Continue to payment →' : 'Finish — start free →');
	}

	function collectReg() {
		state.reg = {
			name: ($('#hsf-reg-name').val() || '').trim(),
			email: ($('#hsf-reg-email').val() || '').trim(),
			business: ($('#hsf-reg-business').val() || '').trim(),
			country: ($('#hsf-reg-country').val() || '').trim(),
			tos: $('#hsf-reg-tos').is(':checked')
		};
		return state.reg;
	}

	function submitRegistration() {
		var f = collectReg();
		$('#hsf-reg-err').empty();
		if (!f.name || !f.email) { $('#hsf-reg-err').html(errBox('Please enter your name and email.')); return; }
		if (!f.tos) { $('#hsf-reg-err').html(errBox('Please accept the Terms & Conditions to continue.')); return; }
		var $b = $('#hsf-reg-go').prop('disabled', true).text('Working…');
		function reset() { $b.prop('disabled', false); updateRegButton(); }
		ajax('historification_wizard_complete', {
			plan: state.regPlan, name: f.name, email: f.email,
			business_name: f.business, country: f.country, tos_accepted: 1
		}).done(function (res) {
			if (!res.success) {
				var code = res.data && res.data.code;
				if (code === 'price_not_configured') {
					$('#hsf-reg-err').html(errBox('Paid plans are being finalised — please choose Free for now, or contact us and we’ll set up billing.'));
				} else {
					$('#hsf-reg-err').html(errBox((res.data && res.data.message) || 'Could not save your registration.'));
				}
				reset();
				return;
			}
			if (res.data && res.data.paid && res.data.checkout_url) {
				try { window.open(res.data.checkout_url, '_blank'); } catch (e) { /* popup blocked — link shown on wait screen */ }
				renderCheckoutWaiting(res.data.checkout_url);
				return;
			}
			state.tier = (res.data && res.data.tier) || 'free';
			go('done');
		}).fail(function () {
			$('#hsf-reg-err').html(errBox('Couldn’t reach the server. Please try again.'));
			reset();
		});
	}

	function renderCheckoutWaiting(url) {
		root().html(
			'<div class="hsf-step hsf-center">' +
			'<h2>Complete your payment</h2>' +
			'<div class="hsf-spinner"></div>' +
			'<p class="hsf-lead">We’ve opened secure Stripe checkout in a new tab. Finish paying there and this page continues automatically.</p>' +
			'<p class="hsf-muted">Nothing happened? <a href="' + esc(url) + '" target="_blank" rel="noopener">Reopen checkout</a> · <a href="#" id="hsf-reg-back">Back to plans</a></p>' +
			'</div>'
		);
		$('#hsf-reg-back').on('click', function (e) { e.preventDefault(); if (checkoutPoll) { clearInterval(checkoutPoll); } go('register'); });
		if (checkoutPoll) { clearInterval(checkoutPoll); }
		var tries = 0;
		checkoutPoll = setInterval(function () {
			if (++tries > 150) { clearInterval(checkoutPoll); return; }   // ~10 minutes then give up
			ajax('historification_wizard_poll_checkout').done(function (res) {
				if (res.success && res.data && res.data.connected) {
					clearInterval(checkoutPoll);
					state.tier = res.data.tier || 'starter';
					refreshBackendState(function () { go('done'); });
				}
			});
		}, 4000);
	}

	// --- Reconnect (fallback only: this domain already has an account) -------
	render.reconnect = function (message) {
		$('#hsf-wizard-progress').empty();
		$('#hsf-wizard-back').prop('hidden', true);
		root().html(
			'<div class="hsf-step hsf-center">' +
			'<h1>' + esc('Welcome back') + '</h1>' +
			'<p class="hsf-lead">' + esc(message || 'This site already has a Historification account. Paste its API key to reconnect.') + '</p>' +
			'<p><input type="text" id="hsf-key" class="hsf-key-input" placeholder="hsf_…" autocomplete="off" spellcheck="false"></p>' +
			'<p><button class="button button-primary button-hero" id="hsf-connect">Reconnect</button></p>' +
			'<p class="hsf-muted">Can’t find your key? <a href="https://historification.net" target="_blank" rel="noopener">Contact support</a> and we’ll recover your account.</p>' +
			'<div id="hsf-connect-err"></div>' +
			'</div>'
		);
		$('#hsf-key').trigger('focus').on('keydown', function (e) {
			if (e.which === 13) { e.preventDefault(); doConnect(); }
		});
		$('#hsf-connect').on('click', doConnect);
	};

	function doConnect() {
		var key = ($('#hsf-key').val() || '').trim();
		$('#hsf-connect-err').empty();
		if (!key) { $('#hsf-connect-err').html(errBox('Please paste your API key.')); $('#hsf-key').trigger('focus'); return; }
		var $btn = $('#hsf-connect').prop('disabled', true).text('Connecting…');
		ajax('historification_wizard_connect', { api_key: key }).done(function (res) {
			if (!res.success) {
				$('#hsf-connect-err').html(errBox((res.data && res.data.message) || 'That key didn’t work.'));
				$btn.prop('disabled', false).text('Reconnect');
				return;
			}
			state.tier = (res.data && res.data.tier) || 'free';
			refreshBackendState(function () { go('welcome'); });
		}).fail(function () {
			$('#hsf-connect-err').html(errBox('Couldn’t reach the server. Please try again.'));
			$btn.prop('disabled', false).text('Reconnect');
		});
	}

	// --- Welcome -------------------------------------------------------------
	render.welcome = function () {
		root().html(
			'<div class="hsf-step hsf-center">' +
			'<h1>' + esc('Let’s design your daily content') + '</h1>' +
			'<p class="hsf-lead">Answer a few quick questions and we’ll show you a real sample — an article, images in <em>your</em> style, and a narrated video — before you publish anything.</p>' +
			'<p><button class="button button-primary button-hero" id="hsf-start">Get started</button></p>' +
			'<p class="hsf-consent description">By clicking “Get started”, a free workspace is created for this site on the Historification service, and your site’s public details (title, tagline, pages and recent posts) are sent to it to draft your profile. ' +
				'<a href="' + esc(HistorificationWizard.termsUrl) + '" target="_blank" rel="noopener">Terms</a> · ' +
				'<a href="' + esc(HistorificationWizard.privacyUrl) + '" target="_blank" rel="noopener">Privacy</a></p>' +
			faqPanel('New here? A few things to put your mind at ease', [
				['Is this free?', 'Yes. Creating your account and everything in this setup is <strong>free</strong>, and you’ll see a real sample before paying anything. Paid plans later unlock the full daily pipeline (article + carousel + narrated video, published automatically).'],
				['Will it publish anything without me?', '<strong>No.</strong> Nothing goes live during setup — you’re only <em>designing</em> your content. Publishing happens later, on a schedule you control, and you can review drafts first.'],
				['What do I need to have ready?', 'Nothing. We read your site (or a short description) and draft everything for you — you just tweak what you like.'],
				['How long does this take?', 'A few minutes. You can go <strong>back a step</strong> anytime with the Back button, and nothing is lost.'],
				['Can I change my answers later?', 'Yes — everything you choose here (your topic, voice, image style, rules) stays fully editable in <strong>Settings</strong> whenever you want.']
			]) +
			'</div>'
		);
		$('#hsf-start').on('click', function () {
			if (state.needsProvision) { doProvision(); } else { go('source'); }
		});
	};

	// Silently create the trial account so the wizard can generate samples. The
	// customer gives their details + accepts terms + picks a plan at the END.
	function doProvision() {
		busy('Setting up your workspace…');
		ajax('historification_wizard_register').done(function (res) {
			if (!res.success) {
				var code = res.data && res.data.code;
				if (code === 'site_unreachable' || code === 'challenge_mismatch' || code === 'domain_registered') { render.reconnect((res.data && res.data.message) || ''); return; }
				provisionFailed((res.data && res.data.message) || 'Could not start. Please try again.');
				return;
			}
			state.needsProvision = false;
			state.tier = (res.data && res.data.tier) || 'free';
			refreshBackendState(function () { go('source'); });
		}).fail(function () { provisionFailed('Couldn’t reach the server. Please try again.'); });
	}

	function provisionFailed(msg) {
		root().html('<div class="hsf-step hsf-center">' + errBox(msg) +
			'<p><button class="button button-primary" id="hsf-retry">Try again</button></p></div>');
		$('#hsf-retry').on('click', doProvision);
	}

	// --- Source --------------------------------------------------------------

	/** Inline SVG mock: the same lighthouse in three very different styles, so
	 * "style" stops being an abstract word. Pure vectors — nothing to load. */
	function styleExampleSvg(kind) {
		var defs = {
			watercolor:
				'<svg viewBox="0 0 160 110" xmlns="http://www.w3.org/2000/svg">' +
				'<rect width="160" height="110" fill="#f6efe3"/>' +
				'<ellipse cx="55" cy="30" rx="48" ry="22" fill="#d9c9a8" opacity=".55"/>' +
				'<ellipse cx="115" cy="24" rx="40" ry="18" fill="#c9d6cf" opacity=".5"/>' +
				'<ellipse cx="80" cy="96" rx="85" ry="22" fill="#9fb8b0" opacity=".55"/>' +
				'<ellipse cx="40" cy="100" rx="60" ry="14" fill="#7e9d94" opacity=".4"/>' +
				'<path d="M76 34 L84 34 L88 84 L72 84 Z" fill="#b0655a" opacity=".8"/>' +
				'<rect x="73" y="26" width="14" height="9" rx="2" fill="#5d5348" opacity=".85"/>' +
				'<rect x="70" y="45" width="20" height="5" fill="#f6efe3" opacity=".7"/>' +
				'<rect x="69" y="60" width="22" height="5" fill="#f6efe3" opacity=".7"/>' +
				'</svg>',
			graphic:
				'<svg viewBox="0 0 160 110" xmlns="http://www.w3.org/2000/svg">' +
				'<rect width="160" height="110" fill="#1d3557"/>' +
				'<circle cx="122" cy="26" r="16" fill="#ffb703"/>' +
				'<g stroke="#ffb703" stroke-width="4"><line x1="122" y1="2" x2="122" y2="8"/><line x1="146" y1="26" x2="152" y2="26"/><line x1="139" y1="9" x2="143" y2="5"/></g>' +
				'<rect y="82" width="160" height="28" fill="#2a9d8f"/>' +
				'<path d="M72 30 L88 30 L94 82 L66 82 Z" fill="#e63946"/>' +
				'<rect x="66" y="44" width="26" height="8" fill="#f1faee"/>' +
				'<rect x="64" y="62" width="30" height="8" fill="#f1faee"/>' +
				'<rect x="70" y="20" width="20" height="10" rx="2" fill="#f1faee"/>' +
				'</svg>',
			cinematic:
				'<svg viewBox="0 0 160 110" xmlns="http://www.w3.org/2000/svg">' +
				'<defs><linearGradient id="hsfsky" x1="0" y1="0" x2="0" y2="1">' +
				'<stop offset="0" stop-color="#1a1423"/><stop offset=".6" stop-color="#6f3d2e"/><stop offset="1" stop-color="#e8985a"/></linearGradient>' +
				'<radialGradient id="hsfglow" cx=".5" cy=".45" r=".5">' +
				'<stop offset="0" stop-color="#ffd9a0" stop-opacity=".9"/><stop offset="1" stop-color="#ffd9a0" stop-opacity="0"/></radialGradient></defs>' +
				'<rect width="160" height="110" fill="url(#hsfsky)"/>' +
				'<circle cx="80" cy="50" r="34" fill="url(#hsfglow)"/>' +
				'<rect y="92" width="160" height="18" fill="#0d0a12"/>' +
				'<path d="M76 40 L84 40 L88 92 L72 92 Z" fill="#0d0a12"/>' +
				'<rect x="73" y="32" width="14" height="9" rx="2" fill="#0d0a12"/>' +
				'<circle cx="80" cy="36" r="3" fill="#ffd9a0"/>' +
				'</svg>'
		};
		return defs[kind] || '';
	}

	function styleHelpHtml() {
		var examples = [
			{ kind: 'watercolor', name: 'Vintage watercolor',
				images: '“Soft hand-painted washes, muted heritage palette, aged-paper texture.”',
				words: 'Warm, nostalgic storyteller — “The keeper’s logbook ends mid-sentence on the night of the great storm…”' },
			{ kind: 'graphic', name: 'Bold & graphic',
				images: '“Flat shapes, vivid poster colors, clean modern illustration.”',
				words: 'Punchy and direct — “Three storms. One tower. Zero surrenders. Here’s how it survived.”' },
			{ kind: 'cinematic', name: 'Cinematic realism',
				images: '“Photo-real golden-hour light, deep shadows, dramatic atmosphere.”',
				words: 'Vivid and immersive — “At dusk the lamp flickers on, just as it has every night since 1847.”' }
		];
		var cards = examples.map(function (x) {
			return '<div class="hsf-style-ex">' + styleExampleSvg(x.kind) +
				'<h4>' + esc(x.name) + '</h4>' +
				'<p><strong>Images:</strong> ' + esc(x.images) + '</p>' +
				'<p><strong>Words:</strong> ' + esc(x.words) + '</p></div>';
		}).join('');
		function faq(q, a) {
			return '<details class="hsf-faq"><summary>' + esc(q) + '</summary><p>' + a + '</p></details>';
		}
		return '<details class="hsf-style-help"><summary>🎨 What does “style” mean? See examples &amp; FAQ</summary>' +
			'<p class="hsf-muted">Your style is the <strong>personality of everything we create for you</strong>: the look of your images and the voice of your articles. Here’s the <em>same lighthouse story</em> in three different styles:</p>' +
			'<div class="hsf-style-exs">' + cards + '</div>' +
			faq('What exactly does my style control?',
				'Two things, kept consistent everywhere: <strong>how your images look</strong> (colors, mood, art technique — used for every carousel and video frame) and <strong>how your articles sound</strong> (tone, vocabulary, who they’re written for).') +
			faq('What if I don’t like what it picks?',
				'Nothing is locked in here. In the next steps you’ll <strong>see real previews and choose</strong> — and you can ask for different options, or fine-tune everything later in Settings.') +
			faq('Will this change my existing posts?',
				'No. Your style only shapes <strong>new content Historification creates</strong>. Nothing you’ve already published is touched.') +
			faq('Which option should I pick?',
				'<strong>This blog</strong> if you already have posts you like — we’ll match them. <strong>Another site or brand</strong> if some other website has the feel you want. <strong>Start fresh</strong> if you’d rather build a look from scratch.') +
			'</details>';
	}

	render.source = function () {
		var hasPosts = state.collected === null ? true : state.collected.post_count > 0;
		root().html(
			'<div class="hsf-step">' +
			'<h2>Where should we learn your style from?</h2>' +
			'<p class="hsf-muted">Your <strong>style</strong> is how your images look and how your articles sound — one consistent identity for everything we create. Pick where we should learn it from.</p>' +
			'<div class="hsf-cards">' +
			'<div class="hsf-card" data-mode="blog"><h3>📰 This blog</h3><p>We’ll read your existing posts, images and logo, and draft everything for you.</p></div>' +
			'<div class="hsf-card" data-mode="url"><h3>🌐 Another site or brand</h3><p>Point us at a website you love (yours or a reference) and optionally a logo.</p></div>' +
			'<div class="hsf-card" data-mode="fresh"><h3>✨ Start fresh</h3><p>New blog, blank canvas — we’ll build your Historification style from scratch.</p></div>' +
			'</div>' +
			'<div id="hsf-source-extra"></div>' +
			styleHelpHtml() +
			'</div>'
		);
		$('.hsf-card').on('click', function () {
			var mode = $(this).data('mode');
			$('.hsf-card').removeClass('sel');
			$(this).addClass('sel');
			state.mode = mode;
			if (mode === 'url') {
				$('#hsf-source-extra').html(
					'<p><label>Website address<br><input type="url" id="hsf-ref-url" class="regular-text" placeholder="https://example.com"></label></p>' +
					'<p><button class="button button-primary" id="hsf-source-go">Analyse it</button></p>'
				);
				$('#hsf-source-go').on('click', startUrl);
			} else if (mode === 'blog') {
				startBlog();
			} else {
				$('#hsf-source-extra').html(
					'<p class="hsf-muted">We’ll build your style from scratch — ready?</p>' +
					'<p><label>One sentence on what it’s about <span class="hsf-muted">(optional)</span><br><input type="text" id="hsf-seed" class="regular-text" placeholder="e.g. vintage maps and the stories behind them"></label></p>' +
					'<p><button class="button button-primary" id="hsf-source-go">Continue</button></p>'
				);
				$('#hsf-source-go').on('click', function () { state.seed = $('#hsf-seed').val(); go('describe'); });
			}
		});
	};

	function startBlog() {
		busy('Reading your blog — posts, images, logo…');
		ajax('historification_wizard_collect').done(function (res) {
			if (!res.success) { go('source'); return; }
			state.collected = res.data;
			state.refImages = res.data.image_urls || [];
			if (!res.data.post_count) { state.mode = 'fresh'; go('describe'); return; }
			busy('Drafting your profile from what we found…');
			ajax('historification_wizard_draft', {
				mode: 'text', text: res.data.source_text, logo_b64: res.data.logo_b64
			}).done(function (r2) {
				if (r2.success) { applyDraft(r2.data); }
				go('describe');
			}).fail(function () { go('describe'); });
		}).fail(function () { go('source'); });
	}

	function startUrl() {
		var url = $('#hsf-ref-url').val();
		if (!url) { return; }
		busy('Reading that site…');
		ajax('historification_wizard_draft', { mode: 'url', url: url }).done(function (res) {
			if (res.success) { applyDraft(res.data); }
			go('describe');
		}).fail(function () { go('describe'); });
	}

	function applyDraft(d) {
		state.draft = d;
		state.profile.brand_name = d.brand_name || state.profile.brand_name;
		state.profile.niche = d.niche || '';
		state.profile.target_audience = d.target_audience || '';
		state.profile.voice = d.voice || '';
		state.profile.guardrails = d.guardrails || '';
		state.styleSeed = d.style_seed || '';
		// The image style is set automatically from the drafted suggestion —
		// no wizard step. Fine-tune later in Settings if desired.
		state.carouselStyle = d.style_seed || '';
		state.sampleSubject = d.sample_subject || '';
		state.topics = d.suggested_topics || [];
		state.ttsVoice = d.voice_suggestion || 'onyx';
	}

	// --- Describe ------------------------------------------------------------
	render.describe = function () {
		var prefill = state.draft ? state.draft.draft : '';
		var intro = state.draft
			? 'We drafted this from what we read — <strong>make it yours</strong>. Edit anything.'
			: 'Describe your publication in your own words.';
		root().html(
			'<div class="hsf-step">' +
			'<h2>Tell us about your publication</h2>' +
			'<p class="hsf-muted">' + intro + '</p>' +
			'<textarea id="hsf-describe" rows="8" class="large-text" placeholder="What is your site about? What slice of history should the content draw from? Who reads it, and how should it sound?">' + esc(prefill) + '</textarea>' +
			'<p class="hsf-hint">Great descriptions cover: <em>what it is · the historical angle · the audience · the tone</em></p>' +
			'<p>' +
			(state.draft ? '<button class="button" id="hsf-redraft">Regenerate draft</button> ' : '') +
			'<button class="button button-primary" id="hsf-describe-next">Continue</button>' +
			'</p><div id="hsf-describe-err"></div>' +
			faqPanel('Not sure what to write?', [
				['What if I don’t know what to say?', 'We’ve drafted a starting point from your site — just edit it, or keep it as-is. There are no wrong answers, and you can refine everything later.'],
				['How much detail should I add?', 'A few sentences is plenty: <strong>what it’s about</strong>, the historical angle, <strong>who reads it</strong>, and the tone you want.'],
				['Can I change this later?', 'Yes — your description shapes future content, and it stays editable in Settings anytime.']
			]) +
			'</div>'
		);
		$('#hsf-redraft').on('click', function () {
			if (state.mode === 'blog') { startBlog(); } else { go('source'); }
		});
		$('#hsf-describe-next').on('click', function () {
			var text = $('#hsf-describe').val().trim();
			if (text.length < 20) {
				$('#hsf-describe-err').html(errBox('Write at least a sentence or two so we can understand your publication.'));
				return;
			}
			// Unchanged draft → reuse its parsed fields; edited → re-parse.
			if (state.draft && text === state.draft.draft) { go('confirm'); return; }
			busy('Understanding your description…');
			ajax('historification_wizard_draft', { mode: 'text', text: text }).done(function (res) {
				if (res.success) { applyDraft(res.data); state.draft.draft = text; }
				go('confirm');
			}).fail(function () { go('confirm'); });
		});
	};

	// --- Confirm -------------------------------------------------------------
	render.confirm = function () {
		function field(label, key, val) {
			return '<p><label>' + label + '<br><input type="text" data-k="' + key + '" class="large-text hsf-confirm-f" value="' + esc(val) + '"></label></p>';
		}
		root().html(
			'<div class="hsf-step">' +
			'<h2>Did we get this right?</h2>' +
			'<p class="hsf-muted">Fix anything that’s off — these guide every article, image and video.</p>' +
			field('Brand / publication name', 'brand_name', state.profile.brand_name) +
			field('Niche (subject + historical angle)', 'niche', state.profile.niche) +
			field('Audience', 'target_audience', state.profile.target_audience) +
			field('Voice & tone', 'voice', state.profile.voice) +
			'<p><button class="button button-primary" id="hsf-confirm-next">Looks right</button></p>' +
			faqPanel('Why does this matter?', [
				['What are these fields for?', 'These few facts steer <strong>every article, image and video</strong> we create, so they sound like you and stay on-topic. Fixing anything that’s off here pays off everywhere.'],
				['What if it’s not quite right?', 'Just type over anything — a name, the audience, the tone. You don’t need to be precise; a rough steer is enough.'],
				['Can I change it later?', 'Yes, anytime in Settings — nothing here is locked in.']
			]) +
			'</div>'
		);
		$('#hsf-confirm-next').on('click', function () {
			$('.hsf-confirm-f').each(function () { state.profile[$(this).data('k')] = $(this).val(); });
			go('voice');
		});
	};

	// --- Voice ---------------------------------------------------------------
	render.voice = function () {
		busy('Loading narrator voices…');
		ajax('historification_wizard_voices').done(function (res) {
			if (!res.success) { go('guardrails'); return; }
			state.voices = res.data.voices || [];
			var cards = state.voices.map(function (v) {
				var sel = v.id === state.ttsVoice ? ' sel' : '';
				return '<div class="hsf-voice' + sel + '" data-id="' + esc(v.id) + '">' +
					'<h3>' + esc(v.label) + '</h3>' +
					'<button class="button hsf-voice-play" data-url="' + esc(v.sample_url) + '">▶ Play</button>' +
					'</div>';
			}).join('');
			root().html(
				'<div class="hsf-step">' +
				'<h2>Choose your narrator</h2>' +
				'<p class="hsf-muted">This voice reads your videos aloud. We’ve pre-selected one that fits your tone.</p>' +
				'<div class="hsf-voices">' + cards + '</div>' +
				'<p><button class="button button-primary" id="hsf-voice-next">Continue</button></p>' +
				faqPanel('Questions about the narrator', [
					['Do I have to make videos?', '<strong>No.</strong> The narrator voice only matters if you choose to publish narrated videos. Pick one now to be ready — you can change it, or turn videos off entirely, later in Settings.'],
					['Can I change the voice later?', 'Yes — swap it anytime. This is just a starting choice we matched to your tone.']
				]) +
				'</div>'
			);
			var audio = new Audio();
			$('.hsf-voice-play').on('click', function (e) {
				e.stopPropagation();
				audio.src = $(this).data('url');
				audio.play();
			});
			$('.hsf-voice').on('click', function () {
				$('.hsf-voice').removeClass('sel');
				$(this).addClass('sel');
				state.ttsVoice = $(this).data('id');
			});
			$('#hsf-voice-next').on('click', function () { go('guardrails'); });
		}).fail(function () { go('guardrails'); });
	};

	// --- Guardrails ----------------------------------------------------------
	render.guardrails = function () {
		var chips = ['Family-friendly', 'Avoid politics', 'Avoid religion', 'Always cite dates', 'No competitor mentions', 'British spelling'];
		var current = state.profile.guardrails || '';
		root().html(
			'<div class="hsf-step">' +
			'<h2>Any ground rules? <span class="hsf-muted">(optional)</span></h2>' +
			'<div class="hsf-chips">' + chips.map(function (c) {
				return '<span class="hsf-chip">' + esc(c) + '</span>';
			}).join('') + '</div>' +
			'<p><textarea id="hsf-guardrails" rows="3" class="large-text" placeholder="Anything to always avoid or always include…">' + esc(current) + '</textarea></p>' +
			'<p><button class="button button-primary" id="hsf-guard-next">Continue</button> ' +
			'<button class="button" id="hsf-guard-skip">Skip</button></p>' +
			faqPanel('What are ground rules?', [
				['What should I put here?', 'Anything to <strong>always avoid or always include</strong> — e.g. steer clear of politics, keep it family-friendly, or always cite dates. Tap a suggestion above or write your own.'],
				['Do I need any?', 'No — this is optional. If nothing comes to mind, just <strong>Skip</strong>; you can add rules later in Settings.']
			]) +
			'</div>'
		);
		$('.hsf-chip').on('click', function () {
			$(this).toggleClass('sel');
			var picked = $('.hsf-chip.sel').map(function () { return $(this).text(); }).get();
			var free = $('#hsf-guardrails').val().split('\n').filter(function (l) { return chips.indexOf(l) === -1; });
			$('#hsf-guardrails').val(picked.concat(free.filter(Boolean)).join('\n'));
		});
		$('#hsf-guard-next').on('click', function () {
			state.profile.guardrails = $('#hsf-guardrails').val();
			go('style');
		});
		$('#hsf-guard-skip').on('click', function () { go('style'); });
	};

	// --- Style: 3 distinct looks → pick → refine -----------------------------
	// [label, sentence]. Each is a one-shot toggle: on = blue + the sentence is
	// appended to the prompt; off = removed. See the toggle handler below.
	var ADJUST_CHIPS = [
		['More vintage', 'Lean more vintage and aged.'],
		['More modern', 'Lean more modern, clean and contemporary.'],
		['More realistic', 'Make it more photorealistic.'],
		['More illustrated', 'Make it more illustrated and painterly.'],
		['Warmer tones', 'Use warmer tones.'],
		['Cooler tones', 'Use cooler tones.'],
		['More colours', 'Use a richer, more colourful palette.'],
		['More muted', 'Use a more muted, subtle palette.'],
		['Brighter', 'Make it brighter with higher contrast.'],
		['Moodier', 'Make it darker and more moody.'],
		['More detailed', 'Add more intricate detail.'],
		['More minimal', 'Make it more minimal and uncluttered.']
	];

	render.style = function () {
		if (state.styleOptions.length) { renderStylePicker(); return; }
		// Save the profile first so the engine tailors the styles to this blog.
		busy('Saving your details…');
		ajax('historification_wizard_save', $.extend({}, state.profile, {
			carousel_style: state.carouselStyle, tts_voice: state.ttsVoice
		})).always(function () { runStyleTrio(); });
	};

	function runStyleTrio() {
		busy('Designing three looks for your blog… <span id="hsf-busy-pct"></span>');
		ajax('historification_wizard_samples', {
			niche: state.profile.niche,
			style_seed: state.styleSeed,
			subject: state.sampleSubject,
			exclude: state.styleRejected
		}).done(function (res) {
			if (!res.success) { return styleGenFailed(res.data); }
			pollJob(res.data.job_id, function (result) {
				state.styleOptions = (result.samples || []).map(function (s) {
					return { url: s.url, label: s.label, recipe: s.recipe };
				});
				state.stylePicked = -1;
				if (state.samplesLeft > 0) { state.samplesLeft -= 1; }
				renderStylePicker();
			}, function (msg) { styleGenFailed({ message: msg }); },
			function (status, p) { $('#hsf-busy-pct').text(Math.round(p * 100) + '%'); });
		}).fail(function () { styleGenFailed({ message: 'Could not start.' }); });
	}

	function runRefine(recipe) {
		busy('Rendering your tweak… <span id="hsf-busy-pct"></span>');
		ajax('historification_wizard_samples', {
			hero: 1, picked_recipe: recipe,
			niche: state.profile.niche, subject: state.sampleSubject
		}).done(function (res) {
			if (!res.success) { return styleGenFailed(res.data); }
			pollJob(res.data.job_id, function (result) {
				var s = (result.samples || [])[0];
				if (s && s.url && state.stylePicked >= 0) {
					var lbl = state.styleOptions[state.stylePicked].label;
					state.styleOptions[state.stylePicked] = { url: s.url, label: lbl, recipe: recipe };
				}
				if (state.samplesLeft > 0) { state.samplesLeft -= 1; }
				renderStylePicker();
			}, function (msg) { styleGenFailed({ message: msg }); },
			function (status, p) { $('#hsf-busy-pct').text(Math.round(p * 100) + '%'); });
		}).fail(function () { styleGenFailed({ message: 'Could not render.' }); });
	}

	function styleGenFailed(data) {
		if (data && data.code === 'free_samples_exhausted') { state.samplesLeft = 0; renderStylePicker(); return; }
		if (state.styleOptions.length) { renderStylePicker(); $('#hsf-style-err').html(errBox((data && data.message) || 'Could not generate.')); return; }
		root().html('<div class="hsf-step">' + errBox((data && data.message) || 'Could not design styles right now.') +
			'<p><button class="button" id="hsf-style-retry">Try again</button></p></div>');
		$('#hsf-style-retry').on('click', runStyleTrio);
	}

	function renderStylePicker() {
		var picked = state.stylePicked, left = state.samplesLeft;
		var cards = state.styleOptions.map(function (s, i) {
			return '<div class="hsf-sample' + (i === picked ? ' sel' : '') + '" data-i="' + i + '">' +
				'<img src="' + esc(s.url) + '" alt="">' +
				'<div class="hsf-sample-label">' + esc(s.label) + '</div>' +
				'<span class="hsf-sample-check">✓</span></div>';
		}).join('');

		var reroll = (left > 0)
			? '<button class="button" id="hsf-style-reroll">↻ Show me 3 different</button> <span class="hsf-muted hsf-left-note">' + left + ' of ' + state.maxFreeSamples + ' style previews left</span>'
			: '<span class="hsf-muted">You’ve used your free style previews — <a href="https://historification.net/pricing" target="_blank" rel="noopener">subscribe</a> to keep exploring.</span>';

		var refine = '';
		if (picked >= 0) {
			var recipe0 = state.styleOptions[picked].recipe || '';
			var chips = ADJUST_CHIPS.map(function (c) {
				var on = recipe0.indexOf(c[1]) !== -1 ? ' sel' : '';   // already applied → show active
				return '<span class="hsf-chip' + on + '" data-add="' + esc(c[1]) + '">' + esc(c[0]) + '</span>';
			}).join('');
			refine = '<div class="hsf-refine">' +
				'<h3>Fine-tune “' + esc(state.styleOptions[picked].label) + '”</h3>' +
				'<p class="hsf-muted">Tap an adjustment to add or remove it, or edit the description — then preview.</p>' +
				'<div class="hsf-chips">' + chips + '</div>' +
				'<textarea id="hsf-style-recipe" rows="4" class="large-text">' + esc(state.styleOptions[picked].recipe) + '</textarea>' +
				(left > 0 ? '<p><button class="button" id="hsf-style-refine">✨ Preview my tweaks</button></p>' : '') +
				'</div>';
		}

		var cont = (picked >= 0)
			? '<p class="hsf-center"><button class="button button-primary button-hero" id="hsf-style-use">Use this style &rarr;</button></p>'
			: '<p class="hsf-center hsf-muted">Tap a style above to choose it.</p>';

		root().html(
			'<div class="hsf-step">' +
			'<h2>Choose your image style</h2>' +
			'<p class="hsf-muted">Every image we make follows this look. Here are three, tuned to your blog — pick the closest, then fine-tune it.</p>' +
			'<div class="hsf-samples">' + cards + '</div>' +
			'<p class="hsf-center">' + reroll + '</p>' +
			'<div id="hsf-style-err"></div>' +
			refine + cont +
			faqPanel('Questions about your image style', [
				['Will this change my existing posts?', '<strong>No.</strong> Your style only shapes <em>new</em> images we create for you — nothing you’ve already published is touched.'],
				['What if none of the three feel right?', 'Tap <strong>“Show me 3 different”</strong> for a fresh set, or pick the closest and fine-tune its description until it’s right.'],
				['Can I change the style later?', 'Yes — your image style is fully editable in Settings whenever you like.']
			]) +
			'</div>'
		);
		$('.hsf-sample').on('click', function () {
			state.stylePicked = parseInt($(this).data('i'), 10);
			renderStylePicker();
		});
		$('#hsf-style-reroll').on('click', function () {
			state.styleOptions.forEach(function (s) { state.styleRejected.push(s.recipe); });
			state.styleOptions = [];
			state.stylePicked = -1;
			runStyleTrio();
		});
		// One-shot toggles: click adds the sentence (chip turns blue), click again
		// removes exactly that sentence. Never duplicates.
		$('.hsf-chip').on('click', function () {
			var $c = $(this), phrase = String($c.data('add')), ta = $('#hsf-style-recipe');
			var txt = ta.val() || '';
			if ($c.hasClass('sel')) {
				$c.removeClass('sel');
				txt = txt.split(phrase).join(' ');           // remove every copy, just in case
			} else {
				$c.addClass('sel');
				if (txt.indexOf(phrase) === -1) { txt = txt.trim() + ' ' + phrase; }
			}
			ta.val(txt.replace(/[ \t]+/g, ' ').trim());
		});
		$('#hsf-style-refine').on('click', function () {
			var recipe = ($('#hsf-style-recipe').val() || '').trim();
			if (recipe) { runRefine(recipe); }
		});
		$('#hsf-style-use').on('click', function () {
			var s = state.styleOptions[state.stylePicked];
			state.carouselStyle = (($('#hsf-style-recipe').val() || s.recipe) + '').trim();
			state.heroUrl = s.url;
			ajax('historification_wizard_save', $.extend({}, state.profile, {
				carousel_style: state.carouselStyle, tts_voice: state.ttsVoice
			})).always(function () { go(nextStep('style')); });
		});
	}

	// --- Sample (paid only): full article + carousel + video -----------------
	render.sample = function () {
		// Free never reaches this step — its chosen style preview is the sample.
		if (state.tier === 'free') { go('reveal'); return; }
		renderTopicPick();
	};

	// Paid tier: single topic → full pipeline (unchanged).
	function renderTopicPick() {
		var opts = (state.topics || []).map(function (t) {
			return '<option>' + esc(t) + '</option>';
		}).join('');
		root().html(
			'<div class="hsf-step">' +
			'<h2>Let’s create your first sample</h2>' +
			'<p class="hsf-muted">Pick a topic (or write your own) and watch it come to life in your style.</p>' +
			(opts ? '<p><select id="hsf-topic-sel" class="large-text">' + opts + '</select></p>' : '') +
			'<p><input type="text" id="hsf-topic" class="large-text" placeholder="Or type your own topic…" value="' + esc(state.topics[0] || '') + '"></p>' +
			'<p><button class="button button-primary button-hero" id="hsf-make">✨ Create my sample</button></p>' +
			'</div>'
		);
		$('#hsf-topic-sel').on('change', function () { $('#hsf-topic').val($(this).val()); });
		$('#hsf-make').on('click', function () {
			var topic = $('#hsf-topic').val().trim();
			if (!topic) { return; }
			runFullSample(topic);
		});
	}

	function stageList(active) {
		var stages = (state.tier === 'free')
			? [['hero', 'Your signature image']]
			: [['article', 'Writing your article'], ['carousel', 'Painting 10 images in your style'], ['video', 'Narrating your video']];
		return '<ul class="hsf-stages">' + stages.map(function (s) {
			var cls = s[0] === active ? 'on' : '';
			return '<li class="' + cls + '" data-stage="' + s[0] + '">' + esc(s[1]) + ' <span class="hsf-stage-pct"></span></li>';
		}).join('') + '</ul>';
	}

	function sampleWaitNote() {
		return '<div class="hsf-spinner"></div>' +
			'<p class="hsf-muted">⏳ This takes a few minutes — please keep this page open.</p>';
	}

	function runFullSample(topic) {
		root().html('<div class="hsf-step hsf-center"><h2>Creating your sample…</h2>' + sampleWaitNote() + stageList('article') + '<div id="hsf-sample-err"></div></div>');
		ajax('historification_wizard_sample_post', { topic: topic }).done(function (res) {
			if (!res.success) { $('#hsf-sample-err').html(errBox('Could not create the draft post.')); return; }
			state.samplePostId = res.data.post_id;
			state.sampleEditUrl = res.data.edit_url;
			// 1) Article (sync on the backend).
			$.post(HistorificationWizard.ajaxUrl, { action: 'historification_generate_article', nonce: HistorificationWizard.nonce, post_id: state.samplePostId, topic: topic })
				.done(function (r1) {
					if (!r1.success) { $('#hsf-sample-err').html(errBox((r1.data && r1.data.message) || 'Article generation failed.')); return; }
					markStage('carousel');
					// 2) Carousel (async job).
					$.post(HistorificationWizard.ajaxUrl, { action: 'historification_generate_carousel', nonce: HistorificationWizard.nonce, post_id: state.samplePostId })
						.done(function (r2) {
							if (!r2.success) { $('#hsf-sample-err').html(errBox((r2.data && r2.data.message) || 'Carousel failed to start.')); return; }
							pollPostJob(r2.data.job_id, 'carousel', function (carRes) {
								state.carouselImages = carRes.images || [];
								markStage('video');
								// 3) Narrated video (async job).
								$.post(HistorificationWizard.ajaxUrl, { action: 'historification_generate_video', nonce: HistorificationWizard.nonce, post_id: state.samplePostId })
									.done(function (r3) {
										if (!r3.success) { $('#hsf-sample-err').html(errBox((r3.data && r3.data.message) || 'Video failed to start.')); return; }
										pollPostJob(r3.data.job_id, 'narrated_video', function (vidRes) {
											state.videoUrl = vidRes.video_url || '';
											go('reveal');
										});
									});
							});
						});
				});
		});
	}

	function pollPostJob(jobId, kind, onDone) {
		var t = setInterval(function () {
			$.post(HistorificationWizard.ajaxUrl, { action: 'historification_poll_job', nonce: HistorificationWizard.nonce, post_id: state.samplePostId, job_id: jobId, kind: kind })
				.done(function (res) {
					if (!res.success) { clearInterval(t); $('#hsf-sample-err').html(errBox((res.data && res.data.message) || 'Polling failed.')); return; }
					var d = res.data;
					$('.hsf-stages li.on .hsf-stage-pct').text(Math.round((d.progress || 0) * 100) + '%');
					if (d.status === 'succeeded') { clearInterval(t); onDone(d); }
					else if (d.status === 'failed') { clearInterval(t); $('#hsf-sample-err').html(errBox(d.error_message || 'Generation failed.')); }
				});
		}, 5000);
	}

	function markStage(stage) {
		$('.hsf-stages li').removeClass('on');
		$('.hsf-stages li[data-stage="' + stage + '"]').addClass('on');
	}


	// --- Reveal --------------------------------------------------------------
	function trunc(s, n) { s = (s == null ? '' : String(s)).trim(); return s.length > n ? s.slice(0, n - 1).trim() + '…' : s; }

	function voiceLabel() {
		var lbl = state.ttsVoice;
		(state.voices || []).forEach(function (v) { if (v.id === state.ttsVoice) { lbl = v.label; } });
		return lbl;
	}

	// A compact recap of everything the user configured, with a small preview of
	// their signature image — shown on the final page instead of a giant image.
	function summaryCard(thumb) {
		function row(label, val) {
			val = (val == null ? '' : String(val)).trim();
			return '<div class="hsf-sum-row"><dt>' + esc(label) + '</dt><dd>' +
				(val ? esc(val) : '<span class="hsf-muted">—</span>') + '</dd></div>';
		}
		var rules = (state.profile.guardrails || '').split('\n').map(function (l) { return l.trim(); }).filter(Boolean).join(', ');
		var rows =
			row('Publication', state.profile.brand_name) +
			row('Subject & angle', trunc(state.profile.niche, 160)) +
			row('Audience', trunc(state.profile.target_audience, 140)) +
			row('Voice & tone', trunc(state.profile.voice, 140)) +
			row('Image style', trunc(state.carouselStyle, 160)) +
			row('Narrator', voiceLabel()) +
			row('Ground rules', rules || 'None');
		var img = thumb ? '<img class="hsf-sum-thumb" src="' + esc(thumb) + '" alt="Your signature image">' : '';
		return '<div class="hsf-summary">' + img + '<dl class="hsf-sum-list">' + rows + '</dl></div>';
	}

	render.reveal = function () {
		var thumb = state.heroUrl || (state.carouselImages || [])[0] || '';
		var html = '<div class="hsf-step">' +
			'<h2>🎉 You’re all set — here’s your setup</h2>' +
			'<p class="hsf-muted">This is what every article, image and video will follow. Change anything later in Settings.</p>' +
			summaryCard(thumb);

		if (state.tier !== 'free') {
			// Paid also gets to see the real content that was just generated.
			if ((state.carouselImages || []).length) {
				html += '<h3 class="hsf-sum-h">Your 10-image carousel</h3><div class="hsf-grid">' +
					state.carouselImages.map(function (u) { return '<img src="' + esc(u) + '" alt="">'; }).join('') + '</div>';
			}
			if (state.videoUrl) {
				html += '<h3 class="hsf-sum-h">Your narrated video</h3><video controls class="hsf-video" src="' + esc(state.videoUrl) + '"></video>';
			}
			if (state.sampleEditUrl) {
				html += '<p><a class="button" href="' + esc(state.sampleEditUrl) + '">Open the article draft</a></p>';
			}
		} else {
			html += '<div class="hsf-upsell"><h3>Want the full experience?</h3>' +
				'<p>Subscribers get the complete daily pipeline: a full article, a 10-image carousel in your style, and a narrated video — published automatically.</p>' +
				'<a class="button" href="https://historification.net/pricing" target="_blank" rel="noopener">See plans &rarr;</a></div>';
		}

		html += '<div class="hsf-finish-row">' +
			'<button class="button button-primary button-hero" id="hsf-finish">Continue &rarr;</button>' +
			'<span class="hsf-muted hsf-finish-note">Next: pick a plan and create your account to finish. Nothing publishes until you say so.</span>' +
			'</div></div>';
		root().html(html);
		$('#hsf-finish').on('click', function () { go('register'); });
	};

	// --- Done ----------------------------------------------------------------
	render.done = function () {
		ajax('historification_wizard_save', $.extend({}, state.profile, {
			carousel_style: state.carouselStyle,
			tts_voice: state.ttsVoice,
			final: 1
		})).always(function () {
			root().html(
				'<div class="hsf-step hsf-center">' +
				'<h1>You’re all set 🚀</h1>' +
				'<p class="hsf-lead">Your style, voice and editorial profile are saved. Every article, carousel and video will follow them from now on.</p>' +
				'<p><a class="button button-primary button-hero" href="' + esc(HistorificationWizard.dashboardUrl) + '">Go to my dashboard</a></p>' +
				'</div>'
			);
		});
	};

	// --- Floating support button (persists across every step) ----------------
	function bindSupportFab() {
		var $modal = $('#hsf-help-modal');
		function close() { $modal.prop('hidden', true); $('#hsf-help-result').empty(); }
		$('#hsf-help-fab').on('click', function () {
			$modal.prop('hidden', false);
			$('#hsf-help-subject').trigger('focus');
		});
		$('#hsf-help-close').on('click', close);
		$modal.on('click', function (e) { if (e.target === this) { close(); } });  // click backdrop
		$('#hsf-help-send').on('click', function () {
			var subject = ($('#hsf-help-subject').val() || '').trim();
			var message = ($('#hsf-help-message').val() || '').trim();
			var email = ($('#hsf-help-email').val() || '').trim();
			$('#hsf-help-result').empty();
			if (!subject || !message) { $('#hsf-help-result').html(errBox('Please add a subject and a message.')); return; }
			var $b = $('#hsf-help-send').prop('disabled', true).text('Sending…');
			ajax('historification_wizard_ticket', { subject: subject, message: message, email: email }).done(function (res) {
				if (!res.success) {
					$('#hsf-help-result').html(errBox((res.data && res.data.message) || 'Could not send your message.'));
					$b.prop('disabled', false).text('Send message');
					return;
				}
				$('#hsf-help-result').html('<div class="hsf-help-ok">✓ Sent — we’ll get back to you' + (email ? ' at ' + esc(email) : '') + '.</div>');
				$('#hsf-help-subject, #hsf-help-message').val('');
				$b.prop('disabled', false).text('Send message');
				setTimeout(close, 2600);
			}).fail(function () {
				$('#hsf-help-result').html(errBox('Couldn’t reach the server. Please try again.'));
				$b.prop('disabled', false).text('Send message');
			});
		});
	}

	// --- Boot ----------------------------------------------------------------
	$(function () {
		setProgress();
		$('#hsf-wizard-back').on('click', goBack);
		bindSupportFab();
		ajax('historification_wizard_state').done(function (res) {
			if (!res.success) { return; }
			var d = res.data;
			captureBackend(d.backend);
			state.needsProvision = !d.configured;   // create the trial account on Get started
			render.welcome();
		});
	});
})(jQuery);
