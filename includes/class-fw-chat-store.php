<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Chat extension — live chat storage.
 *
 * Two tables:
 *   {prefix}upw_chat_threads   one row per visitor conversation (the visitor's secret token is
 *                              stored only as a hash; IP, browser, page, optional name / email)
 *   {prefix}upw_chat_messages  the messages of every conversation (sender visitor | agent | system)
 *
 * A visitor is shown to the team as "Visitor <thread id>". Old conversations are deleted by a daily
 * cron after the retention period set on Chat → Live chat; WordPress's own personal-data
 * export and erase tools find conversations by the email address a visitor left.
 */
class FW_Chat_Store {

	const DB_VERSION     = '1';
	const DB_VERSION_OPT = 'fw_ext_chat_db_version';
	const CRON_HOOK      = 'fw_ext_chat_cleanup';

	/** @return string */
	public static function threads_table() {
		global $wpdb;
		return $wpdb->prefix . 'upw_chat_threads';
	}

	/** @return string */
	public static function messages_table() {
		global $wpdb;
		return $wpdb->prefix . 'upw_chat_messages';
	}

	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'cleanup' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
	}

	/**
	 * Create / upgrade the tables once per DB_VERSION and schedule the daily cleanup.
	 */
	public static function maybe_install() {
		if ( get_option( self::DB_VERSION_OPT ) !== self::DB_VERSION ) {
			self::install();
		}
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$t       = self::threads_table();
		$m       = self::messages_table();

		dbDelta( "CREATE TABLE {$t} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			token_hash char(64) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'open',
			name varchar(190) NOT NULL DEFAULT '',
			email varchar(190) NOT NULL DEFAULT '',
			ip varchar(64) NOT NULL DEFAULT '',
			user_agent varchar(255) NOT NULL DEFAULT '',
			page_url varchar(2048) NOT NULL DEFAULT '',
			page_title varchar(255) NOT NULL DEFAULT '',
			unread_agent int(10) unsigned NOT NULL DEFAULT 0,
			unread_visitor int(10) unsigned NOT NULL DEFAULT 0,
			notified_at datetime NULL DEFAULT NULL,
			visitor_seen_at datetime NULL DEFAULT NULL,
			last_message_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY token_hash (token_hash),
			KEY last_message_at (last_message_at),
			KEY email (email)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$m} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			thread_id bigint(20) unsigned NOT NULL,
			sender varchar(20) NOT NULL DEFAULT 'visitor',
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			body text NOT NULL,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY thread_id (thread_id, id)
		) {$charset};" );

		update_option( self::DB_VERSION_OPT, self::DB_VERSION, false );
	}

	/* ------------------------------------------------------------------ *
	 * Threads
	 * ------------------------------------------------------------------ */

	/**
	 * @param string $token The visitor's secret token (kept in their browser).
	 * @return string
	 */
	public static function hash_token( $token ) {
		return hash_hmac( 'sha256', (string) $token, wp_salt( 'auth' ) );
	}

	/**
	 * @param array $data name, email, ip, user_agent, page_url, page_title
	 * @return array{0:int,1:string} [ thread id, new token ]
	 */
	public static function create_thread( array $data ) {
		global $wpdb;
		$token = wp_generate_password( 40, false, false );
		$now   = current_time( 'mysql', true );
		$wpdb->insert( self::threads_table(), array(
			'token_hash'      => self::hash_token( $token ),
			'status'          => 'open',
			'name'            => self::clip( $data['name'] ?? '', 190 ),
			'email'           => self::clip( $data['email'] ?? '', 190 ),
			'ip'              => self::clip( $data['ip'] ?? '', 64 ),
			'user_agent'      => self::clip( $data['user_agent'] ?? '', 255 ),
			'page_url'        => self::clip( $data['page_url'] ?? '', 2048 ),
			'page_title'      => self::clip( $data['page_title'] ?? '', 255 ),
			'visitor_seen_at' => $now,
			'last_message_at' => $now,
			'created_at'      => $now,
		) );
		return array( (int) $wpdb->insert_id, $token );
	}

	/**
	 * @param string $token
	 * @return object|null
	 */
	public static function thread_by_token( $token ) {
		global $wpdb;
		if ( ! is_string( $token ) || strlen( $token ) < 20 ) {
			return null;
		}
		$t = self::threads_table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE token_hash = %s LIMIT 1", self::hash_token( $token ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param int $id
	 * @return object|null
	 */
	public static function thread( $id ) {
		global $wpdb;
		$t = self::threads_table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param int   $id
	 * @param array $data column => value
	 */
	public static function update_thread( $id, array $data ) {
		global $wpdb;
		$wpdb->update( self::threads_table(), $data, array( 'id' => (int) $id ) );
	}

	/**
	 * The conversation list for the inbox, newest activity first.
	 *
	 * @param array $args status (open|closed|all), search, limit
	 * @return object[]
	 */
	public static function threads( array $args = array() ) {
		global $wpdb;
		$t      = self::threads_table();
		$m      = self::messages_table();
		$where  = array( '1=1' );
		$params = array();
		$status = $args['status'] ?? 'all';
		if ( in_array( $status, array( 'open', 'closed' ), true ) ) {
			$where[]  = 't.status = %s';
			$params[] = $status;
		}
		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[]  = '(t.email LIKE %s OR t.name LIKE %s OR t.ip LIKE %s OR t.id IN (SELECT thread_id FROM ' . $m . ' WHERE body LIKE %s))';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$limit    = max( 1, min( 500, (int) ( $args['limit'] ?? 200 ) ) );
		$params[] = $limit;
		$sql      = "SELECT t.*, (SELECT body FROM {$m} WHERE thread_id = t.id ORDER BY id DESC LIMIT 1) AS last_body,
			(SELECT sender FROM {$m} WHERE thread_id = t.id ORDER BY id DESC LIMIT 1) AS last_sender
			FROM {$t} t WHERE " . implode( ' AND ', $where ) . ' ORDER BY t.last_message_at DESC LIMIT %d';
		return (array) $wpdb->get_results( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** @return int Conversations with messages the team has not read. */
	public static function unread_count() {
		global $wpdb;
		if ( get_option( self::DB_VERSION_OPT ) !== self::DB_VERSION ) {
			return 0;
		}
		$t = self::threads_table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE unread_agent > 0 AND status = 'open'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * @param int $id
	 */
	public static function delete_thread( $id ) {
		global $wpdb;
		$wpdb->delete( self::messages_table(), array( 'thread_id' => (int) $id ) );
		$wpdb->delete( self::threads_table(), array( 'id' => (int) $id ) );
	}

	/* ------------------------------------------------------------------ *
	 * Messages
	 * ------------------------------------------------------------------ */

	/**
	 * @param int    $thread_id
	 * @param string $sender  visitor | agent | system
	 * @param string $body
	 * @param int    $user_id the replying user (agent messages)
	 * @return int message id
	 */
	public static function add_message( $thread_id, $sender, $body, $user_id = 0 ) {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$wpdb->insert( self::messages_table(), array(
			'thread_id'  => (int) $thread_id,
			'sender'     => in_array( $sender, array( 'visitor', 'agent', 'system' ), true ) ? $sender : 'visitor',
			'user_id'    => (int) $user_id,
			'body'       => (string) $body,
			'created_at' => $now,
		) );
		$id = (int) $wpdb->insert_id;

		$t = self::threads_table();
		if ( $sender === 'visitor' ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET unread_agent = unread_agent + 1, last_message_at = %s, visitor_seen_at = %s, status = 'open' WHERE id = %d", $now, $now, (int) $thread_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} elseif ( $sender === 'agent' ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET unread_visitor = unread_visitor + 1, unread_agent = 0, last_message_at = %s WHERE id = %d", $now, (int) $thread_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $id;
	}

	/**
	 * @param int $thread_id
	 * @param int $after_id only messages with a larger id
	 * @return object[]
	 */
	public static function messages( $thread_id, $after_id = 0 ) {
		global $wpdb;
		$m = self::messages_table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$m} WHERE thread_id = %d AND id > %d ORDER BY id ASC LIMIT 500", (int) $thread_id, (int) $after_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * A message as the browser sees it.
	 *
	 * @param object $row
	 * @param bool   $for_agent include the replying user's name
	 * @return array
	 */
	public static function public_message( $row, $for_agent = false ) {
		$out = array(
			'id'     => (int) $row->id,
			'sender' => (string) $row->sender,
			'body'   => (string) $row->body,
			'time'   => mysql2date( 'c', $row->created_at . ' +00:00', false ),
		);
		if ( $row->sender === 'agent' && (int) $row->user_id ) {
			$u = get_userdata( (int) $row->user_id );
			if ( $u ) {
				$out['author'] = $for_agent ? $u->display_name : ( $u->first_name !== '' ? $u->first_name : $u->display_name );
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * "112.198.x.x" / "2001:db8:x:x…" — what the inbox list shows before "Show full IP".
	 *
	 * @param string $ip
	 * @return string
	 */
	public static function mask_ip( $ip ) {
		$ip = (string) $ip;
		if ( $ip === '' ) {
			return '';
		}
		if ( strpos( $ip, ':' ) !== false ) {
			$parts = explode( ':', $ip );
			return implode( ':', array_slice( $parts, 0, 2 ) ) . ':x:x…';
		}
		$parts = explode( '.', $ip );
		return count( $parts ) === 4 ? $parts[0] . '.' . $parts[1] . '.x.x' : $ip;
	}

	/**
	 * @param string $s
	 * @param int    $len
	 * @return string
	 */
	public static function clip( $s, $len ) {
		$s = (string) $s;
		return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $len ) : substr( $s, 0, $len );
	}

	/** Delete conversations whose last message is older than the retention period. */
	public static function cleanup() {
		global $wpdb;
		$chat = fw_ext( 'chat' );
		$days = $chat ? (int) $chat->get_option( 'chat_live_retention', 90 ) : 90;
		if ( $days <= 0 || get_option( self::DB_VERSION_OPT ) !== self::DB_VERSION ) {
			return;
		}
		$t   = self::threads_table();
		$cut = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE last_message_at < %s", $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $ids as $id ) {
			self::delete_thread( (int) $id );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Privacy (Tools → Export / Erase Personal Data)
	 * ------------------------------------------------------------------ */

	public static function register_exporter( $exporters ) {
		$exporters['unysonplus-chat'] = array(
			'exporter_friendly_name' => __( 'Live chat conversations', 'fw' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);
		return $exporters;
	}

	public static function register_eraser( $erasers ) {
		$erasers['unysonplus-chat'] = array(
			'eraser_friendly_name' => __( 'Live chat conversations', 'fw' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * @param string $email
	 * @return object[]
	 */
	private static function threads_by_email( $email ) {
		global $wpdb;
		if ( get_option( self::DB_VERSION_OPT ) !== self::DB_VERSION || ! is_email( $email ) ) {
			return array();
		}
		$t = self::threads_table();
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE email = %s", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function export_personal_data( $email, $page = 1 ) {
		$items = array();
		foreach ( self::threads_by_email( $email ) as $th ) {
			$lines = array();
			foreach ( self::messages( (int) $th->id ) as $msg ) {
				$lines[] = $msg->created_at . ' UTC — ' . $msg->sender . ': ' . $msg->body;
			}
			$items[] = array(
				'group_id'    => 'unysonplus-chat',
				'group_label' => __( 'Live chat conversations', 'fw' ),
				'item_id'     => 'chat-' . $th->id,
				'data'        => array(
					array( 'name' => __( 'Started', 'fw' ), 'value' => $th->created_at . ' UTC' ),
					array( 'name' => __( 'Name', 'fw' ), 'value' => $th->name ),
					array( 'name' => __( 'Email', 'fw' ), 'value' => $th->email ),
					array( 'name' => __( 'IP address', 'fw' ), 'value' => $th->ip ),
					array( 'name' => __( 'Browser', 'fw' ), 'value' => $th->user_agent ),
					array( 'name' => __( 'Page', 'fw' ), 'value' => $th->page_url ),
					array( 'name' => __( 'Messages', 'fw' ), 'value' => implode( "\n", $lines ) ),
				),
			);
		}
		return array( 'data' => $items, 'done' => true );
	}

	public static function erase_personal_data( $email, $page = 1 ) {
		$removed = 0;
		foreach ( self::threads_by_email( $email ) as $th ) {
			self::delete_thread( (int) $th->id );
			$removed++;
		}
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	public static function privacy_text() {
		$chat = fw_ext( 'chat' );
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) || ! $chat || $chat->get_option( 'chat_live_enable' ) !== 'yes' ) {
			return;
		}
		$days = (int) $chat->get_option( 'chat_live_retention', 90 );
		wp_add_privacy_policy_content(
			__( 'Unyson+ Chat', 'fw' ),
			'<p>' . sprintf(
				/* translators: %s: number of days, or "until they are deleted by hand" */
				esc_html__( 'When you use the chat on this site, we keep your messages, the email address and name you choose to give, your IP address, your browser\'s name and the page you wrote from, so we can answer you. Conversations are kept %s.', 'fw' ),
				$days > 0 ? sprintf( esc_html__( 'for %d days after the last message', 'fw' ), $days ) : esc_html__( 'until we delete them', 'fw' )
			) . '</p>'
		);
	}
}
