<?php
/**
 * Stock in two places, selling, and the sales credit on a repair invoice.
 * Run on a test site only: wp eval-file wp-content/plugins/cc-fleet/tests/stock-test.php
 * It creates three stock items, some sales, a workshop task and a shop job, and removes them again.
 */
global $wpdb;
$ok  = function ( $label, $cond ) { echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . "\n"; };
$get = function ( $id ) { return CC_Fleet_Records::get( 'stock', $id ); };
$cap = array(); add_filter( 'pre_wp_mail', function ( $x, $a ) use ( &$cap ) { $cap[] = $a['subject']; return true; }, 10, 2 );
$st  = CC_Fleet_Records::table( 'stock' );
$sa  = CC_Fleet_Stock::sales_table();
$sales_before = (int) $wpdb->get_var( "SELECT COALESCE(MAX(id),0) FROM $sa" );
CC_Fleet_Settings::update( array( 'eur_zar' => '18.89', 'stock_markup' => 30 ) );

/* --- the item: two places, price from cost --- */
$tape = CC_Fleet_Records::save( 'stock', array( 'name' => 'Test bar tape', 'art_no' => '102878', 'category' => 'Cockpit', 'quantity' => 16, 'qty_shop' => 14, 'min_qty' => 4, 'cost_eur' => '6,95', 'sell' => 'yes', 'sale_keep' => 5 ) );
$i = $get( $tape );
$ok( 'saved with 2 at the base and 14 at the shop', 2 === CC_Fleet_Records::at_base( $i ) && 14 === CC_Fleet_Records::at_shop( $i ) );
$ok( 'cost 6.95 EUR read from "6,95"', 6.95 === (float) $i->cost_eur );
$ok( 'price left empty = cost + 30%, rounded up to R 5: R ' . $i->price_zar, 175.0 === (float) $i->price_zar );
$ok( 'price_from_cost: 3.83 -> 95, 5.15 -> 130, 6.70 -> 165, no cost -> 0', 95.0 === CC_Fleet_Records::price_from_cost( 3.83 ) && 130.0 === CC_Fleet_Records::price_from_cost( 5.15 ) && 165.0 === CC_Fleet_Records::price_from_cost( 6.70 ) && 0.0 === CC_Fleet_Records::price_from_cost( 0 ) );
$ok( 'the shop may sell 9 (14 on the shelf, 5 kept)', 9 === CC_Fleet_Records::can_sell( $i ) );
CC_Fleet_Records::save( 'stock', array( 'price_zar' => '450' ), $tape );
$ok( 'a price typed in by hand stays', 450.0 === (float) $get( $tape )->price_zar && 'yes' === $get( $tape )->sell && 14 === (int) $get( $tape )->qty_shop );
CC_Fleet_Records::save( 'stock', array( 'price_zar' => '175' ), $tape );
CC_Fleet_Records::save( 'stock', array( 'quantity' => 10 ), $tape );
$ok( 'total lowered below the shelf: the shelf follows', 10 === (int) $get( $tape )->quantity && 10 === (int) $get( $tape )->qty_shop );
CC_Fleet_Records::save( 'stock', array( 'quantity' => 16, 'qty_shop' => 99 ), $tape );
$ok( 'the shop never holds more than we own', 16 === (int) $get( $tape )->qty_shop );
CC_Fleet_Records::save( 'stock', array( 'quantity' => 16, 'qty_shop' => 14 ), $tape );

$pads = CC_Fleet_Records::save( 'stock', array( 'name' => 'Test brake pads', 'category' => 'Brakes', 'quantity' => 16, 'qty_shop' => 8, 'min_qty' => 6 ) );
$ok( 'an item not for sale has no price and cannot be sold', 0.0 === (float) $get( $pads )->price_zar && 0 === CC_Fleet_Records::can_sell( $get( $pads ) ) );

