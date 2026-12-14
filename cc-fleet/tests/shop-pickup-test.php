<?php
/**
 * The next rider collects at the bike shop: the crew sets it on the job, the shop presses "Handed over",
 * the rider confirms in My rides. Both together close the job, put the bike in service and start the loan.
 * Run on a test site only: wp eval-file wp-content/plugins/cc-fleet/tests/shop-pickup-test.php
 * It uses one free bike, creates tasks, shop jobs and loans, and removes them again.
 */
global $wpdb;
$today = CC_Fleet_Settings::today(); $D = function ( $n ) use ( $today ) { return CC_Fleet_Loans::add_days( $today, $n ); };
$lt = CC_Fleet_Loans::table(); $jt = CC_Fleet_Workshop::table(); $mt = CC_Fleet_Records::table( 'maintenance' );
$pass = 0; $fail = 0;
$ok = function ( $label, $cond ) use ( &$pass, &$fail ) { $cond ? $pass++ : $fail++; echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . "\n"; };
$say = function ( $r ) { return is_wp_error( $r ) ? 'ERROR ' . $r->get_error_message() : (string) $r; };

$bike = 0;
foreach ( CC_Fleet_Bikes::public_ids() as $b ) {
	if ( 'active' === CC_Fleet_Bikes::get( $b, 'state' ) && ! CC_Fleet_Bikes::assignment( $b ) && ! CC_Fleet_Loans::conflicts( $b, $today, $D( 60 ), 0, true ) && ! CC_Fleet_Bikes::has_open_work( $b ) ) { $bike = $b; break; }
}
if ( ! $bike ) { echo "no free bike\n"; return; }
echo 'bike: ' . CC_Fleet_Bikes::label( $bike ) . " (#$bike)\n";
$quiet = $wpdb->suppress_errors( true ); $wpdb->last_error = '';
$wpdb->get_results( "SELECT pickup_loan, handed_at, handed_by, confirmed_at FROM `$jt` LIMIT 1" );
$ok( 'job table has the four new columns', '' === (string) $wpdb->last_error );
$wpdb->suppress_errors( $quiet );

$shop = get_users( array( 'role' => 'cc_bike_shop', 'number' => 1 ) );
$made = 0;
if ( ! $shop ) { $made = wp_insert_user( array( 'user_login' => 'shoptest', 'user_pass' => wp_generate_password(), 'user_email' => 'shoptest@example.org', 'role' => 'cc_bike_shop' ) ); $shop = array( get_userdata( $made ) ); }
$shop_id = (int) $shop[0]->ID;
$crew_id = 1;
$rider   = $wpdb->get_row( 'SELECT * FROM ' . CC_Fleet_Riders::table() . " WHERE email <> '' AND name <> '' ORDER BY id DESC LIMIT 1" );
$first   = strtok( $rider->name, ' ' );
$cap     = array(); add_filter( 'pre_wp_mail', function ( $x, $a ) use ( &$cap ) { $cap[] = ( is_array( $a['to'] ) ? implode( ',', $a['to'] ) : $a['to'] ) . ' :: ' . $a['subject']; return true; }, 10, 2 );
$to      = function ( $needle, $subject ) use ( &$cap ) { foreach ( $cap as $c ) { if ( false !== strpos( $c, $needle ) && false !== strpos( $c, $subject ) ) { return true; } } return false; };
$as      = function ( $uid ) { wp_set_current_user( $uid ); };
$mids = array(); $jids = array(); $lids = array(); $exp = array();

