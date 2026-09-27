<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

$manifest = [];

$manifest['name']        = __( 'Chat', 'fw' );
$manifest['slug']        = 'unysonplus-chat';
$manifest['description'] = __(
	'A floating, multi-channel contact button rendered site-wide — let visitors reach you on WhatsApp, Messenger, Telegram, SMS, Email or any custom link. With one channel active the button is a direct deep-link; with several it becomes a launcher the visitor picks from. Configured under Theme Settings → Site-wide UX → Chat Button. Ships inactive — activate it here when you want it.',
	'fw'
);

$manifest['version']     = '1.0.4';
$manifest['display']     = true;
$manifest['standalone']  = true;

// Extension-card icon (resolved relative to this extension folder).
$manifest['thumbnail']   = 'thumbnail.svg';

// Repository Info
$manifest['github_update'] = 'UnysonPlus/UnysonPlus-Chat-Extension';
$manifest['github_repo']   = 'https://github.com/UnysonPlus/UnysonPlus-Chat-Extension';
$manifest['github_branch'] = 'master';

// Author Info
$manifest['author']     = 'UnysonPlus';
$manifest['author_uri'] = 'https://www.lastimosa.com.ph/unysonplus';

// Meta
$manifest['license']      = 'GPL-2.0-or-later';
$manifest['text_domain']  = 'fw';
$manifest['requires_php'] = '7.4';
$manifest['requires_wp']  = '5.8';

/**
 * Changelog
 * ---------
 * 1.0.4 - Extension points for other channels. Filters fw_ext_chat_channels (add, remove
 *         or reorder channels), fw_ext_chat_settings_fields (add settings to the Chat
 *         Button tab) and fw_ext_chat_channel_svg (an icon for a custom channel key). A
 *         channel may be an ACTION instead of a link ({ key, name, action }): it renders
 *         as a button and fires the `upw-chat:action` DOM event ({ action, trigger }) so
 *         on-page features such as an assistant window can open from the chat button.
 */
