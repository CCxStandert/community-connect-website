<?php
/**
 * [cc_story_ride] — one recorded day, ridden again as you scroll.
 *
 * For a one-day story (Hard Shit): the GPX must be a recorded ride (with times), uploaded as the only
 * day in "Story route (GPX)". The section pins the route map (same drawing as [cc_story_route]) and,
 * from top to bottom of the scroll, draws the line, moves a dot and counts the clock, distance,
 * climbing and height. Border crossings are marked with the time we crossed.
 *
 * Stops along the way go between the tags, one per line: km | title | one line | map label (optional)
 *   [cc_story_ride peak="2,753 m · Thaba Putsoa"]
 *   41 | Roma | First coffee stop. | ROMA
 *   [/cc_story_ride]
 *
 * Without JavaScript (or with reduced motion) it is a still map with the whole line and the list of stops.
 *
 * @package community-connect
 */

defined( 'ABSPATH' ) || exit;

/** Clock time of a ride moment: the ride's own start (UTC) plus seconds, in the site's time zone. */
function cc_ride_clock( $t0, $secs ) {
	return wp_date( 'H:i', (int) $t0 + (int) $secs );
}

add_shortcode( 'cc_story_ride', function ( $atts, $content = '' ) {
	$a    = shortcode_atts( array( 'peak' => '', 'day' => 1, 'label' => '' ), $atts );
	$days = cc_story_days();
	$d    = $days[ max( 1, (int) $a['day'] ) - 1 ] ?? null;
	if ( ! $d || empty( $d['track'][1] ) ) {
		return '';
	}
	$tr  = $d['track'];
	$n   = count( $tr );
	$t0  = (int) ( $d['t0'] ?? 0 );
	$km  = (float) end( $tr )[2];
	$geo = cc_story_geo();
	$cty = $geo['countries'] ?? array();

	// Stops from the shortcode body.
	$stops = array();
	foreach ( preg_split( '/\r?\n|<br\s*\/?>/', wp_strip_all_tags( str_replace( array( '</p>', '<br>' ), "\n", (string) $content ) ) ) as $line ) {
		$c = array_map( 'trim', explode( '|', html_entity_decode( $line, ENT_QUOTES ) ) );
		if ( count( $c ) >= 2 && is_numeric( $c[0] ) ) {
			$stops[] = array( 'km' => (float) $c[0], 't' => $c[1], 'x' => $c[2] ?? '', 'map' => $c[3] ?? '' );
		}
	}
	usort( $stops, function ( $p, $q ) { return $p['km'] <=> $q['km']; } );
	$at = function ( $k ) use ( $tr, $n ) { // nearest track index to a distance
		$lo = 0;
		$hi = $n - 1;
		while ( $lo < $hi ) {
			$m = ( $lo + $hi ) >> 1;
			if ( $tr[ $m ][2] < $k ) {
				$lo = $m + 1;
			} else {
				$hi = $m;
			}
		}
		return $lo;
	};

	// Border crossings along the track.
	$home  = cc_story_country_at( $tr[0][0], $tr[0][1], $cty );
	$prev  = $home;
	$cross = array();
	$seen  = array();
	foreach ( $tr as $i => $q ) {
		$c = cc_story_country_at( $q[0], $q[1], $cty );
		if ( '' === $c ) {
			continue;
		}
		$seen[ $c ] = true;
		if ( $c !== $prev && $i ) {
			$cross[] = array( $i, $c !== $home ); // index, going in?
			$prev    = $c;
		}
	}
	$focus = array_diff( array_keys( $seen ), array( $home ) );
	if ( ! $focus && $cross ) { // started on the line itself: hatch where we spent the day
		$focus = array( cc_story_country_at( $tr[ (int) ( $n / 2 ) ][0], $tr[ (int) ( $n / 2 ) ][1], $cty ) );
	}

	// Frame: the track and the countries it is about.
	$lo_x = $lo_y = INF;
	$hi_x = $hi_y = -INF;
	$grow = function ( $lon, $lat ) use ( &$lo_x, &$lo_y, &$hi_x, &$hi_y ) {
		$lo_x = min( $lo_x, $lon );
		$hi_x = max( $hi_x, $lon );
		$lo_y = min( $lo_y, $lat );
		$hi_y = max( $hi_y, $lat );
	};
	foreach ( $tr as $q ) {
		$grow( $q[1], $q[0] );
	}
	foreach ( $cty as $c ) {
		if ( in_array( $c['iso'], $focus, true ) ) {
			foreach ( $c['r'] as $ring ) {
				foreach ( $ring as $q ) {
					$grow( $q[0], $q[1] );
				}
			}
		}
	}
	$mx    = ( $hi_x - $lo_x ) * .06;
	$my    = ( $hi_y - $lo_y ) * .08;
	$lo_x -= $mx;
	$hi_x += $mx;
	$lo_y -= $my;
	$hi_y += $my;
	$k = cos( deg2rad( ( $lo_y + $hi_y ) / 2 ) );
	$W = 1000;
	$s = $W / ( ( $hi_x - $lo_x ) * $k );
	$H = (int) ceil( ( $hi_y - $lo_y ) * $s );
	$P = function ( $lon, $lat ) use ( $lo_x, $hi_y, $k, $s ) { return array( round( ( $lon - $lo_x ) * $k * $s, 1 ), round( ( $hi_y - $lat ) * $s, 1 ) ); };
	$T = function ( $q ) use ( $P ) { return $P( $q[1], $q[0] ); };

	$box    = array( -600, -600, $W + 600, $H + 600 );
	$ring_d = function ( $ring, $close = true ) use ( $P, $box ) {
		$pts = array();
		foreach ( $ring as $q ) {
			$pts[] = $P( $q[0], $q[1] );
		}
		$xs = array_column( $pts, 0 );
		$ys = array_column( $pts, 1 );
		if ( ! $pts || max( $xs ) < $box[0] || min( $xs ) > $box[2] || max( $ys ) < $box[1] || min( $ys ) > $box[3] ) {
			return '';
		}
		$d = '';
		foreach ( $close ? array( cc_story_clip_ring( $pts, $box ) ) : cc_story_clip_line( $pts, $box ) as $part ) {
			$part = cc_story_simplify( $part, .6 );
			if ( count( $part ) < 2 ) {
				continue;
			}
			foreach ( $part as $i => $t ) {
				$d .= ( $i ? 'L' : 'M' ) . round( $t[0], 1 ) . ' ' . round( $t[1], 1 );
			}
			$d .= $close ? 'Z' : '';
		}
		return $d;
	};
	$inframe = function ( $lon, $lat ) use ( $lo_x, $hi_x, $lo_y, $hi_y ) { return $lon > $lo_x && $lon < $hi_x && $lat > $lo_y && $lat < $hi_y; };

	$base = $labels = '';
	foreach ( $geo['regions'] ?? array() as $r ) {
		foreach ( $r['r'] as $ring ) {
			$dd    = $ring_d( $ring );
			$base .= $dd ? '<path class="cc-smap__prov" d="' . $dd . '"/>' : '';
		}
	}
	foreach ( $geo['rivers'] ?? array() as $r ) {
		foreach ( $r['r'] as $ring ) {
			$dd    = $ring_d( $ring, false );
			$base .= $dd ? '<path class="cc-smap__river" d="' . $dd . '"/>' : '';
		}
	}
	foreach ( $cty as $c ) {
		$f = in_array( $c['iso'], $focus, true );
		foreach ( $c['r'] as $ring ) {
			$dd    = $ring_d( $ring );
			$base .= $dd ? '<path class="cc-smap__ctry' . ( $f ? ' is-focus' : '' ) . '" d="' . $dd . '"/>' : '';
		}
	}
	foreach ( $geo['regions'] ?? array() as $r ) {
		if ( $inframe( $r['c'][0], $r['c'][1] ) ) {
			$t       = $P( $r['c'][0], $r['c'][1] );
			$labels .= '<text x="' . $t[0] . '" y="' . $t[1] . '" text-anchor="middle" class="cc-smap__reg">' . esc_html( strtoupper( $r['n'] ) ) . '</text>';
		}
	}

	// The track in map units, and the data the scroll needs: [x, y, km, height, seconds, climbing].
	$xy   = array_map( $T, $tr );
	$line = '';
	foreach ( cc_story_simplify( $xy, .8 ) as $i => $t ) {
		$line .= ( $i ? 'L' : 'M' ) . $t[0] . ' ' . $t[1];
	}
	$js = array();
	foreach ( $tr as $i => $q ) {
		$js[] = array( $xy[ $i ][0], $xy[ $i ][1], $q[2], $q[3], $q[4], $q[5] );
	}

	// Label placement (as on the route map): 8 spots, the one covering the fewest route points and labels.
	$occ = array();
	foreach ( $xy as $u ) {
		$occ[] = array( $u[0] - 3, $u[1] - 3, $u[0] + 3, $u[1] + 3 );
	}
	$hits  = function ( $bx ) use ( &$occ ) {
		$c = 0;
		foreach ( $occ as $o ) {
			if ( $bx[0] < $o[2] && $bx[2] > $o[0] && $bx[1] < $o[3] && $bx[3] > $o[1] ) {
				$c++;
			}
		}
		return $c;
	};
	$place = function ( $x, $y, $text, $cw = 7.9, $h = 14, $gap = 10 ) use ( &$occ, $hits, $W, $H ) {
		$w    = mb_strlen( $text ) * $cw;
		$best = null;
		foreach ( array( array( 1, -1 ), array( 1, 1 ), array( -1, -1 ), array( -1, 1 ), array( 0, -1 ), array( 0, 1 ), array( 1, 0 ), array( -1, 0 ) ) as $o ) {
			$lx = 0 === $o[0] ? $x - $w / 2 : ( $o[0] > 0 ? $x + $gap : $x - $gap - $w );
			$ly = 0 === $o[1] ? $y - $h / 2 : ( $o[1] > 0 ? $y + $gap : $y - $gap - $h );
			$bx = array( $lx, $ly, $lx + $w, $ly + $h );
			$sc = $hits( $bx ) * 10 + ( $lx < 4 || $lx + $w > $W - 4 || $ly < 40 || $ly + $h > $H - 30 ? 50 : 0 ) + ( 0 === $o[0] || 0 === $o[1] ? 1 : 0 );
			if ( null === $best || $sc < $best[0] ) {
				$best = array( $sc, $bx );
			}
		}
		$occ[] = array( $best[1][0] - 4, $best[1][1] - 4, $best[1][2] + 4, $best[1][3] + 4 );
		return array( round( $best[1][0], 1 ), round( $best[1][3] - 3, 1 ) );
	};

	$marks = '';
	// Peak.
	$pi = 0;
	foreach ( $tr as $i => $q ) {
		if ( $q[3] > $tr[ $pi ][3] ) {
			$pi = $i;
		}
	}
	$pt     = $xy[ $pi ];
	$peak   = $a['peak'] ?: cc_story_n( $tr[ $pi ][3] ) . ' m';
	$occ[]  = array( $pt[0] - 8, $pt[1] - 18, $pt[0] + 8, $pt[1] );
	$marks .= '<path d="M' . $pt[0] . ' ' . ( $pt[1] - 4 ) . ' l-7 -12 h14 z" fill="#141217"/>';
	$pl     = $place( $pt[0], $pt[1] - 10, $peak, 10.5, 22, 8 );
	$marks .= '<text x="' . $pl[0] . '" y="' . $pl[1] . '" class="cc-sroute__peak">' . esc_html( $peak ) . '</text>';
	// Borders: a square where we crossed, with the time.
	foreach ( $cross as $c ) {
		$t      = $xy[ $c[0] ];
		$occ[]  = array( $t[0] - 8, $t[1] - 8, $t[0] + 8, $t[1] + 8 );
		$marks .= '<rect class="cc-smap__xb" x="' . ( $t[0] - 6 ) . '" y="' . ( $t[1] - 6 ) . '" width="12" height="12"/>';
	}
	foreach ( $cross as $c ) {
		$t   = $xy[ $c[0] ];
		$at0 = $tr[ max( 0, $c[0] - 1 ) ]; // the last point before the line: when we got to the border post
		$nm  = '';
		foreach ( $stops as $st ) {
			if ( abs( $st['km'] - $at0[2] ) < 2 ) {
				$nm = ' · ' . mb_strtoupper( $st['t'] );
			}
		}
		$txt    = '[' . ( $c[1] ? 'IN' : 'OUT' ) . ' · ' . cc_ride_clock( $t0, $at0[4] ) . $nm . ']';
		$pl     = $place( $t[0], $t[1], $txt, 7.3, 13, 12 );
		$marks .= '<text x="' . $pl[0] . '" y="' . $pl[1] . '" class="cc-smap__xt">' . esc_html( $txt ) . '</text>';
	}
	// Stops that want a name on the map.
	$towns = '';
	foreach ( $stops as &$st ) {
		$i         = $at( $st['km'] );
		$st['i']   = $i;
		$st['clk'] = cc_ride_clock( $t0, $tr[ $i ][4] );
		$st['h']   = $tr[ $i ][3];
		if ( '' !== $st['map'] ) {
			$t      = $xy[ $i ];
			$occ[]  = array( $t[0] - 7, $t[1] - 7, $t[0] + 7, $t[1] + 7 );
			$towns .= '<circle cx="' . $t[0] . '" cy="' . $t[1] . '" r="4.5" class="cc-sroute__town"/>';
			$pl     = $place( $t[0], $t[1], strtoupper( $st['map'] ) );
			$towns .= '<text x="' . $pl[0] . '" y="' . $pl[1] . '" class="cc-sroute__lbl">' . esc_html( strtoupper( $st['map'] ) ) . '</text>';
		}
	}
	unset( $st );
	// The country's name in its emptiest spot.
	foreach ( $cty as $c ) {
		if ( ! in_array( $c['iso'], $focus, true ) ) {
			continue;
		}
		$nm   = strtoupper( $c['n'] );
		$bw   = strlen( $nm ) * 36;
		$best = null;
		foreach ( $c['r'] as $ring ) {
			$xs = array_column( $ring, 0 );
			$ys = array_column( $ring, 1 );
			for ( $gx = 1; $gx < 14; $gx++ ) {
				for ( $gy = 1; $gy < 14; $gy++ ) {
					$lon = min( $xs ) + ( max( $xs ) - min( $xs ) ) * $gx / 14;
					$lat = min( $ys ) + ( max( $ys ) - min( $ys ) ) * $gy / 14;
					if ( ! cc_story_inside( $lon, $lat, $ring ) ) {
						continue;
					}
					$t  = $P( $lon, $lat );
					$bx = array( $t[0] - $bw / 2, $t[1] - 34, $t[0] + $bw / 2, $t[1] + 4 );
					$sc = $hits( $bx ) + ( $bx[0] < 0 || $bx[2] > $W ? 99 : 0 );
					foreach ( array( array( $bx[0], $bx[1] ), array( $bx[2], $bx[1] ), array( $bx[0], $bx[3] ), array( $bx[2], $bx[3] ) ) as $cn ) {
						$sc += cc_story_inside( $lo_x + $cn[0] / ( $k * $s ), $hi_y - $cn[1] / $s, $ring ) ? 0 : 3;
					}
					if ( null === $best || $sc < $best[0] ) {
						$best = array( $sc, $t );
					}
				}
			}
		}
		if ( $best ) {
			$labels .= '<text x="' . $best[1][0] . '" y="' . $best[1][1] . '" text-anchor="middle" class="cc-smap__big">' . esc_html( $nm ) . '</text>';
		}
	}
	// Start and finish.
	$a0     = $xy[0];
	$a1     = $xy[ $n - 1 ];
	$towns .= '<circle cx="' . $a0[0] . '" cy="' . $a0[1] . '" r="5" class="cc-sroute__town"/><circle cx="' . $a1[0] . '" cy="' . $a1[1] . '" r="5" fill="#141217"/>';

	// Height profile of the day, as on a day opener: scaled to the ride's own range.
	list( $elo, $ehi ) = cc_story_day_scale( array( 'profile' => array_map( function ( $q ) { return array( $q[2], $q[3] ); }, $tr ) ) );
	$prof = '';
	foreach ( $tr as $i => $q ) {
		$prof .= ( $i ? 'L' : 'M' ) . round( $q[2] / max( .1, $km ) * 1000, 1 ) . ' ' . round( 100 - ( $q[3] - $elo ) / ( $ehi - $elo ) * 100, 1 );
	}

	$last   = end( $tr );
	$dur    = (int) $last[4];
	$hm     = floor( $dur / 3600 ) . ' h ' . sprintf( '%02d', floor( $dur % 3600 / 60 ) );
	$date   = $t0 ? wp_date( 'D j M Y', $t0 ) : ( $d['date'] ?? '' );
	$from   = $d['start'] ?? '';
	$to     = $d['end'] ?? '';
	$data   = array(
		't0'   => (int) wp_date( 'G', $t0 ) * 3600 + (int) wp_date( 'i', $t0 ) * 60 + (int) wp_date( 's', $t0 ),
		'lo'   => $elo,
		'hi'   => $ehi,
		'km'   => $km,
		'tr'   => $js,
		'st'   => array_map( function ( $st ) { return array( $st['km'], $st['t'], $st['x'], $st['clk'], $st['h'] ); }, $stops ),
	);
	$stat = function ( $cls, $label, $v, $unit ) {
		return '<div><dt>' . $label . '</dt><dd><b class="' . $cls . '">' . esc_html( $v ) . '</b><small> ' . $unit . '</small></dd></div>';
	};
	$list = '';
	foreach ( $stops as $j => $st ) {
		$list .= '<li data-i="' . $j . '"><p class="cc-sride__sk">[' . esc_html( $st['clk'] . ' · ' . cc_story_n( round( $st['km'] ) ) . ' km · ' . cc_story_n( $st['h'] ) . ' m' ) . ']</p><b>' . esc_html( $st['t'] ) . '</b>' . ( '' !== $st['x'] ? '<span>' . esc_html( $st['x'] ) . '</span>' : '' ) . '</li>';
	}
	$aria = sprintf( 'Map of the ride from %1$s to %2$s: %3$s km and %4$s m of climbing, %5$s to %6$s.', $from, $to, cc_story_n( round( $km ) ), cc_story_n( $last[5] ), cc_ride_clock( $t0, 0 ), cc_ride_clock( $t0, $dur ) );

	return '<section class="cc-sride" aria-label="The ride">'
		. '<header class="cc-sride__head"><p class="cc-sride__k"><span>' . esc_html( '[' . ( $a['label'] ?: 'The ride' ) . ' · ' . $date . ']' ) . '</span><span>' . esc_html( $from . ' → ' . $to ) . '</span></p>'
		. '<dl class="cc-sride__tot">' . $stat( '', 'Distance', cc_story_n( round( $km ) ), 'km' ) . $stat( '', 'Climbing', cc_story_n( $last[5] ), 'm' ) . $stat( '', 'Clock', cc_ride_clock( $t0, 0 ) . '–' . cc_ride_clock( $t0, $dur ), '' ) . $stat( 'is-hi', 'Out there', $hm, '' ) . '</dl>'
		. '<p class="cc-sride__hint" aria-hidden="true">Scroll to ride it ↓</p></header>'
		. '<div class="cc-sride__run"><div class="cc-sride__stage">'
		. '<div class="cc-sride__map"><svg viewBox="0 0 ' . $W . ' ' . $H . '" preserveAspectRatio="xMidYMid meet" role="img" aria-label="' . esc_attr( $aria ) . '">'
		. '<defs><pattern id="cc-hatch-r" width="7" height="7" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><line x1="0" y1="0" x2="0" y2="7" stroke="#141217" stroke-width="1.1"/></pattern></defs>'
		. '<g>' . str_replace( 'url(#cc-hatch)', 'url(#cc-hatch-r)', $base ) . $labels
		. '<g class="cc-sride__fg"><path class="cc-sride__ghost" d="' . $line . '"/><path class="cc-sroute__halo cc-sride__halo" d="' . $line . '"/><path class="cc-sride__done" d="' . $line . '"/>'
		. $marks . $towns . '<circle class="cc-sride__dot" r="7" cx="' . $a1[0] . '" cy="' . $a1[1] . '"/></g></g></svg>'
		. '<p class="cc-sroute__mcap">[GPX · recorded ride' . ( $cross ? ' · ' . count( $cross ) . ' border crossings' : '' ) . ' · N ↑]</p></div>'
		. '<div class="cc-sride__hud">'
		. '<p class="cc-sride__clock" aria-hidden="true">' . esc_html( cc_ride_clock( $t0, $dur ) ) . '</p>'
		. '<dl class="cc-sride__now" aria-hidden="true">' . $stat( 'v-km', 'Distance', cc_story_n( round( $km ) ), 'km' ) . $stat( 'v-up', 'Climbing', cc_story_n( $last[5] ), 'm' ) . $stat( 'v-h', 'Height', cc_story_n( $last[3] ), 'm' ) . '</dl>'
		. '<div class="cc-sride__prof" aria-hidden="true"><svg viewBox="0 0 1000 100" preserveAspectRatio="none"><path class="a" d="' . $prof . 'L1000 100L0 100Z"/><clipPath id="cc-sride-clip"><rect class="c" x="0" y="0" width="1000" height="100"/></clipPath><path class="b" clip-path="url(#cc-sride-clip)" d="' . $prof . 'L1000 100L0 100Z"/><path class="l" d="' . $prof . '"/><line class="m" x1="1000" x2="1000" y1="0" y2="100"/></svg>'
		. '<p class="cc-sride__ax"><span>0 km · ' . cc_story_n( $tr[0][3] ) . ' m</span><span>' . cc_story_n( round( $km ) ) . ' km · ' . cc_story_n( $last[3] ) . ' m</span></p></div>'
		. '<ol class="cc-sride__stops">' . $list . '</ol>'
		. '</div></div></div>'
		. '<script type="application/json" class="cc-sride__data">' . wp_json_encode( $data ) . '</script>'
		. '</section>';
} );

