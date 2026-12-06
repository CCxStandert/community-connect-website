<?php
/**
 * Search and sharing (theme 1.7.0).
 *
 * - A meta description on every page (home: Settings → General; anything else: the "Search & sharing"
 *   box on the page, or its short text).
 * - Link previews (Open Graph + X/Twitter cards) with a 1200×630 image: the page's own share image,
 *   a product card generated from the product photo, or the default sunset card.
 * - Structured data for Google: the organisation, the site, products (price, stock, pre-order),
 *   breadcrumbs, and our own group rides as events.
 * - Sitemap without user pages; cart, checkout and account stay out of search.
 *
 * Steps aside when Yoast SEO or Rank Math is active, so there are never two sets of tags.
 *
 * @package community-connect
 */

defined( 'ABSPATH' ) || exit;

function cc_seo_off() {
	return defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' );
}

const CC_SEO_HOME_DESC = 'A bicycle collective in Cape Town. Borrow one of our Standert bikes for free, join our group rides and race gravel events with us. Not a rental shop, just friends sharing really good bikes.';

/* ---------- Settings → General: home description ---------- */
add_action( 'admin_init', function () {
	register_setting( 'general', 'cc_seo_home_desc', array( 'type' => 'string', 'sanitize_callback' => 'sanitize_textarea_field', 'default' => '' ) );
	add_settings_field( 'cc_seo_home_desc', 'Home page description (Google &amp; link previews)', function () {
		printf( '<textarea name="cc_seo_home_desc" rows="3" class="large-text" maxlength="300" placeholder="%s">%s</textarea><p class="description">About 150 characters. Empty uses the text shown as the placeholder.</p>', esc_attr( CC_SEO_HOME_DESC ), esc_textarea( (string) get_option( 'cc_seo_home_desc' ) ) );
	}, 'general' );
} );

/* ---------- "Search & sharing" box on pages, posts, products and bikes ---------- */
add_action( 'add_meta_boxes', function () {
	foreach ( array( 'page', 'post', 'product', 'cc_bike', 'cc_project' ) as $type ) {
		add_meta_box( 'cc-seo', 'Search & sharing', 'cc_seo_box', $type, 'side', 'low' );
	}
} );
function cc_seo_box( $post ) {
	wp_nonce_field( 'cc_seo', 'cc_seo_nonce' );
	$t = (string) get_post_meta( $post->ID, '_cc_seo_title', true );
	$d = (string) get_post_meta( $post->ID, '_cc_seo_desc', true );
	echo '<p><label><b>Search title</b> (what Google shows as the headline, about 60 characters)<br><input type="text" name="cc_seo_title" class="widefat" maxlength="90" value="' . esc_attr( $t ) . '"></label></p>';
	echo '<p class="description" style="margin-top:-6px">Empty: the page title. " – Community Connect" is added for you.</p>';
	$i = (string) get_post_meta( $post->ID, '_cc_seo_image', true );
	echo '<p><label><b>Description</b> (Google and link previews, about 150 characters)<br><textarea name="cc_seo_desc" rows="4" class="widefat" maxlength="300">' . esc_textarea( $d ) . '</textarea></label></p>';
	echo '<p class="description" style="margin-top:-6px">Empty: the short description or the first lines of the page.</p>';
	echo '<p><label><b>Share image URL</b> (1200 × 630 works best)<br><input type="url" name="cc_seo_image" class="widefat" value="' . esc_attr( $i ) . '"></label></p>';
	echo '<p class="description" style="margin-top:-6px">Empty: the product or featured photo, or the Community Connect card.</p>';
}
add_action( 'save_post', function ( $post_id ) {
	if ( ! isset( $_POST['cc_seo_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['cc_seo_nonce'] ), 'cc_seo' ) || ! current_user_can( 'edit_post', $post_id ) ) {
		return;
	}
	update_post_meta( $post_id, '_cc_seo_title', sanitize_text_field( wp_unslash( $_POST['cc_seo_title'] ?? '' ) ) );
	update_post_meta( $post_id, '_cc_seo_desc', sanitize_textarea_field( wp_unslash( $_POST['cc_seo_desc'] ?? '' ) ) );
	update_post_meta( $post_id, '_cc_seo_image', esc_url_raw( wp_unslash( $_POST['cc_seo_image'] ?? '' ) ) );
} );

/* The search fields can also be set over the REST API (by people who can edit the post). */
add_action( 'init', function () {
	foreach ( array( 'page', 'post', 'product', 'cc_bike', 'cc_project' ) as $type ) {
		foreach ( array( '_cc_seo_title', '_cc_seo_desc', '_cc_seo_image' ) as $key ) {
			register_post_meta( $type, $key, array( 'type' => 'string', 'single' => true, 'show_in_rest' => true, 'auth_callback' => function ( $allowed, $meta_key, $post_id ) { return current_user_can( 'edit_post', $post_id ); } ) );
		}
	}
}, 20 );

/* Search title: replaces the page title in the browser tab, Google and link previews. */
add_filter( 'document_title_parts', function ( $parts ) {
	if ( ! cc_seo_off() && is_singular() && ( $t = (string) get_post_meta( get_queried_object_id(), '_cc_seo_title', true ) ) ) {
		$parts['title'] = $t;
	}
	return $parts;
} );

/* ---------- What a page says about itself ---------- */

function cc_seo_clip( $text, $max = 158 ) {
	$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( (string) $text ) ) ) );
	if ( mb_strlen( $text ) <= $max ) {
		return $text;
	}
	$cut = mb_substr( $text, 0, $max - 1 );
	$cut = preg_replace( '/\s+\S*$/u', '', $cut );
	return rtrim( $cut, " ,;:–-" ) . '…';
}

