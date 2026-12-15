<?php
/**
 * Finished at the bike shop without the invoice: "ready" marks the bike ready to collect, "invoice" adds
 * the invoice later, also after the crew has collected the bike.
 * Run on a test site only: wp eval-file wp-content/plugins/cc-fleet/tests/shop-ready-test.php
 * It uses one free bike, creates tasks, shop jobs, a loan and expenses, and removes them again.
 */
global $wpdb;
$today = CC_Fleet_Settings::today(); $D = function ( $n ) use ( $today ) { return CC_Fleet_Loans::add_days( $today, $n ); };
$lt = CC_Fleet_Loans::table(); $jt = CC_Fleet_Workshop::table(); $mt = CC_Fleet_Records::table( 'maintenance' );
$pass = 0; $fail = 0;
$ok  = function ( $label, $cond ) use ( &$pass, &$fail ) { $cond ? $pass++ : $fail++; echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . "\n"; };
$say = function ( $r ) { return is_wp_error( $r ) ? 'ERROR ' . $r->get_error_message() : (string) $r; };

$bike = 0;
foreach ( CC_Fleet_Bikes::public_ids() as $b ) {
	if ( 'active' === CC_Fleet_Bikes::get( $b, 'state' ) && ! CC_Fleet_Bikes::assignment( $b ) && ! CC_Fleet_Loans::conflicts( $b, $today, $D( 60 ), 0, true ) && ! CC_Fleet_Bikes::has_open_work( $b ) ) { $bike = (int) $b; break; }
}
if ( ! $bike ) { echo "no free bike\n"; return; }
echo 'bike: ' . CC_Fleet_Bikes::label( $bike ) . " (#$bike)\n";
$quiet = $wpdb->suppress_errors( true ); $wpdb->last_error = '';
$wpdb->get_results( "SELECT invoice_due FROM `$jt` LIMIT 1" );
$ok( 'job table has the new column', '' === (string) $wpdb->last_error );
$wpdb->suppress_errors( $quiet );

$shop = get_users( array( 'role' => 'cc_bike_shop', 'number' => 1 ) );
$made = 0;
if ( ! $shop ) { $made = wp_insert_user( array( 'user_login' => 'shoptest', 'user_pass' => wp_generate_password(), 'user_email' => 'shoptest@example.org', 'role' => 'cc_bike_shop' ) ); $shop = array( get_user_by( 'id', $made ) ); }
$shop_id = (int) $shop[0]->ID; $shop_mail = $shop[0]->user_email;
$crew_id = 1;
$rider   = $wpdb->get_row( 'SELECT * FROM ' . CC_Fleet_Riders::table() . " WHERE email <> '' AND name <> '' ORDER BY id DESC LIMIT 1" );
$cap     = array(); add_filter( 'pre_wp_mail', function ( $x, $a ) use ( &$cap ) { $cap[] = ( is_array( $a['to'] ) ? implode( ',', $a['to'] ) : $a['to'] ) . ' :: ' . $a['subject'] . ' :: ' . wp_strip_all_tags( $a['message'] ); return true; }, 10, 2 );
$to      = function ( $needle, $text ) use ( &$cap ) { foreach ( $cap as $c ) { if ( false !== strpos( $c, $needle ) && false !== strpos( $c, $text ) ) { return true; } } return false; };
$subj    = function () use ( &$cap ) { return implode( ' | ', array_map( function ( $c ) { $p = explode( ' :: ', $c ); return $p[1]; }, $cap ) ); };
$as      = function ( $uid ) { wp_set_current_user( $uid ); };
$mids = array(); $jids = array(); $lids = array(); $exp = array();
$setup = function () use ( $bike, $today, &$mids, &$jids, $as, $crew_id ) {
	$as( $crew_id );
	CC_Fleet_Bikes::set( $bike, 'state', 'active' );
	$mid = CC_Fleet_Records::save( 'maintenance', array( 'bike_id' => $bike, 'description' => 'Test: gears skip', 'status' => 'scheduled', 'work_date' => $today, 'type' => 'repair' ) );
	$jid = CC_Fleet_Workshop::send( $mid );
	$mids[] = $mid; $jids[] = $jid;
	return $jid;
};
$job   = function ( $jid ) { return CC_Fleet_Workshop::get( $jid ); };
$row   = function ( $jid ) use ( $job ) { return CC_Fleet_Workshop::row( $job( $jid ) ); };
$maint = function ( $jid ) use ( $job ) { return CC_Fleet_Records::get( 'maintenance', $job( $jid )->maint_id ); };
$listed = function ( $jid ) { return in_array( (int) $jid, array_map( 'intval', wp_list_pluck( CC_Fleet_Workshop::open_jobs(), 'id' ) ), true ); };
$limit = CC_Fleet_Workshop::limit();

