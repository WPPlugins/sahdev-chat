<?php
/**
 * The plugin as Sahdev Chat's connector on this site:
 * - The bridge: Sahdev Chat reads store data (such as an order's status) through a signed address on this site,
 *   so the database never has to open to the internet. The bridge (bridge.php) speaks the same protocol as Sahdev's
 *   standalone bridge file, on WordPress's own database class.
 * - Signed-in customers: the bubble learns who is signed in here, signed with the bubble's sign-in secret, so
 *   the chat can answer about their own orders without asking them to prove who they are.
 *
 * @package SahdevChat
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/bridge.php';

/**
 * The WooCommerce tables the bridge may read with WordPress's own database login (the WooCommerce pack's tables).
 * Older stores keep their orders in posts and postmeta: of those two it reads only the orders' own rows
 * (sahdev_chat_bridge_order_rows).
 */
const SAHDEV_CHAT_WP_TABLES = array( 'posts', 'postmeta', 'wc_orders', 'wc_orders_meta', 'wc_order_addresses', 'woocommerce_order_items', 'woocommerce_order_itemmeta' );

/**
 * The saved connector settings. Kept apart from the bubble's settings, and not loaded on every page.
 *
 * @return array{bridge_secret: string, identity_secret: string, db: string, db_host: string, db_port: int, db_name: string, db_user: string, db_pass: string}
 */
function sahdev_chat_connect_settings() {
	$saved = get_option( 'sahdev_chat_connect', array() );

	return wp_parse_args(
		is_array( $saved ) ? $saved : array(),
		array(
			'bridge_secret'   => '',
			'identity_secret' => '',
			'db'              => 'wordpress',
			'db_host'         => 'localhost',
			'db_port'         => 3306,
			'db_name'         => '',
			'db_user'         => '',
			'db_pass'         => '',
		)
	);
}

/** The address Sahdev Chat calls: paste it into Sahdev Chat › Databases. */
function sahdev_chat_bridge_url() {
	return rest_url( 'sahdev/v1/bridge' );
}

/**
 * The bridge's database login. "wordpress": WordPress's own (DB_HOST as WordPress reads it: host, host:port or
 * host:/socket). "own": a separate MySQL user, which should only be able to SELECT.
 *
 * @param array $settings sahdev_chat_connect_settings().
 * @return array
 */
function sahdev_chat_bridge_config( array $settings ) {
	if ( 'wordpress' === $settings['db'] ) {
		return array(
			'secret'  => $settings['bridge_secret'],
			'db_host' => DB_HOST,
			'db_name' => DB_NAME,
			'db_user' => DB_USER,
			'db_pass' => DB_PASSWORD,
		);
	}

	return array(
		'secret'  => $settings['bridge_secret'],
		'db_host' => $settings['db_host'] . ':' . (int) $settings['db_port'],
		'db_name' => $settings['db_name'],
		'db_user' => $settings['db_user'],
		'db_pass' => $settings['db_pass'],
	);
}

/**
 * The WooCommerce tables that exist, with this site's prefix: all the bridge may read with WordPress's own login.
 *
 * @param array<int, string> $all Every table and view in the database.
 * @param string             $prefix The table prefix ($wpdb->prefix).
 * @return array<int, string>
 */
function sahdev_chat_bridge_allowed( array $all, $prefix ) {
	$want = array();
	foreach ( SAHDEV_CHAT_WP_TABLES as $table ) {
		$want[] = strtolower( $prefix . $table );
	}

	return array_values( array_intersect( array_map( 'strtolower', $all ), $want ) );
}

/**
 * What the bridge reads in place of posts and postmeta with WordPress's own login: only the rows of WooCommerce orders
 * and refunds. Pages, posts, drafts, private content and other plugins' data stay out of reach.
 *
 * @param string $prefix The table prefix ($wpdb->prefix).
 * @return array<string, string> Lowercase table name => the SELECT that stands in for it.
 */
function sahdev_chat_bridge_order_rows( $prefix ) {
	$posts  = sahdev_chat_bridge_quote( $prefix . 'posts' );
	$meta   = sahdev_chat_bridge_quote( $prefix . 'postmeta' );
	$orders = "sahdev_o.post_type IN ('shop_order', 'shop_order_refund')";

	return array(
		strtolower( $prefix . 'posts' )    => "SELECT sahdev_o.* FROM $posts sahdev_o WHERE $orders",
		strtolower( $prefix . 'postmeta' ) => "SELECT sahdev_m.* FROM $meta sahdev_m JOIN $posts sahdev_o ON sahdev_o.ID = sahdev_m.post_id WHERE $orders",
	);
}