function cc_seo_description() {
	$id = is_singular() ? get_queried_object_id() : 0;
	if ( $id && ( $own = (string) get_post_meta( $id, '_cc_seo_desc', true ) ) ) {
		return cc_seo_clip( $own );
	}
	if ( is_front_page() ) {
		return cc_seo_clip( get_option( 'cc_seo_home_desc' ) ?: CC_SEO_HOME_DESC, 300 );
	}
	if ( function_exists( 'is_shop' ) && is_shop() ) {
		return 'Merch from our races and rides, and ways to keep the bikes rolling. Everything you spend goes back into Community Connect: the fleet, the overnights and the riders who need a hand to join.';
	}
	if ( is_tax( 'product_cat' ) ) {
		$t = get_queried_object();
		return cc_seo_clip( $t->description ?: $t->name . ' from the Community Connect shop. Everything you spend goes back into the collective.' );
	}
	if ( $id && 'cc_bike' === get_post_type( $id ) ) {
		return cc_seo_clip( get_the_title( $id ) . ': one of our shared Standert bikes in Cape Town. Free to borrow for up to 7 days, no rental fee. Check the dates and send a request.' );
	}
	if ( $id && is_page( $id ) && in_array( get_post_field( 'post_name', $id ), array( 'privacy-policy', 'imprint', 'returns', 'terms' ), true ) ) {
		$legal = array(
			'privacy-policy' => 'How Community Connect handles your data: what we collect when you borrow a bike, shop or sign up, why, and how to ask us to change or delete it.',
			'imprint'        => 'Legal details for Community Connect NPC, the Cape Town bicycle collective: who we are and how to reach us.',
			'returns'        => 'Returns and refunds for Community Connect shop orders: what we take back, how long you have and how to start a return.',
			'terms'          => 'Terms for buying from the Community Connect shop: who you are buying from, prices, delivery and returns.',
		);
		return $legal[ get_post_field( 'post_name', $id ) ];
	}
	if ( $id ) {
		if ( 'product' === get_post_type( $id ) && function_exists( 'wc_get_product' ) && ( $p = wc_get_product( $id ) ) ) {
			return cc_seo_clip( $p->get_short_description() ?: $p->get_description() );
		}
		$post = get_post( $id );
		return cc_seo_clip( has_excerpt( $id ) ? $post->post_excerpt : $post->post_content );
	}
	return cc_seo_clip( get_bloginfo( 'description' ) ?: CC_SEO_HOME_DESC );
}

