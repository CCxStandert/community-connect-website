<?php
/**
 * Report 2026: a private page at /report-2026/ for Standert and, later, partners.
 *
 * - Two passwords, set in Settings → Report 2026. One opens the Standert view, the other the partner view.
 *   They are two different pages: the partner view never receives the money section or the proposal.
 * - The words, figures and layout live in the database (option cc_report_2026_html), never in this
 *   repository, because the repository is public. They are loaded as finished HTML by an administrator:
 *   through the REST route cc-report/v1/content, or as a .json file on the settings page.
 * - The page is never indexed or cached, and loads no analytics or other site scripts. Photos and the
 *   page's own style and script come from the theme (assets/report/, assets/css/report.css, assets/js/report.js).
 * - Logged-in administrators can open both views without a password (?view=standert or ?view=partner).
 *
 * @package community-connect
 */

defined( 'ABSPATH' ) || exit;

const CC_REPORT_SLUG     = 'report-2026';
const CC_REPORT_OPT_HTML = 'cc_report_2026_html';
const CC_REPORT_OPT_PW   = 'cc_report_2026_pw';
const CC_REPORT_COOKIE   = 'cc_report_2026';
const CC_REPORT_MIN_PW   = 10;

/** The views: key => label. */
function cc_report_views() {
	return array(
		'standert' => 'Standert view',
		'partner'  => 'Partner view',
	);
}

function cc_report_url( $args = array() ) {
	return add_query_arg( $args, home_url( '/' . CC_REPORT_SLUG . '/' ) );
}

/** Cookie path without the trailing slash, so /report-2026 and /report-2026/ both send it. */
function cc_report_cookie_path() {
	return rtrim( (string) wp_parse_url( cc_report_url(), PHP_URL_PATH ), '/' );
}

/** Saved password hashes: view => hash. */
function cc_report_hashes() {
	$h = get_option( CC_REPORT_OPT_PW, array() );
	return is_array( $h ) ? array_intersect_key( array_filter( $h, 'is_string' ), cc_report_views() ) : array();
}

/** The saved pages: array( 'standert' => html, 'partner' => html, 'updated' => array, 'sha' => array ). */
function cc_report_store() {
	$s = get_option( CC_REPORT_OPT_HTML, array() );
	return is_array( $s ) ? $s : array();
}

function cc_report_can_edit() {
	return current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' );
}

/* ---------- Who is reading: a signed cookie per view ---------- */

/** The signature includes the view's password hash, so a new password signs out everyone on the old one. */
function cc_report_sign( $view, $exp ) {
	$hash = cc_report_hashes()[ $view ] ?? '';
	return hash_hmac( 'sha256', $view . '|' . $exp . '|' . $hash, wp_salt( 'auth' ) );
}

function cc_report_cookie_view() {
	$raw = (string) ( $_COOKIE[ CC_REPORT_COOKIE ] ?? '' );
	if ( ! preg_match( '/^([a-z]+)\.(\d+)\.([a-f0-9]{64})$/', $raw, $m ) ) {
		return '';
	}
	list( , $view, $exp, $sig ) = $m;
	if ( ! isset( cc_report_views()[ $view ] ) || empty( cc_report_hashes()[ $view ] ) || (int) $exp < time() ) {
		return '';
	}
	return hash_equals( cc_report_sign( $view, $exp ), $sig ) ? $view : '';
}

function cc_report_set_cookie( $view ) {
	$exp = time() + 60 * DAY_IN_SECONDS;
	setcookie( CC_REPORT_COOKIE, $view . '.' . $exp . '.' . cc_report_sign( $view, $exp ), array(
		'expires'  => $exp,
		'path'     => cc_report_cookie_path(),
		'secure'   => is_ssl(),
		'httponly' => true,
		'samesite' => 'Lax',
	) );
}

function cc_report_clear_cookie() {
	setcookie( CC_REPORT_COOKIE, '', array(
		'expires'  => time() - YEAR_IN_SECONDS,
		'path'     => cc_report_cookie_path(),
		'secure'   => is_ssl(),
		'httponly' => true,
		'samesite' => 'Lax',
	) );
}