// A job with a confirmed next booking. Returns array( job id, loan id ).
$setup = function ( $from, $until, $status = 'approved' ) use ( $bike, $rider, $today, &$mids, &$jids, &$lids, $as, $crew_id, $wpdb, $lt ) {
	$as( $crew_id );
	CC_Fleet_Bikes::set( $bike, 'state', 'active' );
	$lid = CC_Fleet_Loans::create( array( 'bike_id' => $bike, 'rider_id' => (int) $rider->id, 'start_date' => $from, 'end_date' => $until, 'status' => 'requested' ) );
	if ( 'approved' === $status ) { CC_Fleet_Loans::set_status( $lid, 'approved', false, true ); }
	$mid = CC_Fleet_Records::save( 'maintenance', array( 'bike_id' => $bike, 'description' => 'Test: brake check', 'status' => 'scheduled', 'work_date' => $today, 'type' => 'repair' ) );
	$jid = CC_Fleet_Workshop::send( $mid );
	$mids[] = $mid; $jids[] = $jid; $lids[] = $lid;
	return array( $jid, $lid );
};
$job  = function ( $jid ) { return CC_Fleet_Workshop::get( $jid ); };
$loan = function ( $lid ) { return CC_Fleet_Loans::get( $lid ); };
$fix  = function ( $jid ) use ( $as, $shop_id, $job, &$exp ) {
	$as( $shop_id );
	CC_Fleet_Workshop::act( $job( $jid ), 'received' );
	$r = CC_Fleet_Workshop::act( $job( $jid ), 'fixed', array( 'amount' => '300', 'invoice' => 'T-1', 'note' => 'Pads replaced' ) );
	if ( $job( $jid )->expense_id ) { $exp[] = (int) $job( $jid )->expense_id; }
	return $r;
};

/* ---------- 1 · setting it ---------- */
list( $j1, $l1 ) = $setup( $D( 3 ), $D( 6 ), 'requested' );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'pickup' );
$ok( 'no confirmed booking: refused (' . $say( $r ) . ')', is_wp_error( $r ) );
CC_Fleet_Loans::set_status( $l1, 'approved', false, true );
$row = CC_Fleet_Workshop::row( $job( $j1 ) );
$ok( 'crew sees who could collect: ' . ( $row['pickupNext']['first'] ?? '-' ), null === $row['pickup'] && $row['pickupNext'] && (int) $row['pickupNext']['loan'] === (int) $l1 && $first === $row['pickupNext']['first'] );
$as( $shop_id );
$row = CC_Fleet_Workshop::row( $job( $j1 ) );
$ok( 'the shop does not see the next rider before it is set', null === $row['pickup'] && null === $row['pickupNext'] );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'pickup' );
$ok( 'the shop cannot set it', is_wp_error( $r ) && ! $job( $j1 )->pickup_loan );
$as( $crew_id ); $cap = array();
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'pickup' ); echo '  crew: ' . $say( $r ) . "\n";
$ok( 'crew sets it: the job knows the loan', ! is_wp_error( $r ) && (int) $job( $j1 )->pickup_loan === (int) $l1 );
$ok( 'the loan’s pick-up is the shop: ' . $loan( $l1 )->pickup_place, 'address' === $loan( $l1 )->pickup_mode && 0 === strpos( $loan( $l1 )->pickup_place, CC_Fleet_Handover::shop_name() ) );
$ok( 'rider is emailed the pick-up: ' . implode( ' | ', $cap ), $to( $rider->email, 'Your pick-up: ' ) );
$ok( 'shop is emailed who collects', $to( $shop[0]->user_email, $first . ' collects ' ) );
$ok( 'exactly two mails', 2 === count( $cap ) );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'pickup' );
$ok( 'setting it twice changes nothing: ' . $say( $r ), ! is_wp_error( $r ) && 2 === count( $cap ) );
$as( $shop_id );
$row = CC_Fleet_Workshop::row( $job( $j1 ) );
$ok( 'the shop now sees the name only', $row['pickup'] && $rider->name === $row['pickup']['name'] && ! array_diff( array_keys( $row['pickup'] ), array( 'loan', 'name', 'first', 'start', 'handed', 'confirmed' ) ) );
$html = CC_Fleet_Workshop::rider_block( $loan( $l1 ) );
$ok( 'My rides before it is fixed: told to wait, no button', false !== strpos( $html, 'We email you when it is ready' ) && false === strpos( $html, '<form' ) );

