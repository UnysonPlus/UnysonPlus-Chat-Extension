<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Chat extension — settings fields.
 *
 * Returns the `chat_button` multi container with every button, channel and live chat
 * option (the shape other extensions extend through `fw_ext_chat_settings_fields`).
 * FW_Extension_Chat::get_settings_tabs() splits the leaves into the tabs of
 * Chat → Settings; values are stored site-wide in the extension's settings
 * and read with FW_Extension_Chat::get_option().
 *
 * @var array $options
 */

$options = [
	'chat_button' => [
		'type'          => 'multi',
		'label'         => false,
		'inner-options' => [

			/* ---- Global button settings ---- */
			'chat_enable' => [
				'label' => __( 'Enable', 'fw' ),
				'desc'  => __( 'Show a floating chat / contact button on every page. It appears once Live chat or at least one channel is turned on.', 'fw' ),
				'type'  => 'switch',
				'value' => 'no',
			],
			'chat_label' => [
				'label' => __( 'Button label', 'fw' ),
				'desc'  => __( 'Text shown next to the icon on the floating button, e.g. "Chat with the host". Leave empty for icon-only.', 'fw' ),
				'type'  => 'text',
				'value' => __( 'Chat with us', 'fw' ),
			],
			'chat_position' => [
				'label'   => __( 'Position', 'fw' ),
				'type'    => 'radio',
				'value'   => 'right',
				'choices' => [
					'right' => __( 'Bottom-right', 'fw' ),
					'left'  => __( 'Bottom-left', 'fw' ),
				],
			],
			'chat_bg_color' => function_exists( 'sc_color_field_compact' )
				? sc_color_field_compact( [ 'label' => __( 'Background color', 'fw' ), 'kind' => 'bg' ] )
				: [ 'label' => __( 'Background color', 'fw' ), 'type' => 'color-picker', 'value' => '' ],
			'chat_text_color' => function_exists( 'sc_color_field_compact' )
				? sc_color_field_compact( [ 'label' => __( 'Icon / text color', 'fw' ), 'kind' => 'text' ] )
				: [ 'label' => __( 'Icon / text color', 'fw' ), 'type' => 'color-picker', 'value' => '#ffffff' ],

			/* ---- WhatsApp ---- */
			'chat_wa_enable' => [
				'label' => __( 'WhatsApp', 'fw' ),
				'desc'  => __( 'Offer WhatsApp as a chat channel.', 'fw' ),
				'type'  => 'switch',
				'value' => 'no',
			],
			'chat_wa_number' => [
				'label' => __( 'WhatsApp number', 'fw' ),
				'desc'  => __( 'Full international number, digits only (e.g. 6281234567890). No "+", spaces or dashes.', 'fw' ),
				'type'  => 'text',
				'value' => '',
			],
			'chat_wa_message' => [
				'label' => __( 'WhatsApp prefilled message', 'fw' ),
				'desc'  => __( 'Optional message pre-typed for the visitor when the chat opens.', 'fw' ),
				'type'  => 'textarea',
				'value' => '',
			],

			/* ---- Messenger ---- */
			'chat_fb_enable' => [
				'label' => __( 'Messenger', 'fw' ),
				'desc'  => __( 'Offer Facebook Messenger as a chat channel.', 'fw' ),
				'type'  => 'switch',
				'value' => 'no',
			],
			'chat_fb_username' => [
				'label' => __( 'Messenger username', 'fw' ),
				'desc'  => __( 'Your Facebook page username (the part after facebook.com/), e.g. john-doe.', 'fw' ),
				'type'  => 'text',
				'value' => '',
			],

			/* ---- Telegram ---- */
			'chat_tg_enable' => [
				'label' => __( 'Telegram', 'fw' ),
				'desc'  => __( 'Offer Telegram as a chat channel.', 'fw' ),
				'type'  => 'switch',
				'value' => 'no',
			],
			'chat_tg_username' => [
				'label' => __( 'Telegram username', 'fw' ),
				'desc'  => __( 'Your Telegram @username (with or without the @).', 'fw' ),
				'type'  => 'text',
				'value' => '',
			],

			/* ---- SMS ---- */
			'chat_sms_enable' => [
				'label' => __( 'SMS / Text', 'fw' ),
				'desc'  => __( 'Offer SMS text messaging as a chat channel.', 'fw' ),
				'type'  => 'switch',
				'value' => 'no',
			],
			'chat_sms_number' => [
				'label' => __( 'SMS number', 'fw' ),
				'desc'  => __( 'Phone number for text messages, e.g. +14155550100.', 'fw' ),
				'type'  => 'text',
				'value' => '',
			],

			/* ---- Email ---- */
			'chat_email_enable' => [
				'label' => __( 'Email', 'fw' ),
				'desc'  => __( 'Offer email as a contact channel.', 'fw' ),
				'type'  => 'switch',
				'value' => 'no',
			],
			'chat_email_address' => [
				'label' => __( 'Email address', 'fw' ),
				'type'  => 'text',
				'value' => '',
			],
			'chat_email_subject' => [
				'label' => __( 'Email subject', 'fw' ),
				'desc'  => __( 'Optional subject line pre-filled in the visitor\'s email.', 'fw' ),
				'type'  => 'text',
				'value' => '',
			],

			/* ---- Custom link ---- */
			'chat_custom_enable' => [
				'label' => __( 'Custom link', 'fw' ),
				'desc'  => __( 'Offer any other channel (Viber, Slack, a contact page, a live-chat widget URL, …).', 'fw' ),
				'type'  => 'switch',
				'value' => 'no',
			],
			'chat_custom_label' => [
				'label' => __( 'Custom link label', 'fw' ),
				'desc'  => __( 'Name shown for this channel in the chooser, e.g. "Viber".', 'fw' ),
				'type'  => 'text',
				'value' => '',
			],
			'chat_custom_url' => [
				'label' => __( 'Custom link URL', 'fw' ),
				'desc'  => __( 'Full URL (https://…) or protocol link (tel:, viber://…).', 'fw' ),
				'type'  => 'text',
				'value' => '',
			],

			/* ---- Live chat (on your own site) ---- */
			'chat_live_enable' => [
				'label' => __( 'Live chat', 'fw' ),
				'desc'  => __( 'Turn the button into a chat window on your site: visitors type a message and your team answers it from Chat → Inbox. The channels on the Channels tab are still offered under the message box ("Or chat through").', 'fw' ),
				'type'  => 'switch',
				'value' => 'no',
			],
			'chat_live_title' => [
				'label' => __( 'Window title', 'fw' ),
				'type'  => 'text',
				'value' => __( 'Chat with us', 'fw' ),
			],
			'chat_live_subtitle' => [
				'label' => __( 'Reply time', 'fw' ),
				'desc'  => __( 'Shown under the title, e.g. "We usually reply within a few hours".', 'fw' ),
				'type'  => 'text',
				'value' => __( 'We usually reply within a few hours', 'fw' ),
			],
			'chat_live_greeting' => [
				'label' => __( 'Greeting', 'fw' ),
				'desc'  => __( 'The first message visitors see in the window.', 'fw' ),
				'type'  => 'textarea',
				'value' => __( 'Hi! Send us a message and we will answer right here.', 'fw' ),
			],
			'chat_live_channels_label' => [
				'label' => __( 'Other channels label', 'fw' ),
				'desc'  => __( 'Text before the WhatsApp / Messenger / email icons under the message box.', 'fw' ),
				'type'  => 'text',
				'value' => __( 'Or chat through', 'fw' ),
			],
			'chat_live_ask_email' => [
				'label'   => __( 'Ask for an email address', 'fw' ),
				'desc'    => __( 'So you can answer a visitor who has already left: your reply is emailed to them.', 'fw' ),
				'type'    => 'radio',
				'value'   => 'away',
				'choices' => [
					'away'   => __( 'When nobody has the inbox open, or no reply comes within 2 minutes', 'fw' ),
					'always' => __( 'After the first message, always', 'fw' ),
					'never'  => __( 'Never', 'fw' ),
				],
			],
			'chat_live_notify' => [
				'label' => __( 'Email me about new messages', 'fw' ),
				'desc'  => __( 'At most one email per conversation every 15 minutes, and none while someone has the inbox open.', 'fw' ),
				'type'  => 'switch',
				'value' => true,
			],
			'chat_live_notify_email' => [
				'label' => __( 'Send them to', 'fw' ),
				'desc'  => __( 'Leave empty to use the site\'s admin email address. Replies emailed to visitors use it as the reply-to address.', 'fw' ),
				'type'  => 'text',
				'value' => '',
			],
			'chat_live_store_ip' => [
				'label' => __( 'Keep visitors\' IP addresses', 'fw' ),
				'desc'  => __( 'Shown in the inbox next to "Visitor 12" (partly hidden until you click it). Helps spot repeat visitors and spam.', 'fw' ),
				'type'  => 'switch',
				'value' => true,
			],
			'chat_live_retention' => [
				'label' => __( 'Delete conversations after (days)', 'fw' ),
				'desc'  => __( 'Counted from the last message. 0 keeps them until you delete them.', 'fw' ),
				'type'  => 'text',
				'value' => '90',
			],
		],
	],
];
