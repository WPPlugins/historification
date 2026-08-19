/* global HistorificationData, jQuery */
( function ( $ ) {
	'use strict';

	var D = window.HistorificationData || {};
	var POLL_INTERVAL = 3000;

	// Caption character limits per network (re-check periodically).
	var NETWORK_LIMITS = { instagram: 2200, facebook: 63206, youtube: 5000 };

	// "Working… N%" — always shows a percentage, starting at 0.
	function workingPct( p ) {
		return D.i18n.working + ' ' + Math.round( ( p || 0 ) * 100 ) + '%';
	}

	function post( action, data ) {
		return $.post( D.ajaxUrl, $.extend( { action: action, nonce: D.nonce }, data ) );
	}

	// Set (or replace) a query-string arg on a URL, preserving the rest.
	function addQueryArg( url, key, value ) {
		var parts = String( url ).split( '#' );
		var hash = parts[1] ? '#' + parts[1] : '';
		var seg = parts[0].split( '?' );
		var basePath = seg[0];
		var params = ( seg[1] || '' ).split( '&' ).filter( function ( p ) {
			return p && p.split( '=' )[0] !== key;
		} );
		params.push( encodeURIComponent( key ) + '=' + encodeURIComponent( value ) );
		return basePath + '?' + params.join( '&' ) + hash;
	}

	function setStatus( $el, text, cls ) {
		$el.text( text || '' ).removeClass( 'is-error is-done is-working' );
		if ( cls ) {
			$el.addClass( cls );
		}
	}

	function postId( $scope ) {
		return $scope.closest( '[data-post]' ).data( 'post' );
	}

	// --- Stop button (cancel an in-flight job) -----------------------------
	function addStop( $status, pid, jobId, kind ) {
		removeStop( $status );
		var $stop = $( '<button type="button" class="hsf-stop-btn">Stop</button>' );
		$status.after( $stop );
		$stop.on( 'click', function () {
			$stop.prop( 'disabled', true ).text( 'Stopping…' );
			post( 'historification_cancel_job', { post_id: pid, job_id: jobId, kind: kind } );
		} );
	}
	function removeStop( $status ) {
		$status.siblings( '.hsf-stop-btn' ).remove();
	}

	// --- Poll a generation job until terminal -----------------------------
	function pollJob( pid, jobId, kind, $status, onDone ) {
		post( 'historification_poll_job', { post_id: pid, job_id: jobId, kind: kind } )
			.done( function ( res ) {
				if ( ! res || ! res.success ) {
					removeStop( $status );
					setStatus( $status, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
					return;
				}
				var d = res.data;
				if ( d.status === 'succeeded' ) {
					removeStop( $status );
					setStatus( $status, D.i18n.done, 'is-done' );
					onDone( d );
				} else if ( d.status === 'failed' ) {
					removeStop( $status );
					if ( d.error_code === 'cancelled' || /cancelled/i.test( d.error_message || '' ) ) {
						setStatus( $status, 'Stopped.', 'is-error' );
					} else {
						setStatus( $status, ( d.error_message || D.i18n.failed ), 'is-error' );
					}
				} else {
					setStatus( $status, workingPct( d.progress ), 'is-working' );
					setTimeout( function () { pollJob( pid, jobId, kind, $status, onDone ); }, POLL_INTERVAL );
				}
			} )
			.fail( function () {
				setStatus( $status, D.i18n.failed, 'is-error' );
			} );
	}

	// --- 1. Article -------------------------------------------------------
	$( document ).on( 'click', '#hsf-generate-article', function () {
		var $btn = $( this );
		var $status = $( '#hsf-article-status' );
		var pid = postId( $btn );
		var topic = $( '#hsf-topic' ).val();
		if ( ! topic ) {
			setStatus( $status, 'Enter a topic.', 'is-error' );
			return;
		}
		if ( ! window.confirm( 'Generate the full article now? This writes the title, body, excerpt, category and tags (and, if enabled, inserts real photos), and uses one article from your plan.' ) ) {
			return;
		}
		$btn.prop( 'disabled', true );
		setStatus( $status, workingPct( 0 ), 'is-working' );
		var withImages = $( '#hsf-article-images' ).is( ':checked' ) ? 1 : 0;
		var withReferences = $( '#hsf-article-references' ).is( ':checked' ) ? 1 : 0;
		post( 'historification_generate_article', { post_id: pid, topic: topic, with_images: withImages, with_references: withReferences } )
			.done( function ( res ) {
				if ( res && res.success ) {
					setStatus( $status, D.i18n.done, 'is-done' );
					window.location.reload();
				} else {
					setStatus( $status, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
					$btn.prop( 'disabled', false );
				}
			} )
			.fail( function () {
				setStatus( $status, D.i18n.failed, 'is-error' );
				$btn.prop( 'disabled', false );
			} );
	} );

	// Article toggles (real photos, references) are "sticky": flipping either one
	// saves it as the default for all future articles, immediately.
	$( document ).on( 'change', '#hsf-article-images, #hsf-article-references', function () {
		var pid = postId( $( this ) );
		post( 'historification_save_article_prefs', {
			post_id: pid,
			with_images: $( '#hsf-article-images' ).is( ':checked' ) ? 1 : 0,
			with_references: $( '#hsf-article-references' ).is( ':checked' ) ? 1 : 0
		} );
	} );

	// --- 2. Carousel ------------------------------------------------------
	// On success we reload: the server has archived the old set, stored the
	// new one and updated every dependent control — fresh render is truth.
	function watchCarousel( pid, jobId ) {
		var $status = $( '#hsf-carousel-status' );
		$( '#hsf-generate-carousel' ).prop( 'disabled', true );
		setStatus( $status, D.i18n.working, 'is-working' );
		addStop( $status, pid, jobId, 'carousel' );
		pollJob( pid, jobId, 'carousel', $status, function () {
			window.location.reload();
		} );
	}

	$( document ).on( 'click', '#hsf-generate-carousel', function () {
		var $btn = $( this );
		var $status = $( '#hsf-carousel-status' );
		var pid = postId( $btn );
		var liveCount = $( '#hsf-carousel-thumbs .hsf-thumb' ).not( '.hsf-thumb-empty' ).length;
		if ( liveCount > 0 && ! window.confirm(
			'Regenerate the carousel?\n\nAll ' + liveCount + ' current image(s) will be moved to the archive first, then a fresh set of 10 will be generated. You can press Stop while it runs.'
		) ) {
			return;
		}
		$btn.prop( 'disabled', true );
		setStatus( $status, D.i18n.working, 'is-working' );
		post( 'historification_generate_carousel', { post_id: pid } )
			.done( function ( res ) {
				if ( res && res.success ) {
					watchCarousel( pid, res.data.job_id );
				} else {
					setStatus( $status, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
					$btn.prop( 'disabled', false );
				}
			} )
			.fail( function () {
				setStatus( $status, D.i18n.failed, 'is-error' );
				$btn.prop( 'disabled', false );
			} );
	} );

	// --- 3. Narrated video ------------------------------------------------
	function watchVideo( pid, jobId ) {
		var $status = $( '#hsf-video-status' );
		$( '#hsf-generate-video' ).prop( 'disabled', true );
		setStatus( $status, D.i18n.working, 'is-working' );
		addStop( $status, pid, jobId, 'narrated_video' );
		pollJob( pid, jobId, 'narrated_video', $status, function () {
			window.location.reload();
		} );
	}

	$( document ).on( 'click', '#hsf-generate-video', function () {
		var $btn = $( this );
		var $status = $( '#hsf-video-status' );
		var pid = postId( $btn );
		var hasVideo = $( '#hsf-video-preview video' ).length > 0;
		var confirmMsg = hasVideo
			? 'Regenerate the narrated video? The current one will be replaced. You can press Stop while it runs.'
			: 'Generate the narrated video now? It assembles a vertical narrated video from the carousel and takes a few minutes. You can press Stop while it runs.';
		if ( ! window.confirm( confirmMsg ) ) {
			return;
		}
		$btn.prop( 'disabled', true );
		setStatus( $status, D.i18n.working, 'is-working' );
		post( 'historification_generate_video', { post_id: pid } )
			.done( function ( res ) {
				if ( res && res.success ) {
					watchVideo( pid, res.data.job_id );
				} else {
					setStatus( $status, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
					$btn.prop( 'disabled', false );
				}
			} )
			.fail( function () {
				setStatus( $status, D.i18n.failed, 'is-error' );
				$btn.prop( 'disabled', false );
			} );
	} );

	// --- Kebab menus + activity-log modal ----------------------------------
	var COMPONENT_LABELS = { article: 'Article', carousel: 'Image carousel', video: 'Narrated video' };

	$( document ).on( 'click', '.hsf-kebab-btn', function ( e ) {
		e.stopPropagation();
		var $menu = $( this ).siblings( '.hsf-kebab-menu' );
		var open = ! $menu.prop( 'hidden' );
		$( '.hsf-kebab-menu' ).prop( 'hidden', true );
		$menu.prop( 'hidden', open );
	} );
	$( document ).on( 'click', function () {
		$( '.hsf-kebab-menu' ).prop( 'hidden', true );
	} );

	// Toggling a switch inside the kebab menu must not close the menu, so the
	// user can flip both options before clicking away.
	$( document ).on( 'click', '.hsf-kebab-toggle', function ( e ) {
		e.stopPropagation();
	} );

	$( document ).on( 'click', '.hsf-kebab-item', function ( e ) {
		e.stopPropagation();
		var $item = $( this );
		var action = $item.data( 'action' );
		var component = $item.data( 'component' );
		$( '.hsf-kebab-menu' ).prop( 'hidden', true );

		if ( action === 'log' ) {
			var snapshot = $( '#hsf-logdata-' + component ).html() || '';
			$( '#hsf-modal-title' ).text( ( COMPONENT_LABELS[ component ] || component ) + ' — activity log' );
			// Show the page-load snapshot immediately, then refresh with the live
			// log so entries added after load (e.g. a job that just failed) appear.
			$( '#hsf-modal-body' ).html( snapshot );
			$( '#hsf-modal' ).prop( 'hidden', false );
			var pid = $( '.historification-generate' ).data( 'post' );
			if ( pid ) {
				post( 'historification_get_log', { post_id: pid, component: component } )
					.done( function ( res ) {
						if ( res && res.success && res.data && res.data.html ) {
							$( '#hsf-modal-body' ).html( res.data.html );
						}
					} );
			}
		} else if ( action === 'script' ) {
			$( '#hsf-modal-title' ).text( 'Narrated video — narration script' );
			$( '#hsf-modal-body' ).html( $( '#hsf-scriptdata-video' ).html() || '' );
			$( '#hsf-modal' ).prop( 'hidden', false );
		} else if ( action === 'archive' ) {
			$( '#hsf-modal-title' ).text( ( COMPONENT_LABELS[ component ] || component ) + ' — archived images' );
			$( '#hsf-modal-body' ).html( $( '#hsf-archivedata-' + component ).html() || '' );
			$( '#hsf-modal' ).prop( 'hidden', false );
		} else if ( action === 'regenerate' ) {
			// The buttons run their own confirm + archive flow.
			if ( component === 'carousel' ) {
				$( '#hsf-generate-carousel' ).trigger( 'click' );
			} else if ( component === 'video' ) {
				$( '#hsf-generate-video' ).trigger( 'click' );
			}
		} else if ( action === 'vsettings' ) {
			openVideoSettings();
		} else if ( action === 'regenarticle' ) {
			$( '#hsf-modal-title' ).text( 'Regenerate article' );
			$( '#hsf-modal-body' ).html(
				'<p class="description" style="color:#b32d2e;font-weight:600;">This REPLACES the current title, body, excerpt, category, tags and countries. The carousel and video are kept but may no longer match the new text.</p>' +
				'<p class="description">Enter a one-line editorial brief:</p>' +
				'<input type="text" id="hsf-article-modal-topic" class="large-text" placeholder="e.g. the history of the dive watch" />' +
				'<p style="margin-top:12px;"><button type="button" class="button button-primary" id="hsf-article-modal-generate">Generate article</button>' +
				' <span class="hsf-status" id="hsf-article-modal-status"></span></p>'
			);
			$( '#hsf-modal' ).prop( 'hidden', false );
			$( '#hsf-article-modal-topic' ).trigger( 'focus' );
		}
	} );

	// Info (ⓘ) buttons — open the matching #hsf-infodata-<key> in the modal.
	$( document ).on( 'click', '.hsf-info-btn', function ( e ) {
		e.preventDefault();
		var $btn = $( this );
		$( '#hsf-modal-title' ).text( $btn.data( 'title' ) || '' );
		$( '#hsf-modal-body' ).html( $( '#hsf-infodata-' + $btn.data( 'info' ) ).html() || '' );
		$( '#hsf-modal' ).prop( 'hidden', false );
	} );

	// Regenerate article from the kebab modal.
	$( document ).on( 'click', '#hsf-article-modal-generate', function () {
		var $btn = $( this );
		var $status = $( '#hsf-article-modal-status' );
		var topic = ( $( '#hsf-article-modal-topic' ).val() || '' ).trim();
		var pid = $( '.historification-generate' ).data( 'post' );
		if ( topic.length < 3 ) {
			setStatus( $status, 'Enter a topic first.', 'is-error' );
			return;
		}
		$btn.prop( 'disabled', true );
		setStatus( $status, workingPct( 0 ), 'is-working' );
		post( 'historification_generate_article', { post_id: pid, topic: topic } )
			.done( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
				} else {
					setStatus( $status, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
					$btn.prop( 'disabled', false );
				}
			} )
			.fail( function () {
				setStatus( $status, D.i18n.failed, 'is-error' );
				$btn.prop( 'disabled', false );
			} );
	} );

	// Restore an archived narrated video as the current one.
	$( document ).on( 'click', '.hsf-restore-video-btn', function () {
		var $btn = $( this );
		var index = $btn.data( 'index' );
		var pid = $( '.historification-generate' ).data( 'post' );
		if ( ! window.confirm( 'Make this archived video the current one? The current video will be moved to the archive.' ) ) {
			return;
		}
		$btn.prop( 'disabled', true ).text( 'Restoring…' );
		post( 'historification_restore_video', { post_id: pid, index: index } )
			.done( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
				} else {
					window.alert( ( res && res.data && res.data.message ) || 'Restore failed.' );
					$btn.prop( 'disabled', false ).text( 'Restore this video' );
				}
			} )
			.fail( function () {
				window.alert( 'Restore failed.' );
				$btn.prop( 'disabled', false ).text( 'Restore this video' );
			} );
	} );

	// Restore an archived image into a chosen empty slot (from the modal).
	$( document ).on( 'click', '.hsf-restore-btn', function () {
		var $btn = $( this );
		var $row = $btn.closest( '.hsf-archive-item' );
		var slot = parseInt( $row.find( '.hsf-restore-slot' ).val(), 10 );
		var index = $btn.data( 'index' );
		// The modal lives outside the metabox — read the post id from the box.
		var pid = $( '.historification-generate' ).data( 'post' );
		if ( isNaN( slot ) ) {
			return;
		}
		if ( ! window.confirm( 'Restore this image into Slot ' + ( slot + 1 ) + '? Its prompt and punchline come back with it.' ) ) {
			return;
		}
		$btn.prop( 'disabled', true ).text( 'Restoring…' );
		post( 'historification_restore_image', { post_id: pid, index: index, slot: slot } )
			.done( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
				} else {
					window.alert( ( res && res.data && res.data.message ) || 'Restore failed.' );
					$btn.prop( 'disabled', false ).text( 'Restore' );
				}
			} )
			.fail( function () {
				window.alert( 'Restore failed.' );
				$btn.prop( 'disabled', false ).text( 'Restore' );
			} );
	} );

	function closeModal() {
		$( '#hsf-modal' ).prop( 'hidden', true );
	}
	$( document ).on( 'click', '#hsf-modal-close', closeModal );
	$( document ).on( 'click', '#hsf-modal', function ( e ) {
		if ( e.target === this ) {
			closeModal();
		}
	} );
	$( document ).on( 'keydown', function ( e ) {
		if ( e.key === 'Escape' ) {
			closeModal();
		}
	} );

	// --- Per-image archive + slot regeneration ------------------------------
	$( document ).on( 'click', '.hsf-archive-btn', function ( e ) {
		e.preventDefault();
		var $btn = $( this );
		var pid = postId( $btn );
		var slot = $btn.data( 'slot' );
		if ( ! window.confirm( 'Archive this image? The slot becomes empty and you can regenerate it with a new prompt.' ) ) {
			return;
		}
		$btn.prop( 'disabled', true );
		post( 'historification_archive_image', { post_id: pid, slot: slot } )
			.done( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
				} else {
					window.alert( ( res && res.data && res.data.message ) || 'Archive failed.' );
					$btn.prop( 'disabled', false );
				}
			} )
			.fail( function () {
				window.alert( 'Archive failed.' );
				$btn.prop( 'disabled', false );
			} );
	} );

	// Empty slot → modal with a full-size prompt editor + Generate.
	function openSlotModal( $tile ) {
		var slot = $tile.data( 'slot' );
		var prompt = $tile.find( '.hsf-slot-prompt' ).val() || '';
		$( '#hsf-modal-title' ).text( 'Slot ' + ( slot + 1 ) + ' — image prompt' );
		$( '#hsf-modal-body' ).html(
			'<p class="description">Describe the scene for this image. It will be rendered in your site’s visual style.</p>' +
			'<textarea id="hsf-slot-modal-prompt" class="large-text" rows="10"></textarea>' +
			'<p style="margin-top:12px;">' +
			'<button type="button" class="button button-primary" id="hsf-slot-modal-generate" data-slot="' + slot + '">Generate image</button>' +
			' <span class="hsf-status" id="hsf-slot-modal-status"></span></p>'
		);
		$( '#hsf-slot-modal-prompt' ).val( prompt );
		$( '#hsf-modal' ).prop( 'hidden', false );
		$( '#hsf-slot-modal-prompt' ).trigger( 'focus' );
	}

	$( document ).on( 'click keydown', '.hsf-thumb-empty .hsf-empty-slot', function ( e ) {
		if ( e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ' ) {
			return;
		}
		e.preventDefault();
		openSlotModal( $( this ).closest( '.hsf-thumb-empty' ) );
	} );

	$( document ).on( 'click', '#hsf-slot-modal-generate', function () {
		var $btn = $( this );
		var slot = $btn.data( 'slot' );
		var prompt = ( $( '#hsf-slot-modal-prompt' ).val() || '' ).trim();
		var $modalStatus = $( '#hsf-slot-modal-status' );
		var $tile = $( '.hsf-thumb-empty[data-slot="' + slot + '"]' );
		var pid = postId( $tile.length ? $tile : $( '.historification-generate' ) );
		if ( prompt.length < 3 ) {
			setStatus( $modalStatus, 'Write a prompt first.', 'is-error' );
			return;
		}
		$btn.prop( 'disabled', true );
		setStatus( $modalStatus, D.i18n.working, 'is-working' );
		// Keep the tile's stored prompt in sync with what was submitted.
		$tile.find( '.hsf-slot-prompt' ).val( prompt );
		$tile.find( '.hsf-empty-slot-preview' ).text( prompt );
		post( 'historification_regen_image', { post_id: pid, slot: slot, prompt: prompt } )
			.done( function ( res ) {
				if ( ! ( res && res.success ) ) {
					setStatus( $modalStatus, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
					$btn.prop( 'disabled', false );
					return;
				}
				// Close the modal; the tile shows live progress + Stop.
				closeModal();
				watchSlot( pid, res.data.job_id, slot );
			} )
			.fail( function () {
				setStatus( $modalStatus, D.i18n.failed, 'is-error' );
				$btn.prop( 'disabled', false );
			} );
	} );

	// --- Resume in-flight jobs after a page refresh -------------------------
	function watchSlot( pid, jobId, slot ) {
		var $tile = $( '.hsf-thumb-empty[data-slot="' + slot + '"]' );
		var $status = $tile.length ? $tile.find( '.hsf-slot-status' ) : $( '#hsf-carousel-status' );
		$tile.find( '.hsf-regen-btn' ).prop( 'disabled', true );
		setStatus( $status, D.i18n.working, 'is-working' );
		addStop( $status, pid, jobId, 'carousel_slot' );
		( function poll() {
			post( 'historification_poll_job', { post_id: pid, job_id: jobId, kind: 'carousel_slot', slot: slot } )
				.done( function ( pr ) {
					if ( ! ( pr && pr.success ) ) {
						removeStop( $status );
						setStatus( $status, D.i18n.failed, 'is-error' );
						return;
					}
					var d = pr.data;
					if ( d.status === 'succeeded' ) {
						window.location.reload();
					} else if ( d.status === 'failed' ) {
						removeStop( $status );
						setStatus( $status, ( d.error_code === 'cancelled' ? 'Stopped.' : ( d.error_message || D.i18n.failed ) ), 'is-error' );
						$tile.find( '.hsf-regen-btn' ).prop( 'disabled', false );
					} else {
						setStatus( $status, workingPct( d.progress ), 'is-working' );
						setTimeout( poll, POLL_INTERVAL );
					}
				} )
				.fail( function () { setTimeout( poll, POLL_INTERVAL ); } );
		} )();
	}

	$( function () {
		// Re-home the modal to <body>: inside Gutenberg's meta-box pane a CSS
		// transform turns position:fixed into position-relative-to-the-pane,
		// which pushes the modal header (and its × button) out of view.
		var $modal = $( '#hsf-modal' );
		if ( $modal.length ) {
			$modal.appendTo( document.body );
		}

		var $box = $( '.historification-generate' );
		if ( ! $box.length ) {
			return;
		}
		var active = $box.data( 'active' ) || {};
		var pid = $box.data( 'post' );
		if ( active.carousel && active.carousel.job_id ) {
			watchCarousel( pid, active.carousel.job_id );
		}
		if ( active.narrated_video && active.narrated_video.job_id ) {
			watchVideo( pid, active.narrated_video.job_id );
		}
		if ( active.carousel_slot && active.carousel_slot.job_id ) {
			watchSlot( pid, active.carousel_slot.job_id, active.carousel_slot.slot );
		}
	} );

	// --- Instagram carousel publishing (feature row) -----------------------
	function publishCarousel( pid, caption ) {
		var $status = $( '#hsf-ig-status' );
		$( '.hsf-ig-post-btn' ).prop( 'disabled', true );
		setStatus( $status, workingPct( 0 ), 'is-working' );
		post( 'historification_publish_carousel', { post_id: pid, caption: caption || '' } )
			.done( function ( res ) {
				if ( ! ( res && res.success ) ) {
					setStatus( $status, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
					$( '.hsf-ig-post-btn' ).prop( 'disabled', false );
					return;
				}
				( function pollIg() {
					post( 'historification_poll_publish', { post_id: pid, platform: 'ig_carousel', publish_id: res.data.publish_id } )
						.done( function ( pr ) {
							if ( ! ( pr && pr.success ) ) {
								setStatus( $status, D.i18n.failed, 'is-error' );
								$( '.hsf-ig-post-btn' ).prop( 'disabled', false );
								return;
							}
							var d = pr.data;
							if ( d.status === 'succeeded' ) {
								setStatus( $status, 'Posted ✓', 'is-done' );
								window.location.reload();
							} else if ( d.status === 'failed' ) {
								setStatus( $status, d.error_message || D.i18n.failed, 'is-error' );
								$( '.hsf-ig-post-btn' ).prop( 'disabled', false );
							} else {
								setStatus( $status, workingPct( d.progress ), 'is-working' );
								setTimeout( pollIg, POLL_INTERVAL );
							}
						} )
						.fail( function () { setTimeout( pollIg, POLL_INTERVAL ); } );
				} )();
			} )
			.fail( function () {
				setStatus( $status, D.i18n.failed, 'is-error' );
				$( '.hsf-ig-post-btn' ).prop( 'disabled', false );
			} );
	}

	// --- Shared caption modal (Instagram carousel + every video network) ----
	// One caption is shared across all networks. If it's too long for a given
	// network, that modal shows a "make it shorter" link (respects the limit).
	var captionOnPost = null;   // function( captionText )
	var captionPlatform = '';   // platform passed to the AI caption generator
	var captionLimit = 0;       // character limit for this network (0 = none)
	var captionLabel = '';      // network display name

	function updateCaptionMeta() {
		var len = ( $( '#hsf-cap-text' ).val() || '' ).length;
		$( '#hsf-cap-count' ).text( captionLimit ? ( len + ' / ' + captionLimit + ' characters' ) : ( len + ' characters' ) );
		var over = captionLimit && len > captionLimit;
		$( '#hsf-cap-count' ).toggleClass( 'is-over', !! over );
		$( '#hsf-cap-over' ).prop( 'hidden', ! over );
	}

	function openCaptionModal( opts ) {
		captionOnPost = opts.onPost;
		captionPlatform = opts.platform;
		captionLimit = opts.limit || 0;
		captionLabel = opts.label || '';
		$( '#hsf-modal-title' ).text( opts.title );
		$( '#hsf-modal-body' ).html(
			'<p class="description">' + opts.intro + '</p>' +
			'<p><button type="button" class="button" id="hsf-cap-gen">✨ Generate caption (1 credit)</button>' +
			' <span class="hsf-status" id="hsf-cap-gen-status"></span></p>' +
			'<textarea id="hsf-cap-text" class="large-text" rows="9"></textarea>' +
			'<p class="hsf-cap-meta"><span id="hsf-cap-count"></span>' +
			'<span id="hsf-cap-over" hidden> — too long for ' + captionLabel +
			'. <a href="#" id="hsf-cap-shorten">Generate a shorter version (1 credit)</a></span></p>' +
			'<p style="margin-top:12px;"><button type="button" class="button button-primary" id="hsf-cap-post">' + opts.cta + '</button>' +
			' <span class="hsf-status" id="hsf-cap-status"></span></p>'
		);
		$( '#hsf-cap-text' ).val( opts.defaultCaption || '' );
		updateCaptionMeta();
		$( '#hsf-modal' ).prop( 'hidden', false );
		$( '#hsf-cap-text' ).trigger( 'focus' );
	}

	$( document ).on( 'input', '#hsf-cap-text', updateCaptionMeta );

	// Main generate → becomes the shared caption for ALL networks.
	$( document ).on( 'click', '#hsf-cap-gen', function () {
		var $btn = $( this );
		var $st = $( '#hsf-cap-gen-status' );
		var pid = $( '.historification-generate' ).data( 'post' );
		$btn.prop( 'disabled', true );
		setStatus( $st, D.i18n.working, 'is-working' );
		post( 'historification_generate_caption', { post_id: pid, platform: captionPlatform } )
			.done( function ( res ) {
				if ( res && res.success ) {
					var cap = res.data.caption || '';
					$( '#hsf-cap-text' ).val( cap );
					// Share it: every network's default now uses this caption.
					$( '.hsf-ig-default-caption, .hsf-pub-default-caption' ).val( cap );
					updateCaptionMeta();
					setStatus( $st, 'Generated (1 credit used)', 'is-done' );
				} else {
					setStatus( $st, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
				}
				$btn.prop( 'disabled', false );
			} )
			.fail( function () {
				setStatus( $st, D.i18n.failed, 'is-error' );
				$btn.prop( 'disabled', false );
			} );
	} );

	// "Make it shorter" → a network-specific caption (does NOT change the shared one).
	$( document ).on( 'click', '#hsf-cap-shorten', function ( e ) {
		e.preventDefault();
		var $st = $( '#hsf-cap-gen-status' );
		var pid = $( '.historification-generate' ).data( 'post' );
		setStatus( $st, D.i18n.working, 'is-working' );
		post( 'historification_generate_caption', { post_id: pid, platform: captionPlatform, max_chars: captionLimit } )
			.done( function ( res ) {
				if ( res && res.success ) {
					$( '#hsf-cap-text' ).val( res.data.caption || '' );
					updateCaptionMeta();
					setStatus( $st, 'Shortened for ' + captionLabel + ' (1 credit used)', 'is-done' );
				} else {
					setStatus( $st, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
				}
			} )
			.fail( function () {
				setStatus( $st, D.i18n.failed, 'is-error' );
			} );
	} );

	$( document ).on( 'click', '#hsf-cap-post', function () {
		var caption = $( '#hsf-cap-text' ).val() || '';
		var cb = captionOnPost;
		closeModal();
		if ( cb ) { cb( caption ); }
	} );

	// Instagram carousel → caption modal → publishCarousel.
	$( document ).on( 'click', '.hsf-ig-post-btn', function () {
		var pid = postId( $( this ) );
		openCaptionModal( {
			platform: 'instagram',
			limit: NETWORK_LIMITS.instagram,
			label: 'Instagram',
			title: 'Post carousel to Instagram',
			intro: 'Publishes all 10 images as one Instagram album. The caption is shared across every network — edit it, or generate one with AI, then post.',
			cta: 'Post now',
			defaultCaption: $( '#hsf-ig-row .hsf-ig-default-caption' ).val() || '',
			onPost: function ( caption ) { publishCarousel( pid, caption ); }
		} );
	} );

	// Re-check whether the Instagram post is still live; revert if it's gone.
	$( document ).on( 'click', '.hsf-ig-verify', function () {
		var $btn = $( this );
		var $icon = $btn.find( '.dashicons' );
		var $status = $( '#hsf-ig-status' );
		var pid = postId( $btn );
		$btn.prop( 'disabled', true );
		$icon.addClass( 'spin' );
		setStatus( $status, 'Checking…', 'is-working' );
		post( 'historification_verify_ig', { post_id: pid } )
			.done( function ( res ) {
				if ( ! ( res && res.success ) ) {
					setStatus( $status, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
					$btn.prop( 'disabled', false ); $icon.removeClass( 'spin' );
					return;
				}
				if ( res.data.reverted ) {
					window.location.reload();
				} else if ( res.data.checked === false ) {
					setStatus( $status, 'Couldn’t reach Instagram — left as published.', 'is-error' );
					$btn.prop( 'disabled', false ); $icon.removeClass( 'spin' );
				} else {
					setStatus( $status, 'Still live ✓', 'is-done' );
					$btn.prop( 'disabled', false ); $icon.removeClass( 'spin' );
				}
			} )
			.fail( function () {
				setStatus( $status, D.i18n.failed, 'is-error' );
				$btn.prop( 'disabled', false ); $icon.removeClass( 'spin' );
			} );
	} );

	// --- Video publishing (per-network feature rows) ----------------------
	// Turn one row into its "published" state in place — WITHOUT reloading, so
	// publishes running on other networks keep going uninterrupted.
	function markRowPublished( $row, $status, url ) {
		setStatus( $status, 'Posted ✓', 'is-done' );
		var $action = $row.find( '.hsf-ig-action' );
		$action.find( '.hsf-tip' ).remove();        // remove the Publish button wrapper
		$action.find( '.hsf-publish-btn, .hsf-ig-post-btn' ).remove();
		var $info = $action.find( '.hsf-info-btn' );
		if ( ! $action.find( '.hsf-pub-verify, .hsf-ig-verify' ).length ) {
			if ( url ) {
				$( '<a class="button" target="_blank" rel="noopener"></a>' )
					.attr( 'href', url ).text( 'View post' )
					.insertBefore( $info.length ? $info : $action.children().last() );
			}
			$( '<button type="button" class="button hsf-pub-verify" title="Check if it\'s still live"><span class="dashicons dashicons-update"></span></button>' )
				.insertBefore( $info.length ? $info : $action.children().last() );
		}
		$row.removeClass( 'is-disabled' );
	}

	function pollPublish( pid, platform, publishId, $row ) {
		var $status = $row.find( '.hsf-pub-status' );
		post( 'historification_poll_publish', { post_id: pid, platform: platform, publish_id: publishId } )
			.done( function ( res ) {
				if ( ! res || ! res.success ) {
					setStatus( $status, D.i18n.failed, 'is-error' );
					return;
				}
				var d = res.data;
				if ( d.status === 'succeeded' ) {
					// Update this row only — no reload, so other in-flight
					// publishes aren't interrupted.
					markRowPublished( $row, $status, d.post_url || '' );
				} else if ( d.status === 'failed' ) {
					setStatus( $status, ( d.error_message || D.i18n.failed ), 'is-error' );
					$row.find( '.hsf-publish-btn' ).prop( 'disabled', false );
				} else {
					setStatus( $status, workingPct( d.progress ), 'is-working' );
					setTimeout( function () { pollPublish( pid, platform, publishId, $row ); }, POLL_INTERVAL );
				}
			} )
			.fail( function () {
				setStatus( $status, D.i18n.failed, 'is-error' );
			} );
	}

	function startVideoPublish( pid, platform, caption, $row ) {
		var $btn = $row.find( '.hsf-publish-btn' );
		$btn.prop( 'disabled', true );
		setStatus( $row.find( '.hsf-pub-status' ), workingPct( 0 ), 'is-working' );
		post( 'historification_publish', { post_id: pid, platform: platform, caption: caption || '' } )
			.done( function ( res ) {
				if ( res && res.success ) {
					pollPublish( pid, platform, res.data.publish_id, $row );
				} else {
					setStatus( $row.find( '.hsf-pub-status' ), ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
					$btn.prop( 'disabled', false );
				}
			} )
			.fail( function () {
				setStatus( $row.find( '.hsf-pub-status' ), D.i18n.failed, 'is-error' );
				$btn.prop( 'disabled', false );
			} );
	}

	// Publish a network video → caption modal → startVideoPublish.
	$( document ).on( 'click', '.hsf-publish-btn', function () {
		var $btn = $( this );
		var $row = $btn.closest( '.hsf-net-row' );
		var platform = $btn.data( 'platform' );
		var pid = postId( $btn );
		var labels = { youtube: 'YouTube', instagram: 'Instagram', facebook: 'Facebook' };
		openCaptionModal( {
			platform: platform,
			limit: NETWORK_LIMITS[ platform ] || 0,
			label: labels[ platform ] || platform,
			title: 'Publish to ' + ( labels[ platform ] || platform ),
			intro: 'Publishes the narrated video to ' + ( labels[ platform ] || platform ) + '. The caption is shared across every network — edit it, or generate one with AI, then publish.',
			cta: 'Publish now',
			defaultCaption: $( '.hsf-pub-default-caption' ).val() || '',
			onPost: function ( caption ) { startVideoPublish( pid, platform, caption, $row ); }
		} );
	} );

	// --- Video settings (configure before generating) ----------------------
	var vAudio = null;

	function openVideoSettings() {
		var $body = $( '.historification-generate .hsf-card-body[data-vcfg]' );
		var cfg = $body.data( 'vcfg' ) || {};
		var pid = $( '.historification-generate' ).data( 'post' );
		$( '#hsf-modal-title' ).text( 'Video settings' );
		$( '#hsf-modal-body' ).html( '<p class="hsf-muted">Loading voices…</p>' );
		$( '#hsf-modal' ).prop( 'hidden', false );

		post( 'historification_video_voices', { post_id: pid } ).done( function ( res ) {
			var voices = ( res && res.success && res.data && res.data.voices ) ? res.data.voices : [];
			var cur = cfg.voice || 'onyx';
			var fmt = cfg.format || 'vertical';
			var slen = cfg.script_len || 'short';
			var capStyle = cfg.caption_style || 'tiktok';
			var captionsOn = ( cfg.captions === undefined ) ? true : !! cfg.captions;
			var speed = cfg.speed ? parseFloat( cfg.speed ) : 1.35;
			var speedOpts = [
				[ 1.0, '100% (normal)' ], [ 1.1, '110%' ], [ 1.25, '125%' ],
				[ 1.35, '135% (default)' ], [ 1.5, '150%' ], [ 1.75, '175%' ], [ 2.0, '200%' ]
			];

			var voiceRows = voices.map( function ( v ) {
				return '<label class="hsf-vopt"><input type="radio" name="hsf-vvoice" value="' + v.id + '"' +
					( v.id === cur ? ' checked' : '' ) + '> <strong>' + v.label + '</strong> ' +
					'<span class="hsf-muted">(' + v.id + ')</span> ' +
					'<button type="button" class="button button-small hsf-vplay" data-url="' + v.sample_url + '">▶ Play</button></label>';
			} ).join( '' );

			$( '#hsf-modal-body' ).html(
				'<p class="description">These settings are used the next time you generate the narrated video.</p>' +
				'<h4>Narrator voice</h4><div class="hsf-vvoices">' + voiceRows + '</div>' +
				'<h4>Video shape</h4><p>' +
				'<label><input type="radio" name="hsf-vfmt" value="vertical"' + ( fmt !== 'square' ? ' checked' : '' ) + '> Tall (phone / Reels)</label>' +
				'<label style="margin-left:16px;"><input type="radio" name="hsf-vfmt" value="square"' + ( fmt === 'square' ? ' checked' : '' ) + '> Square</label></p>' +
				'<h4>Narration length</h4><p><select id="hsf-vslen">' +
				[ 'short', 'medium', 'long' ].map( function ( s ) { return '<option value="' + s + '"' + ( s === slen ? ' selected' : '' ) + '>' + s + '</option>'; } ).join( '' ) +
				'</select></p>' +
				'<h4>Playback speed</h4><p><select id="hsf-vspeed">' +
				speedOpts.map( function ( o ) { return '<option value="' + o[ 0 ] + '"' + ( Math.abs( o[ 0 ] - speed ) < 0.001 ? ' selected' : '' ) + '>' + o[ 1 ] + '</option>'; } ).join( '' ) +
				'</select> <span class="hsf-muted">Speeds up the finished video.</span></p>' +
				'<h4>Captions</h4>' +
				'<p><label><input type="checkbox" id="hsf-vcaptions"' + ( captionsOn ? ' checked' : '' ) + '> Burn captions into the video</label></p>' +
				'<p><label>Style: <select id="hsf-vcapstyle">' +
				'<option value="tiktok"' + ( capStyle === 'tiktok' ? ' selected' : '' ) + '>Bold (TikTok)</option>' +
				'<option value="minimal"' + ( capStyle === 'minimal' ? ' selected' : '' ) + '>Minimal</option></select></label></p>' +
				'<p style="margin-top:14px;"><button type="button" class="button button-primary" id="hsf-vsave">Save settings</button> <span class="hsf-status" id="hsf-vsave-status"></span></p>'
			);
		} ).fail( function () {
			$( '#hsf-modal-body' ).html( '<div class="hsf-error">Could not load voices. Check your connection and API key.</div>' );
		} );
	}

	$( document ).on( 'click', '.hsf-video-settings-link', function ( e ) {
		e.preventDefault();
		openVideoSettings();
	} );

	$( document ).on( 'click', '.hsf-vplay', function ( e ) {
		e.preventDefault();
		if ( ! vAudio ) { vAudio = new Audio(); }
		vAudio.src = $( this ).data( 'url' );
		vAudio.play();
	} );

	$( document ).on( 'click', '#hsf-vsave', function () {
		var $btn = $( this );
		var $st = $( '#hsf-vsave-status' );
		var pid = $( '.historification-generate' ).data( 'post' );
		var data = {
			post_id: pid,
			voice: $( 'input[name=hsf-vvoice]:checked' ).val() || 'onyx',
			format: $( 'input[name=hsf-vfmt]:checked' ).val() || 'vertical',
			script_len: $( '#hsf-vslen' ).val(),
			speed: $( '#hsf-vspeed' ).val(),
			caption_style: $( '#hsf-vcapstyle' ).val(),
			captions: $( '#hsf-vcaptions' ).is( ':checked' ) ? 1 : 0
		};
		$btn.prop( 'disabled', true );
		setStatus( $st, D.i18n.working, 'is-working' );
		post( 'historification_save_video_cfg', data ).done( function ( res ) {
			if ( res && res.success ) {
				var cfg = res.data.cfg || {};
				$( '.historification-generate .hsf-card-body[data-vcfg]' ).data( 'vcfg', cfg );
				var v = ( cfg.voice || 'onyx' );
				$( '.hsf-video-settings-link' ).html(
					'<span class="dashicons dashicons-admin-generic"></span> Video settings (voice: ' + v.charAt( 0 ).toUpperCase() + v.slice( 1 ) + ')'
				);
				setStatus( $st, 'Saved ✓', 'is-done' );
				setTimeout( closeModal, 700 );
			} else {
				setStatus( $st, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
			}
			$btn.prop( 'disabled', false );
		} ).fail( function () {
			setStatus( $st, D.i18n.failed, 'is-error' );
			$btn.prop( 'disabled', false );
		} );
	} );

	// Re-check a published video; revert the row if it was deleted.
	$( document ).on( 'click', '.hsf-pub-verify', function () {
		var $btn = $( this );
		var $icon = $btn.find( '.dashicons' );
		var $row = $btn.closest( '.hsf-net-row' );
		var platform = $row.data( 'platform' );
		var $status = $row.find( '.hsf-pub-status' );
		var pid = postId( $btn );
		$btn.prop( 'disabled', true );
		$icon.addClass( 'spin' );
		setStatus( $status, 'Checking…', 'is-working' );
		post( 'historification_verify_publish', { post_id: pid, platform: platform } )
			.done( function ( res ) {
				if ( ! ( res && res.success ) ) {
					setStatus( $status, ( res && res.data && res.data.message ) || D.i18n.failed, 'is-error' );
					$btn.prop( 'disabled', false ); $icon.removeClass( 'spin' );
					return;
				}
				if ( res.data.reverted ) {
					window.location.reload();
				} else if ( res.data.checked === false ) {
					setStatus( $status, 'Couldn’t reach the network — left as published.', 'is-error' );
					$btn.prop( 'disabled', false ); $icon.removeClass( 'spin' );
				} else {
					setStatus( $status, 'Still live ✓', 'is-done' );
					$btn.prop( 'disabled', false ); $icon.removeClass( 'spin' );
				}
			} )
			.fail( function () {
				setStatus( $status, D.i18n.failed, 'is-error' );
				$btn.prop( 'disabled', false ); $icon.removeClass( 'spin' );
			} );
	} );

	// --- Articles page: publishing-schedule inline controls ---
	function schedMsg( $cell, text, isError ) {
		$cell.find( '.hsf-sched-msg' ).text( text || '' ).css( 'color', isError ? '#b32d2e' : '#007017' );
	}
	function schedAction( $el, action, extra ) {
		var $cell = $el.closest( '.hsf-sched-cell' );
		schedMsg( $cell, '…' );
		post( action, $.extend( { post_id: postId( $cell ) }, extra || {} ) )
			.done( function ( res ) {
				if ( res && res.success ) {
					window.location.reload();
				} else {
					schedMsg( $cell, ( res && res.data && res.data.message ) || D.i18n.failed, true );
				}
			} )
			.fail( function () { schedMsg( $cell, D.i18n.failed, true ); } );
	}
	$( document ).on( 'click', '.hsf-sched-save', function ( e ) {
		e.preventDefault();
		var $cell = $( this ).closest( '.hsf-sched-cell' );
		var val = $cell.find( '.hsf-sched-input' ).val();
		if ( ! val ) { schedMsg( $cell, 'Pick a date & time first', true ); return; }
		schedAction( $( this ), 'historification_reschedule', { datetime: val } );
	} );
	$( document ).on( 'click', '.hsf-sched-next', function ( e ) {
		e.preventDefault();
		schedAction( $( this ), 'historification_schedule_next' );
	} );
	$( document ).on( 'click', '.hsf-sched-clear', function ( e ) {
		e.preventDefault();
		schedAction( $( this ), 'historification_unschedule' );
	} );

	// --- Articles page: live progress for in-flight generation jobs ---
	// Each .hsf-job cell carries data-post/data-job/data-kind. Poll the same
	// endpoint the editor uses; reload when the job finishes so the row updates.
	function pollListJob( $el ) {
		post( 'historification_poll_job', {
			post_id: $el.data( 'post' ),
			job_id: $el.data( 'job' ),
			kind: $el.data( 'kind' )
		} )
			.done( function ( res ) {
				if ( ! ( res && res.success ) ) {
					setTimeout( function () { pollListJob( $el ); }, POLL_INTERVAL );
					return;
				}
				var d = res.data;
				if ( d.status === 'succeeded' || d.status === 'failed' ) {
					window.location.reload();
					return;
				}
				$el.text( workingPct( d.progress ) );
				setTimeout( function () { pollListJob( $el ); }, POLL_INTERVAL );
			} )
			.fail( function () {
				setTimeout( function () { pollListJob( $el ); }, POLL_INTERVAL );
			} );
	}

	$( function () {
		$( '.hsf-job' ).each( function () {
			pollListJob( $( this ) );
		} );
	} );

	// --- Articles page: "Generate article ideas" --------------------------
	// Clicking the button opens a small popup for an OPTIONAL one-off focus/tilt
	// for this batch; that text is sent along and appended to the idea prompt.
	function closeIdeasModal() { $( '#hsf-ideas-modal' ).prop( 'hidden', true ); }

	function runIdeas( focus ) {
		var $btn = $( '#hsf-generate-ideas' );
		var $status = $( '#hsf-ideas-status' );
		var count = $btn.data( 'count' ) || 14;
		$btn.prop( 'disabled', true );
		$status.text( 'Generating ' + count + ' ideas…' ).css( 'color', '#996800' );
		post( 'historification_generate_ideas', { focus: focus || '' } )
			.done( function ( res ) {
				if ( res && res.success ) {
					$status.text( 'Created ' + res.data.created + ' draft articles. Reloading…' ).css( 'color', '#007017' );
					// Land on the Drafts tab so the freshly-created drafts are in view.
					window.location.href = addQueryArg( window.location.href, 'status', 'draft' );
				} else {
					$status.text( ( res && res.data && res.data.message ) || 'Failed.' ).css( 'color', '#b32d2e' );
					$btn.prop( 'disabled', false );
				}
			} )
			.fail( function () {
				$status.text( 'Failed. Please try again.' ).css( 'color', '#b32d2e' );
				$btn.prop( 'disabled', false );
			} );
	}

	$( document ).on( 'click', '#hsf-generate-ideas', function ( e ) {
		e.preventDefault();
		var $modal = $( '#hsf-ideas-modal' );
		if ( ! $modal.length ) { runIdeas( '' ); return; } // fallback: no popup markup
		$( '#hsf-ideas-focus' ).val( '' );
		$modal.prop( 'hidden', false );
		setTimeout( function () { $( '#hsf-ideas-focus' ).trigger( 'focus' ); }, 30 );
	} );
	$( document ).on( 'click', '#hsf-ideas-generate-confirm', function () {
		var focus = $( '#hsf-ideas-focus' ).val() || '';
		closeIdeasModal();
		runIdeas( focus );
	} );
	$( document ).on( 'click', '#hsf-ideas-modal-close, #hsf-ideas-modal-cancel', function () {
		closeIdeasModal();
	} );
	$( document ).on( 'click', '#hsf-ideas-modal', function ( e ) {
		if ( e.target === this ) { closeIdeasModal(); } // click the backdrop to dismiss
	} );

	// --- Articles page: "Generate everything on this page" ----------------
	// Kicks off the full pipeline (article + carousel + video) for every draft
	// row shown, polls for progress, shows per-article errors, and can be stopped.
	var genAllTimer = null;
	var I18N = ( D && D.i18n ) || {};
	function t( key, tokens ) {
		var s = I18N[ key ] || '';
		if ( tokens ) { for ( var k in tokens ) { s = s.split( '{' + k + '}' ).join( tokens[ k ] ); } }
		return s;
	}
	function esc( str ) { return $( '<span>' ).text( str == null ? '' : str ).html(); }
	function stopGenAllTimer() { if ( genAllTimer ) { clearInterval( genAllTimer ); genAllTimer = null; } }
	function renderGenErrors( d ) {
		var $e = $( '#hsf-genall-errors' );
		var errs = ( d.items || [] ).filter( function ( it ) { return it.step === 'error'; } );
		if ( ! errs.length ) { $e.hide().empty(); return; }
		var html = '<strong>' + esc( t( 'genErrHead' ) ) + '</strong><ul>';
		errs.forEach( function ( it ) {
			var link = it.edit_url ? ' <a href="' + esc( it.edit_url ) + '" target="_blank" rel="noopener">' + esc( t( 'genErrOpen' ) ) + '</a>' : '';
			html += '<li><strong>' + esc( it.title || ( '#' + it.id ) ) + '</strong>: ' + esc( it.error || '' ) + link + '</li>';
		} );
		$e.html( html + '</ul>' ).show();
	}
	function renderGenAll( d ) {
		var $s = $( '#hsf-genall-status' );
		if ( ! d || typeof d.remaining === 'undefined' ) { return; }
		renderGenErrors( d );
		if ( d.limit_reached ) {
			// Monthly plan used up — stop trying and show a friendly note (no reload).
			stopGenAllTimer();
			$( '#hsf-genall-stop' ).hide();
			$( '#hsf-generate-all' ).prop( 'disabled', false );
			$s.text( d.message || t( 'genAllDone' ) ).css( 'color', '#007017' );
			return;
		}
		if ( d.remaining === 0 ) {
			stopGenAllTimer();
			$( '#hsf-genall-stop' ).hide();
			$( '#hsf-generate-all' ).prop( 'disabled', false );
			$s.text( d.errors ? t( 'genDoneErr', { e: d.errors } ) : t( 'genAllDone' ) )
				.css( 'color', d.errors ? '#b32d2e' : '#007017' );
			if ( ! d.errors ) { setTimeout( function () { window.location.reload(); }, 2500 ); }
			return;
		}
		var errSuffix = d.errors ? t( 'genErrSuffix', { e: d.errors } ) : '';
		var waiting = ( typeof d.waiting === 'number' ) ? d.waiting : Math.max( 0, d.remaining - d.working );
		$s.text( t( 'genProgress', {
			n: d.remaining, working: d.working, waiting: waiting, errors: errSuffix
		} ) ).css( 'color', '#996800' );
	}
	function tickGenAll() {
		post( 'historification_pipeline_tick', {} ).done( function ( res ) {
			if ( res && res.success ) { renderGenAll( res.data ); }
		} );
	}
	$( document ).on( 'click', '#hsf-generate-all', function () {
		var $btn = $( this );
		var $s = $( '#hsf-genall-status' );
		var ids = $( '.hsf-row-check' ).map( function () { return this.value; } ).get();
		if ( ! ids.length ) { $s.text( t( 'genNone' ) ).css( 'color', '#b32d2e' ); return; }
		var credits = ( ids.length * 155 ).toLocaleString();
		if ( ! window.confirm( t( 'genConfirm', { n: ids.length, credits: credits, nl: '\n\n' } ) ) ) { return; }
		$btn.prop( 'disabled', true );
		$( '#hsf-genall-stop' ).show();
		$s.text( t( 'genStarting' ) ).css( 'color', '#996800' );
		post( 'historification_generate_all', { ids: ids } )
			.done( function ( res ) {
				if ( res && res.success ) {
					renderGenAll( res.data );
					if ( ! genAllTimer ) { genAllTimer = setInterval( tickGenAll, 12000 ); }
				} else {
					$s.text( ( res && res.data && res.data.message ) || t( 'genFailStart' ) ).css( 'color', '#b32d2e' );
					$btn.prop( 'disabled', false );
					$( '#hsf-genall-stop' ).hide();
				}
			} )
			.fail( function () {
				$s.text( t( 'genFailStart' ) ).css( 'color', '#b32d2e' );
				$btn.prop( 'disabled', false );
				$( '#hsf-genall-stop' ).hide();
			} );
	} );
	// Resume tracking a batch that was already running when the page loaded (e.g.
	// the user refreshed). The run itself lives server-side; without this the bar
	// would look idle and the batch would only creep along on the WP-Cron fallback.
	( function resumeGenAll() {
		var $bar = $( '.hsf-genall-bar' );
		if ( ! $bar.length || String( $bar.data( 'active' ) ) !== '1' ) { return; }
		$( '#hsf-generate-all' ).prop( 'disabled', true );
		$( '#hsf-genall-stop' ).show();
		$( '#hsf-genall-status' ).text( t( 'genResuming' ) ).css( 'color', '#996800' );
		tickGenAll();
		if ( ! genAllTimer ) { genAllTimer = setInterval( tickGenAll, 12000 ); }
	} )();

	$( document ).on( 'click', '#hsf-genall-stop', function () {
		var $stop = $( this );
		$stop.prop( 'disabled', true );
		post( 'historification_pipeline_stop', {} ).always( function () {
			stopGenAllTimer();
			$stop.prop( 'disabled', false ).hide();
			$( '#hsf-generate-all' ).prop( 'disabled', false );
			$( '#hsf-genall-status' ).text( t( 'genStopped' ) ).css( 'color', '#646970' );
		} );
	} );

} )( jQuery );
