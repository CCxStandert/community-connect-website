<?php
defined( 'ABSPATH' ) || exit;

/**
 * Getting back to a rider about a new request, before the crew says yes.
 *
 * Two things, alone or together:
 *
 *  - Offer a different bike. The request moves to the other bike and is "offered": the bike is held for
 *    the usual offer time (the waiting list's hours) while the rider decides. Yes takes it, no puts the
 *    request back on the bike they asked for, no answer in time does the same.
 *
 *  - Ask how they plan to ride. Community Connect is not a rental, so this is the vetting step: the
 *    rider ticks how they will take part and can add a line. The answer lands on the request and the
 *    crew then approves or declines as usual.
 *
 * With both, a yes to the bike does not confirm the booking: the request (now on the new bike) comes
 * back to the crew with the answer. A yes with no question asked confirms straight away.
 *
 * The rider answers on one small page (?cc_ask=1&t=<the loan's token>), linked from the email and from
 * My rides. Nothing happens on opening it, only on pressing a button, so mail scanners cannot answer.
 */
class CC_Fleet_Ask {

	/** How the rider can say they will ride. */
	const OPTIONS = array(
		'group'   => 'Join a Community Connect group ride',
		'event'   => 'Ride an event or a race',
		'friends' => 'Ride with friends or a local club',
		'solo'    => 'Mostly ride on my own',
	);

