<?php
/**
 * Riding in Cape Town: the newcomer's guide.
 *
 * [cc_ride_guide] draws a house-style map of the Peninsula with our rides and the segments on it,
 * next to a card for each. Pointing at a card brings its line forward, choosing it moves the map
 * there, and the same works from the map. The filter shows road, gravel or segments only.
 *
 * The words on the cards can be changed on the page itself: put a [cc_guide_item] for the ride
 * inside [cc_ride_guide] and whatever it sets replaces the text below. Leave one out and it
 * keeps the text from here.
 *
 *   [cc_ride_guide]
 *   [cc_guide_item id="chappies" name="Chappies and Back" terrain="…" vibe="…"]One or two sentences.[/cc_guide_item]
 *   [/cc_ride_guide]
 *
 * The map itself (coast, contour lines, the routes, where a segment starts and ends) is built
 * from the route files and terrain data into inc/guide/map.json, along with each item's numbers
 * (distance, climbing, average grade) as Strava shows them. Nothing is fetched when the page loads.
 */

defined( 'ABSPATH' ) || exit;

define( 'CC_GUIDE_SLUG', 'riding-in-cape-town' );

/** The map data: land, items (rides and segments) and place names, in map units. */
function cc_guide_map() {
	static $map = null;
	if ( null === $map ) {
		$file = get_theme_file_path( 'inc/guide/map.json' );
		$map  = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array();
		$map  = is_array( $map ) ? $map : array();
	}
	return $map;
}

/** What each card says unless the page says otherwise. */
function cc_guide_words() {
	return array(
		'best-of-ct'         => array(
			'name'    => 'The Best of CT',
			'terrain' => 'Tarmac, major climbs, coastal rollers',
			'vibe'    => 'Epic · Full-day endurance',
			'text'    => 'One huge day in the saddle, but you will see everything Cape Town riding has to offer.',
		),
		'town-sunrise'       => array(
			'name'    => 'The Town Sunrise Ride',
			'terrain' => 'City and coastal tarmac, punchy climbs',
			'vibe'    => 'Short · Scenic',
			'text'    => 'Short loop with the absolute best early-morning views over the city and ocean.',
		),
		'mental-athletic'    => array(
			'name'    => 'The Mental Athletic Challenge',
			'terrain' => 'Dirt tracks, jeep tracks, rugged climbs',
			'vibe'    => 'Challenging · Adventure',
			'text'    => 'The best of Cape Town explored on a gravel bike.',
		),
		'chappies'           => array(
			'name'    => 'Chappies and Back',
			'terrain' => 'Iconic coastal tarmac climb',
			'vibe'    => 'Classic · Club staple',
			'text'    => 'Our official FAR route out along Chapman’s Peak and back.',
		),
		'gravel-group'       => array(
			'name'    => 'The Gravel Group Ride',
			'terrain' => 'Mixed off-road and gravel trails',
			'vibe'    => 'Social · Not easy',
			'text'    => 'A social group spin that still packs a punch. It shares plenty of overlap with the Mental Athletic Challenge.',
		),
		'hotel-suikerbossie' => array(
			'name' => 'Hotel - Suikerbossie Top',
			'text' => 'South along Victoria Road, from the Twelve Apostles Hotel to the top of Suikerbossie.',
		),
		'chappies-hout-bay'  => array(
			'name' => 'From Bottom to Top of Chappies (Hout Bay Side)',
			'text' => 'Chapman’s Peak Drive, from the foot in Hout Bay to the top.',
		),
		'suikerbossie-south' => array(
			'name' => 'Suikerbossie (South Side)',
			'text' => 'Out of Hout Bay and straight up: the last big climb of the Cycle Tour.',
		),
		'the-scorpion'       => array(
			'name' => 'The Scorpion',
			'text' => 'Up Kloof Road to Kloof Nek, out to Signal Hill and back, then Tafelberg Road to its end.',
		),
		'the-glen'           => array(
			'name' => 'The Glen',
			'text' => 'Kloof Road through the Glen, from above Clifton up to Kloof Nek. Short and steep.',
		),
	);
}

/** "Road", "Gravel", "Segment". */
function cc_guide_type_label( $type ) {
	$labels = array( 'road' => 'Road', 'gravel' => 'Gravel', 'segment' => 'Segment' );
	return $labels[ $type ] ?? ucfirst( (string) $type );
}

/** A short sample of the line as it is drawn on the map, for pills, cards and the filter. */
function cc_guide_swatch( $type ) {
	return '<svg class="cc-guide__sw is-' . esc_attr( $type ) . '" viewBox="0 0 26 10" aria-hidden="true" focusable="false">'
		. ( 'segment' === $type ? '<path class="cc-guide__sw-case" d="M3 5H23"/>' : '' ) . '<path class="cc-guide__sw-line" d="M3 5H23"/></svg>';
}

