<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}

/**
 * Chat extension — settings fields.
 *
 * Returns the `chat_button` multi container (a storage bucket, like the theme's
 * scroll-to-top `misc_scroll_top`) with all the button + per-channel options. This
 * array is injected as a sub-tab into Theme Settings → Site-wide UX by the extension
 * class (both the engine-inactive theme path and the engine-active path), so the
 * values are stored theme-scoped and read via FW_Extension_Chat::get_option().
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
				'desc'  => __( 'Show a floating chat / contact button on every page. Turn on at least one channel below for it to appear.', 'fw' ),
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
				'desc'  => __( 'Your Facebook page username (the part after facebook.com/), e.g. casauluwatu.', 'fw' ),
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
		],
	],
];
