<?php
/**
 * The bike shop's share of each stock sale: a percentage (setting "shop_sale_share") fixed on the sale
 * when it is saved. Only the rest counts as credit for Community Connect.
 * Run on a test site only: wp eval-file wp-content/plugins/cc-fleet/tests/stock-share-test.php
 * It creates one stock item and sales, removes them again, and puts the setting back.
 */
global $wpdb;
wp_set_current_user( 1 );
$sa = CC_Fleet_Stock::sales_table();
$pass = 0; $fail = 0;
$ok  = function ( $label, $cond ) use ( &$pass, &$fail ) { $cond ? $pass++ : $fail++; echo ( $cond ? 'PASS ' : 'FAIL ' ) . $label . "\n"; };
$say = function ( $r ) { return is_wp_error( $r ) ? 'ERROR ' . $r->get_error_message() : (string) $r; };
$eq  = function ( $a, $b ) { return abs( (float) $a - (float) $b ) < 0.005; };
$cap = array(); add_filter( 'pre_wp_mail', function ( $x, $a ) use ( &$cap ) { $cap[] = $a['subject'] . ' :: ' . wp_strip_all_tags( $a['message'] ); return true; }, 10, 2 );
$has = function ( $text ) use ( &$cap ) { foreach ( $cap as $c ) { if ( false !== strpos( $c, $text ) ) { return true; } } return false; };

$quiet = $wpdb->suppress_errors( true ); $wpdb->last_error = '';
$wpdb->get_results( "SELECT share_pct, shop_keep FROM `$sa` LIMIT 1" );
$ok( 'sales table has the two new columns', '' === (string) $wpdb->last_error );
$wpdb->suppress_errors( $quiet );

$keep = CC_Fleet_Settings::get( 'shop_sale_share' );
$set  = function ( $p ) { CC_Fleet_Settings::update( array( 'shop_sale_share' => $p ) ); };
$tape = CC_Fleet_Records::save( 'stock', array( 'name' => 'Test share tape', 'category' => 'Cockpit', 'quantity' => 20, 'qty_shop' => 20, 'min_qty' => 2, 'sell' => 'yes', 'sale_keep' => 0, 'price_zar' => '500' ) );
$ids  = function () use ( $wpdb, $sa, $tape ) { return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$sa` WHERE stock_id = %d ORDER BY id ASC", $tape ) ); };
$c0   = CC_Fleet_Stock::credit(); $k0 = CC_Fleet_Stock::kept_total(); $s0 = CC_Fleet_Stock::sold_total();

/* No share set: as before. */
$set( 0 );
$r = CC_Fleet_Stock::sell( $tape, 1 ); echo '  ' . $say( $r ) . "\n";
$row = $ids()[0];
$ok( '0%: the whole sale is credit, as before', ! is_wp_error( $r ) && $eq( $row->total, 500 ) && $eq( $row->shop_keep, 0 ) && $eq( CC_Fleet_Stock::credit() - $c0, 500 ) && false === strpos( $r, 'Your share' ) );

/* 25%. */
$set( 25 ); $cap = array();
$ok( 'the setting reads back as 25%', $eq( CC_Fleet_Stock::share_pct(), 25 ) && '25%' === CC_Fleet_Stock::pct( CC_Fleet_Stock::share_pct() ) );
$r = CC_Fleet_Stock::sell( $tape, 2 ); echo '  ' . $say( $r ) . "\n";
$row = $ids()[1];
$ok( '25% of 2 × R 500: the shop keeps R 250', ! is_wp_error( $r ) && $eq( $row->total, 1000 ) && $eq( $row->shop_keep, 250 ) && $eq( $row->share_pct, 25 ) );
$ok( 'only R 750 is added to the credit', $eq( CC_Fleet_Stock::credit() - $c0, 1250 ) );
$ok( 'the shop is told its share', false !== strpos( $r, 'Your share: R 250' ) && false !== strpos( $r, '(25%)' ) );
$ok( 'the crew is told both parts', $has( 'The shop keeps 25%: R 250' ) && $has( 'R 750' ) );

/* Sold for another price: the share follows what it was sold for. */
$r = CC_Fleet_Stock::sell( $tape, 1, '450' );
$row = $ids()[2];
$ok( 'sold for R 450: the shop keeps R 112.50', ! is_wp_error( $r ) && $eq( $row->shop_keep, 112.5 ) && $eq( CC_Fleet_Stock::credit() - $c0, 1250 + 337.5 ) );

/* Changing the percentage leaves earlier sales alone. */
$set( 30 );
$r = CC_Fleet_Stock::sell( $tape, 1 );
$rows = $ids();
$ok( '30% from now on: R 150 on the new sale', $eq( $rows[3]->shop_keep, 150 ) && $eq( $rows[3]->share_pct, 30 ) );
$ok( 'earlier sales keep their own share', $eq( $rows[0]->shop_keep, 0 ) && $eq( $rows[1]->shop_keep, 250 ) && $eq( $rows[2]->shop_keep, 112.5 ) );
$ok( 'totals add up: sold R 2 450, kept R 512.50, credit R 1 937.50', $eq( CC_Fleet_Stock::sold_total() - $s0, 2450 ) && $eq( CC_Fleet_Stock::kept_total() - $k0, 512.5 ) && $eq( CC_Fleet_Stock::credit() - $c0, 1937.5 ) );
$st = CC_Fleet_Stock::sales_state();
echo '  state: share ' . $st['share'] . ' kept ' . ( $st['kept'] - $k0 ) . ' first recent keep ' . ( $st['recent'][0]['keep'] ?? 'missing' ) . "\n";
$ok( 'the screens get the share and what was kept', $eq( $st['share'], 30 ) && $eq( $st['kept'] - $k0, 512.5 ) && array_key_exists( 'keep', $st['recent'][0] ) );

/* Odd values are held in bounds; odd amounts are rounded to cents. */
$set( 150 ); $ok( 'more than 90% is capped', $eq( CC_Fleet_Stock::share_pct(), 90 ) );
$set( -5 );  $ok( 'a negative share is none', $eq( CC_Fleet_Stock::share_pct(), 0 ) );
$set( 12.5 );
CC_Fleet_Stock::sell( $tape, 1, '333,33' );
$rows = $ids(); $last = $rows[ count( $rows ) - 1 ];
$ok( '12.5% of R 333.33 is R 41.67', $eq( $last->shop_keep, 41.67 ) && '12.5%' === CC_Fleet_Stock::pct( 12.5 ) );

/* clean up */
$wpdb->query( $wpdb->prepare( "DELETE FROM `$sa` WHERE stock_id = %d", $tape ) );
$wpdb->delete( CC_Fleet_Records::table( 'stock' ), array( 'id' => $tape ) );
$set( $keep );
$ok( 'cleaned up: credit and setting as before', $eq( CC_Fleet_Stock::credit(), $c0 ) && $eq( CC_Fleet_Stock::kept_total(), $k0 ) && CC_Fleet_Settings::get( 'shop_sale_share' ) == $keep );
echo "$pass passed, $fail failed\n";
