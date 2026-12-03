<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Chat extension — settings (Chat), stored site-wide in the extension's settings
 * (fw_ext_settings_options:chat), so they survive a theme switch.
 *
 * The fields come from includes/chat-fields.php through the `fw_ext_chat_settings_fields` filter
 * (other extensions add theirs there, e.g. the AI Assistant's channel) and are grouped into the
 * page's tabs by key: chat_live_* → Live chat, chat_ai_* → AI assistant, the button's own look →
 * Button, everything else → Channels.
 */

$chat    = fw_ext( 'chat' );
$options = $chat ? $chat->get_settings_tabs() : array();
