<?php
/**
 * Return check-in: clicking "Returned" opens a short window to rate the rider, note the bike's
 * condition and, if needed, put a workshop task on the bike. Saving marks the loan returned
 * (same as before: the rider gets the thank-you email) and keeps the check-in with the loan.
 *
 * - Rider rating (1–5): the rider's Rating becomes the rounded average of all check-ins.
 * - Condition: good / needs a look / workshop, with notes.
 * - Workshop task: a scheduled maintenance record dated today, so the bike shows in the
 *   Workshop tab and is not lent out until the task is completed.
 */
defined( 'ABSPATH' ) || exit;

class CC_Fleet_Returns {

	const CONDITIONS = array( 'good' => 'Good to go', 'look' => 'Needs a look', 'workshop' => 'Workshop' );

	public static function init() {
		add_action( 'admin_post_cc_fleet_loan_return', array( __CLASS__, 'handle' ) );
		add_action( 'admin_footer', array( __CLASS__, 'dialog' ) );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cc_fleet_returns';
	}

	public static function create_table( $c ) {
		$t = self::table();
		dbDelta( "CREATE TABLE $t (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			loan_id bigint(20) unsigned NOT NULL DEFAULT 0,
			rider_id bigint(20) unsigned NOT NULL DEFAULT 0,
			bike_id bigint(20) unsigned NOT NULL DEFAULT 0,
			rating tinyint(3) unsigned DEFAULT NULL,
			rider_note text NULL,
			bike_condition varchar(20) NOT NULL DEFAULT '',
			bike_note text NULL,
			maint_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY loan (loan_id),
			KEY rider (rider_id),
			KEY bike (bike_id)
		) $c;" );
	}

	public static function for_loan( $loan_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE loan_id = %d ORDER BY id DESC LIMIT 1', $loan_id ) );
	}

	public static function query( $col, $id, $limit = 50 ) {
		global $wpdb;
		$col = in_array( $col, array( 'rider_id', 'bike_id' ), true ) ? $col : 'rider_id';
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE $col = %d ORDER BY id DESC LIMIT %d", $id, $limit ) );
	}

	/** Attributes for the "Returned" button so the window can name the rider and the bike. */
	public static function button_attrs( $loan ) {
		$r = CC_Fleet_Riders::get( $loan->rider_id );
		return sprintf( ' data-cc-return="%d" data-rider="%s" data-bike="%s" data-rating="%s"', (int) $loan->id, esc_attr( $r->name ?? 'the rider' ), esc_attr( $loan->bike_id ? CC_Fleet_Bikes::label( $loan->bike_id ) : 'the bike' ), esc_attr( (string) ( $r->rating ?? '' ) ) );
	}

