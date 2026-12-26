<?php
/**
 * Settings › Sahdev Chat: the bubble key, where the bubble shows, and the Check button.
 *
 * @package SahdevChat
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the page under Settings.
 */
function sahdev_chat_menu() {
	add_options_page(
		__( 'Sahdev Chat', 'sahdev-chat' ),
		__( 'Sahdev Chat', 'sahdev-chat' ),
		'manage_options',
		'sahdev-chat',
		'sahdev_chat_page'
	);
}
add_action( 'admin_menu', 'sahdev_chat_menu' );

/**
 * The settings page's stylesheet, on that page only.
 *
 * @param string $hook The admin page being shown.
 */
function sahdev_chat_admin_styles( $hook ) {
	if ( 'settings_page_sahdev-chat' === $hook ) {
		wp_enqueue_style( 'sahdev-chat-admin', plugins_url( 'admin.css', __FILE__ ), array(), SAHDEV_CHAT_VERSION );
	}
}
add_action( 'admin_enqueue_scripts', 'sahdev_chat_admin_styles' );

/**
 * Registers the one option the plugin keeps. options.php checks the nonce and manage_options before it saves.
 */
function sahdev_chat_register() {
	register_setting(
		'sahdev_chat',
		'sahdev_chat',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'sahdev_chat_sanitize',
		)
	);
	// The connector's secrets and database login: not loaded on every page.
	if ( false === get_option( 'sahdev_chat_connect' ) ) {
		add_option( 'sahdev_chat_connect', array(), '', false );
	}
	register_setting(
		'sahdev_chat',
		'sahdev_chat_connect',
		array(
			'type'              => 'array',
			'sanitize_callback' => 'sahdev_chat_connect_sanitize',
		)
	);
}

/**
 * Cleans the connector form. A blank secret or password keeps the saved one; the Remove boxes clear them.
 *
 * @param mixed $input The form's values.
 * @return array
 */
function sahdev_chat_connect_sanitize( $input ) {
	$old   = sahdev_chat_connect_settings();
	$input = is_array( $input ) ? $input : array();
	$out   = array(
		'db'      => isset( $input['db'] ) && 'own' === $input['db'] ? 'own' : 'wordpress',
		'db_host' => sanitize_text_field( isset( $input['db_host'] ) ? $input['db_host'] : $old['db_host'] ),
		'db_port' => isset( $input['db_port'] ) ? max( 1, min( 65535, absint( $input['db_port'] ) ) ) : $old['db_port'],
		'db_name' => sanitize_text_field( isset( $input['db_name'] ) ? $input['db_name'] : $old['db_name'] ),
		'db_user' => sanitize_text_field( isset( $input['db_user'] ) ? $input['db_user'] : $old['db_user'] ),
	);
	foreach ( array( 'bridge_secret', 'identity_secret', 'db_pass' ) as $field ) {
		// Secrets are kept as pasted (options.php already unslashed them): sanitize_text_field could change them. Never shown back.
		$typed         = isset( $input[ $field ] ) && is_string( $input[ $field ] ) ? trim( $input[ $field ] ) : '';
		$out[ $field ] = ! empty( $input[ 'remove_' . $field ] ) ? '' : ( '' !== $typed ? substr( $typed, 0, 200 ) : $old[ $field ] );
	}
	if ( '' !== $out['bridge_secret'] && strlen( $out['bridge_secret'] ) < 32 ) {
		add_settings_error( 'sahdev_chat', 'sahdev_chat_bridge_secret', __( 'That bridge secret is too short. Copy the whole secret Sahdev Chat showed you (Databases › New bridge secret).', 'sahdev-chat' ) );
		$out['bridge_secret'] = $old['bridge_secret'];
	}

	return $out;
}
add_action( 'admin_init', 'sahdev_chat_register' );

/**
 * Cleans what the form sends. A key with the wrong shape is refused and the saved key stays.
 *
 * @param mixed $input The form's values.
 * @return array
 */
function sahdev_chat_sanitize( $input ) {
	$input = is_array( $input ) ? $input : array();
	$old   = sahdev_chat_settings();
	$key   = strtolower( trim( sanitize_text_field( isset( $input['key'] ) ? $input['key'] : '' ) ) );
	if ( '' !== $key && ! sahdev_chat_valid_key( $key ) ) {
		add_settings_error(
			'sahdev_chat',
			'sahdev_chat_key',
			__( 'That is not a bubble key. It starts with pub_ followed by 32 letters and digits: copy it from Chat bubbles in Sahdev Chat.', 'sahdev-chat' )
		);
		$key = $old['key'];
	}

	$paths = array();
	foreach ( preg_split( '/\R/', sanitize_textarea_field( isset( $input['paths'] ) ? $input['paths'] : '' ) ) as $line ) {
		$line = trim( $line );
		if ( '' !== $line ) {
			$paths[] = '/' . ltrim( $line, '/' );
		}
	}

	return array(
		'key'         => $key,
		'enabled'     => ! empty( $input['enabled'] ),
		'hide_admins' => ! empty( $input['hide_admins'] ),
		'where'       => isset( $input['where'] ) && 'exclude' === $input['where'] ? 'exclude' : 'all',
		'paths'       => implode( "\n", array_slice( array_unique( $paths ), 0, 200 ) ),
	);
}

