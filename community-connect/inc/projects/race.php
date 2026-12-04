<?php
/**
 * Race stories: routes, edition recaps, results and the Hall of Pain.
 *
 * Everything reads one JSON blob on the story, meta `_cc_p_race`:
 *   routes   [ { name, tag, km, gain, gravel, start, refuel, cutoff, note, status, profile? } ]
 *   editions { "2023": { n, date, route, weather, note, film? } }
 *   results  { "2023": [ { p, no, n, g, c, t, s } ] }   p = position within gender, g = M|W, s = DNF|OTL
 *   hop      [ { r, n, g, t, wr } ]                      the Hall of Pain, ranked; wr = women's rank
 *   hop_label, map_label  strings                      the Hall of Pain eyebrow, the map's accessible name
 *   map_icon { file, lat, lon }                         an icon from assets/images/logos dropped on the map
 *
 * Shortcodes: [cc_race_routes] [cc_race_edition y="2023"] [cc_race_results] [cc_race_hop] [cc_film url="" title=""]
 *
 * @package community-connect
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', function () {
	// The landscape under the route map: contours, water, rivers and roads, in lat/lon (built in the browser from open terrain and OpenStreetMap data).
	register_post_meta( 'cc_project', '_cc_p_land', array(
		'type'          => 'string',
		'single'        => true,
		'show_in_rest'  => true,
		'auth_callback' => function ( $allowed, $key, $post_id ) {
			return current_user_can( 'edit_post', $post_id );
		},
	) );
	register_post_meta( 'cc_project', '_cc_p_race', array(
		'type'          => 'string',
		'single'        => true,
		'show_in_rest'  => true,
		'auth_callback' => function ( $allowed, $key, $post_id ) {
			return current_user_can( 'edit_post', $post_id );
		},
	) );
}, 20 );

/** The race data of the story being shown. */
function cc_race_data() {
	static $cache = array();
	$id = get_the_ID();
	if ( ! isset( $cache[ $id ] ) ) {
		$d             = json_decode( (string) get_post_meta( $id, '_cc_p_race', true ), true );
		$cache[ $id ]  = is_array( $d ) ? $d : array();
	}
	return $cache[ $id ];
}

/** Scripts for tabs, filters and search, only on pages that use them. */
function cc_race_assets() {
	wp_enqueue_script( 'cc-race', get_theme_file_uri( 'assets/js/race.js' ), array(), wp_get_theme()->get( 'Version' ), array( 'in_footer' => true, 'strategy' => 'defer' ) );
}

/** "6:04:26" → seconds, for gaps. */
function cc_race_secs( $t ) {
	$p = array_map( 'intval', explode( ':', (string) $t ) );
	return 3 === count( $p ) ? $p[0] * 3600 + $p[1] * 60 + $p[2] : 0;
}

/** Seconds → "+1:10" or "+1:02:03". */
function cc_race_gap( $s ) {
	$s = (int) $s;
	return $s >= 3600 ? sprintf( '%d:%02d:%02d', intdiv( $s, 3600 ), intdiv( $s % 3600, 60 ), $s % 60 ) : sprintf( '%d:%02d', intdiv( $s, 60 ), $s % 60 );
}

/** A small elevation line for a route card, from 160 [km, m] points. */
function cc_race_profile( $profile ) {
	if ( ! is_array( $profile ) || count( $profile ) < 2 ) {
		return '';
	}
	$km  = (float) end( $profile )[0];
	$ys  = array_column( $profile, 1 );
	$lo  = min( $ys );
	$hi  = max( $ys );
	$pts = array();
	foreach ( $profile as $q ) {
		$pts[] = round( $q[0] / max( 1, $km ) * 300, 1 ) . ',' . round( 58 - ( $q[1] - $lo ) / max( 1, $hi - $lo ) * 52, 1 );
	}
	$line = implode( ' ', $pts );
	return '<svg class="cc-rroute__prof" viewBox="0 0 300 60" preserveAspectRatio="none" aria-hidden="true"><polygon points="0,60 ' . $line . ' 300,60"/><polyline points="' . $line . '"/></svg>';
}

