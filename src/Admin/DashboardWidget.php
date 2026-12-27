<?php
/**
 * Plausible Analytics | Dashboard Widget.
 *
 * @since      2.6.6
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP\Admin;

use Plausible\Analytics\WP\Helpers;

class DashboardWidget {
	const AJAX_ACTION = 'plausible_analytics_dashboard_widget';

	const DEFAULT_PERIOD = '30d';

	/**
	 * Suffixed with the period and a hash of the shared link, @see \Plausible\Analytics\WP\Uninstall::delete_transients()
	 */
	const TRANSIENT_PREFIX = 'plausible_analytics_dashboard_widget_';

	/**
	 * Build class.
	 */
	public function __construct() {
		$this->init();
	}

	/**
	 * Action hooks.
	 *
	 * @return void
	 */
	private function init() {
		add_action( 'wp_dashboard_setup', [ $this, 'register_widget' ] );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, [ $this, 'ajax_render_stats' ] );
	}

	/**
	 * Adds the widget to the WordPress Dashboard.
	 *
	 * @return void
	 */
	public function register_widget() {
		if ( ! $this->has_access() || ! $this->get_shared_link() ) {
			return;
		}

		wp_add_dashboard_widget(
			'plausible_analytics_dashboard_widget',
			esc_html__( 'Plausible Analytics', 'plausible-analytics' ),
			[ $this, 'render_widget' ]
		);

		wp_enqueue_script(
			'plausible-dashboard-widget',
			PLAUSIBLE_ANALYTICS_PLUGIN_URL . 'assets/dist/js/plausible-dashboard-widget.js',
			[],
			filemtime( PLAUSIBLE_ANALYTICS_PLUGIN_DIR . 'assets/dist/js/plausible-dashboard-widget.js' ),
			[ 'in_footer' => true ]
		);

		wp_localize_script(
			'plausible-dashboard-widget',
			'plausible_analytics_dashboard_widget',
			[
				'action' => self::AJAX_ACTION,
				'nonce'  => wp_create_nonce( self::AJAX_ACTION ),
				'error'  => $this->get_error_message(),
			]
		);
	}

	/**
	 * Same roles as the Analytics page, @see Settings\Page::render_analytics_dashboard()
	 *
	 * @return bool
	 */
	private function has_access() {
		$roles = array_merge( [ 'administrator' ], (array) ( Helpers::get_settings()['expand_dashboard_access'] ?? [] ) );

		return ! empty( array_intersect( $roles, wp_get_current_user()->roles ) );
	}

	/**
	 * Returns the shared link the Analytics page uses, or an empty string when the widget isn't available.
	 *
	 * @return string
	 */
	private function get_shared_link() {
		$settings = Helpers::get_settings();

		// Plausible CE (up to at least v3.2.2) doesn't have the endpoint used in @see self::query()
		if ( Helpers::get_hosted_domain_url() !== 'https://plausible.io' || empty( $settings['enable_analytics_dashboard'] ) ) {
			return '';
		}

		$domain_key = Helpers::get_current_language_domain_key();

		return ( $settings['shared_link'][ $domain_key ] ?? '' ) ?: ( $settings['shared_link']['default'] ?? '' );
	}

	/**
	 * @return string
	 */
	private function get_error_message() {
		return __( 'Your stats couldn\'t be loaded. Try again later, or view the full dashboard.', 'plausible-analytics' );
	}

	/**
	 * The periods the user can choose from.
	 *
	 * @return array
	 */
	private function get_periods() {
		return [
			'7d'  => __( 'Last 7 days', 'plausible-analytics' ),
			'30d' => __( 'Last 30 days', 'plausible-analytics' ),
			'91d' => __( 'Last 91 days', 'plausible-analytics' ),
		];
	}

	/**
	 * Renders the widget without stats. These are loaded afterwards, so a slow API doesn't slow down the Dashboard.
	 *
	 * @return void
	 */
	public function render_widget() {
		$url        = admin_url( 'index.php?page=plausible_analytics_statistics' );
		$domain_key = Helpers::get_current_language_domain_key();

		if ( $domain_key !== 'default' && ! empty( Helpers::get_settings()['shared_link'][ $domain_key ] ) ) {
			$url = add_query_arg( 'domain', rawurlencode( $domain_key ), $url );
		}
		?>
		<p>
			<label class="screen-reader-text" for="plausible-analytics-widget-period"><?php esc_html_e( 'Period', 'plausible-analytics' ); ?></label>
			<select id="plausible-analytics-widget-period">
				<?php foreach ( $this->get_periods() as $period => $label ) : ?>
					<option value="<?php echo esc_attr( $period ); ?>" <?php selected( $period, self::DEFAULT_PERIOD ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<div id="plausible-analytics-widget-stats" aria-live="polite">
			<p><?php esc_html_e( 'Loading&hellip;', 'plausible-analytics' ); ?></p>
		</div>
		<p>
			<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'View full dashboard', 'plausible-analytics' ); ?></a>
		</p>
		<?php
	}

	/**
	 * Sends the rendered stats for the requested period.
	 *
	 * @return void
	 */
	public function ajax_render_stats() {
		if ( ! check_ajax_referer( self::AJAX_ACTION, '_nonce', false ) || ! $this->has_access() ) {
			wp_send_json_error( __( 'Not allowed.', 'plausible-analytics' ), 403 );
		}

		$period = sanitize_key( $_POST['period'] ?? '' );

		if ( ! array_key_exists( $period, $this->get_periods() ) ) {
			wp_send_json_error( __( 'Invalid period.', 'plausible-analytics' ), 400 );
		}

		$stats = $this->get_stats( $period );

		if ( ! $stats ) {
			wp_send_json_error( $this->get_error_message(), 502 );
		}

		wp_send_json_success( $this->render_stats( $stats ) );
	}

	/**
	 * Returns the stats for a period, from cache if possible.
	 *
	 * @param string $period
	 *
	 * @return array Empty when the stats couldn't be retrieved.
	 */
	private function get_stats( $period ) {
		$shared_link = $this->get_shared_link();
		// Language domains have their own link, so they can't share a cache entry.
		$transient = self::TRANSIENT_PREFIX . $period . '_' . md5( $shared_link );
		$cached    = get_transient( $transient );

		if ( isset( $cached['stats'] ) ) {
			return $cached['stats'];
		}

		$stats = $this->fetch_stats( $shared_link, $period );

		// Failures are cached briefly, so an unreachable API isn't called on every visit to the Dashboard.
		set_transient( $transient, [ 'stats' => $stats ], $stats ? 15 * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS );

		return $stats;
	}

	/**
	 * Retrieves the totals and the visitors per day. The totals can't be calculated from the days, because someone who
	 * visits on two days is one unique visitor.
	 *
	 * @param string $shared_link
	 * @param string $period
	 *
	 * @return array Empty when the stats couldn't be retrieved.
	 */
	private function fetch_stats( $shared_link, $period ) {
		$totals = $this->query( $shared_link, $period, [ 'visitors', 'pageviews' ] );

		if ( ! isset( $totals['results'][0]['metrics'][0], $totals['results'][0]['metrics'][1] ) ) {
			return [];
		}

		$daily = $this->query( $shared_link, $period, [ 'visitors' ], [ 'time:day' ] );

		if ( ! isset( $daily['meta']['time_labels'] ) || ! is_array( $daily['meta']['time_labels'] ) ) {
			return [];
		}

		// Days without visitors are only present in the labels.
		$days = array_fill_keys( $daily['meta']['time_labels'], 0 );

		foreach ( $daily['results'] as $row ) {
			if ( isset( $row['dimensions'][0], $row['metrics'][0] ) ) {
				$days[ $row['dimensions'][0] ] = (int) $row['metrics'][0];
			}
		}

		return [
			'visitors'  => (int) $totals['results'][0]['metrics'][0],
			'pageviews' => (int) $totals['results'][0]['metrics'][1],
			'days'      => $days,
		];
	}

	/**
	 * Queries the endpoint behind the shared dashboard, because the Plugin Token has no access to the Stats API.
	 *
	 * @param string $shared_link E.g. https://plausible.io/share/example.com?auth=token
	 * @param string $period
	 * @param array  $metrics
	 * @param array  $dimensions
	 *
	 * @return array Empty when the request failed.
	 */
	private function query( $shared_link, $period, $metrics, $dimensions = [] ) {
		if ( ! preg_match( '~^(https?://[^?#]+?)/share/([^/?#]+)[^?#]*\?([^#]+)~', $shared_link, $matches ) ) {
			return [];
		}

		wp_parse_str( $matches[3], $params );

		if ( empty( $params['auth'] ) || ! is_string( $params['auth'] ) ) {
			return [];
		}

		$response = wp_remote_post(
			"{$matches[1]}/api/stats/{$matches[2]}/query?auth=" . rawurlencode( $params['auth'] ),
			[
				'timeout' => 10,
				'headers' => [ 'Content-Type' => 'application/json' ],
				'body'    => wp_json_encode(
					[
						'date_range' => $period,
						'metrics'    => $metrics,
						'dimensions' => $dimensions,
						'filters'    => [],
						'include'    => [
							'imports'     => true,
							'time_labels' => ! empty( $dimensions ),
						],
					]
				),
			]
		);

		if ( wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return [];
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		return isset( $body['results'] ) && is_array( $body['results'] ) ? $body : [];
	}

	/**
	 * Renders the totals and a bar chart of the visitors per day.
	 *
	 * @param array $stats
	 *
	 * @return string
	 */
	private function render_stats( $stats ) {
		$days        = $stats['days'];
		$count       = count( $days );
		$max         = $count ? max( $days ) : 0;
		$date_format = get_option( 'date_format' );
		$x           = 0;

		ob_start();
		?>
		<p>
			<strong><?php echo esc_html( number_format_i18n( $stats['visitors'] ) ); ?></strong> <?php esc_html_e( 'unique visitors', 'plausible-analytics' ); ?>
			&nbsp;
			<strong><?php echo esc_html( number_format_i18n( $stats['pageviews'] ) ); ?></strong> <?php esc_html_e( 'pageviews', 'plausible-analytics' ); ?>
		</p>
		<?php if ( $max ) : ?>
			<?php
			$first = mysql2date( $date_format, array_keys( $days )[0] );
			$last  = mysql2date( $date_format, array_keys( $days )[ $count - 1 ] );
			$label = sprintf(
				/* translators: 1: Start date, 2: End date, 3: Highest number of visitors on a single day. */
				__( 'Unique visitors per day from %1$s to %2$s. The busiest day had %3$s.', 'plausible-analytics' ),
				$first,
				$last,
				number_format_i18n( $max )
			);
			?>
			<svg role="img" aria-label="<?php echo esc_attr( $label ); ?>" viewBox="0 0 <?php echo (int) $count; ?> 100" preserveAspectRatio="none" style="display: block; width: 100%; height: 120px; fill: var(--wp-admin-theme-color, #2271b1);">
				<?php foreach ( $days as $day => $visitors ) : ?>
					<?php $height = (int) round( $visitors / $max * 100 ); ?>
					<rect x="<?php echo (int) $x++; ?>" y="<?php echo (int) ( 100 - $height ); ?>" width="0.8" height="<?php echo (int) $height; ?>"><title><?php echo esc_html( mysql2date( $date_format, $day ) . ': ' . number_format_i18n( $visitors ) ); ?></title></rect>
				<?php endforeach; ?>
			</svg>
			<p style="display: flex; justify-content: space-between;" aria-hidden="true">
				<span><?php echo esc_html( $first ); ?></span>
				<span><?php echo esc_html( $last ); ?></span>
			</p>
		<?php endif; ?>
		<?php
		return ob_get_clean();
	}
}
