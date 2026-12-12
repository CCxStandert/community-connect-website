<?php
defined( 'ABSPATH' ) || exit;

/**
 * Workshop, Stock, Events and Notes: the rest of the old app.
 *
 * Each is a small private table described by a field list, so the admin screens, saving,
 * CSV import and validation all come from one definition.
 */
class CC_Fleet_Records {

	const MAINT_TYPES  = array( 'inspection' => 'Inspection', 'repair' => 'Repair', 'service' => 'Service', 'cleaning' => 'Cleaning', 'upgrade' => 'Upgrade' );
	const EVENT_TYPES  = array( 'Gravel', 'Gravel Adventure', 'Group ride', 'Getaway', 'Road', 'Bikepacking', 'Other' ); // Before 0.12 (single type).
	/** Event categories: an event can have several. "race" brings the racing terms. */
	const EVENT_CATS   = array(
		'race'        => 'Race',
		'social'      => 'Social ride',
		'overnight'   => 'Overnight bikepacking',
		'bikepacking' => 'Bikepacking trip',
		'gravel'      => 'Gravel',
		'road'        => 'Road',
		'getaway'     => 'Getaway',
		'group'       => 'Group ride',
		'mtb'         => 'Mountain bike',
		'other'       => 'Other',
	);

	/**
	 * An event's categories as keys. Reads the stored list ("race,gravel") and, for events saved
	 * before 0.12, the old single type ("Gravel" → race + gravel, "Group ride" → social + gravel).
	 */
	public static function event_cats( $e_or_type, $name = '' ) {
		$type = is_object( $e_or_type ) ? (string) $e_or_type->type : (string) $e_or_type;
		$name = is_object( $e_or_type ) ? (string) $e_or_type->name : (string) $name;
		// New values are lists of lowercase keys ("race,gravel"). Anything else is an old single type
		// ("Gravel", "Group ride", "Gravel race" from a CSV): read it word by word.
		$tokens = array_filter( array_map( 'trim', explode( ',', $type ) ) );
		if ( $tokens && ! array_diff( $tokens, array_keys( self::EVENT_CATS ) ) ) {
			return array_values( array_unique( $tokens ) );
		}
		$legacy = array(
			'gravel' => array( 'race', 'gravel' ), 'gravel adventure' => array( 'race', 'gravel' ), 'group ride' => array( 'social', 'gravel' ),
			'getaway' => array( 'getaway' ), 'road' => array( 'race', 'road' ), 'bikepacking' => array( 'bikepacking' ), 'other' => array( 'other' ),
		);
		$t    = strtolower( trim( $type ) );
		$keys = $legacy[ $t ] ?? array();
		if ( ! $keys ) {
			foreach ( array( 'race' => '/race|fondo|classic|100|miler/', 'social' => '/social|group ride|coffee|community ride/', 'overnight' => '/overnight/', 'bikepacking' => '/bikepack|bike-pack/', 'getaway' => '/getaway/', 'gravel' => '/gravel/', 'road' => '/road/' ) as $k => $re ) {
				if ( preg_match( $re, $t ) ) {
					$keys[] = $k;
				}
			}
		}
		if ( ! $keys ) {
			$keys = array( 'other' );
		}
		if ( in_array( 'race', $keys, true ) && preg_match( '/group ride|social|women.?s .*(ride|adventure)|coffee/i', $name ) ) {
			$keys = array_values( array_diff( $keys, array( 'race' ) ) );
			array_unshift( $keys, 'social' );
		}
		if ( preg_match( '/overnight/i', $name ) ) {
			$keys[] = 'overnight';
		}
		return array_values( array_unique( $keys ) );
	}

	public static function event_cat_labels( $e ) {
		return array_map( function ( $k ) { return self::EVENT_CATS[ $k ]; }, self::event_cats( $e ) );
	}

	/** A ride that repeats (“Every Friday at sunrise”): listed by its schedule, not by a date. */
	public static function is_regular( $e ) {
		return $e && '' !== trim( (string) ( $e->schedule ?? '' ) );
	}

	/**
	 * Regular rides still running: not cancelled, started (or starting soon) and not past “Until”.
	 * Upcoming one-off events come from query(); these are added on top of them.
	 */
	public static function regular_events( $to = '' ) {
		global $wpdb;
		$t     = self::table( 'events' );
		$today = CC_Fleet_Settings::today();
		$to    = $to ?: CC_Fleet_Loans::add_days( $today, 365 );
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t WHERE cancelled = 0 AND schedule <> '' AND start_date <= %s AND ( end_date IS NULL OR end_date >= %s ) ORDER BY start_date ASC, id ASC", $to, $today ) ); // phpcs:ignore
	}