/* ---------- [cc_race_map] — every route on one map, start and finish marked ---------- */
add_shortcode( 'cc_race_map', function () {
	$routes = array_values( array_filter( cc_race_data()['routes'] ?? array(), function ( $r ) { return ! empty( $r['line'] ); } ) );
	if ( ! $routes ) {
		return '';
	}
	cc_race_assets();
	$all = array();
	foreach ( $routes as $r ) {
		$all = array_merge( $all, $r['line'] );
	}
	$lats  = array_column( $all, 0 );
	$lons  = array_column( $all, 1 );
	$k     = cos( deg2rad( ( min( $lats ) + max( $lats ) ) / 2 ) );
	$W     = 1000;
	$pad   = .1;
	$spanx = ( max( $lons ) - min( $lons ) ) * $k;
	$spany = max( $lats ) - min( $lats );
	$s     = $W * ( 1 - 2 * $pad ) / max( $spanx, 1e-6 );
	$H     = (int) ceil( $spany * $s + $W * 2 * $pad * .8 );
	$x0    = min( $lons );
	$y1    = max( $lats );
	$T     = function ( $q ) use ( $k, $s, $x0, $y1, $W, $pad ) {
		return array( round( ( $q[1] - $x0 ) * $k * $s + $W * $pad, 1 ), round( ( $y1 - $q[0] ) * $s + $W * $pad * .8, 1 ) );
	};
	$D     = function ( $line, $tol = .6, $close = false ) use ( $T ) {
		$d = '';
		foreach ( cc_story_simplify( array_map( $T, $line ), $tol ) as $j => $t ) {
			$d .= ( $j ? 'L' : 'M' ) . $t[0] . ' ' . $t[1];
		}
		return $d . ( $close ? 'Z' : '' );
	};
	$pct   = function ( $t ) use ( $W, $H ) {
		return 'left:' . round( $t[0] / $W * 100, 2 ) . '%;top:' . round( $t[1] / $H * 100, 2 ) . '%';
	};

	// Landscape: contours every step (an index line every 500 m), water, rivers, main roads.
	$land  = json_decode( (string) get_post_meta( get_the_ID(), '_cc_p_land', true ), true );
	$under = '';
	$tags  = '';
	if ( is_array( $land ) ) {
		$minor = '';
		$major = '';
		foreach ( $land['contours'] ?? array() as $c ) {
			$d = '';
			foreach ( $c['l'] as $l ) {
				$d .= $D( $l, .5 );
			}
			if ( 0 === ( (int) $c['e'] ) % 500 ) {
				$major .= $d;
			} else {
				$minor .= $d;
			}
		}
		$under .= '<path class="cc-rmap__c" d="' . $minor . '"/><path class="cc-rmap__c is-idx" d="' . $major . '"/>';
		$rd = '';
		$best = array();
		foreach ( $land['roads'] ?? array() as $r ) {
			$rd .= $D( $r['l'] );
			$ref = trim( explode( ';', (string) ( $r['r'] ?? '' ) )[0] );
			if ( '' !== $ref && ( ! isset( $best[ $ref ] ) || count( $r['l'] ) > count( $best[ $ref ] ) ) ) {
				$best[ $ref ] = $r['l'];
			}
		}
		$under .= '<path class="cc-rmap__road" d="' . $rd . '"/>';
		$rv = '';
		foreach ( $land['rivers'] ?? array() as $l ) {
			$rv .= $D( $l );
		}
		$under .= '<path class="cc-rmap__river" d="' . $rv . '"/>';
		$wt = '';
		foreach ( $land['water'] ?? array() as $w ) {
			$wt .= $D( $w['l'] ?? $w, .4, true );
			if ( ! empty( $w['n'] ) && ( $w['a'] ?? 0 ) > 300 ) {
				$tags .= '<span class="cc-rmap__name is-water" style="' . $pct( $T( $w['c'] ) ) . '">' . esc_html( $w['n'] ) . '</span>';
			}
		}
		$under .= '<path class="cc-rmap__water" d="' . $wt . '"/>';
		foreach ( $best as $ref => $l ) {
			$p = $T( $l[ (int) floor( count( $l ) / 2 ) ] );
			if ( $p[0] > 40 && $p[0] < $W - 40 && $p[1] > 30 && $p[1] < $H - 30 ) {
				$tags .= '<span class="cc-rmap__ref" style="' . $pct( $p ) . '">' . esc_html( $ref ) . '</span>';
			}
		}
	}

	$paths = '';
	foreach ( $routes as $i => $r ) {
		$paths .= '<path class="cc-rmap__r cc-rmap__r--' . $i . '" data-route="' . esc_attr( $r['key'] ?? $i ) . '" d="' . $D( $r['line'], 1 ) . '"/>';
	}

	// Places: start and finish get a marker and a pill, towns a dot, areas just a name.
	$pins = '';
	foreach ( cc_race_data()['places'] ?? array() as $pl ) {
		$t    = $T( array( $pl['lat'], $pl['lon'] ) );
		$kind = $pl['kind'] ?? 'town';
		if ( 'area' === $kind ) {
			$pins .= '<span class="cc-rmap__name is-area" style="' . $pct( $t ) . '">' . esc_html( $pl['name'] ) . '</span>';
			continue;
		}
		$end   = 'end' === ( $pl['anchor'] ?? ( $t[0] > $W * .7 ? 'end' : 'start' ) );
		$pins .= '<span class="cc-rmap__pin is-' . esc_attr( $kind ) . ( $end ? ' is-end' : '' ) . '" style="' . $pct( $t ) . '"><i aria-hidden="true"></i>'
			. '<span class="cc-rmap__tag">' . esc_html( $pl['name'] ) . ( ! empty( $pl['note'] ) ? '<small>' . esc_html( $pl['note'] ) . '</small>' : '' ) . '</span></span>';
	}
	$km10 = 10 / 111.32 * $s;
	$key  = '';
	foreach ( $routes as $i => $r ) {
		$key .= '<li><button type="button" data-route="' . esc_attr( $r['key'] ?? $i ) . '"><svg viewBox="0 0 40 8" aria-hidden="true"><path class="cc-rmap__r cc-rmap__r--' . $i . '" d="M1 4H39"/></svg><b>' . esc_html( $r['km'] ) . ' km</b><span>' . esc_html( $r['name'] ) . '</span></button></li>';
	}
	return '<figure class="cc-rmap"><div class="cc-rmap__stage"><svg viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . esc_attr( cc_race_data()['map_label'] ?? 'Map of the routes' ) . '">'
		. '<defs><clipPath id="cc-rmap-clip"><rect width="' . $W . '" height="' . $H . '"/></clipPath></defs>'
		. '<g clip-path="url(#cc-rmap-clip)"><g class="cc-rmap__land">' . $under . '</g>' . $paths . '</g></svg>'
		. $tags . $pins
		. ( ! empty( cc_race_data()['map_icon']['file'] ) && is_readable( get_theme_file_path( 'assets/images/logos/' . sanitize_file_name( cc_race_data()['map_icon']['file'] ) ) )
			? '<img class="cc-rmap__icon" src="' . esc_url( get_theme_file_uri( 'assets/images/logos/' . sanitize_file_name( cc_race_data()['map_icon']['file'] ) ) ) . '" alt="" style="' . $pct( $T( array( cc_race_data()['map_icon']['lat'], cc_race_data()['map_icon']['lon'] ) ) ) . '">' : '' )
		. '<span class="cc-rmap__scale" style="width:' . round( $km10 / $W * 100, 2 ) . '%">10 km</span>'
		. '<span class="cc-rmap__north" aria-hidden="true">N</span>'
		. ( is_array( $land ) ? '<span class="cc-rmap__src">Contours every ' . (int) ( $land['step'] ?? 100 ) . ' m · terrain: AWS Terrain Tiles · map data © OpenStreetMap contributors</span>' : '' )
		. '</div><figcaption><ul class="cc-rmap__key">' . $key . '</ul></figcaption></figure>';
} );

