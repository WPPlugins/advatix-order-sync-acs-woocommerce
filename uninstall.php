<?php
/**
 * Uninstall handler for WSE ACS Sync for WooCommerce.
 *
 * @package Weship_ACS_Sync
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'weship_acs_sync_settings' );

wp_clear_scheduled_hook( 'weship_acs_sync_retry_orders' );

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}weship_acs_sync_logs" );

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}weship_acs_sync_print_jobs" );