/**
 * A Settings link next to Deactivate on the Plugins page.
 *
 * @param array $links The plugin's links.
 * @return array
 */
function sahdev_chat_action_links( $links ) {
	$url = admin_url( 'options-general.php?page=sahdev-chat' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'sahdev-chat' ) . '</a>' );

	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( dirname( __DIR__ ) . '/sahdev-chat.php' ), 'sahdev_chat_action_links' );

/**
 * Asks Sahdev Chat for the bubble's settings, the same call the bubble makes, from this site's address.
 * Sahdev Chat answers 404 for a key it does not know or a bubble that is off, and 403 when this site is not one of
 * the bubble's websites.
 *
 * @param string $key The bubble key.
 * @return array{0: string, 1: string} The notice type (success, warning, error) and its text.
 */
function sahdev_chat_check( $key ) {
	if ( ! sahdev_chat_valid_key( $key ) ) {
		return array( 'error', __( 'Paste your bubble key and save it first, then check it.', 'sahdev-chat' ) );
	}
	$home   = wp_parse_url( home_url() );
	$host   = isset( $home['host'] ) ? $home['host'] : '';
	$origin = ( isset( $home['scheme'] ) ? $home['scheme'] : 'https' ) . '://' . $host . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );

	$response = wp_remote_get(
		SAHDEV_CHAT_SERVER . '/api/chat/v1/' . rawurlencode( $key ) . '/config',
		array(
			'timeout' => 10,
			'headers' => array(
				'Origin' => $origin,
				'Accept' => 'application/json',
			),
		)
	);
	if ( is_wp_error( $response ) ) {
		/* translators: %s: the error, such as a timeout. */
		return array( 'error', sprintf( __( 'Could not reach Sahdev Chat: %s. Try again in a minute.', 'sahdev-chat' ), $response->get_error_message() ) );
	}

	switch ( (int) wp_remote_retrieve_response_code( $response ) ) {
		case 200:
			/* translators: %s: this website's domain, such as example.com. */
			return array( 'success', sprintf( __( 'Your key works and %s is one of the bubble’s websites.', 'sahdev-chat' ), $host ) );
		case 403:
			return array(
				'warning',
				/* translators: %s: this website's domain, such as example.com. */
				sprintf( __( 'Your key works, but %s is not one of this bubble’s websites, so the bubble will not show here. In Sahdev Chat, open Chat bubbles, edit the bubble and add this domain to its list.', 'sahdev-chat' ), $host ),
			);
		case 404:
			return array( 'error', __( 'Sahdev Chat does not know this key, or the bubble is switched off. Copy the key again from Chat bubbles in Sahdev Chat, and check that the bubble is on.', 'sahdev-chat' ) );
		case 429:
			return array( 'warning', __( 'Sahdev Chat is busy right now. Try again in a minute.', 'sahdev-chat' ) );
		default:
			/* translators: %d: an HTTP status code. */
			return array( 'error', sprintf( __( 'Sahdev Chat gave an answer this plugin does not know (code %d). Try again later.', 'sahdev-chat' ), (int) wp_remote_retrieve_response_code( $response ) ) );
	}
}

/**
 * The Check button: runs the check, keeps its answer for a minute and goes back to the settings page.
 */
function sahdev_chat_check_action() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to change these settings.', 'sahdev-chat' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'sahdev_chat_check' );

	$settings = sahdev_chat_settings();
	$result   = sahdev_chat_check( $settings['key'] );
	if ( 'success' === $result[0] && ! $settings['enabled'] ) {
		$result[1] .= ' ' . __( 'Turn on “Show the chat bubble” and save to show it.', 'sahdev-chat' );
	}
	set_transient( 'sahdev_chat_check_' . get_current_user_id(), $result, MINUTE_IN_SECONDS );
	wp_safe_redirect( admin_url( 'options-general.php?page=sahdev-chat' ) );
	exit;
}
add_action( 'admin_post_sahdev_chat_check', 'sahdev_chat_check_action' );

/**
 * The settings page.
 */
