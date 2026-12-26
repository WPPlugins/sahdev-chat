<?php
/**
 * Deleting the plugin removes its one setting, on every site of a network. Nothing is kept on Sahdev Chat's side.
 *
 * @package SahdevChat
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( is_multisite() ) {
	$sahdev_chat_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $sahdev_chat_sites as $sahdev_chat_site ) {
		switch_to_blog( $sahdev_chat_site );
		delete_option( 'sahdev_chat' );
		delete_option( 'sahdev_chat_connect' );
		restore_current_blog();
	}
} else {
	delete_option( 'sahdev_chat' );
	delete_option( 'sahdev_chat_connect' );
}