/**
 * Why a SELECT may not run with WordPress's own login, or null. It may name only the allowed tables: any word in it
 * that is another table of this database, or another database, refuses it. Quoted strings are data and are skipped.
 * The read-only session and the bridge's own SQL check (sahdev_chat_bridge_sql_problem) still apply on top.
 *
 * @param string             $sql     The SELECT.
 * @param array<int, string> $allowed Lowercase allowed table names.
 * @param array<int, string> $tables  Every table and view in this database.
 * @param array<int, string> $schemas Every other database this login can see.
 * @return string|null
 */
function sahdev_chat_bridge_tables_problem( $sql, array $allowed, array $tables, array $schemas ) {
	$closed  = array_diff( array_map( 'strtolower', $tables ), $allowed );
	$schemas = array_map( 'strtolower', $schemas );
	foreach ( sahdev_chat_bridge_words( (string) $sql ) as $word ) {
		if ( in_array( $word['name'], $closed, true ) ) {
			return 'table';
		}
		if ( in_array( $word['name'], $schemas, true ) ) {
			return 'database';
		}
	}

	return null;
}

/**
 * Every table of this database and every other database the login can see.
 *
 * @param object $db The bridge's connection.
 * @return array{0: array<int, string>, 1: array<int, string>}
 */
function sahdev_chat_bridge_names( $db ) {
	$tables  = sahdev_chat_bridge_rows( $db, 'SELECT TABLE_NAME AS n FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()' );
	$schemas = sahdev_chat_bridge_rows( $db, "SELECT SCHEMA_NAME AS n FROM information_schema.SCHEMATA WHERE SCHEMA_NAME <> DATABASE() AND SCHEMA_NAME NOT IN ('information_schema', 'mysql', 'performance_schema', 'sys')" );

	return array( array_map( 'strval', array_column( $tables, 'n' ) ), array_map( 'strval', array_column( $schemas, 'n' ) ) );
}

/**
 * One bridge request: [HTTP status, payload]. With WordPress's own login the bridge is limited to the WooCommerce
 * tables: a query or a table read that names any other table is refused before it runs, posts and postmeta give only
 * their order rows, the table list shows only those tables, and the ping says so (Sahdev Chat then accepts a login that
 * could do more than read).
 *
 * @param array    $settings sahdev_chat_connect_settings().
 * @param string   $path     The request's path, as signed.
 * @param array    $headers  timestamp, nonce, signature.
 * @param string   $body     The JSON body.
 * @param string   $prefix   The table prefix.
 * @param callable $connect  Opens the database (a test passes its own).
 * @return array{0: int, 1: array|null}
 */
function sahdev_chat_bridge_handle( array $settings, $path, array $headers, $body, $prefix, callable $connect ) {
	$limited = 'wordpress' === $settings['db'];
	$allowed = array();
	$request = json_decode( (string) $body, true );
	$guarded = function ( $config ) use ( $connect, $limited, $request, $prefix, &$allowed ) {
		$db = $connect( $config );
		if ( ! $limited ) {
			return $db;
		}
		list( $tables, $schemas ) = sahdev_chat_bridge_names( $db );
		$allowed                  = sahdev_chat_bridge_allowed( $tables, $prefix );
		$action                   = is_array( $request ) && isset( $request['action'] ) ? $request['action'] : '';
		if ( 'query' === $action && sahdev_chat_bridge_tables_problem( isset( $request['sql'] ) && is_string( $request['sql'] ) ? $request['sql'] : '', $allowed, $tables, $schemas ) !== null ) {
			throw new Sahdev_Chat_Bridge_Refusal( 'wp_tables', 422 );
		}
		if ( 'learn' === $action && isset( $request['tables'] ) && ( ! is_array( $request['tables'] ) || array_diff( array_map( 'strtolower', array_filter( $request['tables'], 'is_string' ) ), $allowed ) ) ) {
			throw new Sahdev_Chat_Bridge_Refusal( 'wp_tables', 422 );
		}

		return $db;
	};

	$config = sahdev_chat_bridge_config( $settings );
	if ( $limited ) {
		$config['only'] = sahdev_chat_bridge_order_rows( $prefix );
	}
	list( $status, $payload ) = sahdev_chat_bridge_serve( $config, 'POST', $path, $headers, $body, time(), $guarded );

	if ( $limited && is_array( $payload ) && ! empty( $payload['ok'] ) ) {
		if ( isset( $payload['extra'] ) ) {
			$payload['limited'] = array(
				'by'     => 'wordpress',
				'tables' => $allowed,
			);
		}
		if ( isset( $payload['tables'] ) && ! isset( $request['tables'] ) ) {
			$payload['tables'] = array_values(
				array_filter(
					$payload['tables'],
					function ( $t ) use ( $allowed ) {
						return in_array( strtolower( $t['name'] ), $allowed, true );
					}
				)
			);
		}
	}

	return array( $status, $payload );
}