/** [url, width, height, alt] of the image for link previews. */
function cc_seo_image() {
	$id = is_singular() ? get_queried_object_id() : 0;
	if ( $id && ( $own = (string) get_post_meta( $id, '_cc_seo_image', true ) ) ) {
		return array( $own, 0, 0, get_the_title( $id ) );
	}
	if ( $id && 'product' === get_post_type( $id ) && ( $att = get_post_thumbnail_id( $id ) ) ) {
		$card = cc_seo_card( (int) $att );
		if ( $card ) {
			return array( $card, 1200, 630, get_the_title( $id ) );
		}
	}
	if ( $id && ( $att = get_post_thumbnail_id( $id ) ) && ! is_front_page() ) {
		$card = cc_seo_card( (int) $att, true );
		if ( $card ) {
			return array( $card, 1200, 630, get_the_title( $id ) );
		}
	}
	return array( get_theme_file_uri( 'assets/images/share-default.jpg' ), 1200, 630, 'Community Connect × Standert: we share bikes. A bicycle collective in Cape Town.' );
}

/**
 * A 1200×630 JPG made from an image, cached in uploads/cc-share/.
 * Products: the photo on the shop's grey, with room around it ($fill false).
 * Photos: cropped to fill the card ($fill true).
 */
function cc_seo_card( $att, $fill = false ) {
	if ( ! function_exists( 'imagecreatetruecolor' ) ) {
		return '';
	}
	$src = get_attached_file( $att );
	$big = image_get_intermediate_size( $att, 'large' );
	if ( $big && ! empty( $big['path'] ) ) {
		$try = trailingslashit( wp_get_upload_dir()['basedir'] ) . $big['path'];
		$src = file_exists( $try ) ? $try : $src;
	}
	if ( ! $src || ! file_exists( $src ) ) {
		return '';
	}
	$up   = wp_get_upload_dir();
	$name = 'cc-share/' . $att . '-' . ( $fill ? 'f' : 'p' ) . '-' . filemtime( $src ) . '.jpg';
	$path = trailingslashit( $up['basedir'] ) . $name;
	$url  = trailingslashit( $up['baseurl'] ) . $name;
	if ( file_exists( $path ) ) {
		return $url;
	}
	$img = @imagecreatefromstring( (string) file_get_contents( $src ) ); // phpcs:ignore
	if ( ! $img ) {
		return '';
	}
	wp_mkdir_p( dirname( $path ) );
	$w  = imagesx( $img );
	$h  = imagesy( $img );
	$cv = imagecreatetruecolor( 1200, 630 );
	imagefill( $cv, 0, 0, imagecolorallocate( $cv, 0xED, 0xED, 0xEC ) );
	if ( $fill ) {
		$s  = max( 1200 / $w, 630 / $h );
		$sw = (int) round( 1200 / $s );
		$sh = (int) round( 630 / $s );
		imagecopyresampled( $cv, $img, 0, 0, (int) ( ( $w - $sw ) / 2 ), (int) ( ( $h - $sh ) / 2 ), 1200, 630, $sw, $sh );
	} else {
		$s  = min( 1000 / $w, 540 / $h );
		$dw = (int) round( $w * $s );
		$dh = (int) round( $h * $s );
		// White-backed photos melt into the grey (multiply); transparent PNGs keep their own whites.
		$alpha = ( imagecolorat( $img, 0, 0 ) >> 24 ) > 0;
		if ( ! $alpha && defined( 'IMG_EFFECT_MULTIPLY' ) ) {
			imagelayereffect( $cv, IMG_EFFECT_MULTIPLY );
		} else {
			imagealphablending( $cv, true );
		}
		imagecopyresampled( $cv, $img, (int) ( ( 1200 - $dw ) / 2 ), (int) ( ( 630 - $dh ) / 2 ), 0, 0, $dw, $dh, $w, $h );
	}
	imageinterlace( $cv, true );
	$ok = imagejpeg( $cv, $path, 86 );
	imagedestroy( $cv );
	imagedestroy( $img );
	return $ok ? $url : '';
}

