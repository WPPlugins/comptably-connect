<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
delete_option( 'cmpt_settings' );
delete_option( 'cmpt_shop_page' );
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_cmpt\_%' OR option_name LIKE '\_transient\_timeout\_cmpt\_%' OR option_name LIKE '\_cmpt\_rl\_%'" ); // phpcs:ignore WordPress.DB