/* ---------- 2 · not before it is fixed ---------- */
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'handed' );
$ok( 'shop cannot hand over before it is fixed', is_wp_error( $r ) && ! $job( $j1 )->handed_at );
$r = CC_Fleet_Workshop::rider_confirm( $loan( $l1 ) );
$ok( 'rider cannot confirm before it is fixed: ' . $say( $r ), is_wp_error( $r ) && ! $job( $j1 )->confirmed_at );

/* ---------- 3 · fixed, then shop first, rider second ---------- */
$cap = array();
$r = $fix( $j1 ); echo '  shop: ' . $say( $r ) . "\n";
$ok( 'fixed: the rider is told it is ready', 'fixed' === $job( $j1 )->status && $to( $rider->email, 'Ready to collect: ' ) );
$ok( 'fixed: the crew is told the rider collects, not them', $to( '', 'Ready at the shop, ' . $first . ' collects: ' ) && ! $to( 'crew', 'Ready to collect: ' ) );
$ok( 'fixed: the shop is told to press Handed over', ! is_wp_error( $r ) && false !== strpos( (string) $r, 'Handed over' ) );
$html = CC_Fleet_Workshop::rider_block( $loan( $l1 ) );
$ok( 'My rides when ready: the button', false !== strpos( $html, 'data-form="collected"' ) && false !== strpos( $html, 'I’ve collected the bike' ) && false !== strpos( $html, 'Ready to collect at' ) );
$as( $crew_id );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'collected' );
$ok( 'crew “collected” is refused while the rider collects: ' . $say( $r ), is_wp_error( $r ) && 'fixed' === $job( $j1 )->status );
$as( $shop_id ); $cap = array();
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'pickup_done' );
$ok( 'the shop cannot close it for both', is_wp_error( $r ) && 'fixed' === $job( $j1 )->status );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'handed' ); echo '  shop: ' . $say( $r ) . "\n";
$ok( 'shop hands over: noted, job still open, loan not started', ! is_wp_error( $r ) && $job( $j1 )->handed_at && (int) $job( $j1 )->handed_by === $shop_id && 'fixed' === $job( $j1 )->status && 'approved' === $loan( $l1 )->status );
$ok( 'rider is asked to confirm, crew is told: ' . implode( ' | ', $cap ), $to( $rider->email, 'Please confirm: you have' ) && $to( '', 'Handed over at the shop: ' ) && 2 === count( $cap ) );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'handed' );
$ok( 'a second press sends nothing', ! is_wp_error( $r ) && 2 === count( $cap ) );
$html = CC_Fleet_Workshop::rider_block( $loan( $l1 ) );
$ok( 'My rides after the shop’s click: “Confirm: you have the bike”', false !== strpos( $html, 'Confirm: you have the bike' ) && false !== strpos( $html, 'data-form="collected"' ) );
$row = CC_Fleet_Workshop::row( $job( $j1 ) );
$ok( 'job row: handed yes, confirmed no', true === $row['pickup']['handed'] && false === $row['pickup']['confirmed'] );
wp_set_current_user( 0 ); $cap = array();
$r = CC_Fleet_Workshop::rider_confirm( $loan( $l1 ) ); echo '  rider: ' . $say( $r ) . "\n";
$m = CC_Fleet_Records::get( 'maintenance', $mids[0] );
$ok( 'rider confirms: job collected, task completed', ! is_wp_error( $r ) && 'collected' === $job( $j1 )->status && 'completed' === $m->status );
$ok( 'bike back in service', 'active' === CC_Fleet_Bikes::get( $bike, 'state' ) );
$ok( 'the loan has started', 'out' === $loan( $l1 )->status );
$ok( 'crew gets one closing mail: ' . implode( ' | ', $cap ), 1 === count( $cap ) && $to( '', 'Collected at the shop: ' ) );
$ok( 'My rides afterwards: nothing more to do', '' === CC_Fleet_Workshop::rider_block( $loan( $l1 ) ) );
$as( $crew_id );
$row = CC_Fleet_Workshop::row( $job( $j1 ) );
$ok( 'closed job offers nothing more', null === $row['pickupNext'] );
CC_Fleet_Loans::set_status( $l1, 'returned', false, true );