	public static function is_race( $e ) {
		return $e && in_array( 'race', self::event_cats( $e ), true );
	}

	/** v0.12: store every event's categories as keys. */
	public static function migrate_event_cats() {
		global $wpdb;
		foreach ( $wpdb->get_results( 'SELECT id, type, name FROM ' . self::table( 'events' ) ) as $e ) { // phpcs:ignore
			$keys = implode( ',', self::event_cats( $e ) );
			if ( $keys !== $e->type ) {
				$wpdb->update( self::table( 'events' ), array( 'type' => $keys ), array( 'id' => $e->id ) );
			}
		}
	}
	const NOTE_STATUS  = array( 'active' => 'Active', 'archived' => 'Archived' );

	/** Field definitions: key => [label, type, options/extra]. */
	public static function fields( $kind ) {
		switch ( $kind ) {
			case 'maintenance':
				return array(
					'bike_id'     => array( 'Bike', 'bike' ),
					'type'        => array( 'Type', 'select', self::MAINT_TYPES ),
					'status'      => array( 'Status', 'select', array( 'scheduled' => 'Scheduled', 'completed' => 'Completed' ) ),
					'work_date'   => array( 'Date', 'date' ),
					'cost'        => array( 'Cost (R)', 'number' ),
					'technician'  => array( 'Technician / shop', 'text' ),
					'description' => array( 'What was done / needs doing', 'textarea' ),
				);
			case 'stock':
				return array(
					'name'      => array( 'Item', 'text' ),
					'art_no'    => array( 'Article no.', 'text', 'The supplier’s number, e.g. Standert 107943.' ),
					'category'  => array( 'Category', 'text' ),
					'quantity'  => array( 'In stock (both places together)', 'number' ),
					'qty_shop'  => array( 'Of these, at the bike shop', 'number', 'The rest is at our base. The bike shop sees and uses only what is at the shop.' ),
					'min_qty'   => array( 'Minimum level', 'number', 'Flagged as low when stock is at or below 1.5× this' ),
					'cost_eur'  => array( 'Our cost per piece (€)', 'money' ),
					'sell'      => array( 'May the bike shop sell it?', 'select', array( 'no' => 'No: for our bikes only', 'yes' => 'Yes: the bike shop may sell it' ) ),
					'price_zar' => array( 'Selling price per piece (R)', 'money', 'What the customer pays. Left empty on an item for sale: our cost + the markup from the settings.' ),
					'sale_keep' => array( 'Keep back for our bikes', 'number', 'The bike shop can sell until this many are left on its shelf.' ),
					'market'    => array( 'Price elsewhere in South Africa', 'text', 'For comparison only, e.g. “R 250–450 online”.' ),
					'color'     => array( 'Colour tag', 'color' ),
					'image_url' => array( 'Image URL', 'url' ),
					'notes'     => array( 'Notes', 'textarea' ),
				);
			case 'events':
				return array(
					'name'         => array( 'Event', 'text' ),
					'type'         => array( 'Categories', 'multi', self::EVENT_CATS ),
					'start_date'   => array( 'Date', 'date' ),
					'end_date'     => array( 'Until (multi-day)', 'date', 'Leave empty for a one-day event' ),
					'schedule'     => array( 'Regular ride: how it happens', 'text', 'For rides that repeat, e.g. “Every Friday at sunrise”. Filled in, the ride stays on the website from the Date until “Until” (or for good) and shows this text instead of a date.' ),
					'location'     => array( 'Location', 'text' ),
					'cancelled'    => array( 'Cancelled', 'checkbox' ),
					'bikes_count'  => array( 'Bikes attended', 'number', 'Filled in automatically from linked loans; type a number to override' ),
					'description'  => array( 'Description', 'textarea' ),
					'image_url'    => array( 'Image URL', 'url' ),
					'link'         => array( 'Link (race page, Instagram, Strava)', 'url' ),
					'show_on_site' => array( 'Show on the website', 'checkbox' ),
				);
			case 'notes':
				return array(
					'title'     => array( 'Title', 'text' ),
					'category'  => array( 'Category', 'text' ),
					'content'   => array( 'Note', 'textarea' ),
					'image_url' => array( 'Image URL', 'url' ),
					'status'    => array( 'Status', 'select', self::NOTE_STATUS ),
				);
		}
		return array();
	}

	public static function init() {
		add_shortcode( 'cc_events', array( __CLASS__, 'shortcode_events' ) );
	}