/** Returns the view the password opens, or '' with $error set. Ten wrong tries per address lock it for 15 minutes. */
function cc_report_try_password( $pw, &$error ) {
	$key   = 'cc_report_fail_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	$fails = (int) get_transient( $key );
	if ( $fails >= 10 ) {
		$error = 'Too many tries. Please wait a quarter of an hour and try again.';
		return '';
	}
	$pw = trim( $pw );
	if ( '' !== $pw ) {
		foreach ( cc_report_hashes() as $view => $hash ) {
			if ( $hash && wp_check_password( $pw, $hash ) ) {
				delete_transient( $key );
				return $view;
			}
		}
	}
	set_transient( $key, $fails + 1, 15 * MINUTE_IN_SECONDS );
	$error = 'That password didn’t open anything. Try again?';
	return '';
}

/* ---------- The page ---------- */

add_action( 'parse_request', function ( $wp ) {
	if ( CC_REPORT_SLUG !== trim( (string) $wp->request, '/' ) ) {
		return;
	}
	cc_report_serve();
	exit;
}, 0 );

function cc_report_serve() {
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true ); // Page cache plugins: never store this page.
	}
	nocache_headers();
	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
	header( 'X-LiteSpeed-Cache-Control: no-cache' );
	header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
	header( 'Referrer-Policy: same-origin' );
	header( 'X-Frame-Options: SAMEORIGIN' );
	header( 'Content-Type: text/html; charset=utf-8' );
	status_header( 200 );

	if ( isset( $_GET['leave'] ) ) {
		cc_report_clear_cookie();
		wp_safe_redirect( cc_report_url(), 303 );
		exit;
	}

	$error = '';
	if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['cc_report_pw'] ) ) {
		$view = cc_report_try_password( (string) wp_unslash( $_POST['cc_report_pw'] ), $error );
		if ( $view ) {
			cc_report_set_cookie( $view );
			wp_safe_redirect( cc_report_url(), 303 );
			exit;
		}
	}

	$admin = current_user_can( 'manage_options' );
	$view  = cc_report_cookie_view();
	$ask   = sanitize_key( (string) ( $_GET['view'] ?? '' ) );
	if ( $admin && isset( cc_report_views()[ $ask ] ) ) {
		$view = $ask;
	} elseif ( $admin && '' === $view ) {
		$view = 'standert';
	}

	if ( '' === $view ) {
		cc_report_gate( $error );
		return;
	}
	cc_report_page( $view, $admin );
}

function cc_report_head( $title, $script = true ) {
	$icon  = get_site_icon_url( 32 );
	$share = get_theme_file_uri( 'assets/images/share-report.jpg' );
	echo "<!doctype html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n";
	echo "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n";
	echo "<meta name=\"robots\" content=\"noindex, nofollow, noarchive\">\n<meta name=\"referrer\" content=\"same-origin\">\n";
	echo '<title>' . esc_html( $title ) . "</title>\n";
	echo '<meta name="description" content="Community Connect × Standert. Private report, password needed.">' . "\n";
	echo '<meta property="og:site_name" content="Community Connect">' . "\n" . '<meta property="og:type" content="website">' . "\n";
	echo '<meta property="og:title" content="' . esc_attr( $title ) . '">' . "\n";
	echo '<meta property="og:description" content="Community Connect × Standert. Private report, password needed.">' . "\n";
	echo '<meta property="og:image" content="' . esc_url( $share ) . '">' . "\n" . '<meta property="og:image:width" content="1200">' . "\n" . '<meta property="og:image:height" content="630">' . "\n";
	echo '<meta name="twitter:card" content="summary_large_image">' . "\n" . '<meta name="twitter:image" content="' . esc_url( $share ) . '">' . "\n";
	echo '<link rel="apple-touch-icon" href="' . esc_url( add_query_arg( 'v', CC_ICON_VERSION, get_theme_file_uri( 'assets/images/cc-apple-touch-icon.png' ) ) ) . "\">\n";
	if ( $icon ) {
		echo '<link rel="icon" href="' . esc_url( $icon ) . "\">\n";
	}
	echo '<link rel="stylesheet" href="' . esc_url( add_query_arg( 'ver', CC_THEME_VERSION, get_theme_file_uri( 'assets/css/report.css' ) ) ) . "\">\n";
	if ( $script ) {
		echo '<script src="' . esc_url( add_query_arg( 'ver', CC_THEME_VERSION, get_theme_file_uri( 'assets/js/report.js' ) ) ) . "\" defer></script>\n";
	}
	echo "</head>\n";
}