/** 169.9 → "170 km", 4.2 → "4.2 km". */
function cc_guide_km( $km, $kind ) {
	return ( 'ride' === $kind ? number_format( round( (float) $km ) ) : number_format( (float) $km, 1 ) ) . ' km';
}

// Texts set on the page, collected while the outer shortcode runs.
$GLOBALS['cc_guide_items'] = array();

add_shortcode( 'cc_guide_item', function ( $atts, $content = '' ) {
	$atts = shortcode_atts( array( 'id' => '', 'name' => '', 'terrain' => '', 'vibe' => '', 'link' => '' ), $atts, 'cc_guide_item' );
	$id   = sanitize_key( $atts['id'] );
	if ( '' === $id ) {
		return '';
	}
	$set  = array_filter( array(
		'name'    => trim( (string) $atts['name'] ),
		'terrain' => trim( (string) $atts['terrain'] ),
		'vibe'    => trim( (string) $atts['vibe'] ),
		'link'    => trim( (string) $atts['link'] ),
		'text'    => trim( wp_strip_all_tags( (string) $content ) ),
	), 'strlen' );
	$GLOBALS['cc_guide_items'][ $id ] = $set;
	return '';
} );

add_shortcode( 'cc_ride_guide', function ( $atts, $content = '' ) {
	$atts = shortcode_atts( array(
		'rides'    => 'Top 5 rides',
		'segments' => 'Segments that matter in town',
		'label'    => 'Map of the Cape Peninsula with our rides and segments',
	), $atts, 'cc_ride_guide' );
	$map  = cc_guide_map();
	if ( empty( $map['items'] ) ) {
		return '';
	}
	$GLOBALS['cc_guide_items'] = array();
	do_shortcode( (string) $content );
	$set   = $GLOBALS['cc_guide_items'];
	$words = cc_guide_words();
	$W     = (int) $map['w'];
	$H     = (int) $map['h'];

	// Each item with its words. The page wins over the defaults, field by field.
	$items = array();
	foreach ( $map['items'] as $it ) {
		$w       = array_merge( $words[ $it['id'] ] ?? array(), $set[ $it['id'] ] ?? array() );
		$items[] = array_merge( $it, array(
			'name'    => $w['name'] ?? $it['id'],
			'terrain' => $w['terrain'] ?? '',
			'vibe'    => $w['vibe'] ?? '',
			'text'    => $w['text'] ?? '',
			'link'    => ! empty( $w['link'] ) ? $w['link'] : ( $it['strava'] ?? '' ),
		) );
	}

	// The first view, before the script takes over: everything, with room around it.
	$x0 = min( array_map( function ( $i ) { return $i['box'][0]; }, $items ) );
	$y0 = min( array_map( function ( $i ) { return $i['box'][1]; }, $items ) );
	$x1 = max( array_map( function ( $i ) { return $i['box'][2]; }, $items ) );
	$y1 = max( array_map( function ( $i ) { return $i['box'][3]; }, $items ) );
	$pd = (int) round( ( $y1 - $y0 ) * .08 );
	$vb = array( max( 0, $x0 - $pd * 4 ), max( 0, $y0 - $pd ), min( $W, $x1 - $x0 + $pd * 8 ), min( $H, $y1 - $y0 + $pd * 2 ) );

	// Lines. Long rides first, so the short ones lie on top and can be pointed at. Segments go underneath,
	// as a band the ride's own line runs through.
	$lines = array( 'segment' => '', 'ride' => '' );
	$order = $items;
	usort( $order, function ( $a, $b ) { return $b['km'] <=> $a['km']; } );
	foreach ( $order as $it ) {
		$d = esc_attr( $it['d'] );
		$lines[ $it['kind'] ] .= '<g class="cc-gmap__l is-' . esc_attr( $it['type'] ) . '" data-item="' . esc_attr( $it['id'] ) . '" data-type="' . esc_attr( $it['type'] ) . '" data-box="' . esc_attr( implode( ',', $it['box'] ) ) . '">'
			. '<title>' . esc_html( $it['name'] ) . '</title>'
			. '<path class="cc-gmap__hit" d="' . $d . '"/>'
			. ( 'segment' === $it['kind'] ? '<path class="cc-gmap__case" d="' . $d . '"/>' : '' )
			. '<path class="cc-gmap__line" d="' . $d . '"/></g>';
	}

	// Names. Towns get a dot, peaks a small triangle, areas and water just the word.
	$names = '';
	foreach ( $map['places'] ?? array() as $p ) {
		$cls    = 'cc-gmap__n is-' . esc_attr( $p['k'] ) . ' is-t' . (int) $p['t'] . ' is-' . esc_attr( $p['a'] );
		$anchor = 'end' === $p['a'] ? 'end' : ( 'middle' === $p['a'] ? 'middle' : 'start' );
		$names .= '<g class="' . $cls . '">'
			. ( in_array( $p['k'], array( 'town', 'peak' ), true ) ? '<path class="cc-gmap__dot" d="M' . (int) $p['x'] . ' ' . (int) $p['y'] . 'h.01"/>' : '' )
			. '<text x="' . (int) $p['x'] . '" y="' . (int) $p['y'] . '" text-anchor="' . $anchor . '">' . esc_html( $p['n'] ) . '</text></g>';
	}
	$sx = (int) ( $map['start'][0] ?? 0 );
	$sy = (int) ( $map['start'][1] ?? 0 );
	$names .= '<g class="cc-gmap__n is-startpin is-t0 is-start"><path class="cc-gmap__dot" d="M' . $sx . ' ' . $sy . 'h.01"/><path class="cc-gmap__dot is-core" d="M' . $sx . ' ' . $sy . 'h.01"/>'
		. '<text x="' . $sx . '" y="' . $sy . '" text-anchor="start">Start: Sea Point</text></g>';

	$svg = '<svg viewBox="' . esc_attr( implode( ' ', $vb ) ) . '" preserveAspectRatio="xMidYMid slice" role="img" aria-label="' . esc_attr( $atts['label'] ) . '" data-w="' . $W . '" data-h="' . $H . '" style="--u:' . round( $vb[2] / 640, 3 ) . '">'
		. '<g class="cc-gmap__land"><path class="cc-gmap__ground" fill-rule="evenodd" d="' . esc_attr( $map['land'] ) . '"/><path class="cc-gmap__lake" fill-rule="evenodd" d="' . esc_attr( $map['lakes'] ) . '"/>'
		. '<path class="cc-gmap__c" d="' . esc_attr( $map['c'] ) . '"/><path class="cc-gmap__c is-idx" d="' . esc_attr( $map['ci'] ) . '"/></g>'
		. '<g class="cc-gmap__lines"><g class="cc-gmap__segs">' . $lines['segment'] . '</g><g class="cc-gmap__rides">' . $lines['ride'] . '</g></g>'
		. '<g class="cc-gmap__names" aria-hidden="true">' . $names . '</g></svg>';

	// Filter.
	$filter = '<div class="cc-guide__filter" role="group" aria-label="Show on the map">';
	foreach ( array( 'all' => 'All', 'road' => 'Road', 'gravel' => 'Gravel', 'segment' => 'Segments' ) as $key => $label ) {
		$filter .= '<button type="button" data-filter="' . $key . '" aria-pressed="' . ( 'all' === $key ? 'true' : 'false' ) . '">' . ( 'all' === $key ? '' : cc_guide_swatch( $key ) ) . esc_html( $label ) . '</button>';
	}
	$filter .= '</div>';

	// Cards.
	$cards = array( 'ride' => '', 'segment' => '' );
	$n     = array( 'ride' => 0, 'segment' => 0 );
	foreach ( $items as $it ) {
		$kind = $it['kind'];
		$n[ $kind ]++;
		$tags = '<span class="cc-gcard__type">' . cc_guide_swatch( $it['type'] ) . esc_html( cc_guide_type_label( $it['type'] ) ) . '</span>';
		foreach ( array_filter( array_map( 'trim', preg_split( '/\s*[·|]\s*/u', (string) $it['vibe'] ) ) ) as $v ) {
			$tags .= '<span>' . esc_html( $v ) . '</span>';
		}
		$stats = '<b>' . esc_html( cc_guide_km( $it['km'], $kind ) ) . '</b>';
		if ( 'ride' === $kind ) {
			$stats .= '<b>' . esc_html( number_format( (float) $it['up'] ) ) . ' m up</b>';
		} else {
			$stats .= '<b>' . esc_html( number_format( (float) $it['grade'], 1 ) ) . '% average</b>';
		}
		$card  = '<article class="cc-gcard is-' . esc_attr( $it['type'] ) . ' is-' . esc_attr( $kind ) . '" data-item="' . esc_attr( $it['id'] ) . '" data-type="' . esc_attr( $it['type'] ) . '" data-stats="' . esc_attr( wp_strip_all_tags( str_replace( '</b><b>', ' · ', $stats ) ) ) . '">'
			. '<p class="cc-gcard__n">' . sprintf( '%02d', $n[ $kind ] ) . '</p>'
			. '<h3 class="cc-gcard__name"><button type="button" aria-pressed="false">' . esc_html( $it['name'] ) . '</button></h3>'
			. '<p class="cc-ride__tags cc-gcard__tags">' . $tags . '</p>'
			. '<p class="cc-gcard__stats">' . $stats . '</p>'
			. ( ! empty( $it['profile'] ) ? '<svg class="cc-gcard__prof" viewBox="0 0 300 36" preserveAspectRatio="none" aria-hidden="true" focusable="false"><path class="cc-gcard__prof-fill" d="' . esc_attr( $it['profile'] ) . 'L300 36L0 36Z"/><path class="cc-gcard__prof-line" d="' . esc_attr( $it['profile'] ) . '"/></svg>' : '' )
			. ( '' !== $it['text'] ? '<p class="cc-gcard__text">' . esc_html( $it['text'] ) . '</p>' : '' )
			. ( '' !== $it['terrain'] ? '<ul class="cc-ride__facts cc-gcard__facts"><li><strong>Terrain</strong> ' . esc_html( $it['terrain'] ) . '</li></ul>' : '' )
			. ( '' !== $it['link'] ? '<p class="cc-gcard__more"><a href="' . esc_url( $it['link'] ) . '" target="_blank" rel="noreferrer noopener">View on Strava ↗</a></p>' : '' )
			. '</article>';
		$cards[ $kind ] .= $card;
	}

	return '<section class="cc-guide" data-unit="' . esc_attr( (string) ( $map['unit_m'] ?? 10 ) ) . '">'
		. '<div class="cc-guide__pin">' . $filter
		. '<figure class="cc-gmap"><div class="cc-gmap__stage">' . $svg
		. '<span class="cc-gmap__north" aria-hidden="true">N</span>'
		. '<span class="cc-gmap__scale" aria-hidden="true">5 km</span>'
		. '<div class="cc-gmap__now" hidden><p><b></b><span></span></p><button type="button">All routes</button></div>'
		. '</div><figcaption class="cc-gmap__src">Heights: SRTM, NASA and CGIAR-CSI. Water: ASTER Water Bodies, NASA and METI. Routes: Community Connect, drawn on © OpenStreetMap contributors.</figcaption></figure></div>'
		. '<div class="cc-guide__list">'
		. '<div class="cc-guide__group" data-kind="ride"><h2 class="cc-guide__h">' . esc_html( $atts['rides'] ) . '</h2>' . $cards['ride'] . '</div>'
		. '<div class="cc-guide__group" data-kind="segment"><h2 class="cc-guide__h">' . esc_html( $atts['segments'] ) . '</h2>' . $cards['segment'] . '</div>'
		. '</div></section>';
} );