	/**
	 * [cc_events show="upcoming|past|all" limit="6"]: events ticked "Show on the website".
	 * Only public fields are printed: no riders, no loans.
	 */
	public static function shortcode_events( $atts ) {
		$a     = shortcode_atts( array( 'show' => 'upcoming', 'limit' => 6 ), $atts, 'cc_events' );
		$today = CC_Fleet_Settings::today();
		$args  = array( 'where' => array( 'show_on_site' => 1, 'cancelled' => 0 ), 'limit' => max( 1, min( 50, (int) $a['limit'] ) ) );
		if ( 'upcoming' === $a['show'] ) {
			$args += array( 'from' => $today, 'order' => 'ASC' );
		} elseif ( 'past' === $a['show'] ) {
			$args += array( 'to' => CC_Fleet_Loans::add_days( $today, -1 ), 'order' => 'DESC' );
		}
		$rows = self::query( 'events', $args );
		if ( 'past' !== $a['show'] ) {
			$regular = array_filter( self::regular_events(), function ( $e ) { return (int) $e->show_on_site; } );
			$ids     = wp_list_pluck( $rows, 'id' );
			$rows    = array_merge( array_values( array_filter( $regular, function ( $e ) use ( $ids ) { return ! in_array( $e->id, $ids, false ); } ) ), array_values( array_filter( $rows, function ( $e ) { return ! self::is_regular( $e ); } ) ) );
		}
		if ( ! $rows ) {
			return '<p class="cc-events-empty">Nothing on the calendar right now. Follow along on Instagram.</p>';
		}
		CC_Fleet_Frontend::register_assets();
		wp_enqueue_style( 'cc-fleet' );
		$html = '<ul class="cc-events">';
		foreach ( $rows as $e ) {
			$img   = preg_match( '/\.(jpe?g|png|webp|gif)(\?|$)/i', $e->image_url ) ? '<img src="' . esc_url( $e->image_url ) . '" alt="" loading="lazy">' : '';
			$when  = self::is_regular( $e ) ? (string) $e->schedule : wp_date( 'j M', strtotime( $e->start_date . ' 12:00' ) ) . ( $e->end_date ? '–' . wp_date( 'j M', strtotime( $e->end_date . ' 12:00' ) ) : '' );
			$html .= sprintf( '<li class="cc-event">%s<div class="cc-event__body"><p class="cc-event__meta">%s · %s · %s</p><h3 class="cc-event__name">%s</h3><p>%s</p>%s</div></li>',
				$img, esc_html( $when ), esc_html( $e->location ), esc_html( implode( ' · ', self::event_cat_labels( $e ) ) ), esc_html( $e->name ), esc_html( wp_trim_words( (string) $e->description, 28 ) ),
				$e->link ? '<a class="cc-event__link" href="' . esc_url( $e->link ) . '" target="_blank" rel="noopener">More →</a>' : '' );
		}
		return $html . '</ul>';
	}

	public static function kinds() {
		return array( 'maintenance' => 'Workshop', 'stock' => 'Stock', 'events' => 'Events', 'notes' => 'Notes' );
	}

	public static function table( $kind ) {
		return CC_Fleet_Install::table( $kind );
	}

	/* ---------------- Install ---------------- */

