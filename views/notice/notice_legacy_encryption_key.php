<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<p class="notice-titre">⚠️ <?php esc_html_e( 'Your encryption key is too short for your encrypted backups to run', 'backwpup' ); ?></p>
<a class="closeIt bwpup-ajax-close" href="<?php echo esc_url( $bind->dismissurl ); // phpcs:ignore ?>" data-bwpu-hide="notice_legacy_encryption_key_notice"><span class="screen-reader-text"><?php esc_html_e( 'Dismiss', 'backwpup' ); ?></span></a>
<p>
	<?php
	printf(
	// Translators: %1$s = opening tag, %2$s = closing tag.
		esc_html__(
			'BackWPup now requires a 64-character (32-byte) encryption key for AES-256. The key currently stored in your %1$sEncryption settings%2$s is shorter, so every encrypted backup job will fail. Generate and save a new 64-character key to fix this — note that backups made with the old key will need the old key to be decrypted.',
			'backwpup'
		),
		'<a href="' . esc_url( $bind->settings_url ) . '">',
		'</a>',
	);
	?>
</p>