/* ---------- [cc_race_routes] ---------- */
add_shortcode( 'cc_race_routes', function () {
	$routes = cc_race_data()['routes'] ?? array();
	if ( ! $routes ) {
		return '';
	}
	$cards = '';
	foreach ( $routes as $r ) {
		$specs = '';
		foreach ( array( 'gain' => 'Climbing', 'gravel' => 'Surface', 'start' => 'Start', 'refuel' => 'Refuel', 'cutoff' => 'Cut-off' ) as $k => $label ) {
			if ( ! empty( $r[ $k ] ) ) {
				$specs .= '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $r[ $k ] ) . '</dd></div>';
			}
		}
		$cards .= '<article class="cc-rroute' . ( ! empty( $r['retired'] ) ? ' is-retired' : '' ) . '" data-route="' . esc_attr( $r['key'] ?? '' ) . '">'
			. '<p class="cc-rroute__tag">' . esc_html( $r['tag'] ?? '' ) . '</p>'
			. '<h3 class="cc-rroute__name">' . esc_html( $r['name'] ?? '' ) . '</h3>'
			. '<p class="cc-rroute__km">' . esc_html( $r['km'] ?? '' ) . '<span>km</span></p>'
			. cc_race_profile( $r['profile'] ?? null )
			. ( $specs ? '<dl class="cc-rroute__specs">' . $specs . '</dl>' : '' )
			. ( ! empty( $r['note'] ) ? '<p class="cc-rroute__note">' . wp_kses_post( $r['note'] ) . '</p>' : '' )
			. ( ! empty( $r['status'] ) ? '<p class="cc-rroute__status">' . esc_html( $r['status'] ) . '</p>' : '' )
			. '</article>';
	}
	return '<section class="cc-rroutes" aria-label="Routes">' . $cards . '</section>';
} );