/* ---------- 4 · rider first, shop second ---------- */
list( $j2, $l2 ) = $setup( $D( 8 ), $D( 10 ) );
CC_Fleet_Workshop::act( $job( $j2 ), 'pickup' );
$fix( $j2 );
wp_set_current_user( 0 ); $cap = array();
$r = CC_Fleet_Workshop::rider_confirm( $loan( $l2 ) ); echo '  rider: ' . $say( $r ) . "\n";
$ok( 'rider first: noted, job still open, loan not started', ! is_wp_error( $r ) && $job( $j2 )->confirmed_at && ! $job( $j2 )->handed_at && 'fixed' === $job( $j2 )->status && 'approved' === $loan( $l2 )->status );
$ok( 'shop is asked to confirm, crew is told: ' . implode( ' | ', $cap ), $to( $shop[0]->user_email, 'says they have' ) && $to( '', 'Rider confirmed, shop has not yet' ) && 2 === count( $cap ) );
$html = CC_Fleet_Workshop::rider_block( $loan( $l2 ) );
$ok( 'My rides: waiting for the shop, no button', false !== strpos( $html, 'Waiting for' ) && false === strpos( $html, '<form' ) );
$r = CC_Fleet_Workshop::rider_confirm( $loan( $l2 ) );
$ok( 'a second confirm sends nothing', ! is_wp_error( $r ) && 2 === count( $cap ) );
$as( $shop_id ); $cap = array();
$r = CC_Fleet_Workshop::act( $job( $j2 ), 'handed' ); echo '  shop: ' . $say( $r ) . "\n";
$ok( 'shop second: everything closes and the loan starts', ! is_wp_error( $r ) && 'collected' === $job( $j2 )->status && 'out' === $loan( $l2 )->status && 'active' === CC_Fleet_Bikes::get( $bike, 'state' ) );
$ok( 'one closing mail to the crew, none to the rider', 1 === count( $cap ) && $to( '', 'Collected at the shop: ' ) && ! $to( $rider->email, '' ) );
$as( $crew_id ); CC_Fleet_Loans::set_status( $l2, 'returned', false, true );

/* ---------- 5 · the crew closes it, and takes it back ---------- */
list( $j3, $l3 ) = $setup( $D( 12 ), $D( 14 ) );
CC_Fleet_Workshop::act( $job( $j3 ), 'pickup' );
$r = CC_Fleet_Workshop::act( $job( $j3 ), 'pickup_done' );
$ok( 'crew cannot close it before it is fixed', is_wp_error( $r ) );
$fix( $j3 ); $as( $crew_id ); $cap = array();
$r = CC_Fleet_Workshop::act( $job( $j3 ), 'pickup_done' ); echo '  crew: ' . $say( $r ) . "\n";
$ok( 'crew closes it for both: job collected, loan out', ! is_wp_error( $r ) && 'collected' === $job( $j3 )->status && $job( $j3 )->handed_at && $job( $j3 )->confirmed_at && 'out' === $loan( $l3 )->status );
CC_Fleet_Loans::set_status( $l3, 'returned', false, true );

