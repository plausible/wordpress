<?php
/**
 * Plausible Analytics | Gravity Forms GFCommon stub.
 */

/**
 * Test-double for the part of Gravity Forms' GFCommon we use.
 */
class GFCommon {
	/**
	 * @return string
	 */
	public static function get_currency() {
		return apply_filters( 'gform_currency', get_option( 'rg_gforms_currency' ) ?: 'USD' );
	}
}
