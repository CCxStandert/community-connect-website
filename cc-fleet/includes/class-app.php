<?php
defined( 'ABSPATH' ) || exit;

/**
 * The crew app at /crew/: a phone-friendly page for the day-to-day (Today, Calendar, Bikes,
 * Requests, Handoffs, Return check). Stage 1: switched on per user (Fleet Manager → "Crew app").
 *
 * Every action goes through the same functions as wp-admin, so emails, logs, conflict checks
 * and held emails (review before sending) work exactly the same.
 */
class CC_Fleet_App {

	const NS     = 'cc-fleet/v1';
	const OPTION = 'cc_fleet_app_users';
	const SLUG   = 'crew';
	const CHECKS = array(
		'clean'    => 'Clean?',
		'chain'    => 'Chain waxed?',
		'brakes'   => 'Brakes ok?',
		'headset'  => 'Headset ok?',
		'bearings' => 'Bearings ok?',
	);
	const MECHANICAL = array( 'brakes', 'headset', 'bearings' );

	public static function init() {
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', function ( $v ) {
			$v[] = 'cc_fleet_app';
			return $v;
		} );
		add_action( 'template_redirect', array( __CLASS__, 'page' ), 0 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_cc_fleet_app_toggle', array( __CLASS__, 'toggle' ) );
	}

	/* ---------------- Who may use it ---------------- */

	public static function users() {
		return array_map( 'intval', (array) get_option( self::OPTION, array() ) );
	}

	public static function allowed( $user_id = 0 ) {
		$user_id = $user_id ?: get_current_user_id();
		return $user_id && user_can( $user_id, 'manage_cc_fleet' ) && in_array( (int) $user_id, self::users(), true )
			&& ! CC_Fleet_Workshop::two_step_missing( get_userdata( $user_id ) );
	}

	public static function url() {
		return home_url( '/' . self::SLUG . '/' );
	}

	/** Fleet Manager dashboard: switch the app on or off for yourself. */
	public static function toggle() {
		if ( ! current_user_can( 'manage_cc_fleet' ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		check_admin_referer( 'cc_fleet_app_toggle' );
		// Admins can switch it for someone else on the crew (?user=ID); everyone else only for themselves.
		$other = absint( $_GET['user'] ?? 0 );
		if ( $other && $other !== get_current_user_id() ) {
			if ( ! current_user_can( 'manage_options' ) || ! user_can( $other, 'manage_cc_fleet' ) ) {
				wp_die( 'Not allowed.', 403 );
			}
			$users = self::users();
			$users = in_array( $other, $users, true ) ? array_values( array_diff( $users, array( $other ) ) ) : array_merge( $users, array( $other ) );
			update_option( self::OPTION, array_values( array_unique( $users ) ), false );
			wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=cc-fleet' ) );
			exit;
		}
		$me    = get_current_user_id();
		$users = self::users();
		$on    = in_array( $me, $users, true );
		$users = $on ? array_values( array_diff( $users, array( $me ) ) ) : array_merge( $users, array( $me ) );
		update_option( self::OPTION, array_values( array_unique( $users ) ), false );
		wp_safe_redirect( $on ? ( wp_get_referer() ?: admin_url( 'admin.php?page=cc-fleet' ) ) : self::url() );
		exit;
	}

	public static function dashboard_card() {
		if ( ! current_user_can( 'manage_cc_fleet' ) ) {
			return;
		}
		$on = self::allowed();
		echo '<div class="cc-card"><h2>Crew app <span class="cc-muted">(beta)</span></h2>';
		echo '<p class="cc-muted">Today, calendar, handoffs and the return check on your phone. Add it to your home screen.</p><p>';
		if ( $on ) {
			printf( '<a class="button button-primary" href="%s">Open the crew app</a> ', esc_url( self::url() ) );
		}
		printf(
			'<a class="button" href="%s">%s</a></p></div>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cc_fleet_app_toggle' ), 'cc_fleet_app_toggle' ) ),
			$on ? 'Switch off for me' : 'Switch on for me'
		);
		if ( current_user_can( 'manage_options' ) ) {
			// The rest of the crew: who has the app, and a switch for each.
			$crew = get_users( array( 'capability' => 'manage_cc_fleet', 'exclude' => array( get_current_user_id() ), 'orderby' => 'display_name' ) );
			if ( $crew ) {
				echo '<div class="cc-card" style="margin-top:-8px"><h2 style="font-size:14px">Crew app for the others</h2><table class="widefat striped" style="max-width:520px"><tbody>';
				foreach ( $crew as $u ) {
					$has = in_array( (int) $u->ID, self::users(), true );
					printf(
						'<tr><td>%s</td><td>%s</td><td style="text-align:right"><a class="button button-small" href="%s">%s</a></td></tr>',
						esc_html( $u->display_name ),
						$has ? ( self::allowed( $u->ID ) ? 'On' : 'On, but needs the two-step login first' ) : '<span class="cc-muted">Off</span>',
						esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cc_fleet_app_toggle&user=' . (int) $u->ID ), 'cc_fleet_app_toggle' ) ),
						$has ? 'Switch off' : 'Switch on'
					);
				}
				echo '</tbody></table><p class="cc-muted">They open it at <code>' . esc_html( self::url() ) . '</code> on their phone and add it to the home screen.</p></div>';
			}
		}
	}

	/* ---------------- The page ---------------- */

	public static function rewrite() {
		add_rewrite_rule( '^' . self::SLUG . '/?$', 'index.php?cc_fleet_app=1', 'top' );
		add_rewrite_rule( '^' . self::SLUG . '/manifest\.json$', 'index.php?cc_fleet_app=manifest', 'top' );
		if ( get_option( 'cc_fleet_app_rules' ) !== CC_FLEET_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'cc_fleet_app_rules', CC_FLEET_VERSION, false );
		}
	}

	public static function page() {
		$q = get_query_var( 'cc_fleet_app' ) ?: ( isset( $_GET['cc_fleet_app'] ) ? sanitize_key( $_GET['cc_fleet_app'] ) : '' ); // phpcs:ignore
		if ( ! $q ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( 'manifest' === $q ) {
			wp_send_json( array(
				'name'             => 'CC Crew',
				'short_name'       => 'CC Crew',
				'start_url'        => self::url(),
				'scope'            => self::url(),
				'display'          => 'standalone',
				'background_color' => '#F4EEE4',
				'theme_color'      => '#141217',
				'icons'            => array( array( 'src' => CC_FLEET_URL . 'assets/app/icon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml' ) ),
			) );
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::url() ) );
			exit;
		}
		if ( ! self::allowed() ) {
			status_header( 403 );
			$msg = current_user_can( 'manage_cc_fleet' )
				? 'The crew app is not switched on for you yet. Switch it on from the Fleet Manager dashboard.'
				: 'This page is for the Community Connect crew.';
			self::shell( '<div class="cx-blank"><h1>Crew app</h1><p>' . esc_html( $msg ) . '</p><p><a href="' . esc_url( admin_url( 'admin.php?page=cc-fleet' ) ) . '">Fleet Manager</a></p></div>', false );
			exit;
		}
		$gate = CC_Fleet_Workshop::two_step_gate();
		if ( $gate ) {
			self::shell( $gate, false );
			exit;
		}
		self::shell( '<div id="cx-app"><p class="cx-loading">Loading…</p></div>', true );
		exit;
	}

	private static function shell( $body, $app ) {
		$u = wp_get_current_user();
		self::shell_public( $body, $app ? 'app.js' : '', $app ? array(
			'rest'     => esc_url_raw( rest_url( self::NS . '/app/' ) ),
			'shopRest' => esc_url_raw( rest_url( CC_Fleet_REST::NS . '/shop/' ) ),
			'shopUrl'  => CC_Fleet_Workshop::url(),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'admin'    => esc_url_raw( admin_url() ),
			'me'       => $u->display_name,
			'logout'   => wp_logout_url( self::url() ),
			'checks'   => self::CHECKS,
			'logo'     => CC_FLEET_URL . 'assets/app/logo.svg?v=' . CC_FLEET_VERSION,
		) : array() );
	}

	/** The bare page both apps (crew, workshop) are drawn in. */
	public static function shell_public( $body, $script, array $cfg, $title = 'CC Crew' ) {
		$v = CC_FLEET_VERSION;
		?><!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#141217">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="<?php echo esc_attr( $title ); ?>">
<title><?php echo esc_html( $title ); ?></title>
<?php if ( 'CC Crew' === $title ) : ?><link rel="manifest" href="<?php echo esc_url( home_url( '/' . self::SLUG . '/manifest.json' ) ); ?>"><?php endif; ?>
<link rel="icon" href="<?php echo esc_url( CC_FLEET_URL . 'assets/app/icon.svg' ); ?>">
<link rel="apple-touch-icon" href="<?php echo esc_url( CC_FLEET_URL . 'assets/app/icon.png' ); ?>">
<link rel="stylesheet" href="<?php echo esc_url( CC_FLEET_URL . 'assets/app/app.css?v=' . $v ); ?>">
</head><body>
<?php echo $body; // phpcs:ignore ?>
<?php if ( $script ) : ?>
<script>window.CCX=<?php echo wp_json_encode( $cfg ); ?>;</script>
<script src="<?php echo esc_url( CC_FLEET_URL . 'assets/app/' . $script . '?v=' . $v ); ?>"></script>
<?php endif; ?>
</body></html>
		<?php
	}

	/* ---------------- REST ---------------- */

	public static function routes() {
		$perm = function () {
			return self::allowed();
		};
		register_rest_route( self::NS, '/app/state', array(
			'methods' => 'GET', 'permission_callback' => $perm, 'callback' => array( __CLASS__, 'state' ),
		) );
		register_rest_route( self::NS, '/app/action', array(
			'methods' => 'POST', 'permission_callback' => $perm, 'callback' => array( __CLASS__, 'action' ),
		) );
	}

	private static function first( $name ) {
		$name = trim( (string) $name );
		return $name ? strtok( $name, ' ' ) : 'Rider';
	}

	private static function rider( $id ) {
		static $cache = array();
		if ( ! $id ) {
			return null;
		}
		if ( ! array_key_exists( $id, $cache ) ) {
			$cache[ $id ] = CC_Fleet_Riders::get( $id );
		}
		return $cache[ $id ];
	}

	private static function part_label( $p ) {
		return $p ? trim( $p->name . ( $p->size ? ' ' . $p->size : '' ) ) : '';
	}

	private static function bike_row( $id ) {
		$ws     = class_exists( 'CC_Fleet_Parts' ) ? CC_Fleet_Parts::on_bike( $id, 'wheelset' ) : null;
		$ty     = $ws ? CC_Fleet_Parts::tyres_on( $ws->id ) : null;
		$ty     = $ty ?: ( class_exists( 'CC_Fleet_Parts' ) ? CC_Fleet_Parts::on_bike( $id, 'tyres' ) : null );
		$photos = CC_Fleet_Bikes::photo_ids( $id );
		$assign = CC_Fleet_Bikes::assignment( $id );
		$r      = $assign ? self::rider( $assign['rider_id'] ) : null;
		return array(
			'id'       => $id,
			'cc'       => (string) CC_Fleet_Bikes::get( $id, 'cc_id' ),
			'model'    => (string) CC_Fleet_Bikes::get( $id, 'model' ),
			'size'     => (string) CC_Fleet_Bikes::get( $id, 'size' ),
			'name'     => (string) ( CC_Fleet_Bikes::get( $id, 'public_name' ) ?: CC_Fleet_Bikes::get( $id, 'colourway' ) ),
			'state'    => (string) CC_Fleet_Bikes::state_now( $id ),
			'img'      => $photos ? (string) wp_get_attachment_image_url( $photos[0], 'medium' ) : '',
			'wheels'   => self::part_label( $ws ),
			'wheelsDamaged' => $ws ? (bool) $ws->damaged : false,
			'tyres'    => self::part_label( $ty ),
			'cleaned'  => (string) CC_Fleet_Bikes::get( $id, 'dt_cleaned' ),
			'waxed'    => (string) CC_Fleet_Bikes::get( $id, 'dt_lubed' ),
			'checked'  => (string) CC_Fleet_Bikes::get( $id, 'dt_checked' ),
			'wear'     => (string) CC_Fleet_Bikes::get( $id, 'dt_wear' ),
			'due'      => class_exists( 'CC_Fleet_Care' ) ? CC_Fleet_Care::due( $id ) : array(),
			'next'     => CC_Fleet_Workshop::needed_for( $id ),
			'back'     => CC_Fleet_Bikes::back_date( $id ),
			'backLate' => (bool) ( CC_Fleet_Bikes::back_date( $id ) && CC_Fleet_Bikes::back_date( $id ) < CC_Fleet_Settings::today() ),
			'assigned' => $r ? self::first( $r->name ) : '',
			'edit'     => get_edit_post_link( $id, 'raw' ),
		);
	}

	private static function loan_row( $l ) {
		$r      = self::rider( $l->rider_id );
		$pick   = $l->bike_id ? CC_Fleet_Loans::pickup( $l ) : null;
		$next   = $l->bike_id && in_array( $l->status, array( 'approved', 'out' ), true ) ? CC_Fleet_Loans::next_loan( $l ) : null;
		$nr     = $next ? self::rider( $next->rider_id ) : null;
		$clash  = array();
		if ( 'requested' === $l->status && $l->bike_id ) {
			foreach ( CC_Fleet_Loans::conflicts( $l->bike_id, $l->start_date, $l->end_date, $l->id, false ) as $c ) {
				$cr      = ! empty( $c->rider_id ) ? self::rider( $c->rider_id ) : null;
				$clash[] = ( $cr ? self::first( $cr->name ) : ( 'assigned' === ( $c->status ?? '' ) ? 'Long-term rider' : 'Another booking' ) ) . ( '9999-12-31' === ( $c->end_date ?? '' ) ? ' from ' . wp_date( 'j M', strtotime( $c->start_date . ' 12:00' ) ) : ' ' . wp_date( 'j M', strtotime( $c->start_date . ' 12:00' ) ) . '–' . wp_date( 'j M', strtotime( $c->end_date . ' 12:00' ) ) );
			}
		}
		$queue = array();
		if ( class_exists( 'CC_Fleet_Queue' ) && 'requested' === $l->status ) {
			foreach ( CC_Fleet_Queue::for_loan( $l ) as $it ) {
				$queue[] = array( 'id' => (int) $it['loan']->id, 'rider' => $it['rider'] ? $it['rider']->name : '?', 'from' => CC_Fleet_Queue::label( $it['rider'] ), 'local' => $it['local'], 'first' => $it['first'], 'arrived' => $it['arrived'], 'pos' => $it['pos'], 'asked' => CC_Fleet_Queue::asked( $it['asked'] ) );
			}
		}
		$ext   = CC_Fleet_Handoff::extend_target( $l );
		$er    = $ext ? self::rider( $ext->rider_id ) : null;
		$check = class_exists( 'CC_Fleet_Returns' ) && 'returned' === $l->status ? CC_Fleet_Returns::for_loan( $l->id ) : null;
		return array(
			'id'        => (int) $l->id,
			'bike'      => (int) $l->bike_id,
			'rider'     => $r ? self::first( $r->name ) : '—',
			'riderFull' => $r ? $r->name : '',
			'flags'     => $r ? (int) ( $r->flags ?? 0 ) : 0,
			'rating'    => $r && $r->rating ? (int) $r->rating : 0,
			'phone'     => $r ? (string) ( $r->whatsapp ?: $r->phone ) : '',
			'start'     => $l->start_date,
			'end'       => $l->end_date,
			'status'    => $l->status,
			'overdue'   => CC_Fleet_Loans::is_overdue( $l ),
			'plan'      => wp_trim_words( (string) $l->plan, 30 ),
			'size'      => (string) $l->requested_size,
			'pedals'    => CC_Fleet_Loans::pedals_label( $l ),
			'race'      => ! empty( $l->race ),
			'pickup'    => $pick ? array(
				'mode'  => $pick['mode'],
				'place' => $pick['place'],
				'time'  => $pick['time'],
				'from'  => $pick['prev'] ? self::first( self::rider( $pick['prev']->rider_id )->name ?? '' ) : '',
				'fromLoan' => $pick['prev'] ? (int) $pick['prev']->id : 0,
			) : null,
			'next'      => $next ? array( 'id' => (int) $next->id, 'rider' => $nr ? self::first( $nr->name ) : '—', 'start' => $next->start_date ) : null,
			'handoff'   => array( 'place' => (string) $l->handoff_place, 'time' => (string) $l->handoff_time ),
			'pressure'  => class_exists( 'CC_Fleet_Pressure' ) && $l->bike_id ? CC_Fleet_Pressure::line_for_loan( $l ) : '',
			'clash'     => $clash,
			'tight'     => 'requested' === $l->status ? CC_Fleet_Loans::back_to_back_lines( $l ) : array(), // Only the free day is in the way: can be approved back to back.
			'queue'     => $queue,
			'asked'     => class_exists( 'CC_Fleet_Queue' ) ? CC_Fleet_Queue::asked( $l->created_at ) : '',
			'from'      => class_exists( 'CC_Fleet_Queue' ) && $r ? CC_Fleet_Queue::label( $r ) : '',
			'checked'   => (bool) $check,
			'extend'    => $ext ? array( 'id' => (int) $ext->id, 'rider' => $er ? self::first( $er->name ) : '—', 'start' => $ext->start_date, 'gap' => CC_Fleet_Loans::days_between( $l->end_date, $ext->start_date ) ) : null,
			'hc'        => array( 'state' => (string) ( $l->hc_state ?? '' ), 'note' => (string) ( $l->hc_note ?? '' ), 'from' => (string) ( $l->ext_from ?? '' ) ),
			'admin'     => admin_url( 'admin.php?page=cc-fleet-loan&id=' . (int) $l->id ),
		) + CC_Fleet_Ask::row( $l );
	}

	public static function state( WP_REST_Request $req ) {
		$today = CC_Fleet_Settings::today();
		$from  = CC_Fleet_Import::date( (string) $req->get_param( 'from' ) ) ?: gmdate( 'Y-m-d', strtotime( $today . ' -21 days' ) );
		$to    = CC_Fleet_Import::date( (string) $req->get_param( 'to' ) ) ?: gmdate( 'Y-m-d', strtotime( $today . ' +75 days' ) );

		CC_Fleet_Workshop::needed_map( true );
		$bikes = array();
		foreach ( CC_Fleet_Bikes::all_ids() as $id ) {
			if ( 'retired' === CC_Fleet_Bikes::get( $id, 'state' ) ) {
				continue;
			}
			$bikes[] = self::bike_row( (int) $id );
		}
		usort( $bikes, function ( $a, $b ) {
			return strnatcasecmp( $a['cc'], $b['cc'] );
		} );

		$loans = array();
		$seen  = array();
		$sets  = array(
			CC_Fleet_Loans::query( array( 'status' => array( 'approved', 'out', 'returned' ), 'from' => $from, 'to' => $to, 'limit' => 500, 'order' => 'ASC' ) ),
			CC_Fleet_Loans::query( array( 'status' => array( 'requested' ), 'limit' => 200, 'order' => 'ASC' ) ),
			array_values( array_filter( CC_Fleet_Loans::query( array( 'status' => array( 'offered' ), 'limit' => 100, 'order' => 'ASC' ) ), array( 'CC_Fleet_Ask', 'is_swap' ) ) ), // Requests waiting on the rider's yes to another bike.
			CC_Fleet_Loans::query( array( 'overdue' => 1, 'limit' => 100 ) ),
		);
		foreach ( $sets as $set ) {
			foreach ( $set as $l ) {
				if ( isset( $seen[ $l->id ] ) ) {
					continue;
				}
				$seen[ $l->id ] = 1;
				$loans[]        = self::loan_row( $l );
			}
		}

		$jobs = array();
		if ( class_exists( 'CC_Fleet_Records' ) ) {
			foreach ( CC_Fleet_Records::query( 'maintenance', array( 'where' => array( 'status' => 'scheduled' ), 'limit' => 100, 'order' => 'ASC' ) ) as $m ) {
				$jobs[] = array(
					'id'   => (int) $m->id,
					'bike' => (int) $m->bike_id,
					'type' => (string) $m->type,
					'date' => (string) $m->work_date,
					'what' => (string) $m->description,
					'shop' => ( $sj = CC_Fleet_Workshop::for_maint( $m->id ) ) ? $sj->status : '',
				);
			}
		}
		$damaged = array();
		if ( class_exists( 'CC_Fleet_Parts' ) ) {
			foreach ( CC_Fleet_Parts::damaged() as $p ) {
				$damaged[] = array( 'id' => (int) $p->id, 'code' => $p->code, 'name' => self::part_label( $p ), 'bike' => (int) $p->bike_id, 'note' => (string) $p->damage_note );
			}
		}

		CC_Fleet_Handover::sync_done();
		$cases = array_map( array( 'CC_Fleet_Handover', 'case_row' ), CC_Fleet_Handover::open_cases() );

		return rest_ensure_response( array(
			'today'   => $today,
			'from'    => $from,
			'to'      => $to,
			'bikes'   => $bikes,
			'loans'   => $loans,
			'jobs'    => $jobs,
			'damaged' => $damaged,
			'base'    => (string) CC_Fleet_Settings::get( 'base_address' ),
			'review'  => (bool) CC_Fleet_Settings::get( 'review_rider_emails' ),
			'cases'   => $cases,
			'shopJobs'=> array_map( array( 'CC_Fleet_Workshop', 'row' ), CC_Fleet_Workshop::open_jobs() ),
			'limit'   => CC_Fleet_Workshop::limit(),
			'shop'    => CC_Fleet_Handover::shop_name(),
			'pay'     => CC_Fleet_Pay::available(),
			'stock'   => array_map( array( 'CC_Fleet_Stock', 'row' ), CC_Fleet_Stock::all() ),
			'sales'   => CC_Fleet_Stock::sales_state(),
		) );
	}

	/** One action. Returns {ok, msg, compose?} — compose is the wp-admin page to check a held email. */
	public static function action( WP_REST_Request $req ) {
		$do   = sanitize_key( (string) $req->get_param( 'do' ) );
		$id   = absint( $req->get_param( 'id' ) );
		$back = self::url();
		CC_Fleet_Emails::$held = 0;
		$msg  = '';

		switch ( $do ) {
			case 'approve':
			case 'decline':
			case 'out':
				$loan = CC_Fleet_Loans::get( $id );
				if ( ! $loan ) {
					return self::fail( 'Loan not found.' );
				}
				$to  = array( 'approve' => 'approved', 'decline' => 'declined', 'out' => 'out' )[ $do ];
				$tight = 'approve' === $do && ! empty( $req->get_param( 'tight' ) ) && CC_Fleet_Loans::back_to_back( $loan ); // Approved knowingly with no free day in between.
				$res   = CC_Fleet_Loans::set_status( $id, $to, true, false, false, (bool) $tight );
				if ( is_wp_error( $res ) ) {
					return self::fail( $res->get_error_message() );
				}
				if ( 'out' === $do ) {
					$notes = array_filter( array_map( 'sanitize_text_field', (array) $req->get_param( 'notes' ) ) );
					CC_Fleet_Install::log( 'loan', $id, 'handed over at base', $notes ? implode( ' · ', $notes ) : 'crew app' );
				}
				$msg = array( 'approve' => $tight ? 'Approved back to back.' : 'Approved.', 'decline' => 'Declined.', 'out' => 'Out: the bike is with the rider.' )[ $do ];
				break;

			// Getting back to the rider about a request: which bikes could be offered instead.
			case 'alts':
				$loan = CC_Fleet_Loans::get( $id );
				if ( ! $loan || 'requested' !== $loan->status ) {
					return self::fail( 'This request isn’t open any more.' );
				}
				return new WP_REST_Response( array( 'ok' => true, 'bikes' => CC_Fleet_Ask::alternatives( $loan ), 'question' => CC_Fleet_Ask::default_question(), 'why' => CC_Fleet_Ask::WHY, 'hours' => CC_Fleet_Waitlist::offer_hours() ) );

			case 'reach':
				$res = CC_Fleet_Ask::reach( $id, absint( $req->get_param( 'bike' ) ), sanitize_key( (string) $req->get_param( 'why' ) ), (string) $req->get_param( 'question' ), (string) $req->get_param( 'note' ) );
				if ( is_wp_error( $res ) ) {
					return self::fail( $res->get_error_message() );
				}
				$msg = $res;
				break;

			case 'unreach':
				$res = CC_Fleet_Ask::take_back( CC_Fleet_Loans::get( $id ) );
				if ( is_wp_error( $res ) ) {
					return self::fail( $res->get_error_message() );
				}
				$msg = $res;
				break;

			case 'handed':
				$giv = CC_Fleet_Loans::get( $id );
				$rec = $giv && class_exists( 'CC_Fleet_Handoff' ) ? CC_Fleet_Handoff::receiver( $giv ) : null;
				$rec = $rec ?: ( $giv ? CC_Fleet_Loans::next_loan( $giv ) : null );
				if ( ! $giv || ! $rec ) {
					return self::fail( 'No next rider is linked to this bike.' );
				}
				CC_Fleet_Loans::set_status( $giv->id, 'returned', true, true );
				CC_Fleet_Loans::set_status( $rec->id, 'out', false, true );
				CC_Fleet_Install::log( 'loan', $giv->id, 'handed over', 'to loan ' . $rec->id . ' (crew app)' );
				CC_Fleet_Install::log( 'loan', $rec->id, 'handed over', 'from loan ' . $giv->id . ' (crew app)' );
				$msg = 'Handed over: ' . CC_Fleet_Bikes::label( $giv->bike_id ) . ' is with ' . self::first( self::rider( $rec->rider_id )->name ?? '' ) . ' now.';
				break;

			case 'extend':
				$res = CC_Fleet_Handoff::extend( $id );
				if ( is_wp_error( $res ) ) {
					return self::fail( $res->get_error_message() );
				}
				$msg = $res['msg'];
				break;

			case 'hc_go':
				$res = CC_Fleet_Handoff::go_ahead( CC_Fleet_Loans::get( $id ) );
				if ( is_wp_error( $res ) ) {
					return self::fail( $res->get_error_message() );
				}
				$msg = 'Go ahead: both riders get the intro email.';
				break;

			case 'hc_undo':
				CC_Fleet_Handoff::restore( CC_Fleet_Loans::get( $id ), 'Undone by the crew (crew app).' );
				$msg = 'Undone: back to the original return date. The riders weren’t emailed.';
				break;

			case 'return':
				$res = self::return_check( $id, $req );
				if ( is_wp_error( $res ) ) {
					return self::fail( $res->get_error_message() );
				}
				$msg = $res;
				break;

			case 'care':
				$what = sanitize_key( (string) $req->get_param( 'what' ) );
				if ( ! in_array( $what, array( 'clean', 'lube', 'check' ), true ) || ! get_post( $id ) ) {
					return self::fail( 'Unknown bike or task.' );
				}
				CC_Fleet_Care::save( $id, array( $what => 1, 'date' => CC_Fleet_Settings::today(), 'note' => 'lube' === $what ? 'Waxed (crew app)' : '' ) );
				$msg = array( 'clean' => 'Marked clean.', 'lube' => 'Chain waxed.', 'check' => 'Marked checked.' )[ $what ];
				break;

			case 'block':
			case 'unblock':
				// Block a bike until a date (or give a workshop bike its back date); unblock clears it.
				$res = CC_Fleet_Bikes::set_back_date( $id, 'block' === $do ? sanitize_text_field( (string) $req->get_param( 'date' ) ) : '' );
				if ( is_wp_error( $res ) ) {
					return self::fail( $res->get_error_message() );
				}
				$msg = $res;
				break;

			case 'stock_use':
			case 'stock_move':
			case 'stock_count':
				// Stock: book pieces out on a bike, move them between the base and the bike shop, or recount.
				if ( 'stock_use' === $do ) {
					$res = CC_Fleet_Stock::use_on( $id, (int) $req->get_param( 'qty' ), sanitize_key( (string) $req->get_param( 'place' ) ), absint( $req->get_param( 'bike' ) ), (string) $req->get_param( 'note' ) );
				} elseif ( 'stock_move' === $do ) {
					$res = CC_Fleet_Stock::move( $id, (int) $req->get_param( 'qty' ), sanitize_key( (string) $req->get_param( 'to' ) ) );
				} else {
					$res = CC_Fleet_Stock::recount( $id, $req->get_param( 'base' ), $req->get_param( 'shop' ) );
				}
				if ( is_wp_error( $res ) ) {
					return self::fail( $res->get_error_message() );
				}
				$msg = $res;
				break;

			case 'to_shop':
				$res = CC_Fleet_Workshop::send( $id, '', 0, 0, 0, (string) $req->get_param( 'needed' ) );
				if ( is_wp_error( $res ) ) {
					return self::fail( $res->get_error_message() );
				}
				$msg = 'Sent to ' . CC_Fleet_Handover::shop_name() . '. They see it in their job list.';
				break;

			case 'job_done':
				$m = CC_Fleet_Records::get( 'maintenance', $id );
				if ( ! $m ) {
					return self::fail( 'Workshop task not found.' );
				}
				$res = CC_Fleet_Records::save( 'maintenance', array( 'status' => 'completed', 'work_date' => CC_Fleet_Settings::today() ), $id );
				if ( is_wp_error( $res ) ) {
					return self::fail( $res->get_error_message() );
				}
				CC_Fleet_Records::sync_bike_state( $id );
				$msg = 'Done. ' . ( 'active' === CC_Fleet_Bikes::get( $m->bike_id, 'state' ) ? 'The bike is back in service.' : 'Other tasks are still open on this bike.' );
				break;

			default:
				return self::fail( 'Unknown action.' );
		}

		$out = array( 'ok' => true, 'msg' => $msg );
		if ( CC_Fleet_Emails::$held && class_exists( 'CC_Fleet_Outbox' ) ) {
			$out['compose'] = CC_Fleet_Outbox::compose_url( CC_Fleet_Emails::$held, $back );
			$out['msg']    .= ' The email to the rider is waiting for you to check and send.';
		}
		return rest_ensure_response( $out );
	}

	private static function fail( $msg ) {
		return new WP_REST_Response( array( 'ok' => false, 'msg' => $msg ), 400 );
	}

	/**
	 * The five-point return check. All yes: good to go, the bike counts as checked today.
	 * Clean or chain no: "needs a look" (wash & re-wax), stays available.
	 * Brakes, headset or bearings no: a workshop task, and the bike goes to the workshop.
	 */
	private static function return_check( $id, WP_REST_Request $req ) {
		$loan = CC_Fleet_Loans::get( $id );
		if ( ! $loan ) {
			return new WP_Error( 'cc', 'Loan not found.' );
		}
		if ( 'returned' !== $loan->status ) {
			$res = CC_Fleet_Loans::set_status( $id, 'returned', true, 'out' !== $loan->status );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
		}
		$in    = (array) $req->get_param( 'checks' );
		$no    = array();
		$lines = array();
		foreach ( self::CHECKS as $k => $label ) {
			$yes     = ! empty( $in[ $k ] ) && 'no' !== $in[ $k ];
			$lines[] = rtrim( $label, '?' ) . ': ' . ( $yes ? 'yes' : 'no' );
			if ( ! $yes ) {
				$no[] = $k;
			}
		}
		$note   = sanitize_textarea_field( (string) $req->get_param( 'note' ) );
		$rating = min( 5, absint( $req->get_param( 'rating' ) ) ) ?: null;
		$mech   = array_values( array_intersect( $no, self::MECHANICAL ) );
		$cond   = $mech ? 'workshop' : ( $no ? 'look' : 'good' );
		$looks  = array_values( array_intersect( $no, CC_Fleet_Handover::LOOKS ) );
		if ( $looks && ! $rating ) {
			$rating = 2; // Not clean or not waxed: a bad rating, and a flag below.
		}
		$maint  = 0;
		if ( $mech && $loan->bike_id ) {
			$r    = self::rider( $loan->rider_id );
			$what = implode( ', ', array_map( function ( $k ) { return rtrim( self::CHECKS[ $k ], ' ok?' ); }, $mech ) );
			$m    = CC_Fleet_Records::save( 'maintenance', array(
				'bike_id'     => $loan->bike_id,
				'type'        => 'repair',
				'status'      => 'scheduled',
				'work_date'   => CC_Fleet_Settings::today(),
				'description' => CC_Fleet_Handover::shop_name() . ': check ' . strtolower( $what ) . ( $note ? ': ' . $note : '' ) . "\n(From the return of loan #" . $loan->id . ( $r ? ', ' . $r->name : '' ) . ')',
			) );
			if ( ! is_wp_error( $m ) ) {
				$maint = (int) $m;
				CC_Fleet_Records::sync_bike_state( $maint );
				CC_Fleet_Workshop::needed_map( true ); // The loan just returned no longer counts; the next booking does.
				CC_Fleet_Workshop::send( $maint, 'Check ' . strtolower( $what ) . ( $note ? ': ' . $note : '' ) . ' (from the return check)', 0, 0, (int) $loan->id, (string) $req->get_param( 'needed' ) );
			}
		}
		if ( ! $no && $loan->bike_id ) {
			CC_Fleet_Care::save( $loan->bike_id, array( 'clean' => 1, 'check' => 1, 'date' => CC_Fleet_Settings::today() ) );
		} elseif ( ! $mech && $loan->bike_id ) {
			CC_Fleet_Care::save( $loan->bike_id, array( 'check' => 1, 'date' => CC_Fleet_Settings::today(), 'note' => 'Crew job: wash & re-wax (returned not ' . CC_Fleet_Handover::items_label( $looks ) . ')' ) );
		}
		if ( class_exists( 'CC_Fleet_Returns' ) ) {
			global $wpdb;
			$wpdb->insert( CC_Fleet_Returns::table(), array(
				'loan_id'        => $loan->id,
				'rider_id'       => (int) $loan->rider_id,
				'bike_id'        => (int) $loan->bike_id,
				'rating'         => $rating,
				'rider_note'     => '',
				'bike_condition' => $cond,
				'bike_note'      => implode( ' · ', $lines ) . ( $note ? "\n" . $note : '' ),
				'maint_id'       => $maint,
				'created_by'     => get_current_user_id(),
				'created_at'     => current_time( 'mysql' ),
			) );
			if ( $rating && $loan->rider_id ) {
				$avg = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT AVG(rating) FROM ' . CC_Fleet_Returns::table() . ' WHERE rider_id = %d AND rating IS NOT NULL', $loan->rider_id ) );
				CC_Fleet_Riders::update( $loan->rider_id, array( 'rating' => max( 1, min( 5, (int) round( $avg ) ) ) ) );
			}
		}
		CC_Fleet_Install::log( 'loan', $loan->id, 'return check', implode( ' · ', $lines ) );
		$ans = array();
		foreach ( array_keys( self::CHECKS ) as $k ) {
			$ans[ $k ] = in_array( $k, $no, true ) ? 'no' : 'yes';
		}
		CC_Fleet_Handover::add_check( $loan, 'crew', $ans, $note, (array) $req->get_param( 'photos' ), 1 );
		if ( $looks ) {
			CC_Fleet_Handover::flag_rider( $loan->rider_id, $loan->id, 'Returned not ' . CC_Fleet_Handover::items_label( $looks ) );
		}
		if ( $mech ) {
			return 'Checked in. Booked into ' . CC_Fleet_Handover::shop_name() . ': the bike is off the calendar.' . ( $looks ? ' Not clean/waxed: the rider got a bad rating + flag.' : '' );
		}
		return $no ? 'Checked in. Wash & re-wax is a crew job; the rider got a bad rating + flag.' : 'Checked in: good to go.';
	}
}
