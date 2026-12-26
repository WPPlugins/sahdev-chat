<?php
/**
 * The bridge inside WordPress: Sahdev Chat reads store data through a signed address on this site. It speaks the
 * same protocol as Sahdev's standalone bridge file (resources/chat-bridge/sahdev-bridge.php in Sahdev Cloud), built
 * on WordPress itself: its own read-only wpdb connection (WordPress's $wpdb is never changed) and transients for
 * the used nonces. The SQL check and the sample masking are copies of the bridge file's; Sahdev's tests run both
 * copies over the same cases.
 *
 * @package SahdevChat
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SAHDEV_CHAT_BRIDGE_VERSION  = '1';
const SAHDEV_CHAT_BRIDGE_MAX_ROWS = 50;
const SAHDEV_CHAT_BRIDGE_TIMEOUT  = 5;

/** A refusal with a short code for Sahdev Chat, never the server's own text. */
class Sahdev_Chat_Bridge_Refusal extends Exception {}

if ( class_exists( 'wpdb' ) ) {
	/**
	 * The bridge's own database connection. Quiet: a wrong login or database becomes a refusal code, never
	 * WordPress's "Error establishing a database connection" page.
	 */
	class Sahdev_Chat_Bridge_Db extends wpdb {

		/**
		 * Keeps the login; open() connects. (wpdb's own constructor would stop the request on a wrong login.)
		 *
		 * @param string $user MySQL user.
		 * @param string $pass Its password.
		 * @param string $name Database name.
		 * @param string $host Host, as in DB_HOST (host, host:port, host:/socket).
		 */
		public function __construct( $user, $pass, $name, $host ) {
			$this->dbuser     = $user;
			$this->dbpassword = $pass;
			$this->dbname     = $name;
			$this->dbhost     = $host;
			$this->hide_errors();
			$this->suppress_errors( true );
		}

		/**
		 * Connects and opens the database: 'login' or 'database' when it cannot, null when ready.
		 *
		 * @return string|null
		 */
		public function open() {
			if ( ! $this->db_connect( false ) ) {
				return 'login';
			}

			return $this->ready ? null : 'database';
		}

		/**
		 * Never ends the request when the server goes away: the bridge answers with a refusal instead.
		 *
		 * @param bool $allow_bail Ignored.
		 * @return bool
		 */
		public function check_connection( $allow_bail = true ) {
			return parent::check_connection( false );
		}

		/** The last MySQL error number, or 0. */
		public function error_code() {
			return is_object( $this->dbh ) && isset( $this->dbh->errno ) ? (int) $this->dbh->errno : 0;
		}
	}
}

/**
 * Opens the read-only session: one statement per call (wpdb never runs several), read-only, a time limit.
 *
 * @param array $config The login: db_user, db_pass, db_name, db_host.
 * @return Sahdev_Chat_Bridge_Db
 * @throws Sahdev_Chat_Bridge_Refusal When it cannot.
 */
