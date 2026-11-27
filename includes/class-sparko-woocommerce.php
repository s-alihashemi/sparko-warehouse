<?php
/**
 * Optional WooCommerce synchronization bridge.
 *
 * Activates only when WooCommerce is installed AND the administrator enables
 * synchronization in Sparko Warehouse settings. Matches products strictly by SKU.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sparko_WH_WooCommerce {

	private Sparko_WH_Inventory $inventory;

	public function __construct( Sparko_WH_Inventory $inventory ) {
		$this->inventory = $inventory;
	}

	public function register_hooks(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		$settings = $this->inventory->get_settings();
		if ( empty( $settings['wc_sync_enabled'] ) ) {
			return;
		}

		add_action( 'woocommerce_reduce_order_stock', array( $this, 'on_order_reduce_stock' ) );
		add_action( 'woocommerce_restore_order_stock', array( $this, 'on_order_restore_stock' ) );
	}

	public function on_order_reduce_stock( $order ): void {
		$this->sync_order_movement( $order, 'issue', 'Auto deduction for WooCommerce order' );
	}

	public function on_order_restore_stock( $order ): void {
		$this->sync_order_movement( $order, 'return_in', 'Auto restoration for cancelled/refunded WooCommerce order' );
	}

	private function sync_order_movement( $order, string $doc_type, string $note_prefix ): void {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
			return;
		}

		$meta_key = '_sparko_wh_synced_' . $doc_type;
		if ( $order->get_meta( $meta_key ) ) {
			return; // Prevent duplicate stock deductions or restorations.
		}

		$settings     = $this->inventory->get_settings();
		$warehouse_id = max( 1, (int) ( $settings['wc_warehouse_id'] ?? 1 ) );
		$lines        = array();

		foreach ( $order->get_items() as $order_item ) {
			$product = method_exists( $order_item, 'get_product' ) ? $order_item->get_product() : null;
			if ( ! $product || ! method_exists( $product, 'get_sku' ) ) {
				continue;
			}
			$sku = trim( (string) $product->get_sku() );
			if ( '' === $sku ) {
				continue;
			}
			$item = $this->inventory->get_item_by_sku( $sku );
			if ( ! $item ) {
				continue;
			}
			$lines[] = array(
				'item_id'   => (int) $item->id,
				'qty'       => (float) $order_item->get_quantity(),
				'unit_cost' => (float) $item->unit_cost,
				'line_note' => 'Order #' . $order->get_id(),
			);
		}

		if ( empty( $lines ) ) {
			return;
		}

		$result = $this->inventory->create_document(
			array(
				'doc_type'     => $doc_type,
				'warehouse_id' => $warehouse_id,
				'doc_date'     => current_time( 'Y-m-d' ),
				'notes'        => $note_prefix . ' #' . $order->get_id(),
				'lines'        => $lines,
				'finalize'     => true,
			)
		);

		if ( ! is_wp_error( $result ) ) {
			$order->update_meta_data( $meta_key, $result );
			$order->save();
		}
	}
}
