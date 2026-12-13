/* Riding in Cape Town: cards and map lines stay in step.
   Point at one (card or line) and it comes forward; choose it and the map moves there.
   The filter shows road rides, gravel rides or segments only. */
( function () {
	var still = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
	var canHover = ! window.matchMedia || window.matchMedia( '(hover: hover)' ).matches;

	document.querySelectorAll( '.cc-guide' ).forEach( function ( root ) {
		var stage = root.querySelector( '.cc-gmap__stage' ), svg = stage && stage.querySelector( 'svg' );
		if ( ! svg ) { return; }
		var MW = +svg.dataset.w, MH = +svg.dataset.h, unit = +root.dataset.unit || 10;
		var scale = root.querySelector( '.cc-gmap__scale' ), now = root.querySelector( '.cc-gmap__now' );
		var filters = root.querySelectorAll( '.cc-guide__filter button' );
		var items = {}, order = [];
		root.querySelectorAll( '.cc-gmap__l' ).forEach( function ( g ) {
			items[ g.dataset.item ] = { g: g, box: g.dataset.box.split( ',' ).map( Number ), type: g.dataset.type, home: g.parentNode };
			order.push( g.dataset.item );
		} );
		root.querySelectorAll( '.cc-gcard' ).forEach( function ( c ) { if ( items[ c.dataset.item ] ) { items[ c.dataset.item ].card = c; } } );

		var filter = 'all', sel = '', hover = '', view = svg.getAttribute( 'viewBox' ).split( /[ ,]+/ ).map( Number ), raf = 0;

		var stacked = '';

		function shown( id ) { return filter === 'all' || items[ id ].type === filter; }

		/* Put a line back where it was drawn: before the next line of its group that is still at home. */
		function restore( id ) {
			var it = items[ id ], next = null;
			for ( var i = order.indexOf( id ) + 1; i < order.length; i++ ) {
				if ( items[ order[ i ] ].home === it.home && items[ order[ i ] ].g.parentNode === it.home ) { next = items[ order[ i ] ].g; break; }
			}
			it.home.insertBefore( it.g, next );
		}

		/* The part of the map to show: the chosen item, or everything the filter lets through. */
		function goal() {
			var ids = sel ? [ sel ] : order.filter( shown ), b = [ 1e9, 1e9, -1e9, -1e9 ];
			ids.forEach( function ( id ) {
				var q = items[ id ].box;
				b = [ Math.min( b[ 0 ], q[ 0 ] ), Math.min( b[ 1 ], q[ 1 ] ), Math.max( b[ 2 ], q[ 2 ] ), Math.max( b[ 3 ], q[ 3 ] ) ];
			} );
			var r = stage.getBoundingClientRect(), W = r.width || 1, H = r.height || 1, small = W < 520;
			// Room for the name chip (bottom) and the labels at the edges, in screen pixels.
			var pad = { t: small ? 30 : 48, b: sel ? ( small ? 78 : 90 ) : ( small ? 30 : 48 ), x: small ? 30 : 56 };
			var bw = Math.max( b[ 2 ] - b[ 0 ], 1 ), bh = Math.max( b[ 3 ] - b[ 1 ], 1 );
			var s = Math.min( ( W - 2 * pad.x ) / bw, ( H - pad.t - pad.b ) / bh );   // pixels per map unit
			s = Math.min( s, 1.5 );                                                  // never closer than about 7 m to a pixel
			s = Math.max( s, Math.max( W / MW, H / MH ) );                           // never further out than the map reaches
			var w = W / s, h = H / s;
			var x = ( b[ 0 ] + b[ 2 ] ) / 2 - w / 2, y = ( b[ 1 ] + b[ 3 ] ) / 2 - ( pad.t + ( H - pad.t - pad.b ) / 2 ) / s;
			return [ Math.min( Math.max( x, 0 ), MW - w ), Math.min( Math.max( y, 0 ), MH - h ), w, h ];
		}

		function paint( v ) {
			view = v;
			svg.setAttribute( 'viewBox', v.map( function ( n ) { return Math.round( n * 10 ) / 10; } ).join( ' ' ) );
			var W = stage.clientWidth || 1, u = v[ 2 ] / W;                           // map units per pixel
			svg.style.setProperty( '--u', u.toFixed( 3 ) );
			svg.classList.toggle( 'is-near', u < 4.4 );
			svg.classList.toggle( 'is-far', u > 9 );
			if ( scale ) {
				var best = .5;
				[ .5, 1, 2, 5, 10, 20 ].forEach( function ( km ) { if ( km * 1000 / unit / u <= 110 ) { best = km; } } );
				scale.style.width = Math.round( best * 1000 / unit / u ) + 'px';
				scale.textContent = ( best < 1 ? '500 m' : best + ' km' );
			}
		}

		function move( jump ) {
			var to = goal(), from = view.slice(), t0 = 0;
			cancelAnimationFrame( raf );
			if ( jump || still ) { paint( to ); return; }
			var far = Math.abs( to[ 0 ] - from[ 0 ] ) + Math.abs( to[ 1 ] - from[ 1 ] ) + Math.abs( to[ 2 ] - from[ 2 ] );
			if ( far < 1 ) { paint( to ); return; }
			( function step( t ) {
				t0 = t0 || t;
				var k = Math.min( ( t - t0 ) / 650, 1 ), e = k < .5 ? 4 * k * k * k : 1 - Math.pow( -2 * k + 2, 3 ) / 2;
				// Zoom along the size's logarithm, so going from the whole Peninsula to one climb feels even.
				var w = Math.exp( Math.log( from[ 2 ] ) + ( Math.log( to[ 2 ] ) - Math.log( from[ 2 ] ) ) * e ), f = to[ 2 ] === from[ 2 ] ? e : ( w - from[ 2 ] ) / ( to[ 2 ] - from[ 2 ] );
				paint( [ from[ 0 ] + ( to[ 0 ] - from[ 0 ] ) * f, from[ 1 ] + ( to[ 1 ] - from[ 1 ] ) * f, w, from[ 3 ] + ( to[ 3 ] - from[ 3 ] ) * f ] );
				if ( k < 1 ) { raf = requestAnimationFrame( step ); }
			}( performance.now() ) );
		}

		function draw() {
			root.classList.toggle( 'has-focus', !! ( sel || hover ) );
			root.classList.toggle( 'has-sel', !! sel );
			order.forEach( function ( id ) {
				var it = items[ id ], on = id === sel, hv = id === hover;
				it.g.classList.toggle( 'is-on', on );
				it.g.classList.toggle( 'is-hover', hv );
				it.g.classList.toggle( 'is-off', ! shown( id ) );
				if ( it.card ) {
					it.card.classList.toggle( 'is-on', on );
					it.card.classList.toggle( 'is-hover', hv );
					it.card.hidden = ! shown( id );
					var b = it.card.querySelector( '.cc-gcard__name button' );
					if ( b ) { b.setAttribute( 'aria-pressed', on ? 'true' : 'false' ); }
				}
			} );
			// The chosen one is drawn last, above everything; the others in their drawing order. Only when the choice
			// changes: moving a line in the page while the pointer is on it restarts the hover and swallows the click.
			if ( sel !== stacked ) {
				if ( stacked && items[ stacked ] ) { restore( stacked ); }
				if ( sel ) { svg.querySelector( '.cc-gmap__lines' ).appendChild( items[ sel ].g ); }
				stacked = sel;
			}
			root.querySelectorAll( '.cc-guide__group' ).forEach( function ( grp ) { grp.hidden = ! grp.querySelector( '.cc-gcard:not([hidden])' ); } );
			if ( now ) {
				now.hidden = ! sel;
				if ( sel && items[ sel ].card ) {
					now.querySelector( 'b' ).textContent = items[ sel ].card.querySelector( '.cc-gcard__name' ).textContent;
					now.querySelector( 'span' ).textContent = items[ sel ].card.dataset.stats || '';
				}
			}
		}

		function choose( id, from ) {
			sel = sel === id ? '' : id;
			hover = '';
			draw();
			move();
			var card = sel && items[ sel ].card;
			if ( card && from === 'map' ) { card.scrollIntoView( { block: 'nearest', behavior: still ? 'auto' : 'smooth' } ); }
			// On a phone the map sits above the cards. If it has scrolled out of reach, bring the explorer back.
			if ( sel && from === 'card' ) {
				var r = stage.getBoundingClientRect();
				if ( r.top < 0 || r.bottom > window.innerHeight ) { root.scrollIntoView( { block: 'start', behavior: still ? 'auto' : 'smooth' } ); }
			}
		}

		order.forEach( function ( id ) {
			var it = items[ id ];
			var els = it.card ? [ it.g, it.card ] : [ it.g ];
			it.g.addEventListener( 'click', function () { choose( id, 'map' ); } );
			if ( it.card ) { it.card.addEventListener( 'click', function ( e ) { if ( ! e.target.closest( 'a' ) ) { choose( id, 'card' ); } } ); }
			// Touch screens fire mouseenter on a tap and never mouseleave: hover only where there is a pointer.
			if ( ! canHover ) { return; }
			els.forEach( function ( el ) {
				el.addEventListener( 'mouseenter', function () { hover = id; draw(); } );
				el.addEventListener( 'mouseleave', function () { if ( hover === id ) { hover = ''; draw(); } } );
			} );
		} );
		if ( now ) { now.querySelector( 'button' ).addEventListener( 'click', function () { sel = ''; draw(); move(); } ); }
		filters.forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				filter = b.dataset.filter;
				filters.forEach( function ( x ) { x.setAttribute( 'aria-pressed', x === b ? 'true' : 'false' ); } );
				if ( sel && ! shown( sel ) ) { sel = ''; }
				draw();
				move();
			} );
		} );

		/* What stays stuck at the top of the window (the admin bar, the site header if it sticks): the map goes below it. */
		function stuck() {
			var top = 0, bar = document.getElementById( 'wpadminbar' ), head = document.querySelector( 'header.top' );
			if ( bar && getComputedStyle( bar ).position === 'fixed' ) { top += bar.offsetHeight; }
			if ( head && getComputedStyle( head ).position === 'sticky' && head.parentElement.offsetHeight > head.offsetHeight + 1 ) { top += head.offsetHeight; }
			root.style.setProperty( '--g-top', top + 'px' );
		}
		stuck();
		window.addEventListener( 'resize', stuck );
		if ( 'ResizeObserver' in window ) { new ResizeObserver( function () { move( true ); } ).observe( stage ); }
		window.addEventListener( 'orientationchange', function () { move( true ); } );
		draw();
		move( true );
	} );
}() );