/* ---------- 1 · finished without a quote, invoice later, crew collects in between ---------- */
$j1 = $setup();
$as( $shop_id );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'ready' );
$ok( 'not before the bike is at the shop', is_wp_error( $r ) && 'sent' === $job( $j1 )->status );
CC_Fleet_Workshop::act( $job( $j1 ), 'received' ); $cap = array();
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'ready', array( 'note' => 'Cable replaced, gears indexed' ) ); echo '  shop: ' . $say( $r ) . "\n";
$ok( 'ready: fixed, invoice due, no amount, no expense', ! is_wp_error( $r ) && 'fixed' === $job( $j1 )->status && 1 === (int) $job( $j1 )->invoice_due && 0.0 === (float) $job( $j1 )->final_amount && 0 === (int) $job( $j1 )->expense_id );
$ok( 'the note is kept on the job and the task', 'Cable replaced, gears indexed' === $job( $j1 )->work_note && false !== strpos( $maint( $j1 )->description, 'Cable replaced' ) );
$ok( 'the crew is told it is ready and that the invoice follows: ' . $subj(), $to( '', 'Ready to collect: ' ) && $to( '', 'The invoice follows' ) && $to( '', 'No quote was sent' ) );
$ok( 'the screens know: due', true === $row( $j1 )['due'] && 0.0 === $row( $j1 )['final'] );
$ok( 'the task stays open until the bike is collected', 'completed' !== $maint( $j1 )->status );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'ready' );
$ok( 'not twice', is_wp_error( $r ) );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'fixed', array( 'amount' => '300', 'note' => 'x' ) );
$ok( 'the old "fixed with invoice" step no longer applies to it', is_wp_error( $r ) && 1 === (int) $job( $j1 )->invoice_due );
$as( $crew_id );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'collected' ); echo '  crew: ' . $say( $r ) . "\n";
$ok( 'the crew can collect before the invoice is in', ! is_wp_error( $r ) && 'collected' === $job( $j1 )->status && 1 === (int) $job( $j1 )->invoice_due && 'completed' === $maint( $j1 )->status && 'active' === CC_Fleet_Bikes::get( $bike, 'state' ) );
$wpdb->update( $jt, array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ), array( 'id' => $j1 ) );
$ok( 'collected a month ago, invoice still due: still on the lists', $listed( $j1 ) );
$as( $shop_id );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'invoice', array( 'amount' => '', 'note' => '' ) );
$ok( 'an invoice without an amount is refused: ' . $say( $r ), is_wp_error( $r ) && 1 === (int) $job( $j1 )->invoice_due );
$cap = array();
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'invoice', array( 'amount' => '350', 'invoice' => 'INV-77', 'note' => '' ) ); echo '  shop: ' . $say( $r ) . "\n";
$exp[] = (int) $job( $j1 )->expense_id;
$ok( 'invoice saved: amount, number, no longer due, still collected', ! is_wp_error( $r ) && 350.0 === (float) $job( $j1 )->final_amount && 'INV-77' === $job( $j1 )->invoice_no && 0 === (int) $job( $j1 )->invoice_due && 'collected' === $job( $j1 )->status );
$e = $job( $j1 )->expense_id ? CC_Fleet_Expenses::get( $job( $j1 )->expense_id ) : null;
$ok( 'an unpaid expense of R 350 is booked', $e && 350.0 === (float) $e->amount && 'unpaid' === $e->status && 'INV-77' === $e->invoice_no );
$ok( 'the earlier note is used when none is given', 'Cable replaced, gears indexed' === $job( $j1 )->work_note && false !== strpos( (string) $e->description, 'Cable replaced' ) );
$ok( 'the task carries the cost, the note is not doubled', 350.0 === (float) $maint( $j1 )->cost && 1 === substr_count( $maint( $j1 )->description, 'Cable replaced' ) );
$ok( 'the crew gets the invoice, no heads-up within the limit: ' . $subj(), $to( '', 'Invoice in: ' ) && $to( '', 'Invoice INV-77: R 350.00' ) && ! $to( '', 'Heads up' ) );
$ok( 'with its invoice in it is an ordinary collected job again', false === $row( $j1 )['due'] );
$wpdb->update( $jt, array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS ) ), array( 'id' => $j1 ) );
$ok( 'and drops off the lists after two weeks, as before', ! $listed( $j1 ) );
$r = CC_Fleet_Workshop::act( $job( $j1 ), 'invoice', array( 'amount' => '999' ) );
$ok( 'no second invoice', is_wp_error( $r ) && 350.0 === (float) $job( $j1 )->final_amount );

