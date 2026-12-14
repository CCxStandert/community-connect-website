<?php
/**
 * Getting back to a rider about a new request: another bike, a question, or both (CC_Fleet_Ask).
 * Run on a test site only: wp eval-file wp-content/plugins/cc-fleet/tests/ask-test.php
 * It uses two free bikes, creates requests and removes them again.
 */
global $wpdb;
wp_set_current_user( 1 );
$today = CC_Fleet_Settings::today(); $D = function ( $n ) use ( $today ) { return CC_Fleet_Loans::add_days( $today, $n ); };
$lt = CC_Fleet_Loans::table();
$pass = 0; $fail = 0;
$ok  = function ( $label, $cond ) use ( &$pass, &$fail ) { $cond ? $pass++ : $fail++; echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . "\n"; };
$say = function ( $r ) { return is_wp_error( $r ) ? 'ERROR ' . $r->get_error_message() : (string) $r; };

$quiet = $wpdb->suppress_errors( true ); $wpdb->last_error = '';
$wpdb->get_results( "SELECT swap_from, ask_text, ask_at, ask_reply, ask_reply_at FROM `$lt` LIMIT 1" );
$ok( 'loans table has the five new columns', '' === (string) $wpdb->last_error );
$wpdb->suppress_errors( $quiet );

$free = array();
foreach ( CC_Fleet_Bikes::public_ids() as $b ) {
	if ( 'active' === CC_Fleet_Bikes::get( $b, 'state' ) && ! CC_Fleet_Bikes::assignment( $b ) && ! CC_Fleet_Loans::conflicts( $b, $today, $D( 60 ), 0, true ) && ! CC_Fleet_Bikes::has_open_work( $b ) ) { $free[] = (int) $b; }
	if ( count( $free ) >= 2 ) { break; }
}
if ( count( $free ) < 2 ) { echo "need two free bikes\n"; return; }
list( $A, $B ) = $free;
echo 'asked: ' . CC_Fleet_Bikes::label( $A ) . ' · other: ' . CC_Fleet_Bikes::label( $B ) . "\n";
$rider = $wpdb->get_row( 'SELECT * FROM ' . CC_Fleet_Riders::table() . " WHERE email <> '' AND name <> '' ORDER BY id DESC LIMIT 1" );
$first = strtok( $rider->name, ' ' );
$cap   = array(); add_filter( 'pre_wp_mail', function ( $x, $a ) use ( &$cap ) { $cap[] = ( is_array( $a['to'] ) ? implode( ',', $a['to'] ) : $a['to'] ) . ' :: ' . $a['subject']; return true; }, 10, 2 );
$to    = function ( $needle, $subject ) use ( &$cap ) { foreach ( $cap as $c ) { if ( false !== strpos( $c, $needle ) && false !== strpos( $c, $subject ) ) { return true; } } return false; };
$lids  = array();
$new   = function ( $from, $until, $bike ) use ( $rider, &$lids ) {
	$id = CC_Fleet_Loans::create( array( 'bike_id' => $bike, 'rider_id' => (int) $rider->id, 'start_date' => $from, 'end_date' => $until, 'status' => 'requested', 'plan' => 'A few social rides', 'requested_size' => $bike ? '' : '54' ), true );
	$lids[] = $id;
	return $id;
};
$L = function ( $id ) { return CC_Fleet_Loans::get( $id ); };
$Q = CC_Fleet_Ask::default_question();

/* ---------- 1 · what can be offered ---------- */
$l1   = $new( $D( 3 ), $D( 6 ), $A );
$alts = wp_list_pluck( CC_Fleet_Ask::alternatives( $L( $l1 ) ), 'id' );
$ok( 'the other free bike is offered as an option, the asked one is not', in_array( $B, $alts, true ) && ! in_array( $A, $alts, true ) );
$r = CC_Fleet_Ask::reach( $l1, 0, 'ride', '' );
$ok( 'nothing picked and nothing asked: refused (' . $say( $r ) . ')', is_wp_error( $r ) );
$r = CC_Fleet_Ask::reach( $l1, $A, 'ride', '' );
$ok( 'the same bike and no question: refused', is_wp_error( $r ) && 'requested' === $L( $l1 )->status );

