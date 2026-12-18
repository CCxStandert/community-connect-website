<?php
defined( 'ABSPATH' ) || exit;

/**
 * Stock in two places and what happens to it.
 *
 * The items themselves are a record kind (see CC_Fleet_Records, kind "stock"). This class is the
 * movement on top: the crew books pieces out against a bike, moves them between our base and the
 * bike shop, and recounts; the bike shop sells the items we put up for sale.
 *
 * What the shop sells is not paid out: it builds up as a credit, and the shop takes it off a repair
 * invoice when it marks a job fixed (CC_Fleet_Workshop, "fixed"). The shop keeps a share of each sale
 * (setting "shop_sale_share", a percentage); the share is fixed on the sale when it is saved, so a later
 * change of the percentage leaves earlier sales as they were.
 */
class CC_Fleet_Stock {

	public static function sales_table() {
		return CC_Fleet_Install::table( 'stock_sales' );
	}

	public static function create_table( $c ) {
		$t = self::sales_table();
		dbDelta( "CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			stock_id bigint(20) unsigned NOT NULL DEFAULT 0,
			name varchar(190) NOT NULL DEFAULT '',
			qty int(11) NOT NULL DEFAULT 0,
			price decimal(10,2) NOT NULL DEFAULT 0,
			total decimal(10,2) NOT NULL DEFAULT 0,
			share_pct decimal(5,2) NOT NULL DEFAULT 0,
			shop_keep decimal(10,2) NOT NULL DEFAULT 0,
			note varchar(190) NOT NULL DEFAULT '',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY stock (stock_id)
		) $c;" );
	}

	/**
	 * Belt and braces after an upgrade: the columns this class needs, added one by one if the table
	 * update left any out. Does nothing when they are all there.
	 */
	public static function ensure_columns() {
		global $wpdb;
		$need = array(
			CC_Fleet_Records::table( 'stock' ) => array(
				'art_no'    => "varchar(40) NOT NULL DEFAULT ''",
				'qty_shop'  => 'int(11) NOT NULL DEFAULT 0',
				'cost_eur'  => 'decimal(10,2) NOT NULL DEFAULT 0',
				'sell'      => "varchar(3) NOT NULL DEFAULT 'no'",
				'price_zar' => 'decimal(10,2) NOT NULL DEFAULT 0',
				'sale_keep' => 'int(11) NOT NULL DEFAULT 0',
				'market'    => "varchar(190) NOT NULL DEFAULT ''",
			),
			CC_Fleet_Workshop::table() => array( 'sales_off' => 'decimal(10,2) NOT NULL DEFAULT 0' ),
			self::sales_table()        => array( 'share_pct' => 'decimal(5,2) NOT NULL DEFAULT 0', 'shop_keep' => 'decimal(10,2) NOT NULL DEFAULT 0' ),
		);
		$quiet = $wpdb->suppress_errors( true );
		foreach ( $need as $table => $cols ) {
			$have = (array) $wpdb->get_col( "SHOW COLUMNS FROM `$table`", 0 ); // phpcs:ignore
			foreach ( $cols as $col => $def ) {
				$missing = $have ? ! in_array( $col, $have, true ) : false;
				if ( ! $have ) {
					// A database that does not answer SHOW COLUMNS: ask for the column itself.
					$wpdb->last_error = '';
					$wpdb->query( "SELECT `$col` FROM `$table` LIMIT 1" ); // phpcs:ignore
					$missing = '' !== (string) $wpdb->last_error;
				}
				if ( $missing ) {
					$wpdb->query( "ALTER TABLE `$table` ADD COLUMN `$col` $def" ); // phpcs:ignore
				}
			}
		}
		$wpdb->suppress_errors( $quiet );
	}

	/** Version 29: an item that was "kept at the bike shop" as a whole now has all its pieces on the shop's shelf. */
	public static function migrate_places() {
		global $wpdb;
		$wpdb->query( 'UPDATE ' . CC_Fleet_Records::table( 'stock' ) . " SET qty_shop = quantity WHERE location = 'shop' AND qty_shop = 0" );
	}

	public static function all() {
		return CC_Fleet_Records::query( 'stock', array( 'orderby' => 'name', 'order' => 'ASC', 'limit' => 1000 ) );
	}

	public static function money( $n ) {
		return 'R ' . number_format( (float) $n, 2 );
	}

	/* ---------------- Rows for the two apps ---------------- */

