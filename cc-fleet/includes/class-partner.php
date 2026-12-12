<?php
defined( 'ABSPATH' ) || exit;

/**
 * Read-only access to the Fleet Manager for people at Standert: the "Fleet viewer" role.
 *
 * The role carries `read` and `view_cc_fleet` and nothing else, so every edit screen, every save action
 * (they all demand manage_cc_fleet) and the crew app stay closed to it. It gets one page, Fleet → view:
 * calendar, bikes with their specs, events, riders and stock. Riders are shown without contact details
 * (no email, phone, WhatsApp, height, weight or notes), and bikes without the internal notes.
 */
class CC_Fleet_Partner {

	const ROLE = 'cc_fleet_viewer';
	const CAP  = 'view_cc_fleet';
	const PAGE = 'cc-fleet-view';

	public static function add_role() {
		if ( ! get_role( self::ROLE ) ) {
			add_role( self::ROLE, 'Fleet viewer', array( 'read' => true, self::CAP => true ) );
		}
		foreach ( array( 'administrator', 'cc_fleet_manager' ) as $name ) { // So the crew can look at the same page.
			$role = get_role( $name );
			if ( $role && ! $role->has_cap( self::CAP ) ) {
				$role->add_cap( self::CAP );
			}
		}
	}

	public static function is_viewer( $user ) {
		return $user instanceof WP_User && in_array( self::ROLE, (array) $user->roles, true ) && ! user_can( $user, 'manage_cc_fleet' );
	}

	public static function init() {
		if ( ! is_admin() && ! wp_doing_ajax() ) {
			add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 20, 3 );
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_menu', array( __CLASS__, 'trim_menu' ), 999 );
		add_action( 'admin_init', array( __CLASS__, 'dashboard_redirect' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'login_redirect' ), 20, 3 );
		add_filter( 'user_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
		add_action( 'admin_post_cc_fleet_viewer_invite', array( __CLASS__, 'handle_invite' ) );
	}

	private static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	public static function login_redirect( $to, $requested, $user ) {
		return $user instanceof WP_User && self::is_viewer( $user ) ? self::page_url() : $to;
	}

	public static function menu() {
		if ( current_user_can( 'manage_cc_fleet' ) ) {
			add_submenu_page( 'cc-fleet', 'Partner view', 'Partner view', self::CAP, self::PAGE, array( __CLASS__, 'page' ) );
		} else {
			add_menu_page( 'Fleet', 'Fleet (view only)', self::CAP, self::PAGE, array( __CLASS__, 'page' ), 'dashicons-visibility', 3 );
		}
	}

	/** A viewer sees the fleet page and their profile, nothing else. */
	public static function trim_menu() {
		if ( self::is_viewer( wp_get_current_user() ) ) {
			remove_menu_page( 'index.php' );
		}
	}

	public static function dashboard_redirect() {
		global $pagenow;
		if ( 'index.php' === $pagenow && ! wp_doing_ajax() && self::is_viewer( wp_get_current_user() ) ) {
			wp_safe_redirect( self::page_url() );
			exit;
		}
	}

	/* =========================================================
	 * Pages
	 * ========================================================= */

	public static function head( $tab ) {
		$tabs = array( 'calendar' => 'Calendar', 'bikes' => 'Bikes', 'events' => 'Events', 'riders' => 'Riders', 'stock' => 'Stock' );
		$h    = '<h1 class="wp-heading-inline">Community Connect fleet</h1> <span class="cc-muted">view only: you can look, nothing here can be changed</span><hr class="wp-header-end">';
		$h   .= '<h2 class="nav-tab-wrapper" style="margin:12px 0">';
		foreach ( $tabs as $k => $l ) {
			$h .= '<a class="nav-tab' . ( $k === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::page_url( array( 'tab' => $k ) ) ) . '">' . esc_html( $l ) . '</a>';
		}
		return $h . '</h2>';
	}

	public static function page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		$tab = sanitize_key( $_GET['tab'] ?? 'calendar' ); // phpcs:ignore
		if ( 'calendar' === $tab || ! in_array( $tab, array( 'bikes', 'events', 'riders', 'stock' ), true ) ) {
			CC_Fleet_Admin::page_calendar( true );
			return;
		}
		echo '<div class="wrap cc-wrap">' . self::head( $tab ); // phpcs:ignore -- escaped inside.
		call_user_func( array( __CLASS__, 'tab_' . $tab ) );
		echo '</div>';
	}

	private static function nice( $d ) {
		return $d ? wp_date( 'D j M Y', strtotime( $d . ' 12:00' ) ) : '';
	}

	/* ---------------- Bikes ---------------- */