/* ---------- 2 · a question only ---------- */
$cap = array();
$r = CC_Fleet_Ask::reach( $l1, 0, 'ride', $Q, 'See you on the road.' ); echo '  crew: ' . $say( $r ) . "\n";
$ok( 'question only: the request stays a request on the same bike', ! is_wp_error( $r ) && 'requested' === $L( $l1 )->status && (int) $L( $l1 )->bike_id === $A );
$ok( 'the question is on the request and open', $Q === $L( $l1 )->ask_text && CC_Fleet_Ask::question_open( $L( $l1 ) ) && ! CC_Fleet_Ask::is_swap( $L( $l1 ) ) );
$ok( 'the rider gets one mail: ' . implode( ' | ', $cap ), 1 === count( $cap ) && $to( $rider->email, 'A quick question about your request' ) );
$row = CC_Fleet_Ask::row( $L( $l1 ) );
$ok( 'crew app: asked, no answer yet, no swap', $row['ask'] && true === $row['ask']['open'] && '' === $row['ask']['reply'] && null === $row['swap'] );
$ok( 'My rides nudges the rider', false !== strpos( CC_Fleet_Ask::me_line( $L( $l1 ) ), 'cc_ask=1' ) );
$r = CC_Fleet_Ask::answer( $L( $l1 ), '', array(), '' );
$ok( 'an empty answer is refused: ' . $say( $r ), is_wp_error( $r ) && CC_Fleet_Ask::question_open( $L( $l1 ) ) );
$cap = array();
$r = CC_Fleet_Ask::answer( $L( $l1 ), '', array( 'group', 'friends', 'nonsense' ), 'Here for three weeks, keen to join FAR.' );
$ok( 'answered: ' . $L( $l1 )->ask_reply, 'thanks' === $r && false !== strpos( $L( $l1 )->ask_reply, 'Join a Community Connect group ride; Ride with friends or a local club' ) && false !== strpos( $L( $l1 )->ask_reply, 'keen to join FAR' ) && $L( $l1 )->ask_reply_at );
$ok( 'still a request, for the crew to decide', 'requested' === $L( $l1 )->status && ! CC_Fleet_Ask::question_open( $L( $l1 ) ) );
$ok( 'the crew is told, with the answer: ' . implode( ' | ', $cap ), 1 === count( $cap ) && $to( '', $first . ' answered your question' ) );
$r = CC_Fleet_Ask::answer( $L( $l1 ), '', array( 'solo' ), '' );
$ok( 'a second answer is not taken', is_wp_error( $r ) && false === strpos( $L( $l1 )->ask_reply, 'own' ) );
$ok( 'My rides: nothing more to answer', '' === CC_Fleet_Ask::me_line( $L( $l1 ) ) );
$r = CC_Fleet_Loans::set_status( $l1, 'approved', false );
$ok( 'the crew can approve as usual', ! is_wp_error( $r ) && 'approved' === $L( $l1 )->status );
$r = CC_Fleet_Ask::reach( $l1, $B, 'ride', '' );
$ok( 'a confirmed booking cannot be offered another bike this way', is_wp_error( $r ) );
CC_Fleet_Loans::set_status( $l1, 'cancelled', false, true );

/* ---------- 3 · another bike only: yes confirms ---------- */
$l2  = $new( $D( 8 ), $D( 10 ), $A );
$cap = array();
$r   = CC_Fleet_Ask::reach( $l2, $B, 'taken', '' ); echo '  crew: ' . $say( $r ) . "\n";
$ok( 'bike only: offered on the other bike, the asked bike remembered', ! is_wp_error( $r ) && 'offered' === $L( $l2 )->status && (int) $L( $l2 )->bike_id === $B && (string) $A === $L( $l2 )->swap_from && CC_Fleet_Ask::is_swap( $L( $l2 ) ) );
$ok( 'held until a deadline: ' . $L( $l2 )->offer_until, ! empty( $L( $l2 )->offer_until ) && $L( $l2 )->offer_until > current_time( 'mysql' ) );
$ok( 'the other bike is held for those dates', ! CC_Fleet_Loans::is_available( $B, $D( 8 ), $D( 10 ), 0, true ) && CC_Fleet_Loans::is_available( $B, $D( 8 ), $D( 10 ), $l2, true ) );
$ok( 'the rider gets the offer: ' . implode( ' | ', $cap ), 1 === count( $cap ) && $to( $rider->email, 'Another bike for your dates: ' ) );
$row = CC_Fleet_Ask::row( $L( $l2 ) );
$ok( 'crew app: offered instead of ' . ( $row['swap']['from'] ?? '-' ), $row['swap'] && CC_Fleet_Bikes::label( $A ) === $row['swap']['from'] && '' !== $row['swap']['until'] );
$r = CC_Fleet_Ask::answer( $L( $l2 ), '', array(), '' );
$ok( 'neither yes nor no: refused', is_wp_error( $r ) && 'offered' === $L( $l2 )->status );
$cap = array();
$r = CC_Fleet_Ask::answer( $L( $l2 ), 'yes' );
$ok( 'yes with no question: confirmed on the other bike', 'approved' === $r && 'approved' === $L( $l2 )->status && (int) $L( $l2 )->bike_id === $B && '' === $L( $l2 )->swap_from );
$ok( 'the crew is told: ' . implode( ' | ', $cap ), $to( '', $first . ' said yes to ' ) );
CC_Fleet_Loans::set_status( $l2, 'cancelled', false, true );

