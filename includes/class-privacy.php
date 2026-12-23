<?php
/**
 * WordPress personal data exporter and eraser.
 *
 * @package Swiss_Shipping_Labels
 */

defined( 'ABSPATH' ) || exit;

/**
 * Passes privacy requests for a customer's orders on to the service.
 */
class Swisslabels_Privacy {

	const BATCH = 100;

	/**
	 * Connector.
	 *
	 * @var Swisslabels_Connector
	 */
	private $connector;

	/**
	 * Constructor.
	 *
	 * @param Swisslabels_Connector $connector Connector.
	 */
	public function __construct( Swisslabels_Connector $connector ) {
		$this->connector = $connector;
	}

	/**
	 * Registers the hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'add_policy_content' ) );
	}

	/**
	 * Adds the exporter.
	 *
	 * @param array $exporters Exporters.
	 * @return array
	 */
	public function add_exporter( $exporters ) {
		$exporters['swiss-shipping-labels'] = array(
			'exporter_friendly_name' => __( 'Swiss Shipping Labels', 'swiss-shipping-labels' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param array $erasers Erasers.
	 * @return array
	 */
	public function add_eraser( $erasers ) {
		$erasers['swiss-shipping-labels'] = array(
			'eraser_friendly_name' => __( 'Swiss Shipping Labels', 'swiss-shipping-labels' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Suggested text for the privacy policy page.
	 *
	 * @return void
	 */
	public function add_policy_content() {
		$text = '<p>' . __( 'When you create shipping labels, this store sends order details (order number, shipping address, email address, phone number and the parcel contents) to Swiss Shipping Labels (https://swiss-shipping-labels.ch), operated by Nextenic GmbH, which creates the labels with Swiss Post. See https://swiss-shipping-labels.ch/privacy and https://swiss-shipping-labels.ch/terms.', 'swiss-shipping-labels' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Swiss Shipping Labels – Parcel Labels for Swiss Post and WooCommerce', 'swiss-shipping-labels' ), $text );
	}

	/**
	 * Exporter. Returns what the service answers for the customer's orders as export items.
	 *
	 * @param string $email Customer email.
	 * @param int    $page  Page, from 1.
	 * @return array|WP_Error
	 */
	public function export( $email, $page = 1 ) {
		$result = $this->forward( '/api/woo/privacy/export', $email, $page );
		if ( null === $result ) {
			return new WP_Error( 'swisslabels_export_failed', __( 'The Swiss Shipping Labels service could not be reached. Its data for these orders was not exported.', 'swiss-shipping-labels' ) );
		}
		$items = array();
		foreach ( (array) ( $result['answer']['data'] ?? array() ) as $index => $item ) {
			$rows = array();
			foreach ( (array) ( $item['data'] ?? array() ) as $row ) {
				if ( is_array( $row ) && isset( $row['name'] ) ) {
					$rows[] = array(
						'name'  => (string) $row['name'],
						'value' => is_scalar( $row['value'] ?? '' ) ? (string) ( $row['value'] ?? '' ) : wp_json_encode( $row['value'] ),
					);
				}
			}
			if ( $rows ) {
				$items[] = array(
					'group_id'    => 'swiss-shipping-labels',
					'group_label' => __( 'Swiss Shipping Labels', 'swiss-shipping-labels' ),
					'item_id'     => 'swiss-shipping-labels-' . ( isset( $item['id'] ) && is_scalar( $item['id'] ) ? $item['id'] : $index ),
					'data'        => $rows,
				);
			}
		}
		return array(
			'data' => $items,
			'done' => ! $result['more'],
		);
	}

	/**
	 * Eraser. Asks the service to delete the labels of the customer's orders, 100 orders per page.
	 *
	 * @param string $email Customer email.
	 * @param int    $page  Page, from 1.
	 * @return array
	 */
	public function erase( $email, $page = 1 ) {
		$result = $this->forward( '/api/woo/privacy/erase', $email, $page );
		$failed = null === $result;
		$more   = ! $failed && $result['more'];
		return array(
			'items_removed'  => false,
			'items_retained' => $failed,
			'messages'       => $failed ? array( __( 'The Swiss Shipping Labels service could not be reached. Its label data for these orders was not erased.', 'swiss-shipping-labels' ) ) : array(),
			'done'           => ! $more,
		);
	}

	/**
	 * Sends one batch of the customer's order ids to the service.
	 *
	 * @param string $path  API path.
	 * @param string $email Customer email.
	 * @param int    $page  Page, from 1.
	 * @return array|null Keys more (bool, another page follows) and answer (array, the service's answer); null when the call failed.
	 */
	private function forward( $path, $email, $page ) {
		if ( ! $this->connector->is_connected() ) {
			return array(
				'more'   => false,
				'answer' => array(),
			);
		}
		$ids    = wc_get_orders(
			array(
				'customer' => $email,
				'limit'    => self::BATCH,
				'paged'    => max( 1, (int) $page ),
				'return'   => 'ids',
			)
		);
		$answer = array();
		if ( $ids ) {
			$answer = $this->connector->signed_post( $path, array( 'orderIds' => array_map( 'absint', $ids ) ) );
			if ( null === $answer ) {
				return null;
			}
		}
		return array(
			'more'   => count( $ids ) >= self::BATCH,
			'answer' => $answer,
		);
	}
}