/**
 * The REST route: POST /wp-json/sahdev/v1/bridge. Open to anyone: the request's signature is the check.
 */
function sahdev_chat_rest_routes() {
	register_rest_route(
		'sahdev/v1',
		'/bridge',
		array(
			'methods'             => 'POST',
			'callback'            => 'sahdev_chat_bridge_rest',
			'permission_callback' => '__return_true', // Signed with the bridge secret, checked in sahdev_chat_bridge_serve.
		)
	);
}
add_action( 'rest_api_init', 'sahdev_chat_rest_routes' );

/**
 * Answers Sahdev Chat's signed call.
 *
 * @param WP_REST_Request $request The request.
 * @return WP_REST_Response
 */
function sahdev_chat_bridge_rest( $request ) {
	global $wpdb;
	// The path Sahdev Chat signed: the address's own path, also when it is /?rest_route=... (then "/").
	$path    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '/';
	$headers = array(
		'timestamp' => (string) $request->get_header( 'x_sahdev_timestamp' ),
		'nonce'     => (string) $request->get_header( 'x_sahdev_nonce' ),
		'signature' => (string) $request->get_header( 'x_sahdev_signature' ),
	);
	$body    = substr( (string) $request->get_body(), 0, 100000 );

	list( $status, $payload ) = sahdev_chat_bridge_handle( sahdev_chat_connect_settings(), '' === $path ? '/' : $path, $headers, $body, $wpdb->prefix, 'sahdev_chat_bridge_connect' );

	$response = new WP_REST_Response( $payload, $status );
	$response->header( 'Cache-Control', 'no-store' );
	$response->header( 'X-Robots-Tag', 'noindex' );

	return $response;
}

/**
 * The signed-in visitor, as Sahdev Chat checks it: HMAC-SHA256 of "user|email|exp" with the bubble's sign-in secret.
 *
 * @param string $user   The WordPress user ID.
 * @param string $email  Their email address.
 * @param int    $exp    When it stops counting (Unix time, at most 24 hours ahead).
 * @param string $secret The bubble's sign-in secret.
 * @return array{user: string, email: string, exp: int, sig: string}
 */
function sahdev_chat_sign_identity( $user, $email, $exp, $secret ) {
	return array(
		'user'  => (string) $user,
		'email' => (string) $email,
		'exp'   => (int) $exp,
		'sig'   => hash_hmac( 'sha256', $user . '|' . $email . '|' . (int) $exp, (string) $secret ),
	);
}

/**
 * admin-ajax.php?action=sahdev_chat_identity, for signed-in users only. Fetched by the page, never written into it,
 * so a page cache can never hand one customer's identity to another visitor.
 */
function sahdev_chat_identity_ajax() {
	nocache_headers();
	$secret = sahdev_chat_connect_settings()['identity_secret'];
	$user   = wp_get_current_user();
	if ( '' === $secret || ! $user->exists() ) {
		wp_send_json( array( 'identity' => null ) );
	}
	wp_send_json( array( 'identity' => sahdev_chat_sign_identity( (string) $user->ID, (string) $user->user_email, time() + HOUR_IN_SECONDS, $secret ) ) );
}
add_action( 'wp_ajax_sahdev_chat_identity', 'sahdev_chat_identity_ajax' );

/**
 * On pages for a signed-in user: asks for their signed identity and hands it to the bubble, whichever loads first.
 */
function sahdev_chat_identity_script() {
	if ( ! wp_script_is( 'sahdev-chat', 'enqueued' ) || ! is_user_logged_in() || '' === sahdev_chat_connect_settings()['identity_secret'] ) {
		return;
	}
	$url = wp_json_encode( admin_url( 'admin-ajax.php?action=sahdev_chat_identity' ) );
	wp_add_inline_script(
		'sahdev-chat',
		'(function(w){w.SahdevChat=w.SahdevChat||{identity:null,identify:function(i){this.identity=i;}};'
		. 'if(!w.fetch)return;fetch(' . $url . ',{credentials:"same-origin"}).then(function(r){return r.ok?r.json():null;})'
		. '.then(function(d){if(d&&d.identity)w.SahdevChat.identify(d.identity);}).catch(function(){});})(window);',
		'before'
	);
}
add_action( 'wp_enqueue_scripts', 'sahdev_chat_identity_script', 20 );
