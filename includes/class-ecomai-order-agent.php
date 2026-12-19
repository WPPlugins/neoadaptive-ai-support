<?php
/**
 * Order Agent class — order questions answered in the chat.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Order_Agent
 *
 * Provides order management capabilities for the chatbot.
 */
class ECOMAI_Order_Agent {

	/**
	 * Order statuses that mean the parcel has left the shop.
	 */
	const SENT_STATES = array( 'completed', 'shipped', 'delivered', 'out-for-delivery', 'lpc_transit', 'lpc_delivered', 'lpc_anomaly', 'lpc_partial_exp' );

	/**
	 * One answer whether the order number does not exist or belongs to
	 * another e-mail address, so the lookup cannot be used to learn which
	 * order numbers exist.
	 *
	 * @return string
	 */
	private static function no_match_message() {
		return __( 'We couldn\'t find an order with that number and e-mail address. Please check both and try again.', 'neoadaptive-ai-support' );
	}

	/**
	 * Looks up an order by ID and verifies ownership by billing email.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $email    Customer billing email.
	 * @return array|WP_Error Order data array or error.
	 */
	public function lookup_order( $order_id, $email ) {
		$order_id = absint( $order_id );
		$email    = sanitize_email( $email );

		if ( ! $order_id || ! is_email( $email ) ) {
			return new WP_Error( 'invalid_input', __( 'A valid order ID and email address are required.', 'neoadaptive-ai-support' ) );
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			return new WP_Error( 'no_woocommerce', __( 'WooCommerce is not active.', 'neoadaptive-ai-support' ) );
		}

		$order = wc_get_order( $order_id );

		// A refund has an order number too, but it is not an order a customer can look up.
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return new WP_Error( 'not_found', self::no_match_message() );
		}

		if ( strtolower( $order->get_billing_email() ) !== strtolower( $email ) ) {
			return new WP_Error( 'unauthorized', self::no_match_message() );
		}