// Styles and script only where the guide is on the page.
add_action( 'wp_enqueue_scripts', function () {
	$post = is_singular() ? get_post() : null;
	if ( ! $post || ! has_shortcode( (string) $post->post_content, 'cc_ride_guide' ) ) {
		return;
	}
	wp_enqueue_style( 'cc-guide', get_theme_file_uri( 'assets/css/guide.css' ), array( 'community-connect' ), CC_THEME_VERSION );
	wp_enqueue_script( 'cc-guide', get_theme_file_uri( 'assets/js/guide.js' ), array(), CC_THEME_VERSION, true );
}, 20 );

/** Is the guide page published? The menu link and the header's six-link layout wait for it. */
function cc_guide_is_live() {
	static $live = null;
	if ( null === $live ) {
		$page = get_page_by_path( CC_GUIDE_SLUG );
		$live = $page && 'publish' === $page->post_status;
	}
	return $live;
}

// The menu shows "Ride Cape Town" only once the page is published, so the theme can ship before the page does.
add_filter( 'render_block', function ( $html, $block ) {
	if ( 'core/navigation-link' !== ( $block['blockName'] ?? '' ) || false === strpos( (string) ( $block['attrs']['url'] ?? '' ), '/' . CC_GUIDE_SLUG . '/' ) ) {
		return $html;
	}
	return cc_guide_is_live() ? $html : '';
}, 10, 2 );

// Six links need a little more room in the header: see assets/css/guide-nav.css.
add_filter( 'body_class', function ( $classes ) {
	if ( cc_guide_is_live() ) {
		$classes[] = 'cc-nav-6';
	}
	return $classes;
} );
add_action( 'wp_enqueue_scripts', function () {
	if ( cc_guide_is_live() ) {
		wp_enqueue_style( 'cc-guide-nav', get_theme_file_uri( 'assets/css/guide-nav.css' ), array( 'community-connect' ), CC_THEME_VERSION );
	}
}, 20 );
