<?php
/**
 * The bike shop's side: Woodstock Cycleworks logs in (role "Bike shop") and works through its jobs
 * at /workshop/: received → quote → (crew approves above the limit) → fixed with the invoice →
 * the crew collects. Each job hangs off a workshop task (maintenance record) on the bike.
 *
 * Or the next rider collects it at the shop: the crew sets that on the job, the shop presses
 * "Handed over" and the rider confirms in My rides. Both together close the job, put the bike
 * back in service and start the rider's loan. See the "Collected at the shop" block below.
 *
 * Logins: crew and the bike shop use a password plus a second step (the Two Factor plugin, when it
 * is installed); riders keep their My rides links. The shop sees the riders who had the bike (name,
 * WhatsApp, email) so it can ask them what happened; riders agree to that in the sharing agreement.
 *
 * @package cc-fleet
 */

defined( 'ABSPATH' ) || exit;

class CC_Fleet_Workshop {

	const CAP    = 'cc_workshop';
	const ROLE   = 'cc_bike_shop';
	const SLUG   = 'workshop';
	const STEPS  = array( 'sent' => 'Coming in', 'received' => 'At the shop', 'quoted' => 'Quote waiting for the crew', 'approved' => 'Go ahead', 'fixed' => 'Ready to collect', 'collected' => 'Collected', 'cancelled' => 'Cancelled' );