/** The password page. */
function cc_report_gate( $error ) {
	cc_report_head( 'Community Connect · Report 2026', false );
	$logo = get_theme_file_uri( 'assets/images/cc-landing-logo.svg' );
	$std  = get_theme_file_uri( 'assets/images/partners/standert.svg' );
	?>
<body class="cc-report cc-report-gate">
<main class="cc-gate">
	<div class="cc-gate__logos"><img src="<?php echo esc_url( $logo ); ?>" alt="Community Connect" height="30"><span>×</span><img src="<?php echo esc_url( $std ); ?>" alt="Standert" height="18"></div>
	<p class="cc-gate__label">Private page</p>
	<h1>Report 2026 &amp; Outlook 2027<br><span>For Standert and friends of Community Connect.</span></h1>
	<form method="post" action="<?php echo esc_url( cc_report_url() ); ?>" class="cc-gate__form">
		<label for="cc-report-pw">Password</label>
		<div class="cc-gate__row">
			<input id="cc-report-pw" name="cc_report_pw" type="password" autocomplete="current-password" required autofocus<?php echo $error ? ' aria-invalid="true" aria-describedby="cc-report-err"' : ''; ?>>
			<button type="submit">Open the report</button>
		</div>
		<?php if ( $error ) : ?>
			<p class="cc-gate__error" id="cc-report-err" role="alert"><?php echo esc_html( $error ); ?></p>
		<?php endif; ?>
	</form>
	<p class="cc-gate__note">No password? Ask us at <a href="mailto:contact@community-connect.cc">contact@community-connect.cc</a>.</p>
</main>
</body>
</html>
	<?php
}

/** The report itself, for one view. */
function cc_report_page( $view, $admin ) {
	$store = cc_report_store();
	$html  = (string) ( $store[ $view ] ?? '' );
	cc_report_head( 'Community Connect · Report 2026 & Outlook 2027' );
	echo '<body class="cc-report cc-report--' . esc_attr( $view ) . "\">\n";
	if ( '' === $html ) {
		echo '<main class="cc-gate"><p class="cc-gate__label">' . esc_html( cc_report_views()[ $view ] ) . '</p><h1>Nothing here yet<br><span>The report for this view hasn’t been loaded.</span></h1></main>';
	} else {
		// Trusted HTML, saved by an administrator who may post unfiltered HTML (see cc_report_save_html()).
		echo str_replace( '%THEME%', esc_url( get_stylesheet_directory_uri() ), $html ); // phpcs:ignore WordPress.Security.EscapeOutput
	}
	if ( $admin ) {
		echo '<nav class="cc-report-admin" aria-label="Admin preview"><span>Admin preview</span>';
		foreach ( cc_report_views() as $k => $label ) {
			printf( '<a href="%s"%s>%s</a>', esc_url( cc_report_url( array( 'view' => $k ) ) ), $k === $view ? ' aria-current="page"' : '', esc_html( $label ) );
		}
		printf( '<a href="%s">Settings</a></nav>', esc_url( admin_url( 'options-general.php?page=cc-report-2026' ) ) );
	}
	echo "\n</body>\n</html>\n";
}

/* ---------- Saving the pages ---------- */

/**
 * Saves the HTML for one or both views. $data: array( 'standert' => html, 'partner' => html ); a missing view keeps what it had.
 * Guard: the partner view may not contain anything marked "Standert only".
 */
function cc_report_save_html( $data ) {
	if ( ! cc_report_can_edit() ) {
		return new WP_Error( 'cc_report_forbidden', 'Only administrators who may post unfiltered HTML can load the report.', array( 'status' => 403 ) );
	}
	if ( ! is_array( $data ) ) {
		return new WP_Error( 'cc_report_bad', 'Send an object with "standert" and/or "partner".', array( 'status' => 400 ) );
	}
	$store = cc_report_store();
	$done  = array();
	foreach ( cc_report_views() as $view => $label ) {
		if ( ! array_key_exists( $view, $data ) ) {
			continue;
		}
		$html = (string) $data[ $view ];
		if ( strlen( $html ) > 2 * MB_IN_BYTES ) {
			return new WP_Error( 'cc_report_big', $label . ' is larger than 2 MB.', array( 'status' => 400 ) );
		}
		if ( 'partner' === $view && false !== stripos( $html, 'Standert only' ) ) {
			return new WP_Error( 'cc_report_leak', 'The partner view contains a section marked "Standert only". Nothing was saved.', array( 'status' => 400 ) );
		}
		$store[ $view ]              = $html;
		$store['updated'][ $view ]   = time();
		$store['sha'][ $view ]       = hash( 'sha256', $html );
		$done[]                      = $view;
	}
	if ( ! $done ) {
		return new WP_Error( 'cc_report_empty', 'Nothing to save: send "standert" and/or "partner".', array( 'status' => 400 ) );
	}
	if ( false === get_option( CC_REPORT_OPT_HTML, false ) ) {
		add_option( CC_REPORT_OPT_HTML, $store, '', false );
	} else {
		update_option( CC_REPORT_OPT_HTML, $store, false );
	}
	return $done;
}

