<?php
/**
 * Projects: films, races, repaints and field trips the collective has made.
 *
 * - Post type cc_project at /projects/ (overview) and /projects/<name>/ (one project).
 * - Each project: title, short intro (excerpt), cover photo (featured image or a URL), the details
 *   in the "Project details" box (number, kind, years, partner, credits, film, link, look), and
 *   a free body built from blocks: chapters, photos, videos, quotes.
 * - [cc_projects] lists them (home section and overview); the project page template uses
 *   [cc_project_hero], [cc_project_film] and [cc_project_end].
 * - Films: a YouTube, Vimeo or Bunny Stream link, or an .mp4. Nothing loads from the video host
 *   until someone presses play (privacy, speed).
 *
 * @package community-connect
 */

defined( 'ABSPATH' ) || exit;

const CC_PROJECT = 'cc_project';

require_once __DIR__ . '/story.php';
require_once __DIR__ . '/race.php';
require_once __DIR__ . '/ride.php';

/** Fields in the "Project details" box: key => [label, type, help]. */
function cc_project_fields() {
	return array(
		'num'        => array( 'Number', 'text', 'Shown as "Project 08". Leave empty for none.' ),
		'kind'       => array( 'Kind', 'select', array( 'Film' => 'Film', 'Race' => 'Race', 'Journey' => 'Journey', 'Repaint' => 'Repaint / collab', 'Launch' => 'Launch film', 'Story' => 'Our story (always first on Our Stories)' ) ),
		'years'      => array( 'Year(s)', 'text', 'e.g. 2025 or 2023–2026' ),
		'with'       => array( 'With', 'text', 'Partner or client, e.g. Standert, Tailfin, Koos' ),
		'credits'    => array( 'Credits', 'textarea', 'One per line, "Label: Name", e.g. "Photos: Julian Robinet". Shown in the strip under the title.' ),
		'film'       => array( 'Main film', 'url', 'YouTube, Vimeo or Bunny Stream link (or an .mp4). Plays on the page; nothing loads until someone presses play.' ),
		'film_title' => array( 'Film heading', 'text', 'Default: "The film"' ),
		'film_poster' => array( 'Film thumbnail', 'image', 'The picture shown before the film plays. Empty: the film host\'s own preview image.' ),
		'logo'       => array( 'Title logo', 'text', 'Story look: name of a logo in the theme (assets/images/logos/NAME.svg), shown in white on the cover photo instead of the title.' ),
		'film_date'  => array( 'Film released', 'date', 'When the film went online (for Google video results). Empty: the date this story was published.' ),
		'hero_video' => array( 'Cover video (.mp4)', 'url', 'Optional short silent loop that plays behind the title instead of the cover photo.' ),
		'hero_url'   => array( 'Cover photo URL', 'url', 'Only if no featured image is set.' ),
		'tagline'    => array( 'Cover line', 'text', 'Build look only: the pink serif line under the title, e.g. ": cute and dirty"' ),
		'tags'       => array( 'Tags', 'text', 'Our Stories block: two or three short pills, comma separated, e.g. "Free to borrow, Rider to rider"' ),
		'link'       => array( 'Link', 'url', 'e.g. the event page' ),
		'link_label' => array( 'Link text', 'text', 'e.g. "Enter Road to Desolation"' ),
		'look'       => array( 'Look', 'select', array( 'cc' => 'Community Connect (colour, serif title)', 'standert' => 'Standert (white, black, long read)', 'story' => 'Story (magazine: day openers from GPX, route map, phone tapes)', 'build' => 'Build (repaint or build: cover photo, colour blocks, hand drawings)' ) ),
		'color'      => array( 'Card colour', 'select', array( 'pink' => 'Hearts pink', 'ochre' => 'Karoo ochre', 'ink' => 'Ink', 'sand' => 'Sand', 'cream' => 'Cream' ) ),
	);
}

function cc_project_get( $id, $key ) {
	return (string) get_post_meta( $id, '_cc_p_' . $key, true );
}

add_action( 'init', function () {
	register_post_type( CC_PROJECT, array(
		'labels'       => array(
			'name' => 'Our Stories', 'singular_name' => 'Story', 'add_new_item' => 'Add story', 'edit_item' => 'Edit story',
			'all_items' => 'All stories', 'menu_name' => 'Our Stories', 'view_item' => 'View story',
		),
		'public'       => true,
		'has_archive'  => 'our-stories',
		'rewrite'      => array( 'slug' => 'our-stories', 'with_front' => false ),
		'show_in_rest' => true,
		'menu_icon'    => 'dashicons-format-video',
		'menu_position' => 21,
		'supports'     => array( 'title', 'editor', 'thumbnail', 'excerpt', 'page-attributes', 'custom-fields' ),
	) );
	foreach ( array_keys( cc_project_fields() ) as $k ) {
		register_post_meta( CC_PROJECT, '_cc_p_' . $k, array(
			'type' => 'string', 'single' => true, 'show_in_rest' => true,
			'auth_callback' => function () { return current_user_can( 'edit_posts' ); },
		) );
	}
} );

/* Flush the URLs once after this arrives, so /projects/ works straight away. */
add_action( 'init', function () {
	if ( get_option( 'cc_projects_rewrite' ) !== '2' ) { // 2: projects moved under /our-stories/
		flush_rewrite_rules( false );
		update_option( 'cc_projects_rewrite', '2' );
	}
}, 99 );

/* Order: the number field first (highest = newest), then menu order. */
add_action( 'pre_get_posts', function ( $q ) {
	if ( ! is_admin() && $q->is_main_query() && $q->is_post_type_archive( CC_PROJECT ) ) {
		$q->set( 'posts_per_page', 50 );
		$q->set( 'orderby', array( 'menu_order' => 'ASC', 'date' => 'DESC' ) );
	}
} );