	/** One item as the crew sees it: both places, the level, and the selling side. */
	public static function row( $i ) {
		return array(
			'id'    => (int) $i->id,
			'name'  => (string) $i->name,
			'art'   => (string) $i->art_no,
			'cat'   => (string) $i->category,
			'base'  => CC_Fleet_Records::at_base( $i ),
			'shop'  => CC_Fleet_Records::at_shop( $i ),
			'min'   => (int) $i->min_qty,
			'level' => CC_Fleet_Records::stock_level( $i ),
			'sell'  => 'yes' === $i->sell,
			'price' => (float) $i->price_zar,
			'keep'  => (int) $i->sale_keep,
			'can'   => CC_Fleet_Records::can_sell( $i ),
			'notes' => (string) $i->notes,
		);
	}

	/** One item as the bike shop sees it: only its own shelf. No cost prices. */
	public static function shop_row( $i ) {
		return array(
			'id'       => (int) $i->id,
			'name'     => (string) $i->name,
			'category' => (string) $i->category,
			'qty'      => CC_Fleet_Records::at_shop( $i ),
			'level'    => CC_Fleet_Records::stock_level( $i ),
			'sell'     => 'yes' === $i->sell && (float) $i->price_zar > 0,
			'price'    => (float) $i->price_zar,
			'keep'     => (int) $i->sale_keep,
			'can'      => CC_Fleet_Records::can_sell( $i ),
		);
	}

	/* ---------------- Selling ---------------- */

