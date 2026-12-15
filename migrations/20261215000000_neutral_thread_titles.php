<?php
/**
 * Move the visitor's message out of the title and slug of stored chat threads.
 *
 * Core reads a post's stored title in places no filter reaches, such as the
 * Navigation block. New threads store a neutral title; this moves older ones
 * to it in batches, continuing on cron.
 *
 * @package Codeinwp\HyveLite
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return new class() extends \ThemeisleSDK\Modules\Abstract_Migration {

	/**
	 * Only when a thread still stores its message as the title.
	 *
	 * @return bool
	 */
	public function should_run() {
		return \ThemeIsle\HyveLite\Threads::has_stored_titles();
	}

	/**
	 * Migrate the first batch; later batches run on cron.
	 *
	 * @return void
	 */
	public function up() {
		\ThemeIsle\HyveLite\Threads::migrate_stored_titles();
	}
};