/* ---------- 4 · another bike and the question: yes comes back to the crew ---------- */
$l3  = $new( $D( 12 ), $D( 14 ), $A );
$cap = array();
$r   = CC_Fleet_Ask::reach( $l3, $B, 'ride', $Q );
$ok( 'both: offered, question open, one mail: ' . implode( ' | ', $cap ), ! is_wp_error( $r ) && 'offered' === $L( $l3 )->status && CC_Fleet_Ask::question_open( $L( $l3 ) ) && 1 === count( $cap ) && $to( $rider->email, 'another bike, and a question' ) );
$r = CC_Fleet_Ask::answer( $L( $l3 ), 'yes', array(), '' );
$ok( 'yes without answering the question: refused (' . $say( $r ) . ')', is_wp_error( $r ) && 'offered' === $L( $l3 )->status );
$cap = array();
$r = CC_Fleet_Ask::answer( $L( $l3 ), 'yes', array( 'event' ), '' );
$ok( 'yes and an answer: back with the crew, on the other bike', 'review' === $r && 'requested' === $L( $l3 )->status && (int) $L( $l3 )->bike_id === $B && '' === $L( $l3 )->swap_from && empty( $L( $l3 )->offer_until ) );
$ok( 'the answer says yes to the bike: ' . $L( $l3 )->ask_reply, 0 === strpos( $L( $l3 )->ask_reply, 'Yes to ' . CC_Fleet_Bikes::get( $B, 'cc_id' ) ) && false !== strpos( $L( $l3 )->ask_reply, 'Ride an event or a race' ) );
$ok( 'the crew is asked to approve: ' . implode( ' | ', $cap ), 1 === count( $cap ) && $to( '', 'said yes to ' . CC_Fleet_Bikes::get( $B, 'cc_id' ) . ' and answered' ) );
$ok( 'not confirmed by the rider’s yes alone', 'approved' !== $L( $l3 )->status );
CC_Fleet_Loans::set_status( $l3, 'cancelled', false, true );

/* ---------- 5 · no ---------- */
$l4 = $new( $D( 16 ), $D( 18 ), $A );
CC_Fleet_Ask::reach( $l4, $B, 'ride', $Q );
$cap = array();
$r = CC_Fleet_Ask::answer( $L( $l4 ), 'no', array(), 'I really want the race bike for the Cycle Tour.' );
$ok( 'no: the request is back on the bike they asked for', 'no' === $r && 'requested' === $L( $l4 )->status && (int) $L( $l4 )->bike_id === $A && '' === $L( $l4 )->swap_from );
$ok( 'the other bike is free again', CC_Fleet_Loans::is_available( $B, $D( 16 ), $D( 18 ), 0, true ) );
$ok( 'their words are kept: ' . $L( $l4 )->ask_reply, 0 === strpos( $L( $l4 )->ask_reply, 'No to ' ) && false !== strpos( $L( $l4 )->ask_reply, 'Cycle Tour' ) );
$ok( 'the crew is told: ' . implode( ' | ', $cap ), $to( '', $first . ' said no to ' ) );

/* ---------- 6 · the waiting list's "pass" on such an offer does not cancel the request ---------- */
$kept = $L( $l4 )->ask_reply;
CC_Fleet_Ask::reach( $l4, $B, 'size', '' );
$r = CC_Fleet_Waitlist::pass( $L( $l4 ) );
$ok( 'pass: back to a request, not cancelled', true === $r && 'requested' === $L( $l4 )->status && (int) $L( $l4 )->bike_id === $A );
$ok( 'an offer without a question leaves the earlier answer on the request', '' !== $kept && $kept === $L( $l4 )->ask_reply );
CC_Fleet_Ask::reach( $l4, $B, 'ride', '' );
$r = CC_Fleet_Ask::answer( $L( $l4 ), 'yes' );
$ok( 'yes to an offer sent after the question was answered: confirmed, no second round', 'approved' === $r && 'approved' === $L( $l4 )->status && (int) $L( $l4 )->bike_id === $B );
CC_Fleet_Loans::set_status( $l4, 'requested', false, true );
$wpdb->update( $lt, array( 'bike_id' => $A ), array( 'id' => $l4 ) );