	public static function create_tables( $c ) {
		$m = self::table( 'maintenance' );
		$s = self::table( 'stock' );
		$e = self::table( 'events' );
		$n = self::table( 'notes' );
		dbDelta( "CREATE TABLE $m (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			bike_id bigint(20) unsigned NOT NULL DEFAULT 0,
			type varchar(20) NOT NULL DEFAULT 'service',
			status varchar(20) NOT NULL DEFAULT 'scheduled',
			work_date date DEFAULT NULL,
			cost decimal(10,2) NOT NULL DEFAULT 0,
			technician varchar(190) NOT NULL DEFAULT '',
			description text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY bike (bike_id),
			KEY status (status)
		) $c;" );
		dbDelta( "CREATE TABLE $s (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(190) NOT NULL DEFAULT '',
			category varchar(120) NOT NULL DEFAULT '',
			quantity int(11) NOT NULL DEFAULT 0,
			min_qty int(11) NOT NULL DEFAULT 0,
			location varchar(10) NOT NULL DEFAULT 'base',
			art_no varchar(40) NOT NULL DEFAULT '',
			qty_shop int(11) NOT NULL DEFAULT 0,
			cost_eur decimal(10,2) NOT NULL DEFAULT 0,
			sell varchar(3) NOT NULL DEFAULT 'no',
			price_zar decimal(10,2) NOT NULL DEFAULT 0,
			sale_keep int(11) NOT NULL DEFAULT 0,
			market varchar(190) NOT NULL DEFAULT '',
			color varchar(9) NOT NULL DEFAULT '',
			image_url varchar(500) NOT NULL DEFAULT '',
			notes text NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY category (category)
		) $c;" );
		dbDelta( "CREATE TABLE $e (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(190) NOT NULL DEFAULT '',
			type varchar(120) NOT NULL DEFAULT 'race,gravel',
			start_date date NOT NULL,
			end_date date DEFAULT NULL,
			location varchar(190) NOT NULL DEFAULT '',
			schedule varchar(190) NOT NULL DEFAULT '',
			cancelled tinyint(1) NOT NULL DEFAULT 0,
			bikes_count smallint(5) unsigned DEFAULT NULL,
			description text NULL,
			image_url varchar(500) NOT NULL DEFAULT '',
			link varchar(500) NOT NULL DEFAULT '',
			show_on_site tinyint(1) NOT NULL DEFAULT 0,
			source varchar(60) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY dates (start_date),
			KEY source (source)
		) $c;" );
		dbDelta( "CREATE TABLE $n (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			title varchar(190) NOT NULL DEFAULT '',
			category varchar(120) NOT NULL DEFAULT '',
			content text NULL,
			image_url varchar(500) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'active',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id)
		) $c;" );
	}

	/* ---------------- Read / write ---------------- */

	public static function get( $kind, $id ) {
		global $wpdb;
		if ( ! isset( self::kinds()[ $kind ] ) || ! is_numeric( $id ) ) {
			return null;
		}
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( $kind ) . ' WHERE id = %d', (int) $id ) );
	}

	/**
	 * @param array $args where (assoc, exact match), search, from/to (date column range), order, limit
	 */
	public static function query( $kind, array $args = array() ) {
		global $wpdb;
		$t      = self::table( $kind );
		$where  = array( '1=1' );
		$params = array();
		foreach ( (array) ( $args['where'] ?? array() ) as $col => $val ) {
			if ( isset( self::fields( $kind )[ $col ] ) || 'id' === $col ) {
				if ( is_array( $val ) ) {
					$where[] = "`$col` IN (" . implode( ',', array_fill( 0, count( $val ), '%s' ) ) . ')';
					$params  = array_merge( $params, $val );
				} else {
					$where[]  = "`$col` = %s";
					$params[] = $val;
				}
			}
		}
		$dcol = self::date_col( $kind );
		if ( $dcol && ! empty( $args['from'] ) ) {
			$where[]  = 'events' === $kind ? 'COALESCE(end_date, start_date) >= %s' : "`$dcol` >= %s";
			$params[] = $args['from'];
		}
		if ( $dcol && ! empty( $args['to'] ) ) {
			$where[]  = "`$dcol` <= %s";
			$params[] = $args['to'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like  = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$cols  = array_keys( array_filter( self::fields( $kind ), function ( $f ) { return in_array( $f[1], array( 'text', 'textarea' ), true ); } ) );
			$where[] = '(' . implode( ' OR ', array_map( function ( $c ) { return "`$c` LIKE %s"; }, $cols ) ) . ')';
			$params  = array_merge( $params, array_fill( 0, count( $cols ), $like ) );
		}
		$order = 'ASC' === strtoupper( $args['order'] ?? '' ) ? 'ASC' : 'DESC';
		$by    = $args['orderby'] ?? ( $dcol ?: 'updated_at' );
		$by    = preg_replace( '/[^a-z_]/', '', $by );
		$limit = max( 1, min( 1000, (int) ( $args['limit'] ?? 200 ) ) );
		$sql   = "SELECT * FROM $t WHERE " . implode( ' AND ', $where ) . " ORDER BY `$by` $order, id $order LIMIT $limit";
		return $params ? $wpdb->get_results( $wpdb->prepare( $sql, $params ) ) : $wpdb->get_results( $sql ); // phpcs:ignore
	}

	public static function date_col( $kind ) {
		return array( 'maintenance' => 'work_date', 'events' => 'start_date' )[ $kind ] ?? '';
	}

	/** Validate + store. Returns id or WP_Error. */
	public static function save( $kind, array $in, $id = 0 ) {
		global $wpdb;
		$row = array();
		foreach ( self::fields( $kind ) as $key => $f ) {
			if ( 'checkbox' === $f[1] ) {
				$row[ $key ] = empty( $in[ $key ] ) ? 0 : 1;
				continue;
			}
			if ( ! array_key_exists( $key, $in ) ) {
				continue;
			}
			$v = is_string( $in[ $key ] ) ? trim( wp_unslash( $in[ $key ] ) ) : $in[ $key ];
			switch ( $f[1] ) {
				case 'textarea': $v = sanitize_textarea_field( $v ); break;
				case 'url':      $v = esc_url_raw( $v ); break;
				// Cost, quantity and minimum are NOT NULL columns: an empty field is 0 (MySQL strict mode refuses NULL there).
				case 'number':   $v = '' === $v || null === $v ? ( in_array( $key, array( 'cost', 'quantity', 'min_qty', 'qty_shop', 'sale_keep' ), true ) ? 0 : null ) : ( 'cost' === $key ? round( (float) str_replace( ',', '.', (string) $v ), 2 ) : (int) $v ); break;
				case 'money':    $v = max( 0, round( (float) str_replace( array( 'R', '€', ' ', ',' ), array( '', '', '', '.' ), (string) $v ), 2 ) ); break;
				case 'date':     $v = CC_Fleet_Import::date( (string) $v ) ?: null; break;
				case 'bike':     $v = (int) $v; break;
				case 'color':    $v = preg_match( '/^#[0-9a-f]{3,8}$/i', (string) $v ) ? $v : ''; break;
				case 'select':   $v = isset( $f[2][ $v ] ) ? $v : array_key_first( $f[2] ); break;
				case 'multi':    $v = implode( ',', is_array( $v ) ? array_values( array_intersect( array_map( 'sanitize_key', $v ), array_keys( $f[2] ) ) ) : self::event_cats( (string) $v, (string) ( $in['name'] ?? '' ) ) ); break;
				default:         $v = sanitize_text_field( $v );
			}
			$row[ $key ] = $v;
		}
		// Required fields.
		$need = array( 'maintenance' => 'bike_id', 'stock' => 'name', 'events' => 'name', 'notes' => 'title' )[ $kind ];
		if ( empty( $row[ $need ] ) && ! ( $id && ! array_key_exists( $need, $row ) ) ) {
			return new WP_Error( 'cc_required', self::fields( $kind )[ $need ][0] . ' is required.' );
		}
		if ( 'events' === $kind ) {
			if ( empty( $row['start_date'] ) && ! $id ) {
				return new WP_Error( 'cc_required', 'Date is required.' );
			}
			if ( ! empty( $row['end_date'] ) && ! empty( $row['start_date'] ) && $row['end_date'] < $row['start_date'] ) {
				$row['end_date'] = $row['start_date'];
			}
			if ( isset( $row['end_date'] ) && $row['end_date'] === ( $row['start_date'] ?? null ) ) {
				$row['end_date'] = null;
			}
		}
		if ( 'maintenance' === $kind && empty( $row['work_date'] ) && ! $id ) {
			$row['work_date'] = CC_Fleet_Settings::today();
		}
		if ( 'stock' === $kind ) {
			$row = self::stock_rules( $row, $id ? self::get( 'stock', $id ) : null );
		}
		$row['updated_at'] = current_time( 'mysql' );
		if ( $id ) {
			$wpdb->update( self::table( $kind ), $row, array( 'id' => (int) $id ) );
		} else {
			$row['created_at'] = $row['updated_at'];
			if ( false === $wpdb->insert( self::table( $kind ), $row ) || ! $wpdb->insert_id ) {
				return new WP_Error( 'cc_db', 'Could not save: ' . ( $wpdb->last_error ?: 'database error' ) );
			}
			$id = (int) $wpdb->insert_id;
		}
		CC_Fleet_Install::log( $kind, $id, 'saved' );
		return (int) $id;
	}

	public static function delete( $kind, $id ) {
		global $wpdb;
		if ( 'events' === $kind ) {
			$wpdb->update( CC_Fleet_Loans::table(), array( 'event_id' => 0 ), array( 'event_id' => (int) $id ) );
		}
		$wpdb->delete( self::table( $kind ), array( 'id' => (int) $id ) );
		CC_Fleet_Install::log( $kind, $id, 'deleted' );
	}

	/* ---------------- Stock helpers ---------------- */

	/** ok / low / out. */
	public static function stock_level( $item ) {
		if ( (int) $item->quantity <= 0 ) {
			return 'out';
		}
		// Like the old app: flag it while there is still a little buffer (up to 1.5x the minimum).
		return (int) $item->min_qty > 0 && (int) $item->quantity <= 1.5 * (int) $item->min_qty ? 'low' : 'ok';
	}

	/**
	 * Stock lives in two places: `quantity` is everything we own, `qty_shop` is the part of it on the
	 * bike shop's shelf. The rest is at our base.
	 */
	public static function at_shop( $item ) {
		return max( 0, min( (int) $item->quantity, (int) ( $item->qty_shop ?? 0 ) ) );
	}

	public static function at_base( $item ) {
		return max( 0, (int) $item->quantity - self::at_shop( $item ) );
	}

	/** How many the bike shop may still sell: what is on its shelf, less what we keep back for our bikes. */
	public static function can_sell( $item ) {
		if ( 'yes' !== ( $item->sell ?? 'no' ) || (float) ( $item->price_zar ?? 0 ) <= 0 ) {
			return 0;
		}
		return max( 0, self::at_shop( $item ) - (int) ( $item->sale_keep ?? 0 ) );
	}

	/** Our cost plus the markup, in rand, rounded up to the next R 5. 0 when we don't know the cost. */
	public static function price_from_cost( $cost_eur ) {
		$rate = (float) CC_Fleet_Settings::get( 'eur_zar' );
		$up   = (float) CC_Fleet_Settings::get( 'stock_markup' );
		if ( (float) $cost_eur <= 0 || $rate <= 0 ) {
			return 0.0;
		}
		return (float) ( ceil( (float) $cost_eur * $rate * ( 1 + $up / 100 ) / 5 ) * 5 );
	}

	/** Keeps a stock row sane on save: the shop never holds more than we own, and an item for sale gets a price. */
	private static function stock_rules( array $row, $old ) {
		$total = array_key_exists( 'quantity', $row ) ? (int) $row['quantity'] : (int) ( $old->quantity ?? 0 );
		if ( array_key_exists( 'quantity', $row ) ) {
			$row['quantity'] = max( 0, $total );
		}
		if ( array_key_exists( 'qty_shop', $row ) ) {
			$row['qty_shop'] = max( 0, min( max( 0, $total ), (int) $row['qty_shop'] ) );
		} elseif ( $old && (int) $old->qty_shop > max( 0, $total ) ) {
			$row['qty_shop'] = max( 0, $total );
		}
		$sell  = $row['sell'] ?? ( $old->sell ?? 'no' );
		$price = array_key_exists( 'price_zar', $row ) ? (float) $row['price_zar'] : (float) ( $old->price_zar ?? 0 );
		$cost  = array_key_exists( 'cost_eur', $row ) ? (float) $row['cost_eur'] : (float) ( $old->cost_eur ?? 0 );
		if ( 'yes' === $sell && $price <= 0 && $cost > 0 ) {
			$row['price_zar'] = self::price_from_cost( $cost );
		}
		return $row;
	}

	/**
	 * Add or take pieces. $place is where: 'base' (default) or 'shop'.
	 * Taking from the base never eats into what is on the shop's shelf, and the other way round.
	 */
	public static function adjust_stock( $id, $delta, $reason = '', $place = 'base' ) {
		global $wpdb;
		$t = self::table( 'stock' );
		$d = (int) $delta;
		if ( 'shop' === $place ) {
			// Both the shelf and the total move; neither goes below what the shelf holds.
			$wpdb->query( $wpdb->prepare( "UPDATE $t SET quantity = GREATEST(0, quantity + GREATEST(%d, -qty_shop)), qty_shop = GREATEST(0, qty_shop + %d), updated_at = %s WHERE id = %d", $d, $d, current_time( 'mysql' ), (int) $id ) );
		} else {
			$wpdb->query( $wpdb->prepare( "UPDATE $t SET quantity = GREATEST(qty_shop, quantity + %d), updated_at = %s WHERE id = %d", $d, current_time( 'mysql' ), (int) $id ) );
		}
		CC_Fleet_Install::log( 'stock', $id, $d > 0 ? 'added' : 'used', trim( sprintf( '%+d %s', $d, 'shop' === $place ? 'at the bike shop' : 'at the base' ) . ( '' !== $reason ? ' · ' . $reason : '' ) ) );
	}

	/** Move pieces between our base and the bike shop. $to is 'shop' or 'base'. Returns how many moved. */
	public static function move_stock( $id, $n, $to ) {
		global $wpdb;
		$item = self::get( 'stock', $id );
		if ( ! $item ) {
			return 0;
		}
		$n = max( 0, min( (int) $n, 'shop' === $to ? self::at_base( $item ) : self::at_shop( $item ) ) );
		if ( $n ) {
			$wpdb->update( self::table( 'stock' ), array( 'qty_shop' => self::at_shop( $item ) + ( 'shop' === $to ? $n : -$n ), 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $id ) );
			CC_Fleet_Install::log( 'stock', $id, 'moved', $n . ' ' . ( 'shop' === $to ? 'from the base to the bike shop' : 'from the bike shop back to the base' ) );
		}
		return $n;
	}

	public static function low_stock() {
		return array_values( array_filter( self::query( 'stock', array( 'orderby' => 'name', 'order' => 'ASC', 'limit' => 500 ) ), function ( $i ) {
			return 'ok' !== self::stock_level( $i );
		} ) );
	}

	/* ---------------- Event helpers ---------------- */

	public static function event_end( $e ) {
		return $e->end_date ?: $e->start_date;
	}

	/** Worked out from the dates, so it never goes stale: upcoming / ongoing / completed / cancelled. */
	public static function event_status( $e ) {
		if ( (int) $e->cancelled ) {
			return 'cancelled';
		}
		$today = CC_Fleet_Settings::today();
		if ( $e->start_date > $today ) {
			return 'upcoming';
		}
		return self::event_end( $e ) >= $today ? 'ongoing' : 'completed';
	}

	public static function event_loans( $event_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . CC_Fleet_Loans::table() . " WHERE event_id = %d AND status NOT IN ('declined') ORDER BY start_date ASC", (int) $event_id ) );
	}

	public static function bikes_at( $e ) {
		if ( null !== $e->bikes_count && '' !== $e->bikes_count ) {
			return (int) $e->bikes_count;
		}
		return count( array_filter( self::event_loans( $e->id ), function ( $l ) { return 'cancelled' !== $l->status; } ) );
	}

	/**
	 * Link loans to events when the loan's plan names the event and the loan covers its dates
	 * (with a few days either side for travel). Only fills loans that have no event yet.
	 */
	public static function auto_link_events() {
		global $wpdb;
		$linked = 0;
		$norm   = function ( $s ) {
			$s = strtolower( remove_accents( (string) $s ) );
			$s = preg_replace( '/\b(the|race|20\d\d|powered by.*|bicycle|cancelled)\b/', ' ', $s );
			$s = str_replace( array( 'tanqua', 'riebeeck', 'malmsbury', 'gallow ', 'canolla' ), array( 'tankwa', 'riebeek', 'malmesbury', 'gallows ', 'canola' ), $s );
			return trim( preg_replace( '/[^a-z0-9#]+/', ' ', $s ) );
		};
		foreach ( self::query( 'events', array( 'limit' => 1000 ) ) as $e ) {
			$key = $norm( $e->name );
			$key = preg_replace( '/^gravel group ride (#\d).*$/', 'ggr $1', $key );
			if ( strlen( $key ) < 4 ) {
				continue;
			}
			// The loan must overlap the event, give or take three days for travel.
			$latest_start = CC_Fleet_Loans::add_days( self::event_end( $e ), 3 );
			$earliest_end = CC_Fleet_Loans::add_days( $e->start_date, -3 );
			$loans = $wpdb->get_results( $wpdb->prepare( 'SELECT id, plan FROM ' . CC_Fleet_Loans::table() . ' WHERE event_id = 0 AND start_date <= %s AND end_date >= %s', $latest_start, $earliest_end ) );
			foreach ( $loans as $l ) {
				$plan = $norm( $l->plan );
				$plan = preg_replace( '/ccxstandert ggr (#?\d)/', 'ggr #$1', $plan );
				$plan = str_replace( '##', '#', $plan );
				$words = array_filter( explode( ' ', $key ), function ( $w ) { return strlen( $w ) > 2 || '#' === $w[0]; } );
				$hit   = $words && count( array_filter( $words, function ( $w ) use ( $plan ) { return false !== strpos( ' ' . $plan . ' ', ' ' . $w ); } ) ) === count( $words );
				if ( $hit ) {
					$wpdb->update( CC_Fleet_Loans::table(), array( 'event_id' => $e->id ), array( 'id' => $l->id ) );
					$linked++;
				}
			}
		}
		return $linked;
	}

	/* ---------------- Maintenance helpers ---------------- */

	/** Scheduled work that is due puts the bike in the workshop; finishing it puts the bike back. */
	public static function sync_bike_state( $maint_id ) {
		$m = self::get( 'maintenance', $maint_id );
		if ( ! $m || ! $m->bike_id ) {
			return;
		}
		$state = CC_Fleet_Bikes::get( $m->bike_id, 'state' );
		if ( 'scheduled' === $m->status && $m->work_date && $m->work_date <= CC_Fleet_Settings::today() && 'active' === $state ) {
			CC_Fleet_Bikes::set( $m->bike_id, 'state', 'workshop' );
		}
		if ( 'completed' === $m->status && 'workshop' === $state ) {
			$open = self::query( 'maintenance', array( 'where' => array( 'bike_id' => $m->bike_id, 'status' => 'scheduled' ), 'to' => CC_Fleet_Settings::today(), 'limit' => 1 ) );
			if ( ! $open ) {
				CC_Fleet_Bikes::set( $m->bike_id, 'state', 'active' );
			}
		}
	}

	/** Daily: put bikes with due work in the workshop. */
	public static function daily() {
		foreach ( self::query( 'maintenance', array( 'where' => array( 'status' => 'scheduled' ), 'to' => CC_Fleet_Settings::today(), 'limit' => 200 ) ) as $m ) {
			self::sync_bike_state( $m->id );
		}
	}

	/* ---------------- CSV import ---------------- */

	/** Same columns as the field keys; old-app spellings are accepted too. */
	public static function import_csv( $kind, $rows ) {
		$res     = array( 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => array() );
		$aliases = array( 'date' => array( 'maintenance' => 'work_date', 'events' => 'start_date' ), 'bike' => 'bike_id', 'min' => 'min_qty', 'minimum' => 'min_qty', 'qty' => 'quantity', 'by' => 'technician', 'title' => array( 'notes' => 'title' ) );
		foreach ( $rows as $i => $r ) {
			$in = array();
			foreach ( $r as $k => $v ) {
				$k = strtolower( trim( (string) $k ) );
				$a = $aliases[ $k ] ?? $k;
				$a = is_array( $a ) ? ( $a[ $kind ] ?? $k ) : $a;
				$in[ $a ] = trim( (string) $v );
			}
			if ( 'maintenance' === $kind ) {
				$in['bike_id'] = CC_Fleet_Bikes::find_by_cc_id( $in['bike_id'] ?? '' ) ?: 0;
				$in['type']    = strtolower( $in['type'] ?? 'service' );
				$in['status']  = strtolower( $in['status'] ?? 'completed' );
			}
			if ( 'notes' === $kind ) {
				$in['status'] = strtolower( $in['status'] ?? 'active' );
			}
			if ( 'stock' === $kind ) {
				$in['sell'] = in_array( strtolower( $in['sell'] ?? '' ), array( 'yes', '1', 'true', 'y' ), true ) ? 'yes' : 'no';
				// Older files said where the whole item is kept: "shop" means every piece is on the shop's shelf.
				if ( ! isset( $in['qty_shop'] ) && 'shop' === strtolower( $in['location'] ?? '' ) ) {
					$in['qty_shop'] = $in['quantity'] ?? 0;
				}
			}
			if ( 'events' === $kind ) {
				$in['cancelled']    = ! empty( $in['cancelled'] ) && ! in_array( strtolower( $in['cancelled'] ), array( '0', 'no', 'false' ), true );
				$in['show_on_site'] = ! empty( $in['show_on_site'] ) && ! in_array( strtolower( $in['show_on_site'] ), array( '0', 'no', 'false' ), true );
			}
			$dupe = self::find_duplicate( $kind, $in );
			if ( $dupe ) {
				$res['skipped']++;
				continue;
			}
			$id = self::save( $kind, $in );
			if ( is_wp_error( $id ) ) {
				$res['errors'][] = 'Row ' . ( $i + 2 ) . ': ' . $id->get_error_message();
				continue;
			}
			$res['created']++;
		}
		if ( 'events' === $kind ) {
			$res['linked'] = self::auto_link_events();
			// Keep a typed-in bike count only where it says more than the linked loans do.
			global $wpdb;
			foreach ( self::query( 'events', array( 'limit' => 1000 ) ) as $e ) {
				if ( null !== $e->bikes_count && count( array_filter( self::event_loans( $e->id ), function ( $l ) { return 'cancelled' !== $l->status; } ) ) >= (int) $e->bikes_count ) {
					$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table( 'events' ) . ' SET bikes_count = NULL WHERE id = %d', $e->id ) );
				}
			}
		}
		CC_Fleet_Install::log( 'import', 0, $kind, wp_json_encode( array_diff_key( $res, array( 'errors' => 1 ) ) ) );
		return $res;
	}

	/** Importing the same file twice adds nothing. */
	private static function find_duplicate( $kind, array $in ) {
		global $wpdb;
		$t = self::table( $kind );
		switch ( $kind ) {
			case 'stock':
				return $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE name = %s LIMIT 1", $in['name'] ?? '' ) );
			case 'events':
				return $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE name = %s AND start_date = %s LIMIT 1", $in['name'] ?? '', CC_Fleet_Import::date( $in['start_date'] ?? '' ) ) );
			case 'notes':
				return $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE LOWER(title) = LOWER(%s) AND content = %s LIMIT 1", $in['title'] ?? '', sanitize_textarea_field( $in['content'] ?? '' ) ) );
			case 'maintenance':
				return $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t WHERE bike_id = %d AND work_date = %s AND description = %s LIMIT 1", (int) ( $in['bike_id'] ?? 0 ), CC_Fleet_Import::date( $in['work_date'] ?? '' ), sanitize_textarea_field( $in['description'] ?? '' ) ) );
		}
		return null;
	}
}