/* ---------- [cc_race_edition y="2023"] ---------- */
add_shortcode( 'cc_race_edition', function ( $atts ) {
	$y  = (string) shortcode_atts( array( 'y' => '' ), $atts )['y'];
	$d  = cc_race_data();
	$e  = $d['editions'][ $y ] ?? null;
	$rs = $d['results'][ $y ] ?? array();
	if ( ! $e ) {
		return '';
	}
	$fin   = array_filter( $rs, function ( $r ) { return '' !== ( $r['t'] ?? '' ); } );
	$out   = count( $rs ) - count( $fin );
	$pod   = '';
	foreach ( array( 'M' => 'Men', 'W' => 'Women' ) as $g => $label ) {
		$top = array_values( array_filter( $fin, function ( $r ) use ( $g ) { return $r['g'] === $g; } ) );
		usort( $top, function ( $a, $b ) { return $a['p'] <=> $b['p']; } );
		$li = '';
		foreach ( array_slice( $top, 0, 3 ) as $i => $r ) {
			$gap = $i ? '+' . cc_race_gap( cc_race_secs( $r['t'] ) - cc_race_secs( $top[0]['t'] ) ) : $r['t'];
			$li .= '<li><span class="cc-redition__pos">' . ( $i + 1 ) . '</span><span class="cc-redition__who">' . esc_html( $r['n'] ) . '</span><span class="cc-redition__t">' . esc_html( $gap ) . '</span></li>';
		}
		$pod .= $li ? '<div class="cc-redition__pod"><p class="cc-redition__lbl">[' . $label . ']</p><ol>' . $li . '</ol></div>' : '';
	}
	$stats = array_filter( array(
		'Date'      => $e['date'] ?? '',
		'Route'     => $e['route'] ?? '',
		'Weather'   => $e['weather'] ?? '',
		'Riders'    => $rs ? ( ! empty( $e['registered'] ) ? (int) $e['registered'] . ' registered · ' : '' ) . count( $rs ) . ' started · ' . count( $fin ) . ' finished' . ( $out ? ' · ' . $out . ' out' : '' ) : '',
		'Note'      => $e['riders_note'] ?? '',
	) );
	$dl = '';
	foreach ( $stats as $k => $v ) {
		$dl .= '<div><dt>' . esc_html( $k ) . '</dt><dd>' . esc_html( $v ) . '</dd></div>';
	}
	return '<section class="cc-redition" id="edition-' . esc_attr( $y ) . '" aria-label="' . esc_attr( 'Edition ' . ( $e['n'] ?? '' ) . ', ' . $y ) . '">'
		. '<div class="cc-redition__head"><p class="cc-redition__n" aria-hidden="true">' . esc_html( $e['n'] ?? '' ) . '</p><div><p class="cc-redition__lbl">[Edition ' . esc_html( $e['n'] ?? '' ) . ']</p><p class="cc-redition__y">' . esc_html( $y ) . '</p></div></div>'
		. '<dl class="cc-redition__facts">' . $dl . '</dl>'
		. '<div class="cc-redition__pods">' . $pod . '</div>'
		. ( $rs ? '<p class="cc-redition__more"><a href="#results" data-race-year="' . esc_attr( $y ) . '">All ' . esc_html( $y ) . ' results</a></p>' : '' )
		. '</section>';
} );

