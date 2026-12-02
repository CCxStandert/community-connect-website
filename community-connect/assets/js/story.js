/* Story sliders: a full-bleed photo run with arrows, dashes and a pause button (after standert.de). */
( function () {
	var still = window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
	var ARW = function ( d ) { return '<svg viewBox="0 0 20 20" aria-hidden="true"><path d="' + ( d < 0 ? 'M17 10H3M8 5 3 10l5 5' : 'M3 10h14M12 5l5 5-5 5' ) + '" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>'; };
	var PAUSE = '<svg viewBox="0 0 12 12" aria-hidden="true"><path d="M3 1.5v9M9 1.5v9" stroke="currentColor" stroke-width="2.4"/></svg>';
	var PLAY = '<svg viewBox="0 0 12 12" aria-hidden="true"><path d="M3 1.5l7 4.5-7 4.5z" fill="currentColor"/></svg>';
	document.querySelectorAll( '.cc-slider' ).forEach( function ( track ) {
		var slides = track.querySelectorAll( ':scope > .wp-block-image' );
		if ( slides.length < 2 ) { return; }
		var wrap = document.createElement( 'div' );
		wrap.className = 'cc-slidewrap';
		wrap.setAttribute( 'role', 'region' );
		wrap.setAttribute( 'aria-roledescription', 'carousel' );
		wrap.setAttribute( 'aria-label', 'Photos' );
		track.parentNode.insertBefore( wrap, track );
		wrap.appendChild( track );
		var i = 0, timer = null, playing = ! still;
		function go( n, smooth ) {
			i = ( n + slides.length ) % slides.length;
			track.scrollTo( { left: i * track.clientWidth, behavior: smooth === false ? 'auto' : 'smooth' } );
		}
		function btn( cls, html, label, fn ) {
			var b = document.createElement( 'button' );
			b.type = 'button'; b.className = cls; b.innerHTML = html; b.setAttribute( 'aria-label', label );
			b.addEventListener( 'click', fn );
			wrap.appendChild( b );
			return b;
		}
		btn( 'cc-slider__btn cc-slider__btn--prev', ARW( -1 ), 'Previous photo', function () { stop(); go( i - 1 ); } );
		btn( 'cc-slider__btn cc-slider__btn--next', ARW( 1 ), 'Next photo', function () { stop(); go( i + 1 ); } );
		var dots = document.createElement( 'div' );
		dots.className = 'cc-slider__dots';
		slides.forEach( function ( s, n ) {
			var d = document.createElement( 'button' );
			d.type = 'button'; d.setAttribute( 'aria-label', 'Photo ' + ( n + 1 ) + ' of ' + slides.length );
			d.addEventListener( 'click', function () { stop(); go( n ); } );
			dots.appendChild( d );
		} );
		wrap.appendChild( dots );
		var pause = btn( 'cc-slider__pause', PAUSE, 'Pause', function () { if ( playing ) { stop(); } else { playing = true; tick(); paint(); } } );
		function paint() {
			dots.querySelectorAll( 'button' ).forEach( function ( d, n ) { d.setAttribute( 'aria-current', n === i ? 'true' : 'false' ); } );
			pause.innerHTML = playing ? PAUSE : PLAY;
			pause.setAttribute( 'aria-label', playing ? 'Pause' : 'Play' );
		}
		function tick() { clearInterval( timer ); if ( playing ) { timer = setInterval( function () { go( i + 1 ); }, 5000 ); } }
		function stop() { playing = false; clearInterval( timer ); paint(); }
		var t;
		track.addEventListener( 'scroll', function () {
			clearTimeout( t );
			t = setTimeout( function () { i = Math.round( track.scrollLeft / track.clientWidth ); paint(); }, 80 );
		}, { passive: true } );
		track.addEventListener( 'pointerdown', stop, { passive: true } );
		window.addEventListener( 'resize', function () { go( i, false ); } );
		// Only run while on screen.
		if ( 'IntersectionObserver' in window ) {
			new IntersectionObserver( function ( es ) { es.forEach( function ( e ) { if ( e.isIntersecting ) { tick(); } else { clearInterval( timer ); } } ); } ).observe( wrap );
		} else { tick(); }
		paint();
	} );
} )();