/** What is loaded, without the content. */
function cc_report_status() {
	$store  = cc_report_store();
	$hashes = cc_report_hashes();
	$out    = array( 'url' => cc_report_url() );
	foreach ( cc_report_views() as $view => $label ) {
		$out[ $view ] = array(
			'password' => ! empty( $hashes[ $view ] ),
			'bytes'    => strlen( (string) ( $store[ $view ] ?? '' ) ),
			'updated'  => isset( $store['updated'][ $view ] ) ? gmdate( 'c', (int) $store['updated'][ $view ] ) : null,
			'sha256'   => $store['sha'][ $view ] ?? null,
		);
	}
	return $out;
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'cc-report/v1', '/content', array(
		array(
			'methods'             => 'GET',
			'permission_callback' => 'cc_report_can_edit',
			'callback'            => function () {
				return rest_ensure_response( cc_report_status() );
			},
		),
		array(
			'methods'             => 'POST',
			'permission_callback' => 'cc_report_can_edit',
			'callback'            => function ( WP_REST_Request $request ) {
				$done = cc_report_save_html( $request->get_json_params() );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				return rest_ensure_response( array( 'saved' => $done ) + cc_report_status() );
			},
		),
	) );
} );

/* ---------- Settings → Report 2026 ---------- */

add_action( 'admin_menu', function () {
	add_options_page( 'Report 2026', 'Report 2026', 'manage_options', 'cc-report-2026', 'cc_report_settings_page' );
} );

