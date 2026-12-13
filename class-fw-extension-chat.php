<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Chat extension.
 *
 * A floating chat / contact button rendered site-wide, in one of two modes:
 *   - Channels: the button links to WhatsApp, Messenger, Telegram, SMS, email or any URL (one
 *     channel → a direct deep-link; several → a chooser).
 *   - Live chat: the button opens a chat window on the site. Visitors write; the team answers from
 *     the Chat menu item → Inbox. The link channels are offered under the message box.
 *
 * Settings live on their own page, the top-level Chat menu item (FW_Chat_Admin), stored site-wide in the
 * extension's settings so they survive a theme switch. Until 1.0.6 they were a sub-tab of Theme
 * Settings → Site-wide UX (theme-scoped); the first load after the update copies those values
 * over once, and the old sub-tab now only points to the new page.
 */
class FW_Extension_Chat extends FW_Extension {

	const MOVED_FLAG = 'fw_ext_chat_settings_moved';

	/** @var array|null this request's settings */
	private $values = null;

	/**
	 * @internal
	 */
	public function _init() {
		$dir = dirname( __FILE__ ) . '/includes/';
		require_once $dir . 'class-fw-chat-store.php';
		require_once $dir . 'class-fw-chat-rest.php';
		require_once $dir . 'class-fw-chat-admin.php';
		require_once $dir . 'class-fw-chat-transfer.php';
		require_once $dir . 'ai-abilities.php';

		FW_Chat_Store::init();
		FW_Chat_Rest::init();
		new FW_Chat_Admin( $this );

		add_action( 'init', array( $this, '_maybe_move_settings' ), 20 );

		// The old Theme Settings sub-tab stays as a signpost to the new page.
		add_filter( 'unysonplus_site_wide_ux_tabs', array( $this, '_inject_signpost_subtab' ) );
		add_filter( 'upw_anim_engine_module_tabs', array( $this, '_inject_signpost_subtab' ) );

		if ( ! is_admin() ) {
			add_action( 'wp_enqueue_scripts', array( $this, '_action_enqueue' ) );
			add_action( 'wp_footer', array( $this, '_action_render' ), 18 );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Settings
	 * ------------------------------------------------------------------ */

	/**
	 * The `chat_button` multi container (leaf fields). Loaded from includes/chat-fields.php.
	 *
	 * @return array
	 */
	public function get_settings_fields() {
		$options = array();
		$file    = $this->locate_path( '/includes/chat-fields.php' );
		if ( $file ) {
			require $file; // sets $options
		}
		/**
		 * Filters the Chat settings. Add fields for a channel of your own to
		 * $options['chat_button']['inner-options']; read them back with FW_Extension_Chat::get_option().
		 */
		return (array) apply_filters( 'fw_ext_chat_settings_fields', $options, $this );
	}

	/**
	 * The settings page's tabs (tab → box → leaves), grouped by field key.
	 *
	 * @return array
	 */
	public function get_settings_tabs() {
		$fields = $this->get_settings_fields();
		$leaves = isset( $fields['chat_button']['inner-options'] ) ? (array) $fields['chat_button']['inner-options'] : array();
		// Tab order: the button, then what it opens (Live chat), then the channels and the AI channel.
		$groups = array( 'button' => array(), 'live' => array(), 'channels' => array(), 'ai' => array() );
		$look   = array( 'chat_enable', 'chat_label', 'chat_position', 'chat_bg_color', 'chat_text_color' );
		foreach ( $leaves as $key => $opt ) {
			if ( in_array( $key, $look, true ) ) {
				$groups['button'][ $key ] = $opt;
			} elseif ( strpos( $key, 'chat_live_' ) === 0 ) {
				$groups['live'][ $key ] = $opt;
			} elseif ( strpos( $key, 'chat_ai_' ) === 0 ) {
				$groups['ai'][ $key ] = $opt;
			} else {
				$groups['channels'][ $key ] = $opt;
			}
		}
		$titles = array(
			'button'   => __( 'Button', 'fw' ),
			'channels' => __( 'Channels', 'fw' ),
			'live'     => __( 'Live chat', 'fw' ),
			'ai'       => __( 'AI assistant', 'fw' ),
		);
		$tabs = array();
		foreach ( $groups as $id => $opts ) {
			if ( ! $opts ) {
				continue;
			}
			$tabs[ 'chat_tab_' . $id ] = array(
				'title'   => $titles[ $id ],
				'type'    => 'tab',
				'options' => array(
					'chat_box_' . $id => array(
						'title'   => $titles[ $id ],
						'type'    => 'box',
						'options' => $opts,
					),
				),
			);
		}
		return $tabs;
	}

	/**
	 * Every setting's value for this request (site-wide store; before the one-time move, the old
	 * theme-scoped Theme Settings values).
	 *
	 * @return array
	 */
	public function get_values() {
		if ( $this->values === null ) {
			if ( get_option( 'fw_ext_settings_options:' . $this->get_name(), null ) !== null ) {
				$this->values = (array) fw_get_db_ext_settings_option( $this->get_name() );
			} else {
				$bucket       = function_exists( 'fw_get_db_settings_option' ) ? fw_get_db_settings_option( 'chat_button', array() ) : array();
				$this->values = is_array( $bucket ) ? $bucket : array();
			}
		}
		return $this->values;
	}

	/** Forget this request's cached values (after a save). */
	public function flush_values() {
		$this->values = null;
	}

	/**
	 * Read one chat setting. Switches come back as 'yes' / 'no'.
	 *
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	public function get_option( $key, $default = '' ) {
		$values = $this->get_values();
		if ( array_key_exists( $key, $values ) ) {
			$val = $values[ $key ];
			if ( $val !== null && $val !== '' ) {
				if ( is_bool( $val ) ) {
					return $val ? 'yes' : 'no';
				}
				return $val;
			}
		}
		return $default;
	}

	/**
	 * Save settings (merged over the current ones).
	 *
	 * @param array $values
	 */
	public function save_values( array $values ) {
		$values  = $this->normalize_values( $values );
		$current = get_option( 'fw_ext_settings_options:' . $this->get_name(), null ) !== null
			? (array) fw_get_db_ext_settings_option( $this->get_name() )
			: array();
		fw_set_db_ext_settings_option( $this->get_name(), null, array_merge( $current, $values ) );
		$this->flush_values();
	}

	/**
	 * Switch fields store their own choice values (true / false); accept "yes" / "no" too, as the
	 * old Theme Settings store, the AI tools and hand-written imports may send them.
	 *
	 * @param array $values
	 * @return array
	 */
	public function normalize_values( array $values ) {
		foreach ( fw_extract_only_options( $this->get_settings_tabs() ) as $id => $opt ) {
			if ( ! array_key_exists( $id, $values ) || ( $opt['type'] ?? '' ) !== 'switch' ) {
				continue;
			}
			$left  = array_key_exists( 'left-choice', $opt ) ? $opt['left-choice']['value'] : false;
			$right = array_key_exists( 'right-choice', $opt ) ? $opt['right-choice']['value'] : true;
			$v     = $values[ $id ];
			if ( $v === $left || $v === $right ) {
				continue;
			}
			$on            = in_array( is_string( $v ) ? strtolower( $v ) : $v, array( true, 1, '1', 'yes', 'on', 'true' ), true );
			$values[ $id ] = $on ? $right : $left;
		}
		return $values;
	}

	/**
	 * One-time copy of the old Theme Settings → Site-wide UX → Chat Button values into the
	 * extension's own site-wide settings.
	 *
	 * @internal
	 */
	public function _maybe_move_settings() {
		if ( get_option( self::MOVED_FLAG ) ) {
			return;
		}
		update_option( self::MOVED_FLAG, gmdate( 'c' ), false );
		if ( get_option( 'fw_ext_settings_options:' . $this->get_name(), null ) !== null || ! function_exists( 'fw_get_db_settings_option' ) ) {
			return;
		}
		$bucket = fw_get_db_settings_option( 'chat_button', array() );
		if ( ! is_array( $bucket ) || ! $bucket ) {
			return;
		}
		$this->save_values( $bucket );
	}

	/**
	 * Theme Settings → Site-wide UX → Chat Button: a pointer to the new page.
	 *
	 * @param array $tabs
	 * @return array
	 * @internal
	 */
	public function _inject_signpost_subtab( $tabs ) {
		if ( ! is_array( $tabs ) ) {
			return $tabs;
		}
		$url = FW_Chat_Admin::page_url( 'settings' );
		return array_merge( $tabs, array(
			'chat_button_tab' => array(
				'title'   => __( 'Chat Button', 'fw' ),
				'type'    => 'tab',
				'options' => array(
					'chat_moved_note' => array(
						'type'  => 'html',
						'label' => __( 'Chat', 'fw' ),
						'value' => '',
						'html'  => '<p style="margin-top:0">' . esc_html__( 'The chat button and its live chat now have their own page, so their settings stay the same when you change theme.', 'fw' ) . '</p>'
							. '<p><a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Open Chat', 'fw' ) . '</a></p>',
					),
				),
			),
		) );
	}

	/* ------------------------------------------------------------------ *
	 * Channels
	 * ------------------------------------------------------------------ */

	public function is_enabled() {
		return $this->get_option( 'chat_enable' ) === 'yes';
	}

	/** @return bool The button opens the on-site chat window. */
	public function live_enabled() {
		return $this->get_option( 'chat_live_enable' ) === 'yes';
	}

	/**
	 * Ordered list of ACTIVE channels. Each: [ key, name, url, external (bool) ], or — for a
	 * channel that opens something on the page instead of a link — [ key, name, action ], which
	 * renders as a button that fires the `upw-chat:action` DOM event (detail: { action }).
	 * A channel is skipped when its switch is off or its address/handle is empty.
	 *
	 * @return array
	 */
	public function get_channels() {
		$out = array();

		// WhatsApp — https://wa.me/<digits>?text=<msg>
		if ( $this->get_option( 'chat_wa_enable' ) === 'yes' ) {
			$num = preg_replace( '/\D+/', '', (string) $this->get_option( 'chat_wa_number', '' ) );
			if ( $num !== '' ) {
				$url = 'https://wa.me/' . $num;
				$msg = trim( (string) $this->get_option( 'chat_wa_message', '' ) );
				if ( $msg !== '' ) {
					$url .= '?text=' . rawurlencode( $msg );
				}
				$out[] = array( 'key' => 'wa', 'name' => __( 'WhatsApp', 'fw' ), 'url' => $url, 'external' => true );
			}
		}

		// Messenger — https://m.me/<username>
		if ( $this->get_option( 'chat_fb_enable' ) === 'yes' ) {
			$u = ltrim( trim( (string) $this->get_option( 'chat_fb_username', '' ) ), '@/' );
			if ( $u !== '' ) {
				$out[] = array( 'key' => 'fb', 'name' => __( 'Messenger', 'fw' ), 'url' => 'https://m.me/' . rawurlencode( $u ), 'external' => true );
			}
		}

		// Telegram — https://t.me/<username>
		if ( $this->get_option( 'chat_tg_enable' ) === 'yes' ) {
			$u = ltrim( trim( (string) $this->get_option( 'chat_tg_username', '' ) ), '@/' );
			if ( $u !== '' ) {
				$out[] = array( 'key' => 'tg', 'name' => __( 'Telegram', 'fw' ), 'url' => 'https://t.me/' . rawurlencode( $u ), 'external' => true );
			}
		}

		// SMS — sms:<number>
		if ( $this->get_option( 'chat_sms_enable' ) === 'yes' ) {
			$num = trim( (string) $this->get_option( 'chat_sms_number', '' ) );
			if ( $num !== '' ) {
				$clean = preg_replace( '/[^\d+]/', '', $num );
				$out[] = array( 'key' => 'sms', 'name' => __( 'Text message', 'fw' ), 'url' => 'sms:' . $clean, 'external' => false );
			}
		}

		// Email — mailto:<address>?subject=<subject>
		if ( $this->get_option( 'chat_email_enable' ) === 'yes' ) {
			$addr = trim( (string) $this->get_option( 'chat_email_address', '' ) );
			if ( is_email( $addr ) ) {
				$url  = 'mailto:' . antispambot( $addr );
				$subj = trim( (string) $this->get_option( 'chat_email_subject', '' ) );
				if ( $subj !== '' ) {
					$url .= '?subject=' . rawurlencode( $subj );
				}
				$out[] = array( 'key' => 'email', 'name' => __( 'Email', 'fw' ), 'url' => $url, 'external' => false );
			}
		}

		// Custom — any URL / protocol link
		if ( $this->get_option( 'chat_custom_enable' ) === 'yes' ) {
			$url = trim( (string) $this->get_option( 'chat_custom_url', '' ) );
			if ( $url !== '' ) {
				$name = trim( (string) $this->get_option( 'chat_custom_label', '' ) );
				if ( $name === '' ) {
					$name = __( 'Chat', 'fw' );
				}
				$is_http  = (bool) preg_match( '#^https?://#i', $url );
				$external = $is_http && ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) );
				$out[] = array( 'key' => 'custom', 'name' => $name, 'url' => $url, 'external' => $external );
			}
		}

