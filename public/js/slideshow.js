/**
 * Historification — Ken Burns "Visual Summary" slideshow.
 * Vanilla port of the old obelisk article-page player: two crossfading
 * layers, five Ken Burns directions, punchline overlay, counter, scrub
 * bar and pause/resume. Data arrives via window.HistorificationSlideshow.
 */
( function () {
	'use strict';

	var data = window.HistorificationSlideshow || {};
	var images = ( data.images || [] ).filter( Boolean ).slice( 0, 10 );
	var punchlines = data.punchlines || [];
	if ( images.length < 2 ) {
		return;
	}

	var ANIMS = [ 'hsf-asl-tl', 'hsf-asl-tr', 'hsf-asl-bl', 'hsf-asl-br', 'hsf-asl-zoom' ];
	var DURATION = 8000; // ms per slide
	var FADE = 900;      // ms crossfade

	var la = document.getElementById( 'hsf-asl-layer-a' );
	var lb = document.getElementById( 'hsf-asl-layer-b' );
	var imgA = document.getElementById( 'hsf-asl-img-a' );
	var imgB = document.getElementById( 'hsf-asl-img-b' );
	var plEl = document.getElementById( 'hsf-asl-punchline' );
	var ctrEl = document.getElementById( 'hsf-asl-counter' );
	var scrub = document.getElementById( 'hsf-asl-scrub' );
	var scrubFill = document.getElementById( 'hsf-asl-scrub-fill' );
	var pauseBtn = document.getElementById( 'hsf-asl-pause' );
	if ( ! la || ! imgA ) {
		return;
	}

	var curIdx = 0;
	var aFront = true;
	var paused = false;
	var timeBase = 0;
	var pausedAt = 0;
	var nextTimer = null;
	var plHideTimer = null;

	function elapsed() {
		return ( paused ? pausedAt : performance.now() ) - timeBase;
	}

	function scrubTick() {
		if ( scrubFill && ! paused ) {
			scrubFill.style.width = Math.min( 100, ( elapsed() / DURATION ) * 100 ) + '%';
		}
		requestAnimationFrame( scrubTick );
	}

	function applyKB( img, i, dur ) {
		img.src = images[ i ];
		img.style.animation = 'none';
		void img.offsetWidth; // restart the CSS animation
		img.style.animation = ANIMS[ i % ANIMS.length ] + ' ' + ( ( dur || DURATION ) / 1000 ) + 's ease-in-out forwards';
	}

	function showPunchline( pl ) {
		plEl.textContent = pl || '';
		plEl.style.opacity = '0';
		clearTimeout( plHideTimer );
		if ( pl ) {
			setTimeout( function () {
				if ( ! paused ) {
					plEl.style.opacity = '1';
				}
			}, 600 );
			plHideTimer = setTimeout( function () {
				plEl.style.opacity = '0';
			}, DURATION - 1400 );
		}
	}

	function show( idx, incomingLayer, incomingImg, outgoingLayer ) {
		applyKB( incomingImg, idx );
		ctrEl.textContent = ( idx + 1 ) + ' / ' + images.length;
		timeBase = performance.now();
		scrubFill.style.width = '0%';
		showPunchline( punchlines[ idx ] || '' );

		incomingLayer.style.transition = 'none';
		incomingLayer.style.opacity = '0';
		void incomingLayer.offsetWidth;
		incomingLayer.style.transition = 'opacity ' + ( FADE / 1000 ) + 's ease-in-out';
		incomingLayer.style.opacity = '1';

		if ( outgoingLayer ) {
			outgoingLayer.style.transition = 'opacity ' + ( FADE / 1000 ) + 's ease-in-out';
			outgoingLayer.style.opacity = '0';
		}
	}

	function advance() {
		if ( paused ) {
			return;
		}
		curIdx = ( curIdx + 1 ) % images.length;
		show( curIdx, aFront ? lb : la, aFront ? imgB : imgA, aFront ? la : lb );
		aFront = ! aFront;
		nextTimer = setTimeout( advance, DURATION );
	}

	function jumpTo( idx ) {
		clearTimeout( nextTimer );
		curIdx = idx % images.length;
		show( curIdx, aFront ? lb : la, aFront ? imgB : imgA, aFront ? la : lb );
		aFront = ! aFront;
		if ( ! paused ) {
			nextTimer = setTimeout( advance, DURATION );
		}
	}

	pauseBtn.addEventListener( 'click', function () {
		paused = ! paused;
		if ( paused ) {
			pausedAt = performance.now();
			clearTimeout( nextTimer );
			clearTimeout( plHideTimer );
			[ imgA, imgB ].forEach( function ( img ) {
				img.style.animationPlayState = 'paused';
			} );
			pauseBtn.classList.add( 'is-paused' ); // CSS draws the play triangle
			pauseBtn.title = 'Play';
		} else {
			timeBase += performance.now() - pausedAt;
			[ imgA, imgB ].forEach( function ( img ) {
				img.style.animationPlayState = 'running';
			} );
			nextTimer = setTimeout( advance, Math.max( 400, DURATION - elapsed() ) );
			pauseBtn.classList.remove( 'is-paused' ); // CSS draws the pause bars
			pauseBtn.title = 'Pause';
		}
	} );

	scrub.addEventListener( 'click', function ( e ) {
		var rect = scrub.getBoundingClientRect();
		var frac = ( e.clientX - rect.left ) / rect.width;
		jumpTo( Math.floor( frac * images.length ) );
	} );

	// First slide.
	show( curIdx, la, imgA, null );
	aFront = true;
	ctrEl.textContent = '1 / ' + images.length;
	nextTimer = setTimeout( advance, DURATION );
	requestAnimationFrame( scrubTick );
} )();