function cc_report_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$status = cc_report_status();
	$notes  = array(
		'saved'   => array( 'success', 'Saved.' ),
		'short'   => array( 'error', 'Passwords need at least ' . CC_REPORT_MIN_PW . ' characters. Nothing was changed.' ),
		'same'    => array( 'error', 'The two views need different passwords. Nothing was changed.' ),
		'file'    => array( 'error', 'That file isn’t a report file (a .json with "standert" and/or "partner"). Nothing was changed.' ),
		'leak'    => array( 'error', 'The partner view in that file contains a section marked "Standert only". Nothing was changed.' ),
		'nohtml'  => array( 'error', 'Your account can’t load report files (it needs the unfiltered HTML permission).' ),
	);
	$msg = sanitize_key( (string) ( $_GET['cc_msg'] ?? '' ) );
	?>
	<div class="wrap">
		<h1>Report 2026</h1>
		<?php if ( isset( $notes[ $msg ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notes[ $msg ][0] ); ?> is-dismissible"><p><?php echo esc_html( $notes[ $msg ][1] ); ?></p></div>
		<?php endif; ?>
		<p>The private report lives at <a href="<?php echo esc_url( $status['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $status['url'] ); ?></a>. Each password opens one view. The partner view is a separate page: it never receives the money section or the proposal.</p>
		<p>As an administrator you can open both views without a password. Search engines never see the page, and it is never cached.</p>
		<table class="widefat striped" style="max-width: 760px">
			<thead><tr><th>View</th><th>Password</th><th>Content</th><th></th></tr></thead>
			<tbody>
			<?php foreach ( cc_report_views() as $view => $label ) : $s = $status[ $view ]; ?>
				<tr>
					<td><strong><?php echo esc_html( $label ); ?></strong></td>
					<td><?php echo $s['password'] ? 'Set' : '<em>Not set: nobody can open it</em>'; // phpcs:ignore ?></td>
					<td><?php echo $s['bytes'] ? esc_html( size_format( $s['bytes'] ) . ', loaded ' . wp_date( 'j M Y, H:i', strtotime( $s['updated'] ) ) ) : '<em>Not loaded</em>'; // phpcs:ignore ?></td>
					<td><a href="<?php echo esc_url( cc_report_url( array( 'view' => $view ) ) ); ?>" target="_blank" rel="noopener">Preview</a></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" style="max-width: 760px">
			<input type="hidden" name="action" value="cc_report_save">
			<?php wp_nonce_field( 'cc_report_save' ); ?>
			<h2>Passwords</h2>
			<p>Give the Standert password only to Standert. Changing a password signs out everyone who used the old one. Use at least <?php echo (int) CC_REPORT_MIN_PW; ?> characters; a few words that belong together work well.</p>
			<table class="form-table" role="presentation">
			<?php foreach ( cc_report_views() as $view => $label ) : ?>
				<tr>
					<th scope="row"><label for="cc-pw-<?php echo esc_attr( $view ); ?>"><?php echo esc_html( $label ); ?></label></th>
					<td>
						<input id="cc-pw-<?php echo esc_attr( $view ); ?>" name="pw[<?php echo esc_attr( $view ); ?>]" type="password" class="regular-text" autocomplete="new-password" minlength="<?php echo (int) CC_REPORT_MIN_PW; ?>" placeholder="<?php echo $status[ $view ]['password'] ? 'Leave empty to keep the saved one' : 'New password'; ?>">
						<?php if ( $status[ $view ]['password'] ) : ?>
							<label style="margin-left: 8px"><input type="checkbox" name="clear[<?php echo esc_attr( $view ); ?>]" value="1"> Remove (closes this view)</label>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</table>
			<h2>Content</h2>
			<p>Claude loads the report for you. If you were sent a report file instead, upload it here. It replaces the views it contains.</p>
			<p><input type="file" name="report_file" accept=".json,application/json"></p>
			<?php submit_button( 'Save' ); ?>
		</form>
	</div>
	<?php
}

add_action( 'admin_post_cc_report_save', function () {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Not allowed.', 403 );
	}
	check_admin_referer( 'cc_report_save' );
	$back = admin_url( 'options-general.php?page=cc-report-2026' );
	$go   = function ( $msg ) use ( $back ) {
		wp_safe_redirect( add_query_arg( 'cc_msg', $msg, $back ) );
		exit;
	};

	// Passwords.
	$new    = array();
	$posted = (array) wp_unslash( $_POST['pw'] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- passwords are hashed, not stored.
	foreach ( cc_report_views() as $view => $label ) {
		$pw = trim( (string) ( $posted[ $view ] ?? '' ) );
		if ( '' === $pw ) {
			continue;
		}
		if ( strlen( $pw ) < CC_REPORT_MIN_PW ) {
			$go( 'short' );
		}
		$new[ $view ] = $pw;
	}
	$hashes = cc_report_hashes();
	if ( count( $new ) === 2 && $new['standert'] === $new['partner'] ) {
		$go( 'same' );
	}
	foreach ( $new as $view => $pw ) {
		foreach ( $hashes as $other => $hash ) {
			if ( $other !== $view && ! isset( $new[ $other ] ) && $hash && wp_check_password( $pw, $hash ) ) {
				$go( 'same' );
			}
		}
	}

	// Content file.
	$file = $_FILES['report_file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	if ( $file && UPLOAD_ERR_OK === (int) $file['error'] && is_uploaded_file( $file['tmp_name'] ) ) {
		if ( ! cc_report_can_edit() ) {
			$go( 'nohtml' );
		}
		$data = json_decode( (string) file_get_contents( $file['tmp_name'], false, null, 0, 4 * MB_IN_BYTES ), true );
		$done = is_array( $data ) ? cc_report_save_html( array_intersect_key( $data, cc_report_views() ) ) : new WP_Error( 'cc_report_bad', '' );
		if ( is_wp_error( $done ) ) {
			$go( 'cc_report_leak' === $done->get_error_code() ? 'leak' : 'file' );
		}
	}

	foreach ( $new as $view => $pw ) {
		$hashes[ $view ] = wp_hash_password( $pw );
	}
	foreach ( (array) ( $_POST['clear'] ?? array() ) as $view => $on ) {
		if ( isset( cc_report_views()[ $view ] ) && ! isset( $new[ $view ] ) ) {
			unset( $hashes[ $view ] );
		}
	}
	if ( false === get_option( CC_REPORT_OPT_PW, false ) ) {
		add_option( CC_REPORT_OPT_PW, $hashes, '', false );
	} else {
		update_option( CC_REPORT_OPT_PW, $hashes, false );
	}
	$go( 'saved' );
} );