function sahdev_chat_bridge_connect( array $config ) {
	$db      = new Sahdev_Chat_Bridge_Db( (string) $config['db_user'], (string) $config['db_pass'], (string) $config['db_name'], (string) $config['db_host'] );
	$problem = $db->open();
	if ( null !== $problem ) {
		throw new Sahdev_Chat_Bridge_Refusal( esc_html( $problem ), 502 );
	}
	sahdev_chat_bridge_run( $db, 'SET SESSION TRANSACTION READ ONLY' );
	sahdev_chat_bridge_run( $db, "SET SESSION sql_mode = ''" ); // Quotes and backslashes mean what the SQL checks below take them for.
	if ( false === $db->query( 'SET SESSION max_execution_time = ' . ( SAHDEV_CHAT_BRIDGE_TIMEOUT * 1000 ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the bridge's own session setting.
		sahdev_chat_bridge_run( $db, 'SET SESSION max_statement_time = ' . SAHDEV_CHAT_BRIDGE_TIMEOUT ); // MariaDB.
	}

	return $db;
}

/**
 * Runs SQL the bridge wrote or checked, and returns its rows; a MySQL error becomes a refusal code.
 *
 * @param object $db  The bridge's connection.
 * @param string $sql The statement, already checked and bound.
 * @return array<int, array<string, mixed>>
 * @throws Sahdev_Chat_Bridge_Refusal On a MySQL error.
 */
function sahdev_chat_bridge_rows( $db, $sql ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- a single SELECT on the bridge's own read-only connection, checked by sahdev_chat_bridge_sql_problem() and bound with $db->prepare() (sahdev_chat_bridge_bind); results are live data and must not be cached.
	$rows = $db->get_results( $sql, ARRAY_A );
	if ( '' !== (string) $db->last_error ) {
		throw new Sahdev_Chat_Bridge_Refusal( esc_html( sahdev_chat_bridge_error( $db->error_code() ) ), 502 );
	}

	return is_array( $rows ) ? $rows : array();
}

/**
 * Runs a session setting; a MySQL error becomes a refusal code.
 *
 * @param object $db  The bridge's connection.
 * @param string $sql The statement.
 * @throws Sahdev_Chat_Bridge_Refusal On a MySQL error.
 */
function sahdev_chat_bridge_run( $db, $sql ) {
	if ( false === $db->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- fixed session settings on the bridge's own connection.
		throw new Sahdev_Chat_Bridge_Refusal( esc_html( sahdev_chat_bridge_error( $db->error_code() ) ), 502 );
	}
}

/**
 * A MySQL error number as a short code, without the server's text (as the bridge file's sahdev_bridge_pdo_code).
 *
 * @param int $code The MySQL error number.
 * @return string
 */
function sahdev_chat_bridge_error( $code ) {
	if ( 1045 === $code ) {
		return 'login';
	}
	if ( 1044 === $code || 1049 === $code ) {
		return 'database';
	}
	if ( in_array( $code, array( 2002, 2003, 2005, 2006 ), true ) ) {
		return 'unreachable';
	}
	if ( in_array( $code, array( 1969, 3024 ), true ) ) {
		return 'timeout';
	}

	return 'failed';
}

/**
 * One request: [HTTP status, JSON payload or null]. $connect opens the database (a test passes its own).
 *
 * @param array    $config  secret, and the login for $connect.
 * @param string   $method  The HTTP method.
 * @param string   $path    The request's path, as signed.
 * @param array    $headers timestamp, nonce, signature.
 * @param string   $body    The JSON body.
 * @param int      $now     The time.
 * @param callable $connect Opens the database.
 * @return array{0: int, 1: array|null}
 */
function sahdev_chat_bridge_serve( array $config, $method, $path, array $headers, $body, $now, callable $connect ) {
	if ( 'POST' !== $method ) {
		return array( 404, null );
	}
	$secret = isset( $config['secret'] ) ? (string) $config['secret'] : '';
	if ( strlen( $secret ) < 32 ) {
		return array( 503, array( 'ok' => false, 'error' => 'disabled' ) );
	}
	$problem = sahdev_chat_bridge_verify( $secret, (string) $path, $headers, (string) $body, (int) $now );
	if ( null !== $problem ) {
		return array( 401, array( 'ok' => false, 'error' => $problem ) );
	}
	$request = json_decode( (string) $body, true );
	$action  = is_array( $request ) && isset( $request['action'] ) && is_string( $request['action'] ) ? $request['action'] : '';
	if ( ! in_array( $action, array( 'ping', 'learn', 'query' ), true ) ) {
		return array( 400, array( 'ok' => false, 'error' => 'bad_request' ) );
	}

	$only = isset( $config['only'] ) ? $config['only'] : array();
	try {
		$db = $connect( $config );
		if ( 'ping' === $action ) {
			$version = sahdev_chat_bridge_rows( $db, 'SELECT VERSION() AS v' );

			return array(
				200,
				array(
					'ok'     => true,
					'bridge' => SAHDEV_CHAT_BRIDGE_VERSION,
					'php'    => PHP_VERSION,
					'mysql'  => isset( $version[0]['v'] ) ? (string) $version[0]['v'] : '',
					'extra'  => sahdev_chat_bridge_grants( $db ),
				),
			);
		}
		if ( 'learn' === $action ) {
			return array( 200, array( 'ok' => true ) + sahdev_chat_bridge_learn( $db, $request, $only ) );
		}

		return array(
			200,
			array(
				'ok'   => true,
				'rows' => sahdev_chat_bridge_query( $db, $request, $only ),
			),
		);
	} catch ( Sahdev_Chat_Bridge_Refusal $e ) {
		return array( $e->getCode() ? $e->getCode() : 422, array( 'ok' => false, 'error' => $e->getMessage() ) );
	} catch ( Throwable $e ) {
		return array( 500, array( 'ok' => false, 'error' => 'failed' ) );
	}
}

/**
 * Null when the request is signed with the secret, fresh, and not seen before; else why not.
 *
 * @param string $secret  The bridge secret.
 * @param string $path    The request's path.
 * @param array  $headers timestamp, nonce, signature.
 * @param string $body    The body.
 * @param int    $now     The time.
 * @return string|null
 */
function sahdev_chat_bridge_verify( $secret, $path, array $headers, $body, $now ) {
	$ts        = isset( $headers['timestamp'] ) ? (string) $headers['timestamp'] : '';
	$nonce     = isset( $headers['nonce'] ) ? (string) $headers['nonce'] : '';
	$signature = strtolower( isset( $headers['signature'] ) ? (string) $headers['signature'] : '' );
	if ( ! preg_match( '/^\d{1,12}$/', $ts ) || ! preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $nonce ) || ! preg_match( '/^[0-9a-f]{64}$/', $signature ) ) {
		return 'signature';
	}
	// The same canonical string as Sahdev's connector calls: METHOD|/path|timestamp|nonce|sha256(body).
	$expected = hash_hmac( 'sha256', implode( '|', array( 'POST', $path, $ts, $nonce, hash( 'sha256', $body ) ) ), $secret );
	if ( ! hash_equals( $expected, $signature ) ) {
		return 'signature';
	}
	if ( abs( $now - (int) $ts ) > 300 ) {
		return 'expired';
	}
	// Each nonce once, for 10 minutes (twice the clock window).
	// shortcut: get then set is not atomic; two copies of one signed request in the same instant could both run. Both only read; move to an INSERT IGNORE table if a write action is ever added.
	$key = 'sahdev_chat_nonce_' . md5( $nonce );
	if ( false !== get_transient( $key ) ) {
		return 'replay';
	}
	set_transient( $key, 1, 600 );

	return null;
}

/**
 * What the user may do besides reading: an empty list when it can only read.
 * Copy of the rules in Sahdev Cloud's ChatDatabase::grantsProblem() and the bridge file's sahdev_bridge_grants().
 *
 * @param object $db The bridge's connection.
 * @return array<int, string>
 */
function sahdev_chat_bridge_grants( $db ) {
	$read  = array( 'SELECT', 'SHOW VIEW', 'USAGE' );
	$extra = array();
	foreach ( sahdev_chat_bridge_rows( $db, 'SHOW GRANTS FOR CURRENT_USER()' ) as $row ) {
		if ( ! preg_match( '/^GRANT\s+(.+?)\s+ON\s+/i', (string) reset( $row ), $m ) ) {
			$extra[] = 'roles or proxy rights';
			continue;
		}
		foreach ( array_map( 'trim', explode( ',', (string) preg_replace( '/\(.*?\)/', '', $m[1] ) ) ) as $privilege ) {
			if ( ! in_array( strtoupper( $privilege ), $read, true ) ) {
				$extra[] = strtoupper( $privilege );
			}
		}
	}

	return array_values( array_unique( $extra ) );
}

/**
 * Why the SQL may not run, or null. $params: the binding names.
 * Copy of the bridge file's sahdev_bridge_sql_problem() and Sahdev Cloud's SqlGuard::problem(): change all together.
 *
 * @param string $sql    The SELECT.
 * @param array  $params The binding names.
 * @return string|null
 */
function sahdev_chat_bridge_sql_problem( $sql, array $params ) {
	$deny    = 'INTO|OUTFILE|DUMPFILE|LOAD_FILE|LOAD|SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK|LOCK|UNLOCK|FOR\s+UPDATE|FOR\s+SHARE'
		. '|INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|RENAME|GRANT|REVOKE|TRUNCATE|CALL|HANDLER|PREPARE|EXECUTE|DEALLOCATE|DO|SET|KILL|SHUTDOWN';
	$schemas = 'information_schema|mysql|performance_schema|sys';

	$sql = rtrim( trim( (string) $sql ), "; \t\n\r" );
	if ( '' === $sql ) {
		return 'empty';
	}
	if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $sql ) : strlen( $sql ) ) > 4000 ) {
		return 'too_long';
	}
	// Words inside quoted strings are data, not SQL: blank them before looking for keywords.
	$bare = (string) preg_replace_callback(
		'/`(?:[^`]|``)*`|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"/s',
		function ( $m ) {
			return '`' === $m[0][0] ? $m[0] : "''";
		},
		$sql
	);
	if ( preg_match( '/--|#|\/\*/', $bare ) ) {
		return 'comments';
	}
	if ( false !== strpos( $bare, ';' ) ) {
		return 'several';
	}
	if ( ! preg_match( '/^\s*(SELECT|WITH)\b/i', $bare ) ) {
		return 'not_select';
	}
	if ( preg_match( '/\b(' . $deny . ')\b/i', $bare ) ) {
		return 'writes';
	}
	if ( preg_match( '/`?\b(' . $schemas . ')`?\s*\./i', $bare ) ) {
		return 'system_schema';
	}
	if ( preg_match( '/@@|@\w/', $bare ) ) {
		return 'variables';
	}
	preg_match_all( '/(?<!:):([a-z_][a-z0-9_]*)/i', $bare, $m );
	$used = array_unique( $m[1] );
	if ( array_diff( $used, $params ) || array_diff( $params, $used ) ) {
		return 'params';
	}

	return null;
}