/* ---------- 2 · no quote, invoice above the limit: accepted, the crew gets a heads-up ---------- */
$j2 = $setup();
$as( $shop_id ); CC_Fleet_Workshop::act( $job( $j2 ), 'received' ); CC_Fleet_Workshop::act( $job( $j2 ), 'ready' );
$ok( 'ready without a note works', 'fixed' === $job( $j2 )->status && 1 === (int) $job( $j2 )->invoice_due && '' === (string) $job( $j2 )->work_note );
$cap = array();
$r = CC_Fleet_Workshop::act( $job( $j2 ), 'invoice', array( 'amount' => (string) ( $limit + 500 ), 'note' => 'New cassette and chain' ) );
$exp[] = (int) $job( $j2 )->expense_id;
$ok( 'above the limit: saved while the bike is still at the shop', ! is_wp_error( $r ) && (float) ( $limit + 500 ) === (float) $job( $j2 )->final_amount && 'fixed' === $job( $j2 )->status && 0 === (int) $job( $j2 )->invoice_due );
$ok( 'the crew gets a heads-up about the limit', $to( '', 'Heads up: this is above the R ' . number_format( $limit, 0 ) . ' limit' ) );
$ok( 'the note lands on the job and the task', 'New cassette and chain' === $job( $j2 )->work_note && false !== strpos( $maint( $j2 )->description, 'New cassette and chain' ) );
$as( $crew_id ); CC_Fleet_Workshop::act( $job( $j2 ), 'collected' );
$ok( 'collected after the invoice: closed as before', 'collected' === $job( $j2 )->status );

/* ---------- 3 · approved quote, then finished; invoice above the quote ---------- */
$j3 = $setup();
$as( $shop_id ); CC_Fleet_Workshop::act( $job( $j3 ), 'received' );
CC_Fleet_Workshop::act( $job( $j3 ), 'quote', array( 'amount' => (string) ( $limit + 300 ), 'note' => 'Bottom bracket' ) );
$as( $crew_id ); CC_Fleet_Workshop::act( $job( $j3 ), 'approve' );
$as( $shop_id ); $cap = array();
$r = CC_Fleet_Workshop::act( $job( $j3 ), 'ready', array( 'note' => 'BB replaced' ) );
$ok( 'ready after an approved quote; the crew sees the quote: ' . $subj(), ! is_wp_error( $r ) && 'fixed' === $job( $j3 )->status && $to( '', 'Approved quote: R ' . number_format( $limit + 300, 2 ) ) );
$cap = array();
CC_Fleet_Workshop::act( $job( $j3 ), 'invoice', array( 'amount' => (string) ( $limit + 300 ), 'note' => 'BB replaced' ) );
$exp[] = (int) $job( $j3 )->expense_id;
$ok( 'invoice equal to the quote: no heads-up', 0 === (int) $job( $j3 )->invoice_due && ! $to( '', 'Heads up' ) );
$as( $crew_id ); CC_Fleet_Workshop::act( $job( $j3 ), 'collected' );

$j4 = $setup();
$as( $shop_id ); CC_Fleet_Workshop::act( $job( $j4 ), 'received' );
CC_Fleet_Workshop::act( $job( $j4 ), 'quote', array( 'amount' => '400', 'note' => 'Brake bleed' ) );
CC_Fleet_Workshop::act( $job( $j4 ), 'ready' ); $cap = array();
CC_Fleet_Workshop::act( $job( $j4 ), 'invoice', array( 'amount' => '520', 'note' => 'Brake bleed, new pads' ) );
$exp[] = (int) $job( $j4 )->expense_id;
$ok( 'invoice above the quote: the crew gets a heads-up', $to( '', 'Heads up: this is above the quote of R 400.00' ) );

/* ---------- 4 · nothing to invoice ---------- */
$as( $crew_id ); CC_Fleet_Workshop::act( $job( $j4 ), 'collected' );
$j5 = $setup();
$as( $shop_id ); CC_Fleet_Workshop::act( $job( $j5 ), 'received' ); CC_Fleet_Workshop::act( $job( $j5 ), 'ready', array( 'note' => 'Just a loose bolt' ) ); $cap = array();
$r = CC_Fleet_Workshop::act( $job( $j5 ), 'invoice', array( 'none' => '1' ) ); echo '  shop: ' . $say( $r ) . "\n";
$ok( 'nothing to invoice: closed without an expense', ! is_wp_error( $r ) && 0 === (int) $job( $j5 )->invoice_due && 0 === (int) $job( $j5 )->expense_id && 0.0 === (float) $job( $j5 )->final_amount );
$ok( 'the crew is told: ' . $subj(), $to( '', 'Nothing to invoice: ' ) );
$as( $crew_id ); CC_Fleet_Workshop::act( $job( $j5 ), 'collected' );