list( $j4, $l4 ) = $setup( $D( 16 ), $D( 18 ) );
CC_Fleet_Workshop::act( $job( $j4 ), 'pickup' );
$fix( $j4 );
$as( $shop_id ); CC_Fleet_Workshop::act( $job( $j4 ), 'handed' );
$r = CC_Fleet_Workshop::act( $job( $j4 ), 'pickup_off' );
$ok( 'the shop cannot take it back', is_wp_error( $r ) && (int) $job( $j4 )->pickup_loan === (int) $l4 );
$as( $crew_id ); $cap = array();
$r = CC_Fleet_Workshop::act( $job( $j4 ), 'pickup_off' ); echo '  crew: ' . $say( $r ) . "\n";
$ok( 'crew collects instead: the job forgets the rider and the clicks', ! is_wp_error( $r ) && ! (int) $job( $j4 )->pickup_loan && ! $job( $j4 )->handed_at && ! $job( $j4 )->confirmed_at );
$ok( 'the loan’s pick-up is open again', '' === $loan( $l4 )->pickup_mode && '' === $loan( $l4 )->pickup_place && 'approved' === $loan( $l4 )->status );
$ok( 'rider and shop are told: ' . implode( ' | ', $cap ), $to( $rider->email, 'Change of plan' ) && $to( $shop[0]->user_email, 'the crew collects' ) && 2 === count( $cap ) );
$ok( 'My rides: no shop block any more', '' === CC_Fleet_Workshop::rider_block( $loan( $l4 ) ) );
$r = CC_Fleet_Workshop::rider_confirm( $loan( $l4 ) );
$ok( 'rider can no longer confirm', is_wp_error( $r ) );
$r = CC_Fleet_Workshop::act( $job( $j4 ), 'collected' );
$ok( 'now the crew can collect as before', ! is_wp_error( $r ) && 'collected' === $job( $j4 )->status && 'approved' === $loan( $l4 )->status );
$wpdb->delete( $lt, array( 'id' => $l4 ) );

/* ---------- 6 · the booking falls away ---------- */
list( $j5, $l5 ) = $setup( $D( 20 ), $D( 22 ) );
CC_Fleet_Workshop::act( $job( $j5 ), 'pickup' );
$fix( $j5 ); $as( $crew_id );
$cap = array();
CC_Fleet_Loans::set_status( $l5, 'cancelled', false, true );
$row = CC_Fleet_Workshop::row( $job( $j5 ) );
$ok( 'cancelled booking: nobody collects at the shop any more', null === $row['pickup'] && ! (int) $job( $j5 )->pickup_loan );
$ok( 'the shop is told the crew collects, the rider gets no extra mail: ' . implode( ' | ', $cap ), $to( $shop[0]->user_email, 'the crew collects' ) && ! $to( $rider->email, 'Change of plan' ) );
$as( $shop_id );
$r = CC_Fleet_Workshop::act( $job( $j5 ), 'handed' );
$ok( 'the shop cannot hand over to a cancelled booking', is_wp_error( $r ) && ! $job( $j5 )->handed_at );
$as( $crew_id );
$r = CC_Fleet_Workshop::act( $job( $j5 ), 'collected' );
$ok( 'the crew collects it as before', ! is_wp_error( $r ) && 'collected' === $job( $j5 )->status );

/* ---------- 7 · a job that is cancelled ---------- */
list( $j6, $l6 ) = $setup( $D( 24 ), $D( 26 ) );
CC_Fleet_Workshop::act( $job( $j6 ), 'pickup' ); $cap = array();
$r = CC_Fleet_Workshop::act( $job( $j6 ), 'cancel' );
$ok( 'cancelling the job tells the rider and frees the pick-up: ' . implode( ' | ', $cap ), ! is_wp_error( $r ) && 'cancelled' === $job( $j6 )->status && $to( $rider->email, 'Change of plan' ) && '' === $loan( $l6 )->pickup_place );

/* ---------- clean up ---------- */
foreach ( $lids as $x ) { $wpdb->delete( $lt, array( 'id' => $x ) ); }
foreach ( $jids as $x ) { $wpdb->delete( $jt, array( 'id' => $x ) ); }
foreach ( $mids as $x ) { $wpdb->delete( $mt, array( 'id' => $x ) ); }
if ( class_exists( 'CC_Fleet_Expenses' ) ) { foreach ( array_filter( $exp ) as $x ) { $wpdb->delete( CC_Fleet_Expenses::table(), array( 'id' => $x ) ); } }
CC_Fleet_Bikes::set( $bike, 'state', 'active' ); delete_post_meta( $bike, '_cc_back_date' );
if ( $made ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $made ); }
$ok( 'cleaned up: active, no open work', 'active' === CC_Fleet_Bikes::get( $bike, 'state' ) && ! CC_Fleet_Bikes::has_open_work( $bike ) );
echo "$pass passed, $fail failed\n";