/* --- +1 / -1 per place --- */
CC_Fleet_Records::adjust_stock( $pads, -1 );
$ok( '-1 at the base: 7 base, 8 shop', 7 === CC_Fleet_Records::at_base( $get( $pads ) ) && 8 === CC_Fleet_Records::at_shop( $get( $pads ) ) );
CC_Fleet_Records::adjust_stock( $pads, -1, '', 'shop' );
$ok( '-1 at the shop: 7 base, 7 shop', 7 === CC_Fleet_Records::at_base( $get( $pads ) ) && 7 === CC_Fleet_Records::at_shop( $get( $pads ) ) );
CC_Fleet_Records::adjust_stock( $pads, 1, '', 'shop' ); CC_Fleet_Records::adjust_stock( $pads, 1 );
$ok( '+1 each: back to 8 and 8', 8 === CC_Fleet_Records::at_base( $get( $pads ) ) && 8 === CC_Fleet_Records::at_shop( $get( $pads ) ) );
$one = CC_Fleet_Records::save( 'stock', array( 'name' => 'Test single', 'quantity' => 2, 'qty_shop' => 1 ) );
CC_Fleet_Records::adjust_stock( $one, -5 );
$ok( 'taking more than the base has leaves the shop shelf alone', 0 === CC_Fleet_Records::at_base( $get( $one ) ) && 1 === CC_Fleet_Records::at_shop( $get( $one ) ) );
CC_Fleet_Records::adjust_stock( $one, 3 ); CC_Fleet_Records::adjust_stock( $one, -5, '', 'shop' );
$ok( 'taking more than the shop has leaves the base alone', 3 === CC_Fleet_Records::at_base( $get( $one ) ) && 0 === CC_Fleet_Records::at_shop( $get( $one ) ) );

/* --- the crew: book out, move, recount --- */
$bike = (int) ( CC_Fleet_Bikes::all_ids()[0] ?? 0 );
$r = CC_Fleet_Stock::use_on( $pads, 2, 'base', $bike, 'front and rear' ); echo '  ' . ( is_wp_error( $r ) ? $r->get_error_message() : $r ) . "\n";
$ok( 'booked 2 out on a bike from the base', ! is_wp_error( $r ) && 6 === CC_Fleet_Records::at_base( $get( $pads ) ) && 8 === CC_Fleet_Records::at_shop( $get( $pads ) ) );
$log = $wpdb->get_var( $wpdb->prepare( 'SELECT message FROM ' . CC_Fleet_Install::table( 'log' ) . " WHERE object_type = 'bike' AND object_id = %d AND action = 'stock used' ORDER BY id DESC LIMIT 1", $bike ) );
$ok( 'the bike history has it: ' . $log, false !== strpos( (string) $log, 'Test brake pads' ) );
$ok( 'more than there is is refused', is_wp_error( CC_Fleet_Stock::use_on( $pads, 7, 'base', $bike ) ) && is_wp_error( CC_Fleet_Stock::use_on( $pads, 0, 'base', $bike ) ) );
$r = CC_Fleet_Stock::move( $pads, 3, 'shop' ); echo '  ' . ( is_wp_error( $r ) ? $r->get_error_message() : $r ) . "\n";
$ok( 'moved 3 to the shop: 3 base, 11 shop, total unchanged', 3 === CC_Fleet_Records::at_base( $get( $pads ) ) && 11 === CC_Fleet_Records::at_shop( $get( $pads ) ) && 14 === (int) $get( $pads )->quantity );
$ok( 'moving more than there is is refused', is_wp_error( CC_Fleet_Stock::move( $pads, 4, 'shop' ) ) && is_wp_error( CC_Fleet_Stock::move( $pads, 12, 'base' ) ) );
CC_Fleet_Stock::move( $pads, 1, 'base' );
$ok( 'moved 1 back: 4 base, 10 shop', 4 === CC_Fleet_Records::at_base( $get( $pads ) ) && 10 === CC_Fleet_Records::at_shop( $get( $pads ) ) );
$cap = array();
$r = CC_Fleet_Stock::recount( $pads, 2, 6 ); echo '  ' . ( is_wp_error( $r ) ? $r->get_error_message() : $r ) . "\n";
$ok( 'recount sets both places: 2 and 6', 2 === CC_Fleet_Records::at_base( $get( $pads ) ) && 6 === CC_Fleet_Records::at_shop( $get( $pads ) ) && 8 === (int) $get( $pads )->quantity );
$ok( 'dropping to low sends one mail: ' . implode( ' | ', $cap ), 1 === count( $cap ) && 0 === strpos( $cap[0], 'Running low: Test brake pads' ) );
$cap = array(); CC_Fleet_Stock::recount( $pads, 2, 5 );
$ok( 'already low: no second mail', 0 === count( $cap ) );
$ok( 'recount needs both numbers', is_wp_error( CC_Fleet_Stock::recount( $pads, '', 5 ) ) && is_wp_error( CC_Fleet_Stock::recount( $pads, -1, 5 ) ) );

