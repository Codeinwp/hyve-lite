<?php
/**
 * Tests for the redirect to the dashboard after activation.
 *
 * @package Codeinwp\HyveLite
 */

/**
 * Class ActivationRedirectTest
 */
class ActivationRedirectTest extends WP_UnitTestCase {

	/**
	 * The transient an activation leaves for the next admin page load.
	 */
	const TRANSIENT = 'hyve_lite_activation_redirect';

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		add_filter( 'wp_redirect', [ $this, 'stop_at_redirect' ] );
	}

	/**
	 * Clean up.
	 */
	protected function tearDown(): void {
		remove_filter( 'wp_redirect', [ $this, 'stop_at_redirect' ] );
		delete_transient( self::TRANSIENT );
		parent::tearDown();
	}

	/**
	 * Stop before the handler's `exit`, reporting where it redirects.
	 *
	 * @param string $location Redirect target.
	 *
	 * @throws RuntimeException Always.
	 */
	public function stop_at_redirect( $location ) { // phpcs:ignore WordPressVIPMinimum.Hooks.AlwaysReturnInFilter.TerminatingInsteadOfReturn -- Throwing is the only way to stop before the handler's exit.
		throw new RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A test-only message, never rendered.
	}

	/**
	 * Run the callbacks `hyve-lite.php` adds to a hook, and none of the others.
	 *
	 * @param string $hook Hook name.
	 * @param mixed  ...$args Hook arguments.
	 *
	 * @return int How many callbacks ran.
	 */
	private function run_plugin_file_callbacks( string $hook, ...$args ): int {
		global $wp_filter;

		$file = realpath( dirname( __DIR__, 4 ) . '/hyve-lite.php' );
		$ran  = 0;

		if ( ! isset( $wp_filter[ $hook ] ) ) {
			return $ran;
		}

		foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				if ( ! $callback['function'] instanceof Closure ) {
					continue;
				}

				if ( realpath( ( new ReflectionFunction( $callback['function'] ) )->getFileName() ) !== $file ) {
					continue;
				}

				$callback['function']( ...$args );
				++$ran;
			}
		}

		return $ran;
	}

	/**
	 * The first admin page load after an activation in the browser opens the dashboard.
	 */
	public function test_admin_page_load_after_activation_opens_the_dashboard(): void {
		set_transient( self::TRANSIENT, 1, 30 );

		try {
			$this->run_plugin_file_callbacks( 'admin_init' );
			$this->fail( 'The admin page load did not redirect.' );
		} catch ( RuntimeException $redirect ) {
			$this->assertSame( admin_url( 'admin.php?page=hyve' ), $redirect->getMessage() );
		}

		$this->assertFalse( get_transient( self::TRANSIENT ) );
	}

	/**
	 * An activation in the browser keeps its redirect.
	 */
	public function test_browser_activation_keeps_the_redirect(): void {
		set_transient( self::TRANSIENT, 1, 30 );

		$this->run_plugin_file_callbacks( 'activated_plugin', 'hyve/hyve.php', false );

		$this->assertSame( 1, get_transient( self::TRANSIENT ) );
	}

	/**
	 * WP-CLI 3 runs commands such as `plugin activate` as an admin request, so
	 * `admin_init` fires. Redirecting there exits the command with status 0
	 * before it does its work: `wp plugin activate hyve-lite && wp plugin
	 * activate hyve` left Pro inactive.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp_cli_admin_context_command_does_not_redirect(): void {
		define( 'WP_CLI', true );
		set_transient( self::TRANSIENT, 1, 30 );

		$this->assertGreaterThan( 0, $this->run_plugin_file_callbacks( 'admin_init' ) );

		// Left for the browser visit it was meant for.
		$this->assertSame( 1, get_transient( self::TRANSIENT ) );
	}

	/**
	 * An activation from WP-CLI, Lite's own or Pro's (which sets the same
	 * transient), leaves no redirect for the next admin page load.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp_cli_activation_leaves_no_redirect(): void {
		define( 'WP_CLI', true );
		set_transient( self::TRANSIENT, 1, 30 );

		$this->run_plugin_file_callbacks( 'activated_plugin', 'hyve/hyve.php', false );

		$this->assertFalse( get_transient( self::TRANSIENT ) );
	}
}
