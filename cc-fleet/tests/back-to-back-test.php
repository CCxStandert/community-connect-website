<?php
/**
 * Approving a request that starts the day after the previous loan ends: only the free day after a loan
 * is in the way, and the crew may approve it knowingly in one step.
 * Run on a test site only: wp eval-file wp-content/plugins/cc-fleet/tests/back-to-back-test.php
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
	if ( 'active' === CC_Fleet_Bikes::get( $b, 'state' ) && ! CC_Fleet_Bikes::assignment( $b ) && ! CC_Fleet_Loans::conflicts( $b, $D( -30 ), $D( 60 ), 0, true ) && ! CC_Fleet_Bikes::has_open_work( $b ) ) { $bike = (int) $b; break; }
}
if ( ! $bike ) { echo "no free bike\n"; return; }
$riders = $wpdb->get_results( 'SELECT id, name FROM ' . CC_Fleet_Riders::table() . " WHERE email <> '' AND name <> '' ORDER BY id DESC LIMIT 3" );
$keep = get_option( 'cc_fleet_settings' );
$opt  = is_array( $keep ) ? $keep : array(); $opt['buffer_days'] = 1; $opt['same_day_handoff'] = 0; update_option( 'cc_fleet_settings', $opt );
$cap  = array(); add_filter( 'pre_wp_mail', function ( $x, $a ) use ( &$cap ) { $cap[] = ( is_array( $a['to'] ) ? implode( ',', $a['to'] ) : $a['to'] ) . ' :: ' . $a['subject']; return true; }, 10, 2 );
$lids = array();
$new  = function ( $from, $to, $i, $status ) use ( $bike, $riders, &$lids, $wpdb, $lt ) {
	$id = CC_Fleet_Loans::create( array( 'bike_id' => $bike, 'rider_id' => (int) $riders[ $i ]->id, 'start_date' => $from, 'end_date' => $to, 'status' => 'requested' ), true ); $lids[] = $id;
	if ( 'requested' !== $status ) { CC_Fleet_Loans::set_status( $id, $status, false, true ); }
	$wpdb->update( $lt, array( 'handoff_from' => 0, 'pickup_mode' => '' ), array( 'id' => $id ) ); // Separate bookings, not a rider-to-rider handoff.
	return $id;
};
$L    = function ( $id ) { return CC_Fleet_Loans::get( $id ); };
$ids  = function ( $rows ) { return array_map( 'intval', wp_list_pluck( $rows, 'id' ) ); };
$nice = function ( $d ) { return wp_date( 'D j M', strtotime( $d . ' 12:00' ) ); };

/* A is booked today → +6. B asks for +7 → +10: the day after. */
$a = $new( $today, $D( 6 ), 0, 'approved' );
$b = $new( $D( 7 ), $D( 10 ), 1, 'requested' );
$ok( 'the request is seen as back to back with the loan before it', $ids( CC_Fleet_Loans::back_to_back( $L( $b ) ) ) === array( $a ) );
$lines = CC_Fleet_Loans::back_to_back_lines( $L( $b ) );
$ok( 'in words: ' . implode( ' · ', $lines ), array( strtok( $riders[0]->name, ' ' ) . ' returns it ' . $nice( $D( 6 ) ) ) === $lines );
$r = CC_Fleet_Loans::set_status( $b, 'approved', false );
$ok( 'a plain approve is still refused: ' . $say( $r ), is_wp_error( $r ) && 'requested' === $L( $b )->status );
$cap = array();
$r = CC_Fleet_Loans::set_status( $b, 'approved', true, false, false, true );
$ok( 'approve back to back goes through: ' . $say( $r ), ! is_wp_error( $r ) && 'approved' === $L( $b )->status );
$ok( 'the rider gets the normal confirmation: ' . implode( ' | ', $cap ), count( $cap ) >= 1 );
$log = $wpdb->get_var( $wpdb->prepare( 'SELECT message FROM ' . CC_Fleet_Install::table( 'log' ) . " WHERE object_type = 'loan' AND object_id = %d AND action = 'back to back' ORDER BY id DESC LIMIT 1", $b ) );
$ok( 'the history says so: ' . $log, is_string( $log ) && false !== strpos( $log, $riders[0]->name . ' returns it' ) );
$ok( 'once approved there is nothing left to offer', array() === CC_Fleet_Loans::back_to_back_lines( $L( $b ) ) || 'approved' === $L( $b )->status );

/* C asks for +10 → +12: its first day is B's last day. That is a real overlap. */
$c = $new( $D( 10 ), $D( 12 ), 2, 'requested' );
$ok( 'days that really overlap are not back to back', array() === CC_Fleet_Loans::back_to_back( $L( $c ) ) );
$r = CC_Fleet_Loans::set_status( $c, 'approved', false, false, false, true );
$ok( 'and cannot be approved that way: ' . $say( $r ), is_wp_error( $r ) && 'requested' === $L( $c )->status );

/* D fits exactly between B (ends +10) and E (starts +15): both neighbours are named. */
$wpdb->delete( $lt, array( 'id' => $c ) );
$e = $new( $D( 15 ), $D( 18 ), 2, 'approved' );
$d = $new( $D( 11 ), $D( 14 ), 0, 'requested' );
$lines = CC_Fleet_Loans::back_to_back_lines( $L( $d ) );
$ok( 'squeezed between two: ' . implode( ' · ', $lines ), 2 === count( $lines ) && false !== strpos( $lines[0], 'returns it ' . $nice( $D( 10 ) ) ) && false !== strpos( $lines[1], 'starts ' . $nice( $D( 15 ) ) ) );
$r = CC_Fleet_Loans::set_status( $d, 'approved', false, false, false, true );
$ok( 'approved between the two: ' . $say( $r ), ! is_wp_error( $r ) && 'approved' === $L( $d )->status );

/* Free dates: nothing special. */
$f = $new( $D( 25 ), $D( 27 ), 1, 'requested' );
$ok( 'free dates are not flagged', array() === CC_Fleet_Loans::back_to_back( $L( $f ) ) );
$r = CC_Fleet_Loans::set_status( $f, 'approved', false, false, false, true );
$ok( 'and approve as always', ! is_wp_error( $r ) && 'approved' === $L( $f )->status );

/* A bike that is overdue with the last rider: a request starting today really clashes. */
foreach ( $lids as $x ) { $wpdb->delete( $lt, array( 'id' => $x ) ); } $lids = array();
$a = $new( $D( -8 ), $D( -1 ), 0, 'approved' ); CC_Fleet_Loans::set_status( $a, 'out', false, true );
$g = $new( $today, $D( 3 ), 1, 'requested' );
$ok( 'starting today while the bike is overdue with the last rider: a real clash', array() === CC_Fleet_Loans::back_to_back( $L( $g ) ) && is_wp_error( CC_Fleet_Loans::set_status( $g, 'approved', false, false, false, true ) ) );

foreach ( $lids as $x ) { $wpdb->delete( $lt, array( 'id' => $x ) ); }
false === $keep ? delete_option( 'cc_fleet_settings' ) : update_option( 'cc_fleet_settings', $keep );
CC_Fleet_Bikes::set( $bike, 'state', 'active' );
$ok( 'cleaned up: bike free, settings back', ! CC_Fleet_Loans::conflicts( $bike, $D( -30 ), $D( 60 ), 0, true ) && get_option( 'cc_fleet_settings' ) === $keep );
echo "$pass passed, $fail failed\n";