		return $this->build_order_summary( $order );
	}

	/**
	 * Gets tracking information for an order.
	 *
	 * @param int $order_id Order ID.
	 * @return array|WP_Error
	 */
	public function get_tracking_info( $order_id ) {
		$order = wc_get_order( absint( $order_id ) );
		if ( ! $order ) {
			return new WP_Error( 'not_found', __( 'Order not found.', 'neoadaptive-ai-support' ) );
		}

		// Colissimo's own plugin first: the parcel number of a label printed from the order.
		$colissimo = (string) $order->get_meta( 'lpc_outward_parcel_number', true );
		if ( '' !== $colissimo ) {
			return array(
				'has_tracking'   => true,
				'tracking_number'=> $colissimo,
				'carrier'        => 'Colissimo',
				'tracking_url'   => esc_url( 'https://www.laposte.fr/outils/suivre-vos-envois?code=' . rawurlencode( $colissimo ) ),
				'date_shipped'   => '',
			);
		}

		// WooCommerce Shipment Tracking / Advanced Shipment Tracking.
		$tracking_items = $order->get_meta( '_wc_shipment_tracking_items', true );
		if ( $tracking_items && is_array( $tracking_items ) ) {
			$item = reset( $tracking_items );
			return array(
				'has_tracking'   => true,
				'tracking_number'=> $item['tracking_number'] ?? '',
				'carrier'        => $item['tracking_provider'] ?? '',
				'tracking_url'   => isset( $item['formatted_tracking_link'] ) ? esc_url( $item['formatted_tracking_link'] ) : '',
				'date_shipped'   => ! empty( $item['date_shipped'] ) ? date_i18n( 'd/m/Y', $item['date_shipped'] ) : '',
			);
		}

		// Generic tracking meta.
		$number = $order->get_meta( '_tracking_number', true );
		if ( $number ) {
			return array(
				'has_tracking'   => true,
				'tracking_number'=> $number,
				'carrier'        => $order->get_meta( '_tracking_carrier', true ),
				'tracking_url'   => esc_url_raw( (string) $order->get_meta( '_tracking_url', true ) ),
				'date_shipped'   => '',
			);
		}

		return array(
			'has_tracking' => false,
			'message'      => __( 'No tracking information is available for this order yet.', 'neoadaptive-ai-support' ),
		);
	}

	/**
	 * The delivery facts of an order, written for the assistant, with the rule that they come before
	 * what the customer assumes. From a live shop: a customer chose "delivered but missing" for an order
	 * still being prepared, and the assistant opened a claim for the team instead of saying it had not
	 * shipped yet.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public function shipping_facts_text( $order ) {
		$status   = (string) $order->get_status();
		$tracking = $this->get_tracking_info( $order->get_id() );
		$tracking = is_wp_error( $tracking ) ? array( 'has_tracking' => false ) : $tracking;
		$has      = ! empty( $tracking['has_tracking'] );

		$lines = array( 'Order status: ' . wc_get_order_status_name( $status ) . '.' );
		if ( in_array( $status, array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			$lines[] = 'Shipped: no, the order is ' . wc_get_order_status_name( $status ) . '.';
		} elseif ( in_array( $status, array( 'pending', 'on-hold' ), true ) && ! $has ) {
			$lines[] = 'Shipped: no. The order is waiting for its payment to be confirmed; nothing has been sent, so it cannot have been delivered or lost.';
		} elseif ( 'lpc_ready_to_ship' === $status ) {
			$lines[] = 'Shipped: not yet. The shipping label is printed and the parcel is waiting to be collected by the carrier.';
		} elseif ( ! $has && ! in_array( $status, self::SENT_STATES, true ) ) {
			$lines[] = 'Shipped: no. No parcel has been sent yet: the order is being prepared. It cannot have been delivered or lost.';
		} elseif ( $has ) {
			$parcel  = trim( (string) ( $tracking['carrier'] ?? '' ) );
			$lines[] = 'Shipped: yes' . ( '' !== $parcel ? ', with ' . $parcel : '' ) . ( ! empty( $tracking['tracking_number'] ) ? ', parcel ' . $tracking['tracking_number'] : '' ) . ( ! empty( $tracking['date_shipped'] ) ? ', sent on ' . $tracking['date_shipped'] : '' ) . '.'
				. ( ! empty( $tracking['tracking_url'] ) ? ' Tracking link: ' . $tracking['tracking_url'] : '' );
		} else {
			$done    = $order->get_date_completed();
			$lines[] = 'Shipped: yes' . ( $done ? ', marked as sent on ' . $done->date_i18n( 'd/m/Y' ) : '' ) . '. No tracking number is recorded.';
		}
		// Delivered or not: the shop knows it only from the carrier's updates.
		$delivery = array();
		if ( ( $has || in_array( $status, self::SENT_STATES, true ) ) && 'lpc_delivered' !== $status ) {
			$delivery[] = 'Delivered: unknown, the shop does not receive delivery updates for this parcel (the tracking link shows them).';
		}
		$rules = "DELIVERY ANSWERS: base every answer about this order's delivery on the SHIPPING FACTS, which come before what the customer assumes or the topic they picked. "
			. "If what the customer says does not match them (for example \"not received\" for an order that has not shipped yet), kindly tell them what the facts are and what happens next. "
			. "For a parcel on its way, give the tracking link. If the customer still needs help after hearing the facts, offer to put them in touch with the team.\n";

		/**
		 * Filters the delivery facts of an order given to the assistant.
		 *
		 * @param array    $facts    lines (status and shipped, strings), delivery (strings), rules (text after the facts).
		 * @param WC_Order $order    Order.
		 * @param array    $tracking From get_tracking_info().
		 */
		$facts = (array) apply_filters( 'ecomai_shipping_facts', array( 'lines' => $lines, 'delivery' => $delivery, 'rules' => $rules ), $order, $tracking );
		$lines = array_merge( (array) ( $facts['lines'] ?? array() ), (array) ( $facts['delivery'] ?? array() ) );

		return "SHIPPING FACTS (the shop's own records):\n- " . implode( "\n- ", $lines ) . "\n" . (string) ( $facts['rules'] ?? '' );
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Builds a formatted order summary array.
	 *
	 * @param WC_Order $order Order object.
	 * @return array
	 */
	private function build_order_summary( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();
			$items[] = array(
				'name'     => $item->get_name(),
				'qty'      => $item->get_quantity(),
				'subtotal' => wc_price( $item->get_subtotal() ),
				'sku'      => $product ? $product->get_sku() : '',
			);
		}

		$tracking = $this->get_tracking_info( $order->get_id() );

		return array(
			'id'               => $order->get_id(),
			'number'           => $order->get_order_number(),
			'status'           => wc_get_order_status_name( $order->get_status() ),
			'status_slug'      => $order->get_status(),
			// Shown to the customer: the shop's date format, month names in the shop's language.
			'date'             => $order->get_date_created() ? wp_date( get_option( 'date_format', 'Y-m-d' ), $order->get_date_created()->getTimestamp() ) : '',
			'total'            => $order->get_formatted_order_total(),
			'payment_method'   => $order->get_payment_method_title(),
			'items'            => $items,
			'shipping_address' => $order->get_formatted_shipping_address(),
			'billing_name'     => $order->get_formatted_billing_full_name(),
			'tracking'         => is_wp_error( $tracking ) ? null : $tracking,
			'view_url'         => $order->get_view_order_url(),
		);
	}
}