/**
 * The checked SQL with its :name bindings filled in by $db->prepare() (numbers as %d, text as %s). Quoted strings
 * and `names` are left alone; every literal % is doubled for prepare().
 *
 * @param object $db       The bridge's connection.
 * @param string $sql      The checked SELECT.
 * @param array  $bindings name => value.
 * @return string
 */
function sahdev_chat_bridge_bind( $db, $sql, array $bindings ) {
	if ( ! $bindings ) {
		return $sql;
	}
	$args = array();
	$sql  = (string) preg_replace_callback(
		'/`(?:[^`]|``)*`|\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|(?<!:):([a-z_][a-z0-9_]*)|%/is',
		function ( $m ) use ( $bindings, &$args ) {
			if ( empty( $m[1] ) ) {
				return str_replace( '%', '%%', $m[0] );
			}
			$args[] = $bindings[ $m[1] ];

			return is_int( $bindings[ $m[1] ] ) ? '%d' : '%s';
		},
		$sql
	);

	return $db->prepare( $sql, ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- this is the prepare call; the SQL passed sahdev_chat_bridge_sql_problem().
}

/**
 * The words of a SELECT, `quoted` or bare. Names and strings are read in one pass, so a quote inside a `name` cannot
 * hide the SQL after it. Strings are data and are left out.
 *
 * @param string $sql The SELECT.
 * @return array<int, array{name: string, text: string, at: int}> The lowercase name, as written, and where it starts.
 * @throws Sahdev_Chat_Bridge_Refusal When PHP cannot read it.
 */
function sahdev_chat_bridge_words( $sql ) {
	if ( false === preg_match_all( '/`((?:[^`]|``)++)`|\'(?:[^\'\\\\]|\\\\.)*+\'|"(?:[^"\\\\]|\\\\.)*+"|([A-Za-z0-9_$]+)/s', $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
		throw new Sahdev_Chat_Bridge_Refusal( 'refused', 422 );
	}
	$words = array();
	foreach ( $matches as $m ) {
		if ( isset( $m[1] ) ) {
			$words[] = array(
				'name' => strtolower( isset( $m[2] ) ? $m[2][0] : str_replace( '``', '`', $m[1][0] ) ),
				'text' => $m[0][0],
				'at'   => $m[0][1],
			);
		}
	}

	return $words;
}

/**
 * The SELECT with each table in $only replaced by the rows it may give: `wp_posts` o becomes (SELECT ...) o.
 * A name before a dot (wp_posts.ID) says which table a column is from and stays. Every other use is replaced, wherever
 * it stands, so SQL this does not expect becomes a syntax error, never a read of the whole table.
 *
 * @param string                $sql  The checked SELECT.
 * @param array<string, string> $only Lowercase table name => the SELECT that stands in for it.
 * @return string
 */
function sahdev_chat_bridge_only( $sql, array $only ) {
	$clause = 'WHERE|ON|USING|JOIN|INNER|LEFT|RIGHT|CROSS|NATURAL|STRAIGHT_JOIN|GROUP|HAVING|ORDER|LIMIT|UNION|EXCEPT|INTERSECT|WINDOW';
	$out    = '';
	$at     = 0;
	foreach ( sahdev_chat_bridge_words( $sql ) as $word ) {
		$end   = $word['at'] + strlen( $word['text'] );
		$after = (string) substr( $sql, $end );
		if ( ! isset( $only[ $word['name'] ] ) || preg_match( '/^\s*\./', $after ) ) {
			continue;
		}
		// Without an alias of its own the table's name becomes the alias, so wp_posts.ID still works.
		$alias = preg_match( '/^\s*(?!(?:' . $clause . ')\b)[`A-Za-z_]/i', $after ) ? '' : ' AS ' . $word['text'];
		$out  .= substr( $sql, $at, $word['at'] - $at ) . '(' . $only[ $word['name'] ] . ')' . $alias;
		$at    = $end;
	}

	return $out . substr( $sql, $at );
}

/**
 * One checked SELECT with its bindings, wrapped so a LIMIT always applies.
 *
 * @param object $db      The bridge's connection.
 * @param array  $request sql, bindings, limit.
 * @param array  $only    Tables that give only some rows (sahdev_chat_bridge_only).
 * @return array<int, array<string, mixed>>
 * @throws Sahdev_Chat_Bridge_Refusal When the SQL may not run.
 */
function sahdev_chat_bridge_query( $db, array $request, array $only = array() ) {
	$sql      = isset( $request['sql'] ) && is_string( $request['sql'] ) ? $request['sql'] : '';
	$bindings = isset( $request['bindings'] ) && is_array( $request['bindings'] ) ? $request['bindings'] : array();
	foreach ( $bindings as $name => $value ) {
		if ( ! is_string( $name ) || ! ( is_string( $value ) || is_int( $value ) ) ) {
			throw new Sahdev_Chat_Bridge_Refusal( 'refused', 422 );
		}
	}
	if ( null !== sahdev_chat_bridge_sql_problem( $sql, array_keys( $bindings ) ) ) {
		throw new Sahdev_Chat_Bridge_Refusal( 'refused', 422 );
	}
	$limit = isset( $request['limit'] ) ? min( SAHDEV_CHAT_BRIDGE_MAX_ROWS, max( 1, (int) $request['limit'] ) ) : SAHDEV_CHAT_BRIDGE_MAX_ROWS;
	$bound = sahdev_chat_bridge_bind( $db, sahdev_chat_bridge_only( rtrim( trim( $sql ), "; \t\n\r" ), $only ), $bindings );

	return array_slice( sahdev_chat_bridge_rows( $db, 'SELECT * FROM (' . $bound . ') AS sahdev_q LIMIT ' . $limit ), 0, $limit );
}

/**
 * A fixed information_schema read. Without "tables": every table and its row count. With "tables" (up to 60
 * names): their columns, foreign keys and 3 masked sample values per column.
 *
 * @param object $db      The bridge's connection.
 * @param array  $request tables (optional).
 * @param array  $only    Tables that give only some rows (sahdev_chat_bridge_only).
 * @return array
 */
function sahdev_chat_bridge_learn( $db, array $request, array $only = array() ) {
	if ( ! isset( $request['tables'] ) || ! is_array( $request['tables'] ) ) {
		$tables = array();
		foreach ( sahdev_chat_bridge_rows( $db, "SELECT TABLE_NAME AS tname, TABLE_ROWS AS trows FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME LIMIT 5000" ) as $t ) {
			$tables[] = array(
				'name' => (string) $t['tname'],
				'rows' => (int) $t['trows'],
			);
		}

		return array( 'tables' => $tables );
	}
	$names    = array_slice( array_values( array_filter( $request['tables'], 'is_string' ) ), 0, 60 );
	$columns  = array();
	$by_table = array();
	$refs     = array();
	foreach ( sahdev_chat_bridge_rows( $db, 'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, COLUMN_TYPE AS ctype, COLUMN_KEY AS k, IS_NULLABLE AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION' ) as $col ) {
		if ( in_array( $col['t'], $names, true ) && count( isset( $by_table[ $col['t'] ] ) ? $by_table[ $col['t'] ] : array() ) < 80 ) {
			$columns[]                = array(
				't'     => (string) $col['t'],
				'c'     => (string) $col['c'],
				'ctype' => (string) $col['ctype'],
				'k'     => (string) $col['k'],
				'n'     => (string) $col['n'],
			);
			$by_table[ $col['t'] ][] = (string) $col['c'];
		}
	}
	foreach ( sahdev_chat_bridge_rows( $db, 'SELECT TABLE_NAME AS t, COLUMN_NAME AS c, REFERENCED_TABLE_NAME AS rt, REFERENCED_COLUMN_NAME AS rc FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL' ) as $r ) {
		if ( in_array( $r['t'], $names, true ) ) {
			$refs[] = array(
				't'  => (string) $r['t'],
				'c'  => (string) $r['c'],
				'rt' => (string) $r['rt'],
				'rc' => (string) $r['rc'],
			);
		}
	}
	$samples = array();
	foreach ( $by_table as $table => $cols ) {
		try {
			$rows = sahdev_chat_bridge_rows( $db, 'SELECT ' . implode( ', ', array_map( 'sahdev_chat_bridge_quote', $cols ) ) . ' FROM ' . sahdev_chat_bridge_only( sahdev_chat_bridge_quote( $table ), $only ) . ' LIMIT 3' );
		} catch ( Sahdev_Chat_Bridge_Refusal $e ) {
			$rows = array();
		}
		foreach ( $rows as $row ) {
			$masked = array();
			foreach ( $row as $col => $value ) {
				$masked[ $col ] = sahdev_chat_bridge_mask( (string) $col, $value );
			}
			$samples[] = array(
				't'   => (string) $table,
				'row' => $masked,
			);
		}
	}

	return array(
		'columns' => $columns,
		'refs'    => $refs,
		'samples' => $samples,
	);
}

/**
 * A MySQL name in backticks.
 *
 * @param string $name The name.
 * @return string
 */
function sahdev_chat_bridge_quote( $name ) {
	return '`' . str_replace( '`', '``', (string) $name ) . '`';
}

/**
 * A sample value safe to send: secret columns hidden, emails like a***@b***.com, digits but the last 2 hidden,
 * 40 characters at most. Copy of the bridge file's sahdev_bridge_mask() and Cloud's SchemaLearner::mask().
 *
 * @param string $column The column's name.
 * @param mixed  $value  Its value.
 * @return string|null
 */
function sahdev_chat_bridge_mask( $column, $value ) {
	if ( null === $value ) {
		return null;
	}
	if ( preg_match( '/pass|secret|token|hash|salt|(?<!meta_)key$|card|cvv|iban|ssn/i', $column ) ) {
		return '***';
	}
	$value = (string) $value;
	if ( ! preg_match( '//u', $value ) ) {
		return '(binary)';
	}
	$first = function ( $text ) {
		return preg_match( '/^./us', $text, $m ) ? $m[0] : '';
	};
	$value = preg_replace_callback(
		'/([^\s@<>"\'(),;:]+)@([^\s@<>"\'(),;:.]+)((?:\.[^\s@<>"\'(),;:.]+)+)/u',
		function ( $m ) use ( $first ) {
			return $first( $m[1] ) . '***@' . $first( $m[2] ) . '***' . $m[3];
		},
		$value
	);
	if ( null === $value ) {
		return '***';
	}
	$digits = preg_match_all( '/\d/', $value );
	if ( $digits > 2 ) {
		$value = (string) preg_replace( '/\d/', '*', $value, $digits - 2 );
	}

	return preg_match( '/^(.{40})./us', $value, $m ) ? $m[1] . "\u{2026}" : $value;
}
