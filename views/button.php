<?php if ( ! defined( 'FW' ) ) {
	die( 'Forbidden' );
}
/**
 * Chat button view.
 *
 * @var array            $channels Active channels: [ key, name, url, external ] or [ key, name, action ].
 * @var string           $position 'right' | 'left'.
 * @var string           $label    Button label (may be empty).
 * @var FW_Extension_Chat $ext      Extension instance (for ->svg()).
 */

// A link channel renders <a href>; an action channel renders a <button data-upw-chat-action>.
$tag = static function ( $ch ) {
	return empty( $ch['action'] ) ? 'a' : 'button';
};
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

$single = count( $channels ) === 1;
?>
<div class="upw-chat upw-chat--<?php echo esc_attr( $position ); ?> upw-chat--<?php echo $single ? 'single' : 'multi'; ?>">

	<?php if ( $single ) : ?>
		<?php $ch = $channels[0]; ?>
		<<?php echo $tag( $ch ); ?> class="upw-chat-float"<?php echo $link_atts( $ch ); // phpcs:ignore ?>
		   aria-label="<?php echo esc_attr( $label !== '' ? $label : $ch['name'] ); ?>">
			<span class="upw-chat-float__icon"><?php echo $ext->svg( $ch['key'] ); // phpcs:ignore ?></span>
			<?php if ( $label !== '' ) : ?>
				<span class="upw-chat-float__label"><?php echo esc_html( $label ); ?></span>
			<?php endif; ?>
		</<?php echo $tag( $ch ); ?>>

	<?php else : ?>
		<div class="upw-chat-panel" id="upw-chat-panel" hidden>
			<?php foreach ( $channels as $ch ) : ?>
				<<?php echo $tag( $ch ); ?> class="upw-chat-item upw-chat-item--<?php echo esc_attr( $ch['key'] ); ?>"<?php echo $link_atts( $ch ); // phpcs:ignore ?>>
					<span class="upw-chat-item__icon"><?php echo $ext->svg( $ch['key'] ); // phpcs:ignore ?></span>
					<span class="upw-chat-item__name"><?php echo esc_html( $ch['name'] ); ?></span>
				</<?php echo $tag( $ch ); ?>>
			<?php endforeach; ?>
		</div>
		<button type="button" class="upw-chat-float upw-chat-toggle"
		        aria-expanded="false" aria-controls="upw-chat-panel"
		        aria-label="<?php echo esc_attr( $label !== '' ? $label : __( 'Chat with us', 'fw' ) ); ?>">
			<span class="upw-chat-float__icon"><?php echo $ext->svg( 'custom' ); // phpcs:ignore ?></span>
			<?php if ( $label !== '' ) : ?>
				<span class="upw-chat-float__label"><?php echo esc_html( $label ); ?></span>
			<?php endif; ?>
		</button>
	<?php endif; ?>

</div>
