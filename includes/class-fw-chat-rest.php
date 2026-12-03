<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Chat extension — live chat REST routes (namespace unysonplus-chat/v1).
 *
 * Visitor (no login; a conversation is identified by the secret token its browser keeps):
 *   POST /send      { token?, message, page_url, page_title, hp, t }  start or continue a conversation
 *   GET  /poll      ?token=&after=                                    new messages since `after`
 *   POST /contact   { token, email, name? }                           leave an email to be answered there
 *
 * Team (FW_Chat_Admin::capability()):
 *   GET    /admin/threads              ?status=&search=   the inbox list
 *   GET    /admin/thread/<id>          ?after=            one conversation (marks it read)
 *   POST   /admin/thread/<id>/reply    { message }        answer (emailed too when the visitor has left)
 *   POST   /admin/thread/<id>/status   { status }         open | closed
 *   DELETE /admin/thread/<id>                             delete it
 *
 * Abuse limits: a hidden honeypot field, a minimum time between opening the window and the first
 * message, at most 10 messages a minute and 5 new conversations an hour per IP address, 2,000
 * characters a message. A team member counts as "online" while the inbox is open (it polls).
 */
class FW_Chat_Rest {

	const NS             = 'unysonplus-chat/v1';
	const ONLINE_KEY     = 'fw_ext_chat_agents_online';
	const ONLINE_SECONDS = 120;
	const MAX_LEN        = 2000;

	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$open = '__return_true';
		register_rest_route( self::NS, '/send', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'send' ), 'permission_callback' => $open ) );
		register_rest_route( self::NS, '/poll', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'poll' ), 'permission_callback' => $open ) );
		register_rest_route( self::NS, '/contact', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'contact' ), 'permission_callback' => $open ) );

		$team = array( __CLASS__, 'can_answer' );
		register_rest_route( self::NS, '/admin/threads', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'admin_threads' ), 'permission_callback' => $team ) );
		register_rest_route( self::NS, '/admin/thread/(?P<id>\d+)', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'admin_thread' ), 'permission_callback' => $team ),
			array( 'methods' => 'DELETE', 'callback' => array( __CLASS__, 'admin_delete' ), 'permission_callback' => $team ),
		) );
		register_rest_route( self::NS, '/admin/thread/(?P<id>\d+)/reply', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'admin_reply' ), 'permission_callback' => $team ) );
		register_rest_route( self::NS, '/admin/thread/(?P<id>\d+)/status', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'admin_status' ), 'permission_callback' => $team ) );
	}

	/** @return bool */
	public static function can_answer() {
		return current_user_can( FW_Chat_Admin::capability() );
	}

	/** @return FW_Extension_Chat|null */
	private static function chat() {
		return fw_ext( 'chat' );
	}

	/** @return bool */
	private static function live_on() {
		$c = self::chat();
		return $c && $c->is_enabled() && $c->live_enabled();
	}

	/** @return bool Someone on the team has the inbox open. */
	public static function agents_online() {
		return (int) get_transient( self::ONLINE_KEY ) > time() - self::ONLINE_SECONDS;
	}

	/** @return string */
	public static function visitor_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/** Filters the visitor's IP address (e.g. to read a trusted proxy header). */
		$ip = (string) apply_filters( 'fw_ext_chat_visitor_ip', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Count an event for this IP in a window; false once over the limit.
	 *
	 * @param string $what
	 * @param int    $limit
	 * @param int    $window seconds
	 * @return bool
	 */
	private static function within_limit( $what, $limit, $window ) {
		$key  = 'fw_chat_rl_' . $what . '_' . md5( self::visitor_ip() );
		$data = get_transient( $key );
		$now  = time();
		if ( ! is_array( $data ) || $data['start'] < $now - $window ) {
			$data = array( 'start' => $now, 'n' => 0 );
		}
		$data['n']++;
		set_transient( $key, $data, $window );
		return $data['n'] <= $limit;
	}

	/**
	 * @param string $code
	 * @param string $message
	 * @param int    $status
	 * @return WP_Error
	 */
	private static function error( $code, $message, $status = 400 ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	/**
	 * @param string $text
	 * @return string
	 */
	private static function clean_message( $text ) {
		$text = trim( str_replace( "\r\n", "\n", (string) $text ) );
		$text = wp_check_invalid_utf8( $text );
		$text = wp_strip_all_tags( $text );
		return FW_Chat_Store::clip( $text, self::MAX_LEN );
	}

	/**
	 * @param object $thread
	 * @param int    $after
	 * @return array
	 */
	private static function visitor_payload( $thread, $after ) {
		// Team notes ("Left an email address…") stay in the inbox; the visitor sees only the conversation.
		$messages = array();
		foreach ( FW_Chat_Store::messages( (int) $thread->id, $after ) as $m ) {
			if ( $m->sender !== 'system' ) {
				$messages[] = FW_Chat_Store::public_message( $m );
			}
		}
		return array(
			'messages'      => $messages,
			'agents_online' => self::agents_online(),
			'has_email'     => $thread->email !== '',
			'status'        => (string) $thread->status,
		);
	}

	/* ------------------------------------------------------------------ *
	 * Visitor
	 * ------------------------------------------------------------------ */

	public static function send( WP_REST_Request $r ) {
		if ( ! self::live_on() ) {
			return self::error( 'fw_chat_off', __( 'The chat is not available right now.', 'fw' ), 403 );
		}
		if ( trim( (string) $r->get_param( 'hp' ) ) !== '' ) {
			return self::error( 'fw_chat_spam', __( 'Your message could not be sent.', 'fw' ) );
		}
		$message = self::clean_message( $r->get_param( 'message' ) );
		if ( $message === '' ) {
			return self::error( 'fw_chat_empty', __( 'Please type a message.', 'fw' ) );
		}

		$thread = FW_Chat_Store::thread_by_token( (string) $r->get_param( 'token' ) );
		$token  = '';

		if ( ! $thread ) {
			if ( (int) $r->get_param( 't' ) < 1500 ) {
				return self::error( 'fw_chat_fast', __( 'Please wait a moment and try again.', 'fw' ) );
			}
			if ( ! self::within_limit( 'new', 5, HOUR_IN_SECONDS ) ) {
				return self::error( 'fw_chat_limit', __( 'Too many new conversations from your connection. Please try again later.', 'fw' ), 429 );
			}
			$chat     = self::chat();
			$store_ip = ! $chat || $chat->get_option( 'chat_live_store_ip', 'yes' ) !== 'no';
			list( $id, $token ) = FW_Chat_Store::create_thread( array(
				'ip'         => $store_ip ? self::visitor_ip() : '',
				'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
				'page_url'   => esc_url_raw( (string) $r->get_param( 'page_url' ) ),
				'page_title' => sanitize_text_field( (string) $r->get_param( 'page_title' ) ),
			) );
			$thread = FW_Chat_Store::thread( $id );
			if ( ! $thread ) {
				return self::error( 'fw_chat_db', __( 'Your message could not be sent.', 'fw' ), 500 );
			}
		}

		if ( ! self::within_limit( 'msg', 10, MINUTE_IN_SECONDS ) ) {
			return self::error( 'fw_chat_limit', __( 'You are sending messages too quickly. Please wait a moment.', 'fw' ), 429 );
		}

		FW_Chat_Store::add_message( (int) $thread->id, 'visitor', $message );
		$page = esc_url_raw( (string) $r->get_param( 'page_url' ) );
		if ( $page !== '' && $page !== $thread->page_url ) {
			FW_Chat_Store::update_thread( (int) $thread->id, array(
				'page_url'   => FW_Chat_Store::clip( $page, 2048 ),
				'page_title' => FW_Chat_Store::clip( sanitize_text_field( (string) $r->get_param( 'page_title' ) ), 255 ),
			) );
		}
		$thread = FW_Chat_Store::thread( (int) $thread->id );
		self::notify_team( $thread, $message );

		$out = self::visitor_payload( $thread, (int) $r->get_param( 'after' ) );
		if ( $token !== '' ) {
			$out['token'] = $token;
		}
		return rest_ensure_response( $out );
	}

	public static function poll( WP_REST_Request $r ) {
		if ( ! self::live_on() ) {
			return self::error( 'fw_chat_off', __( 'The chat is not available right now.', 'fw' ), 403 );
		}
		$thread = FW_Chat_Store::thread_by_token( (string) $r->get_param( 'token' ) );
		if ( ! $thread ) {
			return self::error( 'fw_chat_gone', __( 'This conversation has ended.', 'fw' ), 404 );
		}
		FW_Chat_Store::update_thread( (int) $thread->id, array(
			'visitor_seen_at' => current_time( 'mysql', true ),
			'unread_visitor'  => 0,
		) );
		return rest_ensure_response( self::visitor_payload( $thread, (int) $r->get_param( 'after' ) ) );
	}

	public static function contact( WP_REST_Request $r ) {
		if ( ! self::live_on() ) {
			return self::error( 'fw_chat_off', __( 'The chat is not available right now.', 'fw' ), 403 );
		}
		$thread = FW_Chat_Store::thread_by_token( (string) $r->get_param( 'token' ) );
		if ( ! $thread ) {
			return self::error( 'fw_chat_gone', __( 'This conversation has ended.', 'fw' ), 404 );
		}
		$email = sanitize_email( (string) $r->get_param( 'email' ) );
		if ( ! is_email( $email ) ) {
			return self::error( 'fw_chat_email', __( 'Please enter a valid email address.', 'fw' ) );
		}
		if ( ! self::within_limit( 'msg', 10, MINUTE_IN_SECONDS ) ) {
			return self::error( 'fw_chat_limit', __( 'You are sending messages too quickly. Please wait a moment.', 'fw' ), 429 );
		}
		$name = FW_Chat_Store::clip( sanitize_text_field( (string) $r->get_param( 'name' ) ), 190 );
		FW_Chat_Store::update_thread( (int) $thread->id, array( 'email' => $email, 'name' => $name !== '' ? $name : $thread->name ) );
		/* translators: %s: email address */
		FW_Chat_Store::add_message( (int) $thread->id, 'system', sprintf( __( 'Left an email address for the reply: %s', 'fw' ), $email ) );
		$thread = FW_Chat_Store::thread( (int) $thread->id );
		return rest_ensure_response( self::visitor_payload( $thread, (int) $r->get_param( 'after' ) ) );
	}

	/* ------------------------------------------------------------------ *
	 * Team
	 * ------------------------------------------------------------------ */

	/** Mark the team as online (the inbox polls every few seconds). */
	private static function seen_agent() {
		set_transient( self::ONLINE_KEY, time(), self::ONLINE_SECONDS );
	}

	/**
	 * @param object $t
	 * @return array
	 */
	public static function admin_thread_row( $t ) {
		return array(
			'id'           => (int) $t->id,
			'label'        => FW_Chat_Admin::visitor_label( $t ),
			'name'         => (string) $t->name,
			'email'        => (string) $t->email,
			'ip'           => (string) $t->ip,
			'ip_masked'    => FW_Chat_Store::mask_ip( $t->ip ),
			'status'       => (string) $t->status,
			'unread'       => (int) $t->unread_agent,
			'page_url'     => (string) $t->page_url,
			'page_title'   => (string) $t->page_title,
			'user_agent'   => (string) $t->user_agent,
			'last_body'    => isset( $t->last_body ) ? wp_html_excerpt( (string) $t->last_body, 90, '…' ) : '',
			'last_sender'  => isset( $t->last_sender ) ? (string) $t->last_sender : '',
			'last_at'      => mysql2date( 'c', $t->last_message_at . ' +00:00', false ),
			'created_at'   => mysql2date( 'c', $t->created_at . ' +00:00', false ),
			'visitor_here' => $t->visitor_seen_at && strtotime( $t->visitor_seen_at . ' UTC' ) > time() - 60,
		);
	}

	public static function admin_threads( WP_REST_Request $r ) {
		self::seen_agent();
		$rows = FW_Chat_Store::threads( array(
			'status' => (string) ( $r->get_param( 'status' ) ?: 'all' ),
			'search' => (string) $r->get_param( 'search' ),
		) );
		return rest_ensure_response( array(
			'threads' => array_map( array( __CLASS__, 'admin_thread_row' ), $rows ),
			'unread'  => FW_Chat_Store::unread_count(),
		) );
	}

	public static function admin_thread( WP_REST_Request $r ) {
		self::seen_agent();
		$t = FW_Chat_Store::thread( (int) $r['id'] );
		if ( ! $t ) {
			return self::error( 'fw_chat_404', __( 'Conversation not found.', 'fw' ), 404 );
		}
		if ( (int) $t->unread_agent > 0 ) {
			FW_Chat_Store::update_thread( (int) $t->id, array( 'unread_agent' => 0 ) );
			$t->unread_agent = 0;
		}
		return rest_ensure_response( array(
			'thread'   => self::admin_thread_row( $t ),
			'messages' => array_map( function ( $m ) {
				return FW_Chat_Store::public_message( $m, true );
			}, FW_Chat_Store::messages( (int) $t->id, (int) $r->get_param( 'after' ) ) ),
		) );
	}

	public static function admin_reply( WP_REST_Request $r ) {
		self::seen_agent();
		$t = FW_Chat_Store::thread( (int) $r['id'] );
		if ( ! $t ) {
			return self::error( 'fw_chat_404', __( 'Conversation not found.', 'fw' ), 404 );
		}
		$message = self::clean_message( $r->get_param( 'message' ) );
		if ( $message === '' ) {
			return self::error( 'fw_chat_empty', __( 'Please type a reply.', 'fw' ) );
		}
		$id = FW_Chat_Store::add_message( (int) $t->id, 'agent', $message, get_current_user_id() );
		if ( $t->status === 'closed' ) {
			FW_Chat_Store::update_thread( (int) $t->id, array( 'status' => 'open' ) );
		}
		$emailed = self::email_visitor( $t, $message );
		return rest_ensure_response( array( 'ok' => true, 'id' => $id, 'emailed' => $emailed ) );
	}

	public static function admin_status( WP_REST_Request $r ) {
		$t      = FW_Chat_Store::thread( (int) $r['id'] );
		$status = (string) $r->get_param( 'status' );
		if ( ! $t || ! in_array( $status, array( 'open', 'closed' ), true ) ) {
			return self::error( 'fw_chat_bad', __( 'Nothing was changed.', 'fw' ) );
		}
		FW_Chat_Store::update_thread( (int) $t->id, array( 'status' => $status ) );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	public static function admin_delete( WP_REST_Request $r ) {
		FW_Chat_Store::delete_thread( (int) $r['id'] );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/* ------------------------------------------------------------------ *
	 * Email
	 * ------------------------------------------------------------------ */

	/**
	 * Tell the team about a visitor message — at most once every 15 minutes per conversation, and
	 * not while someone has the inbox open.
	 *
	 * @param object $t
	 * @param string $message
	 */
	private static function notify_team( $t, $message ) {
		$chat = self::chat();
		if ( ! $chat || $chat->get_option( 'chat_live_notify', 'yes' ) !== 'yes' || self::agents_online() ) {
			return;
		}
		if ( $t->notified_at && strtotime( $t->notified_at . ' UTC' ) > time() - 15 * MINUTE_IN_SECONDS ) {
			return;
		}
		$to = trim( (string) $chat->get_option( 'chat_live_notify_email', '' ) );
		if ( ! is_email( $to ) ) {
			$to = get_option( 'admin_email' );
		}
		$label = FW_Chat_Admin::visitor_label( $t );
		/* translators: 1: "Visitor 12", 2: site name */
		$subject = sprintf( __( 'New chat message from %1$s on %2$s', 'fw' ), $label, wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		$body    = $label . ":\n\n" . $message . "\n\n";
		if ( $t->page_url !== '' ) {
			/* translators: %s: page address */
			$body .= sprintf( __( 'Written on: %s', 'fw' ), $t->page_url ) . "\n";
		}
		/* translators: %s: inbox address */
		$body .= sprintf( __( 'Reply in the inbox: %s', 'fw' ), FW_Chat_Admin::page_url( 'inbox', (int) $t->id ) ) . "\n";
		wp_mail( $to, $subject, $body );
		FW_Chat_Store::update_thread( (int) $t->id, array( 'notified_at' => current_time( 'mysql', true ) ) );
	}

	/**
	 * Email a reply to the visitor when they left an address and are no longer on the site.
	 *
	 * @param object $t
	 * @param string $message
	 * @return bool
	 */
	private static function email_visitor( $t, $message ) {
		if ( ! is_email( $t->email ) ) {
			return false;
		}
		if ( $t->visitor_seen_at && strtotime( $t->visitor_seen_at . ' UTC' ) > time() - 60 ) {
			return false; // still on the site: they see it in the chat window
		}
		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name */
		$subject = sprintf( __( 'Reply to your chat message on %s', 'fw' ), $site );
		$body    = $message . "\n\n— " . $site . "\n";
		if ( $t->page_url !== '' ) {
			/* translators: %s: page address */
			$body .= sprintf( __( 'Continue the chat: %s', 'fw' ), $t->page_url ) . "\n";
		}
		$from_name = wp_get_current_user()->display_name;
		$headers   = array();
		$reply_to  = self::chat() ? trim( (string) self::chat()->get_option( 'chat_live_notify_email', '' ) ) : '';
		if ( is_email( $reply_to ) ) {
			$headers[] = 'Reply-To: ' . ( $from_name !== '' ? $from_name . ' <' . $reply_to . '>' : $reply_to );
		}
		return (bool) wp_mail( $t->email, $subject, $body, $headers );
	}
}
