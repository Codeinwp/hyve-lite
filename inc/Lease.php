<?php
/**
 * Short leases stored as options, shared across requests.
 *
 * @package Codeinwp/HyveLite
 */

namespace ThemeIsle\HyveLite;

/**
 * A lease is an option row claimed with `INSERT IGNORE`, so exactly one
 * request holds it. Its value is `time:uuid`: a lease older than its TTL
 * was abandoned and may be taken over, and only the holder releases it.
 */
class Lease {

	/**
	 * Claim a lease, taking over an abandoned one.
	 *
	 * @param string $name Option name.
	 * @param int    $ttl  Seconds after which a held lease is abandoned.
	 *
	 * @return string|false The lease, or false while another request holds it.
	 */
	public static function acquire( $name, $ttl ) {
		global $wpdb;

		wp_cache_delete( $name, 'options' );
		$held = get_option( $name );

		if ( is_string( $held ) && (int) $held < time() - $ttl ) {
			self::release( $name, $held );
		}

		$lease = time() . ':' . wp_generate_uuid4();
		// add_option() can overwrite a concurrent insert through ON DUPLICATE KEY UPDATE.
		$claimed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $lease ) );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return 1 === $claimed ? $lease : false;
	}

	/**
	 * Extend a lease that is still held, so a long task keeps it.
	 *
	 * @param string $name  Option name.
	 * @param string $lease The lease currently held.
	 *
	 * @return string|false The renewed lease, or false when it was taken over.
	 */
	public static function renew( $name, $lease ) {
		global $wpdb;

		$renewed = time() . ':' . wp_generate_uuid4();
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE $wpdb->options SET option_value = %s WHERE option_name = %s AND option_value = %s", $renewed, $name, $lease ) );
		wp_cache_delete( $name, 'options' );

		return 1 === $updated ? $renewed : false;
	}

	/**
	 * Release a lease, only if it is still the one stored.
	 *
	 * @param string $name  Option name.
	 * @param string $lease The lease acquire() returned.
	 *
	 * @return void
	 */
	public static function release( $name, $lease ) {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->options WHERE option_name = %s AND option_value = %s", $name, $lease ) );
		wp_cache_delete( $name, 'options' );
	}
}
