<?php
declare( strict_types=1 );

class WC_Ajax {

	/**
	 * When set, get_endpoint() mimics WooCommerce and returns a path that includes
	 * the home path, e.g. "/shop/?wc-ajax=<endpoint>". Tests must reset it.
	 */
	public static string $home_path = '';

	public static function get_endpoint(string $someEndpoint) : string {
		if ( '' === self::$home_path ) {
			return $someEndpoint;
		}

		return self::$home_path . '/?wc-ajax=' . $someEndpoint;
	}
}