	/** Why another bike, as the crew picks it. */
	const WHY = array(
		'ride'  => 'Suits their ride better',
		'taken' => 'The one they asked for is taken',
		'size'  => 'Better size for them',
	);

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'rider_page' ), 1 );
		add_action( 'cc_fleet_loan_status', array( __CLASS__, 'on_status' ), 99, 3 );
	}

	/** Whatever ends an offer of another bike (a yes, the crew approving or cancelling by hand): forget which bike was asked for. */
	public static function on_status( $loan_id, $status, $old ) {
		global $wpdb;
		if ( 'offered' === $old && 'offered' !== $status ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . CC_Fleet_Loans::table() . " SET swap_from = '' WHERE id = %d AND swap_from <> ''", (int) $loan_id ) ); // phpcs:ignore
		}
	}

	public static function default_question() {
		return 'Community Connect isn’t a bike rental: our bikes are for riders who want to be part of the riding community here. How do you plan to ride while you’re here?';
	}

	/** The columns on the loans table, for sites where the table upgrade did not add them. */
	public static function ensure_columns() {
		global $wpdb;
		$t     = CC_Fleet_Loans::table();
		$quiet = $wpdb->suppress_errors( true );
		$have  = (array) $wpdb->get_col( "SHOW COLUMNS FROM `$t`", 0 ); // phpcs:ignore
		foreach ( array( 'swap_from' => "varchar(12) NOT NULL DEFAULT ''", 'ask_text' => 'text NULL', 'ask_at' => 'datetime NULL', 'ask_reply' => 'text NULL', 'ask_reply_at' => 'datetime NULL' ) as $col => $def ) {
			if ( $have && ! in_array( $col, $have, true ) ) {
				$wpdb->query( "ALTER TABLE `$t` ADD COLUMN `$col` $def" ); // phpcs:ignore
			}
		}
		$wpdb->suppress_errors( $quiet );
	}

	/* ---------------- Reading ---------------- */

	/** An offer of another bike the rider has not answered yet. */
	public static function is_swap( $loan ) {
		return $loan && 'offered' === $loan->status && '' !== (string) ( $loan->swap_from ?? '' );
	}

	/** A question the rider has not answered yet. */
	public static function question_open( $loan ) {
		return $loan && '' !== trim( (string) ( $loan->ask_text ?? '' ) ) && empty( $loan->ask_reply_at ) && in_array( $loan->status, array( 'requested', 'offered' ), true );
	}

	public static function url( $loan ) {
		return add_query_arg( array( 'cc_ask' => 1, 't' => $loan->token ), home_url( '/' ) );
	}

	private static function first( $loan ) {
		$r = CC_Fleet_Riders::get( $loan->rider_id );
		return $r && $r->name ? strtok( $r->name, ' ' ) : 'The rider';
	}

	private static function dates( $loan ) {
		return wp_date( 'D j M', strtotime( $loan->start_date . ' 12:00' ) ) . ' → ' . wp_date( 'D j M', strtotime( $loan->end_date . ' 12:00' ) );
	}

	private static function crew_url() {
		return class_exists( 'CC_Fleet_App' ) ? CC_Fleet_App::url() . '#reqs' : admin_url( 'admin.php?page=cc-fleet' );
	}

	/** Does the bike fit the rider's height? Unknown height or range counts as a fit. */
	private static function fits( $bike_id, $rider ) {
		if ( ! $rider || ! $rider->height_cm ) {
			return true;
		}
		$range = CC_Fleet_Bikes::rider_range( $bike_id );
		return ! $range || ( (int) $rider->height_cm >= $range[0] && (int) $rider->height_cm <= $range[1] );
	}

	/**
	 * The bikes the crew could offer instead: free for the request's dates, not the one asked for.
	 * Bikes that fit the rider's height come first. Then, when the bike asked for is taken, its own kind
	 * (the closest replacement); when it is free, the other kinds (the reason to offer something else).
	 */
	public static function alternatives( $loan ) {
		$rider = CC_Fleet_Riders::get( $loan->rider_id );
		$cat   = $loan->bike_id ? (string) CC_Fleet_Bikes::get( $loan->bike_id, 'category' ) : '';
		$taken = $loan->bike_id && ! CC_Fleet_Loans::is_available( $loan->bike_id, $loan->start_date, $loan->end_date, (int) $loan->id, true );
		$out   = array();
		foreach ( CC_Fleet_Bikes::public_ids() as $id ) {
			if ( (int) $id === (int) $loan->bike_id || ! CC_Fleet_Loans::is_available( $id, $loan->start_date, $loan->end_date, (int) $loan->id, true ) ) {
				continue;
			}
			$range = CC_Fleet_Bikes::rider_range( $id );
			$out[] = array(
				'id'    => (int) $id,
				'cc'    => (string) CC_Fleet_Bikes::get( $id, 'cc_id' ),
				'name'  => trim( CC_Fleet_Bikes::get( $id, 'model' ) . ' ' . CC_Fleet_Bikes::get( $id, 'size' ) ),
				'tag'   => trim( (string) ( CC_Fleet_Bikes::get( $id, 'public_name' ) ?: CC_Fleet_Bikes::get( $id, 'colourway' ) ) ),
				'cat'   => (string) CC_Fleet_Bikes::get( $id, 'category' ),
				'range' => $range ? $range[0] . '–' . $range[1] . ' cm' : '',
				'fits'  => self::fits( $id, $rider ),
				'same'  => '' !== $cat && (string) CC_Fleet_Bikes::get( $id, 'category' ) === $cat,
			);
		}
		usort( $out, function ( $a, $b ) use ( $taken ) {
			return array( $b['fits'], $taken ? $b['same'] : $a['same'], $a['cc'] ) <=> array( $a['fits'], $taken ? $a['same'] : $b['same'], $b['cc'] );
		} );
		return $out;
	}

	/** What the crew app shows on the request. */
	public static function row( $l ) {
		$swap = self::is_swap( $l );
		$from = $swap ? (int) $l->swap_from : 0;
		return array(
			'ask'  => ! empty( $l->ask_at ) ? array(
				'q'       => (string) $l->ask_text,
				'at'      => mysql2date( 'j M, H:i', $l->ask_at ),
				'reply'   => (string) $l->ask_reply,
				'replyAt' => $l->ask_reply_at ? mysql2date( 'j M, H:i', $l->ask_reply_at ) : '',
				'open'    => self::question_open( $l ),
			) : null,
			'swap' => $swap ? array(
				'from'  => $from ? CC_Fleet_Bikes::label( $from ) : 'any bike in size ' . $l->requested_size,
				'until' => $l->offer_until ? mysql2date( 'D j M, H:i', $l->offer_until ) : '',
			) : null,
		);
	}

	/* ---------------- The crew gets back to the rider ---------------- */

	/**
	 * @param int    $bike_id  The bike to offer instead, or 0 to keep the one they asked for.
	 * @param string $why      Key of WHY, used in the email when a bike is offered.
	 * @param string $question The question to ask, or '' for none.
	 * @param string $note     A personal line for the email.
	 * @return string|WP_Error What happened, for the crew.
	 */
	public static function reach( $loan_id, $bike_id = 0, $why = 'ride', $question = '', $note = '' ) {
		global $wpdb;
		$loan = CC_Fleet_Loans::get( (int) $loan_id );
		if ( ! $loan || 'requested' !== $loan->status ) {
			return new WP_Error( 'cc_ask', 'This request isn’t open any more.' );
		}
		$rider = CC_Fleet_Riders::get( $loan->rider_id );
		if ( ! $rider || ! $rider->email ) {
			return new WP_Error( 'cc_ask', 'This rider has no email on file. Message them directly.' );
		}
		$bike_id  = (int) $bike_id;
		$question = trim( sanitize_textarea_field( (string) $question ) );
		$note     = trim( sanitize_textarea_field( (string) $note ) );
		$why      = isset( self::WHY[ $why ] ) ? $why : 'ride';
		$swap     = $bike_id && $bike_id !== (int) $loan->bike_id;
		if ( ! $swap && '' === $question ) {
			return new WP_Error( 'cc_ask', 'Pick another bike, ask a question, or both.' );
		}
		if ( $swap && ( ! in_array( $bike_id, array_map( 'intval', CC_Fleet_Bikes::public_ids() ), true ) || ! CC_Fleet_Loans::is_available( $bike_id, $loan->start_date, $loan->end_date, (int) $loan->id, true ) ) ) {
			return new WP_Error( 'cc_ask', CC_Fleet_Bikes::get( $bike_id, 'cc_id' ) . ' isn’t free for all of these dates.' );
		}
		$asked = (int) $loan->bike_id;
		$now   = current_time( 'mysql' );
		$t     = CC_Fleet_Loans::table();
		if ( '' !== $question ) { // A new question replaces the last one; an offer without one leaves an earlier answer on the request.
			$wpdb->update( $t, array( 'ask_text' => $question, 'ask_at' => $now, 'ask_reply' => '', 'ask_reply_at' => null, 'updated_at' => $now ), array( 'id' => (int) $loan->id ) );
		}
		if ( $swap ) {
			$wpdb->update( $t, array( 'bike_id' => $bike_id, 'swap_from' => (string) $asked, 'offer_group' => '' ), array( 'id' => (int) $loan->id ) );
			$res = CC_Fleet_Loans::set_status( $loan->id, 'offered', false );
			if ( is_wp_error( $res ) ) {
				$wpdb->update( $t, array( 'bike_id' => $asked, 'swap_from' => '', 'ask_text' => (string) $loan->ask_text, 'ask_at' => $loan->ask_at, 'ask_reply' => (string) $loan->ask_reply, 'ask_reply_at' => $loan->ask_reply_at ), array( 'id' => (int) $loan->id ) );
				return $res;
			}
			$wpdb->update( $t, array( 'offer_until' => wp_date( 'Y-m-d H:i:s', time() + CC_Fleet_Waitlist::offer_hours() * HOUR_IN_SECONDS ) ), array( 'id' => (int) $loan->id ) );
		}
		$loan = CC_Fleet_Loans::get( $loan->id );
		CC_Fleet_Emails::ask( $loan, array(
			'swap' => $swap, 'asked' => $asked ? CC_Fleet_Bikes::public_label( $asked ) : '', 'why' => $why, 'question' => $question, 'note' => $note,
			'url'  => self::url( $loan ), 'by' => $swap ? mysql2date( 'D j M, H:i', $loan->offer_until ) : '', 'hours' => CC_Fleet_Waitlist::offer_hours(),
		) );
		CC_Fleet_Install::log( 'loan', $loan->id, 'got back to the rider', implode( ' · ', array_filter( array(
			$swap ? 'Offered ' . CC_Fleet_Bikes::get( $bike_id, 'cc_id' ) . ' instead of ' . ( $asked ? CC_Fleet_Bikes::get( $asked, 'cc_id' ) : 'any bike' ) . ' (' . self::WHY[ $why ] . ')' : '',
			'' !== $question ? 'Asked: ' . $question : '',
			'' !== $note ? 'Note: ' . $note : '',
		) ) ) );
		$first = self::first( $loan );
		return $swap
			? $first . ' is offered ' . CC_Fleet_Bikes::get( $bike_id, 'cc_id' ) . ( '' !== $question ? ' and asked how they’ll ride' : '' ) . '. It is held for ' . CC_Fleet_Waitlist::offer_hours() . ' hours.'
			: $first . ' has been asked. Their answer lands on this request.';
	}

	/** The request goes back to the bike the rider asked for, and waits for the crew again. */
	private static function back_to_request( $loan, $log ) {
		global $wpdb;
		$offered = (int) $loan->bike_id;
		$asked   = (int) $loan->swap_from;
		CC_Fleet_Loans::set_status( $loan->id, 'requested', false );
		$wpdb->update( CC_Fleet_Loans::table(), array( 'bike_id' => $asked, 'swap_from' => '', 'offer_until' => null, 'offer_group' => '' ), array( 'id' => (int) $loan->id ) );
		CC_Fleet_Install::log( 'loan', $loan->id, 'other bike', $log . ' · ' . CC_Fleet_Bikes::get( $offered, 'cc_id' ) . ' is free again' );
		if ( $offered ) {
			CC_Fleet_Waitlist::spot_check( $offered ); // Someone on the waiting list may fit the bike that was held.
		}
		return CC_Fleet_Loans::get( $loan->id );
	}

	/** The crew takes the offer back. The rider is not emailed. */
	public static function take_back( $loan ) {
		if ( ! self::is_swap( $loan ) ) {
			return new WP_Error( 'cc_ask', 'There is no open offer on this request.' );
		}
		self::back_to_request( $loan, 'Offer taken back by the crew' );
		return 'Offer taken back. The request is on the bike they asked for again. ' . self::first( $loan ) . ' was not emailed.';
	}

	/** No answer in time (called by the waiting list's hourly run). */
	public static function lapse( $loan ) {
		$offered = CC_Fleet_Bikes::label( $loan->bike_id );
		$l       = self::back_to_request( $loan, 'No answer in time' );
		CC_Fleet_Emails::wl_crew_note( self::first( $l ) . ' didn’t answer about ' . CC_Fleet_Bikes::get( $loan->bike_id, 'cc_id' ), 'No answer in time.', array(
			self::first( $l ) . ' didn’t answer the offer of ' . $offered . ' within ' . CC_Fleet_Waitlist::offer_hours() . ' hours. It is free again.',
			'The request is back with you' . ( $l->bike_id ? ' on ' . CC_Fleet_Bikes::label( $l->bike_id ) : '' ) . ', ' . self::dates( $l ) . ': approve, decline, or get back to them once more.',
		), self::crew_url(), 'Open the requests' );
	}

	/* ---------------- The rider answers ---------------- */

	/**
	 * @param string $say  'yes' or 'no' to the bike, '' when no bike was offered.
	 * @param array  $opts Keys of OPTIONS the rider ticked.
	 * @param string $text Their own words.
	 * @return string|WP_Error 'approved' | 'review' | 'no' | 'thanks'
	 */
	public static function answer( $loan, $say = '', array $opts = array(), $text = '' ) {
		global $wpdb;
		$swap = self::is_swap( $loan );
		$open = self::question_open( $loan );
		if ( ! $swap && ! $open ) {
			return new WP_Error( 'cc_gone', 'gone' );
		}
		if ( $swap && ! in_array( $say, array( 'yes', 'no' ), true ) ) {
			return new WP_Error( 'cc_ask', 'Please choose yes or no for the bike.' );
		}
		$picked = array();
		foreach ( $opts as $k ) {
			if ( isset( self::OPTIONS[ $k ] ) ) {
				$picked[] = self::OPTIONS[ $k ];
			}
		}
		$text  = trim( sanitize_textarea_field( (string) $text ) );
		$reply = trim( implode( '; ', $picked ) . ( $picked && '' !== $text ? '. ' : '' ) . ( '' !== $text ? '“' . $text . '”' : '' ) );
		if ( $open && '' === $reply && 'no' !== $say ) {
			return new WP_Error( 'cc_ask', 'Please tick what fits, or tell us in a line.' );
		}
		$first   = self::first( $loan );
		$offered = $swap ? CC_Fleet_Bikes::label( $loan->bike_id ) : '';
		$t       = CC_Fleet_Loans::table();
		if ( $open || '' !== $reply ) {
			$full = ( $swap ? ( 'yes' === $say ? 'Yes to ' : 'No to ' ) . CC_Fleet_Bikes::get( $loan->bike_id, 'cc_id' ) . '. ' : '' ) . $reply;
			$wpdb->update( $t, array( 'ask_reply' => trim( $full ), 'ask_reply_at' => current_time( 'mysql' ) ), array( 'id' => (int) $loan->id ) );
			CC_Fleet_Install::log( 'loan', $loan->id, 'rider answered', trim( $full ) );
		}
		$lines = '' !== $reply ? array( 'Their answer: ' . $reply ) : array();
		if ( $swap && 'no' === $say ) {
			$l = self::back_to_request( $loan, 'Rider said no' );
			CC_Fleet_Emails::wl_crew_note( $first . ' said no to ' . CC_Fleet_Bikes::get( $loan->bike_id, 'cc_id' ), $first . ' said no to the other bike.', array_merge( array(
				$offered . ' is free again. The request is back with you' . ( $l->bike_id ? ' on ' . CC_Fleet_Bikes::label( $l->bike_id ) : '' ) . ', ' . self::dates( $l ) . '.',
			), $lines ), self::crew_url(), 'Open the requests' );
			return 'no';
		}
		if ( $swap && ! $open ) {
			// Only the bike was in question: a yes confirms it, like a waiting-list offer.
			$res = CC_Fleet_Waitlist::accept( CC_Fleet_Loans::get( $loan->id ) );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$wpdb->update( $t, array( 'swap_from' => '', 'offer_until' => null ), array( 'id' => (int) $loan->id ) );
			return 'approved';
		}
		if ( $swap ) {
			// Yes to the bike, and there was a question: the request, now on the new bike, goes back to the crew to decide.
			CC_Fleet_Loans::set_status( $loan->id, 'requested', false );
			$wpdb->update( $t, array( 'swap_from' => '', 'offer_until' => null ), array( 'id' => (int) $loan->id ) );
			CC_Fleet_Install::log( 'loan', $loan->id, 'other bike', 'Rider said yes to ' . CC_Fleet_Bikes::get( $loan->bike_id, 'cc_id' ) . ' · waiting for the crew' );
			CC_Fleet_Emails::wl_crew_note( $first . ' said yes to ' . CC_Fleet_Bikes::get( $loan->bike_id, 'cc_id' ) . ' and answered', $first . ' is happy with the other bike.', array_merge( array(
				'The request is now on ' . $offered . ', ' . self::dates( $loan ) . '. It still needs your yes.',
			), $lines ), self::crew_url(), 'Approve or decline' );
			return 'review';
		}
		CC_Fleet_Emails::wl_crew_note( $first . ' answered your question', $first . ' answered.', array_merge( array(
			( $loan->bike_id ? CC_Fleet_Bikes::label( $loan->bike_id ) : 'Their request' ) . ', ' . self::dates( $loan ) . '.',
		), $lines ), self::crew_url(), 'Approve or decline' );
		return 'thanks';
	}

	/** The answer page. */
	public static function rider_page() {
		if ( empty( $_GET['cc_ask'] ) ) { // phpcs:ignore
			return;
		}
		$loan = CC_Fleet_Loans::get_by_token( sanitize_text_field( wp_unslash( $_GET['t'] ?? '' ) ) ); // phpcs:ignore
		nocache_headers();
		$fleet = (int) get_option( 'cc_fleet_page_id' ) ? get_permalink( (int) get_option( 'cc_fleet_page_id' ) ) : home_url( '/fleet/' );
		$link  = '<p><a class="ghost" href="' . esc_url( $fleet ) . '">See the fleet</a></p>';
		if ( ! $loan ) {
			self::page( 'Link not found.', '<p>This link doesn’t work any more. Reply to our last email and we’ll sort it out.</p>' );
		}
		$name = self::first( $loan );
		$swap = self::is_swap( $loan );
		$open = self::question_open( $loan );
		$bike = $loan->bike_id ? CC_Fleet_Bikes::public_label( $loan->bike_id ) : 'your bike';
		if ( ! $swap && ! $open ) {
			$done = array(
				'approved'  => array( 'You’re on.', $bike . ' is booked for you, ' . self::dates( $loan ) . '. Check your email for the details.' ),
				'out'       => array( 'You’re riding it.', 'The bike is with you. Enjoy the ride.' ),
				'requested' => array( 'We have your answer.', 'Thanks, ' . $name . '. We’ll get back to you about your request soon.' ),
			);
			$m = $done[ $loan->status ] ?? array( 'This one is closed.', 'There is nothing to answer here any more. Want another bike? Have a look at the fleet.' );
			self::page( $m[0], '<p>' . esc_html( $m[1] ) . '</p>' . ( in_array( $loan->status, array( 'approved', 'out', 'requested' ), true ) ? '' : $link ) );
		}
		$error = '';
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) {
			// phpcs:disable WordPress.Security.NonceVerification -- the token in the link is the key, as on the waiting-list pages.
			$say  = sanitize_key( wp_unslash( $_POST['say'] ?? '' ) );
			$opts = array_map( 'sanitize_key', (array) wp_unslash( $_POST['how'] ?? array() ) );
			$res  = self::answer( $loan, $say, $opts, (string) wp_unslash( $_POST['more'] ?? '' ) );
			// phpcs:enable
			if ( ! is_wp_error( $res ) ) {
				$pages = array(
					'approved' => array( 'You’re on.', 'Brilliant, ' . $name . '. ' . $bike . ' is yours for ' . self::dates( $loan ) . '. Your confirmation with the details comes by email.' ),
					'review'   => array( 'Thanks, ' . $name . '.', 'Good to hear ' . $bike . ' works for you. We’ll confirm your booking by email shortly.' ),
					'no'       => array( 'No problem.', 'Thanks for letting us know, ' . $name . '. We’ll take another look at your request and get back to you.' ),
					'thanks'   => array( 'Thanks, ' . $name . '.', 'That helps. We’ll get back to you about your request soon.' ),
				);
				self::page( $pages[ $res ][0], '<p>' . esc_html( $pages[ $res ][1] ) . '</p>' );
			}
			if ( 'cc_gone' === $res->get_error_code() ) {
				self::page( 'Too late for this one.', '<p>This isn’t open any more. Reply to our email and we’ll sort it out.</p>' . $link );
			}
			$error = $res->get_error_message();
		}
		$h = '<p>' . esc_html( $swap
			? 'Hi ' . $name . ', we’d like to offer you this bike for ' . self::dates( $loan ) . '.'
			: 'Hi ' . $name . ', one question before we confirm ' . $bike . ', ' . self::dates( $loan ) . '.' ) . '</p>';
		if ( $swap ) {
			$photo = get_the_post_thumbnail_url( $loan->bike_id, 'large' );
			$asked = (int) $loan->swap_from ? CC_Fleet_Bikes::public_label( (int) $loan->swap_from ) : '';
			$h    .= '<div class="card">' . ( $photo ? '<img src="' . esc_url( $photo ) . '" alt="">' : '' ) . '<p class="k">The bike</p><p class="big">' . esc_html( $bike ) . '</p>'
				. ( $asked ? '<p class="s">Instead of ' . esc_html( $asked ) . '.</p>' : '' )
				. ( $loan->offer_until ? '<p class="s">We’re holding it for you until ' . esc_html( mysql2date( 'D j M, H:i', $loan->offer_until ) ) . '.</p>' : '' ) . '</div>';
		}
		$h .= '<form method="post">';
		if ( $open ) {
			$h .= '<p class="q">' . nl2br( esc_html( (string) $loan->ask_text ) ) . '</p><fieldset><legend>Tick what fits</legend>';
			foreach ( self::OPTIONS as $k => $label ) {
				$h .= '<label class="opt"><input type="checkbox" name="how[]" value="' . esc_attr( $k ) . '"><span>' . esc_html( $label ) . '</span></label>';
			}
			$h .= '</fieldset><label class="more"><span>Tell us a bit more (optional)</span><textarea name="more" rows="3" placeholder="Which rides, who with, what you’re training for…"></textarea></label>';
		}
		if ( $error ) {
			$h .= '<p class="err" role="alert">' . esc_html( $error ) . '</p>';
		}
		$h .= $swap
			? '<button type="submit" name="say" value="yes">Yes, I’ll take it</button><button type="submit" name="say" value="no" class="ghost">No thanks</button>'
			: '<button type="submit">Send my answer</button>';
		$h .= '</form>';
		self::page( $swap ? 'How about this one?' : 'A quick question.', $h );
	}

	/** A small page in the Community Connect look. Ends the request. */
	private static function page( $headline, $html ) {
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . esc_html( $headline ) . ' · Community Connect</title>'
			. '<link href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@400;500;700;800&display=swap" rel="stylesheet">'
			. '<style>body{margin:0;background:#F4EEE4;color:#141217;font:400 18px/1.45 "Inter Tight",Helvetica,Arial,sans-serif}main{max-width:520px;margin:0 auto;padding:48px 20px 64px}'
			. '.logo{display:block;width:150px;margin:0 0 40px}h1{font-weight:800;font-size:40px;line-height:1.05;letter-spacing:-.02em;margin:0 0 14px}p{margin:0 0 22px}'
			. '.card{border:1.5px solid #141217;margin:0 0 26px;padding:0 0 4px;background:#fbf8f2}.card img{display:block;width:100%;height:auto;border-bottom:1.5px solid #141217}.card p{margin:0;padding:0 16px}'
			. '.card .k{padding-top:14px;font:400 12px/1.3 ui-monospace,Menlo,monospace;letter-spacing:.1em;text-transform:uppercase}.card .big{font-weight:800;font-size:26px;line-height:1.1;letter-spacing:-.02em;padding-bottom:10px}.card .s{font-size:15px;padding-bottom:10px}'
			. '.q{font-weight:700;font-size:20px;line-height:1.3;margin:0 0 18px}fieldset{border:0;margin:0 0 18px;padding:0}legend{padding:0 0 8px;font:400 12px/1.3 ui-monospace,Menlo,monospace;letter-spacing:.1em;text-transform:uppercase}'
			. '.opt{display:flex;gap:12px;align-items:center;padding:13px 0;border-top:1px solid #141217;cursor:pointer}.opt:last-child{border-bottom:1px solid #141217}.opt input{width:22px;height:22px;margin:0;accent-color:#141217;flex:none}'
			. '.more{display:block;margin:0 0 22px}.more span{display:block;margin:0 0 8px;font-size:15px}textarea{display:block;width:100%;box-sizing:border-box;padding:12px;border:1.5px solid #141217;border-radius:0;background:#fbf8f2;color:#141217;font:400 17px/1.4 "Inter Tight",Helvetica,Arial,sans-serif}'
			. '.err{padding:12px 14px;border:1.5px solid #141217;background:#FFB1EC;font-size:16px}'
			. 'button,.ghost{display:block;width:100%;box-sizing:border-box;margin:0 0 10px;padding:17px 12px;border:1.5px solid #141217;font:500 14px/1.2 "Inter Tight",sans-serif;letter-spacing:.06em;text-transform:uppercase;text-align:center;text-decoration:none;cursor:pointer;border-radius:0}'
			. 'button{background:#141217;color:#F4EEE4}.ghost,button.ghost{color:#141217;background:transparent}</style></head><body><main>'
			. '<img class="logo" src="' . esc_url( CC_FLEET_URL . 'assets/email/logo.png' ) . '" alt="Community Connect">'
			. '<h1>' . esc_html( $headline ) . '</h1>' . $html . '</main></body></html>'; // phpcs:ignore -- $html is built from escaped parts above.
		exit;
	}

	/** My rides: a nudge on the card while something waits for the rider. */
	public static function me_line( $l ) {
		if ( ! self::is_swap( $l ) && ! self::question_open( $l ) ) {
			return '';
		}
		$text = self::is_swap( $l ) ? 'We’ve offered you this bike for your dates. Tell us if it works for you.' : 'We have a question before we confirm.';
		return '<p class="cc-me__info">' . esc_html( $text ) . ' <a href="' . esc_url( self::url( $l ) ) . '">Answer</a></p>';
	}
}