/* --- the shop sells --- */
$credit0 = CC_Fleet_Stock::credit();
$ok( 'an item not for sale is refused', is_wp_error( CC_Fleet_Stock::sell( $pads, 1 ) ) );
$r = CC_Fleet_Stock::sell( $tape, 10 );
$ok( 'selling into the kept-back pieces is refused: ' . ( is_wp_error( $r ) ? $r->get_error_message() : 'no error' ), is_wp_error( $r ) );
$cap = array();
$r = CC_Fleet_Stock::sell( $tape, 2, null, 'walk-in' ); echo '  ' . ( is_wp_error( $r ) ? $r->get_error_message() : $r ) . "\n";
$ok( 'sold 2 at the set price: shelf 12, base still 2', ! is_wp_error( $r ) && 12 === CC_Fleet_Records::at_shop( $get( $tape ) ) && 2 === CC_Fleet_Records::at_base( $get( $tape ) ) );
$ok( 'credit went up by R 350', abs( CC_Fleet_Stock::credit() - $credit0 - 350 ) < 0.01 );
$ok( 'the crew gets a mail: ' . implode( ' | ', $cap ), 1 === count( $cap ) && 0 === strpos( $cap[0], 'Sold: 2× Test bar tape' ) );
$r = CC_Fleet_Stock::sell( $tape, 1, '160,50' );
$ok( 'sold 1 at another price (R 160.50)', ! is_wp_error( $r ) && abs( CC_Fleet_Stock::credit() - $credit0 - 510.5 ) < 0.01 );
$ok( 'now 6 more can go (11 on the shelf, 5 kept)', 6 === CC_Fleet_Records::can_sell( $get( $tape ) ) );
$row = CC_Fleet_Stock::shop_row( $get( $tape ) );
$ok( 'the shop sees its shelf and the price, not our cost', 11 === $row['qty'] && 175.0 === $row['price'] && 6 === $row['can'] && ! isset( $row['cost'] ) && ! array_key_exists( 'base', $row ) );
$ok( 'the shop list holds only what is on its shelf', in_array( $tape, array_map( 'intval', wp_list_pluck( CC_Fleet_Workshop::shop_stock(), 'id' ) ), true ) && ! in_array( $one, array_map( 'intval', wp_list_pluck( CC_Fleet_Workshop::shop_stock(), 'id' ) ), true ) );

