<?php
/**
 * Plugin Name:       Sahdev Chat – AI Chatbot & Live Chat for Customer Support and WooCommerce
 * Plugin URI:        https://chat.sahdev.app/wordpress
 * Description:       Adds your Sahdev Chat bubble, an AI live chat, to your website, and connects it to your store's orders and signed-in customers. Set it up under Settings › Sahdev Chat.
 * Version:           1.1.5
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Sahdev
 * Author URI:        https://sahdev.app
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sahdev-chat
 * Domain Path:       /languages
 *
 * @package SahdevChat
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SAHDEV_CHAT_VERSION', '1.1.5' );

// Where the bubble's script and its API live. Only a test site changes it, in wp-config.php.
if ( ! defined( 'SAHDEV_CHAT_SERVER' ) ) {
	define( 'SAHDEV_CHAT_SERVER', 'https://sahdev.app' );
}

/**
 * The saved settings, with defaults for any that are missing.
 *
 * @return array{key: string, enabled: bool, hide_admins: bool, where: string, paths: string}
 */
function sahdev_chat_settings() {
	$saved = get_option( 'sahdev_chat', array() );

	return wp_parse_args(
		is_array( $saved ) ? $saved : array(),
		array(
			'key'         => '',
			'enabled'     => true,
			'hide_admins' => false,
			'where'       => 'all',
			'paths'       => '',
		)
	);
}

/**
 * Whether a bubble key has the shape Sahdev Chat gives out: pub_ and 32 lowercase letters or digits.
 *
 * @param string $key The key.
 * @return bool
 */
function sahdev_chat_valid_key( $key ) {
	return 1 === preg_match( '/^pub_[a-z0-9]{32}$/', (string) $key );
}

/**
 * Whether a page address is on the list of paths where the bubble stays hidden.
 * A listed path hides that page and every page under it: /checkout also hides /checkout/order-received/12.
 *
 * @param string $path  The page's path, as in the browser's address bar.
 * @param string $lines The list, one path per line.
 * @return bool
 */
function sahdev_chat_path_excluded( $path, $lines ) {
	$path = '/' . trim( (string) $path, '/' );
	foreach ( preg_split( '/\R/', (string) $lines ) as $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			continue;
		}
		$line = '/' . trim( $line, '/' );
		if ( '/' === $line || $path === $line || 0 === strpos( $path . '/', $line . '/' ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Loads the bubble's script in the footer of every page where it should show.
 */
function sahdev_chat_enqueue() {
	$settings = sahdev_chat_settings();
	if ( ! $settings['enabled'] || ! sahdev_chat_valid_key( $settings['key'] ) ) {
		return;
	}
	if ( $settings['hide_admins'] && current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( 'exclude' === $settings['where'] && isset( $_SERVER['REQUEST_URI'] ) ) {
		$path = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );
		if ( sahdev_chat_path_excluded( rawurldecode( (string) $path ), $settings['paths'] ) ) {
			return;
		}
	}

	// No version: the file on the server is always the current bubble. In the footer, loaded async (WordPress 6.3+).
	wp_enqueue_script(
		'sahdev-chat',
		SAHDEV_CHAT_SERVER . '/chat-widget.js',
		array(),
		null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- the service always serves its current bubble.
		array(
			'in_footer' => true,
			'strategy'  => 'async',
		)
	);
}
add_action( 'wp_enqueue_scripts', 'sahdev_chat_enqueue' );

/**
 * Adds the bubble key to the script tag, and async where WordPress is older than 6.3.
 *
 * @param string $tag    The script tag.
 * @param string $handle The script's handle.
 * @return string
 */
function sahdev_chat_script_tag( $tag, $handle ) {
	if ( 'sahdev-chat' !== $handle ) {
		return $tag;
	}
	$settings = sahdev_chat_settings();
	$extra    = ' data-bubble="' . esc_attr( $settings['key'] ) . '"';
	if ( false === strpos( $tag, ' async' ) ) {
		$extra .= ' async';
	}

	// The tag with the src: for signed-in visitors, $tag starts with the inline sign-in script.
	return preg_replace( '/<script\b(?=[^>]*\ssrc=)/', '<script' . $extra, $tag, 1 );
}
add_filter( 'script_loader_tag', 'sahdev_chat_script_tag', 10, 2 );

require_once __DIR__ . '/includes/connect.php';

if ( is_admin() ) {
	require_once __DIR__ . '/includes/admin.php';
}
