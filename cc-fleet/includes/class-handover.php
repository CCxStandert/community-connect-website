<?php
/**
 * Handovers v2: checks, flags, repairs and settlements.
 *
 * 1 Rider to rider: both riders do the five checks (+ up to 5 photos each) in My rides.
 *   All yes → the loans swap by themselves. Clean/chain No (bike rideable) → the swap goes ahead,
 *   the rider handing over gets a bad rating + flag and may accept to pay for the wash & re-wax.
 *   Brakes/headset/bearings No → no swap: the rider handing over fixes it at own cost (and reports
 *   who fixed it and how) or drops it at the bike shop. They disagree → the crew decides.
 *   Same fault again after an own fix → the bike shop, and that rider pays the bill.
 * 2 Rider to crew: the crew app's return check (class-app.php); clean/chain No → rating + flag.
 * 3 Rider to workshop: "Something's off" in My rides → a workshop request the crew approves.
 *
 * Cases (table cc_fleet_cases) carry the decisions; checks (cc_fleet_checks) the answers and photos.
 * Settlements are paid by card / Instant EFT through Yoco (a WooCommerce order the rider pays online).
 *
 * @package cc-fleet
 */

defined( 'ABSPATH' ) || exit;

class CC_Fleet_Handover {

	const ITEMS      = array( 'clean' => 'Clean', 'chain' => 'Chain waxed', 'brakes' => 'Brakes ok', 'headset' => 'Headset ok', 'bearings' => 'Bearings ok' );
	const MECHANICAL = array( 'brakes', 'headset', 'bearings' );
	const LOOKS      = array( 'clean', 'chain' );
	const MAX_PHOTOS = 5;
	const OPEN_DAYS  = 3; // The hand-over / receive check opens this many days before the swap.

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_order_status' ), 10, 3 );
	}

	/* =========================================================
	 * Tables
	 * ========================================================= */

	public static function checks_table() {
		return CC_Fleet_Install::table( 'checks' );
	}

	public static function cases_table() {
		return CC_Fleet_Install::table( 'cases' );
	}

	public static function create_tables( $c ) {
		$checks = self::checks_table();
		$cases  = self::cases_table();
		dbDelta( "CREATE TABLE $checks (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			loan_id bigint(20) unsigned NOT NULL DEFAULT 0,
			bike_id bigint(20) unsigned NOT NULL DEFAULT 0,
			rider_id bigint(20) unsigned NOT NULL DEFAULT 0,
			role varchar(10) NOT NULL DEFAULT '',
			round tinyint(3) unsigned NOT NULL DEFAULT 1,
			answers text NULL,
			note text NULL,
			photos text NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY loan (loan_id),
			KEY bike (bike_id)
		) $c;" );
		dbDelta( "CREATE TABLE $cases (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(12) NOT NULL DEFAULT '',
			status varchar(16) NOT NULL DEFAULT '',
			bike_id bigint(20) unsigned NOT NULL DEFAULT 0,
			loan_id bigint(20) unsigned NOT NULL DEFAULT 0,
			rider_id bigint(20) unsigned NOT NULL DEFAULT 0,
			next_loan_id bigint(20) unsigned NOT NULL DEFAULT 0,
			items varchar(190) NOT NULL DEFAULT '',
			note text NULL,
			fix_who varchar(190) NOT NULL DEFAULT '',
			fix_how text NULL,
			crew_note text NULL,
			liable tinyint(1) NOT NULL DEFAULT 0,
			amount decimal(10,2) NOT NULL DEFAULT 0,
			pay_status varchar(10) NOT NULL DEFAULT '',
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			maint_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY loan (loan_id),
			KEY bike (bike_id),
			KEY status (status)
		) $c;" );
	}

	/* =========================================================
	 * Small helpers
	 * ========================================================= */

	public static function shop_name() {
		return (string) ( CC_Fleet_Settings::get( 'shop_name' ) ?: 'Woodstock Cycleworks' );
	}

	public static function items_label( $items ) {
		$items = is_array( $items ) ? $items : array_filter( explode( ',', (string) $items ) );
		return implode( ', ', array_map( function ( $k ) {
			return strtolower( preg_replace( '/ ok$/', '', self::ITEMS[ $k ] ?? $k ) );
		}, $items ) );
	}

	private static function now() {
		return current_time( 'mysql' );
	}

	private static function first( $name ) {
		return trim( strtok( (string) $name, ' ' ) ) ?: 'the rider';
	}

	private static function rider_name( $id ) {
		$r = $id ? CC_Fleet_Riders::get( $id ) : null;
		return $r ? $r->name : '';
	}

	/** Clean the five answers: yes/no for each item, or null if any is missing. */
	public static function answers( $in ) {
		$in  = (array) $in;
		$out = array();
		foreach ( array_keys( self::ITEMS ) as $k ) {
			$v = $in[ $k ] ?? '';
			if ( ! in_array( $v, array( 'yes', 'no' ), true ) ) {
				return null;
			}
			$out[ $k ] = $v;
		}
		return $out;
	}

	private static function noes( $answers ) {
		return array_keys( array_filter( (array) $answers, function ( $v ) {
			return 'no' === $v;
		} ) );
	}

	/** A missed wash or re-wax: rating 2 on this loan's return and one more flag for the rider. */
	public static function flag_rider( $rider_id, $loan_id, $why ) {
		global $wpdb;
		if ( ! $rider_id ) {
			return;
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . CC_Fleet_Riders::table() . ' SET flags = flags + 1, rating = LEAST(COALESCE(rating, 5), 2), updated_at = %s WHERE id = %d', self::now(), $rider_id ) );
		CC_Fleet_Install::log( 'rider', $rider_id, 'flagged', $why . ' (loan ' . $loan_id . ')' );
		CC_Fleet_Install::log( 'loan', $loan_id, 'rider flagged', $why );
	}

	/* =========================================================
	 * Photos: private files, only the crew can open them
	 * ========================================================= */

	public static function photo_dir() {
		$up  = wp_upload_dir();
		$dir = trailingslashit( $up['basedir'] ) . 'cc-fleet-private/checks';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( class_exists( 'CC_Fleet_Expenses' ) ) {
			CC_Fleet_Expenses::dir(); // Writes the deny-all .htaccess for cc-fleet-private/.
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php // Silence.\n" ); // phpcs:ignore
		}
		return $dir;
	}

	/** Save one uploaded photo (already resized in the browser). Returns its id (file name). */
	public static function save_photo( $file ) {
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'cc_photo', 'No photo received.' );
		}
		if ( $file['size'] > 6 * MB_IN_BYTES ) {
			return new WP_Error( 'cc_photo', 'That photo is too big (6 MB max).' );
		}
		$info = @getimagesize( $file['tmp_name'] ); // phpcs:ignore
		$ext  = array( IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp' )[ $info[2] ?? 0 ] ?? '';
		if ( ! $ext ) {
			return new WP_Error( 'cc_photo', 'Only JPG, PNG or WebP photos.' );
		}
		$id = strtolower( wp_generate_password( 24, false ) ) . '.' . $ext;
		if ( ! move_uploaded_file( $file['tmp_name'], self::photo_dir() . '/' . $id ) ) { // phpcs:ignore
			return new WP_Error( 'cc_photo', 'Couldn’t save the photo. Try again.' );
		}
		return $id;
	}

	/** Keep only ids of photos that exist, at most five. */
	public static function photo_ids( $ids ) {
		$out = array();
		foreach ( (array) $ids as $id ) {
			$id = (string) $id;
			if ( preg_match( '/^[a-z0-9]{24}\.(jpg|png|webp)$/', $id ) && file_exists( self::photo_dir() . '/' . $id ) ) {
				$out[] = $id;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, self::MAX_PHOTOS );
	}

	public static function photo_url( $id ) {
		return add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( CC_Fleet_REST::NS . '/app/photo/' . $id ) );
	}

	/* =========================================================
	 * Checks
	 * ========================================================= */

	public static function add_check( $loan, $role, $answers, $note, $photos, $round = 1, $rider_id = null ) {
		global $wpdb;
		$wpdb->insert( self::checks_table(), array(
			'loan_id'    => (int) $loan->id,
			'bike_id'    => (int) $loan->bike_id,
			'rider_id'   => null === $rider_id ? (int) $loan->rider_id : (int) $rider_id,
			'role'       => $role,
			'round'      => (int) $round,
			'answers'    => $answers ? wp_json_encode( $answers ) : '',
			'note'       => (string) $note,
			'photos'     => wp_json_encode( self::photo_ids( $photos ) ),
			'created_by' => get_current_user_id(),
			'created_at' => self::now(),
		) );
		return (int) $wpdb->insert_id;
	}

	public static function checks_for( $loan_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::checks_table() . ' WHERE loan_id = %d ORDER BY id ASC', $loan_id ) );
		foreach ( $rows as $r ) {
			$r->answers = $r->answers ? json_decode( $r->answers, true ) : null;
			$r->photos  = $r->photos ? (array) json_decode( $r->photos, true ) : array();
		}
		return $rows;
	}

	private static function check_of( $loan_id, $role, $round ) {
		foreach ( array_reverse( self::checks_for( $loan_id ) ) as $c ) {
			if ( $c->role === $role && (int) $c->round === (int) $round ) {
				return $c;
			}
		}
		return null;
	}

	/** Which round the pair is on: one more after each accepted own fix. */
	public static function round( $giver ) {
		global $wpdb;
		return 1 + (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::cases_table() . " WHERE loan_id = %d AND kind = 'mech' AND status = 'accepted'", $giver->id ) );
	}

	/* =========================================================
	 * Cases
	 * ========================================================= */

	public static function get_case( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::cases_table() . ' WHERE id = %d', $id ) );
	}

	public static function cases_for_loan( $loan_id, $open_only = false ) {
		global $wpdb;
		$sql = 'SELECT * FROM ' . self::cases_table() . ' WHERE loan_id = %d' . ( $open_only ? " AND status NOT IN ('closed','declined','done','accepted','waived')" : '' ) . ' ORDER BY id ASC';
		return $wpdb->get_results( $wpdb->prepare( $sql, $loan_id ) ); // phpcs:ignore
	}

	public static function open_cases() {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . self::cases_table() . " WHERE ( status NOT IN ('closed','declined') AND NOT ( kind = 'mech' AND status = 'accepted' ) AND pay_status NOT IN ('paid','waived') ) OR pay_status = 'due' ORDER BY id ASC LIMIT 200" );
	}

	public static function add_case( array $d ) {
		global $wpdb;
		$now = self::now();
		$wpdb->insert( self::cases_table(), array_merge( array(
			'kind' => '', 'status' => '', 'bike_id' => 0, 'loan_id' => 0, 'rider_id' => 0, 'next_loan_id' => 0, 'items' => '',
			'note' => '', 'fix_how' => '', 'crew_note' => '', 'liable' => 0, 'amount' => 0, 'pay_status' => '', 'created_at' => $now, 'updated_at' => $now,
		), $d ) );
		$id = (int) $wpdb->insert_id;
		CC_Fleet_Install::log( 'loan', (int) ( $d['loan_id'] ?? 0 ), 'case opened', $d['kind'] . ' #' . $id . ( ! empty( $d['items'] ) ? ': ' . self::items_label( $d['items'] ) : '' ) );
		return $id;
	}

	public static function set_case( $id, array $d, $log = '' ) {
		global $wpdb;
		$d['updated_at'] = self::now();
		$wpdb->update( self::cases_table(), $d, array( 'id' => (int) $id ) );
		$c = self::get_case( $id );
		if ( $log && $c ) {
			CC_Fleet_Install::log( 'loan', (int) $c->loan_id, 'case #' . $id, $log );
		}
		return $c;
	}

	private static function crew( $subject, $headline, array $lines, $loan_id ) {
		CC_Fleet_Emails::wl_crew_note( $subject, $headline, array_values( array_filter( $lines ) ), class_exists( 'CC_Fleet_App' ) ? CC_Fleet_App::url() . '#today' : admin_url( 'admin.php?page=cc-fleet-loan&id=' . $loan_id ), 'Open the crew app' );
	}

	private static function tell( $loan, $subject, $headline, array $paras, $buttons = array() ) {
		$r = CC_Fleet_Riders::get( $loan->rider_id );
		if ( ! $r || ! $r->email ) {
			return false;
		}
		return CC_Fleet_Emails::rider_note( $loan, $r, $subject, $headline, $paras, $buttons );
	}

	/* =========================================================
	 * 1 · Rider to rider
	 * ========================================================= */

	/** For a loan: its handoff partner and which side this loan is on. */
	public static function pair( $loan ) {
		if ( ! $loan || ! $loan->bike_id ) {
			return null;
		}
		if ( 'out' === $loan->status ) {
			$rec = CC_Fleet_Handoff::receiver( $loan );
			if ( $rec ) {
				return array( 'giver' => $loan, 'receiver' => $rec, 'role' => 'give' );
			}
		}
		if ( 'approved' === $loan->status && ! empty( $loan->handoff_from ) ) {
			$giv = CC_Fleet_Loans::get( (int) $loan->handoff_from );
			if ( $giv && 'out' === $giv->status ) {
				return array( 'giver' => $giv, 'receiver' => $loan, 'role' => 'get' );
			}
		}
		return null;
	}

	/** What the rider sees on this loan in My rides: the check to do, a choice, a report, a payment. */
	public static function rider_view( $loan ) {
		$v     = array( 'check' => '', 'case' => null, 'wait' => '', 'pay' => null );
		$today = CC_Fleet_Settings::today();
		foreach ( self::cases_for_loan( $loan->id ) as $c ) {
			if ( 'due' === $c->pay_status && $c->order_id ) {
				$v['pay'] = $c;
			}
			if ( in_array( $c->status, array( 'choose', 'fixing', 'offer', 'approved', 'requested', 'open', 'reported' ), true ) ) {
				$v['case'] = $c;
			}
		}
		$p = self::pair( $loan );
		if ( $p && ! $v['case'] ) {
			$round = self::round( $p['giver'] );
			$swap  = $p['receiver']->start_date;
			$mine  = self::check_of( $loan->id, $p['role'], $round );
			// A blocking case on the giver's loan (the receiver waits for it).
			$block = self::cases_for_loan( $p['giver']->id, true );
			if ( $block ) {
				$v['wait'] = 'get' === $p['role'] ? 'The rider before is sorting something on the bike. We’ll be in touch about your pick-up.' : '';
			} elseif ( ! $mine && $today >= CC_Fleet_Loans::add_days( $swap, -self::OPEN_DAYS ) ) {
				$v['check'] = $p['role'];
			} elseif ( $mine ) {
				$v['wait'] = 'Thanks, your check is in. ' . ( 'give' === $p['role'] ? 'Once the next rider has done theirs, the bike is theirs.' : 'Once the rider before has done theirs, the bike is yours.' );
			}
		}
		return $v;
	}

	/** A rider submits the hand-over (give) or receive (get) check. */
	public static function submit_pair_check( $loan, $answers, $note, $photos ) {
		$p = self::pair( $loan );
		if ( ! $p ) {
			return new WP_Error( 'cc_check', 'There’s no rider-to-rider handover on this booking.' );
		}
		$answers = self::answers( $answers );
		if ( ! $answers ) {
			return new WP_Error( 'cc_check', 'Answer all five checks, yes or no.' );
		}
		$round = self::round( $p['giver'] );
		if ( self::check_of( $loan->id, $p['role'], $round ) ) {
			return new WP_Error( 'cc_check', 'Your check is already in.' );
		}
		self::add_check( $loan, $p['role'], $answers, $note, $photos, $round );
		CC_Fleet_Install::log( 'loan', $loan->id, ( 'give' === $p['role'] ? 'hand-over' : 'receive' ) . ' check', self::summary( $answers ) . ( $note ? ' · ' . $note : '' ) );
		return self::evaluate( $p['giver'], $p['receiver'], $round, $p['role'] );
	}

	public static function summary( $answers ) {
		$no = self::noes( $answers );
		return $no ? 'No: ' . self::items_label( $no ) : 'All yes';
	}

	/**
	 * Decide what happens after a check. Returns the message for the rider who just checked.
	 */
	public static function evaluate( $giver, $receiver, $round, $who ) {
		$g = self::check_of( $giver->id, 'give', $round );
		$r = self::check_of( $receiver->id, 'get', $round );
		$gn   = $g ? self::noes( $g->answers ) : array();
		$rn   = $r ? self::noes( $r->answers ) : array();
		$mech = array_values( array_intersect( array_unique( array_merge( $gn, $rn ) ), self::MECHANICAL ) );
		$gname = self::rider_name( $giver->rider_id );
		$rname = self::rider_name( $receiver->rider_id );
		$bike  = CC_Fleet_Bikes::label( $giver->bike_id );

		// The rider handing over says something mechanical is wrong: they choose straight away.
		if ( $g && ! $r && array_intersect( $gn, self::MECHANICAL ) ) {
			$items = array_values( array_intersect( $gn, self::MECHANICAL ) );
			self::open_mech( $giver, $receiver, $items, $g->note );
			return 'Thanks for telling us. Choose below how you’d like to sort the ' . self::items_label( $items ) . '.';
		}
		if ( ! $g || ! $r ) {
			return 'Thanks, your check is in. ' . ( 'give' === $who ? 'Once ' . self::first( $rname ) . ' has done theirs, the bike is theirs.' : 'Once ' . self::first( $gname ) . ' has done theirs, the bike is yours.' );
		}

		if ( $mech ) {
			// Same fault again after an own fix: the bike shop, and the rider handing over pays.
			foreach ( self::cases_for_loan( $giver->id ) as $c ) {
				if ( 'mech' === $c->kind && 'accepted' === $c->status && array_intersect( $mech, explode( ',', $c->items ) ) ) {
					$cid = self::to_workshop( $giver, $receiver, $mech, 1, 'The same fault came back after ' . self::first( $gname ) . '’s own fix (reported by ' . self::first( $rname ) . ').' );
					self::tell( $giver, 'The bike goes to ' . self::shop_name(), 'The same fault is still there.', array(
						self::first( $rname ) . ' found the ' . self::items_label( $mech ) . ' still not right after your fix, so the bike goes to ' . self::shop_name() . '.',
						'As agreed when you chose to fix it yourself, you pay that bill. We’ll send it to you, with a link to pay online, once the shop is done.',
					) );
					self::crew( 'Same fault again: ' . $bike, 'Same fault after an own fix', array( $bike . ': ' . $gname . ' → ' . $rname, 'Still not right: ' . self::items_label( $mech ), $gname . ' pays the ' . self::shop_name() . ' bill (case #' . $cid . '). Book it in, then enter the amount in the crew app to send the payment link.' ), $giver->id );
					return 'Thanks. The bike goes to ' . self::shop_name() . ' first; the crew will be in touch about your pick-up.';
				}
			}
			// They disagree: the crew decides, using the photos.
			$disputed = array_values( array_diff( array_intersect( $rn, self::MECHANICAL ), $gn ) );
			if ( $disputed ) {
				$id = self::add_case( array(
					'kind' => 'dispute', 'status' => 'open', 'bike_id' => $giver->bike_id, 'loan_id' => $giver->id, 'rider_id' => $giver->rider_id,
					'next_loan_id' => $receiver->id, 'items' => implode( ',', $mech ), 'note' => trim( $g->note . "\n" . $r->note ),
				) );
				self::crew( 'Decide: ' . $bike . ' handover', 'They don’t agree on the bike', array(
					$bike . ': ' . $gname . ' → ' . $rname,
					self::first( $rname ) . ' says no on ' . self::items_label( $disputed ) . '; ' . self::first( $gname ) . ' said it was fine.',
					'Look at both checks and photos in the crew app and decide (case #' . $id . ').',
				), $giver->id );
				self::tell( $giver, 'A question about the handover', 'We’re having a look.', array( self::first( $rname ) . ' noticed something on the bike (' . self::items_label( $disputed ) . '). The crew will check both of your notes and photos and get back to you. Please keep the bike until then.' ) );
				return 'Thanks. The crew will look at both checks and get back to you before you ride.';
			}
			self::open_mech( $giver, $receiver, $mech, $g->note );
			return 'Thanks. ' . self::first( $gname ) . ' sorts the ' . self::items_label( $mech ) . ' first; we’ll let you know when the bike is ready.';
		}

		// Rideable: swap the loans.
		self::swap( $giver, $receiver, 'both checks' );
		$looks = array_values( array_intersect( array_unique( array_merge( $gn, $rn ) ), self::LOOKS ) );
		if ( $looks ) {
			self::flag_rider( $giver->rider_id, $giver->id, 'Handed over without ' . self::items_label( $looks ) );
			$fee = (float) CC_Fleet_Settings::get( 'clean_fee' );
			self::add_case( array(
				'kind' => 'clean', 'status' => 'offer', 'bike_id' => $giver->bike_id, 'loan_id' => $giver->id, 'rider_id' => $giver->rider_id,
				'next_loan_id' => $receiver->id, 'items' => implode( ',', $looks ), 'amount' => $fee, 'note' => trim( $g->note . "\n" . $r->note ),
			) );
			self::tell( $giver, 'About the handover', 'Handed over, with one thing.', array(
				'Thanks for handing the bike to ' . self::first( $rname ) . '. It wasn’t ' . ( in_array( 'clean', $looks, true ) ? 'clean' : '' ) . ( count( $looks ) > 1 ? ' or ' : '' ) . ( in_array( 'chain', $looks, true ) ? 'freshly waxed' : '' ) . ', so it goes on your record, which counts when you ask for a bike again.',
				'You can make it right: ' . self::first( $rname ) . ' gets the wash & re-wax done at their return and you cover the cost' . ( $fee > 0 ? ' (R ' . number_format( $fee, 0 ) . ')' : '' ) . '. Say yes or no in My rides.',
			) );
			self::crew( 'Handed over not clean: ' . $bike, 'Handed over, not clean or waxed', array( $bike . ': ' . $gname . ' → ' . $rname, 'No on: ' . self::items_label( $looks ) . '. ' . self::first( $gname ) . ' got a bad rating + flag and was offered to pay for the wash & re-wax.' ), $giver->id );
		}
		return 'give' === $who ? 'Thanks! The bike is ' . self::first( $rname ) . '’s now. Your ride is closed.' : 'All set: the bike is yours. Enjoy the ride.';
	}

	/** Giver loan returned, receiver loan out, in one go. */
	public static function swap( $giver, $receiver, $how ) {
		CC_Fleet_Loans::set_status( $giver->id, 'returned', true, true );
		CC_Fleet_Loans::set_status( $receiver->id, 'out', false, true );
		CC_Fleet_Install::log( 'loan', $giver->id, 'handed over', 'to loan ' . $receiver->id . ' (' . $how . ')' );
		CC_Fleet_Install::log( 'loan', $receiver->id, 'handed over', 'from loan ' . $giver->id . ' (' . $how . ')' );
	}

	/** Brakes, headset or bearings: the rider handing over chooses own fix or the bike shop. */
	private static function open_mech( $giver, $receiver, array $items, $note ) {
		foreach ( self::cases_for_loan( $giver->id, true ) as $c ) {
			if ( in_array( $c->kind, array( 'mech', 'dispute', 'workshop' ), true ) ) {
				return (int) $c->id; // Already being sorted.
			}
		}
		$id    = self::add_case( array(
			'kind' => 'mech', 'status' => 'choose', 'bike_id' => $giver->bike_id, 'loan_id' => $giver->id, 'rider_id' => $giver->rider_id,
			'next_loan_id' => $receiver ? $receiver->id : 0, 'items' => implode( ',', $items ), 'note' => (string) $note,
		) );
		$gname = self::rider_name( $giver->rider_id );
		self::tell( $giver, 'Before the handover: ' . self::items_label( $items ), 'Fix it, or drop it at ' . self::shop_name() . '?', array(
			'The ' . self::items_label( $items ) . ' on the bike isn’t right, so it can’t go to the next rider yet.',
			'Choose in My rides: fix it yourself at your own cost (tell us who fixed it and how), or drop it at ' . self::shop_name() . ' and we take it from there.',
		) );
		self::crew( 'Handover on hold: ' . CC_Fleet_Bikes::label( $giver->bike_id ), 'Handover on hold', array(
			CC_Fleet_Bikes::label( $giver->bike_id ) . ': ' . $gname . ( $receiver ? ' → ' . self::rider_name( $receiver->rider_id ) . ' (from ' . CC_Fleet_Emails::nice_date( $receiver->start_date ) . ')' : '' ),
			'No on: ' . self::items_label( $items ) . '. ' . self::first( $gname ) . ' is choosing: own fix or ' . self::shop_name() . '.',
			$receiver ? 'If it won’t be ready in time, offer ' . self::first( self::rider_name( $receiver->rider_id ) ) . ' another bike or other dates.' : '',
		), $giver->id );
		return $id;
	}

	/** Rider: own fix (with the acknowledgement) or the bike shop. */
	public static function choose( $case, $choice, $ack ) {
		if ( ! $case || 'mech' !== $case->kind || 'choose' !== $case->status ) {
			return new WP_Error( 'cc_case', 'There’s nothing to choose here any more.' );
		}
		$giver = CC_Fleet_Loans::get( $case->loan_id );
		$rec   = $case->next_loan_id ? CC_Fleet_Loans::get( $case->next_loan_id ) : null;
		$gname = self::rider_name( $case->rider_id );
		if ( 'own' === $choice ) {
			if ( ! $ack ) {
				return new WP_Error( 'cc_ack', 'Tick the box to accept the terms of fixing it yourself.' );
			}
			self::set_case( $case->id, array( 'status' => 'fixing', 'liable' => 0 ), 'own fix chosen; terms accepted' );
			self::crew( 'Own fix: ' . CC_Fleet_Bikes::label( $case->bike_id ), $gname . ' fixes it themselves', array( CC_Fleet_Bikes::label( $case->bike_id ) . ': ' . self::items_label( $case->items ), 'They accepted: if the same fault is passed on, they pay the ' . self::shop_name() . ' bill. Their report (who fixed it, how) comes to the crew app.' ), $case->loan_id );
			return 'Got it. When it’s fixed, tell us who fixed it and how, right here.';
		}
		if ( 'shop' === $choice ) {
			self::set_case( $case->id, array( 'status' => 'closed' ), 'chose ' . self::shop_name() );
			self::request_workshop( $giver, self::items_label( $case->items ) . ( $case->note ? ': ' . $case->note : '' ), array(), $rec );
			return 'Thanks. The crew checks your request and tells you when to drop it at ' . self::shop_name() . '.';
		}
		return new WP_Error( 'cc_case', 'Pick one of the two.' );
	}

	/** Rider: the own-fix report. */
	public static function report_fix( $case, $who, $how, $photos ) {
		if ( ! $case || 'mech' !== $case->kind || 'fixing' !== $case->status ) {
			return new WP_Error( 'cc_case', 'There’s no fix to report here.' );
		}
		$who = trim( (string) $who );
		$how = trim( (string) $how );
		if ( '' === $who || '' === $how ) {
			return new WP_Error( 'cc_fix', 'Tell us who fixed it and what they did.' );
		}
		$loan = CC_Fleet_Loans::get( $case->loan_id );
		self::add_check( $loan, 'fix', null, $who . ': ' . $how, $photos, self::round( $loan ) );
		self::set_case( $case->id, array( 'status' => 'reported', 'fix_who' => $who, 'fix_how' => $how ), 'fix reported: ' . $who );
		self::crew( 'Fix reported: ' . CC_Fleet_Bikes::label( $case->bike_id ), 'Check the fix report', array( CC_Fleet_Bikes::label( $case->bike_id ) . ': ' . self::items_label( $case->items ), 'Fixed by: ' . $who, $how, 'Accept it in the crew app (both riders check again), or book ' . self::shop_name() . '.' ), $case->loan_id );
		return 'Thanks. The crew checks your report; then you both do the check again at the handover.';
	}

	/** Rider: accept or decline paying for the wash & re-wax. */
	public static function answer_clean( $case, $yes ) {
		if ( ! $case || 'clean' !== $case->kind || 'offer' !== $case->status ) {
			return new WP_Error( 'cc_case', 'Nothing to answer here any more.' );
		}
		$loan = CC_Fleet_Loans::get( $case->loan_id );
		if ( ! $yes ) {
			self::set_case( $case->id, array( 'status' => 'closed', 'crew_note' => 'Rider declined to pay; crew job' ), 'declined to pay the wash & re-wax' );
			return 'Okay. The crew sorts the wash & re-wax.';
		}
		$c = self::set_case( $case->id, array( 'status' => 'accepted', 'liable' => 1 ), 'accepted to pay the wash & re-wax' );
		if ( $c->amount > 0 ) {
			$res = CC_Fleet_Pay::request( $c );
			if ( true === $res ) {
				return 'Thank you. Pay below when it suits you; the next rider gets it washed and re-waxed at their return.';
			}
		}
		self::crew( 'Wash & re-wax accepted: ' . CC_Fleet_Bikes::label( $case->bike_id ), 'Rider pays the wash & re-wax', array( self::rider_name( $case->rider_id ) . ' accepted to pay. Set the amount in the crew app to send the payment link.' ), $case->loan_id );
		return 'Thank you. We’ll send you the amount and a link to pay.';
	}

	/* =========================================================
	 * 3 · Rider to workshop
	 * ========================================================= */

	/** A workshop request: from "Something's off", or the rider choosing the bike shop. CC pays unless liable. */
	public static function request_workshop( $loan, $what, $photos, $next = null, $liable = 0 ) {
		if ( ! $loan || ! $loan->bike_id ) {
			return new WP_Error( 'cc_case', 'No bike on this booking.' );
		}
		foreach ( self::cases_for_loan( $loan->id, true ) as $c ) {
			if ( 'workshop' === $c->kind ) {
				return new WP_Error( 'cc_case', 'There’s already a workshop request for this bike. The crew will be in touch.' );
			}
		}
		$what = trim( (string) $what );
		if ( '' === $what ) {
			return new WP_Error( 'cc_case', 'Tell us what’s wrong.' );
		}
		$next = $next ?: ( CC_Fleet_Handoff::receiver( $loan ) ?: CC_Fleet_Loans::next_loan( $loan ) );
		self::add_check( $loan, 'issue', null, $what, $photos, 1 );
		$id = self::add_case( array(
			'kind' => 'workshop', 'status' => 'requested', 'bike_id' => $loan->bike_id, 'loan_id' => $loan->id, 'rider_id' => $loan->rider_id,
			'next_loan_id' => $next ? $next->id : 0, 'note' => $what, 'liable' => $liable ? 1 : 0,
		) );
		self::crew( 'Workshop request: ' . CC_Fleet_Bikes::label( $loan->bike_id ), self::rider_name( $loan->rider_id ) . ' wants to hand it in', array(
			CC_Fleet_Bikes::label( $loan->bike_id ) . ' · ' . self::rider_name( $loan->rider_id ),
			'“' . $what . '”',
			$next ? 'Next booking: ' . self::rider_name( $next->rider_id ) . ' from ' . CC_Fleet_Emails::nice_date( $next->start_date ) . '.' : '',
			'Approve or decline in the crew app (case #' . $id . ').',
		), $loan->id );
		return $id;
	}

	/** Liable repeat fault: straight to an approved workshop job. */
	private static function to_workshop( $giver, $receiver, array $items, $liable, $why ) {
		$id = self::add_case( array(
			'kind' => 'workshop', 'status' => 'requested', 'bike_id' => $giver->bike_id, 'loan_id' => $giver->id, 'rider_id' => $giver->rider_id,
			'next_loan_id' => $receiver->id, 'items' => implode( ',', $items ), 'note' => $why, 'liable' => $liable ? 1 : 0,
		) );
		self::approve( self::get_case( $id ) );
		return $id;
	}

	/** Crew approves a workshop request: a bike shop job, the bike off the calendar, the rider told where to go. */
	public static function approve( $case, $note = '' ) {
		if ( ! $case || 'workshop' !== $case->kind || 'requested' !== $case->status ) {
			return new WP_Error( 'cc_case', 'Not waiting for approval.' );
		}
		$m = CC_Fleet_Records::save( 'maintenance', array(
			'bike_id'     => $case->bike_id,
			'type'        => 'repair',
			'status'      => 'scheduled',
			'work_date'   => CC_Fleet_Settings::today(),
			'description' => self::shop_name() . ': ' . ( $case->items ? self::items_label( $case->items ) . ' · ' : '' ) . $case->note . ( $note ? "\nCrew: " . $note : '' ) . "\n(Case #" . $case->id . ( $case->liable ? ', rider pays' : ', CC pays' ) . ')',
		) );
		$mid = is_wp_error( $m ) ? 0 : (int) $m;
		if ( $mid ) {
			CC_Fleet_Records::sync_bike_state( $mid );
			CC_Fleet_Workshop::send( $mid, ( $case->items ? self::items_label( $case->items ) . ': ' : '' ) . $case->note . ( $note ? "\nCrew: " . $note : '' ), $case->id, $case->liable, (int) $case->loan_id );
		}
		self::set_case( $case->id, array( 'status' => 'approved', 'maint_id' => $mid, 'crew_note' => (string) $note ), 'approved' . ( $note ? ': ' . $note : '' ) );
		$loan = CC_Fleet_Loans::get( $case->loan_id );
		if ( $loan && 'out' === $loan->status ) {
			$addr  = trim( CC_Fleet_Settings::get( 'shop_address' ) . ( CC_Fleet_Settings::get( 'shop_phone' ) ? ', ' . CC_Fleet_Settings::get( 'shop_phone' ) : '' ), ', ' );
			$hours = (string) CC_Fleet_Settings::get( 'shop_hours' );
			self::tell( $loan, 'Drop the bike at ' . self::shop_name(), 'Please drop it at ' . self::shop_name() . '.', array_filter( array(
				'We had a look at what you told us. Please drop the bike at ' . self::shop_name() . ( $addr ? ', ' . $addr : '' ) . ( $hours ? ' (' . $hours . ')' : '' ) . '. Your ride ends when you drop it off.',
				$note ? 'From the crew: ' . $note : '',
				$case->liable ? '' : 'The repair is on us.',
				'Tap “I’ve dropped it off” in My rides when it’s there.',
			) ) );
		}
		return true;
	}

	public static function decline( $case, $note ) {
		if ( ! $case || 'requested' !== $case->status ) {
			return new WP_Error( 'cc_case', 'Not waiting for an answer.' );
		}
		self::set_case( $case->id, array( 'status' => 'declined', 'crew_note' => (string) $note ), 'declined' . ( $note ? ': ' . $note : '' ) );
		$loan = CC_Fleet_Loans::get( $case->loan_id );
		if ( $loan ) {
			self::tell( $loan, 'About the bike', 'No need for the bike shop.', array_filter( array( 'Thanks for telling us. ' . ( $note ?: 'It’s fine to keep riding.' ) ) ) );
		}
		return true;
	}

	/** At the shop: the rider's loan ends (rider tapped "dropped off", or the crew). */
	public static function dropped( $case, $by = 'rider' ) {
		if ( ! $case || 'workshop' !== $case->kind || 'approved' !== $case->status ) {
			return new WP_Error( 'cc_case', 'Not waiting for a drop-off.' );
		}
		$loan = CC_Fleet_Loans::get( $case->loan_id );
		if ( $loan && 'out' === $loan->status ) {
			CC_Fleet_Loans::set_status( $loan->id, 'returned', false, true );
		}
		self::set_case( $case->id, array( 'status' => 'at_shop' ), 'dropped at ' . self::shop_name() . ' (' . $by . ')' );
		if ( 'rider' === $by ) {
			self::crew( 'At the shop: ' . CC_Fleet_Bikes::label( $case->bike_id ), 'Dropped at ' . self::shop_name(), array( CC_Fleet_Bikes::label( $case->bike_id ) . ' · ' . self::rider_name( $case->rider_id ), 'The loan is closed. Mark the workshop job done when it’s back.' ), $case->loan_id );
		}
		return true;
	}

	/** Close workshop cases whose bike shop job is done (from the app or wp-admin). */
	public static function sync_done() {
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT c.id, c.liable FROM ' . self::cases_table() . ' c JOIN ' . CC_Fleet_Records::table( 'maintenance' ) . " m ON m.id = c.maint_id WHERE c.kind = 'workshop' AND c.status IN ('approved','at_shop') AND m.status = 'completed'" );
		foreach ( $rows as $r ) {
			self::set_case( $r->id, array( 'status' => $r->liable ? 'done' : 'closed' ), 'bike shop job done' );
		}
	}

	/* =========================================================
	 * Crew decisions
	 * ========================================================= */

	public static function crew_action( $case, $do, $note = '', $amount = null ) {
		if ( ! $case ) {
			return new WP_Error( 'cc_case', 'Case not found.' );
		}
		$giver = CC_Fleet_Loans::get( $case->loan_id );
		$rec   = $case->next_loan_id ? CC_Fleet_Loans::get( $case->next_loan_id ) : null;
		switch ( $do ) {
			case 'approve':
				$r = self::approve( $case, $note );
				return is_wp_error( $r ) ? $r : 'Approved. The rider is told to drop it at ' . self::shop_name() . '.';
			case 'decline':
				$r = self::decline( $case, $note );
				return is_wp_error( $r ) ? $r : 'Declined. The rider got your note.';
			case 'dropped':
				$r = self::dropped( $case, 'crew' );
				return is_wp_error( $r ) ? $r : 'At the shop. The loan is closed.';
			case 'rider_fault': // Dispute: the rider handing over is responsible → they choose.
				if ( 'dispute' !== $case->kind ) {
					break;
				}
				self::set_case( $case->id, array( 'status' => 'closed', 'crew_note' => $note ?: 'Rider handing over responsible' ), 'crew: rider handing over responsible' );
				self::open_mech( $giver, $rec, explode( ',', $case->items ), $case->note );
				return 'Done: ' . self::first( self::rider_name( $case->rider_id ) ) . ' chooses own fix or the bike shop.';
			case 'wear': // Dispute: nobody's fault → bike shop, CC pays.
				if ( 'dispute' !== $case->kind ) {
					break;
				}
				self::set_case( $case->id, array( 'status' => 'closed', 'crew_note' => $note ?: 'Wear: CC pays' ), 'crew: wear, CC pays' );
				$id = self::request_workshop( $giver, self::items_label( $case->items ) . ' (wear, decided by the crew)', array(), $rec, 0 );
				if ( ! is_wp_error( $id ) ) {
					self::approve( self::get_case( $id ), $note );
				}
				return 'Booked into ' . self::shop_name() . ', CC pays.';
			case 'accept_fix':
				if ( 'mech' !== $case->kind || 'reported' !== $case->status ) {
					break;
				}
				self::set_case( $case->id, array( 'status' => 'accepted', 'crew_note' => $note ), 'fix accepted' );
				foreach ( array( $giver, $rec ) as $l ) {
					if ( $l ) {
						self::tell( $l, 'Ready for the handover', 'The fix is in: time for the handover.', array( 'The crew accepted the fix. When you meet, both of you do the five checks again in My rides; all yes and the bike changes hands.' ) );
					}
				}
				return 'Accepted. Both riders check again at the handover.';
			case 'shop_rider':
			case 'shop_cc':
				if ( 'mech' !== $case->kind ) {
					break;
				}
				self::set_case( $case->id, array( 'status' => 'closed', 'crew_note' => $note ?: 'Report not accepted' ), 'crew: report not accepted, ' . self::shop_name() );
				$id = self::request_workshop( $giver, self::items_label( $case->items ) . ' (own fix not accepted)', array(), $rec, 'shop_rider' === $do ? 1 : 0 );
				if ( ! is_wp_error( $id ) ) {
					self::approve( self::get_case( $id ), $note );
				}
				return 'Booked into ' . self::shop_name() . ( 'shop_rider' === $do ? ', the rider pays.' : ', CC pays.' );
			case 'amount':
				$a = round( (float) $amount, 2 );
				if ( $a <= 0 ) {
					return new WP_Error( 'cc_amount', 'Enter the amount in rand.' );
				}
				$c = self::set_case( $case->id, array( 'amount' => $a, 'liable' => 1 ), 'amount R ' . number_format( $a, 2 ) );
				$r = CC_Fleet_Pay::request( $c );
				return is_wp_error( $r ) || is_string( $r ) ? $r : 'Payment link sent: R ' . number_format( $a, 0 ) . '.';
			case 'paid':
				self::set_case( $case->id, array( 'pay_status' => 'paid', 'status' => in_array( $case->status, array( 'done', 'accepted' ), true ) ? 'closed' : $case->status ), 'marked paid by the crew' . ( $note ? ': ' . $note : '' ) );
				return 'Marked paid.';
			case 'waive':
				self::set_case( $case->id, array( 'pay_status' => 'waived', 'status' => in_array( $case->status, array( 'done', 'accepted', 'offer' ), true ) ? 'closed' : $case->status ), 'waived' . ( $note ? ': ' . $note : '' ) );
				return 'Waived. Nothing to pay.';
			case 'close':
				self::set_case( $case->id, array( 'status' => 'closed' ), 'closed by the crew' . ( $note ? ': ' . $note : '' ) );
				return 'Closed.';
		}
		return new WP_Error( 'cc_case', 'That doesn’t apply to this case.' );
	}

	/* =========================================================
	 * Payments (Yoco through WooCommerce)
	 * ========================================================= */

	public static function on_order_status( $order_id, $from, $to ) {
		if ( ! in_array( $to, array( 'processing', 'completed' ), true ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		$cid   = $order ? (int) $order->get_meta( '_cc_fleet_case' ) : 0;
		$case  = $cid ? self::get_case( $cid ) : null;
		if ( ! $case || 'paid' === $case->pay_status ) {
			return;
		}
		self::set_case( $cid, array( 'pay_status' => 'paid', 'status' => in_array( $case->status, array( 'done', 'accepted' ), true ) ? 'closed' : $case->status ), 'paid online (order ' . $order_id . ')' );
		self::crew( 'Paid: R ' . number_format( (float) $case->amount, 0 ) . ' · ' . CC_Fleet_Bikes::label( $case->bike_id ), 'Settlement paid', array( self::rider_name( $case->rider_id ) . ' paid R ' . number_format( (float) $case->amount, 2 ) . ' online (order #' . $order_id . ').' ), $case->loan_id );
	}

	/* =========================================================
	 * REST (riders in My rides, the crew in the app)
	 * ========================================================= */

	public static function routes() {
		$ns = CC_Fleet_REST::NS;
		$me = '__return_true'; // Checked inside: the rider's own loan (My rides cookie).
		register_rest_route( $ns, '/me/photo', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'api_me_photo' ), 'permission_callback' => $me ) );
		register_rest_route( $ns, '/me/loans/(?P<id>\d+)/check', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'api_me_check' ), 'permission_callback' => $me ) );
		register_rest_route( $ns, '/me/loans/(?P<id>\d+)/issue', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'api_me_issue' ), 'permission_callback' => $me ) );
		register_rest_route( $ns, '/me/loans/(?P<id>\d+)/case', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'api_me_case' ), 'permission_callback' => $me ) );
		$crew = function () {
			return class_exists( 'CC_Fleet_App' ) && CC_Fleet_App::allowed();
		};
		$see  = function () {
			return ( class_exists( 'CC_Fleet_App' ) && CC_Fleet_App::allowed() ) || current_user_can( CC_Fleet_Workshop::CAP );
		};
		register_rest_route( $ns, '/app/photo/(?P<id>[a-z0-9]{24}\.(?:jpg|png|webp))', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'api_photo' ), 'permission_callback' => $see ) );
		register_rest_route( $ns, '/app/case', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'api_case' ), 'permission_callback' => $crew ) );
	}

	private static function me_loan( WP_REST_Request $req ) {
		$r = CC_Fleet_Me::current();
		if ( ! $r ) {
			return new WP_Error( 'cc_signed_out', 'Open the link from your email again.', array( 'status' => 401 ) );
		}
		$l = CC_Fleet_Loans::get( (int) $req['id'] );
		if ( ! $l || (int) $l->rider_id !== (int) $r->id ) {
			return new WP_Error( 'cc_not_found', 'That booking isn’t yours.', array( 'status' => 404 ) );
		}
		return $l;
	}

	private static function out( $res ) {
		if ( is_wp_error( $res ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'message' => $res->get_error_message() ), 400 );
		}
		$r = new WP_REST_Response( array( 'ok' => true, 'message' => $res, 'reload' => true ) );
		$r->header( 'Cache-Control', 'private, no-store' );
		return $r;
	}

	public static function api_me_photo( WP_REST_Request $req ) {
		if ( ! CC_Fleet_Me::current() && ! ( class_exists( 'CC_Fleet_App' ) && CC_Fleet_App::allowed() ) ) {
			return new WP_Error( 'cc_signed_out', 'Open the link from your email again.', array( 'status' => 401 ) );
		}
		$k = 'cc_photo_n_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ); // phpcs:ignore
		$n = (int) get_transient( $k );
		if ( $n > 60 ) {
			return new WP_Error( 'cc_photo', 'Too many photos for now.', array( 'status' => 429 ) );
		}
		set_transient( $k, $n + 1, HOUR_IN_SECONDS );
		$files = $req->get_file_params();
		$id    = self::save_photo( $files['photo'] ?? array() );
		return is_wp_error( $id ) ? new WP_REST_Response( array( 'ok' => false, 'message' => $id->get_error_message() ), 400 ) : new WP_REST_Response( array( 'ok' => true, 'id' => $id ) );
	}

	public static function api_me_check( WP_REST_Request $req ) {
		$l = self::me_loan( $req );
		return is_wp_error( $l ) ? $l : self::out( self::submit_pair_check( $l, $req->get_param( 'checks' ), sanitize_textarea_field( (string) $req->get_param( 'note' ) ), (array) $req->get_param( 'photos' ) ) );
	}

	public static function api_me_issue( WP_REST_Request $req ) {
		$l = self::me_loan( $req );
		if ( is_wp_error( $l ) ) {
			return $l;
		}
		if ( 'out' !== $l->status ) {
			return self::out( new WP_Error( 'cc', 'Only while the bike is with you.' ) );
		}
		$id = self::request_workshop( $l, sanitize_textarea_field( (string) $req->get_param( 'note' ) ), (array) $req->get_param( 'photos' ) );
		return self::out( is_wp_error( $id ) ? $id : 'Thanks. The crew has a look and tells you whether to drop it at ' . self::shop_name() . '.' );
	}

	public static function api_me_case( WP_REST_Request $req ) {
		$l = self::me_loan( $req );
		if ( is_wp_error( $l ) ) {
			return $l;
		}
		$case = self::get_case( (int) $req->get_param( 'case' ) );
		if ( ! $case || (int) $case->loan_id !== (int) $l->id ) {
			return self::out( new WP_Error( 'cc', 'Not found.' ) );
		}
		$do = sanitize_key( (string) $req->get_param( 'do' ) );
		switch ( $do ) {
			case 'own':
			case 'shop':
				return self::out( self::choose( $case, $do, ! empty( $req->get_param( 'ack' ) ) ) );
			case 'report':
				return self::out( self::report_fix( $case, sanitize_text_field( (string) $req->get_param( 'who' ) ), sanitize_textarea_field( (string) $req->get_param( 'how' ) ), (array) $req->get_param( 'photos' ) ) );
			case 'clean_yes':
			case 'clean_no':
				return self::out( self::answer_clean( $case, 'clean_yes' === $do ) );
			case 'dropped':
				$r = self::dropped( $case, 'rider' );
				return self::out( is_wp_error( $r ) ? $r : 'Thanks! Your ride is closed. We’ll take it from here.' );
		}
		return self::out( new WP_Error( 'cc', 'Unknown answer.' ) );
	}

	public static function api_photo( WP_REST_Request $req ) {
		$ids = self::photo_ids( array( $req['id'] ) );
		if ( ! $ids ) {
			return new WP_Error( 'cc_photo', 'Not found.', array( 'status' => 404 ) );
		}
		$path = self::photo_dir() . '/' . $ids[0];
		$mime = array( 'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' )[ pathinfo( $path, PATHINFO_EXTENSION ) ];
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Cache-Control: private, max-age=86400' );
		readfile( $path ); // phpcs:ignore
		exit;
	}

	public static function api_case( WP_REST_Request $req ) {
		$res = self::crew_action( self::get_case( (int) $req->get_param( 'id' ) ), sanitize_key( (string) $req->get_param( 'do' ) ), sanitize_textarea_field( (string) $req->get_param( 'note' ) ), $req->get_param( 'amount' ) );
		if ( is_wp_error( $res ) ) {
			return new WP_REST_Response( array( 'ok' => false, 'msg' => $res->get_error_message() ), 400 );
		}
		return new WP_REST_Response( array( 'ok' => true, 'msg' => $res ) );
	}

	/* =========================================================
	 * For the crew app
	 * ========================================================= */

	public static function case_row( $c ) {
		$loan  = CC_Fleet_Loans::get( $c->loan_id );
		$next  = $c->next_loan_id ? CC_Fleet_Loans::get( $c->next_loan_id ) : null;
		$label = array(
			'workshop' => array( 'requested' => 'Wants to hand it in', 'approved' => 'Drop at the shop', 'at_shop' => 'At the shop', 'done' => 'Shop done' ),
			'mech'     => array( 'choose' => 'Choosing: own fix or shop', 'fixing' => 'Fixing it themselves', 'reported' => 'Fix reported' ),
			'dispute'  => array( 'open' => 'They disagree' ),
			'clean'    => array( 'offer' => 'Offered to pay the wash', 'accepted' => 'Pays the wash' ),
		)[ $c->kind ][ $c->status ] ?? ucfirst( $c->status );
		$checks = array();
		foreach ( array( $loan, $next ) as $l ) {
			if ( ! $l ) {
				continue;
			}
			foreach ( self::checks_for( $l->id ) as $ch ) {
				$checks[] = array(
					'role'    => $ch->role,
					'rider'   => self::first( self::rider_name( $ch->rider_id ) ),
					'round'   => (int) $ch->round,
					'answers' => $ch->answers,
					'note'    => $ch->note,
					'photos'  => array_map( array( __CLASS__, 'photo_url' ), $ch->photos ),
					'at'      => mysql2date( 'j M H:i', $ch->created_at ),
				);
			}
		}
		$needs = ( 'workshop' === $c->kind && 'requested' === $c->status ) || ( 'dispute' === $c->kind && 'open' === $c->status ) || ( 'mech' === $c->kind && 'reported' === $c->status ) || ( $c->liable && $c->amount <= 0 && in_array( $c->status, array( 'done', 'accepted' ), true ) && 'waived' !== $c->pay_status );
		return array(
			'id'      => (int) $c->id,
			'kind'    => $c->kind,
			'status'  => $c->status,
			'label'   => $label,
			'needs'   => $needs,
			'bike'    => (int) $c->bike_id,
			'loan'    => (int) $c->loan_id,
			'rider'   => self::first( self::rider_name( $c->rider_id ) ),
			'next'    => $next ? array( 'id' => (int) $next->id, 'rider' => self::first( self::rider_name( $next->rider_id ) ), 'start' => $next->start_date ) : null,
			'items'   => self::items_label( $c->items ),
			'note'    => (string) $c->note,
			'fix'     => $c->fix_who ? $c->fix_who . ': ' . $c->fix_how : '',
			'crew'    => (string) $c->crew_note,
			'liable'  => (bool) $c->liable,
			'amount'  => (float) $c->amount,
			'pay'     => (string) $c->pay_status,
			'checks'  => $checks,
		);
	}

	/* =========================================================
	 * My rides: what the rider sees on a booking card
	 * ========================================================= */

	private static function photos_field( $label = 'Photos' ) {
		return '<div class="cc-me__photos" data-photos><p class="cc-me__plabel">' . esc_html( $label ) . ' <small>optional, up to ' . self::MAX_PHOTOS . '</small></p><div class="cc-me__thumbs"></div><label class="cc-me__btn cc-me__pick">Add photos<input type="file" accept="image/*" multiple hidden></label></div>';
	}

	private static function checks_field() {
		$h = '';
		foreach ( self::ITEMS as $k => $label ) {
			$h .= '<fieldset class="cc-me__yn"><legend>' . esc_html( $label ) . '?</legend><label><input type="radio" name="checks[' . $k . ']" value="yes" required> Yes</label><label><input type="radio" name="checks[' . $k . ']" value="no"> No</label></fieldset>';
		}
		return $h;
	}

	/** Loan page in wp-admin: the checks and cases, read-only; decisions happen in the crew app. */
	public static function admin_panel( $loan ) {
		$checks = self::checks_for( $loan->id );
		$cases  = self::cases_for_loan( $loan->id );
		if ( ! $checks && ! $cases ) {
			return;
		}
		echo '<div class="cc-card"><h2>Checks & repairs</h2><ul>';
		foreach ( $checks as $c ) {
			printf( '<li><strong>%s</strong> · %s · %s%s%s</li>', esc_html( ucfirst( $c->role ) ), esc_html( self::rider_name( $c->rider_id ) ?: 'crew' ), esc_html( $c->answers ? self::summary( $c->answers ) : '' ), $c->note ? ' · “' . esc_html( $c->note ) . '”' : '', $c->photos ? ' · ' . count( $c->photos ) . ' photo(s)' : '' );
		}
		foreach ( $cases as $c ) {
			printf( '<li>Case #%d · %s · %s%s%s</li>', (int) $c->id, esc_html( $c->kind ), esc_html( $c->status ), $c->items ? ' · ' . esc_html( self::items_label( $c->items ) ) : '', $c->liable ? ' · rider pays' . ( $c->amount > 0 ? ' R ' . esc_html( number_format( (float) $c->amount, 2 ) ) : '' ) . ( $c->pay_status ? ' (' . esc_html( $c->pay_status ) . ')' : '' ) : '' );
		}
		echo '</ul>';
		if ( class_exists( 'CC_Fleet_App' ) ) {
			printf( '<p><a class="button" href="%s">Open the crew app</a> <span class="cc-muted">Photos and decisions are there.</span></p>', esc_url( CC_Fleet_App::url() ) );
		}
		echo '</div>';
	}

	/** A finished ride that still needs the rider: an offer to answer or a payment. */
	public static function rider_needs( $l ) {
		foreach ( self::cases_for_loan( $l->id ) as $c ) {
			if ( 'offer' === $c->status || 'due' === $c->pay_status ) {
				return true;
			}
		}
		return false;
	}

	public static function rider_block( $l ) {
		if ( ! $l->bike_id || ! in_array( $l->status, array( 'approved', 'out', 'returned' ), true ) ) {
			return '';
		}
		$v    = self::rider_view( $l );
		$shop = self::shop_name();
		$h    = '';
		if ( $v['pay'] ) {
			$url = CC_Fleet_Pay::order_url( $v['pay'] );
			$h  .= '<div class="cc-me__form cc-me__form--ask"><p class="cc-me__ftitle">R ' . esc_html( number_format( (float) $v['pay']->amount, 2 ) ) . ' to pay</p><p class="cc-me__fnote">' . esc_html( CC_Fleet_Pay::label( $v['pay'] ) ) . '</p>'
				. ( is_wp_error( $url ) ? '<p class="cc-me__fnote">The crew will send you EFT details.</p>' : '<a class="cc-me__btn cc-me__btn--fill" href="' . esc_url( $url ) . '">Pay by card or Instant EFT</a>' ) . '</div>';
		}
		$c = $v['case'];
		if ( 'returned' === $l->status && ! ( $c && in_array( $c->status, array( 'offer' ), true ) ) ) {
			return $h;
		}
		$form = function ( $title, $note, $inner, $kind = 'case' ) use ( $c ) {
			return '<form class="cc-me__form cc-me__form--ask" data-form="' . $kind . '">' . ( $c && 'case' === $kind ? '<input type="hidden" name="case" value="' . (int) $c->id . '">' : '' ) . '<p class="cc-me__ftitle">' . esc_html( $title ) . '</p>' . ( $note ? '<p class="cc-me__fnote">' . esc_html( $note ) . '</p>' : '' ) . $inner . '</form>';
		};
		$info = function ( $text ) {
			return '<p class="cc-me__info">' . esc_html( $text ) . '</p>';
		};
		if ( $c ) {
			$items = self::items_label( $c->items );
			if ( 'mech' === $c->kind && 'choose' === $c->status ) {
				$h .= $form( 'Before the handover: ' . $items, 'This needs sorting before the next rider gets the bike. How would you like to do it?',
					'<label class="cc-me__radio cc-me__radio--top"><input type="checkbox" name="ack" value="1"> <span>I’ll get it fixed at my own cost and tell the crew who fixed it and how. If I pass the bike on with the same fault, I pay the ' . esc_html( $shop ) . ' bill.</span></label>'
					. '<button type="submit" name="do" value="own" class="cc-me__btn cc-me__btn--fill">I’ll fix it myself</button>'
					. '<button type="submit" name="do" value="shop" class="cc-me__btn">Drop it at ' . esc_html( $shop ) . ' instead</button>' );
			} elseif ( 'mech' === $c->kind && 'fixing' === $c->status ) {
				$h .= $form( 'Tell us about the fix', 'Who fixed the ' . $items . ', and what did they do? Then you both check the bike again at the handover.',
					'<label>Who fixed it <small>a shop, a mechanic, or you</small><input type="text" name="who" required></label><label>What was done<textarea name="how" rows="3" required></textarea></label>' . self::photos_field( 'Photos or the receipt' )
					. '<button type="submit" name="do" value="report" class="cc-me__btn cc-me__btn--fill">Send the report</button>' );
			} elseif ( 'mech' === $c->kind && 'reported' === $c->status ) {
				$h .= $info( 'Thanks for your fix report. The crew is checking it; then you both do the check again at the handover.' );
			} elseif ( 'clean' === $c->kind && 'offer' === $c->status ) {
				$h .= $form( 'Make it right?', 'The bike went to the next rider without ' . $items . '. They can get the wash & re-wax done at their return' . ( $c->amount > 0 ? ', and you cover it (R ' . number_format( (float) $c->amount, 0 ) . ')' : ', and you cover it' ) . '.',
					'<button type="submit" name="do" value="clean_yes" class="cc-me__btn cc-me__btn--fill">Yes, I’ll cover it</button><button type="submit" name="do" value="clean_no" class="cc-me__btn">No, thanks</button>' );
			} elseif ( 'workshop' === $c->kind && 'requested' === $c->status ) {
				$h .= $info( 'Thanks for telling us. The crew is having a look and gets back to you about ' . $shop . '.' );
			} elseif ( 'workshop' === $c->kind && 'approved' === $c->status && 'out' === $l->status ) {
				$addr  = trim( CC_Fleet_Settings::get( 'shop_address' ) . ( CC_Fleet_Settings::get( 'shop_phone' ) ? ' · ' . CC_Fleet_Settings::get( 'shop_phone' ) : '' ), ' ·' );
				$hours = (string) CC_Fleet_Settings::get( 'shop_hours' );
				$h    .= $form( 'Drop it at ' . $shop, trim( $addr . ( $hours ? ' · ' . $hours : '' ) ) . ( $c->crew_note ? ' — ' . $c->crew_note : '' ),
					'<button type="submit" name="do" value="dropped" class="cc-me__btn cc-me__btn--fill">I’ve dropped it off</button><p class="cc-me__fnote">Your ride ends when you drop it off.' . ( $c->liable ? '' : ' The repair is on us.' ) . '</p>' );
			} elseif ( 'dispute' === $c->kind ) {
				$h .= $info( 'The crew is looking at both checks and gets back to you. Please keep the bike until then.' );
			}
			return $h;
		}
		if ( $v['check'] ) {
			$give  = 'give' === $v['check'];
			$p     = self::pair( $l );
			$other = self::first( self::rider_name( $give ? $p['receiver']->rider_id : $p['giver']->rider_id ) );
			$h    .= $form( $give ? 'Hand-over check' : 'Receive check', ( $give ? 'Before you hand the bike to ' . $other : 'When you get the bike from ' . $other ) . ': five quick checks. Photos are optional, but they protect you.',
				self::checks_field() . '<label>Anything to add? <small>optional</small><textarea name="note" rows="2"></textarea></label>' . self::photos_field()
				. '<button type="submit" class="cc-me__btn cc-me__btn--fill">Send my check</button><p class="cc-me__fnote">All our bikes run waxed chains: top up with wax-based lube only.</p>', 'check' );
		} elseif ( $v['wait'] ) {
			$h .= $info( $v['wait'] );
		}
		if ( 'out' === $l->status ) {
			$h .= '<button type="button" class="cc-me__btn cc-me__btn--quiet" data-act="issue">Something’s off with the bike?</button>'
				. '<form class="cc-me__form" data-form="issue" hidden><p class="cc-me__ftitle">What’s wrong?</p><p class="cc-me__fnote">The crew has a look and tells you whether to drop it at ' . esc_html( $shop ) . '.</p><label>Tell us<textarea name="note" rows="3" required></textarea></label>' . self::photos_field() . '<button type="submit" class="cc-me__btn cc-me__btn--fill">Send to the crew</button></form>';
		}
		return $h;
	}
}