	public static function init() {
		add_action( 'init', array( __CLASS__, 'rewrite' ) );
		add_filter( 'query_vars', function ( $v ) {
			$v[] = 'cc_fleet_shop';
			return $v;
		} );
		add_action( 'template_redirect', array( __CLASS__, 'page' ), 0 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		// A booking that is cancelled or declined no longer collects at the shop.
		add_action( 'cc_fleet_loan_status', array( __CLASS__, 'on_loan_status' ), 30, 2 );

		// Logins: the bike shop lands on its jobs; wp-admin only for its own profile (password, two-step).
		add_filter( 'login_redirect', function ( $to, $requested, $user ) {
			return $user instanceof WP_User && self::is_shop( $user ) ? self::url() : $to;
		}, 30, 3 );
		add_filter( 'woocommerce_login_redirect', function ( $to, $user ) {
			return $user instanceof WP_User && self::is_shop( $user ) ? self::url() : $to;
		}, 30, 2 );
		add_filter( 'woocommerce_prevent_admin_access', function ( $prevent ) {
			$u = wp_get_current_user();
			return $u->exists() && self::is_shop( $u ) ? false : $prevent;
		}, 20 );
		add_action( 'admin_init', array( __CLASS__, 'keep_shop_out_of_admin' ) );
		add_filter( 'user_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
		add_action( 'admin_post_cc_fleet_shop_invite', array( __CLASS__, 'handle_invite' ) );
		add_action( 'admin_notices', array( __CLASS__, 'two_step_notice' ) );

		// A link the shop opens to make its own login; the bike shop role carries nothing but the workshop.
		add_action( 'admin_notices', array( __CLASS__, 'link_box' ) );
		add_action( 'admin_post_cc_fleet_shop_link', array( __CLASS__, 'handle_link' ) );
		add_action( 'admin_post_cc_fleet_shop_link_revoke', array( __CLASS__, 'handle_link_revoke' ) );
		add_filter( 'show_admin_bar', function ( $show ) {
			$u = wp_get_current_user();
			return $u->exists() && self::is_shop( $u ) ? false : $show;
		}, 30 );
	}

	/* =========================================================
	 * Tables, role
	 * ========================================================= */

	public static function table() {
		return CC_Fleet_Install::table( 'shop_jobs' );
	}

	public static function create_table( $c ) {
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			maint_id bigint(20) unsigned NOT NULL DEFAULT 0,
			case_id bigint(20) unsigned NOT NULL DEFAULT 0,
			loan_id bigint(20) unsigned NOT NULL DEFAULT 0,
			bike_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(12) NOT NULL DEFAULT 'sent',
			problem text NULL,
			rider_pays tinyint(1) NOT NULL DEFAULT 0,
			quote_amount decimal(10,2) NOT NULL DEFAULT 0,
			quote_note text NULL,
			final_amount decimal(10,2) NOT NULL DEFAULT 0,
			work_note text NULL,
			used_stock text NULL,
			sales_off decimal(10,2) NOT NULL DEFAULT 0,
			needed_note varchar(190) NOT NULL DEFAULT '',
			invoice_no varchar(60) NOT NULL DEFAULT '',
			expense_id bigint(20) unsigned NOT NULL DEFAULT 0,
			invoice_due tinyint(1) NOT NULL DEFAULT 0,
			pickup_loan bigint(20) unsigned NOT NULL DEFAULT 0,
			handed_at datetime NULL,
			handed_by bigint(20) unsigned NOT NULL DEFAULT 0,
			confirmed_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY maint (maint_id),
			KEY status (status)
		) $c;" );
	}

	/** The columns for "the next rider collects at the shop" and "finished, the invoice follows", for sites where the table upgrade did not add them. */
	public static function ensure_columns() {
		global $wpdb;
		$t     = self::table();
		$quiet = $wpdb->suppress_errors( true );
		$have  = (array) $wpdb->get_col( "SHOW COLUMNS FROM `$t`", 0 ); // phpcs:ignore
		foreach ( array( 'invoice_due' => 'tinyint(1) NOT NULL DEFAULT 0', 'pickup_loan' => 'bigint(20) unsigned NOT NULL DEFAULT 0', 'handed_at' => 'datetime NULL', 'handed_by' => 'bigint(20) unsigned NOT NULL DEFAULT 0', 'confirmed_at' => 'datetime NULL' ) as $col => $def ) {
			if ( $have && ! in_array( $col, $have, true ) ) {
				$wpdb->query( "ALTER TABLE `$t` ADD COLUMN `$col` $def" ); // phpcs:ignore
			}
		}
		$wpdb->suppress_errors( $quiet );
	}

	public static function add_role() {
		if ( ! get_role( self::ROLE ) ) {
			add_role( self::ROLE, 'Bike shop', array( 'read' => true, self::CAP => true ) );
		}
		foreach ( array( 'administrator', 'cc_fleet_manager' ) as $r ) {
			$role = get_role( $r );
			if ( $role ) {
				$role->add_cap( self::CAP ); // The crew can open the workshop view too.
			}
		}
	}

	public static function is_shop( WP_User $u ) {
		return in_array( self::ROLE, (array) $u->roles, true );
	}

	public static function url() {
		return home_url( '/' . self::SLUG . '/' );
	}

	public static function limit() {
		return (float) CC_Fleet_Settings::get( 'shop_quote_limit' );
	}

	/* =========================================================
	 * Jobs
	 * ========================================================= */

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) );
	}

	/** Every workshop task that is booked in at the shop: task id => job status. One query for a whole list. */
	public static function maint_map() {
		global $wpdb;
		$map = array();
		foreach ( (array) $wpdb->get_results( 'SELECT maint_id, status FROM ' . self::table() . " WHERE maint_id > 0 AND status <> 'cancelled' ORDER BY id ASC" ) as $j ) {
			$map[ (int) $j->maint_id ] = (string) $j->status;
		}
		return $map;
	}

	public static function for_maint( $maint_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE maint_id = %d AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", $maint_id ) );
	}

	public static function open_jobs() {
		global $wpdb;
		$since = gmdate( 'Y-m-d', strtotime( '-14 days' ) );
		$jobs  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status NOT IN ('collected','cancelled') OR ( status = 'collected' AND updated_at >= %s ) ORDER BY FIELD(status,'quoted','sent','received','approved','fixed','collected'), id ASC", $since ) );
		// Collected longer ago, but the shop's invoice is still to come: it stays on both lists until it is in.
		$quiet = $wpdb->suppress_errors( true );
		$owed  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = 'collected' AND invoice_due = 1 AND updated_at < %s ORDER BY id ASC", $since ) );
		$wpdb->suppress_errors( $quiet );
		return array_merge( $jobs, $owed );
	}

	private static function set( $id, array $d, $log ) {
		global $wpdb;
		$d['updated_at'] = current_time( 'mysql' );
		$wpdb->update( self::table(), $d, array( 'id' => (int) $id ) );
		$j = self::get( $id );
		CC_Fleet_Install::log( 'shop_job', $id, $log, CC_Fleet_Bikes::label( $j->bike_id ) );
		if ( $j->maint_id ) {
			CC_Fleet_Install::log( 'bike', $j->bike_id, 'bike shop: ' . $log, 'job #' . $id );
		}
		return $j;
	}

	/* =========================================================
	 * When a bike is needed next
	 * ========================================================= */

	/**
	 * The next booking on each bike, taken from the loans (dates only, no names): bike id => needed row.
	 * Approved, held and offered loans count; a booking that should already have started counts as "today".
	 * The result is kept for the request; pass true to read the loans again.
	 */
	public static function needed_map( $fresh = false ) {
		static $map = null;
		if ( null !== $map && ! $fresh ) {
			return $map;
		}
		global $wpdb;
		$today = CC_Fleet_Settings::today();
		$rows  = $wpdb->get_results( $wpdb->prepare(
			'SELECT bike_id, start_date FROM ' . CC_Fleet_Loans::table() . " WHERE bike_id > 0 AND status IN ('approved','held','offered') AND end_date >= %s ORDER BY start_date ASC, id ASC",
			$today
		) );
		$map = array();
		foreach ( $rows as $r ) {
			$b = (int) $r->bike_id;
			if ( ! isset( $map[ $b ] ) ) {
				$map[ $b ] = self::needed_row( $r->start_date < $today ? $today : $r->start_date );
			}
		}
		return $map;
	}

	/** One bike's "needed next": array( date, days, when ). date is '' when nothing is booked. */
	public static function needed_for( $bike_id ) {
		$a = CC_Fleet_Bikes::assignment( $bike_id );
		if ( $a && $a['since'] <= CC_Fleet_Settings::today() ) {
			return array( 'date' => '', 'days' => null, 'when' => 'Assigned long-term' );
		}
		$map = self::needed_map();
		return $map[ (int) $bike_id ] ?? array( 'date' => '', 'days' => null, 'when' => 'Not booked yet' );
	}

	private static function needed_row( $date ) {
		$days  = max( 0, CC_Fleet_Loans::days_between( CC_Fleet_Settings::today(), $date ) );
		$nice  = wp_date( 'D j M', strtotime( $date . ' 12:00:00' ) );
		$rel   = $days < 14 ? 'in ' . $days . ' days' : 'in ' . (int) round( $days / 7 ) . ' weeks';
		$when  = 0 === $days ? 'Today' : ( 1 === $days ? 'Tomorrow, ' . $nice : $nice . ', ' . $rel );
		return array( 'date' => $date, 'days' => $days, 'when' => $when );
	}

	/** "Needed next: Sat 12 Dec, in 5 days · group ride" for emails and messages. */
	public static function needed_line( $bike_id, $note = '' ) {
		$n    = self::needed_for( $bike_id );
		$when = $n['date'] ? $n['when'] : lcfirst( $n['when'] );
		return 'Needed next: ' . $when . ( $note ? ' · ' . $note : '' );
	}

	/**
	 * The calendar the shop sees: every bike's bookings for the coming weeks, dates only (no rider names),
	 * bikes with an open job first. $jobs are the rows from self::row().
	 */
	public static function calendar( array $jobs ) {
		$today = CC_Fleet_Settings::today();
		$from  = CC_Fleet_Loans::add_days( $today, -14 );
		$to    = CC_Fleet_Loans::add_days( $today, 90 );
		$bars  = array();
		foreach ( CC_Fleet_Loans::query( array( 'status' => array( 'approved', 'out', 'held', 'offered' ), 'from' => $from, 'to' => $to, 'limit' => 600, 'order' => 'ASC' ) ) as $l ) {
			if ( $l->bike_id ) {
				$bars[ (int) $l->bike_id ][] = array( 's' => $l->start_date, 'e' => CC_Fleet_Loans::effective_end( $l ), 'k' => 'out' === $l->status ? 'out' : 'booked' );
			}
		}
		$job = array();
		foreach ( $jobs as $j ) {
			if ( in_array( $j['status'], array( 'collected', 'cancelled' ), true ) ) {
				continue;
			}
			$job[ $j['bike'] ] = $j['status'];
		}
		$bikes = array();
		foreach ( CC_Fleet_Bikes::all_ids() as $id ) {
			if ( 'retired' === CC_Fleet_Bikes::get( $id, 'state' ) ) {
				continue;
			}
			$b = $bars[ $id ] ?? array();
			$a = CC_Fleet_Bikes::assignment( $id );
			if ( $a && $a['since'] <= $to ) {
				$b[] = array( 's' => max( $a['since'], $from ), 'e' => $to, 'k' => 'long' );
			}
			$bikes[] = array(
				'id'    => (int) $id,
				'cc'    => (string) CC_Fleet_Bikes::get( $id, 'cc_id' ),
				'model' => trim( CC_Fleet_Bikes::get( $id, 'model' ) . ' ' . CC_Fleet_Bikes::get( $id, 'size' ) ),
				'job'   => $job[ $id ] ?? '',
				'bars'  => $b,
			);
		}
		usort( $bikes, function ( $x, $y ) {
			return ( '' === $x['job'] ) <=> ( '' === $y['job'] ) ?: strnatcasecmp( $x['cc'], $y['cc'] );
		} );
		return array( 'from' => $from, 'to' => $to, 'bikes' => $bikes );
	}

	/** Send a workshop task to the bike shop. $needed_note is the crew's own line on when the bike is needed. */
	public static function send( $maint_id, $problem = '', $case_id = 0, $rider_pays = 0, $loan_id = 0, $needed_note = '' ) {
		global $wpdb;
		$needed_note = mb_substr( sanitize_text_field( (string) $needed_note ), 0, 190 );
		$m = CC_Fleet_Records::get( 'maintenance', $maint_id );
		if ( ! $m || ! $m->bike_id || CC_Fleet_Bikes::CPT !== get_post_type( $m->bike_id ) ) {
			return new WP_Error( 'cc_shop', 'Workshop task not found, or it isn’t for a bike.' );
		}
		$have = self::for_maint( $maint_id );
		if ( $have ) {
			return (int) $have->id;
		}
		$now = current_time( 'mysql' );
		$wpdb->insert( self::table(), array(
			'maint_id' => (int) $maint_id, 'case_id' => (int) $case_id, 'loan_id' => (int) $loan_id, 'bike_id' => (int) $m->bike_id, 'status' => 'sent',
			'problem' => $problem ?: (string) $m->description, 'rider_pays' => $rider_pays ? 1 : 0, 'needed_note' => $needed_note, 'created_at' => $now, 'updated_at' => $now,
		) );
		$id = (int) $wpdb->insert_id;
		CC_Fleet_Records::save( 'maintenance', array( 'technician' => CC_Fleet_Handover::shop_name() ), $maint_id );
		CC_Fleet_Install::log( 'shop_job', $id, 'sent to the bike shop', CC_Fleet_Bikes::label( $m->bike_id ) );
		self::needed_map( true );
		self::email_shop( 'New job: ' . CC_Fleet_Bikes::label( $m->bike_id ), 'A bike is coming in', array(
			CC_Fleet_Bikes::label( $m->bike_id ) . ' · ' . CC_Fleet_Bikes::get( $m->bike_id, 'model' ) . ' ' . CC_Fleet_Bikes::get( $m->bike_id, 'size' ),
			wp_strip_all_tags( $problem ?: (string) $m->description ),
			self::needed_line( $m->bike_id, $needed_note ),
			'Quotes up to R ' . number_format( self::limit(), 0 ) . ' are approved straight away; above that the crew confirms first.',
		) );
		// The crew gets the same news, so both sides have it in their inbox.
		$by = wp_get_current_user();
		CC_Fleet_Emails::wl_crew_note( 'Booked in: ' . CC_Fleet_Bikes::label( $m->bike_id ) . ' at ' . CC_Fleet_Handover::shop_name(), 'A bike is booked in at the shop', array_values( array_filter( array(
			CC_Fleet_Bikes::label( $m->bike_id ) . ' · ' . CC_Fleet_Bikes::get( $m->bike_id, 'model' ) . ' ' . CC_Fleet_Bikes::get( $m->bike_id, 'size' ),
			wp_strip_all_tags( $problem ?: (string) $m->description ),
			self::needed_line( $m->bike_id, $needed_note ),
			$by && $by->exists() ? 'Booked in by ' . $by->display_name . '.' : '',
			self::shop_emails() ? 'The shop has been emailed.' : 'No bike shop login exists yet, so the shop was not emailed.',
		) ) ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
		return $id;
	}

	/** One action on a job, by the shop or the crew. */
	public static function act( $job, $do, array $in = array() ) {
		if ( ! $job ) {
			return new WP_Error( 'cc_shop', 'Job not found.' );
		}
		$bike  = CC_Fleet_Bikes::label( $job->bike_id );
		$money = function ( $k ) use ( $in ) {
			return round( (float) str_replace( array( ',', 'R', ' ' ), array( '.', '', '' ), (string) ( $in[ $k ] ?? '' ) ), 2 );
		};
		switch ( $do ) {
			case 'received':
				if ( 'sent' !== $job->status ) {
					break;
				}
				$line = self::needed_line( $job->bike_id, (string) ( $job->needed_note ?? '' ) );
				self::set( $job->id, array( 'status' => 'received' ), 'received at the shop · ' . $line );
				$what = wp_strip_all_tags( (string) $job->problem );
				CC_Fleet_Emails::wl_crew_note( 'Arrived at the shop: ' . $bike, 'The bike is at ' . CC_Fleet_Handover::shop_name(), array_values( array_filter( array( $bike, $what, $line, 'Next: the shop sends a quote and a date for when it is ready.' ) ) ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
				self::email_shop( 'Received: ' . $bike, 'The bike is with you', array_values( array_filter( array( $bike, $what, $line, 'Next: send the quote, and tell us when it will be ready.' ) ) ) );
				return 'Marked as received. ' . $line . '.';

			case 'needed':
				if ( ! current_user_can( 'manage_cc_fleet' ) || in_array( $job->status, array( 'collected', 'cancelled' ), true ) ) {
					break;
				}
				$n = mb_substr( sanitize_text_field( (string) ( $in['note'] ?? '' ) ), 0, 190 );
				self::set( $job->id, array( 'needed_note' => $n ), $n ? 'needed-next note: ' . $n : 'needed-next note cleared' );
				return $n ? 'Note saved. The shop sees it on the job.' : 'Note cleared.';

			case 'eta':
				// The shop's (or the crew's) estimate for the day the bike can go out again.
				if ( ! in_array( $job->status, array( 'received', 'quoted', 'approved' ), true ) ) {
					break; // Only once the bike is at the shop.
				}
				$d   = sanitize_text_field( (string) ( $in['date'] ?? '' ) );
				$res = CC_Fleet_Bikes::set_back_date( $job->bike_id, $d, current_user_can( 'manage_cc_fleet' ) ? 'crew' : CC_Fleet_Handover::shop_name() );
				if ( is_wp_error( $res ) ) {
					return new WP_Error( 'cc_shop', $res->get_error_message() );
				}
				$nice = $d ? wp_date( 'D j M', strtotime( $d . ' 12:00:00' ) ) : '';
				self::set( $job->id, array(), $d ? 'ready by ' . $nice : 'ready-by date cleared' );
				if ( ! $d ) {
					return 'Date cleared.';
				}
				$nd   = self::needed_for( $job->bike_id );
				$late = $nd['date'] && $d > $nd['date'];
				if ( $late && ! current_user_can( 'manage_cc_fleet' ) ) {
					CC_Fleet_Emails::wl_crew_note( 'Ready too late: ' . $bike . ' on ' . $nice, 'The shop’s date is after the next booking', array( $bike, 'Ready by: ' . $nice, self::needed_line( $job->bike_id, (string) ( $job->needed_note ?? '' ) ), 'Move the booking to another bike, or talk to the shop.' ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
				}
				return 'Saved: ready by ' . $nice . '.' . ( $late ? ' That is after it is needed next (' . $nd['when'] . ')' . ( current_user_can( 'manage_cc_fleet' ) ? '.' : ': the crew has been told.' ) : '' );

			case 'quote':
				if ( ! in_array( $job->status, array( 'sent', 'received', 'quoted' ), true ) ) {
					break;
				}
				$a    = $money( 'amount' );
				$note = sanitize_textarea_field( (string) ( $in['note'] ?? '' ) );
				if ( $a <= 0 || '' === $note ) {
					return new WP_Error( 'cc_shop', 'Add the amount and what needs doing.' );
				}
				$auto = $a <= self::limit();
				self::set( $job->id, array( 'status' => $auto ? 'approved' : 'quoted', 'quote_amount' => $a, 'quote_note' => $note ), 'quote R ' . number_format( $a, 2 ) . ( $auto ? ' (within the limit: approved)' : ' (above the limit: crew to approve)' ) );
				if ( ! $auto ) {
					CC_Fleet_Emails::wl_crew_note( 'Approve quote: R ' . number_format( $a, 0 ) . ' · ' . $bike, 'A quote needs your yes', array( $bike, $note, 'R ' . number_format( $a, 2 ) . ' is above the R ' . number_format( self::limit(), 0 ) . ' limit.', 'Approve or decline in the crew app.' ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
				} else {
					CC_Fleet_Emails::wl_crew_note( 'Quote: R ' . number_format( $a, 0 ) . ' · ' . $bike . ' (approved)', 'A quote came in', array( $bike, $note, 'R ' . number_format( $a, 2 ) . ' is within the R ' . number_format( self::limit(), 0 ) . ' limit, so it is approved and the shop goes ahead.' ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
				}
				// The shop gets its own quote back as a record.
				self::email_shop( 'Quote sent: R ' . number_format( $a, 0 ) . ' · ' . $bike, $auto ? 'Your quote is approved' : 'Your quote is with the crew', array( $bike, $note, 'R ' . number_format( $a, 2 ), $auto ? 'Within the R ' . number_format( self::limit(), 0 ) . ' limit: go ahead.' : 'Above the R ' . number_format( self::limit(), 0 ) . ' limit: you get an email when the crew says yes.' ) );
				return $auto ? 'Quote saved and approved (within the R ' . number_format( self::limit(), 0 ) . ' limit). Go ahead.' : 'Quote sent to the crew. You get an email when they say yes.';

			case 'approve':
			case 'decline':
				if ( 'quoted' !== $job->status || ! current_user_can( 'manage_cc_fleet' ) ) {
					break;
				}
				$note = sanitize_textarea_field( (string) ( $in['note'] ?? '' ) );
				self::set( $job->id, array( 'status' => 'approve' === $do ? 'approved' : 'received', 'quote_note' => $job->quote_note . ( $note ? "\nCrew: " . $note : '' ) ), 'approve' === $do ? 'quote approved by the crew' : 'quote declined by the crew' );
				self::email_shop( ( 'approve' === $do ? 'Go ahead: ' : 'Quote declined: ' ) . $bike, 'approve' === $do ? 'Go ahead with the repair' : 'Please don’t go ahead yet', array_filter( array( $bike, 'Quote: R ' . number_format( (float) $job->quote_amount, 2 ) . ' · ' . $job->quote_note, $note ? 'From the crew: ' . $note : '' ) ) );
				return 'approve' === $do ? 'Approved. The shop is told to go ahead.' : 'Declined. The shop is told not to go ahead.';

			case 'fixed':
				if ( ! in_array( $job->status, array( 'approved', 'received' ), true ) ) {
					break;
				}
				$a   = $money( 'amount' );
				$inv = sanitize_text_field( (string) ( $in['invoice'] ?? '' ) );
				if ( 'received' === $job->status && $a > self::limit() ) {
					return new WP_Error( 'cc_shop', 'Above R ' . number_format( self::limit(), 0 ) . ': send a quote first, the crew approves it.' );
				}
				$note = sanitize_textarea_field( (string) ( $in['note'] ?? '' ) );
				$used = self::use_stock( $job, (array) ( $in['used'] ?? array() ) );
				$note = trim( $note . ( $used ? "\nFrom CC stock: " . implode( ', ', $used ) : '' ) );
				if ( $a <= 0 && ! $used ) {
					return new WP_Error( 'cc_shop', 'Add the final amount of the invoice.' );
				}
				// Money the shop holds from selling our stock comes off this invoice: we pay the rest.
				$off  = min( max( 0, $money( 'sales_off' ) ), $a, CC_Fleet_Stock::credit() );
				$pay  = round( $a - $off, 2 );
				$exp  = $a > 0 ? self::expense( $job, $a, $inv, $note, $in['file'] ?? null, $off ) : 0;
				self::set( $job->id, array( 'status' => 'fixed', 'final_amount' => $a, 'sales_off' => $off, 'invoice_no' => $inv, 'work_note' => $note, 'used_stock' => wp_json_encode( $used ), 'expense_id' => is_wp_error( $exp ) ? 0 : (int) $exp ), 'fixed, invoice R ' . number_format( $a, 2 ) . ( $off > 0 ? ', R ' . number_format( $off, 2 ) . ' taken off for stock sold' : '' ) . ( $used ? ', CC stock: ' . implode( ', ', $used ) : '' ) );
				CC_Fleet_Records::save( 'maintenance', array( 'cost' => $a, 'description' => CC_Fleet_Records::get( 'maintenance', $job->maint_id )->description . "\n" . CC_Fleet_Handover::shop_name() . ': ' . $note ), $job->maint_id );
				$pl = self::pickup_loan( $job );
				CC_Fleet_Emails::wl_crew_note( ( $pl ? 'Ready at the shop, ' . self::first_name( $pl ) . ' collects: ' : 'Ready to collect: ' ) . $bike, $pl ? 'Ready: ' . self::first_name( $pl ) . ' collects it at ' . CC_Fleet_Handover::shop_name() : 'Ready at ' . CC_Fleet_Handover::shop_name(), array_filter( array( $bike, $note, $pl ? self::rider_name( $pl ) . ' has been told it is ready. Nothing for you to collect.' : '', 'Invoice' . ( $inv ? ' ' . $inv : '' ) . ': R ' . number_format( $a, 2 ) . ( $job->rider_pays ? ' (the rider pays: send them the payment link in the crew app)' : '' ), $off > 0 ? 'Taken off for stock the shop sold: R ' . number_format( $off, 2 ) . ' · to pay: R ' . number_format( $pay, 2 ) : '' ) ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
				$fixed = self::get( $job->id );
				if ( $pl ) {
					self::tell_rider_ready( $fixed, $pl );
					return 'Done. ' . self::first_name( $pl ) . ' is told the bike is ready to collect from you. Press “Handed over” when they take it.' . ( $off > 0 ? ' R ' . number_format( $off, 2 ) . ' from your sales is taken off: Community Connect pays R ' . number_format( $pay, 2 ) . '.' : '' ) . ( is_wp_error( $exp ) ? ' (The invoice file didn’t attach: ' . $exp->get_error_message() . ' Email it to the crew.)' : '' );
				}
				return 'Done. The crew is told the bike is ready to collect.' . ( $off > 0 ? ' R ' . number_format( $off, 2 ) . ' from your sales is taken off: Community Connect pays R ' . number_format( $pay, 2 ) . '.' : '' ) . ( is_wp_error( $exp ) ? ' (The invoice file didn’t attach: ' . $exp->get_error_message() . ' Email it to the crew.)' : '' );

			// Finished, the invoice follows: anyone at the shop can press it, the invoice is added when the owner is in.
			case 'ready':
				if ( ! in_array( $job->status, array( 'approved', 'received' ), true ) ) {
					break;
				}
				$note = sanitize_textarea_field( (string) ( $in['note'] ?? '' ) );
				self::set( $job->id, array( 'status' => 'fixed', 'invoice_due' => 1, 'work_note' => $note ), 'finished, invoice to follow' );
				if ( '' !== $note && $job->maint_id ) {
					CC_Fleet_Records::save( 'maintenance', array( 'description' => CC_Fleet_Records::get( 'maintenance', $job->maint_id )->description . "\n" . CC_Fleet_Handover::shop_name() . ': ' . $note ), $job->maint_id );
				}
				$pl = self::pickup_loan( $job );
				$q  = (float) $job->quote_amount;
				CC_Fleet_Emails::wl_crew_note( ( $pl ? 'Ready at the shop, ' . self::first_name( $pl ) . ' collects: ' : 'Ready to collect: ' ) . $bike, $pl ? 'Ready: ' . self::first_name( $pl ) . ' collects it at ' . CC_Fleet_Handover::shop_name() : 'Ready at ' . CC_Fleet_Handover::shop_name(), array_values( array_filter( array(
					$bike, $note, $pl ? self::rider_name( $pl ) . ' has been told it is ready. Nothing for you to collect.' : '',
					'The invoice follows: ' . CC_Fleet_Handover::shop_name() . ' adds it later. You get an email when it is in.',
					'approved' === $job->status ? 'Approved quote: R ' . number_format( $q, 2 ) . '.' : ( $q > 0 ? 'The quote of R ' . number_format( $q, 2 ) . ' for this job was not approved.' : 'No quote was sent for this job, so the amount is not known yet. The shop’s limit without a quote is R ' . number_format( self::limit(), 0 ) . '.' ),
				) ) ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
				if ( $pl ) {
					self::tell_rider_ready( self::get( $job->id ), $pl );
					return 'Done. ' . self::first_name( $pl ) . ' is told the bike is ready to collect from you. Press “Handed over” when they take it. Add the invoice when you can.';
				}
				return 'Done. The crew is told the bike is ready to collect. Add the invoice when you can.';

			case 'invoice':
				if ( empty( $job->invoice_due ) || ! in_array( $job->status, array( 'fixed', 'collected' ), true ) ) {
					break;
				}
				$a    = $money( 'amount' );
				$inv  = sanitize_text_field( (string) ( $in['invoice'] ?? '' ) );
				$more = sanitize_textarea_field( (string) ( $in['note'] ?? '' ) );
				if ( $a <= 0 && empty( $in['none'] ) && ! array_filter( array_map( 'intval', (array) ( $in['used'] ?? array() ) ) ) ) {
					return new WP_Error( 'cc_shop', 'Add the final amount of the invoice, or tick that there is nothing to invoice.' );
				}
				$used = self::use_stock( $job, (array) ( $in['used'] ?? array() ) );
				$note = trim( ( '' !== $more ? $more : (string) $job->work_note ) . ( $used ? "\nFrom CC stock: " . implode( ', ', $used ) : '' ) );
				$off  = min( max( 0, $money( 'sales_off' ) ), $a, CC_Fleet_Stock::credit() );
				$pay  = round( $a - $off, 2 );
				$exp  = $a > 0 ? self::expense( $job, $a, $inv, $note, $in['file'] ?? null, $off ) : 0;
				self::set( $job->id, array( 'invoice_due' => 0, 'final_amount' => $a, 'sales_off' => $off, 'invoice_no' => $inv, 'work_note' => $note, 'used_stock' => wp_json_encode( $used ), 'expense_id' => is_wp_error( $exp ) ? 0 : (int) $exp ), $a > 0 ? 'invoice added, R ' . number_format( $a, 2 ) . ( $off > 0 ? ', R ' . number_format( $off, 2 ) . ' taken off for stock sold' : '' ) : 'nothing to invoice' );
				if ( $job->maint_id ) {
					$m    = CC_Fleet_Records::get( 'maintenance', $job->maint_id );
					$line = trim( ( $more !== (string) $job->work_note ? $more : '' ) . ( $used ? "\nFrom CC stock: " . implode( ', ', $used ) : '' ) );
					CC_Fleet_Records::save( 'maintenance', array( 'cost' => $a, 'description' => $m->description . ( '' !== $line ? "\n" . CC_Fleet_Handover::shop_name() . ': ' . $line : '' ) ), $job->maint_id );
				}
				// A job the crew already closed took R 0 into the rider's case: put the real amount there now.
				if ( 'collected' === $job->status && $job->case_id && $a > 0 ) {
					$c = CC_Fleet_Handover::get_case( $job->case_id );
					if ( $c && $c->liable && (float) $c->amount <= 0 ) {
						CC_Fleet_Handover::set_case( $c->id, array( 'amount' => $a ), 'amount from the shop invoice' );
					}
				}
				$q    = (float) $job->quote_amount;
				$over = $q > 0 ? ( $a > $q ? 'Heads up: this is above the quote of R ' . number_format( $q, 2 ) . '.' : '' ) : ( $a > self::limit() ? 'Heads up: this is above the R ' . number_format( self::limit(), 0 ) . ' limit, and no quote was sent for it.' : '' );
				CC_Fleet_Emails::wl_crew_note( ( $a > 0 ? 'Invoice in: ' : 'Nothing to invoice: ' ) . $bike, $a > 0 ? 'The invoice from ' . CC_Fleet_Handover::shop_name() . ' is in' : CC_Fleet_Handover::shop_name() . ' has nothing to invoice', array_values( array_filter( array(
					$bike, $note,
					$a > 0 ? 'Invoice' . ( $inv ? ' ' . $inv : '' ) . ': R ' . number_format( $a, 2 ) . ( $job->rider_pays ? ' (the rider pays: send them the payment link in the crew app)' : '' ) : '',
					$off > 0 ? 'Taken off for stock the shop sold: R ' . number_format( $off, 2 ) . ' · to pay: R ' . number_format( $pay, 2 ) : '',
					$over,
				) ) ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
				return ( $a > 0 ? 'Invoice saved.' : 'Saved: nothing to invoice.' ) . ( $off > 0 ? ' R ' . number_format( $off, 2 ) . ' from your sales is taken off: Community Connect pays R ' . number_format( $pay, 2 ) . '.' : '' ) . ( is_wp_error( $exp ) ? ' (The invoice file didn’t attach: ' . $exp->get_error_message() . ' Email it to the crew.)' : '' );

			case 'collected':
				if ( 'fixed' !== $job->status || ! current_user_can( 'manage_cc_fleet' ) ) {
					break;
				}
				if ( self::pickup_loan( $job ) ) {
					return new WP_Error( 'cc_shop', self::first_name( self::pickup_loan( $job ) ) . ' collects this bike at the shop. Choose “The crew collects instead” first, or close the handover for them.' );
				}
				self::close_job( $job, 'collected by the crew' );
				return 'Collected. ' . ( 'active' === CC_Fleet_Bikes::get( $job->bike_id, 'state' ) ? 'The bike is back in service.' : 'Other tasks are still open on the bike.' );

			// ----- The next rider collects at the shop -----
			case 'pickup':
				if ( ! current_user_can( 'manage_cc_fleet' ) || in_array( $job->status, array( 'collected', 'cancelled' ), true ) ) {
					break;
				}
				return self::set_pickup( $job );

			case 'pickup_off':
				if ( ! current_user_can( 'manage_cc_fleet' ) || in_array( $job->status, array( 'collected', 'cancelled' ), true ) || ! $job->pickup_loan ) {
					break;
				}
				return self::clear_pickup( $job, true );

			case 'handed':
				$loan = self::pickup_loan( $job );
				if ( 'fixed' !== $job->status || ! $loan ) {
					break;
				}
				if ( $job->handed_at ) {
					return 'Already marked as handed over. Waiting for ' . self::first_name( $loan ) . ' to confirm.';
				}
				$job = self::set( $job->id, array( 'handed_at' => current_time( 'mysql' ), 'handed_by' => get_current_user_id() ), 'handed over to ' . self::rider_name( $loan ) . ' at the shop' );
				if ( $job->confirmed_at ) {
					return self::finish_pickup( $job, $loan, 'the shop and the rider confirmed' );
				}
				$r = CC_Fleet_Riders::get( $loan->rider_id );
				if ( $r && $r->email ) {
					CC_Fleet_Emails::rider_note( $loan, $r, 'Please confirm: you have the ' . $bike, 'One tap: confirm you have the bike', array(
						CC_Fleet_Handover::shop_name() . ' has marked ' . $bike . ' as handed over to you.',
						'Please confirm it in My rides. That starts your ride.',
						'Not you, or something is off with the bike? Tell us on WhatsApp before you ride.',
					), array( array( 'Confirm in My rides', self::me_url( $loan ) ) ) );
				}
				CC_Fleet_Emails::wl_crew_note( 'Handed over at the shop: ' . $bike, 'Waiting for ' . self::first_name( $loan ) . ' to confirm', array( $bike, CC_Fleet_Handover::shop_name() . ' handed it to ' . self::rider_name( $loan ) . '.', 'The ride starts when ' . self::first_name( $loan ) . ' confirms in My rides. You can also close it for them in the crew app.' ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
				return 'Handed over. ' . self::first_name( $loan ) . ' gets an email to confirm on their side.';

			case 'pickup_done':
				$loan = self::pickup_loan( $job );
				if ( 'fixed' !== $job->status || ! $loan || ! current_user_can( 'manage_cc_fleet' ) ) {
					break;
				}
				return self::finish_pickup( $job, $loan, 'closed by the crew' );

			case 'cancel':
				if ( ! current_user_can( 'manage_cc_fleet' ) || in_array( $job->status, array( 'collected', 'cancelled' ), true ) ) {
					break;
				}
				if ( $job->pickup_loan ) {
					self::clear_pickup( $job, true );
				}
				self::set( $job->id, array( 'status' => 'cancelled' ), 'cancelled by the crew' );
				return 'Cancelled.';
		}
		return new WP_Error( 'cc_shop', 'That doesn’t apply to this job right now.' );
	}

	/** Closes a fixed job: the task is done, the bike goes back in service unless other tasks are open. */
	private static function close_job( $job, $log ) {
		self::set( $job->id, array( 'status' => 'collected' ), $log );
		CC_Fleet_Records::save( 'maintenance', array( 'status' => 'completed', 'work_date' => CC_Fleet_Settings::today() ), $job->maint_id );
		CC_Fleet_Records::sync_bike_state( $job->maint_id );
		if ( $job->case_id ) {
			$c = CC_Fleet_Handover::get_case( $job->case_id );
			if ( $c && $c->liable && (float) $c->amount <= 0 ) {
				CC_Fleet_Handover::set_case( $c->id, array( 'amount' => (float) $job->final_amount ), 'amount from the shop invoice' );
			}
		}
		CC_Fleet_Handover::sync_done();
	}

	/* =========================================================
	 * Collected at the shop: the next rider takes the bike straight from the workshop
	 *
	 * The crew sets it on the job ("pickup"). From then on the rider's pick-up is the shop. When the
	 * job is fixed the rider is told it is ready. The handover takes two clicks: "Handed over" by the
	 * shop and "I've collected the bike" by the rider in My rides, in either order. Both together
	 * close the job and start the loan. The crew can close it for either side, or take it back
	 * ("pickup_off": the crew collects after all).
	 * ========================================================= */

	/** The loan whose rider collects this job's bike at the shop: still confirmed, same bike. Else null. */
	public static function pickup_loan( $job ) {
		if ( ! $job || empty( $job->pickup_loan ) ) {
			return null;
		}
		$l = CC_Fleet_Loans::get( (int) $job->pickup_loan );
		return $l && 'approved' === $l->status && (int) $l->bike_id === (int) $job->bike_id ? $l : null;
	}

	/** The next confirmed loan on this bike: the rider who could collect it at the shop. */
	public static function next_loan_for( $bike_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . CC_Fleet_Loans::table() . " WHERE bike_id = %d AND status = 'approved' AND end_date >= %s ORDER BY start_date ASC LIMIT 1", $bike_id, CC_Fleet_Settings::today() ) );
	}

	/** The open job a loan's rider collects at the shop, if any. */
	public static function job_for_loan( $loan_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE pickup_loan = %d AND status NOT IN ('collected','cancelled') ORDER BY id DESC LIMIT 1", $loan_id ) );
	}

	private static function rider_name( $loan ) {
		$r = $loan ? CC_Fleet_Riders::get( $loan->rider_id ) : null;
		return $r && $r->name ? (string) $r->name : 'the rider';
	}

	private static function first_name( $loan ) {
		return strtok( self::rider_name( $loan ), ' ' ) ?: 'the rider';
	}

	private static function me_url( $loan ) {
		return class_exists( 'CC_Fleet_Me' ) ? CC_Fleet_Me::page_url() . '#loan-' . (int) $loan->id : home_url( '/' );
	}

	/** "Woodstock Cycleworks, 12 Some Road" / phone / opening hours, as the rider's pick-up. */
	private static function shop_pickup() {
		$name = CC_Fleet_Handover::shop_name();
		$addr = trim( (string) CC_Fleet_Settings::get( 'shop_address' ) );
		return array(
			'pickup_mode'    => 'address',
			'pickup_place'   => $name . ( $addr ? ', ' . $addr : '' ),
			'pickup_contact' => trim( (string) CC_Fleet_Settings::get( 'shop_phone' ) ),
			'pickup_time'    => trim( (string) CC_Fleet_Settings::get( 'shop_hours' ) ),
		);
	}

	private static function shop_where() {
		$p = self::shop_pickup();
		return implode( ' · ', array_filter( array( $p['pickup_place'], $p['pickup_contact'], $p['pickup_time'] ) ) );
	}

	private static function tell_rider_ready( $job, $loan ) {
		$r = CC_Fleet_Riders::get( $loan->rider_id );
		if ( ! $r || ! $r->email ) {
			return false;
		}
		$bike = CC_Fleet_Bikes::label( $job->bike_id );
		return CC_Fleet_Emails::rider_note( $loan, $r, 'Ready to collect: ' . $bike, 'Your bike is ready at ' . CC_Fleet_Handover::shop_name(), array(
			$bike . ' is ready for you. Collect it here: ' . self::shop_where() . '.',
			'When you have the bike, confirm it in My rides. The shop confirms on their side too, and that starts your ride.',
			'Your booking starts on ' . wp_date( 'D j M', strtotime( $loan->start_date . ' 12:00:00' ) ) . '. Give the bike a quick check before you roll.',
		), array( array( 'Open My rides', self::me_url( $loan ) ) ) );
	}

	/** The crew: the next confirmed rider collects this bike at the shop. */
	private static function set_pickup( $job ) {
		global $wpdb;
		$bike = CC_Fleet_Bikes::label( $job->bike_id );
		$loan = self::next_loan_for( $job->bike_id );
		if ( ! $loan ) {
			return new WP_Error( 'cc_shop', 'No confirmed booking is waiting for this bike. Approve the next rider first.' );
		}
		if ( (int) $job->pickup_loan === (int) $loan->id ) {
			return self::first_name( $loan ) . ' is already set to collect it at the shop.';
		}
		$giver = ! empty( $loan->handoff_from ) ? CC_Fleet_Loans::get( (int) $loan->handoff_from ) : null;
		if ( $giver && 'out' === $giver->status ) {
			return new WP_Error( 'cc_shop', self::first_name( $giver ) . ' still has this bike and hands it straight to ' . self::first_name( $loan ) . '. Close that ride first.' );
		}
		if ( $giver ) {
			$wpdb->update( CC_Fleet_Loans::table(), array( 'handoff_from' => 0 ), array( 'id' => (int) $loan->id ) ); // The bike comes from the shop now, not from the rider before.
		}
		CC_Fleet_Loans::update( $loan->id, self::shop_pickup(), true );
		$job = self::set( $job->id, array( 'pickup_loan' => (int) $loan->id, 'handed_at' => null, 'handed_by' => 0, 'confirmed_at' => null ), 'the next rider collects at the shop: ' . self::rider_name( $loan ) );
		CC_Fleet_Install::log( 'loan', $loan->id, 'pick-up at the shop', CC_Fleet_Handover::shop_name() . ' · job #' . $job->id );
		$loan  = CC_Fleet_Loans::get( $loan->id );
		$start = wp_date( 'D j M', strtotime( $loan->start_date . ' 12:00:00' ) );
		$r     = CC_Fleet_Riders::get( $loan->rider_id );
		if ( 'fixed' === $job->status ) {
			self::tell_rider_ready( $job, $loan );
		} elseif ( $r && $r->email ) {
			CC_Fleet_Emails::rider_note( $loan, $r, 'Your pick-up: ' . CC_Fleet_Handover::shop_name(), 'You collect your bike at ' . CC_Fleet_Handover::shop_name(), array(
				$bike . ' is at the bike shop for a check before your ride. You collect it there: ' . self::shop_where() . '.',
				'We email you as soon as it is ready. Please wait for that mail before you go.',
				'When you have the bike, confirm it in My rides. The shop confirms on their side too, and that starts your ride.',
			), array( array( 'Open My rides', self::me_url( $loan ) ) ) );
		}
		self::email_shop( self::first_name( $loan ) . ' collects ' . $bike . ' from you', 'The next rider collects this bike from you', array_values( array_filter( array(
			$bike,
			'Collected by: ' . self::rider_name( $loan ) . ' · their ride starts ' . $start,
			'fixed' === $job->status ? 'The bike is ready: they have been told.' : 'They are told as soon as you mark it fixed.',
			'When they take the bike, press “Handed over” on the job. They confirm on their phone too.',
		) ) ) );
		return self::first_name( $loan ) . ' collects it at the shop. ' . ( $r && $r->email ? 'They and the shop have been emailed.' : 'The shop has been emailed; the rider has no email on file, so tell them yourself.' );
	}

	/** Takes the shop pick-up off again. $tell: email the rider and the shop that the crew collects after all. */
	private static function clear_pickup( $job, $tell ) {
		$loan = $job->pickup_loan ? CC_Fleet_Loans::get( (int) $job->pickup_loan ) : null;
		$bike = CC_Fleet_Bikes::label( $job->bike_id );
		self::set( $job->id, array( 'pickup_loan' => 0, 'handed_at' => null, 'handed_by' => 0, 'confirmed_at' => null ), 'the crew collects after all' );
		if ( $loan && 'approved' === $loan->status ) {
			$ours = self::shop_pickup();
			if ( (string) $loan->pickup_place === $ours['pickup_place'] ) {
				CC_Fleet_Loans::update( $loan->id, array( 'pickup_mode' => '', 'pickup_place' => '', 'pickup_contact' => '', 'pickup_time' => '' ), true );
			}
			CC_Fleet_Install::log( 'loan', $loan->id, 'pick-up at the shop is off', 'job #' . $job->id );
			$r = CC_Fleet_Riders::get( $loan->rider_id );
			if ( $tell && $r && $r->email ) {
				CC_Fleet_Emails::rider_note( CC_Fleet_Loans::get( $loan->id ), $r, 'Change of plan for your pick-up', 'Please don’t go to the bike shop', array(
					'We collect ' . $bike . ' from ' . CC_Fleet_Handover::shop_name() . ' ourselves after all.',
					'We’ll confirm where and when you get the bike.',
				), array( array( 'Open My rides', self::me_url( $loan ) ) ) );
			}
		}
		if ( $tell ) {
			self::email_shop( 'Change: the crew collects ' . $bike, 'The crew collects this bike after all', array( $bike, $loan ? self::rider_name( $loan ) . ' will not come to collect it.' : '', 'Please hand it to the crew only.' ) );
		}
		return 'Done. The crew collects this bike. ' . ( $tell ? 'The rider and the shop have been told.' : '' );
	}

	/** A booking that is no longer on (cancelled, declined, back on the waiting list): the crew collects, and the shop is told. */
	public static function on_loan_status( $loan_id, $status ) {
		if ( in_array( $status, array( 'approved', 'out' ), true ) ) {
			return;
		}
		$job = self::job_for_loan( (int) $loan_id );
		if ( ! $job ) {
			return;
		}
		$loan = CC_Fleet_Loans::get( (int) $loan_id );
		self::clear_pickup( $job, false );
		self::email_shop( 'Change: the crew collects ' . CC_Fleet_Bikes::label( $job->bike_id ), 'The crew collects this bike after all', array( CC_Fleet_Bikes::label( $job->bike_id ), ( $loan ? self::rider_name( $loan ) : 'The rider' ) . ' will not come to collect it: that booking is off.', 'Please hand it to the crew only.' ) );
	}

	/** The rider's click in My rides: "I've collected the bike". */
	public static function rider_confirm( $loan ) {
		$job = self::job_for_loan( $loan->id );
		if ( ! $job || ! self::pickup_loan( $job ) ) {
			return new WP_Error( 'cc_shop', 'This bike isn’t waiting for you at the shop.' );
		}
		if ( 'fixed' !== $job->status ) {
			return new WP_Error( 'cc_shop', 'The shop hasn’t marked the bike as ready yet. Please ask them, or WhatsApp the crew.' );
		}
		if ( $job->confirmed_at ) {
			return 'Thanks, you’ve already confirmed. Waiting for ' . CC_Fleet_Handover::shop_name() . ' to confirm the handover.';
		}
		$job = self::set( $job->id, array( 'confirmed_at' => current_time( 'mysql' ) ), self::rider_name( $loan ) . ' confirmed they have the bike' );
		if ( $job->handed_at ) {
			$res = self::finish_pickup( $job, $loan, 'the shop and the rider confirmed' );
			return is_wp_error( $res ) ? $res : 'Thanks! The bike is yours until ' . wp_date( 'D j M', strtotime( $loan->end_date . ' 12:00:00' ) ) . '. Enjoy the ride.';
		}
		$bike = CC_Fleet_Bikes::label( $job->bike_id );
		self::email_shop( self::first_name( $loan ) . ' says they have ' . $bike, 'Please confirm the handover', array( $bike, self::rider_name( $loan ) . ' confirmed that they collected the bike.', 'Press “Handed over” on the job to finish. Not handed over? Tell the crew right away.' ) );
		CC_Fleet_Emails::wl_crew_note( 'Rider confirmed, shop has not yet: ' . $bike, self::first_name( $loan ) . ' says they have the bike', array( $bike, self::rider_name( $loan ) . ' confirmed in My rides that they collected it at ' . CC_Fleet_Handover::shop_name() . '.', 'The shop still has to press “Handed over”. You can also close it in the crew app.' ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
		return 'Thanks! We’ve asked ' . CC_Fleet_Handover::shop_name() . ' to confirm on their side. Then your ride is on.';
	}

	/** Both sides confirmed (or the crew closed it): the job is done, the bike is in service, the loan starts. */
	private static function finish_pickup( $job, $loan, $how ) {
		$bike = CC_Fleet_Bikes::label( $job->bike_id );
		self::set( $job->id, array( 'handed_at' => $job->handed_at ?: current_time( 'mysql' ), 'confirmed_at' => $job->confirmed_at ?: current_time( 'mysql' ) ), 'collected at the shop by ' . self::rider_name( $loan ) . ' (' . $how . ')' );
		self::close_job( self::get( $job->id ), 'collected by the rider at the shop' );
		// The rider has the bike in their hands: start the loan even if another task keeps the bike flagged.
		$res = CC_Fleet_Loans::set_status( $loan->id, 'out', false, true );
		CC_Fleet_Install::log( 'loan', $loan->id, 'collected at the shop', CC_Fleet_Handover::shop_name() . ' · job #' . $job->id . ' · ' . $how );
		$open = 'active' !== CC_Fleet_Bikes::get( $job->bike_id, 'state' );
		CC_Fleet_Emails::wl_crew_note( 'Collected at the shop: ' . $bike, $bike . ' is out with ' . self::first_name( $loan ), array_values( array_filter( array(
			self::rider_name( $loan ) . ' collected it at ' . CC_Fleet_Handover::shop_name() . ' (' . $how . ').',
			is_wp_error( $res ) ? 'The loan could not be started: ' . $res->get_error_message() . ' Please start it in the crew app.' : 'The loan has started. It runs until ' . wp_date( 'D j M', strtotime( $loan->end_date . ' 12:00:00' ) ) . '.',
			$open ? 'Other tasks are still open on this bike: have a look.' : '',
		) ) ), CC_Fleet_App::url() . '#today', 'Open the crew app' );
		return 'Done: ' . $bike . ' is out with ' . self::first_name( $loan ) . '.' . ( is_wp_error( $res ) ? ' The loan could not be started: ' . $res->get_error_message() : '' );
	}

	/** What My rides shows the rider who collects at the shop. */
	public static function rider_block( $l ) {
		if ( 'approved' !== $l->status ) {
			return '';
		}
		$job = self::job_for_loan( $l->id );
		if ( ! $job || ! self::pickup_loan( $job ) ) {
			return '';
		}
		$shop = CC_Fleet_Handover::shop_name();
		if ( 'fixed' !== $job->status ) {
			return '<p class="cc-me__info">Your bike is at ' . esc_html( $shop ) . ' for a check. We email you when it is ready to collect there.</p>';
		}
		if ( $job->confirmed_at ) {
			return '<p class="cc-me__info">Thanks, you’ve confirmed. Waiting for ' . esc_html( $shop ) . ' to confirm the handover on their side.</p>';
		}
		return '<form class="cc-me__form cc-me__form--ask" data-form="collected"><p class="cc-me__ftitle">' . esc_html( $job->handed_at ? 'Confirm: you have the bike' : 'Ready to collect at ' . $shop ) . '</p>'
			. '<p class="cc-me__fnote">' . esc_html( $job->handed_at ? $shop . ' has marked it as handed over to you.' : self::shop_where() ) . '</p>'
			. '<button type="submit" class="cc-me__btn cc-me__btn--fill">I’ve collected the bike</button>'
			. '<p class="cc-me__fnote">Press it when the bike is in your hands. The shop confirms on their side too, and that starts your ride.</p></form>';
	}

	/** What the shop and the crew see about the collection on a job. The shop only gets the rider's name. */
	private static function pickup_row( $j ) {
		$crew = current_user_can( 'manage_cc_fleet' );
		$loan = self::pickup_loan( $j );
		$next = ! $loan && $crew && ! in_array( $j->status, array( 'collected', 'cancelled' ), true ) ? self::next_loan_for( $j->bike_id ) : null;
		return array(
			'pickup'     => $loan ? array(
				'loan' => (int) $loan->id, 'name' => self::rider_name( $loan ), 'first' => self::first_name( $loan ), 'start' => (string) $loan->start_date,
				'handed' => (bool) $j->handed_at, 'confirmed' => (bool) $j->confirmed_at,
			) : null,
			'pickupNext' => $next ? array( 'loan' => (int) $next->id, 'first' => self::first_name( $next ), 'start' => (string) $next->start_date ) : null,
		);
	}

	/** CC-owned spares on the bike shop's shelf. */
	public static function shop_stock() {
		return array_values( array_filter( CC_Fleet_Stock::all(), function ( $i ) {
			return CC_Fleet_Records::at_shop( $i ) > 0;
		} ) );
	}

	/** Take the CC spares the shop used off its shelf. Returns lines like "2× Brake pads (SRAM)". */
	private static function use_stock( $job, array $used ) {
		$out = array();
		foreach ( self::shop_stock() as $item ) {
			$n = min( (int) ( $used[ $item->id ] ?? 0 ), CC_Fleet_Records::at_shop( $item ) );
			if ( $n > 0 ) {
				$before = CC_Fleet_Records::stock_level( $item );
				CC_Fleet_Records::adjust_stock( $item->id, -$n, 'used by ' . CC_Fleet_Handover::shop_name() . ' on ' . CC_Fleet_Bikes::label( $job->bike_id ) . ' (job #' . $job->id . ')', 'shop' );
				CC_Fleet_Install::log( 'bike', $job->bike_id, 'stock used', $n . '× ' . $item->name . ' · by ' . CC_Fleet_Handover::shop_name() );
				CC_Fleet_Stock::warn_if_low( $before, CC_Fleet_Records::get( 'stock', $item->id ) );
				$out[] = $n . '× ' . $item->name;
			}
		}
		return $out;
	}

	/** The shop's invoice becomes an expense (unpaid), with the file and who pays it back. */
	private static function expense( $job, $amount, $invoice, $note, $file, $off = 0 ) {
		if ( ! class_exists( 'CC_Fleet_Expenses' ) ) {
			return 0;
		}
		$case = $job->case_id ? CC_Fleet_Handover::get_case( $job->case_id ) : null;
		$rider = $job->rider_pays && $case ? CC_Fleet_Riders::get( $case->rider_id ) : null;
		$id   = CC_Fleet_Expenses::save( array(
			'exp_date' => CC_Fleet_Settings::today(), 'supplier' => CC_Fleet_Handover::shop_name(), 'invoice_no' => $invoice,
			'description' => CC_Fleet_Bikes::label( $job->bike_id ) . ': ' . $note . ( $off > 0 ? "\nInvoice R " . number_format( $amount, 2 ) . ', less R ' . number_format( $off, 2 ) . ' the shop holds from selling our stock.' : '' ), 'category' => 'repair', 'bikes' => array( $job->bike_id ),
			// What we still have to pay: the invoice less the sales the shop keeps. Fully covered by sales = nothing left to pay.
			'amount' => (string) round( $amount - $off, 2 ), 'status' => $amount - $off > 0 ? 'unpaid' : 'paid',
			'recover_amount' => $rider ? (string) $amount : '0', 'recover_from' => $rider ? $rider->name : '',
		) );
		if ( ! is_wp_error( $id ) && $file && ! empty( $file['tmp_name'] ) ) {
			$r = CC_Fleet_Expenses::attach( $id, $file['tmp_name'], $file['name'] );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
		}
		return $id;
	}

	public static function shop_emails() {
		$out = array();
		foreach ( get_users( array( 'role' => self::ROLE ) ) as $u ) {
			$out[] = $u->user_email;
		}
		return $out;
	}

	private static function email_shop( $subject, $headline, array $lines ) {
		$to = self::shop_emails();
		if ( ! $to ) {
			return false;
		}
		return CC_Fleet_Emails::send_now( $to, $subject, CC_Fleet_Emails::msg_wl_crew_note( array( 'headline' => $headline, 'lines' => array_values( $lines ), 'link' => self::url(), 'label' => 'Open the job list' ) ) + array( 'kicker' => 'Community Connect · bike shop' ), array( 'type' => 'shop' ) );
	}

	/**
	 * The riders the shop may contact about a job: who had the bike (and, between two riders, who got
	 * it next), so they can ask what happened. Shared under the sharing agreement (version 2026-12b).
	 */
	public static function riders( $j ) {
		global $wpdb;
		$loans = array();
		$c     = $j->case_id ? CC_Fleet_Handover::get_case( $j->case_id ) : null;
		if ( $c ) {
			$loans[] = array( $c->loan_id, 'workshop' === $c->kind && ! $c->next_loan_id ? 'Reported it' : 'Had the bike' );
			if ( $c->next_loan_id ) {
				$loans[] = array( $c->next_loan_id, 'Got it next' );
			}
		} elseif ( $j->loan_id ) {
			$loans[] = array( $j->loan_id, 'Had the bike' );
		} else {
			$last = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . CC_Fleet_Loans::table() . " WHERE bike_id = %d AND status IN ('returned','out') AND start_date <= %s ORDER BY end_date DESC LIMIT 1", $j->bike_id, substr( $j->created_at, 0, 10 ) ) );
			if ( $last ) {
				$loans[] = array( (int) $last, 'Rode it last' );
			}
		}
		$out = array();
		foreach ( $loans as $x ) {
			$l = CC_Fleet_Loans::get( (int) $x[0] );
			$r = $l ? CC_Fleet_Riders::get( $l->rider_id ) : null;
			if ( ! $r ) {
				continue;
			}
			$wa    = preg_replace( '/\D+/', '', (string) ( $r->whatsapp ?: $r->phone ) );
			$wa    = 0 === strpos( $wa, '0' ) ? '27' . substr( $wa, 1 ) : $wa;
			$out[] = array(
				'role'  => $x[1],
				'name'  => (string) $r->name,
				'phone' => (string) ( $r->whatsapp ?: $r->phone ),
				'wa'    => $wa ? 'https://wa.me/' . $wa : '',
				'email' => (string) $r->email,
				'dates' => CC_Fleet_Emails::nice_date( $l->start_date ) . ' – ' . CC_Fleet_Emails::nice_date( $l->end_date ),
			);
		}
		return $out;
	}

	/** One job as the shop and the crew see it. */
	public static function row( $j ) {
		$photos = array();
		if ( $j->case_id ) {
			$c = CC_Fleet_Handover::get_case( $j->case_id );
			foreach ( array( $c ? $c->loan_id : 0, $c ? $c->next_loan_id : 0 ) as $lid ) {
				foreach ( $lid ? CC_Fleet_Handover::checks_for( $lid ) : array() as $ch ) {
					foreach ( $ch->photos as $p ) {
						$photos[] = CC_Fleet_Handover::photo_url( $p );
					}
				}
			}
		}
		$ws = class_exists( 'CC_Fleet_Parts' ) ? CC_Fleet_Parts::on_bike( $j->bike_id, 'wheelset' ) : null;
		$ty = $ws ? CC_Fleet_Parts::tyres_on( $ws->id ) : null;
		$ph = CC_Fleet_Bikes::photo_ids( $j->bike_id );
		$e  = $j->expense_id && class_exists( 'CC_Fleet_Expenses' ) ? CC_Fleet_Expenses::get( $j->expense_id ) : null;
		$nd = self::needed_for( $j->bike_id );
		return array(
			'id'       => (int) $j->id,
			'status'   => $j->status,
			'step'     => self::STEPS[ $j->status ] ?? $j->status,
			'bike'     => (int) $j->bike_id,
			'cc'       => (string) CC_Fleet_Bikes::get( $j->bike_id, 'cc_id' ),
			'model'    => trim( CC_Fleet_Bikes::get( $j->bike_id, 'model' ) . ' ' . CC_Fleet_Bikes::get( $j->bike_id, 'size' ) ),
			'img'      => $ph ? (string) wp_get_attachment_image_url( $ph[0], 'medium' ) : '',
			'wheels'   => $ws ? trim( $ws->code . ' ' . $ws->name ) : '',
			'tyres'    => $ty ? trim( $ty->code . ' ' . $ty->name . ' ' . $ty->size ) : '',
			'problem'  => (string) $j->problem,
			'needed'   => array( 'date' => $nd['date'], 'days' => $nd['days'], 'when' => $nd['when'], 'note' => (string) ( $j->needed_note ?? '' ) ),
			'ready'    => CC_Fleet_Bikes::back_date( $j->bike_id ),
			'readyLate'=> (bool) ( CC_Fleet_Bikes::back_date( $j->bike_id ) && $nd['date'] && CC_Fleet_Bikes::back_date( $j->bike_id ) > $nd['date'] ),
			'riders'   => self::riders( $j ),
			'photos'   => $photos,
			'quote'    => (float) $j->quote_amount,
			'quoteNote'=> (string) $j->quote_note,
			'final'    => (float) $j->final_amount,
			'salesOff' => (float) ( $j->sales_off ?? 0 ),
			'work'     => (string) $j->work_note,
			'used'     => $j->used_stock ? (array) json_decode( $j->used_stock, true ) : array(),
			'invoice'  => (string) $j->invoice_no,
			'due'      => ! empty( $j->invoice_due ), // Finished without the invoice: the shop still has to add it.
			'file'     => $e && $e->file && current_user_can( 'manage_cc_fleet' ) ? CC_Fleet_Expenses::file_url( $e ) : '',
			'since'    => mysql2date( 'j M', $j->created_at ),
			'updated'  => mysql2date( 'j M H:i', $j->updated_at ),
		) + self::pickup_row( $j );
	}

	/* =========================================================
	 * The page and its REST
	 * ========================================================= */

	public static function rewrite() {
		add_rewrite_rule( '^' . self::SLUG . '/?$', 'index.php?cc_fleet_shop=1', 'top' );
	}

	public static function page() {
		$q = get_query_var( 'cc_fleet_shop' ) ?: ( isset( $_GET['cc_fleet_shop'] ) ? '1' : '' ); // phpcs:ignore
		if ( ! $q ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( isset( $_GET['join'] ) ) { // phpcs:ignore
			self::join_page( sanitize_text_field( wp_unslash( $_GET['join'] ) ) ); // phpcs:ignore
			exit;
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( self::url() ) );
			exit;
		}
		if ( ! current_user_can( self::CAP ) ) {
			status_header( 403 );
			CC_Fleet_App::shell_public( '<div class="cx-blank"><h1>Workshop</h1><p>This page is for our bike shop.</p></div>', '', array() );
			exit;
		}
		$gate = self::two_step_gate();
		if ( $gate ) {
			CC_Fleet_App::shell_public( $gate, '', array() );
			exit;
		}
		$u = wp_get_current_user();
		CC_Fleet_App::shell_public( '<div id="cx-app"><p class="cx-loading">Loading…</p></div>', 'shop.js', array(
			'rest'    => esc_url_raw( rest_url( CC_Fleet_REST::NS . '/shop/' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'me'      => $u->display_name,
			'shop'    => CC_Fleet_Handover::shop_name(),
			'limit'   => self::limit(),
			'crew'    => current_user_can( 'manage_cc_fleet' ),
			'crewUrl' => CC_Fleet_App::url(),
			'logo'    => CC_FLEET_URL . 'assets/app/logo.svg?v=' . CC_FLEET_VERSION,
			'profile' => admin_url( 'profile.php' ),
			'logout'  => wp_logout_url( self::url() ),
		), 'CC Workshop' );
		exit;
	}

	public static function routes() {
		$ns   = CC_Fleet_REST::NS;
		$perm = function () {
			return current_user_can( self::CAP ) && ! self::two_step_missing( wp_get_current_user() );
		};
		register_rest_route( $ns, '/shop/state', array( 'methods' => 'GET', 'permission_callback' => $perm, 'callback' => array( __CLASS__, 'api_state' ) ) );
		register_rest_route( $ns, '/shop/action', array( 'methods' => 'POST', 'permission_callback' => $perm, 'callback' => array( __CLASS__, 'api_action' ) ) );
		// The rider in My rides (checked inside: their own loan, by the My rides cookie).
		register_rest_route( $ns, '/me/loans/(?P<id>\d+)/collected', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'api_me_collected' ) ) );
	}

	public static function api_me_collected( WP_REST_Request $req ) {
		$r = class_exists( 'CC_Fleet_Me' ) ? CC_Fleet_Me::current() : null;
		if ( ! $r ) {
			return new WP_Error( 'cc_signed_out', 'Open the link from your email again.', array( 'status' => 401 ) );
		}
		$l = CC_Fleet_Loans::get( (int) $req['id'] );
		if ( ! $l || (int) $l->rider_id !== (int) $r->id ) {
			return new WP_Error( 'cc_not_found', 'That booking isn’t yours.', array( 'status' => 404 ) );
		}
		$res = self::rider_confirm( $l );
		if ( is_wp_error( $res ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => $res->get_error_message() ), 400 );
		}
		$out = new WP_REST_Response( array( 'ok' => true, 'message' => $res, 'reload' => true ) );
		$out->header( 'Cache-Control', 'private, no-store' );
		return $out;
	}

	public static function api_state() {
		self::needed_map( true );
		$jobs = array_map( array( __CLASS__, 'row' ), self::open_jobs() );
		$stock = array_map( array( 'CC_Fleet_Stock', 'shop_row' ), self::shop_stock() );
		return rest_ensure_response( array( 'today' => CC_Fleet_Settings::today(), 'jobs' => $jobs, 'limit' => self::limit(), 'stock' => $stock, 'sales' => CC_Fleet_Stock::sales_state(), 'cal' => self::calendar( $jobs ) ) );
	}

	public static function api_action( WP_REST_Request $req ) {
		$files = $req->get_file_params();
		if ( 'sold' === sanitize_key( (string) $req->get_param( 'do' ) ) ) {
			// Not a job: the shop sold something from our stock on its shelf.
			$res = CC_Fleet_Stock::sell( (int) $req->get_param( 'item' ), (int) $req->get_param( 'qty' ), $req->get_param( 'price' ), (string) $req->get_param( 'note' ) );
			return is_wp_error( $res ) ? new WP_REST_Response( array( 'ok' => false, 'msg' => $res->get_error_message() ), 400 ) : new WP_REST_Response( array( 'ok' => true, 'msg' => $res ) );
		}
		$res   = self::act( self::get( (int) $req->get_param( 'id' ) ), sanitize_key( (string) $req->get_param( 'do' ) ), array(
			'amount' => $req->get_param( 'amount' ), 'note' => $req->get_param( 'note' ), 'invoice' => $req->get_param( 'invoice' ), 'none' => $req->get_param( 'none' ), 'file' => $files['file'] ?? null,
			'used'   => (array) $req->get_param( 'used' ), 'date' => $req->get_param( 'date' ), 'sales_off' => $req->get_param( 'sales_off' ),
		) );
		if ( is_wp_error( $res ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'msg' => $res->get_error_message() ), 400 );
		}
		return new WP_REST_Response( array( 'ok' => true, 'msg' => $res ) );
	}

	/* =========================================================
	 * Logins: welcome email for the shop, two-step for crew + shop
	 * ========================================================= */

	public static function keep_shop_out_of_admin() {
		$u = wp_get_current_user();
		if ( ! $u->exists() || ! self::is_shop( $u ) || wp_doing_ajax() ) {
			return;
		}
		global $pagenow;
		if ( in_array( $pagenow, array( 'profile.php', 'admin-post.php', 'admin-ajax.php' ), true ) ) {
			return;
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	public static function row_action( $actions, $user ) {
		if ( current_user_can( 'create_users' ) && self::is_shop( $user ) ) {
			$sent = get_user_meta( $user->ID, 'cc_crew_invited', true );
			$actions['cc_shop_invite'] = '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cc_fleet_shop_invite&user=' . $user->ID ), 'cc_fleet_shop_invite_' . $user->ID ) ) . '">' . esc_html( $sent ? 'Send welcome email again (last ' . mysql2date( 'j M', $sent ) . ')' : 'Send welcome email' ) . '</a>';
		}
		return $actions;
	}

	/**
	 * The shop's welcome email. $with_key: include a set-password button (a new key replaces any earlier one,
	 * so the join page leaves it out: it has just sent the person to the set-password screen itself).
	 */
	public static function welcome_email( WP_User $user, $with_key = true ) {
		$buttons = array( array( 'Open the job list', self::url(), ! $with_key ) );
		$step_1  = 'Log in: you land on your job list.';
		$small   = 'If you haven’t set a password yet, use “Lost your password?” on the login page.';
		if ( $with_key ) {
			$key = get_password_reset_key( $user );
			if ( is_wp_error( $key ) ) {
				return false;
			}
			$set     = network_site_url( 'wp-login.php?action=rp&key=' . $key . '&login=' . rawurlencode( $user->user_login ), 'login' );
			$buttons = array( array( 'Set my password', $set, true ), array( 'Open the job list', self::url(), false ) );
			$step_1  = 'Tap “Set my password” and choose a strong password, then log in: you land on your job list.';
			$small   = 'The set-password link works for 24 hours. After that, use “Lost your password?” on the login page.';
		}
		$sent = CC_Fleet_Emails::send_now( $user->user_email, $with_key ? 'Your Community Connect workshop login' : 'Your Community Connect workshop login is ready', array(
			'kicker' => 'Bike shop · welcome', 'headline' => 'Welcome, ' . ( get_user_meta( $user->ID, 'cc_shop_joined', true ) ? $user->display_name : strtok( $user->display_name, ' ' ) ) . '.', 'subline' => 'Your Community Connect workshop login is ready.',
			'preheader' => 'Your login and where to find our bikes’ jobs',
			'blocks' => array(
				array( 'p', 'When one of our bikes needs you, it shows up in your job list: what’s wrong, photos from the riders, who rode it (with their WhatsApp, so you can ask what happened), the wheels and tyres on it, and when we need it next. You mark it received, send a quote (up to R ' . number_format( self::limit(), 0 ) . ' is approved straight away), and mark it fixed with the invoice. We get a message when it’s ready to collect.' ),
				array( 'details', 'Your login', array( array( 'Username', $user->user_login ), array( 'Job list', preg_replace( '#^https?://#', '', self::url() ) ) ) ),
				array( 'steps', 'Getting started', array( $step_1, class_exists( 'Two_Factor_Core' ) ? 'Set up the two-step login (an authenticator app on your phone) when it asks.' : 'Keep your password to yourself; each person at the shop can have their own login.' ) ),
				array( 'buttons', $buttons ),
				array( 'small', $small ),
			),
			'footer' => 'crew',
		), array( 'type' => 'shop_welcome' ) );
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
		check_admin_referer( 'cc_fleet_shop_invite_' . $id );
		$user = get_userdata( $id );
		$ok   = $user && self::is_shop( $user ) ? self::welcome_email( $user ) : new WP_Error( 'cc', 'Not a bike shop account.' );
		if ( false === $ok ) {
			$ok = new WP_Error( 'cc_mail', 'The email didn’t go out. Check WP Mail SMTP.' );
		}
		set_transient( 'cc_fleet_crew_notice_' . get_current_user_id(), is_wp_error( $ok ) ? array( 'error', $ok->get_error_message() ) : array( 'success', 'Welcome email sent to ' . $user->user_email . '.' ), 60 );
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'users.php' ) );
		exit;
	}

	/* =========================================================
	 * The shop's login link: one link, one login. Opening it asks for an email address, makes the
	 * "Bike shop" user and sends the person straight to the set-password screen.
	 * ========================================================= */

	const INVITES = 'cc_fleet_shop_invites';

	/** Pending links, keyed by the sha256 of the token (the token itself is never stored). */
	private static function invites() {
		$all = get_option( self::INVITES, array() );
		$all = is_array( $all ) ? $all : array();
		foreach ( $all as $h => $i ) {
			if ( empty( $i['exp'] ) || $i['exp'] < time() ) {
				unset( $all[ $h ] );
			}
		}
		return $all;
	}

	public static function make_link( $name ) {
		$token = bin2hex( random_bytes( 16 ) );
		$all   = self::invites();
		$all[ hash( 'sha256', $token ) ] = array( 'name' => $name, 'exp' => time() + 14 * DAY_IN_SECONDS, 'by' => get_current_user_id() );
		update_option( self::INVITES, $all, false );
		return add_query_arg( 'join', $token, self::url() );
	}

	private static function find_invite( $token ) {
		$all = self::invites();
		$h   = hash( 'sha256', (string) $token );
		return $token && isset( $all[ $h ] ) ? array( $h, $all[ $h ] ) : null;
	}

	private static function join_shell( $inner ) {
		CC_Fleet_App::shell_public( '<div class="cx-blank">' . $inner . '</div>', '', array(), 'CC Workshop' );
	}

	public static function join_page( $token ) {
		$u = wp_get_current_user();
		if ( $u->exists() ) {
			if ( self::is_shop( $u ) ) {
				wp_safe_redirect( self::url() );
				exit;
			}
			self::join_shell( '<p class="m">[Already logged in]</p><h1>Hold on.</h1><p>You are logged in here as ' . esc_html( $u->display_name ) . '. Open this link in a private window (or log out first), so the bike shop gets its own login.</p>' );
			return;
		}
		// A little brake on guessing.
		$ip    = md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore
		$tries = (int) get_transient( 'cc_shop_join_' . $ip );
		$inv   = $tries < 12 ? self::find_invite( $token ) : null;
		if ( ! $inv ) {
			set_transient( 'cc_shop_join_' . $ip, $tries + 1, HOUR_IN_SECONDS );
			status_header( 404 );
			self::join_shell( '<p class="m">[Link not working]</p><h1>This link has been used or has expired.</h1><p>Ask Community Connect for a new one. If you already made your login, <a href="' . esc_url( wp_login_url( self::url() ) ) . '">log in here</a>.</p>' );
			return;
		}
		$name  = $inv[1]['name'];
		$error = '';
		$email = '';
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) { // phpcs:ignore
			$email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ); // phpcs:ignore
			$given = trim( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) ); // phpcs:ignore
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_n'] ?? '' ) ), 'cc_shop_join' ) ) { // phpcs:ignore
				$error = 'That page timed out. Please try again.';
			} elseif ( ! is_email( $email ) ) {
				$error = 'Please enter an email address we can reach you on.';
			} elseif ( email_exists( $email ) ) {
				$error = 'That email address already has a login. Use “Lost your password?” on the <a href="' . esc_url( wp_login_url( self::url() ) ) . '">login page</a>, or try another address.';
			} else {
				$name = '' !== $given ? $given : $name;
				$user = self::create_shop_user( $name, $email );
				if ( is_wp_error( $user ) ) {
					$error = esc_html( $user->get_error_message() );
				} else {
					$all = self::invites();
					unset( $all[ $inv[0] ] );
					update_option( self::INVITES, $all, false );
					self::welcome_email( $user, false );
					self::tell_crew( $user );
					$key = get_password_reset_key( $user );
					wp_safe_redirect( is_wp_error( $key ) ? wp_login_url( self::url() ) : network_site_url( 'wp-login.php?action=rp&key=' . $key . '&login=' . rawurlencode( $user->user_login ), 'login' ) );
					exit;
				}
			}
		}
		self::join_shell(
			'<p class="m">[Community Connect · bike shop]</p><h1>Your workshop login.</h1>'
			. '<p>Welcome. This makes the login for <b>' . esc_html( $name ) . '</b>: you see the bikes that need you, send quotes and mark jobs fixed. Nothing else on the site. It takes a minute: your email address, then a password of your choice.</p>'
			. ( $error ? '<p class="note">' . $error . '</p>' : '' )
			. '<form method="post" action="' . esc_url( add_query_arg( 'join', $token, self::url() ) ) . '">'
			. '<input type="hidden" name="_n" value="' . esc_attr( wp_create_nonce( 'cc_shop_join' ) ) . '">'
			. '<label class="m" for="cj-name">Name on the login</label><input type="text" id="cj-name" name="name" value="' . esc_attr( $name ) . '" autocomplete="organization" required>'
			. '<label class="m" for="cj-email">Email address</label><input type="email" id="cj-email" name="email" value="' . esc_attr( $email ) . '" autocomplete="email" inputmode="email" required>'
			. '<p style="margin-top:16px"><button class="b1" type="submit">Create our login</button></p></form>'
			. '<p class="mute">Job emails (a bike is on its way, a quote was approved) go to this address. Each person at the shop can have their own login: just ask us for another link.</p>'
		);
	}

	/** A user whose only right is the workshop: the "Bike shop" role (read + cc_workshop), nothing else. */
	private static function create_shop_user( $name, $email ) {
		$base  = sanitize_user( strtolower( preg_replace( '/[^a-z0-9]+/i', '', $name ) ), true ) ?: 'bikeshop';
		$login = $base;
		for ( $i = 2; username_exists( $login ); $i++ ) {
			$login = $base . $i;
		}
		$id = wp_insert_user( array(
			'user_login'   => $login,
			'user_email'   => $email,
			'user_pass'    => wp_generate_password( 32 ),
			'display_name' => $name,
			'nickname'     => $name,
			'first_name'   => $name,
			'role'         => self::ROLE,
		) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_user_meta( $id, 'cc_shop_joined', current_time( 'mysql' ) );
		CC_Fleet_Install::log( 'user', $id, 'bike shop login made from link', $email );
		return get_userdata( $id );
	}

	private static function tell_crew( WP_User $user ) {
		CC_Fleet_Emails::wl_crew_note(
			$user->display_name . ' made their workshop login',
			$user->display_name . ' now has a login',
			array( 'They opened the link and set up the account with ' . $user->user_email . '. Job emails go to that address.', 'Username: ' . $user->user_login ),
			admin_url( 'users.php?s=' . rawurlencode( $user->user_login ) ),
			'See the user'
		);
	}

	public static function link_box() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'users' !== $screen->id || ! current_user_can( 'create_users' ) ) {
			return;
		}
		$fresh   = get_transient( 'cc_fleet_shop_link_' . get_current_user_id() );
		$pending = count( self::invites() );
		echo '<div class="notice notice-info" style="padding:12px 16px"><p style="margin-top:0"><strong>Bike shop login link.</strong> Make a link, send it to the shop, and they create their own “Bike shop” login (workshop only, nothing else). Each link works once and for 14 days.</p>';
		if ( $fresh ) {
			delete_transient( 'cc_fleet_shop_link_' . get_current_user_id() );
			echo '<p><input type="text" readonly id="cc-shop-link" class="large-text" style="max-width:640px" value="' . esc_attr( $fresh ) . '" onfocus="this.select()"> <button type="button" class="button" onclick="var i=document.getElementById(\'cc-shop-link\');i.select();navigator.clipboard&&navigator.clipboard.writeText(i.value);this.textContent=\'Copied\'">Copy</button></p><p class="description">Shown once. Anyone with this link can make the shop login, so send it only to the shop.</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">';
		wp_nonce_field( 'cc_fleet_shop_link' );
		echo '<input type="hidden" name="action" value="cc_fleet_shop_link"><label>Name on the login <input type="text" name="name" value="Woodstock Cycle Works" class="regular-text"></label> <button class="button button-primary">Make a link</button>';
		if ( $pending ) {
			echo ' <a class="button-link button-link-delete" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=cc_fleet_shop_link_revoke' ), 'cc_fleet_shop_link_revoke' ) ) . '">Cancel the ' . (int) $pending . ' unused link' . ( 1 === $pending ? '' : 's' ) . '</a>';
		}
		echo '</form></div>';
	}

	public static function handle_link() {
		if ( ! current_user_can( 'create_users' ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		check_admin_referer( 'cc_fleet_shop_link' );
		$name = trim( sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ) ); // phpcs:ignore
		set_transient( 'cc_fleet_shop_link_' . get_current_user_id(), self::make_link( '' !== $name ? $name : 'Woodstock Cycle Works' ), 10 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'users.php' ) );
		exit;
	}

	public static function handle_link_revoke() {
		if ( ! current_user_can( 'create_users' ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		check_admin_referer( 'cc_fleet_shop_link_revoke' );
		delete_option( self::INVITES );
		wp_safe_redirect( admin_url( 'users.php' ) );
		exit;
	}

	/** Crew and the bike shop must use a second step when the Two Factor plugin is installed. */
	public static function needs_two_step( WP_User $u ) {
		return $u->has_cap( 'manage_cc_fleet' ) || $u->has_cap( self::CAP );
	}

	public static function two_step_missing( $u ) {
		if ( ! class_exists( 'Two_Factor_Core' ) || ! CC_Fleet_Settings::get( 'require_two_step' ) || ! ( $u instanceof WP_User ) || ! $u->exists() || ! self::needs_two_step( $u ) ) {
			return false;
		}
		return ! Two_Factor_Core::is_user_using_two_factor( $u->ID );
	}

	/** The page shown instead of the app until a second step is set up. */
	public static function two_step_gate() {
		if ( ! self::two_step_missing( wp_get_current_user() ) ) {
			return '';
		}
		return '<div class="cx-blank"><p class="m">[One more step]</p><h1>Two-step login</h1><p>To keep riders’ details safe, the crew and our bike shop log in with a password <b>and</b> a code from your phone. It takes a minute.</p>'
			. '<ol><li>Install an authenticator app (Google Authenticator, Microsoft Authenticator, 1Password…).</li><li>Open your profile, find “Two-Factor Options”, tick <b>Authenticator App</b> and scan the QR code.</li><li>Save, then come back here.</li></ol>'
			. '<p><a class="b1" href="' . esc_url( admin_url( 'profile.php#two-factor-options' ) ) . '">Set it up on my profile</a></p><p class="mute">Also tick “Backup codes” and keep them somewhere safe, in case you lose your phone.</p></div>';
	}

	public static function two_step_notice() {
		$u = wp_get_current_user();
		if ( self::two_step_missing( $u ) ) {
			echo '<div class="notice notice-warning"><p><strong>Set up your two-step login.</strong> The crew app and the workshop stay locked until you do: <a href="' . esc_url( admin_url( 'profile.php#two-factor-options' ) ) . '">Two-Factor Options on your profile</a> → Authenticator App.</p></div>';
		}
	}
}
