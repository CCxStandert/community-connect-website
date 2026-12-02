<?php
/**
 * Settlement payments: a WooCommerce order the rider pays online (Yoco: card or Instant EFT).
 *
 * The order has one fee line ("Repair: CC-12 brakes, case #7"), no products and no shipping.
 * The rider gets the order's pay link by email and in My rides. When Yoco marks the order paid
 * (processing / completed), CC_Fleet_Handover::on_order_status marks the case paid.
 *
 * @package cc-fleet
 */

defined( 'ABSPATH' ) || exit;

class CC_Fleet_Pay {

	public static function available() {
		return function_exists( 'wc_create_order' ) && class_exists( 'WC_Order_Item_Fee' );
	}

	/** What the payment is for, in the rider's words. */
	public static function label( $case ) {
		$bike = CC_Fleet_Bikes::public_label( $case->bike_id );
		if ( 'clean' === $case->kind ) {
			return 'Wash & re-wax: ' . $bike;
		}
		return 'Repair at ' . CC_Fleet_Handover::shop_name() . ': ' . $bike . ( $case->items ? ' (' . CC_Fleet_Handover::items_label( $case->items ) . ')' : '' );
	}

	/** Make (or re-use) the order and email the rider the link. */
	public static function request( $case ) {
		if ( ! $case || (float) $case->amount <= 0 ) {
			return new WP_Error( 'cc_pay', 'No amount set.' );
		}
		if ( 'paid' === $case->pay_status ) {
			return new WP_Error( 'cc_pay', 'Already paid.' );
		}
		$rider = CC_Fleet_Riders::get( $case->rider_id );
		$loan  = CC_Fleet_Loans::get( $case->loan_id );
		if ( ! $rider || ! $loan ) {
			return new WP_Error( 'cc_pay', 'Rider not found.' );
		}
		$url = self::order_url( $case, $rider );
		if ( is_wp_error( $url ) ) {
			// No online payment yet: the crew asks for an EFT and marks it paid.
			CC_Fleet_Handover::set_case( $case->id, array( 'pay_status' => 'due' ), 'payment due (no online payment: ' . $url->get_error_message() . ')' );
			CC_Fleet_Emails::wl_crew_note( 'Collect R ' . number_format( (float) $case->amount, 0 ) . ' by EFT', 'Online payment isn’t set up', array( self::label( $case ) . ' · ' . $rider->name, $url->get_error_message(), 'Ask for an EFT and mark it paid in the crew app.' ), CC_Fleet_App::url(), 'Open the crew app' );
			return 'R ' . number_format( (float) $case->amount, 0 ) . ' due. Online payment isn’t set up, so ask for an EFT and mark it paid.';
		}
		CC_Fleet_Handover::set_case( $case->id, array( 'pay_status' => 'due' ), 'payment link sent' );
		CC_Fleet_Emails::rider_note( $loan, $rider, 'Payment: ' . self::label( $case ), 'R ' . number_format( (float) $case->amount, 2 ) . ' to pay.', array(
			self::label( $case ) . '.',
			'clean' === $case->kind ? 'Thanks for making it right. Pay online by card or Instant EFT.' : 'As agreed, this one is yours to cover. The amount is the shop’s bill, no markup. Pay online by card or Instant EFT.',
			'Questions? Just reply to this email.',
		), array( array( 'Pay R ' . number_format( (float) $case->amount, 2 ), $url, true ) ) );
		return true;
	}

	/** The order's pay page. */
	public static function order_url( $case, $rider = null ) {
		if ( ! self::available() ) {
			return new WP_Error( 'cc_pay', 'WooCommerce isn’t active.' );
		}
		$order = $case->order_id ? wc_get_order( $case->order_id ) : null;
		if ( $order && $order->has_status( array( 'pending', 'failed' ) ) && abs( (float) $order->get_total() - (float) $case->amount ) < 0.01 ) {
			return $order->get_checkout_payment_url();
		}
		if ( $order && $order->has_status( array( 'pending', 'failed' ) ) ) {
			$order->update_status( 'cancelled', 'Amount changed; a new order replaces this one.' );
		}
		$rider = $rider ?: CC_Fleet_Riders::get( $case->rider_id );
		try {
			$order = wc_create_order( array( 'status' => 'pending', 'created_via' => 'cc-fleet' ) );
			if ( is_wp_error( $order ) ) {
				return $order;
			}
			$fee = new WC_Order_Item_Fee();
			$fee->set_name( self::label( $case ) . ' · case #' . $case->id );
			$fee->set_amount( (float) $case->amount );
			$fee->set_total( (float) $case->amount );
			$fee->set_tax_status( 'none' );
			$order->add_item( $fee );
			$parts = explode( ' ', trim( (string) $rider->name ), 2 );
			$order->set_billing_first_name( $parts[0] ?? '' );
			$order->set_billing_last_name( $parts[1] ?? '' );
			$order->set_billing_email( (string) $rider->email );
			$order->set_billing_phone( (string) $rider->phone );
			$order->update_meta_data( '_cc_fleet_case', (int) $case->id );
			$order->calculate_totals( false );
			$order->add_order_note( 'Fleet settlement for case #' . $case->id . ' (loan ' . $case->loan_id . ').' );
			$order->save();
		} catch ( Exception $e ) {
			return new WP_Error( 'cc_pay', $e->getMessage() );
		}
		CC_Fleet_Handover::set_case( $case->id, array( 'order_id' => $order->get_id() ), 'order #' . $order->get_id() );
		return $order->get_checkout_payment_url();
	}
}