	private static function tab_bikes() {
		$id = absint( $_GET['bike'] ?? 0 ); // phpcs:ignore
		if ( $id && CC_Fleet_Bikes::CPT === get_post_type( $id ) ) {
			self::bike_detail( $id );
			return;
		}
		$states = array( 'active' => 'In the fleet', 'workshop' => 'At the workshop', 'soon' => 'Coming soon', 'retired' => 'Retired' );
		echo '<table class="widefat striped cc-table"><thead><tr><th>Bike</th><th>Model</th><th>Size</th><th>Colourway</th><th>Groupset</th><th>Wheelset</th><th>Status</th></tr></thead><tbody>';
		foreach ( CC_Fleet_Bikes::all_ids() as $bid ) {
			$g = function ( $k ) use ( $bid ) {
				return esc_html( (string) CC_Fleet_Bikes::get( $bid, $k ) );
			};
			printf( '<tr><td><a href="%s"><strong>%s</strong></a></td><td>%s %s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_url( self::page_url( array( 'tab' => 'bikes', 'bike' => $bid ) ) ), $g( 'cc_id' ), $g( 'model' ), $g( 'model_year' ), $g( 'size' ), $g( 'colourway' ), $g( 'groupset' ), $g( 'wheelset' ),
				esc_html( $states[ CC_Fleet_Bikes::get( $bid, 'state' ) ] ?? '' ) ); // phpcs:ignore -- escaped above.
		}
		echo '</tbody></table><p class="cc-muted">Click a bike for the full spec.</p>';
	}

	private static function bike_detail( $id ) {
		$groups = array( 'frame' => 'Frame', 'wheels' => 'Wheels and tyres', 'drivetrain' => 'Drivetrain and brakes', 'cockpit' => 'Cockpit' );
		$extra  = array( 'owner', 'frame_condition', 'frame_notes' ); // Standert's own frames: who owns it and how it looks.
		$fields = CC_Fleet_Bikes::fields();
		printf( '<p><a href="%s">‹ All bikes</a></p><h2>%s</h2>', esc_url( self::page_url( array( 'tab' => 'bikes' ) ) ), esc_html( CC_Fleet_Bikes::label( $id ) ) );
		foreach ( $groups as $g => $title ) {
			$rows = '';
			foreach ( $fields as $k => $f ) {
				$v = (string) CC_Fleet_Bikes::get( $id, $k );
				if ( $f[1] === $g && '' !== $v ) {
					$rows .= '<tr><th style="width:220px">' . esc_html( $f[0] ) . '</th><td>' . esc_html( $v ) . '</td></tr>';
				}
			}
			if ( 'frame' === $g ) {
				foreach ( $extra as $k ) {
					$v = (string) CC_Fleet_Bikes::get( $id, $k );
					if ( '' !== $v ) {
						$rows .= '<tr><th>' . esc_html( $fields[ $k ][0] ) . '</th><td>' . nl2br( esc_html( $v ) ) . '</td></tr>';
					}
				}
			}
			if ( $rows ) {
				echo '<h3>' . esc_html( $title ) . '</h3><table class="widefat striped" style="max-width:720px"><tbody>' . $rows . '</tbody></table>'; // phpcs:ignore -- escaped above.
			}
		}
	}

	/* ---------------- Events ---------------- */

	private static function tab_events() {
		$show = sanitize_key( $_GET['show'] ?? 'upcoming' ); // phpcs:ignore
		$shows = array( 'upcoming' => 'Upcoming and on now', 'done' => 'Done', 'all' => 'All' );
		echo '<ul class="subsubsub">';
		$links = array();
		foreach ( $shows as $k => $l ) {
			$links[] = sprintf( '<li><a href="%s"%s>%s</a></li>', esc_url( self::page_url( array( 'tab' => 'events', 'show' => $k ) ) ), $k === $show ? ' class="current"' : '', esc_html( $l ) );
		}
		echo implode( ' | ', $links ) . '</ul><br class="clear">'; // phpcs:ignore -- escaped above.
		$rows = CC_Fleet_Records::query( 'events', array( 'order' => 'upcoming' === $show ? 'ASC' : 'DESC', 'limit' => 500 ) );
		$rows = array_values( array_filter( $rows, function ( $e ) use ( $show ) {
			$st = CC_Fleet_Records::event_status( $e );
			return 'all' === $show || ( 'upcoming' === $show ? in_array( $st, array( 'upcoming', 'ongoing' ), true ) : 'completed' === $st );
		} ) );
		if ( ! $rows ) {
			echo '<p class="cc-empty">Nothing here.</p>';
			return;
		}
		$labels = array( 'upcoming' => 'Upcoming', 'ongoing' => 'On now', 'completed' => 'Done', 'cancelled' => 'Cancelled' );
		echo '<table class="widefat striped cc-table"><thead><tr><th>Date</th><th>Event</th><th>Location</th><th>Bikes</th><th>Status</th></tr></thead><tbody>';
		foreach ( $rows as $e ) {
			$st = CC_Fleet_Records::event_status( $e );
			printf( '<tr><td>%s%s</td><td><strong>%s</strong>%s</td><td>%s</td><td>%d</td><td><span class="cc-badge cc-badge--ev-%s">%s</span></td></tr>',
				esc_html( self::nice( $e->start_date ) ), $e->end_date ? ' → ' . esc_html( self::nice( $e->end_date ) ) : '',
				esc_html( $e->name ), $e->description ? '<br><small class="cc-muted">' . esc_html( wp_trim_words( (string) $e->description, 24 ) ) . '</small>' : '',
				esc_html( $e->location ), CC_Fleet_Records::bikes_at( $e ), esc_attr( $st ), esc_html( $labels[ $st ] ) ); // phpcs:ignore -- escaped above.
		}
		echo '</tbody></table>';
	}