	public static function handle() {
		$id = (int) ( $_POST['id'] ?? 0 );
		if ( ! current_user_can( CC_Fleet_Admin::CAP ) ) {
			wp_die( 'Not allowed.', 403 );
		}
		check_admin_referer( 'cc_fleet_loan_status_' . $id );
		$ref  = wp_get_referer() ?: admin_url( 'admin.php?page=cc-fleet-loans' );
		$loan = CC_Fleet_Loans::get( $id );
		if ( ! $loan ) {
			wp_safe_redirect( $ref );
			exit;
		}
		$res = CC_Fleet_Loans::set_status( $id, 'returned', true );
		if ( is_wp_error( $res ) ) {
			set_transient( 'cc_fleet_notice_' . get_current_user_id(), array( esc_html( $res->get_error_message() ), 'error' ), 60 );
			wp_safe_redirect( $ref );
			exit;
		}
		$rating    = min( 5, absint( $_POST['rating'] ?? 0 ) ) ?: null;
		$cond      = sanitize_key( $_POST['condition'] ?? '' );
		$cond      = isset( self::CONDITIONS[ $cond ] ) ? $cond : '';
		$bike_note = sanitize_textarea_field( wp_unslash( $_POST['bike_note'] ?? '' ) );
		$maint     = 0;
		if ( ! empty( $_POST['workshop'] ) && $loan->bike_id ) {
			$task  = sanitize_textarea_field( wp_unslash( $_POST['task'] ?? '' ) ) ?: ( $bike_note ?: 'Check after loan' );
			$type  = sanitize_key( $_POST['task_type'] ?? 'repair' );
			$rider = CC_Fleet_Riders::get( $loan->rider_id );
			$m     = CC_Fleet_Records::save( 'maintenance', array(
				'bike_id'     => $loan->bike_id,
				'type'        => isset( CC_Fleet_Records::MAINT_TYPES[ $type ] ) ? $type : 'repair',
				'status'      => 'scheduled',
				'work_date'   => CC_Fleet_Settings::today(),
				'description' => $task . "\n(From the return of loan #" . $loan->id . ( $rider ? ', ' . $rider->name : '' ) . ')',
			) );
			if ( ! is_wp_error( $m ) ) {
				$maint = (int) $m;
				CC_Fleet_Records::sync_bike_state( $maint ); // Into the workshop until the task is done.
			}
		}
		global $wpdb;
		$wpdb->insert( self::table(), array(
			'loan_id'        => $loan->id,
			'rider_id'       => (int) $loan->rider_id,
			'bike_id'        => (int) $loan->bike_id,
			'rating'         => $rating,
			'rider_note'     => sanitize_textarea_field( wp_unslash( $_POST['rider_note'] ?? '' ) ),
			'bike_condition' => $cond,
			'bike_note'      => $bike_note,
			'maint_id'       => $maint,
			'created_by'     => get_current_user_id(),
			'created_at'     => current_time( 'mysql' ),
		) );
		if ( $rating && $loan->rider_id ) {
			$avg = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT AVG(rating) FROM ' . self::table() . ' WHERE rider_id = %d AND rating IS NOT NULL', $loan->rider_id ) );
			CC_Fleet_Riders::update( $loan->rider_id, array( 'rating' => max( 1, min( 5, (int) round( $avg ) ) ) ) );
		}
		$msg = 'Returned and checked in.' . ( $maint ? ' A workshop task was added and the bike is in the workshop.' : '' ) . ' The rider was emailed.';
		if ( class_exists( 'CC_Fleet_Outbox' ) && CC_Fleet_Emails::$held ) {
			set_transient( 'cc_fleet_notice_' . get_current_user_id(), array( rtrim( str_replace( ' The rider was emailed.', '', $msg ) ) . ' Now check the email to the rider and send it.', 'info' ), 60 );
			wp_safe_redirect( CC_Fleet_Outbox::compose_url( CC_Fleet_Emails::$held, $ref ) );
			exit;
		}
		set_transient( 'cc_fleet_notice_' . get_current_user_id(), array( $msg, 'success' ), 60 );
		wp_safe_redirect( $ref );
		exit;
	}

	/** A finished check-in, for the loan page and the rider page. */
	public static function summary( $r, $with_link = false ) {
		if ( ! $r ) {
			return '';
		}
		$stars = $r->rating ? str_repeat( '★', (int) $r->rating ) . '<span class="cc-muted">' . str_repeat( '★', 5 - (int) $r->rating ) . '</span>' : '<span class="cc-muted">not rated</span>';
		$out   = '<div class="cc-return-sum"><p><strong>Return check-in</strong> <span class="cc-muted">' . esc_html( wp_date( 'j M Y', strtotime( $r->created_at ) ) ) . '</span>'
			. ( $with_link ? ' · <a href="' . esc_url( admin_url( 'admin.php?page=cc-fleet-loan&id=' . (int) $r->loan_id ) ) . '">loan #' . (int) $r->loan_id . '</a> · ' . esc_html( $r->bike_id ? CC_Fleet_Bikes::label( $r->bike_id ) : '' ) : '' ) . '</p>'
			. '<p>Rider: <span class="cc-stars">' . $stars . '</span>' . ( $r->rider_note ? ' — ' . esc_html( $r->rider_note ) : '' ) . '</p>'
			. '<p>Bike: <span class="cc-cond cc-cond--' . esc_attr( $r->bike_condition ) . '">' . esc_html( self::CONDITIONS[ $r->bike_condition ] ?? '—' ) . '</span>' . ( $r->bike_note ? ' — ' . esc_html( $r->bike_note ) : '' ) . '</p>'
			. ( $r->maint_id ? '<p>Workshop task #' . (int) $r->maint_id . ' added.</p>' : '' ) . '</div>';
		return $out;
	}

