<?php
/**
 * Bring photos from our own other sites into the media library, server to server.
 * POST /wp-json/cc/v1/sideload { urls: [...], parent: post id, alts: { url: alt } }
 * Only for people who can upload files, and only from the hosts listed here.
 *
 * @package community-connect
 */

defined( 'ABSPATH' ) || exit;

add_action( 'rest_api_init', function () {
	register_rest_route( 'cc/v1', '/sideload', array(
		'methods'             => 'POST',
		'permission_callback' => function () {
			return current_user_can( 'upload_files' );
		},
		'callback'            => function ( WP_REST_Request $req ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			$allowed = array( 'roadtodesolation.cc', 'www.roadtodesolation.cc' );
			$parent  = (int) $req->get_param( 'parent' );
			$alts    = (array) $req->get_param( 'alts' );
			$out     = array();
			foreach ( array_slice( (array) $req->get_param( 'urls' ), 0, 12 ) as $url ) {
				$url  = esc_url_raw( (string) $url );
				$host = wp_parse_url( $url, PHP_URL_HOST );
				if ( ! in_array( $host, $allowed, true ) || ! preg_match( '/\.(jpe?g|png|webp)$/i', (string) wp_parse_url( $url, PHP_URL_PATH ) ) ) {
					$out[] = array( 'url' => $url, 'error' => 'not allowed' );
					continue;
				}
				// Already brought over once? Use that.
				$name  = sanitize_file_name( basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ) );
				$found = get_posts( array( 'post_type' => 'attachment', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_cc_source_url', 'meta_value' => $url ) );
				if ( $found ) {
					$out[] = array( 'url' => $url, 'id' => (int) $found[0], 'src' => wp_get_attachment_url( $found[0] ), 'again' => true );
					continue;
				}
				$id = media_sideload_image( $url, $parent, null, 'id' );
				if ( is_wp_error( $id ) ) {
					$out[] = array( 'url' => $url, 'error' => $id->get_error_message() );
					continue;
				}
				update_post_meta( $id, '_cc_source_url', $url );
				if ( ! empty( $alts[ $url ] ) ) {
					update_post_meta( $id, '_wp_attachment_image_alt', sanitize_text_field( $alts[ $url ] ) );
				}
				$out[] = array( 'url' => $url, 'id' => (int) $id, 'src' => wp_get_attachment_url( $id ), 'name' => $name );
			}
			return $out;
		},
	) );
} );
