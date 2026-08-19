<?php
/**
 * Help & Feedback page: Ask (chatbot), Suggestions board, Support tickets.
 * Rendered by Historification_Support::render_page(). Uses HistorificationData
 * (ajaxUrl + nonce), localized on our admin screens by the main plugin loader.
 *
 * @package Historification
 * @var bool $is_configured Whether an API key is set.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View template: these variables are local to the including render method, not global.

?>
<div class="wrap historification-help">
	<h1><?php esc_html_e( 'Help & Feedback', 'historification' ); ?></h1>
	<p class="description">
		<?php esc_html_e( 'Ask the assistant anything about Historification, request improvements, or open a support ticket.', 'historification' ); ?>
	</p>

	<p class="hsf-billing-row">
		<button type="button" class="button" id="hsf-billing-portal"><?php esc_html_e( 'Manage billing / cancel subscription', 'historification' ); ?></button>
		<span class="description"><?php esc_html_e( 'Opens your secure Stripe billing portal.', 'historification' ); ?></span>
		<span class="hsf-help-msg" id="hsf-billing-msg" aria-live="polite"></span>
	</p>

	<?php if ( ! $is_configured ) : ?>
		<div class="notice notice-warning"><p>
			<?php
			printf(
				/* translators: %s: settings URL */
				wp_kses( __( 'Add your Historification API key in <a href="%s">Settings</a> to use Help &amp; Feedback.', 'historification' ), array( 'a' => array( 'href' => array() ) ) ),
				esc_url( admin_url( 'admin.php?page=' . Historification_Settings::PAGE_SLUG ) )
			);
			?>
		</p></div>
	<?php endif; ?>

	<div class="hsf-panel hsf-help-panel">
		<div class="hsf-tabs" id="hsf-help-tabs">
			<a href="#guide" class="hsf-tab is-active" data-tab="guide"><?php esc_html_e( 'User guide', 'historification' ); ?></a>
			<a href="#ask" class="hsf-tab" data-tab="ask"><?php esc_html_e( 'Ask the assistant', 'historification' ); ?></a>
			<a href="#suggest" class="hsf-tab" data-tab="suggest"><?php esc_html_e( 'Suggestions', 'historification' ); ?></a>
			<a href="#tickets" class="hsf-tab" data-tab="tickets"><?php esc_html_e( 'Support tickets', 'historification' ); ?></a>
		</div>

		<!-- USER GUIDE -->
		<section class="hsf-help-tabpane" data-pane="guide">
			<?php include HISTORIFICATION_DIR . 'admin/views/help-guide.php'; ?>
		</section>

		<!-- ASK -->
		<section class="hsf-help-tabpane" data-pane="ask" style="display:none">
			<p class="description"><?php esc_html_e( 'The assistant answers questions about the plugin. Each answer uses a small number of credits.', 'historification' ); ?></p>
			<div id="hsf-chat" class="hsf-chat" aria-live="polite">
				<div class="hsf-msg hsf-msg-assistant hsf-msg-greeting">
					<span class="hsf-msg-who"><?php esc_html_e( 'Assistant', 'historification' ); ?></span>
					<div class="hsf-msg-body"><?php esc_html_e( 'Hi! I’m your Historification assistant. Ask me anything about the plugin — how to generate articles, connect your social accounts, publishing, credits, billing, and more. Type your question in the box below and press Send.', 'historification' ); ?></div>
				</div>
			</div>
			<div class="hsf-chat-input">
				<textarea id="hsf-chat-q" rows="2" placeholder="<?php esc_attr_e( 'e.g. How do I connect my Instagram account?', 'historification' ); ?>"></textarea>
				<button type="button" class="button button-primary" id="hsf-chat-send"><?php esc_html_e( 'Send', 'historification' ); ?></button>
			</div>
			<p class="description hsf-help-hint"><?php esc_html_e( 'If the assistant can’t help, open a support ticket and we’ll answer you directly.', 'historification' ); ?></p>
		</section>

		<!-- SUGGESTIONS -->
		<section class="hsf-help-tabpane" data-pane="suggest" style="display:none">
			<div class="hsf-help-form">
				<h2><?php esc_html_e( 'Suggest an improvement', 'historification' ); ?></h2>
				<input type="text" id="hsf-sug-title" maxlength="200" placeholder="<?php esc_attr_e( 'Short title', 'historification' ); ?>" />
				<textarea id="hsf-sug-body" rows="3" placeholder="<?php esc_attr_e( 'Describe what you’d like (optional)', 'historification' ); ?>"></textarea>
				<button type="button" class="button button-primary" id="hsf-sug-submit"><?php esc_html_e( 'Submit suggestion', 'historification' ); ?></button>
				<span class="hsf-help-msg" id="hsf-sug-msg" aria-live="polite"></span>
			</div>
			<h2><?php esc_html_e( 'What others have suggested', 'historification' ); ?></h2>
			<div id="hsf-sug-list" class="hsf-sug-list"><p class="description"><?php esc_html_e( 'Loading…', 'historification' ); ?></p></div>
		</section>

		<!-- TICKETS -->
		<section class="hsf-help-tabpane" data-pane="tickets" style="display:none">
			<div class="hsf-help-form">
				<h2><?php esc_html_e( 'Open a support ticket', 'historification' ); ?></h2>
				<input type="text" id="hsf-tk-subject" maxlength="200" placeholder="<?php esc_attr_e( 'Subject', 'historification' ); ?>" />
				<textarea id="hsf-tk-message" rows="4" placeholder="<?php esc_attr_e( 'Describe the problem or question', 'historification' ); ?>"></textarea>
				<input type="email" id="hsf-tk-email" placeholder="<?php esc_attr_e( 'Reply-to email (optional)', 'historification' ); ?>" />
				<button type="button" class="button button-primary" id="hsf-tk-submit"><?php esc_html_e( 'Send ticket', 'historification' ); ?></button>
				<span class="hsf-help-msg" id="hsf-tk-msg" aria-live="polite"></span>
			</div>
			<h2><?php esc_html_e( 'Your tickets', 'historification' ); ?></h2>
			<div id="hsf-tk-list" class="hsf-tk-list"><p class="description"><?php esc_html_e( 'Loading…', 'historification' ); ?></p></div>
		</section>
	</div>
