<?php
defined( 'ABSPATH' ) || exit;

/**
 * Who goes first when two or more riders ask for the same bike on overlapping dates.
 *
 * Policy (also in the borrowing agreement): locals first, then first come, first served.
 * "Local" is read from the rider's WhatsApp number: +27 (South Africa) counts as local.
 * The crew still decides; this only puts the requests in order and makes a second request loud.
 */
class CC_Fleet_Queue {

	const LOCAL_CODE = '27';

	/** Calling code of an E.164 number (+27…), matched against the country list, longest first. */
	public static function code( $phone ) {
		$d = ltrim( (string) $phone, '+' );
		if ( '' === $d || '+' !== substr( (string) $phone, 0, 1 ) ) {
			return '';
		}
		static $codes = null;
		if ( null === $codes ) {
			$codes = array_unique( array_map( function ( $c ) { return $c[1]; }, CC_Fleet_Phone::all() ) );
			usort( $codes, function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ); } );
		}
		foreach ( $codes as $c ) {
			if ( 0 === strpos( $d, $c ) ) {
				return $c;
			}
		}
		return '';
	}

	/** True when the rider's number is South African. Unknown numbers count as local (nothing to go on). */
	public static function is_local( $rider ) {
		$c = $rider ? self::code( $rider->phone ?? '' ) : '';
		return '' === $c || self::LOCAL_CODE === $c;
	}

	/** "South Africa", "Germany", or "Visitor (+1)" when the code is shared or unknown. */
	public static function country( $rider ) {
		$c = $rider ? self::code( $rider->phone ?? '' ) : '';
		if ( '' === $c ) {
			return '';
		}
		$names = array();
		foreach ( CC_Fleet_Phone::all() as $x ) {
			if ( $x[1] === $c ) {
				$names[] = $x[0];
			}
		}
		if ( self::LOCAL_CODE === $c ) {
			return 'South Africa';
		}
		return 1 === count( $names ) ? $names[0] : '+' . $c;
	}

	/** Short label for lists: "Local" or "Visitor · Germany". */
	public static function label( $rider ) {
		if ( self::is_local( $rider ) ) {
			return 'Local';
		}
		$c = self::country( $rider );
		return 'Visitor' . ( $c ? ' · ' . $c : '' );
	}

	/**
	 * Every open request for this loan's bike whose dates overlap it, this one included.
	 * Each item: loan, rider, local, arrived (1 = asked first), pos (1 = suggested first), asked (created_at).
	 * Empty when the loan has no rivals.
	 */
	public static function for_loan( $loan ) {
		if ( ! $loan || ! (int) $loan->bike_id || 'requested' !== $loan->status ) {
			return array();
		}
		$rows = CC_Fleet_Loans::query( array(
			'bike_id' => (int) $loan->bike_id,
			'status'  => 'requested',
			'from'    => $loan->start_date,
			'to'      => $loan->end_date,
			'limit'   => 20,
		) );
		$rows = array_values( array_filter( $rows, function ( $l ) use ( $loan ) {
			return $l->start_date <= $loan->end_date && $l->end_date >= $loan->start_date;
		} ) );
		if ( count( $rows ) < 2 ) {
			return array();
		}
		$items = array();
		foreach ( $rows as $l ) {
			$r       = CC_Fleet_Riders::get( $l->rider_id );
			$items[] = array( 'loan' => $l, 'rider' => $r, 'local' => self::is_local( $r ), 'asked' => (string) $l->created_at );
		}
		usort( $items, function ( $a, $b ) { return array( $a['asked'], (int) $a['loan']->id ) <=> array( $b['asked'], (int) $b['loan']->id ); } );
		foreach ( $items as $i => &$it ) {
			$it['arrived'] = $i + 1;
		}
		unset( $it );
		usort( $items, function ( $a, $b ) { return array( $a['local'] ? 0 : 1, $a['arrived'] ) <=> array( $b['local'] ? 0 : 1, $b['arrived'] ); } );
		foreach ( $items as $i => &$it ) {
			$it['pos'] = $i + 1;
		}
		unset( $it );
		return $items;
	}

	/** The item for this loan in its queue. */
	public static function mine( array $q, $loan_id ) {
		foreach ( $q as $it ) {
			if ( (int) $it['loan']->id === (int) $loan_id ) {
				return $it;
			}
		}
		return null;
	}

	/** "1st", "2nd", "3rd", "4th". */
	public static function nth( $n ) {
		$n = (int) $n;
		$s = ( $n % 100 >= 11 && $n % 100 <= 13 ) ? 'th' : ( array( 'th', 'st', 'nd', 'rd' )[ $n % 10 ] ?? 'th' );
		return $n . $s;
	}

	/** When they asked, e.g. "Thu 3 Dec, 16:12". */
	public static function asked( $mysql ) {
		$d = $mysql ? date_create( (string) $mysql, wp_timezone() ) : false; // stored in site time
		return $d ? $d->format( 'D j M, H:i' ) : '';
	}

	/** Why the first one goes first, in one sentence. */
	public static function why( array $q ) {
		$first = $q[0];
		$name  = $first['rider'] ? $first['rider']->name : 'The first rider';
		if ( $first['arrived'] > 1 ) {
			return 'Local first: ' . $name . ' is local, so they go ahead of the visitor who asked earlier.';
		}
		$all_local = ! in_array( false, wp_list_pluck( $q, 'local' ), true );
		return 'First come, first served' . ( $all_local ? '' : ' (and local)' ) . ': ' . $name . ' asked first.';
	}

	/** Lines for emails and screens: "1. Piet van Rooijen · Local · asked Thu 3 Dec, 15:58 · this one". */
	public static function lines( array $q, $this_id = 0 ) {
		$out = array();
		foreach ( $q as $it ) {
			$out[] = $it['pos'] . '. ' . ( $it['rider'] ? $it['rider']->name : '?' ) . ' · ' . self::label( $it['rider'] ) . ' · ' . self::nth( $it['arrived'] ) . ' to ask, ' . self::asked( $it['asked'] ) . ( (int) $it['loan']->id === (int) $this_id ? ' · this one' : '' );
		}
		return $out;
	}
}
