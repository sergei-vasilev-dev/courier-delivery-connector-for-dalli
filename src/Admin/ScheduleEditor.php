<?php
/**
 * Order screen: change the courier delivery date and interval before the order is sent to Dalli.
 *
 * @package DalliDelivery
 */

namespace DalliDelivery\Admin;

use DalliDelivery\Api\ApiException;
use DalliDelivery\Api\DalliApi;
use DalliDelivery\Domain\Catalog;
use DalliDelivery\Orders\OrderData;
use DalliDelivery\Settings;
use DalliDelivery\Shipping\AddressFormatter;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the fields inside the Dalli meta box and saves them together with the order.
 */
class ScheduleEditor {

	private const NONCE_FIELD  = 'dalli_schedule_nonce';
	private const NONCE_ACTION = 'dalli_schedule_';

	/**
	 * API facade.
	 *
	 * @var DalliApi
	 */
	private $api;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param DalliApi $api      API.
	 * @param Settings $settings Settings.
	 */
	public function __construct( DalliApi $api, Settings $settings ) {
		$this->api      = $api;
		$this->settings = $settings;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'dalli_delivery_order_metabox', array( $this, 'render' ) );
		// Before WooCommerce saves the order data (priority 40), where a status change may queue the Dalli order.
		add_action( 'woocommerce_process_shop_order_meta', array( $this, 'save' ), 35 );
	}

	/**
	 * Check a delivery date and interval entered by the shop manager.
	 *
	 * @param string $date  Date, Y-m-d.
	 * @param string $min   Start, H:i.
	 * @param string $max   End, H:i.
	 * @param string $today Today in the site time zone, Y-m-d.
	 * @return array{date:string,min:string,max:string}|null Null when the values cannot be used.
	 */
	public static function parse( string $date, string $min, string $max, string $today ): ?array {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || $date < $today ) {
			return null;
		}
		$time = '/^(([01]\d|2[0-3]):[0-5]\d|24:00)$/';
		if ( ! preg_match( $time, $min ) || ! preg_match( $time, $max ) || $min >= $max ) {
			return null;
		}
		return array(
			'date' => $date,
			'min'  => $min,
			'max'  => $max,
		);
	}

	/**
	 * Print the fields.
	 *
	 * @param \WC_Order $order Order.
	 * @return void
	 */
	public function render( \WC_Order $order ): void {
		if ( ! $this->is_courier( $order ) ) {
			return;
		}
		if ( OrderData::is_sent( $order ) ) {
			echo '<p class="description">' . esc_html__( 'The order is already with Dalli: to change the delivery time, cancel the delivery and create a new one, or contact Dalli.', 'kurvio-courier-connector-for-dalli' ) . '</p>';
			return;
		}

		$today   = wp_date( 'Y-m-d' );
		$current = OrderData::interval( $order );
		$dates   = $this->offered( $order, $today );

		echo '<div class="dalli-schedule" style="margin-top:1em;">';
		echo '<p style="margin:0 0 6px;"><strong>' . esc_html__( 'Change delivery date and time', 'kurvio-courier-connector-for-dalli' ) . '</strong></p>';
		wp_nonce_field( self::NONCE_ACTION . $order->get_id(), self::NONCE_FIELD );

		if ( $dates ) {
			echo '<select name="dalli_schedule" style="width:100%;">';
			echo '<option value="">' . esc_html__( 'Do not change', 'kurvio-courier-connector-for-dalli' ) . '</option>';
			foreach ( $dates as $date => $intervals ) {
				// The day is repeated in every option: a closed select shows only the option text.
				$day = wp_date( 'D, j F', (int) strtotime( $date . ' 12:00:00' ) );
				echo '<optgroup label="' . esc_attr( $day ) . '">';
				foreach ( $intervals as $interval ) {
					$value    = $date . '|' . $interval['min'] . '|' . $interval['max'];
					$selected = $current && implode( '|', $current ) === $value;
					printf(
						'<option value="%1$s"%2$s>%3$s</option>',
						esc_attr( $value ),
						$selected ? ' selected="selected"' : '',
						esc_html( $day . ', ' . $this->label( array( 'date' => $date ) + $interval ) )
					);
				}
				echo '</optgroup>';
			}
			echo '</select>';
		} else {
			// Past values are not prefilled: the browser would refuse to submit the whole order form.
			$value = $current && $current['date'] >= $today ? $current : array(
				'date' => '',
				'min'  => '',
				'max'  => '',
			);
			echo '<p class="description" style="margin:0 0 6px;">' . esc_html__( 'Dalli did not offer intervals for this order; enter the date and time manually.', 'kurvio-courier-connector-for-dalli' ) . '</p>';
			printf(
				'<p style="margin:0 0 6px;"><label>%1$s<br><input type="date" name="dalli_schedule_date" value="%2$s" min="%3$s" style="width:100%%;"></label></p>',
				esc_html__( 'Delivery date', 'kurvio-courier-connector-for-dalli' ),
				esc_attr( $value['date'] ),
				esc_attr( $today )
			);
			printf(
				'<p style="display:flex;gap:6px;margin:0;"><label style="flex:1;">%1$s<br><input type="time" name="dalli_schedule_min" value="%2$s" style="width:100%%;"></label><label style="flex:1;">%3$s<br><input type="time" name="dalli_schedule_max" value="%4$s" style="width:100%%;"></label></p>',
				esc_html__( 'From', 'kurvio-courier-connector-for-dalli' ),
				esc_attr( $value['min'] ),
				esc_html__( 'To', 'kurvio-courier-connector-for-dalli' ),
				esc_attr( $value['max'] )
			);
		}

		echo '<p style="margin:8px 0 0;"><button type="submit" class="button">' . esc_html__( 'Save delivery time', 'kurvio-courier-connector-for-dalli' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Save before sending the order to Dalli.', 'kurvio-courier-connector-for-dalli' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Save the fields when the order is updated.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function save( $order_id ): void {
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION . (int) $order_id ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		if ( isset( $_POST['dalli_schedule'] ) ) {
			$choice = sanitize_text_field( wp_unslash( $_POST['dalli_schedule'] ) );
			$parts  = '' === $choice ? array() : array_pad( explode( '|', $choice ), 3, '' );
		} else {
			$parts = array(
				isset( $_POST['dalli_schedule_date'] ) ? sanitize_text_field( wp_unslash( $_POST['dalli_schedule_date'] ) ) : '',
				isset( $_POST['dalli_schedule_min'] ) ? sanitize_text_field( wp_unslash( $_POST['dalli_schedule_min'] ) ) : '',
				isset( $_POST['dalli_schedule_max'] ) ? sanitize_text_field( wp_unslash( $_POST['dalli_schedule_max'] ) ) : '',
			);
		}
		if ( '' === implode( '', $parts ) ) {
			return;
		}

		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || ! $this->is_courier( $order ) || OrderData::is_sent( $order ) ) {
			return;
		}
		$current = OrderData::interval( $order );
		if ( $current && array_values( $current ) === array_slice( $parts, 0, 3 ) ) {
			return;
		}

		$interval = self::parse( (string) $parts[0], (string) $parts[1], (string) $parts[2], wp_date( 'Y-m-d' ) );
		if ( ! $interval ) {
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
				\WC_Admin_Meta_Boxes::add_error( __( 'The delivery time was not saved: choose today or a later date and an end time after the start time.', 'kurvio-courier-connector-for-dalli' ) );
			}
			return;
		}

		$order->update_meta_data( OrderData::META_INTERVAL, $interval );
		$order->add_order_note(
			sprintf(
				/* translators: 1: previous delivery date and interval, 2: new delivery date and interval */
				__( 'Delivery time changed: %1$s → %2$s', 'kurvio-courier-connector-for-dalli' ),
				$current ? $this->label( $current, true ) : '—',
				$this->label( $interval, true )
			),
			0,
			true
		);
		$order->save();
	}

	/**
	 * Whether the order is delivered by a courier (pickup points have no delivery time).
	 *
	 * @param \WC_Order $order Order.
	 * @return bool
	 */
	private function is_courier( \WC_Order $order ): bool {
		$delivery = OrderData::delivery( $order );
		return $delivery && Catalog::TYPE_PVZ !== (string) ( $delivery['type'] ?? '' );
	}

	/**
	 * Dates and intervals Dalli offers for the order address, cached for a few minutes.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $today Today, Y-m-d.
	 * @return array<string,array<int,array{min:string,max:string,type:string}>> Empty when unavailable.
	 */
	private function offered( \WC_Order $order, string $today ): array {
		$delivery = OrderData::delivery( $order );
		$service  = (int) ( $delivery['service'] ?? 0 );
		if ( $service <= 0 ) {
			$service = Catalog::fallback_service( (string) ( $delivery['partner'] ?? '' ), (string) ( $delivery['type'] ?? '' ), $this->settings->branch() );
		}
		if ( ! Catalog::supports_intervals( $service ) || ! $this->settings->has_token() ) {
			return array();
		}

		$type    = '' !== $order->get_shipping_city() ? 'shipping' : 'billing';
		$address = AddressFormatter::format( $order->get_address( $type ), AddressFormatter::russian_states() );
		if ( '' === $address ) {
			return array();
		}

		$key   = 'dalli_adm_int_' . md5( $this->settings->api_url() . '|' . $address . '|' . $service . '|' . $today );
		$dates = get_transient( $key );
		if ( ! is_array( $dates ) ) {
			$ttl = 10 * MINUTE_IN_SECONDS;
			try {
				$dates = $this->api->intervals( $address, $service, 'dates', $today );
			} catch ( ApiException $e ) {
				// A short negative cache keeps the order screen fast while Dalli is unavailable.
				$dates = array();
				$ttl   = MINUTE_IN_SECONDS;
			}
			set_transient( $key, $dates, $ttl );
		}

		return array_filter(
			$dates,
			static function ( $intervals, $date ) use ( $today ) {
				return $intervals && (string) $date >= $today;
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Human readable interval.
	 *
	 * @param array<string,string> $interval  Date, start and end.
	 * @param bool                 $with_date Whether to include the date.
	 * @return string
	 */
	private function label( array $interval, bool $with_date = false ): string {
		$time = $interval['min'] . '–' . $interval['max'];
		if ( ! $with_date ) {
			return $time;
		}
		return wp_date( get_option( 'date_format' ), (int) strtotime( $interval['date'] . ' 12:00:00' ) ) . ', ' . $time;
	}
}
