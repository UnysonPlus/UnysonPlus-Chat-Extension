<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}
/**
 * Live chat view: the floating button + the chat window it opens.
 *
 * @var array             $channels       Active channels (links, or [ key, name, action ] buttons).
 * @var string            $position       'right' | 'left'.
 * @var string            $label          Button label (may be empty).
 * @var string            $title          Window title.
 * @var string            $subtitle       Reply-time line under the title.
 * @var string            $channels_label "Or chat through".
 * @var FW_Extension_Chat $ext
 */

$link_atts = static function ( $ch ) {
	if ( ! empty( $ch['action'] ) ) {
		return ' type="button" data-upw-chat-action="' . esc_attr( $ch['action'] ) . '"';
	}
	$atts = ' href="' . esc_url( $ch['url'] ) . '"';
	if ( ! empty( $ch['external'] ) ) {
		$atts .= ' target="_blank" rel="noopener noreferrer"';
	}
	return $atts;
};
$window_title = $title !== '' ? $title : __( 'Chat with us', 'fw' );
?>
<div class="upw-chat upw-chat--<?php echo esc_attr( $position ); ?> upw-chat--live">

	<section class="upw-live" id="upw-live" role="dialog" aria-modal="false" aria-labelledby="upw-live-title" hidden>
		<header class="upw-live__head">
			<span class="upw-live__avatar"><?php echo $ext->svg( 'custom' ); // phpcs:ignore ?></span>
			<span class="upw-live__heading">
				<strong class="upw-live__title" id="upw-live-title"><?php echo esc_html( $window_title ); ?></strong>
				<?php if ( $subtitle !== '' ) : ?>
					<span class="upw-live__sub"><span class="upw-live__dot" aria-hidden="true"></span><?php echo esc_html( $subtitle ); ?></span>
				<?php endif; ?>
			</span>
			<button type="button" class="upw-live__close" aria-label="<?php esc_attr_e( 'Close chat', 'fw' ); ?>"><?php echo $ext->svg( 'close' ); // phpcs:ignore ?></button>
		</header>

		<div class="upw-live__log" role="log" aria-live="polite"></div>

		<form class="upw-live__form" novalidate>
			<label class="upw-live__sr" for="upw-live-input"><?php esc_html_e( 'Your message', 'fw' ); ?></label>
			<textarea id="upw-live-input" class="upw-live__input" rows="1" maxlength="2000" placeholder="<?php esc_attr_e( 'Type your message…', 'fw' ); ?>"></textarea>
			<input type="text" class="upw-live__hp" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">
			<button type="submit" class="upw-live__send" aria-label="<?php esc_attr_e( 'Send', 'fw' ); ?>"><?php echo $ext->svg( 'send' ); // phpcs:ignore ?></button>
		</form>

		<?php if ( $channels ) : ?>
			<div class="upw-live__channels">
				<?php if ( $channels_label !== '' ) : ?>
					<span class="upw-live__channels-label"><?php echo esc_html( $channels_label ); ?></span>
				<?php endif; ?>
				<?php foreach ( $channels as $ch ) : $tag = empty( $ch['action'] ) ? 'a' : 'button'; ?>
					<<?php echo $tag; ?> class="upw-chat-item upw-chat-item--<?php echo esc_attr( $ch['key'] ); ?>"<?php echo $link_atts( $ch ); // phpcs:ignore ?>>
						<span class="upw-chat-item__icon"><?php echo $ext->svg( $ch['key'] ); // phpcs:ignore ?></span>
						<span class="upw-chat-item__name"><?php echo esc_html( $ch['name'] ); ?></span>
					</<?php echo $tag; ?>>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</section>

	<button type="button" class="upw-chat-float upw-chat-toggle upw-live-toggle"
	        aria-expanded="false" aria-controls="upw-live"
	        aria-label="<?php echo esc_attr( $label !== '' ? $label : $window_title ); ?>">
		<span class="upw-chat-float__icon"><?php echo $ext->svg( 'custom' ); // phpcs:ignore ?></span>
		<?php if ( $label !== '' ) : ?>
			<span class="upw-chat-float__label"><?php echo esc_html( $label ); ?></span>
		<?php endif; ?>
		<span class="upw-live-toggle__badge" hidden></span>
	</button>
</div>
