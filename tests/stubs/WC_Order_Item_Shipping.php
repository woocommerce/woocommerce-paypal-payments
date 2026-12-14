<?php

if ( ! class_exists( 'WC_Order_Item_Shipping' ) ) {
	/**
	 * Minimal stand-in for the WooCommerce shipping line item.
	 *
	 * WooCommerceOrderCreator::configure_addresses() instantiates WC_Order_Item_Shipping
	 * directly, so it cannot be swapped for a Mockery mock. This stub records what the
	 * creator sets so tests can assert on it.
	 */
	class WC_Order_Item_Shipping {
		private string $method_id = '';
		private string $instance_id = '';
		private string $method_title = '';
		private string $total = '0';
		private array $meta_data = array();

		public function set_method_id( string $method_id ): void {
			$this->method_id = $method_id;
		}

		public function get_method_id(): string {
			return $this->method_id;
		}

		public function set_instance_id( string $instance_id ): void {
			$this->instance_id = $instance_id;
		}

		public function get_instance_id(): string {
			return $this->instance_id;
		}

		public function set_method_title( string $method_title ): void {
			$this->method_title = $method_title;
		}

		public function get_method_title(): string {
			return $this->method_title;
		}

		public function set_total( string $total ): void {
			$this->total = $total;
		}

		public function get_total(): string {
			return $this->total;
		}

		public function add_meta_data( string $key, $value, bool $unique = false ): void {
			$this->meta_data[ $key ] = $value;
		}

		public function get_meta( string $key ) {
			return $this->meta_data[ $key ] ?? '';
		}
	}
}