/* ---------- <head> ---------- */
add_action( 'wp_head', function () {
	if ( cc_seo_off() || is_404() || is_search() ) {
		return;
	}
	$desc  = cc_seo_description();
	$title = wp_get_document_title();
	$url   = is_front_page() ? home_url( '/' ) : ( wp_get_canonical_url() ?: home_url( add_query_arg( array() ) ) );
	if ( function_exists( 'is_shop' ) && is_shop() ) {
		$url = get_permalink( wc_get_page_id( 'shop' ) ) ?: home_url( '/shop/' );
	} elseif ( is_tax() ) {
		$url = get_term_link( get_queried_object() );
	}
	list( $img, $iw, $ih, $alt ) = cc_seo_image();
	$type = is_singular( 'product' ) ? 'product' : ( is_singular( array( 'post', 'cc_project' ) ) ? 'article' : 'website' );
	$m    = array(
		array( 'name', 'description', $desc ),
		array( 'property', 'og:site_name', 'Community Connect' ),
		array( 'property', 'og:locale', 'en_ZA' ),
		array( 'property', 'og:type', $type ),
		array( 'property', 'og:title', is_front_page() ? 'Community Connect × Standert: we share bikes' : $title ),
		array( 'property', 'og:description', $desc ),
		array( 'property', 'og:url', $url ),
		array( 'property', 'og:image', $img ),
		array( 'property', 'og:image:alt', $alt ),
		array( 'name', 'twitter:card', 'summary_large_image' ),
		array( 'name', 'twitter:title', is_front_page() ? 'Community Connect × Standert: we share bikes' : $title ),
		array( 'name', 'twitter:description', $desc ),
		array( 'name', 'twitter:image', $img ),
	);
	if ( $iw ) {
		$m[] = array( 'property', 'og:image:width', (string) $iw );
		$m[] = array( 'property', 'og:image:height', (string) $ih );
	}
	if ( 'article' === $type ) {
		$m[] = array( 'property', 'article:published_time', get_the_date( 'c' ) );
		$m[] = array( 'property', 'article:modified_time', get_the_modified_date( 'c' ) );
	}
	if ( 'product' === $type && function_exists( 'wc_get_product' ) && ( $p = wc_get_product( get_queried_object_id() ) ) && ! cc_seo_is_fund( $p ) ) {
		$m[] = array( 'property', 'product:price:amount', (string) $p->get_price() );
		$m[] = array( 'property', 'product:price:currency', get_woocommerce_currency() );
	}
	echo "\n<!-- Community Connect: search & sharing -->\n";
	foreach ( $m as $x ) {
		if ( '' !== (string) $x[2] ) {
			printf( '<meta %s="%s" content="%s">' . "\n", $x[0], esc_attr( $x[1] ), esc_attr( $x[2] ) ); // phpcs:ignore
		}
	}
	if ( ( function_exists( 'is_shop' ) && is_shop() ) || is_tax( 'product_cat' ) ) {
		printf( '<link rel="canonical" href="%s">' . "\n", esc_url( $url ) );
	}
	foreach ( cc_seo_schema() as $graph ) {
		echo '<script type="application/ld+json">' . wp_json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
	}
}, 2 );

function cc_seo_is_fund( $p ) {
	return function_exists( 'cc_is_sponsorship' ) && cc_is_sponsorship( $p );
}