	/* ---------------- Riders (no contact details) ---------------- */

	private static function tab_riders() {
		$rid = absint( $_GET['rider'] ?? 0 ); // phpcs:ignore
		if ( $rid && CC_Fleet_Riders::get( $rid ) ) {
			self::rider_detail( CC_Fleet_Riders::get( $rid ) );
			return;
		}
		$s = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ); // phpcs:ignore
		printf( '<form class="cc-search" method="get"><input type="hidden" name="page" value="%s"><input type="hidden" name="tab" value="riders"><input type="search" name="s" value="%s" placeholder="Name or Instagram"> <button class="button">Search</button></form>', esc_attr( self::PAGE ), esc_attr( $s ) );
		// The search also looks at email and phone; only name and Instagram count here, so the hidden details can't be guessed at.
		$rows = array_filter( CC_Fleet_Riders::search( $s, 500 ), function ( $r ) use ( $s ) {
			return '' === $s || false !== stripos( $r->name . ' ' . $r->instagram, $s );
		} );
		echo '<table class="widefat striped cc-table"><thead><tr><th>Name</th><th>Instagram</th><th>Loans</th><th>Rating</th></tr></thead><tbody>';
		foreach ( $rows as $r ) {
			printf( '<tr><td><a href="%s"><strong>%s</strong></a></td><td>%s</td><td>%d</td><td>%s</td></tr>',
				esc_url( self::page_url( array( 'tab' => 'riders', 'rider' => $r->id ) ) ), esc_html( $r->name ), $r->instagram ? '@' . esc_html( $r->instagram ) : '', (int) $r->loans, $r->rating ? esc_html( (string) $r->rating ) . ' / 5' : '' ); // phpcs:ignore -- escaped above.
		}
		echo '</tbody></table><p class="cc-muted">Contact details are not shown here.</p>';
	}

	private static function rider_detail( $r ) {
		printf( '<p><a href="%s">‹ All riders</a></p><h2>%s</h2><p>%s%s</p>', esc_url( self::page_url( array( 'tab' => 'riders' ) ) ), esc_html( $r->name ),
			$r->instagram ? '@' . esc_html( $r->instagram ) . ' · ' : '', $r->rating ? 'Rating ' . esc_html( (string) $r->rating ) . ' / 5 (from the return check-ins)' : 'No rating yet' ); // phpcs:ignore -- escaped above.
		$loans = CC_Fleet_Loans::query( array( 'rider_id' => (int) $r->id, 'limit' => 100 ) );
		if ( ! $loans ) {
			echo '<p class="cc-empty">No loans yet.</p>';
			return;
		}
		echo '<h3>Loans</h3><table class="widefat striped cc-table" style="max-width:820px"><thead><tr><th>Bike</th><th>From</th><th>To</th><th>Status</th></tr></thead><tbody>';
		foreach ( $loans as $l ) {
			printf( '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>', esc_html( CC_Fleet_Bikes::label( (int) $l->bike_id ) ), esc_html( self::nice( $l->start_date ) ), esc_html( self::nice( $l->end_date ) ), esc_html( ucfirst( $l->status ) ) );
		}
		echo '</tbody></table>';
	}

	/* ---------------- Stock ---------------- */

	private static function tab_stock() {
		$rows = CC_Fleet_Records::query( 'stock', array( 'orderby' => 'name', 'order' => 'ASC', 'limit' => 1000 ) );
		if ( ! $rows ) {
			echo '<p class="cc-empty">Nothing here.</p>';
			return;
		}
		echo '<table class="widefat striped cc-table"><thead><tr><th style="width:24px"></th><th>Item</th><th>Category</th><th>At our base</th><th>At the bike shop</th><th>Minimum</th><th>Level</th></tr></thead><tbody>';
		foreach ( $rows as $s ) {
			$lvl = CC_Fleet_Records::stock_level( $s );
			printf( '<tr><td><span class="cc-dot" style="background:%s"></span></td><td><strong>%s</strong>%s%s</td><td>%s</td><td><strong>%d</strong></td><td><strong>%d</strong></td><td>%d</td><td><span class="cc-badge cc-badge--stock-%s">%s</span></td></tr>',
				esc_attr( $s->color ?: '#D3C8B4' ), esc_html( $s->name ), $s->art_no ? ' <small class="cc-muted">' . esc_html( $s->art_no ) . '</small>' : '', $s->notes ? '<br><small class="cc-muted">' . esc_html( wp_trim_words( (string) $s->notes, 14 ) ) . '</small>' : '', esc_html( $s->category ),
				CC_Fleet_Records::at_base( $s ), CC_Fleet_Records::at_shop( $s ), (int) $s->min_qty, esc_attr( $lvl ), esc_html( array( 'ok' => 'Good', 'low' => 'Low', 'out' => 'Out' )[ $lvl ] ) ); // phpcs:ignore -- escaped above.
		}
		echo '</tbody></table>';
	}

	/* =========================================================
	 * Welcome email (Users list → "Send welcome email")
	 * ========================================================= */

	public static function row_action( $actions, $user ) {
		if ( current_user_can( 'create_users' ) && self::is_viewer( $user ) ) {
			$sent = get_user_meta( $user->ID, 'cc_crew_invited', true );
			$actions['cc_viewer_invite'] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cc_fleet_viewer_invite&user=' . $user->ID ), 'cc_fleet_viewer_invite_' . $user->ID ) ) . '">' . esc_html( $sent ? 'Send welcome email again (last ' . mysql2date( 'j M', $sent ) . ')' : 'Send welcome email' ) . '</a>';
		}
		return $actions;
	}

	public static function welcome_email( WP_User $user ) {
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			return false;
		}
		$set  = network_site_url( 'wp-login.php?action=rp&key=' . $key . '&login=' . rawurlencode( $user->user_login ), 'login' );
		$sent = CC_Fleet_Emails::send_now( $user->user_email, 'Your view of the Community Connect fleet', array(
			'kicker' => 'Fleet · view access', 'headline' => 'Hi ' . strtok( $user->display_name, ' ' ) . '.', 'subline' => 'You can now look at the Community Connect fleet.',
			'preheader' => 'Calendar, bikes, events, riders and stock: view only',
			'blocks' => array(
				array( 'p', 'Julian has given you view access to the Community Connect fleet manager: the calendar, the bikes with their specs, events, riders and stock. You can look around, but nothing can be changed from your login. Riders are listed without their contact details.' ),
				array( 'details', 'Your login', array( array( 'Username', $user->user_login ), array( 'Address', preg_replace( '#^https?://#', '', admin_url() ) ) ) ),
				array( 'steps', 'Getting started', array( 'Tap “Set my password” and choose a strong password.', 'Log in: you land on the fleet page. Use the tabs for Calendar, Bikes, Events, Riders and Stock.' ) ),
				array( 'buttons', array( array( 'Set my password', $set, true ), array( 'Open the fleet view', self::page_url(), false ) ) ),
				array( 'small', 'The set-password link works for 24 hours. After that, use “Lost your password?” on the login page.' ),
			),
			'footer' => 'crew',
		), array( 'type' => 'viewer_welcome' ) );
		if ( $sent ) {
			update_user_meta( $user->ID, 'cc_crew_invited', current_time( 'mysql' ) );
		}
		return (bool) $sent;
	}

	public static function handle_invite() {
		$id = (int) ( $_GET['user'] ?? 0 ); // phpcs:ignore
		if ( ! current_user_can( 'create_users' ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		check_admin_referer( 'cc_fleet_viewer_invite_' . $id );
		$user = get_userdata( $id );
		$ok   = $user && self::is_viewer( $user ) ? self::welcome_email( $user ) : new WP_Error( 'cc', 'Not a fleet viewer account.' );
		if ( false === $ok ) {
			$ok = new WP_Error( 'cc_mail', 'The email didn’t go out. Check WP Mail SMTP.' );
		}
		set_transient( 'cc_fleet_crew_notice_' . get_current_user_id(), is_wp_error( $ok ) ? array( 'error', $ok->get_error_message() ) : array( 'success', 'Welcome email sent to ' . $user->user_email . '.' ), 60 );
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'users.php' ) );
		exit;
	}
}
