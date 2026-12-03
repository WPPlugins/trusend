<?php
/**
 * Deleting the plugin forgets the connection. The key stays valid in TruSend until it is
 * disconnected there; the hourly check is already gone with the deactivation.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'trusend_api_key' );
delete_option( 'trusend_app_id' );
delete_option( 'trusend_revoked' );
delete_option( 'trusend_orders_key_id' );

// Nonces of signed order lookups (CHA-1920).
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'trusend_nonce_' ) . '%' ) );