/* ---------- Structured data ---------- */
function cc_seo_schema() {
	$home = home_url( '/' );
	$org  = array(
		'@type' => 'NGO', '@id' => $home . '#org', 'name' => 'Community Connect', 'legalName' => 'Community Connect NPC',
		'url' => $home, 'logo' => get_theme_file_uri( 'assets/images/cc-icon.png' ),
		'description' => 'A bicycle collective in Cape Town that shares Standert bikes for free.',
		'email' => 'contact@community-connect.cc',
		'address' => array( '@type' => 'PostalAddress', 'streetAddress' => '22 Hilyard Street', 'addressLocality' => 'Cape Town', 'postalCode' => '7925', 'addressRegion' => 'Western Cape', 'addressCountry' => 'ZA' ),
		'location' => array( '@type' => 'Place', 'name' => 'Community Connect HUB', 'address' => array( '@type' => 'PostalAddress', 'streetAddress' => '22 Hilyard Street', 'addressLocality' => 'Cape Town', 'postalCode' => '7925', 'addressCountry' => 'ZA' ) ),
		'areaServed' => 'Cape Town',
		'sameAs' => array( 'https://www.instagram.com/cc_x_standert/', 'https://www.strava.com/clubs/cc_x_standert' ),
	);
	$out = array();
	if ( is_front_page() ) {
		$graph = array( $org, array( '@type' => 'WebSite', '@id' => $home . '#site', 'url' => $home, 'name' => 'Community Connect', 'publisher' => array( '@id' => $home . '#org' ), 'inLanguage' => 'en-ZA' ) );
		foreach ( cc_seo_ride_events() as $e ) {
			$graph[] = $e;
		}
		$out[] = array( '@context' => 'https://schema.org', '@graph' => $graph );
	}
	if ( is_singular( 'product' ) && function_exists( 'wc_get_product' ) && ( $p = wc_get_product( get_queried_object_id() ) ) && ! cc_seo_is_fund( $p ) ) {
		$pre   = function_exists( 'cc_is_preorder' ) && cc_is_preorder( $p );
		$avail = $pre ? 'PreOrder' : ( $p->is_in_stock() ? 'InStock' : 'OutOfStock' );
		$imgs  = array_values( array_filter( array_map( function ( $a ) { return wp_get_attachment_image_url( $a, 'large' ); }, array_merge( array( $p->get_image_id() ), $p->get_gallery_image_ids() ) ) ) );
		$offer = array( '@type' => 'Offer', 'url' => get_permalink( $p->get_id() ), 'priceCurrency' => get_woocommerce_currency(), 'price' => (string) $p->get_price(), 'availability' => 'https://schema.org/' . $avail, 'seller' => array( '@id' => $home . '#org' ),
			'shippingDetails' => array( '@type' => 'OfferShippingDetails', 'shippingDestination' => array( '@type' => 'DefinedRegion', 'addressCountry' => 'ZA' ), 'shippingRate' => array( '@type' => 'MonetaryAmount', 'value' => '120', 'currency' => 'ZAR' ) ) );
		$prod  = array( '@type' => 'Product', 'name' => $p->get_name(), 'description' => cc_seo_description(), 'sku' => $p->get_sku(), 'image' => $imgs, 'brand' => array( '@type' => 'Brand', 'name' => 'Community Connect × Standert' ), 'offers' => $offer );
		$crumbs = array( array( 'Shop', get_permalink( wc_get_page_id( 'shop' ) ) ) );
		$cats   = get_the_terms( $p->get_id(), 'product_cat' );
		if ( $cats && ! is_wp_error( $cats ) ) {
			$crumbs[] = array( $cats[0]->name, get_term_link( $cats[0] ) );
		}
		$crumbs[] = array( $p->get_name(), get_permalink( $p->get_id() ) );
		$list     = array();
		foreach ( $crumbs as $i => $c ) {
			$list[] = array( '@type' => 'ListItem', 'position' => $i + 1, 'name' => $c[0], 'item' => $c[1] );
		}
		$out[] = array( '@context' => 'https://schema.org', '@graph' => array( $prod, array( '@type' => 'BreadcrumbList', 'itemListElement' => $list ), $org ) );
	}
	if ( is_singular( 'cc_project' ) ) {
		$out[] = cc_seo_story_schema( get_queried_object_id(), $org );
	}
	return $out;
}

