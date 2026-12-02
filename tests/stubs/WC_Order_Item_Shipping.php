<?php

if ( ! class_exists( 'WC_Order_Item_Shipping' ) ) {
	/**
	 * Minimal stand-in for the WooCommerce shipping line item.
	 *
	 * The real WooCommerce classes are not loaded in this unit test environment, and
	 * WooCommerceOrderCreator::configure_addresses() instantiates WC_Order_Item_Shipping
	 * directly. This stub only implements the methods it calls.
	 */
	class WC_Order_Item_Shipping {
		private string $method_title = '';
		private string $method_id    = '';
		private string $total        = '0';
		private array $meta_data     = array();

		public function set_method_title( string $method_title ): void {
			$this->method_title = $method_title;
		}

		public function set_method_id( string $method_id ): void {
			$this->method_id = $method_id;
		}

		public function set_total( string $total ): void {
			$this->total = $total;
		}

		public function add_meta_data( string $key, $value, bool $unique = false ): void {
			$this->meta_data[ $key ] = $value;
		}
	}
}
