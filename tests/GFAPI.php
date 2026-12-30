<?php
/**
 * Plausible Analytics | Gravity Forms API stub.
 */

/**
 * Test-double for the part of Gravity Forms' API we use. Entries are set by the tests.
 */
class GFAPI {
	/**
	 * @var array Entries, keyed by ID.
	 */
	public static $entries = [];

	/**
	 * @param int $entry_id
	 *
	 * @return array|WP_Error
	 */
	public static function get_entry( $entry_id ) {
		return self::$entries[ $entry_id ] ?? new WP_Error( 'not_found', 'Entry not found' );
	}
}
