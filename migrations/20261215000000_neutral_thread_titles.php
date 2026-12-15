<?php
/**
 * Move the visitor's message out of the title, slug and guid of stored chat threads.
 *
 * Core reads a post's stored title in places no filter reaches, such as the
 * Navigation block. New threads store a neutral title; this moves older ones
 * to it in batches for up to 10 seconds, continuing on cron.
 *
 * @package Codeinwp\HyveLite
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return new class() extends \ThemeisleSDK\Modules\Abstract_Migration {

	/**
	 * Only when a thread still stores a message-based title, slug or slug backup.
	 *
	 * @return bool
	 */
	public function should_run() {
		return \ThemeIsle\HyveLite\Threads::has_legacy_threads();
	}

	/**
	 * Migrate for up to 10 seconds; the rest continue on cron.
	 *
	 * @return void
	 */
	public function up() {
		\ThemeIsle\HyveLite\Threads::migrate_stored_titles();
	}
};
