<?php
/**
 * @package Plausible Analytics Integration Tests - Messages
 */

namespace Plausible\Analytics\Tests\Integration\Admin;

use Plausible\Analytics\Tests\TestCase;
use Plausible\Analytics\WP\Admin\Messages;

class MessagesTest extends TestCase {
	/**
	 * @see Messages::set_error()
	 * @return void
	 */
	public function testMessagesAreSanitized() {
		Messages::set_error( 'Invalid <img src=x onerror=alert(1)> token. <a href="https://plausible.io" target="_blank">Read more</a>' );

		$message = get_transient( Messages::ERROR_TRANSIENT );

		$this->assertStringNotContainsString( 'onerror', $message );
		$this->assertStringContainsString( '<a href="https://plausible.io" target="_blank">Read more</a>', $message );

		delete_transient( Messages::ERROR_TRANSIENT );
	}

	/**
	 * @see Messages::render_notice()
	 * @return void
	 */
	public function testRenderNotice() {
		ob_start();
		Messages::render_notice( 'Go to <a href="https://example.com">settings</a><script>alert(1)</script>', 'warning', 'is-dismissible' );
		$output = ob_get_clean();

		$this->assertStringContainsString( '<div class="notice notice-warning is-dismissible">', $output );
		$this->assertStringContainsString( '<a href="https://example.com">settings</a>', $output );
		$this->assertStringNotContainsString( '<script>', $output );
	}
}
