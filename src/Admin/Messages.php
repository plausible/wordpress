<?php
/**
 * Plausible Analytics | Admin Actions.
 *
 * @since      2.0.6
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP\Admin;

/**
 * This class provides an alternative to the JS/Client approach to display error/notice messages in the Admin interface.
 */
class Messages {
	// Error, notice and success messages are sanitized with wp_kses_post(), because they're rendered as HTML.
	const ERROR_TRANSIENT      = 'plausible_analytics_error';

	const NOTICE_TRANSIENT     = 'plausible_analytics_notice';

	const SUCCESS_TRANSIENT    = 'plausible_analytics_success';

	const ADDITIONAL_TRANSIENT = 'plausible_analytics_additional';

	/**
	 * Sets a success message.
	 *
	 * @param $message
	 * @param $expiration
	 *
	 * @return void
	 */
	public static function set_success( $message, $expiration = 5 ) {
		set_transient( self::SUCCESS_TRANSIENT, wp_kses_post( $message ), $expiration );
	}

	/**
	 * Sets an error.
	 *
	 * @param $message
	 * @param $expiration
	 *
	 * @return void
	 */
	public static function set_error( $message, $expiration = 5 ) {
		set_transient( self::ERROR_TRANSIENT, wp_kses_post( $message ), $expiration );
	}

	/**
	 * Sets a notice.
	 *
	 * @param $message
	 * @param $expiration
	 *
	 * @return void
	 */
	public static function set_notice( $message, $expiration = 5 ) {
		set_transient( self::NOTICE_TRANSIENT, wp_kses_post( $message ), $expiration );
	}

	/**
	 * Sets an additional message.
	 *
	 * @param string $message    The message to be displayed.
	 * @param string $id         ID of the option where this additional message should be displayed.
	 * @param int    $expiration Expiration in seconds.
	 *
	 * @return void
	 */
	public static function set_additional( $message, $id, $expiration = 5 ) {
		set_transient( self::ADDITIONAL_TRANSIENT, [ $id => $message ], $expiration );
	}

	/**
	 * Renders an admin notice.
	 *
	 * @param string $message HTML, sanitized with wp_kses_post().
	 * @param string $type    info, warning, error or success.
	 * @param string $classes Additional CSS classes, e.g. is-dismissible.
	 *
	 * @return void
	 */
	public static function render_notice( $message, $type = 'info', $classes = '' ) {
		?>
		<div class="<?php echo esc_attr( trim( "notice notice-$type $classes" ) ); ?>">
			<p><?php echo wp_kses_post( $message ); ?></p>
		</div>
		<?php
	}
}