		/** Filters the active chat channels (add, remove or reorder; see the shape above). */
		$out = apply_filters( 'fw_ext_chat_channels', $out, $this );
		return is_array( $out ) ? array_values( $out ) : array();
	}

	/** @return bool The button has something to show. */
	private function should_render() {
		// Not on the Live Editor's canvas: the bubble would sit over the editor's own tools.
		if ( function_exists( 'fw_live_editor_is_canvas' ) && fw_live_editor_is_canvas() ) {
			return false;
		}
		return $this->is_enabled() && ( $this->live_enabled() || count( $this->get_channels() ) > 0 );
	}

	/* ------------------------------------------------------------------ *
	 * Colors
	 * ------------------------------------------------------------------ */

	/**
	 * Resolve a compact preset-color value ({predefined,custom}) to a CSS color string.
	 * Uses the theme helper when present; otherwise resolves locally so the extension
	 * still works on another theme.
	 *
	 * @param mixed $value
	 * @return string
	 */
	private function color_to_css( $value ) {
		if ( function_exists( 'unysonplus_preset_color_to_css' ) ) {
			return unysonplus_preset_color_to_css( $value );
		}
		if ( is_array( $value ) ) {
			if ( ! empty( $value['predefined'] ) ) {
				$slug = preg_replace( '/^(?:text|bg)-/', '', (string) $value['predefined'] );
				$slug = preg_replace( '/[^a-z0-9\-]/', '', strtolower( $slug ) );
				return $slug !== '' ? 'var(--color-' . $slug . ')' : '';
			}
			return ! empty( $value['custom'] ) ? (string) $value['custom'] : '';
		}
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Inline CSS for the configured button colors (background + icon/text). The live chat window
	 * uses the same colours for its header and the visitor's messages.
	 *
	 * @return string
	 */
	private function build_color_css() {
		$bg  = $this->color_to_css( $this->get_option( 'chat_bg_color', '' ) );
		$fg  = $this->color_to_css( $this->get_option( 'chat_text_color', '' ) );
		$css = '';
		if ( $bg !== '' ) {
			$css .= '.upw-chat{--upw-chat-accent:' . $bg . '}';
		}
		if ( $fg !== '' ) {
			$css .= '.upw-chat{--upw-chat-on-accent:' . $fg . '}';
		}
		return $css;
	}

	/* ------------------------------------------------------------------ *
	 * Frontend
	 * ------------------------------------------------------------------ */

	public function _action_enqueue() {
		if ( ! $this->should_render() ) {
			return;
		}
		$ver = $this->manifest->get_version();

		wp_enqueue_style( 'fw-ext-chat', $this->locate_css_URI( 'style' ), array(), $ver );
		$color_css = $this->build_color_css();
		if ( $color_css !== '' ) {
			wp_add_inline_style( 'fw-ext-chat', $color_css );
		}

		// The chooser / action-channel script (harmless when there is nothing to toggle).
		wp_enqueue_script( 'fw-ext-chat', $this->locate_js_URI( 'chat-button' ), array(), $ver, true );

		if ( $this->live_enabled() ) {
			wp_enqueue_script( 'fw-ext-chat-live', $this->locate_js_URI( 'live-chat' ), array( 'fw-ext-chat' ), $ver, true );
			wp_localize_script( 'fw-ext-chat-live', 'upwLiveChat', array(
				'sendUrl'    => rest_url( FW_Chat_Rest::NS . '/send' ),
				'pollUrl'    => rest_url( FW_Chat_Rest::NS . '/poll' ),
				'contactUrl' => rest_url( FW_Chat_Rest::NS . '/contact' ),
				'askEmail'   => (string) $this->get_option( 'chat_live_ask_email', 'away' ),
				'greeting'   => trim( (string) $this->get_option( 'chat_live_greeting', '' ) ),
				'l10n'       => array(
					'you'          => __( 'You', 'fw' ),
					'team'         => __( 'Team', 'fw' ),
					'error'        => __( 'Your message could not be sent. Please try again.', 'fw' ),
					'emailAsk'     => __( 'We may not be at our desk right now. Leave your email and we will send the answer there too.', 'fw' ),
					'emailLabel'   => __( 'Your email', 'fw' ),
					'nameLabel'    => __( 'Your name (optional)', 'fw' ),
					'emailSave'    => __( 'Send me the reply', 'fw' ),
					'emailSkip'    => __( 'No thanks', 'fw' ),
					'emailThanks'  => __( 'Thanks! We will reply here and by email.', 'fw' ),
					'emailInvalid' => __( 'Please enter a valid email address.', 'fw' ),
					'closed'       => __( 'This conversation has ended. Send a new message to start another.', 'fw' ),
				),
			) );
		}
	}

	public function _action_render() {
		if ( ! $this->should_render() ) {
			return;
		}

		$position = $this->get_option( 'chat_position', 'right' );
		$position = ( $position === 'left' ) ? 'left' : 'right';
		$label    = trim( (string) $this->get_option( 'chat_label', '' ) );

		// The email channel's address is already scrambled with antispambot(). Behind Cloudflare,
		// Email Obfuscation would scramble it again and add its decoder script to every page in
		// the <head>, where it blocks the first paint. These markers tell it to leave the widget alone.
		echo "<!--email_off-->\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$this->render_widget( $position, $label );
		echo "<!--/email_off-->\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * @param string $position 'left' | 'right'.
	 * @param string $label    Button label (may be empty).
	 */
	private function render_widget( $position, $label ) {
		if ( $this->live_enabled() ) {
			echo $this->render_view( 'live', array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				'channels'       => $this->get_channels(),
				'position'       => $position,
				'label'          => $label,
				'title'          => trim( (string) $this->get_option( 'chat_live_title', __( 'Chat with us', 'fw' ) ) ),
				'subtitle'       => trim( (string) $this->get_option( 'chat_live_subtitle', '' ) ),
				'channels_label' => trim( (string) $this->get_option( 'chat_live_channels_label', __( 'Or chat through', 'fw' ) ) ),
				'ext'            => $this,
			) );
			return;
		}

		echo $this->render_view( 'button', array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'channels' => $this->get_channels(),
			'position' => $position,
			'label'    => $label,
			'ext'      => $this,
		) );
	}

	/**
	 * Inline single-path glyph for a channel. Simple icons keep the DOM clean and
	 * inherit currentColor.
	 *
	 * @param string $channel wa|fb|tg|sms|email|custom|send (or a key a `fw_ext_chat_channel_svg` filter handles)
	 * @return string
	 */
	public function svg( $channel ) {
		/** Filters a channel's inline icon SVG; return a non-empty string to supply one for a custom channel key. */
		$custom = apply_filters( 'fw_ext_chat_channel_svg', '', $channel );
		if ( is_string( $custom ) && $custom !== '' ) {
			return $custom;
		}
		$paths = array(
			'wa'     => 'M12 2a10 10 0 0 0-8.5 15.2L2 22l4.9-1.3A10 10 0 1 0 12 2zm0 18a8 8 0 0 1-4.1-1.1l-.3-.2-2.9.8.8-2.8-.2-.3A8 8 0 1 1 12 20zm4.4-6c-.2-.1-1.4-.7-1.6-.8s-.4-.1-.5.1-.6.8-.8 1-.3.2-.5.1a6.5 6.5 0 0 1-1.9-1.2 7.2 7.2 0 0 1-1.3-1.7c-.1-.2 0-.4.1-.5l.4-.4c.1-.2.2-.3.2-.4a.5.5 0 0 0 0-.5l-.7-1.7c-.2-.5-.4-.4-.5-.4h-.5a.9.9 0 0 0-.7.3A2.8 2.8 0 0 0 6.7 11a5 5 0 0 0 1 2.6 11 11 0 0 0 4.4 3.9c1.6.7 1.9.6 2.3.5a2.5 2.5 0 0 0 1.6-1.1 2 2 0 0 0 .1-1.1c0-.1-.2-.2-.4-.3z',
			'fb'     => 'M12 2C6.5 2 2 6.1 2 11.2c0 2.9 1.4 5.5 3.7 7.2V22l3.4-1.9c.9.3 1.9.4 2.9.4 5.5 0 10-4.1 10-9.3S17.5 2 12 2zm1 12.5-2.6-2.7-4.9 2.7 5.4-5.7 2.6 2.7 4.8-2.7-5.3 5.7z',
			'tg'     => 'M21.9 4.3 2.9 11.6c-.9.4-.9 1.3-.1 1.5l4.8 1.5 1.8 5.7c.2.6.4.8.9.8s.7-.2 1-.5l2.3-2.2 4.7 3.5c.9.5 1.5.2 1.7-.8l3-14c.3-1.3-.5-1.9-1.4-1.5zM9.5 14.6l9.1-5.7c.4-.3.8-.1.5.2l-7.4 6.7-.3 3.1z',
			'sms'    => 'M4 4h16a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H8l-5 4V6a2 2 0 0 1 2-2zm3 5v2h2V9H7zm4 0v2h2V9h-2zm4 0v2h2V9h-2z',
			'email'  => 'M3 5h18a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm9 7 8-5H4l8 5zm0 2L4 9v8h16V9l-8 5z',
			'custom' => 'M20 2H4a2 2 0 0 0-2 2v18l4-4h14a2 2 0 0 0 2-2V4a2 2 0 0 0-2-2zM7 9h10v2H7V9zm0 4h7v2H7v-2z',
			'send'   => 'M3.4 20.4 21 12 3.4 3.6 3.4 10l12.6 2-12.6 2z',
			'close'  => 'M19 6.4 17.6 5 12 10.6 6.4 5 5 6.4 10.6 12 5 17.6 6.4 19 12 13.4 17.6 19 19 17.6 13.4 12z',
		);
		$d = isset( $paths[ $channel ] ) ? $paths[ $channel ] : $paths['custom'];
		return '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="' . $d . '"/></svg>';
	}
}
