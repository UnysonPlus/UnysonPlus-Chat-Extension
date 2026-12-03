<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * The Chat page (top-level admin menu item "Chat").
 *
 * Three tabs: Inbox (the live chat conversations, answered here), Settings (button, live chat,
 * channels, AI assistant) and Import / Export. Answering chats is daily work, so — like Membership
 * and Bookings — Chat is a top-level menu item beside Comments (Workspace group in the Admin Skin),
 * not a page inside the Unyson+ (site set-up) menu, where it lived until 1.0.8. The page slug
 * (admin.php?page=fw-chat) is unchanged, so old links keep working. Saves and file actions run on
 * `load-{hook}` before output and redirect afterwards.
 *
 * Who may answer chats: `edit_pages` (editors and administrators), filterable with
 * `fw_ext_chat_capability`. Settings and Import / Export need `manage_options`.
 */
class FW_Chat_Admin {

	const PAGE_SLUG   = 'fw-chat';
	const NONCE       = 'fw_chat_settings';

	/** @var FW_Extension_Chat */
	private $ext;

	/** @var string|null */
	private $hook_suffix = null;

	/**
	 * @param FW_Extension_Chat $ext
	 */
	public function __construct( $ext ) {
		$this->ext = $ext;
		add_action( 'admin_menu', array( $this, '_action_admin_menu' ), 30 );
		add_filter( 'fw_ext_admin_skin_menu_groups', array( $this, '_filter_admin_skin_groups' ) );
		add_action( 'admin_bar_menu', array( $this, '_action_admin_bar' ), 90 );
		add_filter( 'fw_ext_manager_settings_url', array( $this, '_filter_manager_settings_url' ), 10, 2 );
		add_action( 'admin_init', array( $this, '_redirect_manager_settings' ) );
	}

	/** @return string The capability that may read and answer chats. */
	public static function capability() {
		return (string) apply_filters( 'fw_ext_chat_capability', 'edit_pages' );
	}