function sahdev_chat_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$settings = sahdev_chat_settings();
	$check    = get_transient( 'sahdev_chat_check_' . get_current_user_id() );
	if ( $check ) {
		delete_transient( 'sahdev_chat_check_' . get_current_user_id() );
	}
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Sahdev Chat', 'sahdev-chat' ); ?></h1>
		<?php if ( is_array( $check ) && 2 === count( $check ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $check[0] ); ?> is-dismissible"><p><?php echo esc_html( $check[1] ); ?></p></div>
		<?php endif; ?>
		<p>
			<?php
			printf(
				/* translators: %s: link to the Chat bubbles page on sahdev.app. */
				esc_html__( 'Shows your Sahdev Chat bubble on this website. Make a bubble and copy its key under %s in your Sahdev account.', 'sahdev-chat' ),
				'<a href="https://sahdev.app/portal/chat-bubbles" target="_blank" rel="noopener">' . esc_html__( 'Chat bubbles', 'sahdev-chat' ) . '</a>'
			);
			?>
		</p>

		<form method="post" action="options.php">
			<?php settings_fields( 'sahdev_chat' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="sahdev-chat-key"><?php esc_html_e( 'Bubble key', 'sahdev-chat' ); ?></label></th>
					<td>
						<input type="text" id="sahdev-chat-key" name="sahdev_chat[key]" value="<?php echo esc_attr( $settings['key'] ); ?>" class="regular-text code" placeholder="pub_..." pattern="pub_[a-z0-9]{32}" autocomplete="off" spellcheck="false" aria-describedby="sahdev-chat-key-help">
						<p class="description" id="sahdev-chat-key-help"><?php esc_html_e( 'Starts with pub_. It is public: it is in your website’s pages for every visitor.', 'sahdev-chat' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Show', 'sahdev-chat' ); ?></th>
					<td>
						<fieldset>
							<label><input type="checkbox" name="sahdev_chat[enabled]" value="1" <?php checked( $settings['enabled'] ); ?>> <?php esc_html_e( 'Show the chat bubble', 'sahdev-chat' ); ?></label><br>
							<label><input type="checkbox" name="sahdev_chat[hide_admins]" value="1" <?php checked( $settings['hide_admins'] ); ?>> <?php esc_html_e( 'Hide it from signed-in administrators', 'sahdev-chat' ); ?></label>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Where', 'sahdev-chat' ); ?></th>
					<td>
						<fieldset>
							<label><input type="radio" name="sahdev_chat[where]" value="all" <?php checked( 'all', $settings['where'] ); ?>> <?php esc_html_e( 'On every page', 'sahdev-chat' ); ?></label><br>
							<label><input type="radio" name="sahdev_chat[where]" value="exclude" <?php checked( 'exclude', $settings['where'] ); ?>> <?php esc_html_e( 'On every page except these:', 'sahdev-chat' ); ?></label>
						</fieldset>
						<p>
							<label class="screen-reader-text" for="sahdev-chat-paths"><?php esc_html_e( 'Pages without the bubble', 'sahdev-chat' ); ?></label>
							<textarea id="sahdev-chat-paths" name="sahdev_chat[paths]" rows="4" class="large-text code" placeholder="/checkout" aria-describedby="sahdev-chat-paths-help"><?php echo esc_textarea( $settings['paths'] ); ?></textarea>
						</p>
						<p class="description" id="sahdev-chat-paths-help"><?php esc_html_e( 'One path per line, as in your browser’s address bar. /checkout hides the bubble on /checkout and every page under it.', 'sahdev-chat' ); ?></p>
					</td>
				</tr>
			</table>

			<?php $connect = sahdev_chat_connect_settings(); ?>
			<h2><?php esc_html_e( 'Store data', 'sahdev-chat' ); ?></h2>
			<p><?php esc_html_e( 'Lets the chat answer from your store, such as an order’s status. Sahdev Chat calls this website with a signed request: your database never opens to the internet, the chat can only read, and only SELECTs that Sahdev Chat checks run.', 'sahdev-chat' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Bridge address', 'sahdev-chat' ); ?></th>
					<td>
						<code id="sahdev-chat-bridge-url"><?php echo esc_html( sahdev_chat_bridge_url() ); ?></code>
						<p class="description"><?php esc_html_e( 'In Sahdev Chat, open Databases › New database, choose “Bridge file”, and paste this address. Sahdev Chat then shows a bridge secret once: paste it below.', 'sahdev-chat' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="sahdev-chat-bridge-secret"><?php esc_html_e( 'Bridge secret', 'sahdev-chat' ); ?></label></th>
					<td>
						<input type="password" id="sahdev-chat-bridge-secret" name="sahdev_chat_connect[bridge_secret]" value="" class="regular-text code" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( '' !== $connect['bridge_secret'] ? __( 'Saved. Paste a new one to change it.', 'sahdev-chat' ) : '' ); ?>">
						<?php if ( '' !== $connect['bridge_secret'] ) : ?>
							<label><input type="checkbox" name="sahdev_chat_connect[remove_bridge_secret]" value="1"> <?php esc_html_e( 'Remove (the bridge stops answering)', 'sahdev-chat' ); ?></label>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Database login', 'sahdev-chat' ); ?></th>
					<td>
						<fieldset>
							<label><input type="radio" name="sahdev_chat_connect[db]" value="wordpress" <?php checked( 'wordpress', $connect['db'] ); ?>> <?php esc_html_e( 'WordPress’s own, limited to the WooCommerce order tables', 'sahdev-chat' ); ?></label><br>
							<label><input type="radio" name="sahdev_chat_connect[db]" value="own" <?php checked( 'own', $connect['db'] ); ?>> <?php esc_html_e( 'A separate MySQL user that can only SELECT (any table you allow it)', 'sahdev-chat' ); ?></label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'With WordPress’s own login the bridge reads only orders, their items and their details; other tables, such as users and settings, are refused. For other data, create a MySQL user with SELECT only in your hosting panel and fill it in here.', 'sahdev-chat' ); ?></p>
						<?php // Shown only while "A separate MySQL user" is chosen (admin.css, with :has; older browsers show it always). ?>
						<div id="sahdev-chat-own">
							<label for="sahdev-chat-db-host"><?php esc_html_e( 'Host', 'sahdev-chat' ); ?></label>
							<input type="text" id="sahdev-chat-db-host" name="sahdev_chat_connect[db_host]" value="<?php echo esc_attr( $connect['db_host'] ); ?>" class="regular-text code">
							<label for="sahdev-chat-db-port"><?php esc_html_e( 'Port', 'sahdev-chat' ); ?></label>
							<input type="number" id="sahdev-chat-db-port" name="sahdev_chat_connect[db_port]" value="<?php echo esc_attr( (string) $connect['db_port'] ); ?>" class="small-text" min="1" max="65535">
							<label for="sahdev-chat-db-name"><?php esc_html_e( 'Database', 'sahdev-chat' ); ?></label>
							<input type="text" id="sahdev-chat-db-name" name="sahdev_chat_connect[db_name]" value="<?php echo esc_attr( $connect['db_name'] ); ?>" class="regular-text code">
							<label for="sahdev-chat-db-user"><?php esc_html_e( 'User (SELECT only)', 'sahdev-chat' ); ?></label>
							<input type="text" id="sahdev-chat-db-user" name="sahdev_chat_connect[db_user]" value="<?php echo esc_attr( $connect['db_user'] ); ?>" class="regular-text code" autocomplete="off">
							<label for="sahdev-chat-db-pass"><?php esc_html_e( 'Password', 'sahdev-chat' ); ?></label>
							<input type="password" id="sahdev-chat-db-pass" name="sahdev_chat_connect[db_pass]" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $connect['db_pass'] ? __( 'Saved', 'sahdev-chat' ) : '' ); ?>">
						</div>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Signed-in customers', 'sahdev-chat' ); ?></h2>
			<p><?php esc_html_e( 'When a customer is signed in here, the bubble tells Sahdev Chat who they are, signed so it cannot be faked. The chat can then answer about their own orders without asking them to prove who they are.', 'sahdev-chat' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="sahdev-chat-identity-secret"><?php esc_html_e( 'Sign-in secret', 'sahdev-chat' ); ?></label></th>
					<td>
						<input type="password" id="sahdev-chat-identity-secret" name="sahdev_chat_connect[identity_secret]" value="" class="regular-text code" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( '' !== $connect['identity_secret'] ? __( 'Saved. Paste a new one to change it.', 'sahdev-chat' ) : '' ); ?>">
						<?php if ( '' !== $connect['identity_secret'] ) : ?>
							<label><input type="checkbox" name="sahdev_chat_connect[remove_identity_secret]" value="1"> <?php esc_html_e( 'Remove', 'sahdev-chat' ); ?></label>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'In Sahdev Chat, open Chat bubbles, open this bubble’s menu › Make sign-in secret (or Replace sign-in secret), and paste it here.', 'sahdev-chat' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>

		<h2><?php esc_html_e( 'Check your key', 'sahdev-chat' ); ?></h2>
		<p><?php esc_html_e( 'Asks Sahdev Chat whether the saved key works and whether this website is one of the bubble’s websites.', 'sahdev-chat' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="sahdev_chat_check">
			<?php wp_nonce_field( 'sahdev_chat_check' ); ?>
			<?php submit_button( __( 'Check', 'sahdev-chat' ), 'secondary', 'submit', false ); ?>
		</form>
	</div>
	<?php
}
