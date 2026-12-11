<?php
/**
 * Router for `php -S`: an internal service that answers every request with
 * 404 and a marker body, and logs what it received.
 *
 * @package Codeinwp\HyveLite
 */

$log = getenv( 'HYVE_PROBE_LOG' );

if ( $log ) {
	file_put_contents( $log, $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents, WordPress.Security.ValidatedSanitizedInput -- Runs under php -S without WordPress; test log only.
}

http_response_code( 404 );
echo 'INTERNAL-MARKER-9931 secret internal service reply';
