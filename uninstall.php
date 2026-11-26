<?php
/**
 * Removes every option stored by the plugin when it is deleted from WordPress.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'mfh_settings' );
delete_option( 'mfh_template' );
delete_option( 'mfh_log' );
delete_transient( 'mfh_mailboxes' );