/** A story: the article, its film, and where it sits (Home › Our Stories › title). */
function cc_seo_story_schema( $id, $org ) {
	$home  = home_url( '/' );
	$url   = get_permalink( $id );
	$title = get_the_title( $id );
	$desc  = cc_seo_description();
	$imgs  = array();
	if ( $att = get_post_thumbnail_id( $id ) ) {
		foreach ( array( 'full', 'large' ) as $size ) {
			$src = wp_get_attachment_image_src( $att, $size );
			if ( $src ) {
				$imgs[] = array( '@type' => 'ImageObject', 'url' => $src[0], 'width' => $src[1], 'height' => $src[2] );
				break;
			}
		}
	}
	$article = array(
		'@type' => 'Article', '@id' => $url . '#article', 'headline' => $title, 'description' => $desc,
		'url' => $url, 'mainEntityOfPage' => $url, 'inLanguage' => 'en-ZA',
		'datePublished' => get_the_date( 'c', $id ), 'dateModified' => get_the_modified_date( 'c', $id ),
		'author' => array( '@id' => $home . '#org' ), 'publisher' => array( '@id' => $home . '#org' ),
	);
	if ( $imgs ) {
		$article['image'] = $imgs;
	}
	$kw = array_filter( array_map( 'trim', explode( ',', (string) get_post_meta( $id, '_cc_p_tags', true ) ) ) );
	if ( $kw ) {
		$article['keywords'] = implode( ', ', $kw );
	}
	$graph = array( $article );
	$film  = (string) get_post_meta( $id, '_cc_p_film', true );
	$v     = $film && function_exists( 'cc_project_video' ) ? cc_project_video( $film ) : null;
	if ( $v && ( ! empty( $v['watch'] ) || ! empty( $v['host'] ) ) ) {
		$fdate = (string) get_post_meta( $id, '_cc_p_film_date', true );
		$name  = (string) get_post_meta( $id, '_cc_p_film_title', true );
		$video = array(
			'@type' => 'VideoObject', '@id' => $url . '#film', 'name' => $name ?: $title, 'description' => $desc,
			'thumbnailUrl' => array_values( array_filter( array( $v['thumb'], $imgs ? $imgs[0]['url'] : '' ) ) ),
			'uploadDate' => $fdate ? $fdate . 'T12:00:00+02:00' : get_the_date( 'c', $id ),
			'embedUrl' => preg_replace( '/\?.*$/', '', $v['embed'] ),
			'publisher' => array( '@id' => $home . '#org' ),
		);
		$graph[]                     = $video;
		$graph[0]['video']           = array( '@id' => $url . '#film' );
	}
	$graph[] = array( '@type' => 'BreadcrumbList', 'itemListElement' => array(
		array( '@type' => 'ListItem', 'position' => 1, 'name' => 'Home', 'item' => $home ),
		array( '@type' => 'ListItem', 'position' => 2, 'name' => 'Our Stories', 'item' => get_post_type_archive_link( 'cc_project' ) ),
		array( '@type' => 'ListItem', 'position' => 3, 'name' => $title, 'item' => $url ),
	) );
	$graph[] = $org;
	return array( '@context' => 'https://schema.org', '@graph' => $graph );
}

/** Our own dated group rides (FAR Inverted and the like) as events. Other organisers' races are left to them. */
function cc_seo_ride_events() {
	if ( ! class_exists( 'CC_Fleet_Frontend' ) || ! class_exists( 'CC_Fleet_Records' ) ) {
		return array();
	}
	$out = array();
	foreach ( CC_Fleet_Frontend::upcoming_events() as $e ) {
		$cats = CC_Fleet_Records::event_cats( $e );
		if ( ! in_array( 'group', $cats, true ) || CC_Fleet_Records::is_regular( $e ) || count( $out ) >= 10 ) {
			continue;
		}
		$out[] = array(
			'@type' => 'SportsEvent', 'name' => $e->name, 'startDate' => $e->start_date, 'endDate' => $e->end_date ?: $e->start_date,
			'eventStatus' => 'https://schema.org/EventScheduled', 'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
			'location' => array( '@type' => 'Place', 'name' => $e->location ?: 'Cape Town', 'address' => array( '@type' => 'PostalAddress', 'addressLocality' => 'Cape Town', 'addressCountry' => 'ZA' ) ),
			'description' => cc_seo_clip( $e->description ?: 'A Community Connect group ride.' ),
			'organizer' => array( '@id' => home_url( '/' ) . '#org' ), 'url' => home_url( '/#events' ),
			'image' => get_theme_file_uri( 'assets/images/share-default.jpg' ),
			'isAccessibleForFree' => true,
		);
	}
	return $out;
}

