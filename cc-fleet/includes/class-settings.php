<?php
defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings, stored as one option.
 */
class CC_Fleet_Settings {

	const OPTION = 'cc_fleet_settings';

	public static function defaults() {
		return array(
			'notify_emails'        => get_option( 'admin_email' ),
			'from_name'            => 'Community Connect',
			'from_email'           => '',      // Sender address for all bike emails, e.g. bikes@…; empty = the site's default.
			'buffer_days'          => 1,       // Free days after each loan (washing, small fixes, late returns).
			'same_day_handoff'     => 0,       // Only used with 0 buffer days: a loan may start on the day the previous one ends.
			'min_notice_days'      => 1,       // Requests must start at least this many days from today.
			'usual_loan_days'      => 7,       // What riders are told is normal; longer requests need a reason (not enforced).
			'max_loan_days'        => 45,
			'max_advance_days'     => 365,     // Not used since 0.6: see book_until.
			'book_until'           => '',      // Last bookable day (Y-m-d). Empty: 31 Dec of next year.
			'requests_hold_dates'  => 0,       // If 1, pending requests also block the public calendar.
			'reminder_days_before' => 1,
			'ical_key'             => '',
			'rate_limit_per_hour'  => 5,
			'size_heights'         => "48:152-160\n50:158-166\n52:164-172\n54:170-178\n56:176-184\n58:182-191\n60:188-196",
			'agreement_url'        => '',
			'privacy_url'          => '',
			'race_terms'           => 'Racing is harder on a bike than riding. Any damage that happens while racing, crashes included, is yours to cover: we get it fixed at Woodstock Cycleworks and share the invoice, no markup.',
			'handoff_notes'        => '',      // Shown in the confirmation email, e.g. the pedals rule.
			'dropoff_place'        => '',      // Where bikes go back when no next rider is waiting.
			'base_address'         => '22 Hilyard Street, Woodstock, 7925', // Our base: default pick-up when nobody has the bike before.
			'shop_name'            => 'Woodstock Cycleworks', // Our bike shop for repairs.
			'shop_address'         => '321 Lower Main Road, Observatory, 7925',
			'shop_phone'           => '021 461 5634',
			'shop_hours'           => 'Mon–Fri 9:00–17:00, Sat 9:30–13:00',
			'shop_quote_limit'     => 450,     // Rand: bike shop quotes up to this are approved straight away.
			'shop_sale_share'      => 0,       // Percent of each stock sale the bike shop keeps; the rest comes off its next repair invoice.
			'eur_zar'              => '18.89', // Rand per euro: turns our cost (in euro) into a selling price for stock the shop may sell.
			'stock_markup'         => 30,      // Percent on top of our cost for stock the bike shop may sell.
			'require_two_step'     => 1,       // Crew + bike shop need the Two Factor plugin's second step (when it's installed).
			'clean_fee'            => 150,     // Rand: what a rider pays when they accept to cover a missed wash & re-wax.
			'base_contact'         => '',      // Who to call at the base, e.g. “Julian · +27 76 223 0218”.
			'instagram_handle'     => 'cc_x_standert',
			'whatsapp_number'      => '',      // The crew's WhatsApp, +27…; riders confirm their number by messaging it.
			'email_style'          => 'html',  // html or text.
			'review_rider_emails'  => 1,
			'waitlist_offer_hours' => 24,      // How long a waiting-list rider has to say yes to an offer.
			'waitlist_short_hours' => 48,      // Starts sooner than this: offer to several riders at once.
			'waitlist_short_count' => 3,       // How many riders get a short-notice offer together.       // Approve/decline/cancel/return/date emails open for editing before they go out.
			'delete_data_on_uninstall' => 0,
		);
	}

	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	public static function update( array $values ) {
		$all = self::all();
		foreach ( $values as $k => $v ) {
			if ( array_key_exists( $k, $all ) ) {
				$all[ $k ] = $v;
			}
		}
		update_option( self::OPTION, $all, false );
	}

	/** @return array<int,array{0:int,1:int}> size => [min_cm, max_cm] */
	public static function size_heights() {
		$out = array();
		foreach ( preg_split( '/\r?\n/', (string) self::get( 'size_heights' ) ) as $line ) {
			if ( preg_match( '/^\s*(\d+)\s*:\s*(\d+)\s*-\s*(\d+)/', $line, $m ) ) {
				$out[ (int) $m[1] ] = array( (int) $m[2], (int) $m[3] );
			}
		}
		return $out;
	}

	public static function today() {
		return wp_date( 'Y-m-d' );
	}
}
