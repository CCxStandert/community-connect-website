<?php
/**
 * Handing over a confirmed booking when the next confirmed booking sits right behind it (inside the
 * free day after a loan). The handover must go through; a bike still out with someone else must not.
 * Run on a test site only: wp eval-file wp-content/plugins/cc-fleet/tests/handover-overlap-test.php
 * It uses one free bike, creates loans and removes them again, and puts the settings back.
 */
global $wpdb;
wp_set_current_user( 1 );
$today = CC_Fleet_Settings::today(); $D = function ( $n ) use ( $today ) { return CC_Fleet_Loans::add_days( $today, $n ); };
$lt = CC_Fleet_Loans::table();
$pass = 0; $fail = 0;
$ok  = function ( $label, $cond ) use ( &$pass, &$fail ) { $cond ? $pass++ : $fail++; echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . "\n"; };
$say = function ( $r ) { return is_wp_error( $r ) ? 'ERROR ' . $r->get_error_message() : 'ok'; };

$bike = 0;
foreach ( CC_Fleet_Bikes::public_ids() as $b ) {
	if ( 'active' === CC_Fleet_Bikes::get( $b, 'state' ) && ! CC_Fleet_Bikes::assignment( $b ) && ! CC_Fleet_Loans::conflicts( $b, CC_Fleet_Loans::add_days( $today, -30 ), $D( 60 ), 0, true ) && ! CC_Fleet_Bikes::has_open_work( $b ) ) { $bike = (int) $b; break; }
}
if ( ! $bike ) { echo "no free bike\n"; return; }
$riders = $wpdb->get_col( 'SELECT id FROM ' . CC_Fleet_Riders::table() . " WHERE email <> '' AND name <> '' ORDER BY id DESC LIMIT 3" );
$opt  = get_option( 'cc_fleet_settings' ); $keep = $opt;
$opt  = is_array( $opt ) ? $opt : array(); $opt['buffer_days'] = 1; $opt['same_day_handoff'] = 0; update_option( 'cc_fleet_settings', $opt );
$ok( 'one free day after each loan is set for this test', 1 === (int) CC_Fleet_Settings::all()['buffer_days'] );
add_filter( 'pre_wp_mail', '__return_true' );
$lids = array();
$new  = function ( $from, $to, $rider, $status ) use ( $bike, &$lids ) {
	$id = CC_Fleet_Loans::create( array( 'bike_id' => $bike, 'rider_id' => (int) $rider, 'start_date' => $from, 'end_date' => $to, 'status' => 'requested' ), true ); $lids[] = $id;
	if ( 'requested' !== $status ) { CC_Fleet_Loans::set_status( $id, $status, false, true ); }
	return $id;
};
$L = function ( $id ) { return CC_Fleet_Loans::get( $id ); };

/* The case from the crew app: A today → +6, B approved from +7 (the day after A ends). */
$a = $new( $today, $D( 6 ), $riders[0], 'approved' );
$b = $new( $D( 7 ), $D( 19 ), $riders[1], 'approved' );
$wpdb->update( $lt, array( 'handoff_from' => 0, 'pickup_mode' => '' ), array( 'id' => $b ) ); // Two separate bookings, not a rider-to-rider handoff.
$ok( 'the two bookings do sit inside each other’s free day', (bool) CC_Fleet_Loans::conflicts( $bike, $today, $D( 6 ), $a, false ) );
$r = CC_Fleet_Loans::set_status( $a, 'out', false );
$ok( 'handing over the first one goes through: ' . $say( $r ), ! is_wp_error( $r ) && 'out' === $L( $a )->status );
$r = CC_Fleet_Loans::set_status( $a, 'approved', false );
$ok( 'undoing the handover goes through too: ' . $say( $r ), ! is_wp_error( $r ) && 'approved' === $L( $a )->status );
CC_Fleet_Loans::set_status( $a, 'out', false );

/* Approving something new into the gap is still refused. */
$c = $new( $D( 6 ), $D( 8 ), $riders[2], 'requested' );
$r = CC_Fleet_Loans::set_status( $c, 'approved', false );
$ok( 'a new request on top of both is still refused: ' . $say( $r ), is_wp_error( $r ) && 'requested' === $L( $c )->status );
$wpdb->delete( $lt, array( 'id' => $c ) );

/* The bike is still out with A: B cannot be handed over. */
$wpdb->update( $lt, array( 'start_date' => CC_Fleet_Loans::add_days( $today, -9 ), 'end_date' => CC_Fleet_Loans::add_days( $today, -1 ) ), array( 'id' => $a ) );
$wpdb->update( $lt, array( 'start_date' => $today, 'end_date' => $D( 5 ) ), array( 'id' => $b ) );
$r = CC_Fleet_Loans::set_status( $b, 'out', false );
$ok( 'a bike that is still out with the last rider is not handed over: ' . $say( $r ), is_wp_error( $r ) && 'approved' === $L( $b )->status && false !== strpos( $r->get_error_message(), 'still out with' ) && false !== strpos( $r->get_error_message(), '#' . $a ) );
CC_Fleet_Loans::set_status( $a, 'returned', false, true );
$r = CC_Fleet_Loans::set_status( $b, 'out', false );
$ok( 'once that one is back, it goes out: ' . $say( $r ), ! is_wp_error( $r ) && 'out' === $L( $b )->status );

/* A request cannot skip approval by this route. */
$d = $new( $D( 30 ), $D( 33 ), $riders[2], 'requested' );
$r = CC_Fleet_Loans::set_status( $d, 'out', false );
$ok( 'a request still cannot be handed over without approval', is_wp_error( $r ) && 'requested' === $L( $d )->status );

foreach ( $lids as $x ) { $wpdb->delete( $lt, array( 'id' => $x ) ); }
false === $keep ? delete_option( 'cc_fleet_settings' ) : update_option( 'cc_fleet_settings', $keep );
CC_Fleet_Bikes::set( $bike, 'state', 'active' );
$ok( 'cleaned up: bike free, settings back', ! CC_Fleet_Loans::conflicts( $bike, CC_Fleet_Loans::add_days( $today, -30 ), $D( 60 ), 0, true ) && get_option( 'cc_fleet_settings' ) === $keep );
echo "$pass passed, $fail failed\n";