/* ---------- Admin box ---------- */

add_action( 'admin_enqueue_scripts', function () {
	$s = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( $s && CC_PROJECT === $s->post_type ) {
		wp_enqueue_media();
	}
} );

add_action( 'add_meta_boxes', function () {
	add_meta_box( 'cc-project', 'Project details', 'cc_project_box', CC_PROJECT, 'normal', 'high' );
} );

function cc_project_box( $post ) {
	wp_nonce_field( 'cc_project_save', 'cc_project_nonce' );
	echo '<table class="form-table" role="presentation">';
	foreach ( cc_project_fields() as $k => $f ) {
		$v    = cc_project_get( $post->ID, $k );
		$name = 'cc_p[' . $k . ']';
		echo '<tr><th><label for="cc_p_' . esc_attr( $k ) . '">' . esc_html( $f[0] ) . '</label></th><td>';
		if ( 'select' === $f[1] ) {
			echo '<select id="cc_p_' . esc_attr( $k ) . '" name="' . esc_attr( $name ) . '">';
			foreach ( $f[2] as $ok => $ol ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $ok ), selected( $v, $ok, false ), esc_html( $ol ) );
			}
			echo '</select>';
		} elseif ( 'textarea' === $f[1] ) {
			printf( '<textarea id="cc_p_%1$s" name="%2$s" rows="4" class="large-text">%3$s</textarea>', esc_attr( $k ), esc_attr( $name ), esc_textarea( $v ) );
		} elseif ( 'image' === $f[1] ) {
			printf(
				'<div class="cc-pimg"><img src="%4$s" alt="" style="display:%5$s;max-width:320px;height:auto;margin:0 0 8px"><input id="cc_p_%1$s" type="url" name="%3$s" value="%4$s" class="regular-text" style="width:100%%;margin-bottom:8px" placeholder="https://…"><button type="button" class="button cc-pimg__pick">Choose image</button> <button type="button" class="button-link cc-pimg__clear" style="margin-left:8px">Remove</button></div>',
				esc_attr( $k ), '', esc_attr( $name ), esc_attr( $v ), $v ? 'block' : 'none'
			);
		} else {
			printf( '<input id="cc_p_%1$s" type="%2$s" name="%3$s" value="%4$s" class="regular-text" style="width:100%%">', esc_attr( $k ), in_array( $f[1], array( 'url', 'date' ), true ) ? $f[1] : 'text', esc_attr( $name ), esc_attr( $v ) );
		}
		if ( 'select' !== $f[1] && ! empty( $f[2] ) ) {
			echo '<p class="description">' . esc_html( $f[2] ) . '</p>';
		}
		echo '</td></tr>';
	}
	?>
<script>
jQuery(function($){
	$(document).on('click','.cc-pimg__pick',function(e){e.preventDefault();var box=$(this).closest('.cc-pimg');
		var fr=wp.media({title:'Choose the film thumbnail',library:{type:'image'},multiple:false,button:{text:'Use this image'}});
		fr.on('select',function(){var a=fr.state().get('selection').first().toJSON();var u=(a.sizes&&a.sizes.large?a.sizes.large.url:a.url);
			if(a.sizes&&a.sizes.full&&a.width<=2400)u=a.sizes.full.url;
			box.find('input').val(u);box.find('img').attr('src',u).show();});
		fr.open();});
	$(document).on('click','.cc-pimg__clear',function(e){e.preventDefault();var box=$(this).closest('.cc-pimg');box.find('input').val('');box.find('img').hide();});
	$(document).on('change','.cc-pimg input',function(){var u=$(this).val();$(this).closest('.cc-pimg').find('img').attr('src',u).toggle(!!u);});
});
</script>
	<?php
	echo '</table><p class="description">The intro under the title is the <strong>Excerpt</strong> (sidebar). The cover is the <strong>Featured image</strong>. Build the story below with the "Project" patterns: chapter, photo row, quote.</p>';
}

