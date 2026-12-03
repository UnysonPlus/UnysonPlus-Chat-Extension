<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

$manifest = [];

$manifest['name']        = __( 'Chat', 'fw' );
$manifest['slug']        = 'unysonplus-chat';
$manifest['description'] = __(
	'A floating, multi-channel contact button rendered site-wide — let visitors reach you on WhatsApp, Messenger, Telegram, SMS, Email or any custom link. Or switch on Live chat: the button opens a chat window on your site and you answer from the Chat inbox in the admin menu, with the other channels offered under the message box. Settings and inbox: the Chat item in the admin menu. Ships inactive — activate it here when you want it.',
	'fw'
);

$manifest['version']     = '1.0.11';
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
 * 1.0.6 - Live chat and its own page. With Live chat on, the button opens a chat window
 *         on the site: visitors write without leaving the page, the team answers from
 *         Unyson+ → Chat → Inbox (conversations listed as "Visitor 12" with a partly
 *         hidden IP, the page, browser and any email given), and the link channels stay
 *         offered under the message box ("Or chat through"). Visitors can leave an email
 *         so a reply reaches them after they have left; the team gets an email about new
 *         messages. Stored in two tables (upw_chat_threads, upw_chat_messages) with
 *         retention, WordPress personal-data export / erase, rate limits and a honeypot.
 *         REST namespace unysonplus-chat/v1; AI abilities chat-settings,
 *         chat-settings-update, chat-conversations and chat-reply; Import / Export of
 *         conversations (CSV) and everything (JSON). The settings moved from Theme
 *         Settings → Site-wide UX → Chat Button (theme-scoped, lost on a theme switch) to
 *         Unyson+ → Chat → Settings (site-wide), copied over once on the first load;
 *         new filters fw_ext_chat_capability and fw_ext_chat_visitor_ip.
 *
 * 1.0.4 - Extension points for other channels. Filters fw_ext_chat_channels (add, remove
 *         or reorder channels), fw_ext_chat_settings_fields (add settings to the Chat
 *         Button tab) and fw_ext_chat_channel_svg (an icon for a custom channel key). A
 *         channel may be an ACTION instead of a link ({ key, name, action }): it renders
 *         as a button and fires the `upw-chat:action` DOM event ({ action, trigger }) so
 *         on-page features such as an assistant window can open from the chat button.
 */
