<?php
/**
 * Back date: a bike in the workshop (or blocked by the crew) can be booked by the crew from its back date on.
 * Run on a test site only: wp eval-file wp-content/plugins/cc-fleet/tests/back-date-test.php
 * It uses one free bike, creates a task, a shop job and two loans, and removes them again.
 */
global $wpdb;
$today = CC_Fleet_Settings::today(); $D = function ( $n ) use ( $today ) { return CC_Fleet_Loans::add_days( $today, $n ); };
$lt = CC_Fleet_Loans::table();
$ok = function ( $label, $cond ) { echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . "\n"; };
// a published, active bike with no loans in the next 60 days
$bike = 0;
foreach ( CC_Fleet_Bikes::public_ids() as $b ) {
	if ( 'active' === CC_Fleet_Bikes::get( $b, 'state' ) && ! CC_Fleet_Bikes::assignment( $b ) && ! CC_Fleet_Loans::conflicts( $b, $today, $D( 60 ), 0, true ) && ! CC_Fleet_Bikes::has_open_work( $b ) ) { $bike = $b; break; }
}
echo 'bike: ' . CC_Fleet_Bikes::label( $bike ) . " (#$bike)\n";
$cap = array(); add_filter( 'pre_wp_mail', function ( $x, $a ) use ( &$cap ) { $cap[] = $a['subject']; return true; }, 10, 2 );

$r = CC_Fleet_Bikes::set_back_date( $bike, $D( 5 ) ); echo '  ' . ( is_wp_error( $r ) ? $r->get_error_message() : $r ) . "\n";
$ok( 'block puts the bike in the workshop state', 'workshop' === CC_Fleet_Bikes::get( $bike, 'state' ) && $D( 5 ) === CC_Fleet_Bikes::back_date( $bike ) );
$ok( 'riders: not available even after the date', ! CC_Fleet_Loans::is_available( $bike, $D( 6 ), $D( 8 ) ) );
$ok( 'crew: not available before the date', ! CC_Fleet_Loans::is_available( $bike, $D( 4 ), $D( 8 ), 0, true ) );
$ok( 'crew: available from the date', CC_Fleet_Loans::is_available( $bike, $D( 5 ), $D( 8 ), 0, true ) );
$ok( 'crew list has it, public list does not', in_array( $bike, CC_Fleet_Loans::available_bikes( $D( 6 ), $D( 8 ), '', true ), true ) && ! in_array( $bike, CC_Fleet_Loans::available_bikes( $D( 6 ), $D( 8 ) ), true ) );
$rider = (int) $wpdb->get_var( 'SELECT id FROM ' . CC_Fleet_Riders::table() . " WHERE email <> '' ORDER BY id DESC LIMIT 1" );
$early = CC_Fleet_Loans::create( array( 'bike_id' => $bike, 'rider_id' => $rider, 'start_date' => $D( 3 ), 'end_date' => $D( 4 ), 'status' => 'requested' ) );
$res = CC_Fleet_Loans::set_status( $early, 'approved', false );
$ok( 'approve before the date is refused: ' . ( is_wp_error( $res ) ? $res->get_error_message() : 'no error' ), is_wp_error( $res ) && 'cc_blocked' === $res->get_error_code() );
$wpdb->delete( $lt, array( 'id' => $early ) );
$late = CC_Fleet_Loans::create( array( 'bike_id' => $bike, 'rider_id' => $rider, 'start_date' => $D( 6 ), 'end_date' => $D( 8 ), 'status' => 'requested' ) );
$res = CC_Fleet_Loans::set_status( $late, 'approved', false );
$ok( 'approve after the date works', true === $res && 'approved' === CC_Fleet_Loans::get( $late )->status );
// block with no work ends by itself
update_post_meta( $bike, '_cc_back_date', $today );
CC_Fleet_Bikes::daily_back();
$ok( 'a block with no work ends on its date', 'active' === CC_Fleet_Bikes::get( $bike, 'state' ) && '' === (string) get_post_meta( $bike, '_cc_back_date', true ) );
// workshop job: shop gives a date
$mid = CC_Fleet_Records::save( 'maintenance', array( 'bike_id' => $bike, 'description' => 'Test: rear brake', 'status' => 'scheduled', 'work_date' => $today, 'type' => 'repair' ) );
echo '  maintenance: ' . ( is_wp_error( $mid ) ? $mid->get_error_message() : '#' . $mid ) . "\n";
CC_Fleet_Records::sync_bike_state( $mid );
$jid = CC_Fleet_Workshop::send( $mid );
$job = CC_Fleet_Workshop::get( $jid );
$shop = get_users( array( 'role' => 'cc_bike_shop', 'number' => 1 ) );
if ( ! $shop ) { $uid = wp_insert_user( array( 'user_login' => 'shoptest', 'user_pass' => wp_generate_password(), 'user_email' => 'shoptest@example.org', 'role' => 'cc_bike_shop' ) ); $shop = array( get_userdata( $uid ) ); }
wp_set_current_user( $shop[0]->ID );
$r = CC_Fleet_Workshop::act( $job, 'eta', array( 'date' => $D( 2 ) ) );
$ok( 'shop cannot give a date before the bike is in: ' . ( is_wp_error( $r ) ? $r->get_error_message() : $r ), is_wp_error( $r ) );
CC_Fleet_Workshop::act( $job, 'received' ); $job = CC_Fleet_Workshop::get( $jid );
$cap = array();
$r = CC_Fleet_Workshop::act( $job, 'eta', array( 'date' => $D( 2 ) ) ); echo '  shop: ' . ( is_wp_error( $r ) ? $r->get_error_message() : $r ) . "\n";
$ok( 'shop date saved, no crew mail when in time', $D( 2 ) === CC_Fleet_Bikes::back_date( $bike ) && ! $cap );
$r = CC_Fleet_Workshop::act( $job, 'eta', array( 'date' => $D( 9 ) ) ); echo '  shop: ' . ( is_wp_error( $r ) ? $r->get_error_message() : $r ) . "\n";
$ok( 'date after the next booking mails the crew: ' . implode( ' | ', $cap ), 1 === count( $cap ) );
$row = CC_Fleet_Workshop::row( CC_Fleet_Workshop::get( $jid ) );
$ok( 'job row carries ready + late flag', $D( 9 ) === $row['ready'] && true === $row['readyLate'] );
wp_set_current_user( 1 );
// stale date with open work: stays blocked, one note the day after
update_post_meta( $bike, '_cc_back_date', $D( -1 ) ); $cap = array();
$l = CC_Fleet_Bikes::daily_back();
$ok( 'past its date with open work: stays in the workshop, crew noted: ' . implode( ' | ', $cap ), 'workshop' === CC_Fleet_Bikes::get( $bike, 'state' ) && 1 === count( $l ) && ! CC_Fleet_Bikes::crew_can_book( $bike, $D( 3 ) ) );
echo '  label: ' . CC_Fleet_Bikes::back_label( $bike ) . "\n";
// clean up
$wpdb->delete( $lt, array( 'id' => $late ) );
$wpdb->delete( CC_Fleet_Workshop::table(), array( 'id' => $jid ) );
$wpdb->delete( CC_Fleet_Records::table( 'maintenance' ), array( 'id' => $mid ) );
CC_Fleet_Bikes::set( $bike, 'state', 'active' );
$ok( 'cleaned up: active, no date', 'active' === CC_Fleet_Bikes::get( $bike, 'state' ) && '' === (string) get_post_meta( $bike, '_cc_back_date', true ) && ! CC_Fleet_Bikes::has_open_work( $bike ) );