	public static function dialog() {
		$screen = get_current_screen();
		if ( ! $screen || false === strpos( (string) $screen->id, 'cc-fleet' ) ) {
			return;
		}
		$types = '';
		foreach ( CC_Fleet_Records::MAINT_TYPES as $k => $l ) {
			$types .= '<option value="' . esc_attr( $k ) . '"' . selected( $k, 'repair', false ) . '>' . esc_html( $l ) . '</option>';
		}
		?>
		<dialog id="cc-return" class="cc-return" aria-labelledby="cc-return-h">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="cc_fleet_loan_return"><input type="hidden" name="id" value=""><input type="hidden" name="_wpnonce" value="">
				<input type="hidden" name="_wp_http_referer" value="<?php echo esc_attr( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ); ?>">
				<h2 id="cc-return-h">Bike back: <span data-f="bike"></span></h2>
				<fieldset><legend>How was <span data-f="rider"></span>?</legend>
					<div class="cc-rate" role="radiogroup">
						<?php for ( $i = 5; $i >= 1; $i-- ) : ?>
							<input type="radio" name="rating" id="cc-rate-<?php echo (int) $i; ?>" value="<?php echo (int) $i; ?>"><label for="cc-rate-<?php echo (int) $i; ?>" title="<?php echo (int) $i; ?> of 5">★</label>
						<?php endfor; ?>
					</div>
					<p class="cc-muted cc-rate-now"></p>
					<label for="cc-ret-rn">Notes on the rider <span class="cc-muted">(crew only)</span></label>
					<textarea id="cc-ret-rn" name="rider_note" rows="2" placeholder="On time? Communication? Would we lend again?"></textarea>
				</fieldset>
				<fieldset><legend>Condition of the bike</legend>
					<div class="cc-conds">
						<?php foreach ( self::CONDITIONS as $k => $l ) : ?>
							<label><input type="radio" name="condition" value="<?php echo esc_attr( $k ); ?>"<?php checked( 'good', $k ); ?>> <?php echo esc_html( $l ); ?></label>
						<?php endforeach; ?>
					</div>
					<label for="cc-ret-bn">Notes on the bike</label>
					<textarea id="cc-ret-bn" name="bike_note" rows="2" placeholder="Clean? Damage, noises, tyre wear, missing parts…"></textarea>
				</fieldset>
				<fieldset><legend><label><input type="checkbox" name="workshop" value="1" id="cc-ret-ws"> Add a workshop task</label></legend>
					<div class="cc-ret-task" hidden>
						<label for="cc-ret-type">Type</label> <select id="cc-ret-type" name="task_type"><?php echo $types; // phpcs:ignore -- built above. ?></select>
						<label for="cc-ret-task">What needs doing</label>
						<textarea id="cc-ret-task" name="task" rows="2" placeholder="e.g. True rear wheel, replace brake pads"></textarea>
						<p class="cc-muted">The bike goes into the workshop and can’t be lent out until the task is completed.</p>
					</div>
				</fieldset>
				<p class="cc-ret-actions">
					<button type="submit" class="button button-primary">Save and mark returned</button>
					<a class="button cc-ret-skip" href="#">Skip, just mark returned</a>
					<button type="button" class="button-link cc-ret-cancel">Cancel</button>
				</p>
			</form>
		</dialog>
		<script>
		(function () {
			var d = document.getElementById('cc-return'); if (!d || !d.showModal) return;
			var f = d.querySelector('form'), ws = d.querySelector('#cc-ret-ws'), task = d.querySelector('.cc-ret-task');
			function sync() { task.hidden = !ws.checked; }
			ws.addEventListener('change', sync);
			d.querySelectorAll('input[name=condition]').forEach(function (r) { r.addEventListener('change', function () { if (r.value === 'workshop') { ws.checked = true; sync(); } }); });
			d.querySelector('.cc-ret-cancel').addEventListener('click', function () { d.close(); });
			document.addEventListener('click', function (e) {
				var a = e.target.closest('a[data-cc-return]'); if (!a) return;
				e.preventDefault();
				var u = new URL(a.href, location.href);
				f.reset(); sync();
				f.elements.id.value = a.dataset.ccReturn;
				f.elements._wpnonce.value = u.searchParams.get('_wpnonce') || '';
				d.querySelector('[data-f=bike]').textContent = a.dataset.bike;
				d.querySelector('[data-f=rider]').textContent = a.dataset.rider;
				d.querySelector('.cc-rate-now').textContent = a.dataset.rating ? 'Current rating: ' + a.dataset.rating + ' of 5' : 'Not rated yet';
				d.querySelector('.cc-ret-skip').href = a.href;
				d.showModal();
			});
		})();
		</script>
		<?php
	}
}
