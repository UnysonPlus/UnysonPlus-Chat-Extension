<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Chat extension.
 *
 * A floating, multi-channel contact button rendered site-wide. Its settings are
 * injected as a "Chat Button" sub-tab into Theme Settings → Site-wide UX (values stored
 * theme-scoped), via two hooks so the placement is identical whether or not the Animation
 * Engine is active:
 *   - `unysonplus_site_wide_ux_tabs`   — the theme's own Site-wide UX tab (engine inactive)
 *   - `upw_anim_engine_module_tabs`    — the engine's Site-wide UX tab (engine active)
 *
 * The frontend button is rendered on wp_footer: one active channel → a direct deep-link;
 * two or more → a launcher the visitor picks a channel from. Assets live under static/ and
 * enqueue only on the front end when the button will actually show.
 */
class FW_Extension_Chat extends FW_Extension {

	/**
	 * @internal
	 */
	public function _init() {
		// Inject the settings sub-tab into Site-wide UX (both host paths).
		add_filter( 'unysonplus_site_wide_ux_tabs', array( $this, '_inject_settings_subtab' ) );
		add_filter( 'upw_anim_engine_module_tabs', array( $this, '_inject_settings_subtab' ) );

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
		 * Filters the Chat Button settings. Add fields for a channel of your own to
		 * $options['chat_button']['inner-options']; read them back with FW_Extension_Chat::get_option().
		 */
		return (array) apply_filters( 'fw_ext_chat_settings_fields', $options, $this );
	}

	/**
	 * The Site-wide UX sub-tab: tab → box → the chat_button multi. Shared by both
	 * injection filters so the tab looks the same in either host.
	 *
	 * @return array
	 */
	public function get_settings_subtab() {
		return array(
			'chat_button_tab' => array(
				'title'   => __( 'Chat Button', 'fw' ),
				'type'    => 'tab',
				'options' => array(
					'chat_button_box' => array(
						'title'   => __( 'Floating Chat / Contact Button', 'fw' ),
						'type'    => 'box',
						'options' => $this->get_settings_fields(),
					),
				),
			),
		);
	}

	/**
	 * Filter callback — append the chat sub-tab to a Site-wide UX sub-tabs array.
	 *
	 * @param array $tabs
	 * @return array
	 */
	public function _inject_settings_subtab( $tabs ) {
		if ( ! is_array( $tabs ) ) {
			return $tabs;
		}
		return array_merge( $tabs, $this->get_settings_subtab() );
	}

	/**
	 * Read one chat option from the theme-scoped `chat_button` multi bucket.
	 * Normalizes switch bools (stored as true/false inside a multi) back to 'yes'/'no'.
	 *
	 * @param string $key
	 * @param mixed  $default
	 * @return mixed
	 */
	public function get_option( $key, $default = '' ) {
		if ( ! function_exists( 'fw_get_db_settings_option' ) ) {
			return $default;
		}
		$bucket = fw_get_db_settings_option( 'chat_button', array() );
		if ( is_array( $bucket ) && array_key_exists( $key, $bucket ) ) {
			$val = $bucket[ $key ];
			if ( $val !== null && $val !== '' ) {
				if ( is_bool( $val ) ) {
					return $val ? 'yes' : 'no';
				}
				return $val;
			}
		}
		return $default;
	}

	/* ------------------------------------------------------------------ *
	 * Channels
	 * ------------------------------------------------------------------ */

	public function is_enabled() {
		return $this->get_option( 'chat_enable' ) === 'yes';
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
	 * Inline CSS for the configured button colors (background + icon/text).
	 *
	 * @return string
	 */
	private function build_color_css() {
		$bg = $this->color_to_css( $this->get_option( 'chat_bg_color', '' ) );
		$fg = $this->color_to_css( $this->get_option( 'chat_text_color', '' ) );
		$decls = array();
		if ( $bg !== '' ) {
			$decls[] = 'background-color:' . $bg;
		}
		if ( $fg !== '' ) {
			$decls[] = 'color:' . $fg;
		}
		return $decls ? '.upw-chat-float{' . implode( ';', $decls ) . '}' : '';
	}

	/* ------------------------------------------------------------------ *
	 * Frontend
	 * ------------------------------------------------------------------ */

	public function _action_enqueue() {
		if ( ! $this->is_enabled() || count( $this->get_channels() ) === 0 ) {
			return;
		}

		wp_enqueue_style(
			'fw-ext-chat',
			$this->locate_css_URI( 'style' ),
			array(),
			$this->manifest->get_version()
		);

		$color_css = $this->build_color_css();
		if ( $color_css !== '' ) {
			wp_add_inline_style( 'fw-ext-chat', $color_css );
		}

		// Only the multi-channel launcher needs JS; harmless no-op otherwise.
		wp_enqueue_script(
			'fw-ext-chat',
			$this->locate_js_URI( 'chat-button' ),
			array(),
			$this->manifest->get_version(),
			true
		);
	}

	public function _action_render() {
		if ( ! $this->is_enabled() ) {
			return;
		}
		$channels = $this->get_channels();
		if ( empty( $channels ) ) {
			return;
		}

		$position = $this->get_option( 'chat_position', 'right' );
		$position = ( $position === 'left' ) ? 'left' : 'right';

		echo $this->render_view( 'button', array( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			'channels' => $channels,
			'position' => $position,
			'label'    => trim( (string) $this->get_option( 'chat_label', '' ) ),
			'ext'      => $this,
		) );
	}

	/**
	 * Inline single-path glyph for a channel. Simple icons keep the DOM clean and
	 * inherit currentColor.
	 *
	 * @param string $channel wa|fb|tg|sms|email|custom (or a key a `fw_ext_chat_channel_svg` filter handles)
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
		);
		$d = isset( $paths[ $channel ] ) ? $paths[ $channel ] : $paths['custom'];
		return '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="' . $d . '"/></svg>';
	}
}