/* ---------- 7 · no answer in time ---------- */
CC_Fleet_Ask::reach( $l4, $B, 'ride', '' );
$wpdb->update( $lt, array( 'offer_until' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'id' => $l4 ) );
$cap = array();
CC_Fleet_Waitlist::hourly();
$ok( 'ran out: back to a request on the asked bike', 'requested' === $L( $l4 )->status && (int) $L( $l4 )->bike_id === $A && '' === $L( $l4 )->swap_from );
$ok( 'the crew is told, the rider gets no waiting-list mail: ' . implode( ' | ', $cap ), $to( '', 'didn’t answer about' ) && ! $to( $rider->email, '' ) );
$ok( 'they did not land on the waiting list', 'waiting' !== $L( $l4 )->status );

/* ---------- 8 · the crew takes it back ---------- */
CC_Fleet_Ask::reach( $l4, $B, 'ride', '' );
$cap = array();
$r = CC_Fleet_Ask::take_back( $L( $l4 ) ); echo '  crew: ' . $say( $r ) . "\n";
$ok( 'taken back: request on the asked bike, nobody mailed', ! is_wp_error( $r ) && 'requested' === $L( $l4 )->status && (int) $L( $l4 )->bike_id === $A && ! $to( $rider->email, '' ) );
$r = CC_Fleet_Ask::take_back( $L( $l4 ) );
$ok( 'nothing to take back twice', is_wp_error( $r ) );

/* ---------- 9 · a bike that is not free ---------- */
$l5 = $new( $D( 16 ), $D( 18 ), $B );
CC_Fleet_Loans::set_status( $l5, 'approved', false, true );
$r = CC_Fleet_Ask::reach( $l4, $B, 'ride', '' );
$ok( 'a booked bike cannot be offered: ' . $say( $r ), is_wp_error( $r ) && 'requested' === $L( $l4 )->status && (int) $L( $l4 )->bike_id === $A && '' === (string) $L( $l4 )->swap_from );
$ok( 'and it is not in the list of options', ! in_array( $B, wp_list_pluck( CC_Fleet_Ask::alternatives( $L( $l4 ) ), 'id' ), true ) );
CC_Fleet_Loans::set_status( $l5, 'cancelled', false, true );

/* ---------- 10 · a request for any bike in a size ---------- */
$l6 = $new( $D( 20 ), $D( 22 ), 0 );
$r  = CC_Fleet_Ask::reach( $l6, $B, 'ride', '' );
$ok( 'any-bike request: offered, remembered as "no bike asked"', ! is_wp_error( $r ) && CC_Fleet_Ask::is_swap( $L( $l6 ) ) && '0' === $L( $l6 )->swap_from );
CC_Fleet_Ask::answer( $L( $l6 ), 'no' );
$ok( 'no: back to a request without a bike', 'requested' === $L( $l6 )->status && 0 === (int) $L( $l6 )->bike_id );

/* ---------- 10b · the crew approves by hand while the offer is open ---------- */
CC_Fleet_Ask::reach( $l6, $B, 'ride', $Q );
$ok( 'an open offer is not in the waiting list’s offers', ! in_array( (int) $l6, array_map( 'intval', wp_list_pluck( CC_Fleet_Waitlist::offers(), 'id' ) ), true ) );
$r = CC_Fleet_Loans::set_status( $l6, 'approved', false );
$ok( 'approved by hand: booked on the offered bike, the asked bike forgotten', ! is_wp_error( $r ) && 'approved' === $L( $l6 )->status && (int) $L( $l6 )->bike_id === $B && '' === $L( $l6 )->swap_from && ! CC_Fleet_Ask::is_swap( $L( $l6 ) ) );
$ok( 'nothing left for the rider to answer', ! CC_Fleet_Ask::question_open( $L( $l6 ) ) && '' === CC_Fleet_Ask::me_line( $L( $l6 ) ) );
CC_Fleet_Loans::set_status( $l6, 'cancelled', false, true );

/* ---------- 11 · ordinary waiting-list offers are left alone ---------- */
$fake = (object) array( 'status' => 'offered', 'swap_from' => '', 'ask_text' => '', 'ask_reply_at' => null );
$ok( 'a waiting-list offer is not one of these', ! CC_Fleet_Ask::is_swap( $fake ) && ! CC_Fleet_Ask::question_open( $fake ) );

/* ---------- clean up ---------- */
foreach ( $lids as $x ) { $wpdb->delete( $lt, array( 'id' => $x ) ); }
$ok( 'cleaned up: both bikes free', CC_Fleet_Loans::is_available( $A, $D( 1 ), $D( 30 ), 0, true ) && CC_Fleet_Loans::is_available( $B, $D( 1 ), $D( 30 ), 0, true ) );
echo "$pass passed, $fail failed\n";