	public static function sales( $limit = 20 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::sales_table() . ' ORDER BY id DESC LIMIT %d', max( 1, (int) $limit ) ) );
	}

	public static function sold_total() {
		global $wpdb;
		return (float) $wpdb->get_var( 'SELECT COALESCE(SUM(total),0) FROM ' . self::sales_table() );
	}

	public static function taken_off() {
		global $wpdb;
		return (float) $wpdb->get_var( 'SELECT COALESCE(SUM(sales_off),0) FROM ' . CC_Fleet_Workshop::table() . " WHERE status <> 'cancelled'" );
	}

	/** The share of each sale the bike shop keeps, in percent (0 = none). */
	public static function share_pct() {
		return round( min( 90, max( 0, (float) CC_Fleet_Settings::get( 'shop_sale_share' ) ) ), 2 );
	}

	/** What the shop has kept as its share so far. 0 on a site where the column is not there yet. */
	public static function kept_total() {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		$kept  = (float) $wpdb->get_var( 'SELECT COALESCE(SUM(shop_keep),0) FROM ' . self::sales_table() );
		$wpdb->suppress_errors( $quiet );
		return $kept;
	}

	/** What the shop has sold for us, less its share, and not yet taken off a repair invoice. */
	public static function credit() {
		return max( 0, round( self::sold_total() - self::kept_total() - self::taken_off(), 2 ) );
	}

	/** The numbers both apps show about sales. */
	public static function sales_state() {
		return array(
			'credit' => self::credit(),
			'sold'   => self::sold_total(),
			'off'    => self::taken_off(),
			'share'  => self::share_pct(),  // Percent of each new sale the shop keeps.
			'kept'   => self::kept_total(), // What it has kept so far.
			'recent' => array_map( function ( $s ) {
				return array( 'id' => (int) $s->id, 'name' => $s->name, 'qty' => (int) $s->qty, 'price' => (float) $s->price, 'total' => (float) $s->total, 'keep' => (float) ( $s->shop_keep ?? 0 ), 'note' => (string) $s->note, 'when' => mysql2date( 'j M', $s->created_at ) );
			}, self::sales( 12 ) ),
		);
	}

	/**
	 * The bike shop sold pieces of an item we put up for sale. Takes them off the shop's shelf, adds the
	 * money to the shop's credit and tells the crew. Returns a message or WP_Error.
	 */
	public static function sell( $stock_id, $qty, $price = null, $note = '' ) {
		global $wpdb;
		$item = CC_Fleet_Records::get( 'stock', $stock_id );
		$qty  = (int) $qty;
		if ( ! $item || 'yes' !== $item->sell || (float) $item->price_zar <= 0 ) {
			return new WP_Error( 'cc_stock', 'That item is not for sale.' );
		}
		if ( $qty < 1 ) {
			return new WP_Error( 'cc_stock', 'How many did you sell?' );
		}
		$can = CC_Fleet_Records::can_sell( $item );
		if ( $qty > $can ) {
			return new WP_Error( 'cc_stock', $can > 0
				? 'Only ' . $can . ' of these can be sold: ' . (int) $item->sale_keep . ' stay on the shelf for our bikes.'
				: 'None of these can be sold right now: what is left stays for our bikes.' );
		}
		$set   = (float) $item->price_zar;
		$price = null === $price || '' === $price ? $set : round( (float) str_replace( array( 'R', ' ', ',' ), array( '', '', '.' ), (string) $price ), 2 );
		if ( $price <= 0 ) {
			return new WP_Error( 'cc_stock', 'Add the price you sold it for.' );
		}
		$before = CC_Fleet_Records::stock_level( $item );
		$note   = sanitize_text_field( (string) $note );
		$total = round( $qty * $price, 2 );
		$pct   = self::share_pct();
		$keep  = round( $total * $pct / 100, 2 ); // The shop's share of this sale.
		$row   = array(
			'stock_id' => (int) $item->id, 'name' => $item->name, 'qty' => $qty, 'price' => $price, 'total' => $total,
			'note' => mb_substr( $note, 0, 190 ), 'user_id' => get_current_user_id(), 'created_at' => current_time( 'mysql' ),
		);
		$quiet = $wpdb->suppress_errors( true );
		$saved = $wpdb->insert( self::sales_table(), $row + array( 'share_pct' => $pct, 'shop_keep' => $keep ) );
		$wpdb->suppress_errors( $quiet );
		if ( ! $saved ) {
			// The share columns are not there (an upgrade that did not finish): never lose the sale over that.
			self::ensure_columns();
			if ( ! $wpdb->insert( self::sales_table(), $row + array( 'share_pct' => $pct, 'shop_keep' => $keep ) ) ) {
				$keep = 0;
				$pct  = 0;
				$wpdb->insert( self::sales_table(), $row );
			}
		}
		CC_Fleet_Records::adjust_stock( $item->id, -$qty, 'sold by ' . CC_Fleet_Handover::shop_name() . ' at ' . self::money( $price ) . ' each', 'shop' );
		$left  = CC_Fleet_Records::get( 'stock', $item->id );
		$lines = array_filter( array(
			$qty . '× ' . $item->name,
			self::money( $price ) . ' each · ' . self::money( $total ) . ' in total' . ( abs( $price - $set ) >= 0.01 ? ' (our price is ' . self::money( $set ) . ')' : '' ),
			$keep > 0 ? 'The shop keeps ' . self::pct( $pct ) . ': ' . self::money( $keep ) . ' · ' . self::money( $total - $keep ) . ' is ours' : '',
			$note ? 'Note from the shop: ' . $note : '',
			'Left at the shop: ' . CC_Fleet_Records::at_shop( $left ) . ( (int) $left->sale_keep ? ' · ' . (int) $left->sale_keep . ' kept for our bikes' : '' ) . ' · at the base: ' . CC_Fleet_Records::at_base( $left ),
			'The shop now holds ' . self::money( self::credit() ) . ' from sales. It comes off the next repair invoice.',
		) );
		CC_Fleet_Emails::wl_crew_note( 'Sold: ' . $qty . '× ' . $item->name . ' · ' . self::money( $qty * $price ), CC_Fleet_Handover::shop_name() . ' sold from our stock', array_values( $lines ), admin_url( 'admin.php?page=cc-fleet-stock' ), 'Open the stock' );
		self::warn_if_low( $before, $left );
		return 'Saved: ' . $qty . '× ' . $item->name . ' sold for ' . self::money( $total ) . '.' . ( $keep > 0 ? ' Your share: ' . self::money( $keep ) . ' (' . self::pct( $pct ) . ').' : '' ) . ' You now hold ' . self::money( self::credit() ) . ' for Community Connect: take it off the next repair invoice.';
	}

	/** 15 → "15%", 12.5 → "12.5%". */
	public static function pct( $p ) {
		return rtrim( rtrim( number_format( (float) $p, 2, '.', '' ), '0' ), '.' ) . '%';
	}

	/** One mail to the crew when an item drops from "good" to low or out. */
	public static function warn_if_low( $before, $item ) {
		if ( ! $item || 'ok' !== $before ) {
			return;
		}
		$now = CC_Fleet_Records::stock_level( $item );
		if ( 'ok' === $now ) {
			return;
		}
		CC_Fleet_Emails::wl_crew_note( ( 'out' === $now ? 'Out of stock: ' : 'Running low: ' ) . $item->name, 'out' === $now ? 'We are out of this' : 'This is running low', array(
			$item->name . ( $item->art_no ? ' · art. no. ' . $item->art_no : '' ),
			'At the base: ' . CC_Fleet_Records::at_base( $item ) . ' · at ' . CC_Fleet_Handover::shop_name() . ': ' . CC_Fleet_Records::at_shop( $item ),
			'Minimum: ' . (int) $item->min_qty,
		), admin_url( 'admin.php?page=cc-fleet-stock' ), 'Open the stock' );
	}

	/* ---------------- What the crew does in the crew app ---------------- */

	/** Book pieces out against a bike (or with no bike: lost, given away, used elsewhere). */
	public static function use_on( $stock_id, $qty, $place, $bike_id = 0, $note = '' ) {
		$item  = CC_Fleet_Records::get( 'stock', $stock_id );
		$qty   = (int) $qty;
		$place = 'shop' === $place ? 'shop' : 'base';
		if ( ! $item ) {
			return new WP_Error( 'cc_stock', 'Stock item not found.' );
		}
		$have = 'shop' === $place ? CC_Fleet_Records::at_shop( $item ) : CC_Fleet_Records::at_base( $item );
		if ( $qty < 1 || $qty > $have ) {
			return new WP_Error( 'cc_stock', $qty < 1 ? 'How many did you use?' : 'There ' . ( 1 === $have ? 'is' : 'are' ) . ' only ' . $have . ' ' . ( 'shop' === $place ? 'at the bike shop.' : 'at the base.' ) );
		}
		$before = CC_Fleet_Records::stock_level( $item );
		$bike   = $bike_id ? CC_Fleet_Bikes::label( $bike_id ) : '';
		$note   = sanitize_text_field( (string) $note );
		CC_Fleet_Records::adjust_stock( $item->id, -$qty, trim( ( $bike ? 'used on ' . $bike : 'taken out' ) . ( $note ? ': ' . $note : '' ) ), $place );
		if ( $bike_id ) {
			CC_Fleet_Install::log( 'bike', $bike_id, 'stock used', $qty . '× ' . $item->name . ( $note ? ' · ' . $note : '' ) );
		}
		$left = CC_Fleet_Records::get( 'stock', $item->id );
		self::warn_if_low( $before, $left );
		return $qty . '× ' . $item->name . ( $bike ? ' booked out on ' . $bike : ' taken out' ) . '. Left: ' . CC_Fleet_Records::at_base( $left ) . ' at the base, ' . CC_Fleet_Records::at_shop( $left ) . ' at the shop.';
	}

	public static function move( $stock_id, $qty, $to ) {
		$item = CC_Fleet_Records::get( 'stock', $stock_id );
		$to   = 'base' === $to ? 'base' : 'shop';
		if ( ! $item ) {
			return new WP_Error( 'cc_stock', 'Stock item not found.' );
		}
		$have = 'shop' === $to ? CC_Fleet_Records::at_base( $item ) : CC_Fleet_Records::at_shop( $item );
		if ( (int) $qty < 1 || (int) $qty > $have ) {
			return new WP_Error( 'cc_stock', (int) $qty < 1 ? 'How many are you moving?' : 'There ' . ( 1 === $have ? 'is' : 'are' ) . ' only ' . $have . ' ' . ( 'shop' === $to ? 'at the base.' : 'at the bike shop.' ) );
		}
		$n    = CC_Fleet_Records::move_stock( $item->id, (int) $qty, $to );
		$left = CC_Fleet_Records::get( 'stock', $item->id );
		return $n . '× ' . $item->name . ' moved to ' . ( 'shop' === $to ? 'the bike shop' : 'the base' ) . '. Now ' . CC_Fleet_Records::at_base( $left ) . ' at the base, ' . CC_Fleet_Records::at_shop( $left ) . ' at the shop.';
	}

	/** A recount: what is really there, per place. The difference is logged. */
	public static function recount( $stock_id, $base, $shop ) {
		global $wpdb;
		$item = CC_Fleet_Records::get( 'stock', $stock_id );
		if ( ! $item ) {
			return new WP_Error( 'cc_stock', 'Stock item not found.' );
		}
		if ( ! is_numeric( $base ) || ! is_numeric( $shop ) || (int) $base < 0 || (int) $shop < 0 ) {
			return new WP_Error( 'cc_stock', 'Add both counts: what is at the base and what is at the bike shop.' );
		}
		$base   = (int) $base;
		$shop   = (int) $shop;
		$was_b  = CC_Fleet_Records::at_base( $item );
		$was_s  = CC_Fleet_Records::at_shop( $item );
		$before = CC_Fleet_Records::stock_level( $item );
		if ( $base === $was_b && $shop === $was_s ) {
			CC_Fleet_Install::log( 'stock', $item->id, 'counted', 'count confirmed: ' . $base . ' at the base, ' . $shop . ' at the bike shop' );
			return $item->name . ': the count matches. Nothing changed.';
		}
		$wpdb->update( CC_Fleet_Records::table( 'stock' ), array( 'quantity' => $base + $shop, 'qty_shop' => $shop, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $item->id ) );
		CC_Fleet_Install::log( 'stock', $item->id, 'counted', sprintf( 'recount: base %d → %d, bike shop %d → %d', $was_b, $base, $was_s, $shop ) );
		self::warn_if_low( $before, CC_Fleet_Records::get( 'stock', $item->id ) );
		return $item->name . ': now ' . $base . ' at the base and ' . $shop . ' at the shop (was ' . $was_b . ' and ' . $was_s . ').';
	}
}
