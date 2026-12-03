<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * AI Assistant abilities for the Chat extension (registered only while the AI Assistant is active).
 *
 *   chat-settings          read every chat setting (button, channels, live chat, AI channel) with its schema
 *   chat-settings-update   change them — validated against the settings page's own definitions
 *   chat-conversations     the live chat inbox, or one conversation with its messages
 *   chat-reply             answer a conversation as the connected user (emailed when the visitor left)
 *
 * Settings writes are snapshotted first, so undo_change reverts them.
 */

if ( ! function_exists( 'fw_ext_chat_ai_register' ) ) :

	/** @return array id => option */
	function fw_ext_chat_ai_schema() {
		$out = array();
		foreach ( fw_extract_only_options( fw_ext( 'chat' )->get_settings_tabs() ) as $id => $opt ) {
			if ( ! in_array( $opt['type'] ?? '', FW_AI_Schema::UI_TYPES, true ) ) {
				$out[ $id ] = $opt;
			}
		}
		return $out;
	}

	function fw_ext_chat_ai_register() {
		if ( ! function_exists( 'fw_ai_register_ability' ) || ! fw_ext( 'chat' ) ) {
			return;
		}

		fw_ai_register_ability( 'chat-settings', array(
			'label'       => __( 'Read the chat settings', 'fw' ),
			'description' => 'The Chat extension settings (Chat → Settings): the floating button (chat_enable, label, position, colours), the channels (WhatsApp, Messenger, Telegram, SMS, email, custom link), the live chat window (chat_live_*: on/off, title, reply time, greeting, email capture, notifications, IP storage, retention days) and the AI channel (chat_ai_*), each with its type, choices and current value. Switches read as "yes" / "no" and accept true / false or "yes" / "no".',
			'permission'  => 'manage_options',
			'readonly'    => true,
			'execute'     => function () {
				$chat = fw_ext( 'chat' );
				$out  = array();
				foreach ( fw_ext_chat_ai_schema() as $id => $opt ) {
					$row = array( 'id' => (string) $id, 'type' => (string) $opt['type'] );
					if ( ! empty( $opt['label'] ) && is_string( $opt['label'] ) ) {
						$row['label'] = wp_strip_all_tags( $opt['label'] );
					}
					if ( in_array( $opt['type'], FW_AI_Schema::CHOICE_TYPES, true ) ) {
						$row['choices'] = array_keys( FW_AI_Schema::flat_choices( $opt['choices'] ?? array() ) );
					}
					$row['value'] = $chat->get_option( $id, $opt['value'] ?? null );
					$out[]        = $row;
				}
				return array( 'settings' => $out, 'page' => FW_Chat_Admin::page_url( 'settings' ) );
			},
		) );

		fw_ai_register_ability( 'chat-settings-update', array(
			'label'       => __( 'Change the chat settings', 'fw' ),
			'description' => 'Changes Chat settings by id (see chat_settings), e.g. { chat_enable: "yes", chat_live_enable: "yes", chat_live_subtitle: "We reply within an hour", chat_wa_enable: "yes", chat_wa_number: "15551234567" }. Validated against the settings page; live on the site immediately; undo with undo_change.',
			'input'       => array( 'values' => array( 'type' => 'object' ) ),
			'required'    => array( 'values' ),
			'permission'  => 'manage_options',
			'idempotent'  => true,
			'execute'     => function ( $in ) {
				$schema = fw_ext_chat_ai_schema();
				$values = fw_ext( 'chat' )->normalize_values( (array) json_decode( wp_json_encode( $in['values'] ), true ) );
				$errors = array();
				foreach ( $values as $k => $v ) {
					if ( ! isset( $schema[ $k ] ) ) {
						$errors[] = sprintf( '%s: not a chat setting (see chat_settings).', $k );
						continue;
					}
					FW_AI_Schema::check_deep( $schema[ $k ], $v, $k, $errors );
				}
				if ( $errors || ! $values ) {
					return new WP_Error( 'fw_chat_ai_invalid', 'Nothing was changed: ' . ( $errors ? implode( ' | ', $errors ) : 'pass values.' ) );
				}
				$rev = fw_ai_snapshot( array( 'options' => array( 'fw_ext_settings_options:chat' ) ), 'unysonplus/chat-settings-update', 'Changed chat settings: ' . implode( ', ', array_keys( $values ) ) );
				fw_ext( 'chat' )->save_values( $values );
				return array( 'ok' => true, 'message' => 'Chat settings saved: ' . implode( ', ', array_keys( $values ) ) . '.', 'undo_revision_id' => $rev );
			},
		) );

		fw_ai_register_ability( 'chat-conversations', array(
			'label'       => __( 'Read live chat conversations', 'fw' ),
			'description' => 'The live chat inbox: without conversation_id, the latest conversations (Visitor N, masked IP, email, page, unread count, last message), filtered by status (open | closed | all) and search; with conversation_id, that conversation\'s messages (sender visitor | agent | system). Reading a conversation marks it read.',
			'input'       => array(
				'conversation_id' => array( 'type' => 'integer' ),
				'status'          => array( 'type' => 'string', 'enum' => array( 'open', 'closed', 'all' ) ),
				'search'          => array( 'type' => 'string' ),
			),
			'permission'  => FW_Chat_Admin::capability(),
			'readonly'    => true,
			'execute'     => function ( $in ) {
				FW_Chat_Store::maybe_install();
				if ( ! empty( $in['conversation_id'] ) ) {
					$t = FW_Chat_Store::thread( (int) $in['conversation_id'] );
					if ( ! $t ) {
						return new WP_Error( 'fw_chat_404', 'No conversation with that id.' );
					}
					FW_Chat_Store::update_thread( (int) $t->id, array( 'unread_agent' => 0 ) );
					$row = FW_Chat_Rest::admin_thread_row( $t );
					unset( $row['ip'] );
					return array(
						'conversation' => $row,
						'messages'     => array_map( function ( $m ) {
							return FW_Chat_Store::public_message( $m, true );
						}, FW_Chat_Store::messages( (int) $t->id ) ),
						'inbox'        => FW_Chat_Admin::page_url( 'inbox', (int) $t->id ),
					);
				}
				$rows = array_map( function ( $t ) {
					$r = FW_Chat_Rest::admin_thread_row( $t );
					unset( $r['ip'] );
					return $r;
				}, FW_Chat_Store::threads( array( 'status' => $in['status'] ?? 'all', 'search' => $in['search'] ?? '', 'limit' => 50 ) ) );
				return array( 'conversations' => $rows, 'unread' => FW_Chat_Store::unread_count() );
			},
		) );

		fw_ai_register_ability( 'chat-reply', array(
			'label'       => __( 'Reply to a chat', 'fw' ),
			'description' => 'Sends a reply in a live chat conversation as the connected user. The visitor sees it in the chat window; if they have left the site and gave an email address, it is emailed too. Show the reply to the person and get their OK before sending: it reaches a real visitor and cannot be unsent.',
			'input'       => array(
				'conversation_id' => array( 'type' => 'integer' ),
				'message'         => array( 'type' => 'string' ),
			),
			'required'    => array( 'conversation_id', 'message' ),
			'permission'  => FW_Chat_Admin::capability(),
			'execute'     => function ( $in ) {
				$r = new WP_REST_Request( 'POST', '/' . FW_Chat_Rest::NS . '/admin/thread/' . (int) $in['conversation_id'] . '/reply' );
				$r->set_url_params( array( 'id' => (int) $in['conversation_id'] ) );
				$r->set_param( 'message', (string) $in['message'] );
				$res = FW_Chat_Rest::admin_reply( $r );
				if ( is_wp_error( $res ) ) {
					return $res;
				}
				$data = $res->get_data();
				return array( 'ok' => true, 'emailed' => ! empty( $data['emailed'] ), 'message' => ! empty( $data['emailed'] ) ? 'Reply sent and emailed to the visitor.' : 'Reply sent; the visitor sees it in the chat window.' );
			},
		) );
	}
	add_action( 'fw_ai_assistant_register_abilities', 'fw_ext_chat_ai_register' );

endif;
