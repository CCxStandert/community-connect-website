/* Race stories: results tabs, women/men filter, rider search, Hall of Pain search. */
( function () {
	var LIMIT = 15;
	function norm( s ) { return ( s || '' ).toLowerCase().normalize( 'NFD' ).replace( /[̀-ͯ]/g, '' ).trim(); }

	document.querySelectorAll( '.cc-rres' ).forEach( function ( box ) {
		var tabs = box.querySelectorAll( '[role=tab]' ), segs = box.querySelectorAll( '.cc-rres__seg button' );
		var input = box.querySelector( 'input[type=search]' ), more = box.querySelector( '.cc-rres__all' );
		var g = '', open = false;
		function pane() { return box.querySelector( '.cc-rres__pane:not([hidden])' ); }
		function draw() {
			var q = norm( input.value ), shown = 0, total = 0;
			pane().querySelectorAll( 'tbody tr' ).forEach( function ( tr ) {
				var ok = ( ! g || tr.dataset.g === g ) && ( ! q || tr.dataset.q.indexOf( q ) > -1 );
				if ( ok ) { total++; }
				var vis = ok && ( open || q || total <= LIMIT );
				tr.hidden = ! vis;
				if ( vis ) { shown++; }
			} );
			box.classList.toggle( 'is-men', g === 'M' );
			box.classList.toggle( 'is-women', g === 'W' );
			more.hidden = open || q || total <= LIMIT;
			more.textContent = 'Show all ' + total + ' riders';
		}
		function pick( y ) {
			tabs.forEach( function ( t ) {
				var on = t.dataset.year === y;
				t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				t.tabIndex = on ? 0 : -1;
				document.getElementById( t.getAttribute( 'aria-controls' ) ).hidden = ! on;
			} );
			open = false;
			draw();
		}
		tabs.forEach( function ( t, i ) {
			t.addEventListener( 'click', function () { pick( t.dataset.year ); } );
			t.addEventListener( 'keydown', function ( e ) {
				var d = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
				if ( d ) { var n = tabs[ ( i + d + tabs.length ) % tabs.length ]; n.focus(); pick( n.dataset.year ); }
			} );
		} );
		segs.forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				g = b.dataset.g;
				segs.forEach( function ( x ) { x.setAttribute( 'aria-pressed', x === b ? 'true' : 'false' ); } );
				draw();
			} );
		} );
		input.addEventListener( 'input', draw );
		more.addEventListener( 'click', function () { open = true; draw(); } );
		// "All 2023 results" links in the edition recaps jump here with that year open.
		document.querySelectorAll( '[data-race-year]' ).forEach( function ( a ) {
			a.addEventListener( 'click', function () { pick( a.dataset.raceYear ); } );
		} );
		pick( tabs[ 0 ].dataset.year );
	} );

	document.querySelectorAll( '.cc-hop' ).forEach( function ( box ) {
		var input = box.querySelector( 'input[type=search]' ), more = box.querySelector( '.cc-hop__all' ), open = false;
		var items = box.querySelectorAll( '.cc-hop__list li' );
		function draw() {
			var q = norm( input.value ), n = 0;
			items.forEach( function ( li ) {
				var ok = ! q || li.dataset.q.indexOf( q ) > -1;
				if ( ok ) { n++; }
				li.hidden = ! ( ok && ( open || q || n <= 25 ) );
			} );
			more.hidden = open || !! q;
		}
		input.addEventListener( 'input', draw );
		more.addEventListener( 'click', function () { open = true; draw(); } );
		draw();
	} );
}() );

/* Route map: point at a route (on the map, in the key or on its card) to bring it forward. */
( function () {
	document.querySelectorAll( '.cc-rmap' ).forEach( function ( fig ) {
		function on( key ) {
			fig.classList.toggle( 'is-focus', !! key );
			fig.querySelectorAll( '[data-route]' ).forEach( function ( el ) { el.classList.toggle( 'is-on', el.dataset.route === key ); } );
			document.querySelectorAll( '.cc-rroute[data-route]' ).forEach( function ( c ) { c.classList.toggle( 'is-on', c.dataset.route === key ); } );
		}
		document.querySelectorAll( '.cc-rmap [data-route], .cc-rroute[data-route]' ).forEach( function ( el ) {
			el.addEventListener( 'mouseenter', function () { on( el.dataset.route ); } );
			el.addEventListener( 'mouseleave', function () { on( '' ); } );
			el.addEventListener( 'focus', function () { on( el.dataset.route ); } );
			el.addEventListener( 'blur', function () { on( '' ); } );
		} );
	} );
}() );