/* ---------- [cc_race_results] ---------- */
add_shortcode( 'cc_race_results', function () {
	$res = cc_race_data()['results'] ?? array();
	if ( ! $res ) {
		return '';
	}
	cc_race_assets();
	krsort( $res );
	$eds   = cc_race_data()['editions'] ?? array();
	$tabs  = '';
	$panes = '';
	$first = true;
	foreach ( $res as $y => $rows ) {
		$rows_html = '';
		$fin       = array_values( array_filter( $rows, function ( $r ) { return '' !== ( $r['t'] ?? '' ); } ) );
		$best      = array();
		foreach ( $fin as $r ) {
			$best[ $r['g'] ] = isset( $best[ $r['g'] ] ) ? min( $best[ $r['g'] ], cc_race_secs( $r['t'] ) ) : cc_race_secs( $r['t'] );
		}
		// Finishers by time, then those who didn't make it.
		usort( $fin, function ( $a, $b ) { return cc_race_secs( $a['t'] ) <=> cc_race_secs( $b['t'] ); } );
		$out = array_values( array_filter( $rows, function ( $r ) { return '' === ( $r['t'] ?? '' ); } ) );
		usort( $out, function ( $a, $b ) { return strcmp( $a['n'], $b['n'] ); } );
		$overall = 0;
		foreach ( array_merge( $fin, $out ) as $r ) {
			$done = '' !== $r['t'];
			$gap  = $done ? cc_race_secs( $r['t'] ) - $best[ $r['g'] ] : 0;
			$rows_html .= sprintf(
				'<tr data-g="%1$s" data-q="%2$s"%3$s><td class="is-pos">%4$s</td><td class="is-all">%5$s</td><td class="is-name">%6$s</td><td class="is-cat">%7$s</td><td class="is-time">%8$s</td><td class="is-gap">%9$s</td></tr>',
				esc_attr( $r['g'] ),
				esc_attr( strtolower( remove_accents( $r['n'] ) ) ),
				$done && $r['p'] <= 3 ? ' class="is-pod"' : ( $done ? '' : ' class="is-out"' ),
				$done ? (int) $r['p'] : '—',
				$done ? ++$overall : '',
				esc_html( $r['n'] ),
				esc_html( $r['c'] ?: ( 'W' === $r['g'] ? 'Women' : 'Men' ) ),
				$done ? esc_html( $r['t'] ) : esc_html( $r['s'] ),
				$done && $gap ? '+' . esc_html( cc_race_gap( $gap ) ) : ''
			);
		}
		$label  = 'Edition ' . ( $eds[ $y ]['n'] ?? '' );
		$tabs  .= '<button type="button" role="tab" id="rt-' . esc_attr( $y ) . '" aria-controls="rp-' . esc_attr( $y ) . '" aria-selected="' . ( $first ? 'true' : 'false' ) . '" data-year="' . esc_attr( $y ) . '"><b>' . esc_html( $y ) . '</b><span>' . esc_html( $label ) . '</span></button>';
		$panes .= '<div class="cc-rres__pane" role="tabpanel" id="rp-' . esc_attr( $y ) . '" aria-labelledby="rt-' . esc_attr( $y ) . '"' . ( $first ? '' : ' hidden' ) . '>'
			. '<p class="cc-rres__sum">' . esc_html( ( $eds[ $y ]['route'] ?? '' ) . ' · ' . count( $fin ) . ' finishers of ' . count( $rows ) ) . '</p>'
			. '<div class="cc-rres__wrap"><table class="cc-rres__table"><thead><tr><th class="is-pos" scope="col"><abbr title="Position in men’s or women’s race">Pos</abbr></th><th class="is-all" scope="col"><abbr title="Overall position">All</abbr></th><th scope="col">Rider</th><th class="is-cat" scope="col">Category</th><th class="is-time" scope="col">Time</th><th class="is-gap" scope="col">Gap</th></tr></thead><tbody>' . $rows_html . '</tbody></table></div>'
			. '</div>';
		$first = false;
	}
	return '<section class="cc-rres" id="results" aria-label="Results">'
		. '<div class="cc-rres__bar"><div class="cc-rres__tabs" role="tablist" aria-label="Edition">' . $tabs . '</div>'
		. '<div class="cc-rres__tools"><div class="cc-rres__seg" role="group" aria-label="Show"><button type="button" aria-pressed="true" data-g="">All</button><button type="button" aria-pressed="false" data-g="W">Women</button><button type="button" aria-pressed="false" data-g="M">Men</button></div>'
		. '<label class="cc-rres__find"><span class="screen-reader-text">Find a rider</span><input type="search" placeholder="Find a rider" autocomplete="off"></label></div></div>'
		. $panes
		. '<button type="button" class="cc-rres__all">Show everyone</button>'
		. '</section>';
} );