/* ---------- 5 · the next rider collects at the shop ---------- */
$j6 = $setup();
$lid = CC_Fleet_Loans::create( array( 'bike_id' => $bike, 'rider_id' => (int) $rider->id, 'start_date' => $D( 3 ), 'end_date' => $D( 6 ), 'status' => 'requested' ) ); $lids[] = $lid;
CC_Fleet_Loans::set_status( $lid, 'approved', false, true );
$r = CC_Fleet_Workshop::act( $job( $j6 ), 'pickup' );
$as( $shop_id ); CC_Fleet_Workshop::act( $job( $j6 ), 'received' ); $cap = array();
$r = CC_Fleet_Workshop::act( $job( $j6 ), 'ready' ); echo '  shop: ' . $say( $r ) . "\n";
$ok( 'ready with a rider collecting: the rider is told, the crew too: ' . $subj(), ! is_wp_error( $r ) && $to( $rider->email, '' ) && $to( '', 'Ready at the shop, ' ) && $to( '', 'The invoice follows' ) );
CC_Fleet_Workshop::act( $job( $j6 ), 'handed' );
$res = CC_Fleet_Workshop::rider_confirm( CC_Fleet_Loans::get( $lid ) );
$ok( 'handed over and confirmed: job closed, loan out, invoice still due', 'collected' === $job( $j6 )->status && 'out' === CC_Fleet_Loans::get( $lid )->status && 1 === (int) $job( $j6 )->invoice_due && $listed( $j6 ) );
$as( $shop_id );
$r = CC_Fleet_Workshop::act( $job( $j6 ), 'invoice', array( 'amount' => '200', 'note' => 'Service' ) );
$exp[] = (int) $job( $j6 )->expense_id;
$ok( 'the invoice goes in afterwards', ! is_wp_error( $r ) && 200.0 === (float) $job( $j6 )->final_amount && 0 === (int) $job( $j6 )->invoice_due );

/* ---------- 6 · the old way still works ---------- */
$as( $crew_id ); CC_Fleet_Loans::set_status( $lid, 'returned', false, true );
$j7 = $setup();
$as( $shop_id ); CC_Fleet_Workshop::act( $job( $j7 ), 'received' );
$r = CC_Fleet_Workshop::act( $job( $j7 ), 'fixed', array( 'amount' => '300', 'invoice' => 'T-9', 'note' => 'Pads replaced' ) );
$exp[] = (int) $job( $j7 )->expense_id;
$ok( 'fixed with the invoice in one go: as before, nothing due', ! is_wp_error( $r ) && 'fixed' === $job( $j7 )->status && 300.0 === (float) $job( $j7 )->final_amount && 0 === (int) $job( $j7 )->invoice_due && false === $row( $j7 )['due'] );
$r = CC_Fleet_Workshop::act( $job( $j7 ), 'invoice', array( 'amount' => '500' ) );
$ok( 'no later invoice on a job that has one', is_wp_error( $r ) && 300.0 === (float) $job( $j7 )->final_amount );

/* ---------- clean up ---------- */
foreach ( $lids as $x ) { $wpdb->delete( $lt, array( 'id' => $x ) ); }
foreach ( $jids as $x ) { $wpdb->delete( $jt, array( 'id' => $x ) ); }
foreach ( $mids as $x ) { $wpdb->delete( $mt, array( 'id' => $x ) ); }
if ( class_exists( 'CC_Fleet_Expenses' ) ) { foreach ( array_filter( $exp ) as $x ) { $wpdb->delete( CC_Fleet_Expenses::table(), array( 'id' => $x ) ); } }
CC_Fleet_Bikes::set( $bike, 'state', 'active' ); delete_post_meta( $bike, '_cc_back_date' );
if ( $made ) { require_once ABSPATH . 'wp-admin/includes/user.php'; wp_delete_user( $made ); }
$ok( 'cleaned up: active, no open work', 'active' === CC_Fleet_Bikes::get( $bike, 'state' ) && ! CC_Fleet_Bikes::has_open_work( $bike ) );
echo "$pass passed, $fail failed\n";