</div>

<?php ob_start(); ?>
jQuery(function ($) {
	var D = window.HistorificationData || {};
	function post(action, data) {
		return $.post(D.ajaxUrl, $.extend({ action: action, nonce: D.nonce }, data || {}));
	}
	function esc(s) { return $('<span>').text(s == null ? '' : s).html(); }
	var STATUS_LABEL = {
		open: '<?php echo esc_js( __( 'Open', 'historification' ) ); ?>',
		planned: '<?php echo esc_js( __( 'Planned', 'historification' ) ); ?>',
		in_progress: '<?php echo esc_js( __( 'In progress', 'historification' ) ); ?>',
		done: '<?php echo esc_js( __( 'Done', 'historification' ) ); ?>',
		answered: '<?php echo esc_js( __( 'Answered', 'historification' ) ); ?>',
		closed: '<?php echo esc_js( __( 'Closed', 'historification' ) ); ?>'
	};
	function label(s) { return STATUS_LABEL[s] || s; }

	// --- Tabs -----------------------------------------------------------
	var loaded = { suggest: false, tickets: false };
	$('#hsf-help-tabs .hsf-tab').on('click', function (e) {
		e.preventDefault();
		var tab = $(this).data('tab');
		$('#hsf-help-tabs .hsf-tab').removeClass('is-active');
		$(this).addClass('is-active');
		$('.hsf-help-tabpane').hide();
		$('.hsf-help-tabpane[data-pane="' + tab + '"]').show();
		if (tab === 'suggest' && !loaded.suggest) { loadSuggestions(); }
		if (tab === 'tickets' && !loaded.tickets) { loadTickets(); }
	});

	// --- Chatbot --------------------------------------------------------
	var history = [];
	function addMsg(role, text) {
		var who = role === 'user' ? '<?php echo esc_js( __( 'You', 'historification' ) ); ?>' : '<?php echo esc_js( __( 'Assistant', 'historification' ) ); ?>';
		$('#hsf-chat').append(
			'<div class="hsf-msg hsf-msg-' + role + '"><span class="hsf-msg-who">' + esc(who) + '</span>' +
			'<div class="hsf-msg-body">' + esc(text).replace(/\n/g, '<br>') + '</div></div>'
		);
		var el = document.getElementById('hsf-chat');
		el.scrollTop = el.scrollHeight;
	}
	function sendQuestion() {
		var q = $.trim($('#hsf-chat-q').val());
		if (!q) { return; }
		addMsg('user', q);
		history.push({ role: 'user', content: q });
		$('#hsf-chat-q').val('');
		var $b = $('#hsf-chat-send').prop('disabled', true).text('<?php echo esc_js( __( 'Thinking…', 'historification' ) ); ?>');
		post('historification_support_ask', { question: q, history: JSON.stringify(history) })
			.done(function (res) {
				if (res && res.success) {
					addMsg('assistant', res.data.answer);
					history.push({ role: 'assistant', content: res.data.answer });
				} else {
					addMsg('assistant', (res && res.data && res.data.message) || '<?php echo esc_js( __( 'Something went wrong.', 'historification' ) ); ?>');
				}
			})
			.fail(function () { addMsg('assistant', '<?php echo esc_js( __( 'Network error — please try again.', 'historification' ) ); ?>'); })
			.always(function () { $b.prop('disabled', false).text('<?php echo esc_js( __( 'Send', 'historification' ) ); ?>'); });
	}
	$('#hsf-chat-send').on('click', sendQuestion);
	$('#hsf-chat-q').on('keydown', function (e) { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendQuestion(); } });

	// --- Suggestions ----------------------------------------------------
	function loadSuggestions() {
		loaded.suggest = true;
		post('historification_suggestions_list').done(function (res) {
			if (!res || !res.success) { $('#hsf-sug-list').html('<p class="description"><?php echo esc_js( __( 'Could not load suggestions.', 'historification' ) ); ?></p>'); return; }
			renderSuggestions(res.data.suggestions || []);
		});
	}
	function renderSuggestions(items) {
		if (!items.length) { $('#hsf-sug-list').html('<p class="description"><?php echo esc_js( __( 'No suggestions yet — be the first!', 'historification' ) ); ?></p>'); return; }
		var html = '';
		items.forEach(function (s) {
			html += '<div class="hsf-sug" data-id="' + esc(s.id) + '">' +
				'<button type="button" class="hsf-vote' + (s.voted ? ' voted' : '') + '" data-id="' + esc(s.id) + '">' +
				'<span class="arrow">▲</span><span class="n">' + esc(s.votes) + '</span></button>' +
				'<div class="hsf-sug-main"><div class="hsf-sug-t">' + esc(s.title) +
				(s.mine ? ' <span class="hsf-badge mine"><?php echo esc_js( __( 'yours', 'historification' ) ); ?></span>' : '') +
				(s.status && s.status !== 'open' ? ' <span class="hsf-badge st-' + esc(s.status) + '">' + esc(label(s.status)) + '</span>' : '') +
				'</div>' + (s.body ? '<div class="hsf-sug-b">' + esc(s.body).replace(/\n/g, '<br>') + '</div>' : '') + '</div></div>';
		});
		$('#hsf-sug-list').html(html);
	}
	$('#hsf-sug-list').on('click', '.hsf-vote', function () {
		var $btn = $(this).prop('disabled', true);
		post('historification_suggestion_vote', { id: $btn.data('id') }).done(function (res) {
			if (res && res.success) {
				$btn.toggleClass('voted', !!res.data.voted).find('.n').text(res.data.votes);
			}
		}).always(function () { $btn.prop('disabled', false); });
	});
	$('#hsf-sug-submit').on('click', function () {
		var title = $.trim($('#hsf-sug-title').val());
		if (!title) { $('#hsf-sug-msg').text('<?php echo esc_js( __( 'Add a title.', 'historification' ) ); ?>').css('color', '#b32d2e'); return; }
		var $b = $(this).prop('disabled', true);
		post('historification_suggestion_create', { title: title, body: $('#hsf-sug-body').val() }).done(function (res) {
			if (res && res.success) {
				$('#hsf-sug-title').val(''); $('#hsf-sug-body').val('');
				$('#hsf-sug-msg').text('<?php echo esc_js( __( 'Thanks — added!', 'historification' ) ); ?>').css('color', '#007017');
				loadSuggestions();
			} else {
				$('#hsf-sug-msg').text((res && res.data && res.data.message) || '<?php echo esc_js( __( 'Failed.', 'historification' ) ); ?>').css('color', '#b32d2e');
			}
		}).always(function () { $b.prop('disabled', false); });
	});

	// --- Tickets --------------------------------------------------------
	function loadTickets() {
		loaded.tickets = true;
		post('historification_tickets_list').done(function (res) {
			if (!res || !res.success) { $('#hsf-tk-list').html('<p class="description"><?php echo esc_js( __( 'Could not load tickets.', 'historification' ) ); ?></p>'); return; }
			renderTickets(res.data.tickets || []);
		});
	}
	function renderTickets(items) {
		if (!items.length) { $('#hsf-tk-list').html('<p class="description"><?php echo esc_js( __( 'No tickets yet.', 'historification' ) ); ?></p>'); return; }
		var html = '';
		items.forEach(function (t) {
			html += '<div class="hsf-tk"><div class="hsf-tk-h"><strong>' + esc(t.subject) + '</strong>' +
				'<span class="hsf-badge st-' + esc(t.status) + '">' + esc(label(t.status)) + '</span></div>' +
				'<div class="hsf-tk-m">' + esc(t.message).replace(/\n/g, '<br>') + '</div>' +
				(t.reply ? '<div class="hsf-tk-r"><strong><?php echo esc_js( __( 'Reply:', 'historification' ) ); ?></strong><br>' + esc(t.reply).replace(/\n/g, '<br>') + '</div>' : '') +
				'</div>';
		});
		$('#hsf-tk-list').html(html);
	}
	// --- Billing portal -------------------------------------------------
	$('#hsf-billing-portal').on('click', function () {
		var $b = $(this).prop('disabled', true);
		$('#hsf-billing-msg').text('').css('color', '');
		post('historification_billing_portal').done(function (res) {
			if (res && res.success && res.data.portal_url) {
				window.location.href = res.data.portal_url;
			} else {
				$('#hsf-billing-msg').text((res && res.data && res.data.message) || '<?php echo esc_js( __( 'No billing account is linked to this site yet.', 'historification' ) ); ?>').css('color', '#b32d2e');
				$b.prop('disabled', false);
			}
		}).fail(function () {
			$('#hsf-billing-msg').text('<?php echo esc_js( __( 'Network error.', 'historification' ) ); ?>').css('color', '#b32d2e');
			$b.prop('disabled', false);
		});
	});

	$('#hsf-tk-submit').on('click', function () {
		var subject = $.trim($('#hsf-tk-subject').val());
		var message = $.trim($('#hsf-tk-message').val());
		if (!subject || !message) { $('#hsf-tk-msg').text('<?php echo esc_js( __( 'Add a subject and a message.', 'historification' ) ); ?>').css('color', '#b32d2e'); return; }
		var $b = $(this).prop('disabled', true);
		post('historification_ticket_create', { subject: subject, message: message, email: $('#hsf-tk-email').val() }).done(function (res) {
			if (res && res.success) {
				$('#hsf-tk-subject').val(''); $('#hsf-tk-message').val('');
				$('#hsf-tk-msg').text('<?php echo esc_js( __( 'Sent — we’ll get back to you.', 'historification' ) ); ?>').css('color', '#007017');
				loadTickets();
			} else {
				$('#hsf-tk-msg').text((res && res.data && res.data.message) || '<?php echo esc_js( __( 'Failed.', 'historification' ) ); ?>').css('color', '#b32d2e');
			}
		}).always(function () { $b.prop('disabled', false); });
	});
});
<?php wp_add_inline_script( 'historification-admin', ob_get_clean() ); ?>