add_action( 'save_post_' . CC_PROJECT, function ( $id ) {
	if ( ! isset( $_POST['cc_project_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['cc_project_nonce'] ), 'cc_project_save' ) || ! current_user_can( 'edit_post', $id ) ) {
		return;
	}
	$in = (array) wp_unslash( $_POST['cc_p'] ?? array() ); // phpcs:ignore -- sanitised per field below.
	foreach ( cc_project_fields() as $k => $f ) {
		if ( ! isset( $in[ $k ] ) ) {
			continue;
		}
		$v = in_array( $f[1], array( 'url', 'image' ), true ) ? esc_url_raw( trim( $in[ $k ] ) ) : ( 'textarea' === $f[1] ? sanitize_textarea_field( $in[ $k ] ) : sanitize_text_field( $in[ $k ] ) );
		update_post_meta( $id, '_cc_p_' . $k, $v );
	}
} );

/* ---------- Helpers ---------- */

function cc_project_cover( $id, $size = 'large' ) {
	$img = get_the_post_thumbnail_url( $id, $size );
	if ( ! $img ) {
		$img = cc_project_get( $id, 'hero_url' );
	}
	if ( ! $img ) {
		$v = cc_project_video( cc_project_get( $id, 'film' ) );
		$img = $v['thumb'] ?? '';
	}
	return $img;
}

/** "Project 08 · Film · 2025" */
function cc_project_eyebrow( $id, $with_num = true ) {
	$bits = array();
	$num  = cc_project_get( $id, 'num' );
	if ( $with_num && $num ) {
		$bits[] = 'Project ' . $num;
	}
	foreach ( array( 'kind', 'years' ) as $k ) {
		if ( cc_project_get( $id, $k ) ) {
			$bits[] = cc_project_get( $id, $k );
		}
	}
	return implode( ' · ', $bits );
}

/**
 * What kind of video a link is, and how to embed it.
 * Returns [type, embed, thumb] or [].
 */
function cc_project_video( $url ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return array();
	}
	if ( preg_match( '~(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([\w-]{11})~', $url, $m ) ) {
		return array( 'type' => 'iframe', 'embed' => 'https://www.youtube-nocookie.com/embed/' . $m[1] . '?autoplay=1&rel=0&modestbranding=1', 'thumb' => 'https://i.ytimg.com/vi/' . $m[1] . '/maxresdefault.jpg', 'watch' => 'https://www.youtube.com/watch?v=' . $m[1] );
	}
	if ( preg_match( '~vimeo\.com/(?:video/)?(\d+)~', $url, $m ) ) {
		return array( 'type' => 'iframe', 'embed' => 'https://player.vimeo.com/video/' . $m[1] . '?autoplay=1&dnt=1', 'thumb' => '', 'watch' => 'https://vimeo.com/' . $m[1] );
	}
	// Bunny Stream: iframe.mediadelivery.net/embed/<library>/<video> or /play/<library>/<video>.
	if ( preg_match( '~(?:iframe|player)\.mediadelivery\.net/(?:embed|play)/(\d+)/([\w-]+)~', $url, $m ) ) {
		$cdn = cc_bunny_cdn_hosts();
		return array( 'type' => 'iframe', 'embed' => 'https://iframe.mediadelivery.net/embed/' . $m[1] . '/' . $m[2] . '?autoplay=true&preload=true', 'thumb' => isset( $cdn[ $m[1] ] ) ? 'https://' . $cdn[ $m[1] ] . '/' . $m[2] . '/thumbnail.jpg' : '', 'watch' => '', 'host' => 'bunny', 'hls' => isset( $cdn[ $m[1] ] ) ? 'https://' . $cdn[ $m[1] ] . '/' . $m[2] . '/playlist.m3u8' : '' );
	}
	if ( preg_match( '~\.(mp4|webm|mov)(\?|$)~i', $url ) ) {
		return array( 'type' => 'file', 'embed' => $url, 'thumb' => '', 'watch' => '' );
	}
	return array( 'type' => 'iframe', 'embed' => $url, 'thumb' => '', 'watch' => '' );
}

/**
 * Bunny Stream libraries and their CDN hostname (Stream → library → API: "CDN Hostname").
 * Used for the film's preview image. Add a line when a new library is made.
 */
function cc_bunny_cdn_hosts() {
	return apply_filters( 'cc_bunny_cdn_hosts', array(
		'812095' => 'vz-49429c87-605.b-cdn.net',
	) );
}

/** A film that loads only when played. */
function cc_project_player( $url, $poster = '', $label = 'Play the film' ) {
	$v = cc_project_video( $url );
	if ( ! $v ) {
		return '';
	}
	$poster = $poster ?: $v['thumb'];
	if ( 'file' === $v['type'] ) {
		return sprintf( '<div class="cc-player cc-player--file"><video controls playsinline preload="none"%s src="%s"></video></div>', $poster ? ' poster="' . esc_url( $poster ) . '"' : '', esc_url( $v['embed'] ) );
	}
	return sprintf(
		'<div class="cc-player" data-embed="%1$s"%4$s>%2$s<button type="button" class="cc-player__play" aria-label="%3$s"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5v14l11-7z" fill="currentColor"/></svg><span>%3$s</span></button></div>',
		esc_url( $v['embed'] ),
		$poster ? '<img src="' . esc_url( $poster ) . '" alt="' . esc_attr( 'Play the film' === $label ? 'Film still' : $label ) . '" width="1280" height="720" loading="lazy" decoding="async">' : '',
		esc_html( $label ),
		! empty( $v['hls'] ) ? ' data-hls="' . esc_url( $v['hls'] ) . '"' : ''
	);
}

/* ---------- Lists: home section + /projects/ ---------- */

function cc_projects_query( $limit = -1, $exclude = 0 ) {
	return get_posts( array(
		'post_type' => CC_PROJECT, 'post_status' => 'publish', 'numberposts' => $limit,
		'orderby' => array( 'menu_order' => 'ASC', 'date' => 'DESC' ), 'exclude' => $exclude ? array( $exclude ) : array(),
	) );
}

function cc_project_card( $p, $big = false ) {
	$id  = $p->ID;
	$img = cc_project_cover( $id, $big ? 'large' : 'medium_large' );
	$fs  = function_exists( 'cc_focus_style' ) && has_post_thumbnail( $id ) ? cc_focus_style( get_post_thumbnail_id( $id ) ) : '';
	$has_film = '' !== cc_project_get( $id, 'film' );
	return sprintf(
		'<li class="cc-pcard" data-kind="%1$s"><a href="%2$s"><span class="cc-pcard__img">%3$s%4$s</span><span class="cc-pcard__eye">%5$s</span><b class="cc-pcard__title">%6$s</b><span class="cc-pcard__sub">%7$s</span></a></li>',
		esc_attr( sanitize_title( cc_project_get( $id, 'kind' ) ) ),
		esc_url( get_permalink( $id ) ),
		$img ? '<img src="' . esc_url( $img ) . '" alt="" loading="lazy" decoding="async"' . ( $fs ? ' style="' . esc_attr( $fs ) . '"' : '' ) . '>' : '',
		$has_film ? '<span class="cc-pcard__play" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M8 5v14l11-7z" fill="currentColor"/></svg></span>' : '',
		esc_html( cc_project_eyebrow( $id, false ) . ( cc_project_get( $id, 'with' ) ? ' · ' . cc_project_get( $id, 'with' ) : '' ) ),
		esc_html( get_the_title( $id ) ),
		esc_html( wp_strip_all_tags( get_the_excerpt( $id ) ) )
	);
}

function cc_project_feature( $p ) {
	$id    = $p->ID;
	$color = cc_project_get( $id, 'color' ) ?: 'pink';
	$tags  = array_filter( array( cc_project_get( $id, 'kind' ), cc_project_get( $id, 'with' ) ) );
	return sprintf(
		'<a class="cc-pfeat max" href="%1$s"><span class="cc-pfeat__txt cc-bg--%2$s"><span class="cc-pfeat__tags">%3$s</span><b class="cc-pfeat__title">%4$s</b><span class="cc-pfeat__sub">%5$s</span><span class="cc-pfeat__more">See the project →</span></span><span class="cc-pfeat__img">%6$s</span></a>',
		esc_url( get_permalink( $id ) ),
		esc_attr( $color ),
		implode( '', array_map( function ( $t ) { return '<span class="st">' . esc_html( $t ) . '</span>'; }, $tags ) ),
		esc_html( get_the_title( $id ) ),
		esc_html( wp_strip_all_tags( get_the_excerpt( $id ) ) ),
		cc_project_cover( $id ) ? '<img src="' . esc_url( cc_project_cover( $id ) ) . '" alt="" loading="lazy" decoding="async">' : ''
	);
}

/**
 * [cc_projects] — home: newest as a big card + the next three, and a link to all.
 * [cc_projects all="1"] — the overview page: filter + every project.
 */
add_shortcode( 'cc_projects', function ( $atts ) {
	$a     = shortcode_atts( array( 'all' => '0' ), $atts );
	$all   = '1' === $a['all'];
	if ( ! $all && ! get_option( 'cc_projects_on_home', 0 ) ) {
		return ''; // Hidden from the landing page (switch on the Projects screen).
	}
	$items = cc_projects_query();
	if ( ! $items ) {
		return '';
	}
	$out = '';
	if ( $all ) {
		$kinds = array();
		foreach ( $items as $p ) {
			$k = cc_project_get( $p->ID, 'kind' );
			if ( $k ) {
				$kinds[ sanitize_title( $k ) ] = cc_project_fields()['kind'][2][ $k ] ?? $k;
			}
		}
		$out .= '<section class="cc-projs cc-projs--all"><div class="cc-projs__intro max"><p class="cc-crumb">The collective&nbsp;&nbsp;/&nbsp;&nbsp;<span>Projects</span></p><h1 class="cc-projs__h1">Projects</h1><p class="cc-projs__lede">Films, races, repaints and long rides. What happens when you share good bikes with people who ride them hard.</p></div>';
		if ( count( $kinds ) > 1 ) {
			$out .= '<div class="chips cc-projs__chips max" role="group" aria-label="Filter projects"><button type="button" class="chip on" data-k="" aria-pressed="true">All</button>';
			foreach ( $kinds as $k => $l ) {
				$out .= '<button type="button" class="chip" data-k="' . esc_attr( $k ) . '" aria-pressed="false">' . esc_html( $l ) . '</button>';
			}
			$out .= '</div>';
		}
		$out .= '<ul class="cc-projs__grid cc-projs__grid--all max">' . implode( '', array_map( 'cc_project_card', $items ) ) . '</ul></section>';
		return $out;
	}
	$first = array_shift( $items );
	$out  .= '<section class="cc-projs sect" id="projects"><div class="in max cc-projs__head"><div><h2 class="h">Projects</h2><p class="sub">Films, races, repaints and long rides from the collective.</p></div><a class="cc-projs__all" href="' . esc_url( get_post_type_archive_link( CC_PROJECT ) ) . '">All stories →</a></div>';
	$out  .= cc_project_feature( $first );
	$out  .= '<ul class="cc-projs__grid max">' . implode( '', array_map( 'cc_project_card', array_slice( $items, 0, 4 ) ) ) . '</ul>';
	$out  .= '<a class="cc-projs__more max" href="' . esc_url( get_post_type_archive_link( CC_PROJECT ) ) . '">All ' . ( count( $items ) + 1 ) . ' projects</a></section>';
	return $out;
} );

/* ---------- One project ---------- */

add_shortcode( 'cc_project_hero', function () {
	$id = get_the_ID();
	if ( ! $id || CC_PROJECT !== get_post_type( $id ) ) {
		return '';
	}
	$look  = cc_project_get( $id, 'look' ) ?: 'cc';
	$cover = cc_project_cover( $id, 'full' );
	$fs    = function_exists( 'cc_focus_style' ) && has_post_thumbnail( $id ) ? cc_focus_style( get_post_thumbnail_id( $id ) ) : '';
	$vid   = cc_project_get( $id, 'hero_video' );
	$media = $vid
		? '<video class="cc-phero__media" autoplay muted loop playsinline preload="metadata"' . ( $cover ? ' poster="' . esc_url( $cover ) . '"' : '' ) . ' src="' . esc_url( $vid ) . '"></video>'
		: ( has_post_thumbnail( $id )
			? wp_get_attachment_image( get_post_thumbnail_id( $id ), 'full', false, array( 'class' => 'cc-phero__media', 'fetchpriority' => 'high', 'loading' => 'eager', 'decoding' => 'async', 'sizes' => '100vw', 'alt' => trim( (string) get_post_meta( get_post_thumbnail_id( $id ), '_wp_attachment_image_alt', true ) ) ?: get_the_title( $id ) ) )
			: ( $cover ? '<img class="cc-phero__media" src="' . esc_url( $cover ) . '" alt="' . esc_attr( get_the_title( $id ) ) . '" fetchpriority="high"' . ( $fs ? ' style="' . esc_attr( $fs ) . '"' : '' ) . '>' : '' ) );
	$intro = has_excerpt( $id ) ? '<p class="cc-phero__intro">' . esc_html( get_the_excerpt( $id ) ) . '</p>' : '';
	$out   = '<header class="cc-phero cc-phero--' . esc_attr( $look ) . '">';
	if ( 'build' === $look ) {
		$tag  = cc_project_get( $id, 'tagline' );
		$out .= '<div class="cc-phero__pic">' . $media . '</div><div class="cc-phero__over max"><p class="cc-phero__eye">[' . esc_html( cc_project_eyebrow( $id ) ) . ']</p><h1 class="cc-phero__title">' . esc_html( get_the_title( $id ) ) . '</h1>' . ( $tag ? '<p class="cc-phero__tag">' . esc_html( $tag ) . '</p>' : '' ) . '</div></header>' . cc_project_credits( $id );
		return $out;
	}
	$logo = 'story' === $look ? sanitize_file_name( (string) cc_project_get( $id, 'logo' ) ) : '';
	$logo = $logo && is_readable( get_theme_file_path( 'assets/images/logos/' . $logo . '.svg' ) ) ? (string) file_get_contents( get_theme_file_path( 'assets/images/logos/' . $logo . '.svg' ) ) : '';
	if ( $logo ) {
		// The event's own logo on the cover photo, the way its website shows it. The title stays for search and screen readers.
		$logo = preg_replace( '/<svg\b/', '<svg aria-hidden="true" focusable="false" class="cc-phero__logo"', preg_replace( '/<\?xml.*?\?>/s', '', $logo ), 1 );
		$out .= '<div class="cc-phero__stage"><div class="cc-phero__pic">' . $media . '</div>'
			. '<p class="cc-phero__eye max">' . esc_html( cc_project_eyebrow( $id ) ) . '</p>'
			. '<h1 class="cc-phero__lockup"><span class="screen-reader-text">' . esc_html( get_the_title( $id ) ) . '</span>' . $logo . '</h1></div>'
			. ( $intro ? '<div class="cc-phero__top max">' . $intro . '</div>' : '' ) . cc_project_credits( $id );
		return $out . '</header>';
	}
	if ( 'standert' === $look || 'story' === $look ) {
		$out .= '<div class="cc-phero__top max"><p class="cc-phero__eye">' . esc_html( cc_project_eyebrow( $id ) ) . '</p><h1 class="cc-phero__title">' . esc_html( get_the_title( $id ) ) . '</h1>' . $intro . '</div>' . cc_project_credits( $id ) . '<div class="cc-phero__pic">' . $media . '</div>';
	} else {
		$out .= '<div class="cc-phero__pic">' . $media . '</div><div class="cc-phero__over max"><p class="cc-phero__eye">' . esc_html( cc_project_eyebrow( $id ) ) . '</p><h1 class="cc-phero__title">' . esc_html( get_the_title( $id ) ) . '</h1>' . $intro . '</div>';
		$out .= '</header>' . cc_project_credits( $id );
		return $out;
	}
	return $out . '</header>';
} );

function cc_project_credits( $id ) {
	$rows = array();
	if ( cc_project_get( $id, 'with' ) ) {
		$rows[] = array( 'With', cc_project_get( $id, 'with' ) );
	}
	foreach ( preg_split( '/\r?\n/', cc_project_get( $id, 'credits' ) ) as $line ) {
		if ( strpos( $line, ':' ) ) {
			list( $l, $v ) = array_map( 'trim', explode( ':', $line, 2 ) );
			$rows[] = array( $l, $v );
		}
	}
	if ( ! $rows ) {
		return '';
	}
	return '<dl class="cc-pcred cc-pcred--' . esc_attr( cc_project_get( $id, 'look' ) ?: 'cc' ) . '"><div class="cc-pcred__in max">' . implode( '', array_map( function ( $r ) {
		return '<div><dt>' . esc_html( $r[0] ) . '</dt><dd>' . esc_html( $r[1] ) . '</dd></div>';
	}, $rows ) ) . '</div></dl>';
}

add_shortcode( 'cc_project_film', function () {
	$id   = get_the_ID();
	$film = $id ? cc_project_get( $id, 'film' ) : '';
	if ( ! $film ) {
		return '';
	}
	$v     = cc_project_video( $film );
	$title = cc_project_get( $id, 'film_title' ) ?: 'The film';
	return '<section class="cc-pfilm cc-pfilm--' . esc_attr( cc_project_get( $id, 'look' ) ?: 'cc' ) . '" id="film"><div class="max cc-pfilm__in"><p class="cc-pfilm__eye">' . esc_html( $title ) . '</p>'
		. cc_project_player( $film, cc_project_get( $id, 'film_poster' ) ?: ( $v['thumb'] ? '' : cc_project_cover( $id, 'full' ) ), 'Play ' . strtolower( $title ) )
		. ( ! empty( $v['watch'] ) ? '<a class="cc-pfilm__ext" href="' . esc_url( $v['watch'] ) . '" target="_blank" rel="noopener">Watch on ' . ( false !== strpos( $v['watch'], 'vimeo' ) ? 'Vimeo' : 'YouTube' ) . ' <svg class="cc-ext" width="11" height="11" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M2.5 9.5 9.5 2.5M3.5 2.5h6v6" fill="none" stroke="currentColor" stroke-width="1.1"/></svg></a>' : '' )
		. '</div></section>';
} );

add_shortcode( 'cc_project_end', function () {
	$id = get_the_ID();
	if ( ! $id || CC_PROJECT !== get_post_type( $id ) ) {
		return '';
	}
	$out  = '';
	$link = cc_project_get( $id, 'link' );
	if ( $link ) {
		$ext  = ! ( 0 === strpos( $link, home_url() ) || 0 === strpos( $link, '/' ) );
		$out .= '<section class="cc-pend"><div class="max cc-pend__in"><p class="cc-pend__eye">' . esc_html( get_the_title( $id ) ) . '</p><a class="cc-pend__btn" href="' . esc_url( $link ) . '"' . ( $ext ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( cc_project_get( $id, 'link_label' ) ?: 'Go to the project page' ) . ( $ext ? ' <svg class="cc-ext" width="11" height="11" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M2.5 9.5 9.5 2.5M3.5 2.5h6v6" fill="none" stroke="currentColor" stroke-width="1.1"/></svg>' : ' →' ) . '</a></div></section>';
	}
	// Previous / next in the list order.
	$all = wp_list_pluck( cc_projects_query(), 'ID' );
	$i   = array_search( $id, $all, true );
	if ( false !== $i && count( $all ) > 1 ) {
		$prev = $all[ ( $i - 1 + count( $all ) ) % count( $all ) ];
		$next = $all[ ( $i + 1 ) % count( $all ) ];
		$out .= sprintf(
			'<nav class="cc-pnav" aria-label="More stories"><div class="max cc-pnav__in"><a href="%1$s"><small>← Previous</small><b>%2$s</b></a><a href="%3$s"><small>Next →</small><b>%4$s</b></a></div><p class="max cc-pnav__all"><a href="%5$s">All stories</a></p></nav>',
			esc_url( get_permalink( $prev ) ), esc_html( get_the_title( $prev ) ), esc_url( get_permalink( $next ) ), esc_html( get_the_title( $next ) ), esc_url( get_post_type_archive_link( CC_PROJECT ) )
		);
	}
	return $out;
} );

/* Body class for the look, so the whole page follows it. */
add_filter( 'body_class', function ( $c ) {
	if ( is_singular( CC_PROJECT ) ) {
		$c[] = 'cc-proj';
		$c[] = 'cc-proj--' . ( cc_project_get( get_queried_object_id(), 'look' ) ?: 'cc' );
		if ( 'build' === cc_project_get( get_queried_object_id(), 'look' ) ) {
			$c[] = 'cc-proj--story'; // a build page reads like a story: same paper, type and hairlines
		}
		// A story laid out in rows (splits, pairs, text rows) reads as one grid, edge to edge.
		$body = (string) get_post_field( 'post_content', get_queried_object_id() );
		if ( false !== strpos( $body, 'cc-row' ) || false !== strpos( $body, 'cc-split' ) ) {
			$c[] = 'cc-grid-story';
		}
	}
	if ( is_post_type_archive( CC_PROJECT ) ) {
		$c[] = 'cc-projects-page';
	}
	return $c;
} );

/* Player + filter: tiny script, only where projects show. */
add_action( 'wp_footer', function () {
	?>
<script>
(function(){
/* Films: where the browser plays the stream itself (phones, Safari), the film is readied behind its thumbnail
   and starts with the tap. Elsewhere, or if the stream can't be read, the host's own player loads on the tap. */
var HLS=(function(){var t=document.createElement('video');return !!(t.canPlayType&&t.canPlayType('application/vnd.apple.mpegurl'));})();
function frame(p){var f=document.createElement('iframe');f.src=p.dataset.embed;f.allow='autoplay; fullscreen; picture-in-picture; encrypted-media';f.allowFullscreen=true;f.title='Film';p.innerHTML='';p.appendChild(f);p._v=null;p.classList.add('is-on');}
function warm(p){if(p._v||p._bad||!HLS||!p.dataset.hls)return;var v=document.createElement('video'),im=p.querySelector('img');
  v.setAttribute('playsinline','');v.playsInline=true;v.preload='metadata';if(im)v.poster=im.currentSrc||im.src;
  v.addEventListener('error',function(){p._bad=1;if(p._v!==v)return;if(p.classList.contains('is-on')){frame(p);}else{v.remove();p._v=null;}});
  v.src=p.dataset.hls;p.insertBefore(v,p.firstChild);p._v=v;}
var ps=[].slice.call(document.querySelectorAll('.cc-player[data-hls]'));
if(HLS&&ps.length&&'IntersectionObserver' in window&&!(navigator.connection&&navigator.connection.saveData)){
  var wio=new IntersectionObserver(function(es){es.forEach(function(en){if(en.isIntersecting){warm(en.target);wio.unobserve(en.target);}});},{rootMargin:'600px 0px'});
  ps.forEach(function(p){wio.observe(p);});}
document.addEventListener('click',function(e){
  var b=e.target.closest('.cc-player__play'); if(b){var p=b.closest('.cc-player');warm(p);var v=p._v;
    if(v){var im=p.querySelector('img');if(im)im.remove();b.remove();v.controls=true;v.preload='auto';p.classList.add('is-on');var pr=v.play();if(pr&&pr.catch)pr.catch(function(){});return;}
    frame(p);return;}
  var c=e.target.closest('.cc-projs__chips .chip'); if(c){var bar=c.parentNode,k=c.dataset.k;
    bar.querySelectorAll('.chip').forEach(function(x){var on=x===c;x.classList.toggle('on',on);x.setAttribute('aria-pressed',on?'true':'false');});
    document.querySelectorAll('.cc-projs__grid--all .cc-pcard').forEach(function(li){li.hidden=!!k&&li.dataset.kind!==k;});}
});
})();
</script>
	<?php
}, 30 );

/* ---------- Block patterns for the project body ---------- */

add_action( 'init', function () {
	register_block_pattern_category( 'cc-project', array( 'label' => 'Project' ) );
	$img = get_theme_file_uri( 'assets/images/strip.webp' );
	foreach ( array( 'ink' => 'dark', 'ochre' => 'ochre', 'pink' => 'pink', 'sand' => 'sand', 'paper' => 'light' ) as $c => $label ) {
		register_block_pattern( 'community-connect/project-chapter-' . $c, array(
			'title'      => 'Project chapter (' . $label . ')',
			'categories' => array( 'cc-project' ),
			'postTypes'  => array( CC_PROJECT ),
			'content'    => '<!-- wp:group {"className":"cc-chap cc-chap--' . $c . '","align":"full","layout":{"type":"default"}} --><div class="wp-block-group alignfull cc-chap cc-chap--' . $c . '"><!-- wp:group {"className":"cc-chap__txt","layout":{"type":"default"}} --><div class="wp-block-group cc-chap__txt"><!-- wp:paragraph {"className":"cc-chap__n"} --><p class="cc-chap__n">01 — Chapter</p><!-- /wp:paragraph --><!-- wp:heading --><h2 class="wp-block-heading">A short headline.</h2><!-- /wp:heading --><!-- wp:paragraph --><p>A few sentences about this part of the project.</p><!-- /wp:paragraph --></div><!-- /wp:group --><!-- wp:group {"className":"cc-chap__media","layout":{"type":"default"}} --><div class="wp-block-group cc-chap__media"><!-- wp:image {"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="' . esc_url( $img ) . '" alt=""/></figure><!-- /wp:image --></div><!-- /wp:group --></div><!-- /wp:group -->',
		) );
	}
	register_block_pattern( 'community-connect/project-photos', array(
		'title' => 'Project photo row', 'categories' => array( 'cc-project' ), 'postTypes' => array( CC_PROJECT ),
		'content' => '<!-- wp:gallery {"columns":3,"linkTo":"none","className":"cc-pgal","align":"wide"} --><figure class="wp-block-gallery alignwide has-nested-images columns-3 cc-pgal"></figure><!-- /wp:gallery -->',
	) );
	register_block_pattern( 'community-connect/project-quote', array(
		'title' => 'Project quote', 'categories' => array( 'cc-project' ), 'postTypes' => array( CC_PROJECT ),
		'content' => '<!-- wp:quote {"className":"cc-pquote"} --><blockquote class="wp-block-quote cc-pquote"><!-- wp:paragraph --><p>A line someone said on the ride.</p><!-- /wp:paragraph --><cite>Name</cite></blockquote><!-- /wp:quote -->',
	) );
} );

/* ---------- While no project is public: no links, no overview page ---------- */

function cc_projects_public() {
	static $n = null;
	if ( null === $n ) {
		$n = (int) ( wp_count_posts( CC_PROJECT )->publish ?? 0 );
	}
	return $n > 0;
}

// Menu and footer links to /projects/ disappear until a project is published and the switch is on.
add_filter( 'render_block', function ( $html, $block ) {
	if ( ( cc_projects_public() && get_option( 'cc_projects_on_home', 0 ) ) || false === strpos( $html, '/projects/' ) ) {
		return $html; // Shown only when a project is published and the switch on the Projects screen is on.
	}
	if ( 'core/navigation-link' === $block['blockName'] && '/projects/' === ( $block['attrs']['url'] ?? '' ) ) {
		return '';
	}
	if ( 'core/paragraph' === $block['blockName'] && preg_match( '~^\s*<p><a href="/projects/">[^<]*</a></p>\s*$~', $html ) ) {
		return '';
	}
	return $html;
}, 10, 2 );

// The overview page is a 404 for visitors until then (logged-in editors still see it).
add_action( 'template_redirect', function () {
	if ( is_post_type_archive( CC_PROJECT ) && ! cc_projects_public() && ! current_user_can( 'edit_posts' ) ) {
		global $wp_query;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}
} );

/* ---------- Switch: projects on the landing page ---------- */

add_action( 'admin_notices', function () {
	$screen = get_current_screen();
	if ( ! $screen || 'edit-' . CC_PROJECT !== $screen->id || ! current_user_can( 'edit_theme_options' ) ) {
		return;
	}
	$on  = (bool) get_option( 'cc_projects_on_home', 0 );
	$url = wp_nonce_url( admin_url( 'admin-post.php?action=cc_projects_home&on=' . ( $on ? 0 : 1 ) ), 'cc_projects_home' );
	printf(
		'<div class="notice notice-info"><p><strong>On the website:</strong> the Projects section on the landing page and the Projects links in the menu and footer are %s. <a class="button" href="%s">%s</a></p></div>',
		$on ? 'shown' : 'hidden',
		esc_url( $url ),
		$on ? 'Hide them' : 'Show them'
	);
} );

add_action( 'admin_post_cc_projects_home', function () {
	if ( ! current_user_can( 'edit_theme_options' ) ) {
		wp_die( 'Not allowed.', 403 );
	}
	check_admin_referer( 'cc_projects_home' );
	update_option( 'cc_projects_on_home', empty( $_GET['on'] ) ? 0 : 1 );
	wp_safe_redirect( admin_url( 'edit.php?post_type=' . CC_PROJECT ) );
	exit;
} );

/* ---------- Our Stories (/our-stories/): our own story first, then the projects ---------- */

function cc_stories_sorted() {
	$items = cc_projects_query();
	usort( $items, function ( $a, $b ) {
		$sa = 'Story' === cc_project_get( $a->ID, 'kind' ) ? 0 : 1;
		$sb = 'Story' === cc_project_get( $b->ID, 'kind' ) ? 0 : 1;
		return $sa <=> $sb; // usort is stable in PHP 8, so the menu order stays inside each group
	} );
	return $items;
}

function cc_story_kind_label( $id ) {
	$k = cc_project_get( $id, 'kind' );
	if ( 'Story' === $k ) {
		return 'Our story';
	}
	$l = cc_project_fields()['kind'][2][ $k ] ?? $k;
	return $l ?: 'Story';
}

function cc_story_block( $p, $i ) {
	$id    = $p->ID;
	$color = array( 'cream', 'pink', 'ink', 'sand' )[ ( $i - 1 ) % 4 ]; // alternating, like the rides blocks
	$tags  = array_filter( array_map( 'trim', explode( ',', cc_project_get( $id, 'tags' ) ) ) );
	$sub   = array_filter( array( cc_project_get( $id, 'years' ), cc_project_get( $id, 'with' ) ? 'with ' . cc_project_get( $id, 'with' ) : '' ) );
	$img   = cc_project_cover( $id, 'large' );
	$fs    = function_exists( 'cc_focus_style' ) && has_post_thumbnail( $id ) ? cc_focus_style( get_post_thumbnail_id( $id ) ) : '';
	$film  = '' !== cc_project_get( $id, 'film' );
	return '<li class="cc-ride cc-ride--' . esc_attr( $color ) . ( $img ? ' has-img' : '' ) . '"><a class="cc-story" href="' . esc_url( get_permalink( $id ) ) . '">'
		. ( $img ? '<span class="cc-story__img" aria-hidden="true"><img src="' . esc_url( $img ) . '" alt="" loading="lazy" decoding="async"' . ( $fs ? ' style="' . esc_attr( $fs ) . '"' : '' ) . '></span>' : '' )
		. '<span class="cc-ride__n">' . sprintf( '%02d', $i ) . ' · ' . esc_html( cc_story_kind_label( $id ) ) . '</span>'
		. '<b class="cc-ride__name">' . esc_html( $p->post_title ) . '</b>' // no "Protected:" prefix on the block
		. ( $sub ? '<span class="cc-ride__when">' . esc_html( implode( ' · ', $sub ) ) . '</span>' : '' )
		. ( $tags ? '<span class="cc-ride__tags">' . implode( '', array_map( function ( $t ) { return '<span>' . esc_html( $t ) . '</span>'; }, $tags ) ) . '</span>' : '' )
		. '<span class="cc-story__txt">' . esc_html( wp_strip_all_tags( '' !== $p->post_excerpt ? $p->post_excerpt : ( $p->post_password ? '' : get_the_excerpt( $id ) ) ) ) . '</span>'
		. '<span class="cc-ride__more"><u>' . ( $film ? 'Watch and read' : 'Read the story' ) . '</u> →</span>'
		. '</a></li>';
}

add_shortcode( 'cc_stories', function () {
	$items = cc_stories_sorted();
	$hero  = get_theme_file_uri( 'assets/images/stories/desert.webp' );
	$out   = '<div class="wp-block-group alignfull cc-cover cc-stories-hero" style="background-image:url(\'' . esc_url( $hero ) . '\');background-position:50% 58%;background-size:cover">'
		. '<p class="is-style-pill-tag">The collective</p><h1 class="wp-block-heading cc-hero-title">Our Stories</h1><p class="cc-l2">One borrowed bike. A lot of stories since.</p><p class="is-style-hand-note">rider to rider x</p></div>'
		. '<div class="wp-block-group alignfull cc-welcome"><p class="cc-crumb">The collective&nbsp;&nbsp;/&nbsp;&nbsp;<span>Our Stories</span></p><p class="cc-welcome-text">How one borrowed bike turned into a collective, and everything we got up to on the bikes since: races, films, repaints and long rides. <a href="/#fleet">Borrow a bike</a></p></div>';
	if ( $items ) {
		$i    = 0;
		$out .= '<div class="wp-block-group alignfull sect cc-rides-sect cc-stories"><div class="wp-block-group in max"><h2 class="wp-block-heading h">Stories from the collective</h2><p class="sub">Where it started, then the races, films, repaints and rides that followed.</p></div>'
			. '<ul class="cc-rides cc-stories__grid max' . ( count( $items ) % 2 ? ' is-odd' : '' ) . '">' . implode( '', array_map( function ( $p ) use ( &$i ) { return cc_story_block( $p, ++$i ); }, $items ) ) . '</ul></div>';
	}
	return $out;
} );

/* Old addresses: /our-story/ is now the first story, /projects/… moved to /our-stories/…. */
add_action( 'template_redirect', function () {
	$path = trim( (string) wp_parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH ), '/' );
	$base = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	if ( $base && 0 === strpos( $path, $base . '/' ) ) {
		$path = substr( $path, strlen( $base ) + 1 );
	}
	if ( 'our-story' === $path ) {
		$first = cc_stories_sorted();
		$to    = $first && 'Story' === cc_project_get( $first[0]->ID, 'kind' ) ? get_permalink( $first[0] ) : home_url( '/our-stories/' );
		wp_safe_redirect( $to, 301 );
		exit;
	}
	if ( preg_match( '~^projects(?:/(.*))?$~', $path, $m ) ) {
		wp_safe_redirect( home_url( '/our-stories/' . ( empty( $m[1] ) ? '' : trailingslashit( $m[1] ) ) ), 301 );
		exit;
	}
}, 1 );

/* "Field project" is now called "Journey": move any stories still saved with the old kind, once. */
add_action( 'init', function () {
	if ( get_option( 'cc_kind_journey' ) ) {
		return;
	}
	global $wpdb;
	$wpdb->update( $wpdb->postmeta, array( 'meta_value' => 'Journey' ), array( 'meta_key' => '_cc_p_kind', 'meta_value' => 'Field project' ) );
	update_option( 'cc_kind_journey', 1 );
}, 100 );