/* The scroll: progress through the section → distance → everything else. */
add_action( 'wp_footer', function () {
	if ( ! is_singular( CC_PROJECT ) || false === strpos( (string) get_post_field( 'post_content', get_the_ID() ), '[cc_story_ride' ) ) {
		return;
	}
	?>
<script>
(function(){
document.querySelectorAll('.cc-sride').forEach(function(sec){
  var raw=sec.querySelector('.cc-sride__data');if(!raw)return;var D=JSON.parse(raw.textContent),R=D.tr,N=R.length;
  /* Phones: zoom the map in to the route and its labels, so the names stay readable. */
  var svg=sec.querySelector('.cc-sride__map svg'),fg=sec.querySelector('.cc-sride__fg'),vb0=svg.getAttribute('viewBox');
  function fit(){if(innerWidth<900){var b=fg.getBBox(),p=28;svg.setAttribute('viewBox',[b.x-p,b.y-p,b.width+2*p,b.height+2*p].map(function(v){return v.toFixed(1);}).join(' '));}else svg.setAttribute('viewBox',vb0);}
  fit();addEventListener('resize',fit);
  if(matchMedia('(prefers-reduced-motion: reduce)').matches)return;
  sec.classList.add('is-live');
  var run=sec.querySelector('.cc-sride__run'),done=sec.querySelector('.cc-sride__done'),halo=sec.querySelector('.cc-sride__halo'),dot=sec.querySelector('.cc-sride__dot'),
      clock=sec.querySelector('.cc-sride__clock'),vkm=sec.querySelector('.v-km'),vup=sec.querySelector('.v-up'),vh=sec.querySelector('.v-h'),
      clip=sec.querySelector('.cc-sride__prof .c'),mk=sec.querySelector('.cc-sride__prof .m'),li=[].slice.call(sec.querySelectorAll('.cc-sride__stops li'));
  var fmt=function(x){return Math.round(x).toString().replace(/\B(?=(\d{3})+(?!\d))/g,',');};
  var hhmm=function(s){s=(D.t0+s)%86400;return ('0'+Math.floor(s/3600)).slice(-2)+':'+('0'+Math.floor(s%3600/60)).slice(-2);};
  var last=-1,tick=false;
  function at(k){var lo=0,hi=N-1;while(lo<hi){var m=(lo+hi)>>1;if(R[m][2]<k)lo=m+1;else hi=m;}return lo;}
  function upd(){tick=false;
    var b=run.getBoundingClientRect(),span=b.height-innerHeight,f=span>0?Math.max(0,Math.min(1,-b.top/span)):1,k=f*D.km;
    var i=Math.max(1,at(k)),p=R[i-1],q=R[i],t=q[2]>p[2]?(k-p[2])/(q[2]-p[2]):0;t=Math.max(0,Math.min(1,t));
    var L=function(j){return p[j]+(q[j]-p[j])*t;},x=L(0),y=L(1);
    if(f<=0){x=R[0][0];y=R[0][1];}
    var s='M'+R[0][0]+' '+R[0][1];for(var j=1;j<i;j++)s+='L'+R[j][0]+' '+R[j][1];s+='L'+x.toFixed(1)+' '+y.toFixed(1);
    done.setAttribute('d',s);halo.setAttribute('d',s);dot.setAttribute('cx',x.toFixed(1));dot.setAttribute('cy',y.toFixed(1));
    clock.textContent=hhmm(f<=0?0:L(4));vkm.textContent=fmt(k);vup.textContent=fmt(f<=0?0:L(5));vh.textContent=fmt(f<=0?R[0][3]:L(3));
    var px=(f*1000).toFixed(1);clip.setAttribute('width',px);mk.setAttribute('x1',px);mk.setAttribute('x2',px);
    var a=-1;for(var j=0;j<D.st.length;j++){if(D.st[j][0]<=k+.05)a=j;}
    if(a!==last){last=a;li.forEach(function(e,j){e.classList.toggle('on',j===a);e.classList.toggle('done',j<a);});}
    sec.classList.toggle('is-end',f>=1);sec.classList.toggle('is-start',f<=0);
  }
  addEventListener('scroll',function(){if(!tick){tick=true;requestAnimationFrame(upd);}},{passive:true});addEventListener('resize',upd);upd();
});
})();
</script>
	<?php
}, 32 );