/* --- a repair: CC stock used, sales taken off the invoice --- */
$today = CC_Fleet_Settings::today();
$mid = CC_Fleet_Records::save( 'maintenance', array( 'bike_id' => $bike, 'description' => 'Test: new pads', 'status' => 'scheduled', 'work_date' => $today, 'type' => 'repair' ) );
$jid = CC_Fleet_Workshop::send( $mid );
CC_Fleet_Workshop::act( CC_Fleet_Workshop::get( $jid ), 'received' );
$cap = array();
$credit1 = CC_Fleet_Stock::credit();
$r = CC_Fleet_Workshop::act( CC_Fleet_Workshop::get( $jid ), 'fixed', array( 'amount' => '400', 'invoice' => 'T-1', 'note' => 'New pads front', 'used' => array( $pads => 2 ), 'sales_off' => '9999' ) );
echo '  shop: ' . ( is_wp_error( $r ) ? $r->get_error_message() : $r ) . "\n";
$job = CC_Fleet_Workshop::get( $jid );
$want = min( 400, $credit1 );
$ok( 'used 2 pads from the shop shelf: 2 base, 3 shop', 2 === CC_Fleet_Records::at_base( $get( $pads ) ) && 3 === CC_Fleet_Records::at_shop( $get( $pads ) ) );
$ok( 'sales taken off is capped at the invoice and at the credit: R ' . $job->sales_off, abs( (float) $job->sales_off - $want ) < 0.01 && 400.0 === (float) $job->final_amount );
$ok( 'the credit dropped by that', abs( CC_Fleet_Stock::credit() - ( $credit1 - $want ) ) < 0.01 );
$exp = $job->expense_id ? CC_Fleet_Expenses::get( $job->expense_id ) : null;
$ok( 'the expense is what is left to pay: R ' . ( $exp->amount ?? '?' ) . ' ' . ( $exp->status ?? '' ), $exp && abs( (float) $exp->amount - ( 400 - $want ) ) < 0.01 && ( 400 - $want > 0 ? 'unpaid' : 'paid' ) === $exp->status );
$ok( 'the expense says why', $exp && false !== strpos( $exp->description, 'the shop holds from selling our stock' ) );
$ok( 'the crew mail is sent: ' . implode( ' | ', $cap ), (bool) array_filter( $cap, function ( $s ) { return 0 === strpos( $s, 'Ready to collect' ); } ) );
$wpdb->update( CC_Fleet_Workshop::table(), array( 'status' => 'cancelled' ), array( 'id' => $jid ) );
$ok( 'a cancelled job gives the credit back', abs( CC_Fleet_Stock::credit() - $credit1 ) < 0.01 );

/* --- older data --- */
$old = CC_Fleet_Records::save( 'stock', array( 'name' => 'Test old shop item', 'quantity' => 4 ) );
$wpdb->update( $st, array( 'location' => 'shop' ), array( 'id' => $old ) );
CC_Fleet_Stock::migrate_places();
$ok( 'an old "kept at the bike shop" item moves to the shelf as a whole', 4 === CC_Fleet_Records::at_shop( $get( $old ) ) && 0 === CC_Fleet_Records::at_base( $get( $old ) ) );
$res = CC_Fleet_Records::import_csv( 'stock', array( array( 'name' => 'Test csv hanger', 'art_no' => '107943', 'quantity' => '9', 'qty_shop' => '7', 'cost_eur' => '3.83', 'sell' => 'Yes', 'sale_keep' => '2' ) ) );
$csv = $wpdb->get_row( "SELECT * FROM $st WHERE name = 'Test csv hanger'" );
$ok( 'CSV import: 9 with 7 at the shop, for sale at R 95, 5 can go', 1 === $res['created'] && $csv && 7 === CC_Fleet_Records::at_shop( $csv ) && 95.0 === (float) $csv->price_zar && 5 === CC_Fleet_Records::can_sell( $csv ) );

/* --- clean up --- */
if ( $exp ) { $wpdb->delete( CC_Fleet_Expenses::table(), array( 'id' => $exp->id ) ); }
$wpdb->delete( CC_Fleet_Workshop::table(), array( 'id' => $jid ) );
$wpdb->delete( CC_Fleet_Records::table( 'maintenance' ), array( 'id' => $mid ) );
CC_Fleet_Records::sync_bike_state( $mid );
$wpdb->query( $wpdb->prepare( "DELETE FROM $sa WHERE id > %d", $sales_before ) );
foreach ( array( $tape, $pads, $one, $old, $csv->id ?? 0 ) as $id ) { if ( $id ) { CC_Fleet_Records::delete( 'stock', $id ); } }
echo "done\n";