/* ---------- Robots and sitemap ---------- */
add_filter( 'wp_robots', function ( $robots ) {
	$private = function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() );
	$private = $private || ( is_singular() && cc_seo_hidden( get_queried_object_id() ) ) || is_category( 'uncategorized' );
	if ( $private || is_search() ) {
		$robots['noindex'] = true;
		if ( empty( $robots['nofollow'] ) ) {
			$robots['follow'] = true;
		}
	} elseif ( get_option( 'blog_public' ) ) {
		$robots['max-image-preview'] = 'large';
	}
	return $robots;
} );
// No user pages in the sitemap (they'd show login names).
add_filter( 'wp_sitemaps_add_provider', function ( $provider, $name ) {
	return 'users' === $name ? false : $provider;
}, 10, 2 );
add_filter( 'wp_sitemaps_posts_query_args', function ( $args, $type ) {
	$skip = array();
	if ( 'page' === $type && function_exists( 'wc_get_page_id' ) ) {
		$skip = array_filter( array( wc_get_page_id( 'cart' ), wc_get_page_id( 'checkout' ), wc_get_page_id( 'myaccount' ) ) );
	}
	if ( in_array( $type, array( 'page', 'post' ), true ) ) {
		$skip = array_merge( $skip, cc_seo_hidden_ids() );
	}
	if ( $skip ) {
		$args['post__not_in'] = array_values( array_unique( array_merge( $args['post__not_in'] ?? array(), $skip ) ) );
	}
	return $args;
}, 10, 2 );

/*
 * Pages that shouldn't be in Google: a rider's own rides page, and WordPress's untouched
 * starter content ("Hello world!", "Sample Page"). The empty "Uncategorized" archive goes too.
 */
function cc_seo_hidden_ids() {
	static $ids = null;
	if ( null === $ids ) {
		$ids = array();
		foreach ( array( array( 'my-rides', 'page' ), array( 'sample-page', 'page' ), array( 'hello-world', 'post' ) ) as $x ) {
			$p = get_page_by_path( $x[0], OBJECT, $x[1] );
			if ( $p ) {
				$ids[] = (int) $p->ID;
			}
		}
	}
	return $ids;
}
function cc_seo_hidden( $id ) {
	return in_array( (int) $id, cc_seo_hidden_ids(), true );
}
add_filter( 'wp_sitemaps_taxonomies_query_args', function ( $args, $tax ) {
	if ( 'category' === $tax && ( $u = get_category_by_slug( 'uncategorized' ) ) ) {
		$args['exclude'] = array_merge( (array) ( $args['exclude'] ?? array() ), array( (int) $u->term_id ) );
	}
	return $args;
}, 10, 2 );

/* Google Search Console: Settings → General → paste the verification code (or verify by DNS at Cloudflare instead). */
add_action( 'admin_init', function () {
	register_setting( 'general', 'cc_seo_gsc', array( 'type' => 'string', 'sanitize_callback' => function ( $v ) { return preg_replace( '/[^A-Za-z0-9_\-]/', '', preg_match( '/content="([^"]+)"/', (string) $v, $m ) ? $m[1] : (string) $v ); }, 'default' => '' ) );
	add_settings_field( 'cc_seo_gsc', 'Google Search Console code', function () {
		printf( '<input name="cc_seo_gsc" class="regular-text" value="%s" placeholder="paste the HTML tag or just its code"><p class="description">From Search Console → Add property → URL prefix → HTML tag.</p>', esc_attr( (string) get_option( 'cc_seo_gsc' ) ) );
	}, 'general' );
} );
add_action( 'wp_head', function () {
	if ( is_front_page() && ( $c = (string) get_option( 'cc_seo_gsc' ) ) ) {
		printf( '<meta name="google-site-verification" content="%s">' . "\n", esc_attr( $c ) );
	}
}, 1 );

/* ---------- One main heading on the home page ---------- */
// The first hero headline is the page's <h1>, also when the hero was edited in the Site Editor.
add_filter( 'render_block_core/heading', function ( $html ) {
	static $done = false;
	if ( $done || ! is_front_page() || false === strpos( $html, 'cc-hero-title' ) ) {
		return $html;
	}
	$done = true;
	return preg_replace( array( '/<h2(\s|>)/', '/<\/h2>/' ), array( '<h1$1', '</h1>' ), $html, 1 );
} );
