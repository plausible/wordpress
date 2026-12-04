<?php /** @noinspection HtmlUnknownTarget */

/**
 * Plausible Analytics | Settings API.
 *
 * @since      1.3.0
 * @package    WordPress
 * @subpackage Plausible Analytics
 */

namespace Plausible\Analytics\WP\Admin\Settings;

use Plausible\Analytics\WP\Ajax;
use Plausible\Analytics\WP\Helpers;

/**
 * @codeCoverageIgnore
 */
class API {
	/**
	 * Admin Setting Fields.
	 *
	 * @var array
	 * @since  1.3.0
	 * @access public
	 */
	public $fields = [];

	/**
	 * Slide IDs and Titles
	 *
	 * @var string[] $slides
	 * @since v2.0.0
	 */
	private $slides = [];

	/**
	 * Slide IDs and Descriptions
	 *
	 * @var array $slides_description
	 * @since v2.0.0
	 */
	private $slides_description = [];

	/**
	 * Render Checkbox Field.
	 *
	 * @since  1.3.0
	 * @access public
	 * @return string
	 */
	public function render_checkbox_field( array $field, $is_list = false ) {
		ob_start();
		$value                 = ! empty( $field['value'] ) ? $field['value'] : 'on';
		$settings              = Helpers::get_settings();
		$slug                  = ! empty( $settings[ $field['slug'] ] ) ? $settings[ $field['slug'] ] : '';
		$id                    = $field['slug'] . '_' . str_replace( '-', '_', sanitize_title( $field['label'] ) );
		$checked               = ! empty( $field['checked'] ) ? 'checked="checked"' :
			( is_array( $slug ) ? checked( $value, in_array( $value, $slug, false ) ? $value : false, false ) : checked( $value, $slug, false ) );
		$disabled              = ! empty( $field['disabled'] ) ? 'disabled' : '';
		$show_disabled_tooltip = $disabled && ! empty( $field['disabled_tooltip'] );
		$check_when_disabled   = $field['slug'] === 'expand_dashboard_access' && $value === 'administrator';
		$caps                  = ! empty( $field['caps'] ) ? $field['caps'] : [];
		$addtl_opts            = ! empty( $field['addtl_opts'] );
		?>
		<div class="toggle-container flex items-center mt-4 space-x-3 relative <?php echo $show_disabled_tooltip ? 'group cursor-not-allowed' : ''; ?>">
			<button class="plausible-analytics-toggle <?php echo $checked && ! $disabled ? 'bg-indigo-600' : 'bg-gray-200'; ?> dark:bg-gray-700 relative inline-flex flex-shrink-0 h-6 w-11 border-2
			border-transparent rounded-full cursor-pointer transition-colors ease-in-out duration-200 focus:outline-none focus:ring"
					id="<?php /** @noinspection PhpUnnecessaryLocalVariableInspection */
					echo $id; ?>" type="checkbox" data-status="<?php echo $checked ? 'on' : 'off'; ?>" data-list="<?php echo $is_list ? '1' :
				''; ?>" <?php if ( ! empty( $caps ) ): ?>data-caps="<?php echo implode(
				',',
				$caps
			); ?>"<?php endif; ?> data-addtl-opts="<?php echo $addtl_opts; ?>" name="<?php echo esc_attr( $field['slug'] ); ?>" value="<?php echo esc_html(
				$value
			); ?>" <?php echo $disabled; ?>>
				<span class="plausible-analytics-toggle <?php echo $checked && ! $disabled || ( $disabled && $check_when_disabled ) ? 'translate-x-5' :
					'translate-x-0'; ?> inline-block h-5 w-5 rounded-full bg-white dark:bg-gray-800 shadow transform transition-translate ease-in-out duration-200"></span>
			</button>
			<?php if ( $show_disabled_tooltip ): ?>
				<?php echo $this->render_hook_field( reset( $field['disabled_tooltip'] ), $show_disabled_tooltip ); ?>
			<?php endif; ?>
			<span class="ml-2 dark:text-gray-100 text-lg"><?php echo esc_html( $field['label'] ); ?></span>
			<?php if ( ! empty( $field['docs'] ) ): ?>
				<?php echo $this->render_docs_link( $field['docs'], $field['label'] ); ?>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Renders an info icon, linking to the documentation of the option/section it belongs to.
	 *
	 * @since  2.6.1
	 * @access public
	 *
	 * @param string $url   URL to the documentation.
	 * @param string $label Label of the option/section, used as the link's accessible name.
	 *
	 * @return string
	 */
	public function render_docs_link( $url, $label = '' ) {
		$title = $label ? sprintf(
		// translators: %s: Label of the option/section this link belongs to.
			__( 'Learn more about %s', 'plausible-analytics' ),
			$label
		) : __( 'Learn more', 'plausible-analytics' );

		ob_start();
		?>
		<a class="inline-flex items-center leading-none" href="<?php echo esc_url( $url ); ?>" rel="noreferrer" target="_blank" aria-label="<?php echo esc_attr( $title ); ?>"
		   title="<?php echo esc_attr( $title ); ?>">
			<svg xmlns="http://www.w3.org/2000/svg" class="text-gray-400 w-6 h-6 leading-none" stroke="currentColor" aria-hidden="true" fill="none" viewBox="0 0 24 24" stroke-width="1.5">
				<path stroke-linecap="round" stroke-linejoin="round"
					  d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.853l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12V8.25z"></path>
			</svg>
		</a>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render just the label, and allow insertion of anything using the hook beside it.
	 *
	 * @since 1.3.0
	 *
	 * @param array $field
	 * @param bool  $is_tooltip
	 *
	 * @return string
	 */
	public function render_hook_field( array $field, $is_tooltip = false ) {
		$hook_type       = $field['hook_type'] ?? 'warning';
		$box_class       = 'bg-yellow-50 dark:bg-yellow-100';
		$text_class      = 'text-yellow-700 dark:text-yellow-800';
		$persist_message = '';

		if ( $hook_type === 'success' ) {
			$box_class  = 'bg-green-50 dark:bg-green-100';
			$text_class = 'text-green-700 dark:text-green-800';
		}

		if ( ! empty( $field['slug'] ) && ( $field['slug'] === 'option_not_available_in_ce' || $field['slug'] === 'option_disabled_by_missing_api_token' ) ) {
			$persist_message = 'plausible-analytics-persist';
		}

		ob_start();
		?>
		<div id="plausible-analytics-hook-<?php echo esc_attr( $field['slug'] ); ?>"
			 class="plausible-analytics-hook <?php echo $persist_message; ?> transition-opacity transition-300 <?php echo $is_tooltip ? 'invisible opacity-0 transition-[opacity,visibility] duration-300 group-hover:visible group-hover:opacity-100 group-hover:delay-0 absolute top-0 left-0 z-auto drop-shadow-md' : ''; ?>">
			<div class="rounded-md p-4 mt-4 relative <?php echo esc_attr( $box_class ); ?>">
				<div class="flex">
					<div class="flex-shrink-0">
						<?php if ( $hook_type === 'success' ) : ?>
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor"
								 class="w-5 h-12 text-green-400">
								<path fill-rule="evenodd"
									  d="M2.25 12c0-5.385 4.365-9.75 9.75-9.75s9.75 4.365 9.75 9.75-4.365 9.75-9.75 9.75S2.25 17.385 2.25 12Zm13.36-1.814a.75.75 0 1 0-1.22-.872l-3.236 4.53L9.53 12.22a.75.75 0 0 0-1.06 1.06l2.25 2.25a.75.75 0 0 0 1.14-.094l3.75-5.25Z"
									  clip-rule="evenodd"/>
							</svg>
						<?php else: ?>
							<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor"
								 class="w-5 h-12 text-yellow-400">
								<path fill-rule="evenodd"
									  d="M9.401 3.003c1.155-2 4.043-2 5.197 0l7.355 12.748c1.154 2-.29 4.5-2.599 4.5H4.645c-2.309 0-3.752-2.5-2.598-4.5L9.4 3.003ZM12 8.25a.75.75 0 0 1 .75.75v3.75a.75.75 0 0 1-1.5 0V9a.75.75 0 0 1 .75-.75Zm0 8.25a.75.75 0 1 0 0-1.5.75.75 0 0 0 0 1.5Z"
									  clip-rule="evenodd"/>
							</svg>
						<?php endif; ?>
					</div>
					<div class="w-full ml-3 <?php echo esc_attr( str_replace( '_', '-', $field['slug'] ) ); ?>">
						<div class="text-sm <?php echo $text_class; ?>">
							<p><?php do_action( 'plausible_analytics_settings_' . $field['slug'], $field['slug'] ); ?></p>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php

		return trim( ob_get_clean() );
	}

	/**
	 * Renders a clonable text field.
	 *
	 * @param array $group
	 *
	 * @return false|string
	 */
	public function render_clonable_text_field( array $group ) {
		ob_start();
		$values = $group['value'] ?: [ 0 => '' ];
		$slug   = $group['slug'] ?? '';
		?>
		<div id="<?php echo esc_attr( $slug ); ?>_content" class="plausible-analytics-section !mt-1 mx-0">
			<ol id="<?php echo esc_attr( $slug ); ?>_list" class="m-0 list-none">
				<?php foreach ( $values as $key => $value ) : ?>
					<li class="<?php echo esc_attr( str_replace( '_', '-', $slug ) ); ?>-field flex justify-between items-end mb-2">
						<?php echo $this->render_text_field( [ 'value' => $value, 'slug' => esc_attr( "{$slug}[$key]" ), 'classes' => 'flex-1 mt-2' ] ); ?>
						<a onclick="plausibleRemoveField('<?php echo esc_js( "{$slug}[$key]" ); ?>')" class="<?php echo $key === 0 ? 'hidden' :
							''; ?> ml-2 cursor-pointer text-red-800 hover:text-red-500 dark:text-red-500 dark:hover:text-red-400">
							<svg xmlns="http://www.w3.org/2000/svg" class="w-8 h-8 m-auto" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true" fill="none" stroke-width="1.5">
								<path stroke-linecap="round" stroke-linejoin="round"
									  d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0"></path>
							</svg>
						</a>
					</li>
				<?php endforeach; ?>
			</ol>
			<?php echo $this->render_button_field( [ 'slug' => 'save-' . $slug, 'label' => __( 'Save', 'plausible-analytics' ) ] ); ?>
			<button type="button" onclick="plausibleAddField('<?php echo esc_js( $slug ); ?>')"
					class="border-0 cursor-pointer whitespace-nowrap truncate gap-x-2 font-semibold px-3.5 py-2.5 text-sm bg-transparent text-indigo-600 hover:text-indigo-700">
				<?php echo __( 'Add More', 'plausible-analytics' ); ?>
			</button>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render Text Field.
	 *
	 * @since  1.3.0
	 * @access public
	 * @return string
	 */
	public function render_text_field( array $field ) {
		ob_start();
		$value       = ! empty( $field['value'] ) ? $field['value'] : '';
		$placeholder = ! empty( $field['placeholder'] ) ? $field['placeholder'] : '';
		$disabled    = ! empty( $field['disabled'] ) ? 'disabled' : '';
		$classes     = ! empty ( $field['classes'] ) ? $field['classes'] : '';
		?>
		<div class="mt-4 <?php echo esc_attr( $classes ); ?>">
			<?php if ( ! empty( $field['label'] ) ): ?>
				<label class="block text-sm font-medium leading-5 !text-gray-700 !dark:text-gray-300"
					   for="<?php echo esc_attr( $field['slug'] ); ?>"><?php echo wp_kses_post( $field['label'] ); ?></label>
			<?php endif; ?>
			<div class="mt-1">
				<input
					class="block w-full !border-gray-300 !dark:border-gray-700 !rounded-md focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm dark:bg-gray-900 dark:text-gray-300 py-2
					px-3"
					id="<?php echo esc_attr( $field['slug'] ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" autocomplete="off"
					type="text"
					name="<?php echo esc_attr( $field['slug'] ); ?>"
					value="<?php echo esc_attr( $value ); ?>" <?php echo $disabled ? 'disabled' : ''; ?> />
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Renders a button.
	 *
	 * @param array $field
	 *
	 * @return false|string
	 */
	public function render_button_field( array $field ) {
		ob_start();
		$disabled = isset( $field['disabled'] ) && $field['disabled'] === true;
		?>
		<button
			class="plausible-analytics-button mt-4 border-0 hover:cursor-pointer inline-flex items-center justify-center !gap-x-2 rounded-md bg-indigo-600 px-3.5 py-2.5 text-sm font-semibold
			text-white shadow-sm hover:bg-indigo-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 disabled:bg-gray-400 dark:disabled:bg-gray-800 ease-in-out transition-all"
			id="<?php echo esc_attr( $field['slug'] ); ?>"
			type="submit" <?php echo $disabled ? 'disabled' : ''; ?>>
			<svg class="animate-spin -ml-1 mr-3 h-5 w-5 text-white hidden" xmlns="http://www.w3.org/2000/svg"
				 fill="none" viewBox="0 0 24 24">
				<circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
				<path class="opacity-75" fill="currentColor"
					  d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
			</svg>
			<?php echo esc_html( $field['label'] ); ?>
		</button>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render Domain Map field for multilang (WPML/TranslatePress) domain-per-language mode.
	 *
	 * @param array $field
	 *
	 * @return void
	 */
	public function render_domain_map_field( array $field ) {
		$settings         = Helpers::get_settings();
		$language_domains = Helpers::get_language_domains();
		$domain_names     = $settings['domain_name'] ?? [];
		$i                = 0;

		if ( count( $language_domains ) > 1 ): ?>
			<div class="mt-4">
				<label class="block text-sm font-medium leading-5 !text-gray-700 !dark:text-gray-300" for="language_domain"><?php echo esc_html( $field['label'] ); ?></label>
				<select id="language_domain" class="plausible-analytics-text w-full max-w-sm mt-1">
					<?php foreach ( $language_domains as $index => $domain ): ?>
						<option value="<?php echo esc_attr( $index ); ?>"><?php echo esc_html( preg_replace( '/^https?:\/\//i', '', $domain ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
		<?php endif;

		foreach ( $language_domains as $index => $domain ) {
			$hidden          = $i === 0 ? '' : 'hidden';
			$domain_name_val = ! empty( $domain_names[ $index ] ) ? $domain_names[ $index ] : preg_replace( '/^https?:\/\/(www\.)?/i', '', $domain );
			$api_token_val   = $settings['api_token'][ $index ] ?? '';
			$is_connected    = ! empty( $api_token_val );
			$i ++;
			?>
			<div class="plausible-analytics-credentials <?php echo $hidden; ?>" data-language-domain-key="<?php echo esc_attr( $index ); ?>">
				<?php
				echo $this->render_text_field(
					[
						'slug'  => "domain_name[$index]",
						'label' => __( 'Domain Name', 'plausible-analytics' ),
						'value' => $domain_name_val,
					]
				);

				echo $this->render_text_field(
					[
						'slug'  => "api_token[$index]",
						'label' => sprintf(
							'%s <a href="#" class="plausible-create-api-token text-indigo-600 font-medium dark:text-indigo-400">%s</a>',
							__( 'Plugin Token', 'plausible-analytics' ),
							__( 'Create Token', 'plausible-analytics' )
						),
						'value' => $api_token_val,
					]
				);

				$button_class = 'plausible-analytics-connect-button inline-flex items-center justify-center mt-4 px-4 py-2 border border-transparent text-sm font-medium rounded-md shadow-sm text-white bg-indigo-600 hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 disabled:bg-gray-400 dark:disabled:bg-gray-800';
				$button_label = $is_connected ? __( 'Connected', 'plausible-analytics' ) : __( 'Connect', 'plausible-analytics' );
				$button_id    = 'connect_plausible_analytics_' . md5( $domain );
				$disabled     = ( $is_connected || empty( $domain_name_val ) || empty( $api_token_val ) ) ? 'disabled' : '';
				?>
				<button id="<?php echo esc_attr( $button_id ); ?>" type="button" class="<?php echo esc_attr( $button_class ); ?>" <?php echo $disabled; ?>>
					<?php echo esc_html( $button_label ); ?>
					<svg class="animate-spin h-4 w-4 ml-2 hidden" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
						<circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
						<path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
					</svg>
				</button>
			</div>
			<?php
		}
	}

	/**
	 * Render textarea field.
	 *
	 * @since  1.2.5
	 * @access public
	 *
	 * @param array $field
	 *
	 * @return string|false
	 */
	public function render_textarea_field( array $field ) {
		ob_start();
		$value       = ! empty( $field['value'] ) ? $field['value'] : '';
		$placeholder = ! empty( $field['placeholder'] ) ? $field['placeholder'] : '';
		?>
		<div class="mt-4">
			<label class="block text-sm font-medium text-gray-700 dark:text-gray-300"
				   for="<?php echo esc_attr( $field['slug'] ); ?>">
				<?php echo esc_attr( $field['label'] ); ?>
			</label>
			<div class="relative mt-1">
			<textarea
				class="block w-full max-w-xl border-gray-300 dark:border-gray-700 resize-none shadow-sm focus:ring-indigo-500 focus:border-indigo-500 sm:text-sm rounded-md dark:bg-gray-900 dark:text-gray-300"
				rows="5" id="<?php echo esc_attr( $field['slug'] ); ?>"
				placeholder="<?php echo esc_attr( $placeholder ); ?>"
				name="<?php echo esc_attr( $field['slug'] ); ?>"><?php echo esc_textarea( $value ); ?></textarea>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render Toggle Group Field.
	 *
	 * @since 2.4.0
	 * @return string
	 */
	public function render_toggle_group_field( array $group, $hide_header = false ) {
		ob_start();
		?>
		<div id="<?php echo esc_attr( $group['slug'] ); ?>_toggle" onclick="plausibleToggleSection('<?php echo esc_js( $group['slug'] ); ?>')"
			 class="flex items-center mt-4 space-x-3 hover:cursor-pointer">
			<span class="dark:text-gray-100 text-lg">
				<?php echo esc_html( $group['label'] ); ?>
			</span>
			<!-- Chevron -->
			<svg xmlns="http://www.w3.org/2000/svg" id="<?php echo esc_attr( $group['slug'] ); ?>_chevron" class="h-6 w-6 ml-2 text-gray-400 dark:text-gray-500 transition-transform duration-250"
				 fill="none"
				 viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor">
				<path stroke-linecap="round" stroke-linejoin="round" d="m4.5 15.75 7.5-7.5 7.5 7.5"/>
			</svg>
		</div>
		<div class="hidden" id="<?php echo esc_attr( $group['slug'] ); ?>_content">
			<?php echo $this->render_group_field( $group, true ); ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render Group Field.
	 *
	 * @since  1.3.0
	 * @access public
	 * @return string
	 */
	public function render_group_field( array $group, $hide_header = false ) {
		$fields            = $group['fields'];
		$divide_in_columns = $group['divide'] ?? false;
		ob_start();
		?>
		<div class="bg-white dark:bg-gray-800<?php echo $hide_header ? '' : ' plausible-analytics-group py-6 px-4 space-y-6 sm:p-6'; ?>">
			<?php if ( ! $hide_header ) : ?>
				<header class="relative">
					<div class="flex items-start gap-x-2">
						<h3 class="text-lg mt-0 leading-6 font-medium text-gray-900 dark:text-gray-100" id="<?php echo esc_attr( $group['slug'] ); ?>"><?php echo esc_html( $group['label'] ); ?></h3>
						<?php if ( ! empty( $group['docs'] ) ): ?>
							<?php echo $this->render_docs_link( $group['docs'], $group['label'] ); ?>
						<?php endif; ?>
					</div>
					<div class="mt-1 text-sm leading-5 !text-gray-500 !dark:text-gray-200">
						<?php echo wp_kses_post( $group['desc'] ); ?>
					</div>
				</header>
			<?php endif; ?>
			<?php if ( ! empty( $fields ) ): ?>
				<?php
				/**
				 * if $fields contains more than one checkbox field type, this is a list, which is treated different in @see Ajax::toggle_option()
				 */
				$toggles = array_filter(
					$fields,
					function ( $field ) {
						return $field['type'] === 'checkbox';
					}
				);
				$is_list = count( $toggles ) > 1;
				$count   = count( $fields );
				$half    = ceil( $count / 2 );
				?>
				<?php if ( $is_list ): ?>
					<?php
					$settings      = Helpers::get_settings();
					$option_name   = $fields[ array_key_first( $fields ) ]['slug'];
					$option_values = array_column(
						array_filter( $fields, function ( $f ) {
							return $f['type'] === 'checkbox';
						} ),
						'value'
					);
					$saved_values  = $settings[ $option_name ] ?? [];
					$all_checked   = ! empty( $option_values ) && empty( array_diff( $option_values, (array) $saved_values ) );
					?>
					<div class="toggle-container flex items-center mt-4 mb-2 space-x-3">
						<button class="plausible-analytics-bulk-toggle <?php echo $all_checked ? 'bg-indigo-600' : 'bg-gray-200'; ?> dark:bg-gray-700 relative inline-flex flex-shrink-0 h-6 w-11 border-2
            border-transparent rounded-full cursor-pointer transition-colors ease-in-out duration-200 focus:outline-none focus:ring"
								type="checkbox" data-status="<?php echo $all_checked ? 'on' : 'off'; ?>">
							<span
								class="plausible-analytics-bulk-toggle <?php echo $all_checked ? 'translate-x-5' : 'translate-x-0'; ?> inline-block h-5 w-5 rounded-full bg-white dark:bg-gray-800
								shadow transform transition-translate ease-in-out duration-200"></span>
						</button>
						<span class="ml-2 dark:text-gray-100 text-lg"><?php esc_html_e( 'Select all', 'plausible-analytics' ); ?></span>
					</div>
				<?php endif; ?>
				<?php if ( $divide_in_columns && $count > 4 ) : ?>
					<div class="grid grid-cols-1 md:grid-cols-2 !mt-0">
						<div>
							<?php foreach ( array_slice( $fields, 0, $half ) as $field ) {
								echo call_user_func( [ $this, "render_{$field['type']}_field" ], $field, $is_list );
							} ?>
						</div>
						<div class="lg:ml-4">
							<?php foreach ( array_slice( $fields, $half ) as $field ) {
								echo call_user_func( [ $this, "render_{$field['type']}_field" ], $field, $is_list );
							} ?>
						</div>
					</div>
				<?php else : ?>
					<div class="!mt-0 group relative">
						<?php foreach ( $fields as $field ) {
							echo call_user_func( [ $this, "render_{$field['type']}_field" ], $field, $is_list );
						} ?>
					</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render Fields.
	 *
	 * @since  1.3.0
	 * @access public
	 * @return void
	 */
	public function settings_page() {
		wp_nonce_field( 'plausible_analytics_toggle_option' );

		$settings        = Helpers::get_settings();
		$followed_wizard = get_option( 'plausible_analytics_wizard_done' ) || ! empty( $settings['self_hosted_domain'] );

		/**
		 * On-boarding wizard.
		 */
		if ( ! $followed_wizard ) {
			$this->slides             = [
				'welcome'                    => __( 'Welcome to Plausible Analytics', 'plausible-analytics' ),
				'domain_name'                => __( 'Confirm domain', 'plausible-analytics' ),
				'api_token'                  => __( 'Create Plugin Token', 'plausible-analytics' ),
				'enable_analytics_dashboard' => __( 'View the stats in your WP dashboard', 'plausible-analytics' ),
				'enhanced_measurements'      => __( 'Enhanced measurements', 'plausible-analytics' ),
				'proxy_enabled'              => __( 'Enable proxy', 'plausible-analytics' ),
				'success'                    => __( 'Success!', 'plausible-analytics' ),
			];
			$this->slides_description = [
				'welcome'                    => sprintf(
				// translators: 1: URL to Plausible website, 2: URL to Plausible registration page.
					__(
						'<p><a href="%1$s" target="_blank">Plausible Analytics</a> is an easy to use, open source, lightweight and privacy-friendly alternative to Google Analytics. We\'re super excited to have you on board!</p><p>To use our plugin, you need to <a href="%2$s" target="_blank">register an account</a>. To explore the product, we offer you a free 30-day trial. No credit card is required to sign up for the trial.</p><p>Already have an account? Please do follow the following steps to get the most out of your Plausible experience.</p>',
						'plausible-analytics'
					),
					'https://plausible.io/?utm_source=WordPress&utm_medium=Referral&utm_campaign=WordPress+plugin',
					'https://plausible.io/register?utm_source=WordPress&utm_medium=Referral&utm_campaign=WordPress+plugin'
				),
				'domain_name'                => __(
					'Confirm your domain name as you\'ve added it to your Plausible account.',
					'plausible-analytics'
				),
				'api_token'                  => __(
					'<a class="hover:cursor-pointer underline plausible-create-api-token">Create a Plugin Token</a> (link opens in a new window) that we\'ll use to automate your setup process. Paste the Plugin Token in the field below and click "Next".',
					'plausible-analytics'
				),
				'enable_analytics_dashboard' => __(
					'Would you like to view your site\'s stats in your WordPress dashboard?',
					'plausible-analytics'
				),
				'enhanced_measurements'      => __( 'Enable enhanced measurements to automatically track actions that visitors take on your site.', 'plausible-analytics' ),
				'proxy_enabled'              => __(
					'Run our script as a first party connection from your domain name to count visitors who use ad blockers',
					'plausible-analytics'
				),
				'success'                    => sprintf(
				// translators: 1: URL to Plausible statistics dashboard, 2: URL to plugin settings, 3: URL to Plausible documentation, 4: URL to Plausible contact.
					__(
						'<p>Congrats! Your traffic is now being counted without compromising the user experience and privacy of your visitors. You can now check out <a href="%1$s" target="_blank">your intuitive, fast-loading and privacy-friendly dashboard</a>.</p><p>Note that visits from logged in users aren\'t tracked. If you want to track visits for certain user roles, then please specify them in the <a href="%2$s">plugin\'s settings</a>.</p><p>Need help? <a href="%3$s" target="_blank">Our documentation</a> is the best place to find most answers right away.</p><p>Still haven\'t found the answer you\'re looking for? We\'re here to help. Please <a href="%4$s" target="_blank">contact our support</a>.</p>',
						'plausible-analytics'
					),
					admin_url( 'index.php?page=plausible_analytics_statistics' ),
					admin_url( 'admin-ajax.php?action=plausible_analytics_quit_wizard&_nonce=' ) . wp_create_nonce( 'plausible_analytics_quit_wizard' ) . '&redirect=tracked_user_roles',
					'https://plausible.io/docs?utm_source=WordPress&utm_medium=Referral&utm_campaign=WordPress+plugin',
					'https://plausible.io/contact?utm_source=WordPress&utm_medium=Referral&utm_campaign=WordPress+plugin'
				),
			];

			if ( empty( $settings['enable_analytics_dashboard'] ) ) {
				$this->slides_description['success'] = sprintf(
				// translators: 1: URL to plugin settings, 2: URL to Plausible documentation, 3: URL to Plausible contact.
					__(
						'<p>Congrats! Your traffic is now being counted without compromising the user experience and privacy of your visitors.</p><p>Note that visits from logged in users aren\'t tracked. If you want to track visits for certain user roles, then please specify them in the <a href="%1$s">plugin\'s settings</a>.</p><p>Need help? <a href="%2$s" target="_blank">Our documentation</a> is the best place to find most answers right away.</p><p>Still haven\'t found the answer you\'re looking for? We\'re here to help. Please <a href="%3$s" target="_blank">contact our support</a>.</p>',
						'plausible-analytics'
					),
					admin_url( 'admin-ajax.php?action=plausible_analytics_quit_wizard&_nonce=' ) . wp_create_nonce( 'plausible_analytics_quit_wizard' ) . '&redirect=tracked_user_roles',
					'https://plausible.io/docs?utm_source=WordPress&utm_medium=Referral&utm_campaign=WordPress+plugin',
					'https://plausible.io/contact?utm_source=WordPress&utm_medium=Referral&utm_campaign=WordPress+plugin'
				);
			}

			$this->show_wizard();

			return;
		}

		/**
		 * Settings screen
		 */
		$current_tab = ! empty( $_GET['tab'] ) ? $_GET['tab'] : 'general';
		?>
		<div class="h-full">
			<!-- body -->
			<div class="flex flex-col h-full">
				<?php $this->render_notices_field(); ?>
				<div class="flex flex-col gap-y-2"></div>
				<!-- navigation -->
				<main class="flex-1">
					<div class="pt-6 mx-auto max-w-5xl">
						<nav class="flex items-center justify-between py-8" aria-label="Global">
							<div class="flex items-center gap-x-12">
								<a href="#" class="-m-1.5 p-1.5">
									<img alt="Plausible logo" class="w-44 -mt-2"
										 src="<?php echo PLAUSIBLE_ANALYTICS_PLUGIN_URL . 'assets/dist/images/icon.svg'; ?>">
								</a>
								<?php $this->render_navigation(); ?>
							</div>
							<div class="item-center gap-x-6 md:flex">
								<?php echo $this->render_quick_actions(); ?>
							</div>
						</nav>
						<div class="mt-4">
							<div class="space-y-6 mt-4">
								<?php foreach ( $this->fields[ $current_tab ] as $tab => $field ): ?>
									<div class="plausible-analytics-section shadow sm:rounded-md">
										<?php
										/** @var string $type checkbox|group|toggle_group|button|text */
										$type = $field['type'] ?? '';

										if ( $type ) {
											echo call_user_func( [ $this, "render_{$type}_field" ], $field );
										}
										?>
									</div>
								<?php endforeach; ?>
							</div>
						</div>
					</div>
				</main>
				<!-- /navigation -->
			</div>
			<!-- /body -->
		</div>
		<?php
	}

	/**
	 * Renders the configuration wizard on the Settings page.
	 *
	 * @return void
	 */
	private function show_wizard() {
		?>
		<div id="plausible-analytics-wizard" class="h-full min-h-[90vh]">
			<!-- body -->
			<div class="flex flex-col h-full">
				<!-- logo -->
				<div class="w-full my-8 text-center">
					<img alt="Plausible logo" class="w-44 -mt-2"
						 src="<?php echo PLAUSIBLE_ANALYTICS_PLUGIN_URL . 'assets/dist/images/icon.svg'; ?>">
				</div>
				<?php $this->render_notices_field(); ?>
				<!-- title -->
				<div class="mx-auto mt-6 text-center">
					<h1 class="text-3xl font-black">
						<?php esc_html_e(
							'Plausible Analytics Getting Started Guide',
							'plausible-analytics'
						); ?>
					</h1>
					<!-- Kept outside the slides, so there's always a way out of the guide. -->
					<a href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=plausible_analytics_quit_wizard&_nonce=' . wp_create_nonce( 'plausible_analytics_quit_wizard' ) . '&redirect=1' ) ); ?>"
					   class="plausible-analytics-wizard-quit inline-block mt-2 text-sm text-gray-500 dark:text-gray-300 hover:text-red-500">
						<?php esc_html_e( 'Setup later', 'plausible-analytics' ); ?>
					</a>
				</div>
				<!-- navigation -->
				<div class="w-full max-w-4xl mt-4 mx-auto flex flex-shrink-0">
					<div class="w-full min-w-2xl max-w-l mx-auto mb-4 mt-8 relative">
						<div class="plausible-analytics-section">
							<?php
							$slide_ids = array_keys( $this->slides );
							$i         = 0;
							?>
							<?php foreach ( $this->slides as $id => $title ): ?>
								<div id="<?php echo esc_attr( $id ); ?>_slide" class="plausible-analytics-group bg-white dark:bg-gray-800 shadow-md rounded px-8 py-6 sm:rounded-md sm:overflow-hidden bg-white dark:bg-gray-800
										 space-y-6 invisible target:opacity-100 target:visible transition-opacity absolute md:min-w-full sm:max-w-full">
									<header class="relative">
										<label class="text-lg leading-6 font-medium text-gray-900 dark:text-gray-100"
											   for=""><?php echo $title; ?></label>
									</header>
									<div class="mt-1 text-sm leading-5 !text-gray-500 !dark:text-gray-200">
										<?php echo wp_kses_post( $this->slides_description[ $id ] ); ?>
										<?php if ( $id === 'domain_name' && Helpers::is_language_per_domain_mode() ) : ?>
											<?php $multilang_plugin_name = Helpers::get_multilang_plugin_name(); ?>
											<div class="plausible-analytics-hook success persist mt-4">
												<?php printf(
													/* translators: %s: multilingual plugin name. */
													esc_html__(
														"You're using %s with different domains per language. You can map your other language domains to Plausible after completing this wizard in the plugin settings.",
														'plausible-analytics'
													),
													esc_html( $multilang_plugin_name )
												); ?>
											</div>
										<?php endif; ?>
									</div>
									<div class="plausible-analytics-wizard-step-section">
										<?php
										$field = $this->get_wizard_option_properties( $id );

										if ( ! empty( $field ) ) {
											$hide_header = $field['type'] === 'group';

											echo call_user_func(
												[
													$this,
													"render_{$field['type']}_field",
												],
												$field,
												$hide_header
											);
										}
										?>
										<?php ++ $i; ?>
										<div class="mt-6">
											<?php $nonce = wp_create_nonce( 'plausible_analytics_quit_wizard' ); ?>
											<?php if ( array_key_exists( $i, $slide_ids ) ) : ?>
												<?php $disabled = false;

												if ( $id === 'api_token' ) {
													if ( empty( Helpers::get_api_token() ) ) {
														$disabled = true;
													}
												} ?>
												<a href="#<?php echo esc_attr( $slide_ids[ $i ] ); ?>_slide"
												   class="plausible-analytics-wizard-next-step no-underline gap-x-2 inline-flex relative inset-0
												   rounded-md <?php echo $disabled ? 'bg-gray-200 pointer-events-none' : 'bg-indigo-600'; ?> px-3.5 py-2.5 text-sm
												   font-semibold text-white shadow-sm hover:bg-indigo-700 hover:text-white focus-visible:outline
												   focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600 transition-color">
													<?php esc_html_e( 'Next', 'plausible-analytics' ); ?>
												</a>
												<a href="<?php echo admin_url(
													"admin-ajax.php?action=plausible_analytics_quit_wizard&_nonce=$nonce&redirect=1"
												); ?>"
												   class="hover:cursor-pointer inline-block mt-4 px-4 py-2 border no-underline text-sm leading-5 font-medium rounded-md text-red-700 bg-white dark:text-white hover:text-red-500 dark:hover:text-red-400 focus:outline-none focus:border-blue-300 focus:ring active:text-red-800 active:bg-gray-50 transition ease-in-out duration-150">
													<?php esc_html_e( 'Setup later', 'plausible-analytics' ); ?>
												</a>
												<?php if ( $id === 'welcome' ): ?>
													<a href="<?php echo admin_url(
														"admin-ajax.php?action=plausible_analytics_quit_wizard&_nonce=$nonce&redirect=self-hosted"
													); ?>"
													   class="float-right hover:cursor-pointer inline-block mt-4 px-4 py-2 border no-underline text-sm leading-5 font-medium rounded-md text-red-700 bg-white dark:text-white hover:text-red-500 dark:hover:text-red-400 focus:outline-none focus:border-blue-300 focus:ring active:text-red-800 active:bg-gray-50 transition ease-in-out duration-150">
														<?php esc_html_e( 'Community Edition', 'plausible-analytics' ); ?>
													</a>
												<?php endif; ?>
											<?php else: ?>
												<a href="<?php echo admin_url(
													"admin-ajax.php?action=plausible_analytics_quit_wizard&_nonce=$nonce&redirect=1"
												); ?>"
												   class="hover:cursor-pointer no-underline gap-x-2 rounded-md bg-indigo-600 px-3.5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 hover:text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-600">
													<?php esc_html_e( 'Visit plugin settings', 'plausible-analytics' ); ?>
												</a>
											<?php endif; ?>
										</div>
									</div>
								</div>
							<?php endforeach; ?>
						</div>
					</div>
					<div class="pl-8 hidden md:block">
						<div class="pt-6 px-4 sm:px-6 lg:px-8">
							<nav class="flex justify-center">
								<ol class="mt-8 ml-4">
									<?php
									$completed_steps = [];
									?>
									<?php foreach ( $this->slides as $id => $title ): ?>
										<!-- Upcoming step -->
										<li id="step-<?php echo esc_attr( $id ); ?>"
											class="plausible-analytics-wizard-step flex hidden items-start mb-6">
											<div
												class="flex-shrink-0 h-5 w-5 relative flex items-center justify-center">
												<div class="h-2 w-2 bg-gray-300 dark:bg-gray-700 rounded-full"></div>
											</div>
											<?php
											printf(
												'<span href="#%1$s_slide" class="ml-3 text-sm font-medium text-gray-500 dark:text-gray-300">%2$s</span>',
												esc_attr( $id ),
												esc_html( $title )
											);
											?>
										</li>
										<!-- Active Step -->
										<li id="active-step-<?php echo esc_attr( $id ); ?>"
											class="plausible-analytics-wizard-active-step flex hidden items-start mb-6"
											data-completed-steps="<?php echo esc_attr( implode( ',', $completed_steps ) ); ?>">
											<!-- Hidden -->
											<span
												class="flex-shrink-0 h-5 w-5 relative flex items-center justify-center">
              									<span
													class="absolute h-4 w-4 rounded-full bg-indigo-200 dark:bg-indigo-100"></span>
              									<span
													class="relative block w-2 h-2 bg-indigo-600 dark:bg-indigo-500 rounded-full"></span>
			            					</span>
											<?php
											printf(
												'<span href="#%1$s_slide" class="ml-3 text-sm font-medium text-indigo-600 dark:text-indigo-500">%2$s</span>',
												esc_attr( $id ),
												esc_html( $title )
											);
											?>
										</li>
										<!-- Completed Step -->
										<li id="completed-step-<?php echo esc_attr( $id ); ?>"
											class="plausible-analytics-wizard-completed-step flex hidden items-start mb-6">
											<span
												class="flex-shrink-0 relative h-5 w-5 flex items-center justify-center">
											  <svg class="h-full w-full text-indigo-600 dark:text-indigo-500"
												   xmlns="http://www.w3.org/2000/svg"
												   viewBox="0 0 20 20"
												   fill="currentColor">
												<path fill-rule="evenodd"
													  d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z"
													  clip-rule="evenodd"></path>
											  </svg>
											</span>
											<?php
											printf(
												'<span href="#%1$s_slide" class="ml-3 text-sm font-medium text-gray-500 dark:text-gray-300">%2$s</span>',
												esc_attr( $id ),
												esc_html( $title )
											);
											?>
										</li>
										<?php
										$completed_steps[] = $id;
										?>
									<?php endforeach; ?>
								</ol>
							</nav>
						</div>
					</div>
				</div>
			</div>
			<!-- /body -->
		</div>
		<?php
	}

	/**
	 * Renders the notice "bubble", which is further handled by JS.
	 *
	 * @return void
	 */
	private function render_notices_field() {
		?>
		<!-- notices -->
		<div
			class="z-50 fixed inset-0 top-5 flex items-end justify-center px-6 py-8 pointer-events-none sm:p-6 sm:items-start sm:justify-end">
			<div id="plausible-analytics-notice"
				 class="hidden max-w-sm w-full bg-white dark:bg-gray-800 shadow-lg rounded-lg pointer-events-auto transition-opacity ease-in-out duration-200 opacity-0">
				<div class="rounded-lg ring-1 ring-black ring-opacity-5 overflow-hidden">
					<div class="p-4">
						<div class="flex items-start">
							<!-- Success -->
							<div id="icon-success" class="flex-shrink-0 hidden">
								<svg class="h-8 w-6 text-green-400" xmlns="http://www.w3.org/2000/svg" fill="none"
									 viewBox="0 0 24 24"
									 stroke="currentColor">
									<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
										  d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
								</svg>
							</div>
							<!-- Error -->
							<div id="icon-error" class="flex-shrink-0 hidden">
								<svg class="h-8 w-6 text-red-400" xmlns="http://www.w3.org/2000/svg" fill="none"
									 viewBox="0 0 24 24"
									 stroke-width="2" stroke="currentColor">
									<path stroke-linecap="round" stroke-linejoin="round"
										  d="m9.75 9.75 4.5 4.5m0-4.5-4.5 4.5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z"/>
								</svg>
							</div>
							<!-- Warning -->
							<div id="icon-notice" class="flex-shrink-0 hidden">
								<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24"
									 stroke-width="1.5" stroke="currentColor"
									 class="w-6 h-8 text-yellow-400">
									<path stroke-linecap="round" stroke-linejoin="round"
										  d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z"/>
								</svg>
							</div>
							<div class="ml-3 w-0 flex-1 pt-0.5">
								<!-- message -->
								<p id="plausible-analytics-notice-text"
								   class="mt-1 text-sm leading-5 text-gray-500 dark:text-gray-200"></p>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Get settings field by slug.
	 *
	 * @param $slug
	 *
	 * @return array|mixed
	 */
	private function get_wizard_option_properties( $slug ) {
		if ( ! empty( $this->wizard_fields ) && array_key_exists( $slug, $this->wizard_fields ) ) {
			return $this->wizard_fields[ $slug ];
		}

		foreach ( $this->fields['general'] as $group ) {
			if ( $group['slug'] === $slug ) {
				return $group;
			}

			foreach ( $group['fields'] as $field ) {
				if ( $field['slug'] === $slug ) {
					return $field;
				}
			}
		}

		return [];
	}

	/**
	 * Render Header Navigation.
	 *
	 * @since  1.3.0
	 * @access public
	 * @return void
	 */
	public function render_navigation() {
		$screen = get_current_screen();

		// Bailout, if screen id doesn't match.
		if ( 'settings_page_plausible_analytics' !== $screen->id ) {
			return;
		}

		$current_tab = ! empty( $_GET['tab'] ) ? $_GET['tab'] : '';
		$tabs        = apply_filters(
			'plausible_analytics_settings_navigation_tabs',
			[
				'general'     => [
					'name'  => esc_html__( 'Settings', 'plausible-analytics' ),
					'url'   => admin_url( 'options-general.php?page=plausible_analytics' ),
					'class' => '' === $current_tab ? 'font-bold' : '',
				],
				'self-hosted' => [
					'name'  => esc_html__( 'Community Edition', 'plausible-analytics' ),
					'url'   => admin_url( 'options-general.php?page=plausible_analytics&tab=self-hosted' ),
					'class' => 'self-hosted' === $current_tab ? 'font-bold' : '',
				],
			]
		);
		?>
		<?php
		foreach ( $tabs as $tab ) {
			printf(
				'<a href="%1$s" class="no-underline text-sm leading-6 text-gray-900 %2$s">%3$s</a>',
				esc_url( $tab['url'] ),
				esc_attr( $tab['class'] ),
				esc_html( $tab['name'] )
			);
		}
		?>
		<?php
	}

	/**
	 * Render Quick Actions
	 *
	 * @since  1.3.0
	 * @return string
	 */
	private function render_quick_actions() {
		ob_start();
		$quick_actions = $this->get_quick_actions();
		?>
		<?php if ( ! empty( $quick_actions ) && count( $quick_actions ) > 0 ) : ?>
			<?php foreach ( $quick_actions as $quick_action ) : ?>
				<?php if ( ! empty( $quick_action['disabled'] ) && $quick_action['disabled'] === true ) : ?>
					<?php continue; ?>
				<?php endif; ?>
				<a id="<?php echo esc_attr( $quick_action['id'] ); ?>" class="no-underline text-sm leading-6 text-gray-900"
				   target="<?php echo esc_attr( $quick_action['target'] ); ?>" href="<?php echo esc_url( $quick_action['url'] ); ?>"
				   title="<?php echo esc_attr( $quick_action['label'] ); ?>">
					<?php echo esc_html( $quick_action['label'] ); ?>
				</a>
			<?php endforeach; ?>
		<?php endif; ?>
		<?php
		return ob_get_clean();
	}

	/**
	 * Get Quick Actions.
	 *
	 * @since  1.3.0
	 * @return array
	 */
	private function get_quick_actions() {
		$settings = Helpers::get_settings();
		$nonce    = wp_create_nonce( 'plausible_analytics_show_wizard' );

		return [
			'getting-started' => [
				'label'    => esc_html__( 'Getting Started Guide', 'plausible-analytics' ),
				'url'      => admin_url( "admin-ajax.php?action=plausible_analytics_show_wizard&_nonce=$nonce&redirect=1" ),
				'id'       => 'show_wizard',
				'target'   => '_self',
				'disabled' => ! empty( $settings['self_hosted_domain'] ),
			],
			'view-docs'       => [
				'label'  => esc_html__( 'Documentation', 'plausible-analytics' ),
				'url'    => esc_url( 'https://plausible.io/docs' ),
				'id'     => '',
				'target' => '_blank',
			],
			'report-issue'    => [
				'label'  => esc_html__( 'Contact Support', 'plausible-analytics' ),
				'url'    => esc_url( 'https://plausible.io/contact' ),
				'id'     => '',
				'target' => '_blank',
			],
		];
	}
}