	/**
	 * @param string $tab    inbox | settings | transfer
	 * @param int    $thread open this conversation in the inbox
	 * @return string
	 */
	public static function page_url( $tab = 'inbox', $thread = 0 ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE_SLUG );
		if ( $tab !== '' && $tab !== 'inbox' ) {
			$url = add_query_arg( 'tab', $tab, $url );
		}
		if ( $thread ) {
			$url = add_query_arg( 'thread', (int) $thread, $url );
		}
		return $url;
	}

	/**
	 * "Visitor 12", or the name the visitor gave: "Anna (Visitor 12)".
	 *
	 * @param object $t
	 * @return string
	 */
	public static function visitor_label( $t ) {
		/* translators: %d: conversation number */
		$label = sprintf( __( 'Visitor %d', 'fw' ), (int) $t->id );
		return ! empty( $t->name ) ? $t->name . ' (' . $label . ')' : $label;
	}

	/* ------------------------------------------------------------------ *
	 * Menu, admin bar, Extensions-card redirect
	 * ------------------------------------------------------------------ */

	public function _action_admin_menu() {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		$unread = FW_Chat_Store::unread_count();
		$menu   = __( 'Chat', 'fw' );
		if ( $unread > 0 ) {
			$menu .= ' <span class="awaiting-mod count-' . $unread . '"><span class="pending-count">' . number_format_i18n( $unread ) . '</span></span>';
		}
		// Position 25.5: right after Comments (25), clear of Bookings (26) and Membership (27).
		$this->hook_suffix = add_menu_page( __( 'Chat', 'fw' ), $menu, self::capability(), self::PAGE_SLUG, array( $this, 'render_page' ), 'dashicons-format-chat', '25.5' );
		if ( $this->hook_suffix ) {
			add_action( 'load-' . $this->hook_suffix, array( $this, '_action_load' ) );
			add_action( 'admin_enqueue_scripts', array( $this, '_action_enqueue' ) );
		}
	}

	/**
	 * Admin Skin: file the Chat menu item under Workspace (daily work), not the Plugins fallback.
	 *
	 * @param array $config
	 * @return array
	 */
	public function _filter_admin_skin_groups( $config ) {
		if ( is_array( $config ) && isset( $config['map'] ) && is_array( $config['map'] ) ) {
			$config['map'] = array( 'toplevel_page_fw-chat' => 'workspace' ) + $config['map'];
		}
		return $config;
	}

	/**
	 * @param WP_Admin_Bar $bar
	 */
	public function _action_admin_bar( $bar ) {
		if ( ! is_user_logged_in() || ! current_user_can( self::capability() ) || ! $this->ext->live_enabled() ) {
			return;
		}
		$unread = FW_Chat_Store::unread_count();
		$title  = '<span class="ab-icon dashicons dashicons-format-chat" style="top:2px"></span><span class="ab-label">' . esc_html__( 'Chat', 'fw' ) . '</span>';
		if ( $unread > 0 ) {
			$title .= ' <span class="upw-chat-ab-count" style="display:inline-block;min-width:18px;height:18px;margin-left:4px;padding:0 5px;border-radius:9px;background:#d63638;color:#fff;font-size:11px;line-height:18px;text-align:center;box-sizing:border-box">' . number_format_i18n( $unread ) . '</span>';
		}
		$bar->add_node( array(
			'id'    => 'upw-chat',
			'title' => $title,
			'href'  => self::page_url(),
			'meta'  => array(
				/* translators: %d: number of conversations */
				'title' => $unread > 0 ? sprintf( _n( '%d conversation waiting for a reply', '%d conversations waiting for a reply', $unread, 'fw' ), $unread ) : __( 'Chat inbox', 'fw' ),
			),
		) );
	}

	public function _filter_manager_settings_url( $url, $name ) {
		return 'chat' === $name ? self::page_url( 'settings' ) : $url;
	}

	public function _redirect_manager_settings() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a read-only redirect
		if ( isset( $_GET['page'], $_GET['sub-page'], $_GET['extension'] )
			&& 'fw-extensions' === $_GET['page'] && 'extension' === $_GET['sub-page'] && 'chat' === $_GET['extension']
			&& ( ! isset( $_GET['tab'] ) || 'settings' === $_GET['tab'] )
			&& 'GET' === strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) {
			wp_safe_redirect( self::page_url( 'settings' ) );
			exit;
		}
		// phpcs:enable
	}

	/* ------------------------------------------------------------------ *
	 * Load: saves and file actions
	 * ------------------------------------------------------------------ */

	/** @return string */
	private function current_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'inbox'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $tab, array( 'inbox', 'settings', 'transfer' ), true ) ) {
			$tab = 'inbox';
		}
		if ( $tab !== 'inbox' && ! current_user_can( 'manage_options' ) ) {
			$tab = 'inbox';
		}
		return $tab;
	}

	public function _action_load() {
		FW_Chat_Store::maybe_install();
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- checked per action below
		if ( isset( $_GET['fw-chat-export'] ) ) {
			check_admin_referer( 'fw_chat_export' );
			FW_Chat_Transfer::download( sanitize_key( wp_unslash( $_GET['fw-chat-export'] ) ), $this->ext );
			exit;
		}
		if ( 'POST' !== strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			return;
		}
		if ( isset( $_POST['fw_chat_import'] ) ) {
			check_admin_referer( 'fw_chat_import' );
			$result = FW_Chat_Transfer::import_upload( $_FILES['fw_chat_file'] ?? array(), ! empty( $_POST['fw_chat_import_settings'] ), $this->ext );
			set_transient( 'fw_chat_notice_' . get_current_user_id(), $result, 60 );
			wp_safe_redirect( self::page_url( 'transfer' ) );
			exit;
		}
		if ( isset( $_POST['fw_chat_settings_save'] ) ) {
			check_admin_referer( self::NONCE );
			$values = fw_get_options_values_from_input( $this->ext->get_settings_tabs() );
			$this->ext->save_values( $values );
			/**
			 * Fires after Chat → Settings is saved (also with any files sent by the form, which is
			 * multipart). Return extra lines for the "Settings saved." notice.
			 *
			 * @param string[]          $messages
			 * @param array             $values
			 * @param FW_Extension_Chat $ext
			 */
			$extra = (array) apply_filters( 'fw_ext_chat_settings_saved', array(), $values, $this->ext );
			set_transient( 'fw_chat_notice_' . get_current_user_id(), array( 'type' => 'success', 'text' => trim( __( 'Settings saved.', 'fw' ) . ' ' . implode( ' ', array_filter( array_map( 'strval', $extra ) ) ) ) ), 60 );
			$back = self::page_url( 'settings' );
			if ( ! empty( $_POST['fw_chat_subtab'] ) ) {
				$back .= '#' . sanitize_key( wp_unslash( $_POST['fw_chat_subtab'] ) );
			}
			wp_safe_redirect( $back );
			exit;
		}
		// phpcs:enable
	}

	public function _action_enqueue( $hook ) {
		if ( $hook !== $this->hook_suffix ) {
			return;
		}
		$ver = $this->ext->manifest->get_version();
		wp_enqueue_style( 'fw-ext-chat-admin', $this->ext->locate_css_URI( 'admin' ), array(), $ver );
		$tab = $this->current_tab();
		if ( $tab === 'settings' ) {
			fw()->backend->enqueue_options_static( $this->ext->get_settings_tabs() );
		}
		if ( $tab === 'inbox' ) {
			wp_enqueue_script( 'fw-ext-chat-inbox', $this->ext->locate_js_URI( 'inbox' ), array(), $ver, true );
			wp_localize_script( 'fw-ext-chat-inbox', 'upwChatInbox', array(
				'rest'     => rest_url( FW_Chat_Rest::NS . '/admin/' ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'thread'   => isset( $_GET['thread'] ) ? (int) $_GET['thread'] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'liveOn'   => $this->ext->is_enabled() && $this->ext->live_enabled(),
				'settings' => current_user_can( 'manage_options' ) ? self::page_url( 'settings' ) . '#chat_tab_live' : '',
				'l10n'     => array(
					'all'          => __( 'All', 'fw' ),
					'open'         => __( 'Open', 'fw' ),
					'closed'       => __( 'Closed', 'fw' ),
					'search'       => __( 'Search messages, emails, IPs…', 'fw' ),
					'empty'        => __( 'No conversations yet. When a visitor writes in the chat window, it appears here.', 'fw' ),
					'noMatch'      => __( 'No conversations match.', 'fw' ),
					'pick'         => __( 'Pick a conversation on the left to read and answer it.', 'fw' ),
					'reply'        => __( 'Type your reply…', 'fw' ),
					'send'         => __( 'Send', 'fw' ),
					'enterHint'    => __( 'Enter sends, Shift+Enter adds a line', 'fw' ),
					'close'        => __( 'Close conversation', 'fw' ),
					'reopen'       => __( 'Reopen', 'fw' ),
					'delete'       => __( 'Delete', 'fw' ),
					'confirmDel'   => __( 'Delete this conversation for good?', 'fw' ),
					'showIp'       => __( 'Show full IP', 'fw' ),
					'email'        => __( 'Email', 'fw' ),
					'ip'           => __( 'IP address', 'fw' ),
					'onPage'       => __( 'Writing from', 'fw' ),
					'browser'      => __( 'Browser', 'fw' ),
					'started'      => __( 'Started', 'fw' ),
					'here'         => __( 'On the site now', 'fw' ),
					'away'         => __( 'Has left the site', 'fw' ),
					'emailNote'    => __( 'Has left the site: your reply is also emailed to them.', 'fw' ),
					'noEmailNote'  => __( 'Has left the site and gave no email address: they see your reply when they come back.', 'fw' ),
					'emailed'      => __( 'Sent, and emailed to the visitor.', 'fw' ),
					'visitor'      => __( 'Visitor', 'fw' ),
					'you'          => __( 'You', 'fw' ),
					'system'       => __( 'Note', 'fw' ),
					'error'        => __( 'Something went wrong. Please try again.', 'fw' ),
					'liveOff'      => __( 'Live chat is switched off, so visitors cannot start new conversations.', 'fw' ),
					'turnOn'       => __( 'Turn it on', 'fw' ),
				),
			) );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Render
	 * ------------------------------------------------------------------ */

	public function render_page() {
		$tab    = $this->current_tab();
		$notice = get_transient( 'fw_chat_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'fw_chat_notice_' . get_current_user_id() );
		}
		$tabs = array( 'inbox' => __( 'Inbox', 'fw' ) );
		if ( current_user_can( 'manage_options' ) ) {
			$tabs['settings'] = __( 'Settings', 'fw' );
			$tabs['transfer'] = __( 'Import / Export', 'fw' );
		}
		?>
		<div class="wrap fw-chat-admin fw-chat-admin--<?php echo esc_attr( $tab ); ?>">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Chat', 'fw' ); ?></h1>
			<?php if ( is_array( $notice ) && ! empty( $notice['text'] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice['type'] ?? 'success' ); ?> is-dismissible"><p><?php echo esc_html( $notice['text'] ); ?></p></div>
			<?php endif; ?>
			<h2 class="nav-tab-wrapper fw-chat-tabs">
				<?php foreach ( $tabs as $id => $title ) : ?>
					<a href="<?php echo esc_url( self::page_url( $id ) ); ?>" class="nav-tab<?php echo $id === $tab ? ' nav-tab-active' : ''; ?>"><?php echo esc_html( $title ); ?></a>
				<?php endforeach; ?>
			</h2>
			<?php
			if ( $tab === 'settings' ) {
				$this->render_settings();
			} elseif ( $tab === 'transfer' ) {
				FW_Chat_Transfer::render( $this->ext );
			} else {
				echo '<div id="upw-chat-inbox" class="upw-inbox"><p class="upw-inbox__loading">' . esc_html__( 'Loading conversations…', 'fw' ) . '</p></div>';
			}
			?>
		</div>
		<?php
	}

	private function render_settings() {
		$tabs   = $this->ext->get_settings_tabs();
		$values = $this->ext->get_values();
		?>
		<p class="description fw-chat-intro"><?php esc_html_e( 'A floating button on every page. With Live chat on, it opens a chat window and you answer in the Inbox; your other channels (WhatsApp, Messenger, email…) are offered under the message box. With Live chat off, the button links straight to those channels.', 'fw' ); ?></p>
		<ul class="subsubsub fw-chat-subtabs">
			<?php $i = 0; foreach ( $tabs as $id => $tab ) : ?>
				<li><a href="#<?php echo esc_attr( $id ); ?>" data-tab="<?php echo esc_attr( $id ); ?>"<?php echo 0 === $i ? ' class="current"' : ''; ?>><?php echo esc_html( $tab['title'] ); ?></a><?php echo ++$i < count( $tabs ) ? ' |' : ''; ?></li>
			<?php endforeach; ?>
		</ul>
		<br class="clear">
		<form method="post" action="" class="fw-chat-settings" enctype="multipart/form-data">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="fw_chat_settings_save" value="1">
			<input type="hidden" name="fw_chat_subtab" value="">
			<?php $first = true; foreach ( $tabs as $id => $tab ) : ?>
				<div class="fw-chat-panel<?php echo $first ? ' is-active' : ''; ?>" id="panel-<?php echo esc_attr( $id ); ?>">
					<?php echo fw()->backend->render_options( $tab['options'], $values ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				</div>
			<?php $first = false; endforeach; ?>
			<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save Changes', 'fw' ); ?></button></p>
		</form>
		<script>
		( function () {
			var links = document.querySelectorAll( '.fw-chat-subtabs a' ), field = document.querySelector( '[name="fw_chat_subtab"]' );
			function show( id ) {
				var ok = document.getElementById( 'panel-' + id );
				if ( ! ok ) { return; }
				document.querySelectorAll( '.fw-chat-panel' ).forEach( function ( p ) { p.classList.toggle( 'is-active', p === ok ); } );
				links.forEach( function ( a ) { a.classList.toggle( 'current', a.getAttribute( 'data-tab' ) === id ); } );
				field.value = id;
			}
			links.forEach( function ( a ) {
				a.addEventListener( 'click', function ( e ) { e.preventDefault(); show( a.getAttribute( 'data-tab' ) ); history.replaceState( null, '', '#' + a.getAttribute( 'data-tab' ) ); } );
			} );
			if ( location.hash ) { show( location.hash.slice( 1 ) ); }
		}() );
		</script>
		<?php
	}
}
