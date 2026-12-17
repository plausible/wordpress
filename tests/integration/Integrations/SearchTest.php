<?php
/**
 * Plausible Analytics | Search Queries
 */

namespace Plausible\Analytics\Tests\Integration\Integrations;

use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Integrations\Search;

class SearchTest extends TestCase {
	/**
	 * @var string
	 */
	private $request_uri;

	/**
	 * Simulates a search results page that was reached through a search form with a search_source.
	 *
	 * @return void
	 */
	protected function set_up() {
		parent::set_up();

		$this->request_uri      = $_SERVER['REQUEST_URI'] ?? '';
		$_SERVER['REQUEST_URI'] = '/?s=kase&search_source=' . rawurlencode( 'http://example.org/?s=foo' );

		add_filter( 'plausible_analytics_settings', [ $this, 'enableSearchQueries' ] );
	}

	/**
	 * @return void
	 */
	protected function tear_down() {
		remove_filter( 'plausible_analytics_settings', [ $this, 'enableSearchQueries' ] );
		$_SERVER['REQUEST_URI'] = $this->request_uri;

		parent::tear_down();
	}

	/**
	 * @see Search::maybe_add_hidden_input_to_search_form()
	 * @return void
	 */
	public function testSearchFormDropsPreviousSearchSource() {
		$form = ( new Search() )->maybe_add_hidden_input_to_search_form( '<form></form>' );

		$this->assertStringContainsString( 'name="search_source" value="http://example.org/?s=kase"', $form );
		$this->assertSame( 1, substr_count( $form, 'search_source' ) );
	}

	/**
	 * @see Search::maybe_add_hidden_input_to_search_block()
	 * @return void
	 */
	public function testSearchBlockDropsPreviousSearchSource() {
		$block = ( new Search() )->maybe_add_hidden_input_to_search_block( '<form><button>Search</button></form>', [ 'blockName' => 'core/search' ] );

		$this->assertStringContainsString( 'name="search_source" value="http://example.org/?s=kase"', $block );
		$this->assertSame( 1, substr_count( $block, 'search_source' ) );
	}
}