/* ---------- [cc_race_hop] ---------- */
add_shortcode( 'cc_race_hop', function () {
	$hop = cc_race_data()['hop'] ?? array();
	if ( ! $hop ) {
		return '';
	}
	cc_race_assets();
	$li = '';
	foreach ( $hop as $h ) {
		$li .= sprintf(
			'<li data-g="%1$s" data-q="%2$s"%3$s><span class="cc-hop__r">%4$s</span><span class="cc-hop__n">%5$s%6$s</span><span class="cc-hop__dots" aria-hidden="true"></span><span class="cc-hop__t">%7$s</span></li>',
			esc_attr( $h['g'] ),
			esc_attr( strtolower( remove_accents( $h['n'] ) ) ),
			$h['r'] <= 3 || 1 === (int) ( $h['wr'] ?: 0 ) ? ' class="is-top"' : '',
			(int) $h['r'],
			esc_html( $h['n'] ),
			$h['wr'] ? ' <em title="Women’s ranking">W' . (int) $h['wr'] . '</em>' : '',
			esc_html( $h['t'] )
		);
	}
	return '<section class="cc-hop" id="hall-of-pain" aria-label="Hall of Pain">'
		. '<div class="cc-hop__head"><p class="cc-hop__eye">[' . esc_html( cc_race_data()['hop_label'] ?? 'Hall of Pain' ) . ']</p>'
		. '<label class="cc-hop__find"><span class="screen-reader-text">Find a rider</span><input type="search" placeholder="Find a rider" autocomplete="off"></label></div>'
		. '<ol class="cc-hop__list">' . $li . '</ol>'
		. '<button type="button" class="cc-hop__all">All ' . count( $hop ) . ' riders</button>'
		. '</section>';
} );

/* ---------- [cc_film url="" title="" poster=""] — a second film inside a story ---------- */
add_shortcode( 'cc_film', function ( $atts ) {
	$a = shortcode_atts( array( 'url' => '', 'title' => '', 'note' => '', 'poster' => '' ), $atts );
	$p = function_exists( 'cc_project_player' ) ? cc_project_player( $a['url'], $a['poster'], $a['title'] ? 'Play ' . $a['title'] : 'Play the film' ) : '';
	if ( ! $p ) {
		return '';
	}
	return '<figure class="cc-sfilm">' . $p . ( $a['title'] || $a['note'] ? '<figcaption><b>' . esc_html( $a['title'] ) . '</b>' . ( $a['note'] ? ' <span>' . esc_html( $a['note'] ) . '</span>' : '' ) . '</figcaption>' : '' ) . '</figure>';
} );
